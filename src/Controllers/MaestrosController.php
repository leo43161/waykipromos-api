<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Database\Database;
use App\Database\SchemaInspector;
use App\Database\StoredProcedureCaller;

final class MaestrosController
{
    public function __construct(
        private ?StoredProcedureCaller $sp = null
    ) {
        $this->sp ??= new StoredProcedureCaller();
    }

    /**
     * GET /categorias
     */
    public function categorias(): Response
    {
        $rows = [];
        try {
            $rows = $this->sp->call('sp_categorias_comercio_obtener', [0]);
        } catch (\Throwable) {
            try {
                $pdo = Database::getConnection();
                $notDel = SchemaInspector::notDeleted('categorias_comercio', '', $pdo);
                $rows = $pdo->query("SELECT categoria_id, nombre, activo FROM categorias_comercio WHERE activo = 1 AND {$notDel} ORDER BY categoria_id")->fetchAll() ?: [];
            } catch (\Throwable) {}
        }

        if (empty($rows)) {
            $rows = [
                ['id' => 1, 'nombre' => 'Alojamiento'],
                ['id' => 2, 'nombre' => 'Gastronomía'],
                ['id' => 3, 'nombre' => 'Actividades y experiencias'],
            ];
        } else {
            $rows = array_values(array_map(static fn (array $f): array => [
                'id'     => (int) ($f['categoria_id'] ?? ($f['categorias_comercio_id'] ?? ($f['id'] ?? 0))),
                'nombre' => $f['nombre'] ?? '',
            ], array_filter($rows, static fn ($f) => (int) ($f['activo'] ?? 1) === 1 && (int) ($f['borrado'] ?? 0) === 0)));
        }

        return Response::ok($rows, null, 200, ['Cache-Control' => 'public, max-age=3600']);
    }

    /**
     * GET /modalidades
     */
    public function modalidades(): Response
    {
        $rows = [];
        try {
            $rows = $this->sp->call('sp_modalidades_descuento_obtener', [0]);
        } catch (\Throwable) {
            try {
                $pdo = Database::getConnection();
                $notDel = SchemaInspector::notDeleted('modalidades_descuento', '', $pdo);
                $rows = $pdo->query("SELECT modalidad_id, nombre, tipo, valor, activo FROM modalidades_descuento WHERE activo = 1 AND {$notDel} ORDER BY modalidad_id")->fetchAll() ?: [];
            } catch (\Throwable) {}
        }

        if (empty($rows)) {
            $rows = [
                ['id' => 1, 'nombre' => '2x1', 'tipo' => 'PROMOCION', 'valor' => null],
                ['id' => 2, 'nombre' => '3x2', 'tipo' => 'PROMOCION', 'valor' => null],
                ['id' => 3, 'nombre' => '10%', 'tipo' => 'PORCENTAJE', 'valor' => 10.0],
                ['id' => 4, 'nombre' => '15%', 'tipo' => 'PORCENTAJE', 'valor' => 15.0],
                ['id' => 5, 'nombre' => '20%', 'tipo' => 'PORCENTAJE', 'valor' => 20.0],
                ['id' => 6, 'nombre' => 'Personalizado', 'tipo' => 'PERSONALIZADO', 'valor' => null],
            ];
        } else {
            $rows = array_values(array_map(static fn (array $f): array => [
                'id'     => (int) ($f['modalidad_id'] ?? ($f['id'] ?? 0)),
                'nombre' => $f['nombre'] ?? '',
                'tipo'   => $f['tipo'] ?? 'PROMOCION',
                'valor'  => ($f['valor'] ?? null) === null ? null : (float) $f['valor'],
            ], array_filter($rows, static fn ($f) => (int) ($f['activo'] ?? 1) === 1 && (int) ($f['borrado'] ?? 0) === 0)));
        }

        return Response::ok($rows, null, 200, ['Cache-Control' => 'public, max-age=3600']);
    }

    /**
     * GET /circuitos
     */
    public function circuitos(): Response
    {
        $rows = [];
        $consultadoEnBd = false;
        try {
            $rows = $this->sp->call('sp_circuitosturisticos_obtener', [0]);
            $consultadoEnBd = true;
        } catch (\Throwable) {
            try {
                $pdo = Database::getConnection();
                $notDel = SchemaInspector::notDeleted('circuitosturisticos', '', $pdo);
                $rows = $pdo->query("SELECT circuitosturisticos_id, nombre, activo FROM circuitosturisticos WHERE activo = 1 AND {$notDel} ORDER BY circuitosturisticos_id")->fetchAll() ?: [];
                $consultadoEnBd = true;
            } catch (\Throwable) {}
        }

        if (!$consultadoEnBd && empty($rows)) {
            $rows = [
                ['id' => 1, 'nombre' => 'Ciudad'],
                ['id' => 2, 'nombre' => 'Yungas'],
                ['id' => 3, 'nombre' => 'Valles Calchaquíes'],
                ['id' => 4, 'nombre' => 'Valle de Choromoro'],
                ['id' => 5, 'nombre' => 'Sur Tucumano'],
            ];
        } else {
            $rows = array_values(array_map(static fn (array $f): array => [
                'id'     => (int) ($f['circuitosturisticos_id'] ?? ($f['id'] ?? 0)),
                'nombre' => $f['nombre'] ?? '',
            ], array_filter($rows, static fn ($f) => (int) ($f['activo'] ?? 1) === 1 && (int) ($f['borrado'] ?? 0) === 0)));
        }

        return Response::ok($rows, null, 200, ['Cache-Control' => 'public, max-age=3600']);
    }

    /**
     * GET /localidades
     */
    public function localidades(Request $request): Response
    {
        $provincia = (int) $request->getQueryParam('provincia_id', 1);
        $circuito = (int) $request->getQueryParam('circuito_id', 0);
        $filas = [];

        try {
            $filas = $this->sp->call('sp_localidades_obtener', [0]);
        } catch (\Throwable) {
            try {
                $pdo = Database::getConnection();
                $notDel = SchemaInspector::notDeleted('localidades', '', $pdo);
                $stmt = $pdo->prepare(
                    "SELECT localidad_id, provincia_id, nombre, circuitosturisticos_id, activo FROM localidades WHERE activo = 1 AND {$notDel}"
                );
                $stmt->execute();
                $filas = $stmt->fetchAll() ?: [];
            } catch (\Throwable) {}
        }

        $rows = [];
        if (!empty($filas)) {
            $filtradas = array_filter($filas, static fn (array $f): bool =>
                (int) ($f['activo'] ?? 1) === 1 && (int) ($f['borrado'] ?? 0) === 0
                && (int) ($f['provincia_id'] ?? 1) === $provincia
                && ($circuito === 0 || (int) ($f['circuitosturisticos_id'] ?? 0) === $circuito)
            );
            usort($filtradas, static fn (array $a, array $b): int => strcoll((string) ($a['nombre'] ?? ''), (string) ($b['nombre'] ?? '')));
            $rows = array_values(array_map(static fn (array $f): array => [
                'id'          => (int) ($f['localidad_id'] ?? ($f['id'] ?? 0)),
                'nombre'      => $f['nombre'] ?? '',
                'circuito_id' => ($f['circuitosturisticos_id'] ?? null) === null ? null : (int) $f['circuitosturisticos_id'],
            ], $filtradas));
        } elseif (!$this->hayConexionBd()) {
            $rows = [
                ['id' => 7, 'nombre' => 'Amaicha del Valle', 'circuito_id' => 3],
                ['id' => 86, 'nombre' => 'Tafí del Valle', 'circuito_id' => 3],
                ['id' => 103, 'nombre' => 'Yerba Buena - Marcos Paz', 'circuito_id' => 1],
            ];
        }

        return Response::ok($rows, null, 200, ['Cache-Control' => 'public, max-age=3600']);
    }

    private function hayConexionBd(): bool
    {
        try {
            Database::getConnection();
            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
