<?php

use App\Services\Auth\AuthMenuCacheService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PRY-26-0005: la versión inicial de 2026_11_30_100000 (solo corrió en QA) asignó al Encargado China, por URL,
 * los «Consolidados» de los socios (menús con organización) y el «Carga Consolidada» del staff
 * (controlador CargaConsolidada). Se quitan esos accesos; su «Carga Consolidada» propio se conserva.
 */
return new class extends Migration
{
    public function up(): void
    {
        $parents = DB::table('menu')->where('ID_Padre', 0)
            ->where(fn ($query) => $query->whereNotIn('ID_Organizacion', [0, 1])->orWhere('No_Class_Controller', 'CargaConsolidada'))
            ->whereIn('ID_Menu', DB::table('menu')->where('url_intranet_v2', 'like', 'cargaconsolidada/%')->select('ID_Padre'))
            ->pluck('ID_Menu');
        if ($parents->isEmpty()) {
            return;
        }
        $menuIds = DB::table('menu')->whereIn('ID_Padre', $parents)->pluck('ID_Menu')->merge($parents)->all();
        $members = DB::table('grupo_usuario as gu')
            ->join('grupo as g', 'g.ID_Grupo', '=', 'gu.ID_Grupo')
            ->where('g.No_Grupo', 'Encargado China')
            ->pluck('gu.ID_Grupo_Usuario');
        DB::table('menu_acceso')->whereIn('ID_Menu', $menuIds)->whereIn('ID_Grupo_Usuario', $members)->delete();

        if (class_exists(AuthMenuCacheService::class)) {
            app(AuthMenuCacheService::class)->invalidateAll();
        }
    }

    public function down(): void
    {
    }
};
