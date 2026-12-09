<?php

declare(strict_types=1);

namespace App\Database;

use App\Support\LocalStore;
use PDO;

/**
 * Constructor compartido de consultas sobre promociones equivalente a `vw_promociones`
 * sin requerir la vista ni columnas opcionales (`imagen_url`, `logo_url`, `orden`).
 */
final class PromocionQuery
{
    public static function selectColumns(PDO $pdo): string
    {
        $hasImagen = SchemaInspector::hasColumn('promociones', 'imagen_url', $pdo);
        $hasLogo = SchemaInspector::hasColumn('comercios', 'logo_url', $pdo);
        $hasOrden = SchemaInspector::hasColumn('promociones', 'orden', $pdo);
        $cNotDel = SchemaInspector::notDeleted('comercios', 'c', $pdo);
        $todaySql = SchemaInspector::isSqlite($pdo) ? "date('now', 'localtime')" : 'CURDATE()';

        $colImagen = $hasImagen ? 'p.imagen_url' : 'NULL AS imagen_url';
        $colLogo = $hasLogo ? 'c.logo_url AS comercio_logo_url' : 'NULL AS comercio_logo_url';
        $colOrden = $hasOrden ? 'p.orden' : '100 AS orden';

        return "
            p.promocion_id, p.titulo, p.descripcion, p.condiciones, {$colImagen},
            p.fecha_inicio, p.fecha_fin, p.dias_validos, p.hora_inicio, p.hora_fin,
            p.stock_total, p.stock_disponible, p.estado, {$colOrden}, p.creado_por, p.creado_en, p.actualizado_en,
            p.modalidad_id, m.nombre AS modalidad_nombre, m.tipo AS modalidad_tipo, m.valor AS modalidad_valor,
            p.modalidad_personalizada,
            CASE WHEN m.tipo = 'PERSONALIZADO' AND COALESCE(p.modalidad_personalizada, '') <> ''
                 THEN p.modalidad_personalizada ELSE REPLACE(m.nombre, 'x', '×') END AS descuento_visual,
            p.categoria_id, cat.nombre AS categoria_nombre,
            c.comercio_id, c.nombre AS comercio_nombre, c.direccion AS comercio_direccion,
            c.telefono_contacto AS comercio_telefono, {$colLogo}, c.estado_autorizacion AS comercio_estado,
            l.localidad_id, l.nombre AS localidad_nombre,
            ct.circuitosturisticos_id AS circuito_id, ct.nombre AS circuito_nombre,
            (CASE WHEN p.estado = 'PUBLICADA' AND p.activo = 1 AND c.estado_autorizacion = 'AUTORIZADO' AND c.activo = 1
                  AND {$cNotDel} AND {$todaySql} BETWEEN p.fecha_inicio AND p.fecha_fin THEN 1 ELSE 0 END) AS publica
        ";
    }

    public static function fromJoins(): string
    {
        return "
            FROM promociones p
            JOIN comercios c             ON c.comercio_id = p.comercio_id
            JOIN localidades l           ON l.localidad_id = c.localidad_id
            JOIN categorias_comercio cat ON cat.categoria_id = p.categoria_id
            JOIN modalidades_descuento m ON m.modalidad_id = p.modalidad_id
            LEFT JOIN circuitosturisticos ct ON ct.circuitosturisticos_id = COALESCE(p.circuitosturisticos_id, l.circuitosturisticos_id)
        ";
    }

    public static function publicaCondition(PDO $pdo): string
    {
        $cNotDel = SchemaInspector::notDeleted('comercios', 'c', $pdo);
        $todaySql = SchemaInspector::isSqlite($pdo) ? "date('now', 'localtime')" : 'CURDATE()';
        return "p.estado = 'PUBLICADA' AND p.activo = 1 AND c.estado_autorizacion = 'AUTORIZADO' AND c.activo = 1 AND {$cNotDel} AND {$todaySql} BETWEEN p.fecha_inicio AND p.fecha_fin";
    }

    public static function hydrate(array $row, PDO $pdo): array
    {
        $promoId = (int) ($row['promocion_id'] ?? 0);
        $comercioId = (int) ($row['comercio_id'] ?? 0);

        if (($row['imagen_url'] ?? null) === null && $promoId > 0 && !SchemaInspector::hasColumn('promociones', 'imagen_url', $pdo)) {
            $row['imagen_url'] = LocalStore::getPromocionImagen($promoId);
        }
        if (($row['comercio_logo_url'] ?? null) === null && $comercioId > 0 && !SchemaInspector::hasColumn('comercios', 'logo_url', $pdo)) {
            $row['comercio_logo_url'] = LocalStore::getComercioLogo($comercioId);
        }
        if (!SchemaInspector::hasColumn('promociones', 'orden', $pdo) && $promoId > 0) {
            $row['orden'] = LocalStore::getPromocionOrden($promoId);
        }
        $row['destacada'] = ((int) ($row['orden'] ?? 100)) === 0;

        return $row;
    }
}
