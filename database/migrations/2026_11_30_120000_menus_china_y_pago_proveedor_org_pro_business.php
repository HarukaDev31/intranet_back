<?php

use App\Services\Auth\AuthMenuCacheService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PRY-26-0005: los menús del Encargado China y de Pago a Proveedor se crearon sin organización y por eso no aparecen
 * en Panel de acceso (que lista los menús de la organización). Se asignan a Pro Business (org 1). Solo toca los que están
 * sin organización (las copias de los socios conservan la suya).
 */
return new class extends Migration
{
    private const URLS = ['operaciones-china', 'clientes-china', 'seguimiento-china', 'estado-contenedores-china', 'configuracion-china', 'flujo-caja'];

    public function up(): void
    {
        $sinOrg = fn ($query) => $query->whereNull('ID_Organizacion')->orWhere('ID_Organizacion', 0);
        $menus = DB::table('menu')->where($sinOrg)
            ->where(fn ($query) => $query->whereIn('url_intranet_v2', self::URLS)->orWhere('url_intranet_v2', 'like', 'pago-proveedor%'))
            ->get(['ID_Menu', 'ID_Padre']);
        $ids = $menus->pluck('ID_Menu')->merge($menus->pluck('ID_Padre')->filter(fn ($id) => (int) $id > 0))->unique()->values()->all();
        if ($ids === []) {
            return;
        }
        DB::table('menu')->whereIn('ID_Menu', $ids)->where($sinOrg)->update(['ID_Organizacion' => 1]);

        if (class_exists(AuthMenuCacheService::class)) {
            app(AuthMenuCacheService::class)->invalidateAll();
        }
    }

    public function down(): void
    {
    }
};
