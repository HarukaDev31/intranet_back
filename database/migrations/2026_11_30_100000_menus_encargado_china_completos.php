<?php

use App\Services\Auth\AuthMenuCacheService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PRY-26-0005: todo el menú del Encargado China vive en la tabla `menu` y se asigna al rol (antes «Flujo de caja»
 * lo inyectaba el front y «Clientes» se ocultaba). Crea «Flujo de caja» y da acceso a todos los módulos de la maqueta;
 * los submenús llevan también a su padre. Idempotente: no duplica accesos.
 */
return new class extends Migration
{
    private const GROUP = 'Encargado China';

    private const FLUJO_CAJA = 'flujo-caja';

    /** URLs (url_intranet_v2) del menú de la maqueta, en su orden. */
    private const URLS = [
        'seguimiento-china',
        'cargaconsolidada/abiertos',
        'cargaconsolidada/completados',
        self::FLUJO_CAJA,
        'operaciones-china',
        'pago-proveedor/pagos-yuanes',
        'estado-contenedores-china',
        'clientes-china',
        'configuracion-china',
    ];

    public function up(): void
    {
        if (!DB::table('menu')->where('url_intranet_v2', self::FLUJO_CAJA)->exists()) {
            DB::table('menu')->insert([
                'ID_Padre' => 0,
                'Nu_Orden' => ((int) DB::table('menu')->where('ID_Padre', 0)->max('Nu_Orden')) + 1,
                'No_Menu' => 'Flujo de caja',
                'No_Menu_Url' => self::FLUJO_CAJA,
                'No_Class_Controller' => 'ChinaBillingController',
                'Txt_Css_Icons' => 'fa fa-money',
                'Nu_Separador' => 0,
                'Nu_Seguridad' => 0,
                'Nu_Activo' => 0,
                'Nu_Tipo_Sistema' => 0,
                'Txt_Url_Video' => null,
                'No_Menu_China' => 'Cash flow',
                'show_father' => 1,
                'url_intranet_v2' => self::FLUJO_CAJA,
            ]);
        }

        // Carga consolidada y Pago a proveedor comparten URL con los menús de otros roles y socios:
        // si el rol ya tiene alguno con esa URL no se le asigna otro.
        $urls = array_values(array_filter(self::URLS, fn (string $url) => !$this->hasUrl($url)));
        $menus = DB::table('menu')->whereIn('url_intranet_v2', $urls)
            ->where(fn ($query) => $query->whereNull('ID_Organizacion')->orWhere('ID_Organizacion', 0)->orWhere('ID_Organizacion', 1))
            ->get(['ID_Menu', 'ID_Padre']);
        $ids = $menus->pluck('ID_Menu')
            ->merge($menus->pluck('ID_Padre')->filter(fn ($id) => (int) $id > 0))
            ->push(DB::table('menu')->where('ID_Padre', 0)->where('No_Menu', 'Inicio')->orderBy('ID_Menu')->value('ID_Menu'))
            ->filter()->map(fn ($id) => (int) $id)->unique()->values();
        foreach ($ids as $menuId) {
            $this->grant($menuId);
        }

        $this->clearCache();
    }

    public function down(): void
    {
        $menuId = DB::table('menu')->where('url_intranet_v2', self::FLUJO_CAJA)->value('ID_Menu');
        if ($menuId) {
            DB::table('menu_acceso')->where('ID_Menu', $menuId)->delete();
            DB::table('menu')->where('ID_Menu', $menuId)->delete();
        }

        $this->clearCache();
    }

    private function hasUrl(string $url): bool
    {
        return DB::table('menu_acceso as ma')
            ->join('menu as m', 'm.ID_Menu', '=', 'ma.ID_Menu')
            ->join('grupo_usuario as gu', 'gu.ID_Grupo_Usuario', '=', 'ma.ID_Grupo_Usuario')
            ->join('grupo as g', 'g.ID_Grupo', '=', 'gu.ID_Grupo')
            ->where('g.No_Grupo', self::GROUP)->where('m.url_intranet_v2', $url)->exists();
    }

    /** Todos los miembros del grupo (un usuario puede tener una fila por organización). */
    private function grant(int $menuId): void
    {
        $members = DB::table('grupo_usuario as gu')
            ->join('grupo as g', 'g.ID_Grupo', '=', 'gu.ID_Grupo')
            ->where('g.No_Grupo', self::GROUP)
            ->get(['gu.ID_Grupo_Usuario', 'g.ID_Empresa']);

        foreach ($members as $member) {
            $exists = DB::table('menu_acceso')->where('ID_Menu', $menuId)->where('ID_Grupo_Usuario', $member->ID_Grupo_Usuario)->exists();
            if ($exists) {
                continue;
            }
            DB::table('menu_acceso')->insert([
                'ID_Empresa' => $member->ID_Empresa ?: 1,
                'ID_Menu' => $menuId,
                'ID_Grupo_Usuario' => $member->ID_Grupo_Usuario,
                'Nu_Consultar' => 1,
                'Nu_Agregar' => 1,
                'Nu_Editar' => 1,
                'Nu_Eliminar' => 1,
            ]);
        }
    }

    private function clearCache(): void
    {
        if (class_exists(AuthMenuCacheService::class)) {
            app(AuthMenuCacheService::class)->invalidateAll();
        }
    }
};
