<?php

use App\Services\Auth\AuthMenuCacheService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PRY-26-0005: los módulos del Encargado China eran menús padre sueltos (sin hijo). Panel de acceso solo asigna
 * menús hijo, así que se perdían. Cada módulo pasa a ser padre (show_father = 0: no se muestra) con un hijo que
 * lleva la pantalla, como «Clientes › Clientes». Quien tenía el padre recibe también el hijo. Idempotente.
 */
return new class extends Migration
{
    /** url_intranet_v2 => nombre en inglés. */
    private const MODULES = [
        'seguimiento-china' => 'Tracking',
        'flujo-caja' => 'Cash flow',
        'operaciones-china' => 'Operations',
        'estado-contenedores-china' => 'Container status',
        'clientes-china' => 'Clients',
        'configuracion-china' => 'Settings',
    ];

    public function up(): void
    {
        foreach (self::MODULES as $url => $nameEn) {
            $parent = DB::table('menu')->where('ID_Padre', 0)->where('url_intranet_v2', $url)
                ->where(fn ($query) => $query->whereNull('ID_Organizacion')->orWhereIn('ID_Organizacion', [0, 1]))
                ->orderBy('ID_Menu')->first();
            if (!$parent) {
                continue;
            }
            $childId = DB::table('menu')->where('ID_Padre', $parent->ID_Menu)->where('url_intranet_v2', $url)->value('ID_Menu');
            if (!$childId) {
                $childId = DB::table('menu')->insertGetId([
                    'ID_Organizacion' => 1,
                    'ID_Padre' => $parent->ID_Menu,
                    'Nu_Orden' => 1,
                    'No_Menu' => $parent->No_Menu,
                    'No_Menu_Url' => $url,
                    'No_Class_Controller' => $parent->No_Class_Controller,
                    'Txt_Css_Icons' => $parent->Txt_Css_Icons,
                    'Nu_Separador' => 0,
                    'Nu_Seguridad' => 0,
                    'Nu_Activo' => 0,
                    'Nu_Tipo_Sistema' => 0,
                    'Txt_Url_Video' => null,
                    'No_Menu_China' => $parent->No_Menu_China ?: $nameEn,
                    'show_father' => 0,
                    'url_intranet_v2' => $url,
                ]);
            }
            // El padre queda como contenedor: no se muestra y su ruta la lleva el hijo.
            DB::table('menu')->where('ID_Menu', $parent->ID_Menu)->update([
                'ID_Organizacion' => 1, 'show_father' => 0, 'No_Menu_Url' => '#', 'url_intranet_v2' => '',
            ]);
            $this->copyAccess((int) $parent->ID_Menu, (int) $childId);
        }

        // Su «Clientes» es /clientes-china: el de Base de datos (basedatos/clientes) no va para este rol.
        $baseDatos = DB::table('menu')->where('url_intranet_v2', 'basedatos/clientes')->get(['ID_Menu', 'ID_Padre']);
        $ids = $baseDatos->pluck('ID_Menu')->merge($baseDatos->pluck('ID_Padre')->filter(fn ($id) => (int) $id > 0))->unique()->all();
        $members = DB::table('grupo_usuario as gu')->join('grupo as g', 'g.ID_Grupo', '=', 'gu.ID_Grupo')
            ->where('g.No_Grupo', 'Encargado China')->pluck('gu.ID_Grupo_Usuario');
        if ($ids !== [] && $members->isNotEmpty()) {
            DB::table('menu_acceso')->whereIn('ID_Menu', $ids)->whereIn('ID_Grupo_Usuario', $members)->delete();
        }

        $this->clearCache();
    }

    public function down(): void
    {
        foreach (array_keys(self::MODULES) as $url) {
            $child = DB::table('menu')->where('ID_Padre', '>', 0)->where('url_intranet_v2', $url)->orderBy('ID_Menu')->first();
            if (!$child) {
                continue;
            }
            DB::table('menu')->where('ID_Menu', $child->ID_Padre)->update(['show_father' => 1, 'No_Menu_Url' => $url, 'url_intranet_v2' => $url]);
            DB::table('menu_acceso')->where('ID_Menu', $child->ID_Menu)->delete();
            DB::table('menu')->where('ID_Menu', $child->ID_Menu)->delete();
        }

        $this->clearCache();
    }

    /** Cada grupo que tiene el padre recibe el hijo (y viceversa, para no dejar el hijo sin su padre). */
    private function copyAccess(int $parentId, int $childId): void
    {
        $rows = DB::table('menu_acceso')->whereIn('ID_Menu', [$parentId, $childId])->get();
        foreach ($rows->groupBy('ID_Grupo_Usuario') as $groupUserId => $access) {
            $source = $access->first();
            foreach ([$parentId, $childId] as $menuId) {
                if ($access->contains('ID_Menu', $menuId)) {
                    continue;
                }
                DB::table('menu_acceso')->insert([
                    'ID_Empresa' => $source->ID_Empresa ?: 1,
                    'ID_Menu' => $menuId,
                    'ID_Grupo_Usuario' => $groupUserId,
                    'Nu_Consultar' => 1,
                    'Nu_Agregar' => 1,
                    'Nu_Editar' => 1,
                    'Nu_Eliminar' => 1,
                ]);
            }
        }
    }

    private function clearCache(): void
    {
        if (class_exists(AuthMenuCacheService::class)) {
            app(AuthMenuCacheService::class)->invalidateAll();
        }
    }
};
