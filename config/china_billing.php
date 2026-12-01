<?php

return [
    /*
     * PRY-26-0003: los consolidados cerrados en China desde esta fecha (f_cierre) aparecen en Operaciones
     * como «Por aprobar». Los cerrados antes no, para no llenar la lista con consolidados antiguos.
     * Vacío = todos.
     */
    'borradores_desde' => env('CHINA_BORRADORES_DESDE', '2026-09-01'),

    /*
     * PRY-26-0005: Estado de contenedores y pendientes del Inicio del Encargado China (Carga consolidada y Contenedores) solo desde el
     * Consolidado #20-2026 en adelante: consolidados con f_cierre desde esta fecha (#20-2026 cierra el 16/10/2026;
     * #18, #19A y #19B cierran en septiembre). Por fecha y no por número porque cada país tiene su numeración.
     * Vacío = todos.
     */
    'pendientes_desde' => env('CHINA_PENDIENTES_DESDE', '2026-10-01'),
];
