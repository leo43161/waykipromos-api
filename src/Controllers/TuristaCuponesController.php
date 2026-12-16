<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Database\Database;
use App\Database\PromocionQuery;
use App\Database\SchemaInspector;
use App\Database\SpCrudAdapter;
use App\Database\StoredProcedureCaller;
use App\Domain\Exceptions\ConflictException;
use App\Domain\Exceptions\NotFoundException;
use App\Domain\Exceptions\ValidationException;
use App\Support\Codigo;
use App\Support\Formato;
use PDOException;

final class TuristaCuponesController
{
    public function __construct(
        private ?StoredProcedureCaller $sp = null
    ) {
        $this->sp ??= new StoredProcedureCaller();
    }

    public function emitir(Request $request): Response
    {
        $turistaId = (int) ($request->getAttribute('user')['turistas_id'] ?? 0);
        $body = $request->getParsedBody();
        $promocionId = (int) ($body['promocion_id'] ?? $body['p_promocion_id'] ?? 0);
        if ($promocionId <= 0) {
            throw new ValidationException('Falta la promoción.', ['promocion_id' => 'Requerido']);
        }

        $r = null;
        $codigoEmitido = null;

        try {
            for ($intento = 1; $intento <= 3; $intento++) {
                $codigo = Codigo::nuevo();
                try {
                    $r = $this->sp->callSingle('sp_cupones_emitir', [$turistaId, $promocionId, $codigo, hash('sha256', $codigo)]);
                    $codigoEmitido = (string) ($r['codigo'] ?? $codigo);
                    break;
                } catch (ConflictException $dup) {
                    if ($intento >= 3) {
                        throw $dup;
                    }
                }
            }
        } catch (ConflictException $e) {
            throw $e;
        } catch (\Throwable) {
            $crud = new SpCrudAdapter($this->sp);
            $r = $crud->disponible()
                ? $crud->emitirCupon($turistaId, $promocionId)
                : $this->emitirPdo($turistaId, $promocionId);
            $codigoEmitido = (string) ($r['codigo'] ?? '');
        }

        if ($r === null) {
            throw new ConflictException('No se pudo emitir el cupón en este momento.', 'ERROR_EMISION');
        }

        match ($r['resultado'] ?? '') {
            'EMITIDO', 'YA_LO_TENIA'  => null,
            'ENCUESTA_PENDIENTE'      => throw new ConflictException('Antes de tu primer cupón, contanos de tu viaje.', 'ENCUESTA_PENDIENTE'),
            'PROMOCION_INEXISTENTE'   => throw new NotFoundException('Esta promoción ya no está disponible.', 'PROMOCION_INEXISTENTE'),
            'PROMOCION_NO_DISPONIBLE' => throw new ConflictException('Esta promoción no está disponible en este momento.', 'PROMOCION_NO_DISPONIBLE'),
            'STOCK_AGOTADO'           => throw new ConflictException('Se agotaron los cupones de esta promoción.', 'STOCK_AGOTADO'),
            default                   => null,
        };

        $cupon = null;
        try {
            $cupon = $this->sp->callSingle('sp_cupones_del_turista', [$turistaId, $codigoEmitido]);
        } catch (\Throwable) {}

        if ($cupon === null) {
            $crud = new SpCrudAdapter($this->sp);
            if ($crud->disponible()) {
                $cupon = $crud->cuponesDelTurista($turistaId, $codigoEmitido)[0] ?? null;
            } else {
                $cupon = $this->buscarCuponPdo($turistaId, $codigoEmitido);
            }
        }

        if ($cupon === null) {
            throw new NotFoundException('No se pudo recuperar el cupón emitido.', 'CUPON_INEXISTENTE');
        }

        if ((int) ($cupon['cupon_id'] ?? 0) <= 0 && (int) ($r['cupon_id'] ?? 0) > 0) {
            $cupon['cupon_id'] = (int) $r['cupon_id'];
        }

        $cuponDto = Formato::cupon($cupon) + ['p_id_generado' => (int) ($cupon['cupon_id'] ?? 0)];

        return Response::ok($cuponDto, null, ($r['resultado'] ?? '') === 'EMITIDO' ? 201 : 200);
    }

    public function listar(Request $request): Response
    {
        $turistaId = (int) ($request->getAttribute('user')['turistas_id'] ?? 0);
        $filas = null;

        try {
            $filas = $this->sp->call('sp_cupones_del_turista', [$turistaId, '']);
        } catch (\Throwable) {}

        if ($filas === null) {
            $crud = new SpCrudAdapter($this->sp);
            $filas = $crud->disponible()
                ? $crud->cuponesDelTurista($turistaId, '')
                : $this->listarCuponesPdo($turistaId);
        }

        return Response::ok(array_map(Formato::cupon(...), $filas));
    }

    public function ver(Request $request, array $params): Response
    {
        $turistaId = (int) ($request->getAttribute('user')['turistas_id'] ?? 0);
        $codigo = Codigo::normalizar($params['codigo'] ?? '');
        $fila = null;

        try {
            $fila = $this->sp->callSingle('sp_cupones_del_turista', [$turistaId, $codigo]);
        } catch (\Throwable) {}

        if ($fila === null) {
            $crud = new SpCrudAdapter($this->sp);
            $fila = $crud->disponible()
                ? ($crud->cuponesDelTurista($turistaId, $codigo)[0] ?? null)
                : $this->buscarCuponPdo($turistaId, $codigo);
        }

        if ($fila === null) {
            throw new NotFoundException('No encontramos ese cupón en tu cuenta.', 'CUPON_INEXISTENTE');
        }

        return Response::ok(Formato::cupon($fila));
    }

    /**
     * Emisión atómica en PDO equivalente a `sp_cupones_emitir`.
     *
     * @return array{resultado: string, codigo: ?string}
     */
    private function emitirPdo(int $turistaId, int $promocionId): array
    {
        $pdo = Database::getConnection();
        $enNotDel = SchemaInspector::notDeleted('encuestas_turisticas', '', $pdo);
        $pNotDel = SchemaInspector::notDeleted('promociones', 'p', $pdo);
        $cuNotDel = SchemaInspector::notDeleted('cupones', '', $pdo);
        $cNotDel = SchemaInspector::notDeleted('comercios', 'c', $pdo);
        $forUpdate = SchemaInspector::isSqlite($pdo) ? '' : ' FOR UPDATE';

        $stmtEnc = $pdo->prepare("SELECT 1 FROM encuestas_turisticas WHERE turistas_id = ? AND {$enNotDel} LIMIT 1");
        $stmtEnc->execute([$turistaId]);
        if ($stmtEnc->fetchColumn() === false) {
            return ['resultado' => 'ENCUESTA_PENDIENTE', 'codigo' => null];
        }

        $pdo->beginTransaction();
        try {
            $stmtPromo = $pdo->prepare("
                SELECT p.promocion_id, p.estado, p.activo, p.stock_disponible, p.fecha_inicio, p.fecha_fin,
                       c.estado_autorizacion AS comercio_estado, c.activo AS comercio_activo
                FROM promociones p
                JOIN comercios c ON c.comercio_id = p.comercio_id AND {$cNotDel}
                WHERE p.promocion_id = ? AND {$pNotDel}
                LIMIT 1{$forUpdate}
            ");
            $stmtPromo->execute([$promocionId]);
            $promo = $stmtPromo->fetch() ?: null;

            if ($promo === null) {
                $pdo->rollBack();
                return ['resultado' => 'PROMOCION_INEXISTENTE', 'codigo' => null];
            }

            $stmtEx = $pdo->prepare("SELECT codigo FROM cupones WHERE turistas_id = ? AND promocion_id = ? AND {$cuNotDel} LIMIT 1");
            $stmtEx->execute([$turistaId, $promocionId]);
            $existente = $stmtEx->fetchColumn();
            if ($existente !== false && is_string($existente)) {
                $pdo->commit();
                return ['resultado' => 'YA_LO_TENIA', 'codigo' => $existente];
            }

            $hoy = date('Y-m-d');
            $esPublica = ($promo['estado'] ?? '') === 'PUBLICADA'
                && (int) ($promo['activo'] ?? 0) === 1
                && ($promo['comercio_estado'] ?? '') === 'AUTORIZADO'
                && (int) ($promo['comercio_activo'] ?? 0) === 1
                && $hoy >= (string) $promo['fecha_inicio']
                && $hoy <= (string) $promo['fecha_fin'];

            if (!$esPublica) {
                $pdo->rollBack();
                return ['resultado' => 'PROMOCION_NO_DISPONIBLE', 'codigo' => null];
            }

            if ((int) ($promo['stock_disponible'] ?? 0) <= 0) {
                $pdo->rollBack();
                return ['resultado' => 'STOCK_AGOTADO', 'codigo' => null];
            }

            $venceEn = $promo['fecha_fin'] . ' 23:59:59';
            $ahora = date('Y-m-d H:i:s');
            $hasBorrado = SchemaInspector::hasColumn('cupones', 'borrado', $pdo);

            $cols = ['codigo', 'qr_hash', 'promocion_id', 'turistas_id', 'emitido_en', 'vence_en', 'estado', 'activo'];
            if ($hasBorrado) {
                $cols[] = 'borrado';
            }
            $placeholders = implode(', ', array_fill(0, count($cols), '?'));
            $insertSql = 'INSERT INTO cupones (' . implode(', ', $cols) . ") VALUES ({$placeholders})";
            $stmtIns = $pdo->prepare($insertSql);

            $codigoEmitido = null;
            $cuponId = 0;
            for ($intento = 1; $intento <= 3; $intento++) {
                $codigo = Codigo::nuevo();
                $vals = [$codigo, hash('sha256', $codigo), $promocionId, $turistaId, $ahora, $venceEn, 'EMITIDO', 1];
                if ($hasBorrado) {
                    $vals[] = 0;
                }
                try {
                    $stmtIns->execute($vals);
                    $cuponId = (int) $pdo->lastInsertId();
                    $codigoEmitido = $codigo;
                    break;
                } catch (PDOException $e) {
                    $errCode = (int) ($e->errorInfo[1] ?? 0);
                    if ($errCode !== 1062 || $intento >= 3) {
                        throw $e;
                    }
                }
            }

            $stmtStock = $pdo->prepare('UPDATE promociones SET stock_disponible = stock_disponible - 1 WHERE promocion_id = ?');
            $stmtStock->execute([$promocionId]);

            $pdo->commit();
            return ['resultado' => 'EMITIDO', 'codigo' => $codigoEmitido, 'cupon_id' => $cuponId];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function buscarCuponPdo(int $turistaId, string $codigo): ?array
    {
        $filas = $this->consultarCuponesPdo($turistaId, $codigo);
        return $filas[0] ?? null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listarCuponesPdo(int $turistaId): array
    {
        return $this->consultarCuponesPdo($turistaId, '');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function consultarCuponesPdo(int $turistaId, string $codigo): array
    {
        try {
            $pdo = Database::getConnection();
        } catch (\Throwable) {
            return [];
        }

        $cuNotDel = SchemaInspector::notDeleted('cupones', 'cu', $pdo);
        $caNotDel = SchemaInspector::notDeleted('canjes', 'ca', $pdo);
        $pNotDel = SchemaInspector::notDeleted('promociones', 'p', $pdo);
        $selectPromo = PromocionQuery::selectColumns($pdo);
        $joinsPromo = PromocionQuery::fromJoins();
        $ahora = date('Y-m-d H:i:s');

        $sql = "
            SELECT cu.cupon_id, cu.codigo, cu.emitido_en, cu.vence_en, ca.canjeado_en,
                   CASE WHEN cu.estado = 'EMITIDO' AND cu.vence_en < :ahora1 THEN 'VENCIDO' ELSE cu.estado END AS estado_cupon,
                   {$selectPromo}
            FROM cupones cu
            JOIN promociones p ON p.promocion_id = cu.promocion_id AND {$pNotDel}
            JOIN comercios c ON c.comercio_id = p.comercio_id
            JOIN localidades l ON l.localidad_id = c.localidad_id
            JOIN categorias_comercio cat ON cat.categoria_id = p.categoria_id
            JOIN modalidades_descuento m ON m.modalidad_id = p.modalidad_id
            LEFT JOIN circuitosturisticos ct ON ct.circuitosturisticos_id = COALESCE(p.circuitosturisticos_id, l.circuitosturisticos_id)
            LEFT JOIN canjes ca ON ca.cupon_id = cu.cupon_id AND {$caNotDel}
            WHERE cu.turistas_id = :turista AND {$cuNotDel}
        ";
        $params = ['ahora1' => $ahora, 'turista' => $turistaId];

        if ($codigo !== '') {
            $sql .= ' AND cu.codigo = :codigo';
            $params['codigo'] = $codigo;
        }

        $sql .= " ORDER BY (CASE WHEN cu.estado = 'EMITIDO' AND cu.vence_en >= :ahora2 THEN 1 ELSE 0 END) DESC, cu.vence_en ASC, cu.emitido_en DESC";
        $params['ahora2'] = $ahora;

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll() ?: [];

        return array_map(static fn (array $r): array => PromocionQuery::hydrate($r, $pdo), $rows);
    }
}
