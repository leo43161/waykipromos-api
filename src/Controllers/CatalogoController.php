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
use App\Domain\Exceptions\NotFoundException;
use App\Support\Formato;

final class CatalogoController
{
    public function __construct(
        private ?StoredProcedureCaller $sp = null
    ) {
        $this->sp ??= new StoredProcedureCaller();
    }

    public function listar(Request $request): Response
    {
        $pag = Formato::paginacion($request, 100);
        $catId = (int) $request->getQueryParam('categoria_id', 0);
        $locId = (int) $request->getQueryParam('localidad_id', 0);
        $comId = (int) $request->getQueryParam('comercio_id', 0);
        $modId = (int) $request->getQueryParam('modalidad_id', 0);
        $cirId = (int) $request->getQueryParam('circuito_id', 0);
        $q     = mb_substr(trim((string) $request->getQueryParam('q', '')), 0, 100);

        $filas = null;
        try {
            $filas = $this->sp->call('sp_promociones_catalogo', [
                0,
                $catId,
                $locId,
                $cirId,
                $q,
                $pag['limite'],
                $pag['offset'],
            ]);
        } catch (\Throwable) {}

        if ($filas === null) {
            $crud = new SpCrudAdapter($this->sp);
            $filas = $crud->disponible()
                ? $crud->listarCatalogo(0, $catId, $locId, $comId, $modId, $cirId, $q, $pag['limite'], $pag['offset'])
                : $this->listarPdo($catId, $locId, $comId, $modId, $cirId, $q, $pag['limite'], $pag['offset']);
        }

        return Response::ok(array_map(Formato::promocion(...), $filas), Formato::meta($filas, $pag));
    }

    public function ficha(Request $request, array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);
        $fila = null;

        try {
            $fila = $this->sp->callSingle('sp_promociones_catalogo', [$id, 0, 0, 0, '', 1, 0]);
        } catch (\Throwable) {}

        if ($fila === null) {
            $crud = new SpCrudAdapter($this->sp);
            if ($crud->disponible()) {
                $filas = $crud->listarCatalogo($id, 0, 0, 0, 0, 0, '', 1, 0);
                $fila = $filas[0] ?? null;
            } else {
                $fila = $this->fichaPdo($id);
            }
        }

        if ($fila === null) {
            throw new NotFoundException('Esta promoción ya no está disponible.', 'PROMOCION_INEXISTENTE');
        }

        return Response::ok(Formato::ficha($fila));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listarPdo(
        int $catId,
        int $locId,
        int $comId,
        int $modId,
        int $cirId,
        string $q,
        int $limite,
        int $offset
    ): array {
        try {
            $pdo = Database::getConnection();
        } catch (\Throwable) {
            return [];
        }

        $pNotDel = SchemaInspector::notDeleted('promociones', 'p', $pdo);
        $publica = PromocionQuery::publicaCondition($pdo);
        $where = ["{$pNotDel}", $publica, 'p.stock_disponible > 0'];
        $params = [];

        if ($catId > 0) {
            $where[] = 'p.categoria_id = :cat';
            $params['cat'] = $catId;
        }
        if ($locId > 0) {
            $where[] = 'l.localidad_id = :loc';
            $params['loc'] = $locId;
        }
        if ($comId > 0) {
            $where[] = 'p.comercio_id = :com';
            $params['com'] = $comId;
        }
        if ($modId > 0) {
            $where[] = 'p.modalidad_id = :mod';
            $params['mod'] = $modId;
        }
        if ($cirId > 0) {
            $where[] = 'ct.circuitosturisticos_id = :cir';
            $params['cir'] = $cirId;
        }
        if ($q !== '') {
            $where[] = '(p.titulo LIKE :q1 OR COALESCE(p.descripcion, \'\') LIKE :q2 OR c.nombre LIKE :q3 OR l.nombre LIKE :q4)';
            $like = '%' . $q . '%';
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
            $params['q4'] = $like;
        }

        $whereSql = implode(' AND ', $where);
        $joins = PromocionQuery::fromJoins();

        $countStmt = $pdo->prepare("SELECT COUNT(*) {$joins} WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        if ($total === 0) {
            return [];
        }

        $orderSql = SchemaInspector::hasColumn('promociones', 'orden', $pdo)
            ? 'ORDER BY p.orden ASC, p.fecha_fin ASC, p.promocion_id ASC'
            : 'ORDER BY p.fecha_fin ASC, p.promocion_id ASC';

        $select = PromocionQuery::selectColumns($pdo);
        $sql = "SELECT {$select} {$joins} WHERE {$whereSql} {$orderSql} LIMIT {$limite} OFFSET {$offset}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll() ?: [];

        $hydrated = [];
        foreach ($rows as $row) {
            $row = PromocionQuery::hydrate($row, $pdo);
            $row['total'] = $total;
            $hydrated[] = $row;
        }

        // Si `orden` se guarda en LocalStore, respetar el orden destacada primero dentro de la página
        if (!SchemaInspector::hasColumn('promociones', 'orden', $pdo)) {
            usort($hydrated, static fn (array $a, array $b): int =>
                ((int) ($a['orden'] ?? 100)) <=> ((int) ($b['orden'] ?? 100))
                ?: strcmp((string) $a['fecha_fin'], (string) $b['fecha_fin'])
                ?: ((int) $a['promocion_id']) <=> ((int) $b['promocion_id'])
            );
        }

        return $hydrated;
    }

    private function fichaPdo(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        try {
            $pdo = Database::getConnection();
        } catch (\Throwable) {
            return null;
        }

        $pNotDel = SchemaInspector::notDeleted('promociones', 'p', $pdo);
        $publica = PromocionQuery::publicaCondition($pdo);
        $select = PromocionQuery::selectColumns($pdo);
        $joins = PromocionQuery::fromJoins();

        $stmt = $pdo->prepare("SELECT {$select} {$joins} WHERE p.promocion_id = :id AND {$pNotDel} AND {$publica} LIMIT 1");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch() ?: null;

        return $row !== null ? PromocionQuery::hydrate($row, $pdo) : null;
    }
}
