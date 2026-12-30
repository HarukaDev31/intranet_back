<?php

namespace App\Services\CargaConsolidada;

use App\Models\CargaConsolidada\Contenedor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Filtros de año, país, empresa, estado China y mes del listado de consolidados.
 * Cada filtro acepta varios valores (`anio[]=2026&anio[]=2027` o `anio=2026,2027`);
 * las facetas cuentan cada opción con los demás filtros aplicados.
 * El controlador solo llama a filtrar(): esto deja el listado filtrado y devuelve lo que pinta la barra.
 */
class ConsolidadoFiltrosService
{
    public const CLAVES = ['anio', 'id_pais', 'empresa', 'estado_china', 'mes'];

    /** Estados del filtro, en orden. */
    public const ESTADOS = ['PENDIENTE', 'RECIBIENDO', 'COMPLETADO', 'CERRADO'];

    /** Meses en orden de calendario (columna `mes` del consolidado). */
    public const MESES = ['ENERO', 'FEBRERO', 'MARZO', 'ABRIL', 'MAYO', 'JUNIO', 'JULIO', 'AGOSTO', 'SETIEMBRE', 'OCTUBRE', 'NOVIEMBRE', 'DICIEMBRE'];

    /** Etiquetas en inglés del Almacén China → valor guardado. */
    private const ESTADOS_ALIAS = ['WAITING' => 'PENDIENTE', 'RECEIVING' => 'RECIBIENDO', 'FINISH' => 'COMPLETADO'];

    /**
     * Estado que se muestra. COMPLETADO se ve como CERRADO con las 3 etapas de China listas (china_cerrado_at)
     * o si el consolidado cerró antes del control de etapas (china_billing.pendientes_desde): a esos nadie se las llena.
     */
    public static function estadoMostrado(Contenedor $contenedor): ?string
    {
        $estado = $contenedor->getAttribute('estado_china');
        $corte = self::corteEtapas();
        $cierre = strtotime((string) $contenedor->getAttribute('f_cierre'));
        $sinEtapas = $corte !== null && $estado === Contenedor::CONTEDOR_CERRADO && $cierre !== false && date('Y-m-d', $cierre) < $corte;

        return $contenedor->getAttribute('china_cerrado_at') || $sinEtapas ? Contenedor::ESTADO_CHINA_CERRADO : $estado;
    }

    /** La misma regla de estadoMostrado() para filtrar y contar. */
    public static function estadoMostradoSql(): string
    {
        $corte = self::corteEtapas();
        $sinEtapas = $corte === null ? '' : " OR (estado_china = 'COMPLETADO' AND DATE(f_cierre) < '{$corte}')";

        return "CASE WHEN china_cerrado_at IS NOT NULL{$sinEtapas} THEN 'CERRADO' ELSE estado_china END";
    }

    private static function corteEtapas(): ?string
    {
        $fecha = strtotime((string) config('china_billing.pendientes_desde', ''));

        return $fecha === false ? null : date('Y-m-d', $fecha);
    }

    /**
     * Aplica año, país, empresa y estado al listado y devuelve las opciones de la barra.
     *
     * @return array{facets: array<string, array<int, array{value: string, label: string, count: int}>>, total: int, anios: array<int, int>, empresas: array<int, string>, paises: array<int, array{label: string, value: string}>}
     */
    public function filtrar(Builder $query, Request $request): array
    {
        $seleccion = self::seleccion($request);
        $facetas = self::facetas($query, $seleccion);
        $total = (clone $query)->count();
        self::aplicar($query, $seleccion);

        return [
            'facets' => $facetas,
            'total' => $total,
            'anios' => array_map('intval', array_column($facetas['anio'], 'value')),
            'empresas' => array_column($facetas['empresa'], 'value'),
            'paises' => array_map(fn ($p) => ['label' => $p['label'], 'value' => $p['value']], $facetas['id_pais']),
        ];
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function seleccion(Request $request): array
    {
        $alias = ['anio' => 'year', 'id_pais' => 'pais', 'empresa' => 'company'];
        $seleccion = [];
        foreach (self::CLAVES as $clave) {
            $raw = $request->input($clave, isset($alias[$clave]) ? $request->input($alias[$clave]) : null);
            $valores = is_array($raw) ? $raw : explode(',', (string) $raw);
            $valores = array_values(array_unique(array_filter(
                array_map(fn ($v) => trim((string) $v), $valores),
                fn ($v) => $v !== '' && strtolower($v) !== 'todos'
            )));
            if ($clave === 'mes') {
                $valores = array_values(array_unique(array_map(fn ($v) => mb_strtoupper($v), $valores)));
            }
            if ($clave === 'estado_china') {
                $valores = array_values(array_unique(array_map(fn ($v) => self::ESTADOS_ALIAS[strtoupper($v)] ?? strtoupper($v), $valores)));
            }
            $seleccion[$clave] = $valores;
        }

        return $seleccion;
    }

    /**
     * @param  array<string, array<int, string>>  $seleccion
     */
    public static function aplicar(Builder $query, array $seleccion, ?string $excepto = null): Builder
    {
        foreach ($seleccion as $clave => $valores) {
            if ($clave === $excepto || $valores === []) {
                continue;
            }
            match ($clave) {
                'anio' => $query->where(function ($q) use ($valores) {
                    $anios = array_values(array_filter(array_map('intval', $valores), fn ($y) => $y >= 2000 && $y <= 2100));
                    $anios === [] ? $q->whereRaw('1 = 0') : $q->whereIn(DB::raw('YEAR(f_inicio)'), $anios);
                }),
                'id_pais' => $query->whereIn('id_pais', array_map('intval', $valores)),
                'empresa' => $query->whereIn(DB::raw('LOWER(TRIM(empresa))'), array_map(fn ($v) => mb_strtolower($v), $valores)),
                'estado_china' => $query->whereIn(DB::raw(self::estadoMostradoSql()), $valores),
                'mes' => $query->whereIn(DB::raw('UPPER(TRIM(mes))'), $valores),
                default => null,
            };
        }

        return $query;
    }

    /**
     * Opciones de cada filtro con su conteo, calculado con los demás filtros aplicados.
     *
     * @param  array<string, array<int, string>>  $seleccion
     * @return array<string, array<int, array{value: string, label: string, count: int}>>
     */
    public static function facetas(Builder $base, array $seleccion): array
    {
        $consulta = function (string $clave) use ($base, $seleccion) {
            $query = self::aplicar(clone $base, $seleccion, $clave);
            $query->getQuery()->orders = null;

            // Consultas agrupadas: se leen como filas planas (stdClass), no como modelos.
            return $query->without(['pais', 'tcYuan', 'paisFlag', 'organizacion'])->toBase();
        };

        $anios = $consulta('anio')->whereNotNull('f_inicio')
            ->selectRaw('YEAR(f_inicio) as valor, COUNT(*) as total')
            ->groupBy('valor')->orderByDesc('valor')->get()
            ->filter(fn ($r) => (int) $r->valor > 0)
            ->map(fn ($r) => ['value' => (string) $r->valor, 'label' => (string) $r->valor, 'count' => (int) $r->total])
            ->values()->all();

        $porPais = $consulta('id_pais')->where('id_pais', '>', 0)
            ->selectRaw('id_pais as valor, COUNT(*) as total')->groupBy('id_pais')->pluck('total', 'valor');
        $paises = $porPais->isEmpty() ? [] : DB::table('pais')->whereIn('ID_Pais', $porPais->keys()->all())
            ->orderBy('No_Pais')->get(['ID_Pais', 'No_Pais'])
            ->map(fn ($p) => ['value' => (string) $p->ID_Pais, 'label' => trim((string) $p->No_Pais), 'count' => (int) $porPais[$p->ID_Pais]])
            ->values()->all();

        $empresas = $consulta('empresa')->whereNotNull('empresa')->where('empresa', '!=', '')->where('empresa', '!=', '1')
            ->selectRaw('MIN(TRIM(empresa)) as valor, COUNT(*) as total')->groupBy(DB::raw('LOWER(TRIM(empresa))'))
            ->orderBy('valor')->get()
            ->map(fn ($r) => ['value' => (string) $r->valor, 'label' => (string) $r->valor, 'count' => (int) $r->total])
            ->values()->all();

        $porEstado = $consulta('estado_china')->selectRaw(self::estadoMostradoSql() . ' as valor, COUNT(*) as total')
            ->groupBy('valor')->pluck('total', 'valor');
        $estados = collect(self::ESTADOS)
            ->map(fn ($estado) => ['value' => $estado, 'label' => $estado, 'count' => (int) ($porEstado[$estado] ?? 0)])
            ->all();

        $meses = $consulta('mes')->whereNotNull('mes')->where('mes', '!=', '')
            ->selectRaw('UPPER(TRIM(mes)) as valor, COUNT(*) as total')->groupBy('valor')->get()
            ->map(fn ($r) => ['value' => (string) $r->valor, 'label' => (string) $r->valor, 'count' => (int) $r->total])
            ->sortBy(fn ($m) => self::ordenMes($m['value']))
            ->values()->all();

        return ['anio' => $anios, 'id_pais' => $paises, 'empresa' => $empresas, 'estado_china' => $estados, 'mes' => $meses];
    }

    /**
     * Lee la carga tal como se muestra en la tabla («CARGA CONSOLIDADA #24-2026», «#19A-2026», «24»):
     * en BD `carga` es el número, `parte` la letra y el año sale de `f_inicio`.
     *
     * @return array{numero: string, parte: string, anio: int|null}|null
     */
    public static function busquedaCarga(string $busqueda): ?array
    {
        $termino = trim((string) preg_replace('/^\s*(carga\s+consolidada|consolidado)?\s*#?\s*/iu', '', $busqueda));
        if (! preg_match('/^0*(\d+)\s*([a-z]?)\s*(?:-\s*(\d{4}))?$/i', $termino, $m)) {
            return null;
        }

        return [
            'numero' => $m[1],
            'parte' => strtoupper($m[2]),
            'anio' => isset($m[3]) ? (int) $m[3] : null,
        ];
    }

    /**
     * Filtra por la carga leída con busquedaCarga() (número exacto, parte y año si vienen).
     *
     * @param  array{numero: string, parte: string, anio: int|null}  $carga
     */
    public static function whereCarga(Builder $query, array $carga): Builder
    {
        $numero = $carga['numero'];

        return $query->where(function ($q) use ($numero, $carga) {
            $q->where(function ($n) use ($numero, $carga) {
                $n->where('carga', $numero)
                    ->orWhere('carga', 'LIKE', '%-' . $numero);
                if ($carga['parte'] !== '') {
                    $n->orWhere('carga', $numero . $carga['parte']);
                }
            });
            if ($carga['parte'] !== '') {
                $q->where(function ($p) use ($carga) {
                    $p->where('parte', $carga['parte'])->orWhere('carga', 'LIKE', '%' . $carga['parte']);
                });
            }
            if ($carga['anio'] !== null) {
                $q->whereYear('f_inicio', $carga['anio']);
            }
        });
    }

    /** Posición del mes en el calendario (SEPTIEMBRE = SETIEMBRE); los desconocidos van al final. */
    public static function ordenMes(string $mes): int
    {
        $mes = mb_strtoupper(trim($mes));
        $posicion = array_search($mes === 'SEPTIEMBRE' ? 'SETIEMBRE' : $mes, self::MESES, true);

        return $posicion === false ? 99 : (int) $posicion;
    }
}
