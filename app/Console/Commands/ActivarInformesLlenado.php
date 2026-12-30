<?php

namespace App\Console\Commands;

use App\Services\ChinaCaja\ContainerAreaService;
use Illuminate\Console\Command;

/** CFG-26-0074: anota cuándo la carga llegó al 80% en Loaded; desde ahí corren las 48 horas hábiles del informe. */
class ActivarInformesLlenado extends Command
{
    /**
     * @var string
     */
    protected $signature = 'etapas-contenedor:activar-informes';

    /**
     * @var string
     */
    protected $description = 'Activa el informe de llenado de los consolidados con el 80% de la carga en Loaded';

    public function handle(ContainerAreaService $stages): int
    {
        $this->info('Informes activados: '.$stages->activateReports().'.');

        return self::SUCCESS;
    }
}
