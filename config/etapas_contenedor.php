<?php

/** CFG-26-0074: Etapas del contenedor (Ventas, Importaciones y China). */
return [
    // Horas hábiles (lunes a viernes, sin feriados) que tiene Ventas para subir el informe de llenado.
    'informe_horas_habiles' => 48,

    // Feriados de Perú con fecha fija (mes-día). Jueves y Viernes Santo se calculan solos.
    'feriados' => ['01-01', '05-01', '06-07', '06-29', '07-23', '07-28', '07-29', '08-06', '08-30', '10-08', '11-01', '12-08', '12-09', '12-25'],

    // Feriados de un año puntual (AAAA-MM-DD), por ejemplo los que declara el Gobierno.
    'feriados_extra' => [],
];
