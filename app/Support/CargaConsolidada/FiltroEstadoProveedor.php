<?php

namespace App\Support\CargaConsolidada;

/**
 * Filtro «Estado Proveedor»: admite un estado o varios separados por coma («NC,R») o como arreglo.
 */
class FiltroEstadoProveedor
{
    private const SIN_FILTRO = ['todos', 'todas', 'all', 'todo'];

    /**
     * @param  mixed  $valor
     * @return array<int, string>  Vacío cuando no hay que filtrar.
     */
    public static function valores($valor): array
    {
        if (is_array($valor) && array_key_exists('value', $valor)) {
            $valor = $valor['value'];
        }
        $partes = is_array($valor) ? $valor : explode(',', (string) $valor);
        $estados = [];
        foreach ($partes as $parte) {
            $estado = is_scalar($parte) ? trim((string) $parte) : '';
            if ($estado !== '' && !in_array(strtolower($estado), self::SIN_FILTRO, true)) {
                $estados[] = $estado;
            }
        }

        return array_values(array_unique($estados));
    }
}
