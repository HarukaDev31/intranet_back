<?php

namespace App\Services\Clientes;

use App\Models\CargaConsolidada\PagoConcept;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Arma los pasos del seguimiento de una importación (portal de clientes y app móvil).
 * No consulta la base: recibe los datos ya cargados.
 */
class SeguimientoImportacionService
{
    const COMPLETADO = 'COMPLETADO';
    const PENDIENTE = 'PENDIENTE';

    private const DESCRIPCION_BASE = 'La carga ha sido recibida en el almacén';

    /**
     * @param object $cotizacion monto, logistica_final, impuestos_final, cargo_entrega_pdf_firmado_url
     * @param object $contenedor fechas del contenedor (incluye f_cierre), carga, canal_control, naviera
     * @param Collection $pagos pagos de la cotización (id_concept, monto, status, payment_date, confirmation_date)
     * @param array|null $recepcion ['date' => ..., 'description' => ...] si hay inspección en almacén
     * @param bool $tieneDocumentosAduana archivos de aduana distintos de 'impuestos'
     * @param object|null $conformidadLima
     * @param object|null $conformidadProvincia
     * @param string $hoy Y-m-d
     * @return array<int, array<string, mixed>>
     */
    public function armar(
        $cotizacion,
        $contenedor,
        Collection $pagos,
        $recepcion,
        $tieneDocumentosAduana,
        $conformidadLima,
        $conformidadProvincia,
        $hoy
    ) {
        $pasos = $this->pasosBase();

        if ($recepcion) {
            $this->completar($pasos, 'carga_recibida', $recepcion['date']);
            $pasos['carga_recibida']['description'] = $recepcion['description'];
        }

        $logistica = (float) $cotizacion->logistica_final;
        $this->aplicarPago(
            $pasos,
            'pago_servicio',
            $pagos->where('id_concept', PagoConcept::CONCEPT_PAGO_LOGISTICA),
            $logistica > 0 ? $logistica : (float) $cotizacion->monto
        );

        if ($contenedor->lista_embarque_url) {
            $this->completar($pasos, 'llenado_de_contenedor', $contenedor->lista_embarque_uploaded_at);
        }

        $zarpo = false;
        if ($contenedor->fecha_zarpe) {
            $zarpo = $hoy >= (string) $contenedor->fecha_zarpe;
            if ($zarpo) {
                $pasos['zarpe']['status'] = self::COMPLETADO;
            }
            $pasos['zarpe']['date'] = $contenedor->fecha_zarpe;
            $pasos['zarpe']['description'] = "Naviera: " . $contenedor->naviera;

            $enTrayecto = date('Y-m-d', strtotime($contenedor->fecha_zarpe . ' + 2 days'));
            if ($hoy >= $enTrayecto) {
                $this->completar($pasos, 'en_trayecto', $enTrayecto);
                $pasos['en_trayecto']['description'] = "El contenedor va camino al puerto del Callao-Peru";
            }
        }

        if ($tieneDocumentosAduana) {
            $pasos['declaracion_aduanera']['status'] = self::COMPLETADO;
        }
        if ($contenedor->fecha_declaracion) {
            $pasos['declaracion_aduanera']['date'] = $contenedor->fecha_declaracion;
        }
        if ($tieneDocumentosAduana || $contenedor->fecha_declaracion) {
            $pasos['declaracion_aduanera']['description'] = "Canal control: " . $contenedor->canal_control . " Esperando Levante";
        }

        $this->aplicarPago(
            $pasos,
            'pago_tributos',
            $pagos->where('id_concept', PagoConcept::CONCEPT_PAGO_IMPUESTOS),
            (float) $cotizacion->impuestos_final
        );

        $this->aplicarArribo($pasos, $contenedor, $zarpo, $hoy);

        if ($contenedor->fecha_levante) {
            if ($hoy >= (string) $contenedor->fecha_levante) {
                $pasos['levante']['status'] = self::COMPLETADO;
            }
            $pasos['levante']['date'] = $contenedor->fecha_levante;
            $pasos['levante']['description'] = "Podemos retirar el contenedor de aduanas.";
        }

        if (ReglaEntregaImportacion::esHistorica($contenedor->carga, $contenedor->f_cierre)) {
            $this->completar($pasos, 'entregado', $contenedor->created_at);
        } else {
            if (!empty($cotizacion->cargo_entrega_pdf_firmado_url)) {
                $pasos['entregado']['status'] = self::COMPLETADO;
            }
            foreach ([$conformidadLima, $conformidadProvincia] as $conformidad) {
                if ($conformidad) {
                    $this->completar($pasos, 'entregado', $conformidad->created_at);
                }
            }
        }

        return array_values($pasos);
    }

    private function completar(array &$pasos, $key, $fecha)
    {
        $pasos[$key]['status'] = self::COMPLETADO;
        $pasos[$key]['date'] = $fecha;
    }

    private function aplicarPago(array &$pasos, $key, Collection $pagos, $montoEsperado)
    {
        if (round($montoEsperado, 2) <= 0 || $pagos->isEmpty()) {
            return;
        }
        if (round((float) $pagos->sum('monto'), 2) < round($montoEsperado, 2)) {
            return;
        }

        $ultimo = $pagos->last();
        if ($pagos->where('status', '!=', 'CONFIRMADO')->count() > 0) {
            $this->completar($pasos, $key, $ultimo->payment_date);
            $pasos[$key]['description'] = "Tu pago ha sido recibido, pero aún no ha sido confirmado";
        } else {
            $this->completar($pasos, $key, $ultimo->confirmation_date ?? $ultimo->payment_date);
            $pasos[$key]['description'] = "Tu pago ha sido confirmado exitosamente";
        }
    }

    /**
     * fecha_arribo (Documentación); si no hay, f_puerto del contenedor. f_puerto es planificada:
     * se muestra, pero no completa el paso si el contenedor aún no zarpó.
     */
    private function aplicarArribo(array &$pasos, $contenedor, $zarpo, $hoy)
    {
        $fecha = $contenedor->fecha_arribo;
        $planificada = false;
        if (!$fecha && $contenedor->f_puerto && strpos((string) $contenedor->f_puerto, '0000') !== 0) {
            $fecha = Carbon::parse($contenedor->f_puerto)->startOfDay();
            $planificada = true;
        }
        if (!$fecha) {
            return;
        }

        $pasos['arribo']['date'] = $fecha;
        $llego = $hoy >= (string) $fecha && (!$planificada || $zarpo);
        if ($llego) {
            $pasos['arribo']['status'] = self::COMPLETADO;
        }
        if ($llego || !$planificada) {
            $pasos['arribo']['description'] = "El contenedor ha llegado al puerto del Callao-Peru";
        }
    }

    /**
     * @return array<string, array<string, mixed>> pasos en el orden en que se muestran
     */
    private function pasosBase()
    {
        $nombres = [
            'carga_recibida' => 'Carga Recibida',
            'pago_servicio' => 'Pago 1: Servicio',
            'llenado_de_contenedor' => 'LLenado de contenedor',
            'zarpe' => 'Zarpe',
            'en_trayecto' => 'En Trayecto',
            'declaracion_aduanera' => 'Declaracion aduanera',
            'pago_tributos' => 'Pago 2: Tributos',
            'arribo' => 'Arribo',
            'levante' => 'Levante',
            'entregado' => 'Entregado',
        ];

        $pasos = [];
        foreach ($nombres as $key => $nombre) {
            $pasos[$key] = [
                'key' => $key,
                'name' => $nombre,
                'status' => self::PENDIENTE,
                'date' => '-',
                'description' => $key === 'llenado_de_contenedor' ? 'Almacen Yiwu' : self::DESCRIPCION_BASE,
            ];
        }

        return $pasos;
    }
}
