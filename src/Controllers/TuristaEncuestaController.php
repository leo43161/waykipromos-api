<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Database\Database;
use App\Database\SchemaInspector;
use App\Database\SpCrudAdapter;
use App\Database\StoredProcedureCaller;
use App\Domain\Exceptions\ValidationException;
use App\Support\Formato;

final class TuristaEncuestaController
{
    private const GRUPOS = ['rangos_edad', 'duraciones', 'motivos', 'companias', 'medios', 'provincias', 'paises'];

    public function __construct(
        private ?StoredProcedureCaller $sp = null
    ) {
        $this->sp ??= new StoredProcedureCaller();
    }

    public function opciones(): Response
    {
        $opciones = array_fill_keys(self::GRUPOS, []);
        $obtenidas = false;

        try {
            $filas = $this->sp->call('sp_encuesta_opciones');
            if (!empty($filas)) {
                foreach ($filas as $fila) {
                    $grupo = (string) ($fila['grupo'] ?? '');
                    if (isset($opciones[$grupo])) {
                        $opciones[$grupo][] = [
                            'id'     => (int) $fila['id'],
                            'nombre' => $fila['nombre'],
                        ];
                    }
                }
                $obtenidas = true;
            }
        } catch (\Throwable) {}

        if (!$obtenidas) {
            $crud = new SpCrudAdapter($this->sp);
            $opciones = $crud->disponible() ? $crud->encuestaOpciones() : $this->cargarOpcionesPdo();
        }

        // Fallback defensivo solo si no hay conexión a BD (por ejemplo en tests sin BD)
        if (empty($opciones['rangos_edad'])) {
            $opciones['rangos_edad'] = [
                ['id' => 1, 'nombre' => 'Menor de 18 años'],
                ['id' => 2, 'nombre' => '18 a 29 años'],
                ['id' => 3, 'nombre' => '30 a 44 años'],
                ['id' => 4, 'nombre' => '45 a 59 años'],
                ['id' => 5, 'nombre' => '60 años o más'],
            ];
        }
        if (empty($opciones['duraciones'])) {
            $opciones['duraciones'] = [
                ['id' => 1, 'nombre' => 'No me quedo a dormir (voy y vuelvo en el día / soy local)'],
                ['id' => 2, 'nombre' => '1 a 2 noches'],
                ['id' => 3, 'nombre' => '3 a 5 noches'],
                ['id' => 4, 'nombre' => '6 noches o más'],
            ];
        }
        if (empty($opciones['motivos'])) {
            $opciones['motivos'] = [
                ['id' => 1, 'nombre' => 'Vacaciones / Ocio / Recreación'],
                ['id' => 2, 'nombre' => 'Visita a familiares o amigos'],
                ['id' => 3, 'nombre' => 'Trabajo / Negocios / Congresos'],
                ['id' => 4, 'nombre' => 'Deporte / Eventos culturales'],
                ['id' => 5, 'nombre' => 'Soy residente local'],
            ];
        }

        return Response::ok($opciones, null, 200, ['Cache-Control' => 'public, max-age=3600']);
    }

    public function ver(Request $request): Response
    {
        $user = $request->getAttribute('user') ?? [];
        $turistaId = (int) ($user['turistas_id'] ?? 0);
        $fila = $this->buscarEncuestaTurista($turistaId);

        return Response::json([
            'ok'   => true,
            'data' => $fila === null ? null : self::respuestas($fila),
        ]);
    }

    public function guardar(Request $request): Response
    {
        $b = $request->getParsedBody();
        $ids = [];
        $faltan = [];

        $aliases = [
            'rango_edad_id' => 'p_rango_edad_id',
            'duracion_id'   => 'p_duracion_id',
            'motivo_id'     => 'p_motivos_visita_motivo_id',
            'compania_id'   => 'p_companias_companias_id',
            'medio_id'      => 'p_rrss_rrss_id',
        ];
        foreach ($aliases as $campo => $alias) {
            $ids[$campo] = (int) ($b[$campo] ?? $b[$alias] ?? 0);
            if ($ids[$campo] <= 0) {
                $faltan[$campo] = 'Requerido';
            }
        }

        $provincia = (int) ($b['provincia_id'] ?? $b['p_provincias_provincia_id'] ?? 0);
        $pais = (int) ($b['pais_id'] ?? $b['p_pais_procedencia_id'] ?? 0);

        if (($provincia > 0) === ($pais > 0)) {
            $faltan['provincia_id'] = 'Mandá provincia_id (vive en Argentina) o pais_id (vive en otro país), uno solo.';
        }

        if (!empty($faltan)) {
            throw new ValidationException('Te falta responder alguna pregunta.', $faltan, 'ENCUESTA_INCOMPLETA');
        }

        $turistaId = (int) ($request->getAttribute('user')['turistas_id'] ?? 0);

        $guardado = false;
        $encuestaId = 0;
        try {
            $this->sp->call('sp_encuestas_turisticas_guardar', [
                $turistaId,
                $ids['rango_edad_id'],
                $ids['duracion_id'],
                $ids['motivo_id'],
                $ids['compania_id'],
                $ids['medio_id'],
                $provincia ?: null,
                $pais ?: null,
            ]);
            $guardado = true;
        } catch (\Throwable) {}

        if (!$guardado) {
            $crud = new SpCrudAdapter($this->sp);
            if ($crud->disponible()) {
                $encuestaId = $crud->guardarEncuesta($turistaId, $ids, $provincia ?: null, $pais ?: null);
            } else {
                $encuestaId = $this->guardarPdo($turistaId, $ids, $provincia ?: null, $pais ?: null);
            }
        }

        $fila = $this->buscarEncuestaTurista($turistaId);
        if ($fila !== null && (int) ($fila['encuesta_id'] ?? 0) <= 0 && $encuestaId > 0) {
            $fila['encuesta_id'] = $encuestaId;
        }

        $idFinal = (int) ($fila['encuesta_id'] ?? $encuestaId);
        $payload = ($fila !== null ? self::respuestas($fila) : ($idFinal > 0 ? ['id' => $idFinal] : []))
            + ['p_id_generado' => $idFinal];

        return Response::ok($payload);
    }

    public static function respuestas(array $fila): array
    {
        return [
            'id'            => (int) ($fila['encuesta_id'] ?? $fila['id'] ?? 0),
            'respondida_el' => Formato::fecha($fila['respondida_en'] ?? null),
            'rango_edad'    => [
                'id'     => (int) ($fila['rango_edad_id'] ?? 0),
                'nombre' => $fila['rango_edad'] ?? '',
            ],
            'duracion'      => [
                'id'     => (int) ($fila['duracion_id'] ?? 0),
                'nombre' => $fila['duracion'] ?? '',
            ],
            'motivo'        => [
                'id'     => (int) ($fila['motivo_id'] ?? 0),
                'nombre' => $fila['motivo'] ?? '',
            ],
            'compania'      => [
                'id'     => (int) ($fila['compania_id'] ?? 0),
                'nombre' => $fila['compania'] ?? '',
            ],
            'medio'         => [
                'id'     => (int) ($fila['medio_id'] ?? 0),
                'nombre' => $fila['medio'] ?? '',
            ],
            'provincia'     => empty($fila['provincia_id']) ? null : [
                'id'     => (int) $fila['provincia_id'],
                'nombre' => $fila['provincia'] ?? '',
            ],
            'pais'          => empty($fila['pais_id']) ? null : [
                'id'     => (int) $fila['pais_id'],
                'nombre' => $fila['pais'] ?? '',
            ],
        ];
    }

    /**
     * @return array<string, list<array{id: int, nombre: string}>>
     */
    private function cargarOpcionesPdo(): array
    {
        $opciones = array_fill_keys(self::GRUPOS, []);
        try {
            $pdo = Database::getConnection();
        } catch (\Throwable) {
            return $opciones;
        }

        $queries = [
            'rangos_edad' => ['rangos_edad', 'rango_edad_id', 'etiqueta', 'orden, etiqueta', ''],
            'duraciones'  => ['duraciones_estadia', 'duracion_id', 'etiqueta', 'orden, etiqueta', ''],
            'motivos'     => ['motivos_visita', 'motivo_id', 'nombre', 'motivo_id', ''],
            'companias'   => ['companias', 'companias_id', 'nombre', 'companias_id', ''],
            'medios'      => ['rrss', 'rrss_id', 'nombre', 'rrss_id', ''],
            'provincias'  => ['provincias', 'provincia_id', 'nombre', 'nombre', 'AND pais_id = 1'],
            'paises'      => ['paises', 'pais_id', 'nombre', 'nombre', 'AND pais_id <> 1'],
        ];

        foreach ($queries as $grupo => [$tabla, $idCol, $nombreCol, $order, $extra]) {
            try {
                $notDel = SchemaInspector::notDeleted($tabla, '', $pdo);
                $sql = "SELECT {$idCol} AS id, {$nombreCol} AS nombre FROM {$tabla} WHERE activo = 1 AND {$notDel} {$extra} ORDER BY {$order}";
                foreach ($pdo->query($sql)->fetchAll() ?: [] as $it) {
                    $opciones[$grupo][] = [
                        'id'     => (int) $it['id'],
                        'nombre' => (string) $it['nombre'],
                    ];
                }
            } catch (\Throwable) {}
        }

        return $opciones;
    }

    private function buscarEncuestaTurista(int $turistaId): ?array
    {
        if ($turistaId <= 0) {
            return null;
        }

        try {
            $fila = $this->sp->callSingle('sp_encuestas_turisticas_del_turista', [$turistaId]);
            if ($fila !== null) {
                return $fila;
            }
        } catch (\Throwable) {}

        $crud = new SpCrudAdapter($this->sp);
        if ($crud->disponible()) {
            return $crud->buscarEncuestaTurista($turistaId);
        }

        try {
            $pdo = Database::getConnection();
            $eNotDel = SchemaInspector::notDeleted('encuestas_turisticas', 'e', $pdo);
            $stmt = $pdo->prepare("
                SELECT e.encuesta_id, e.respondida_en,
                       re.rango_edad_id, re.etiqueta AS rango_edad,
                       d.duracion_id, d.etiqueta AS duracion,
                       m.motivo_id, m.nombre AS motivo,
                       co.companias_id AS compania_id, co.nombre AS compania,
                       r.rrss_id AS medio_id, r.nombre AS medio,
                       pr.provincia_id, pr.nombre AS provincia,
                       pa.pais_id, pa.nombre AS pais
                FROM encuestas_turisticas e
                JOIN rangos_edad re       ON re.rango_edad_id = e.rango_edad_id
                JOIN duraciones_estadia d ON d.duracion_id = e.duracion_id
                JOIN motivos_visita m     ON m.motivo_id = e.motivos_visita_motivo_id
                JOIN companias co         ON co.companias_id = e.companias_companias_id
                JOIN rrss r               ON r.rrss_id = e.rrss_rrss_id
                LEFT JOIN provincias pr   ON pr.provincia_id = e.provincias_provincia_id
                LEFT JOIN paises pa       ON pa.pais_id = e.pais_procedencia_id
                WHERE e.turistas_id = :turista AND {$eNotDel}
                ORDER BY e.encuesta_id DESC
                LIMIT 1
            ");
            $stmt->execute(['turista' => $turistaId]);
            return $stmt->fetch() ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, int> $ids
     */
    private function guardarPdo(int $turistaId, array $ids, ?int $provinciaId, ?int $paisId): int
    {
        $pdo = Database::getConnection();
        $ahora = date('Y-m-d H:i:s');
        $hasBorrado = SchemaInspector::hasColumn('encuestas_turisticas', 'borrado', $pdo);

        $stmtCheck = $pdo->prepare('SELECT encuesta_id FROM encuestas_turisticas WHERE turistas_id = ? ORDER BY encuesta_id DESC LIMIT 1');
        $stmtCheck->execute([$turistaId]);
        $existenteId = $stmtCheck->fetchColumn();

        if ($existenteId !== false) {
            $setBorrado = $hasBorrado ? ', borrado = 0' : '';
            $stmt = $pdo->prepare("
                UPDATE encuestas_turisticas
                SET rango_edad_id = ?, duracion_id = ?, motivos_visita_motivo_id = ?,
                    companias_companias_id = ?, rrss_rrss_id = ?,
                    provincias_provincia_id = ?, pais_procedencia_id = ?,
                    respondida_en = ?, activo = 1{$setBorrado}
                WHERE encuesta_id = ?
            ");
            $stmt->execute([
                $ids['rango_edad_id'],
                $ids['duracion_id'],
                $ids['motivo_id'],
                $ids['compania_id'],
                $ids['medio_id'],
                $provinciaId,
                $paisId,
                $ahora,
                (int) $existenteId,
            ]);
            return (int) $existenteId;
        }

        $cols = [
            'turistas_id', 'rango_edad_id', 'duracion_id', 'motivos_visita_motivo_id',
            'companias_companias_id', 'rrss_rrss_id', 'provincias_provincia_id', 'pais_procedencia_id',
            'respondida_en', 'activo',
        ];
        $vals = [
            $turistaId, $ids['rango_edad_id'], $ids['duracion_id'], $ids['motivo_id'],
            $ids['compania_id'], $ids['medio_id'], $provinciaId, $paisId,
            $ahora, 1,
        ];
        if ($hasBorrado) {
            $cols[] = 'borrado';
            $vals[] = 0;
        }

        $placeholders = implode(', ', array_fill(0, count($cols), '?'));
        $stmt = $pdo->prepare('INSERT INTO encuestas_turisticas (' . implode(', ', $cols) . ") VALUES ({$placeholders})");
        $stmt->execute($vals);

        return (int) $pdo->lastInsertId();
    }
}
