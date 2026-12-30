<?php

namespace Tests\Unit;

use App\Services\ChinaCaja\BusinessHours;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** CFG-26-0074: plazo de 48 horas hábiles del informe de llenado. */
class BusinessHoursTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function deadlines(): array
    {
        return [
            'sin feriados' => ['2026-12-14 10:00', '2026-12-16 10:00'],
            'ejemplo de Meliza: Navidad y fin de semana' => ['2026-12-24 10:00', '2026-12-29 10:00'],
            'activado en sábado' => ['2026-12-19 15:00', '2026-12-23 00:00'],
            'Semana Santa 2027' => ['2027-03-24 09:00', '2027-03-30 09:00'],
            'Año Nuevo' => ['2026-12-31 18:00', '2027-01-05 18:00'],
        ];
    }

    #[DataProvider('deadlines')]
    public function test_vence_a_las_48_horas_habiles(string $from, string $due): void
    {
        $deadline = BusinessHours::deadline(CarbonImmutable::parse($from, 'America/Lima')->utc(), 48);
        $this->assertSame($due, $deadline->format('Y-m-d H:i'));
        $this->assertSame('America/Lima', $deadline->timezoneName);
    }

    public function test_feriado_extra_se_configura(): void
    {
        config(['etapas_contenedor.feriados_extra' => ['2026-12-15']]);
        $this->assertFalse(BusinessHours::isBusinessDay(CarbonImmutable::parse('2026-12-15', 'America/Lima')));
        $this->assertTrue(BusinessHours::isBusinessDay(CarbonImmutable::parse('2026-12-16', 'America/Lima')));
    }
}
