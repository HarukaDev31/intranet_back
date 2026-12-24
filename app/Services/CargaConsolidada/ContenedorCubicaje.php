<?php

namespace App\Services\CargaConsolidada;

use App\Models\CargaConsolidada\Contenedor;
use App\Models\Usuario;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cubicaje máximo del consolidado. Hasta definirlo, el portal de clientes usa 67 CBM.
 * El selector ofrece los tamaños de cotización y los de la reserva de China.
 */
class ContenedorCubicaje
{
    public const DEFAULT_CBM = 67.0;

    public const DIAS_AVISO = 7;

    /**
     * Cubicaje máximo de cada tipo. 40 HQ queda en 67 CBM, como el selector de cotización.
     *
     * @var array<string, float>
     */
    public const CBM_POR_TIPO = [
        '20 pies' => 27.0,
        '40 pies' => 57.0,
        'LCL' => 67.0,
        '20 GP' => 28.0,
        '20 ST' => 28.0,
        '40 NOR' => 67.0,
        '40 ST' => 67.0,
        '40 HQ' => 67.0,
    ];

    /**
     * Orden del selector: primero los tamaños de cotización, después los de China.
     *
     * @var array<int, string>
     */
    public const TIPOS_SELECTOR = [
        '20 pies',
        '40 pies',
        '40 HQ',
        'LCL',
        '20 GP',
        '20 ST',
        '40 NOR',
        '40 ST',
    ];

    public static function columnaLista(): bool
    {
        return Schema::hasColumn('carga_consolidada_contenedor', 'cubicaje_maximo');
    }

    /** @return array<int, array{label: string, value: string, cbm: float}> */
    public static function opciones(): array
    {
        $opciones = [];
        foreach (self::TIPOS_SELECTOR as $tipo) {
            $cbm = self::CBM_POR_TIPO[$tipo];
            $opciones[] = [
                'label' => $tipo.' · '.self::cbmTexto($cbm).' CBM',
                'value' => $tipo,
                'cbm' => $cbm,
            ];
        }

        return $opciones;
    }

    public static function cbmDeTipo(string $tipo): ?float
    {
        return self::CBM_POR_TIPO[$tipo] ?? null;
    }

    public static function maximo(Contenedor $contenedor): float
    {
        if (self::columnaLista()) {
            $guardado = $contenedor->getAttribute('cubicaje_maximo');
            if ($guardado !== null && (float) $guardado > 0) {
                return (float) $guardado;
            }
        }

        return self::DEFAULT_CBM;
    }

    public static function definido(Contenedor $contenedor): bool
    {
        if (!self::columnaLista()) {
            return false;
        }

        $guardado = $contenedor->getAttribute('cubicaje_maximo');

        return $guardado !== null && (float) $guardado > 0;
    }

    public static function puedeDefinir(Usuario $user): bool
    {
        $rol = trim((string) $user->getNombreGrupo());

        return $user->esJefeVentasOEquivalente()
            || in_array($rol, [
                Usuario::ROL_COTIZADOR,
                Usuario::ROL_COORDINACION,
                Usuario::ROL_ADMINISTRACION,
                'Admin',
            ], true);
    }

    /**
     * Contenedores abiertos a una semana o menos del cierre, todavía sin cubicaje definido.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function pendientes(int $organizacionId): array
    {
        if (!self::columnaLista()) {
            return [];
        }

        $hoy = Carbon::today();
        $limite = $hoy->copy()->addDays(self::DIAS_AVISO);

        $contenedores = Contenedor::query()
            ->where('organizacion_id', $organizacionId)
            ->where('empresa', '!=', 1)
            ->whereIn('estado_china', [Contenedor::CONTEDOR_PENDIENTE, 'RECIBIENDO'])
            ->whereNotNull('f_cierre')
            ->whereDate('f_cierre', '<=', $limite->toDateString())
            ->where(function ($query) {
                $query->whereNull('cubicaje_maximo')->orWhere('cubicaje_maximo', '<=', 0);
            })
            ->orderBy('f_cierre')
            ->get();

        $ids = $contenedores->pluck('id')->all();
        $cbm = self::cbmConfirmado($ids);

        return $contenedores->map(function (Contenedor $contenedor) use ($cbm, $hoy) {
            $cierre = Carbon::parse($contenedor->f_cierre)->startOfDay();
            $dias = (int) $hoy->diffInDays($cierre, false);

            return [
                'id' => (int) $contenedor->id,
                'carga' => (string) $contenedor->carga,
                'f_cierre' => $cierre->toDateString(),
                'dias_para_cierre' => $dias,
                'cbm_confirmado' => round((float) ($cbm[$contenedor->id] ?? 0), 2),
                'cubicaje_maximo' => self::maximo($contenedor),
                'tipo_contenedor' => $contenedor->tipo_contenedor ?: null,
            ];
        })->values()->all();
    }

    public static function definir(Contenedor $contenedor, string $tipo): Contenedor
    {
        $cbm = self::cbmDeTipo($tipo);
        if ($cbm === null) {
            throw new \InvalidArgumentException('El tipo de contenedor no es válido.');
        }

        $contenedor->tipo_contenedor = $tipo;
        if (self::columnaLista()) {
            $contenedor->cubicaje_maximo = $cbm;
        }
        $contenedor->save();

        return $contenedor->fresh() ?: $contenedor;
    }

    /** Cuando China elige el tipo en la reserva, el máximo del portal queda igual. */
    public static function sincronizarDesdeChina(int $contenedorId, ?string $tipo): void
    {
        $tipo = trim((string) $tipo);
        if ($tipo === '' || self::cbmDeTipo($tipo) === null || !self::columnaLista()) {
            return;
        }

        $contenedor = Contenedor::query()->withoutGlobalScopes()->find($contenedorId);
        if (!$contenedor) {
            return;
        }

        $contenedor->tipo_contenedor = $tipo;
        $contenedor->cubicaje_maximo = self::cbmDeTipo($tipo);
        $contenedor->save();
    }

    /**
     * @param  array<int, int|string>  $ids
     * @return array<int, float>
     */
    public static function cbmConfirmado(array $ids): array
    {
        if (!$ids) {
            return [];
        }

        return DB::table('contenedor_consolidado_cotizacion')
            ->whereIn('id_contenedor', $ids)
            ->whereNull('deleted_at')
            ->where('estado_cotizador', 'CONFIRMADO')
            ->select('id_contenedor', DB::raw('COALESCE(SUM(volumen), 0) as cbm_confirmado'))
            ->groupBy('id_contenedor')
            ->pluck('cbm_confirmado', 'id_contenedor')
            ->map(fn ($cbm) => (float) $cbm)
            ->all();
    }

    public static function progreso(float $cbmConfirmado, float $maximo): float
    {
        if ($maximo <= 0) {
            return 0.0;
        }

        return round(min(($cbmConfirmado / $maximo) * 100, 100), 2);
    }

    private static function cbmTexto(float $cbm): string
    {
        return rtrim(rtrim(number_format($cbm, 2, '.', ''), '0'), '.');
    }
}
