<?php

namespace App\Services\ChinaCaja;

use Carbon\CarbonImmutable;

/** CFG-26-0074: pendientes de Etapas en el Inicio de Ventas e Importaciones. */
class ContainerAreaPendingService
{
    public const SECTION_RESERVATION = 'Solicitud de reserva';

    public const SECTION_REPORT = 'Informe de llenado';

    public const SECTION_BL = 'Información del BL';

    /** La reserva se pide desde una semana antes del cierre. */
    private const RESERVATION_DAYS = 7;

    private const URGENT_DAYS = 2;

    public function __construct(private readonly ContainerAreaService $stages)
    {
    }

    /** @return list<string> */
    public static function sections(string $area): array
    {
        return $area === ContainerAreaRules::AREA_SALES ? [self::SECTION_RESERVATION, self::SECTION_REPORT] : [self::SECTION_BL];
    }

    /**
     * @param  array{area: string, organization_ids: array<int, int>}  $actor
     * @return list<array{section: string, kind: string, urgent: bool, tag: string, title: string, detail: string, to: string, count: int}>
     */
    public function list(array $actor): array
    {
        $pending = [];
        foreach ($this->stages->rows($actor['organization_ids']) as $row) {
            $items = $actor['area'] === ContainerAreaRules::AREA_SALES
                ? [$this->reservation($row), $this->typeChange($row), $this->report($row)]
                : [$this->bl($row)];
            array_push($pending, ...array_values(array_filter($items)));
        }
        usort($pending, fn (array $a, array $b) => $b['urgent'] <=> $a['urgent']);

        return $pending;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{section: string, kind: string, urgent: bool, tag: string, title: string, detail: string, to: string, count: int}|null
     */
    private function reservation(array $row): ?array
    {
        $days = $this->daysToClose($row['closing_on']);
        if ($row['closed'] || $row['reservation']['requested_type'] || $row['reservation']['confirmed'] || $days === null || $days > self::RESERVATION_DAYS) {
            return null;
        }

        return $this->item($row, self::SECTION_RESERVATION, 'Por solicitar', $days <= self::URGENT_DAYS, $this->closeTag($days), 'Solicitar reserva de contenedor',
            number_format((float) $row['sold_cbm'], 2).' CBM vendidos', 1);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{section: string, kind: string, urgent: bool, tag: string, title: string, detail: string, to: string, count: int}|null
     */
    private function typeChange(array $row): ?array
    {
        $reservation = $row['reservation'];
        if (!$reservation['changed_by_china'] || $reservation['change_seen']) {
            return null;
        }

        return $this->item($row, self::SECTION_RESERVATION, 'Aviso', false, 'Aviso', 'China reservó otro contenedor',
            'Solicitaste '.$reservation['requested_type'].', pero China reservó '.$reservation['container_type'], 1);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{section: string, kind: string, urgent: bool, tag: string, title: string, detail: string, to: string, count: int}|null
     */
    private function report(array $row): ?array
    {
        $documents = $row['documents'];
        if (!$documents['report_active'] || $documents['report_name']) {
            return null;
        }
        $due = $documents['report_due_at'] ? CarbonImmutable::parse($documents['report_due_at'])->setTimezone(BusinessHours::TIMEZONE)->format('d/m/Y H:i') : null;
        $tag = $due === null ? 'Por hacer' : ($documents['report_overdue'] ? 'Vencido ' : 'Vence ').$due;

        return $this->item($row, self::SECTION_REPORT, $documents['report_overdue'] ? 'Vencido' : 'Por subir', $documents['report_overdue'], $tag, 'Subir informe de llenado',
            number_format((float) $documents['loaded_percent'], 0).'% de la carga en Loaded', 3);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{section: string, kind: string, urgent: bool, tag: string, title: string, detail: string, to: string, count: int}|null
     */
    private function bl(array $row): ?array
    {
        $days = $this->daysToClose($row['closing_on']);
        if ($row['bl']['registered'] || $row['bl']['locked'] || $days === null) {
            return null;
        }

        return $this->item($row, self::SECTION_BL, 'Por completar', $days <= self::URGENT_DAYS, $this->closeTag($days), 'Completar información del BL',
            'Razón social, RUC y '.ContainerAreaRules::BL_PRODUCTS.' productos con HS Code', 2);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{section: string, kind: string, urgent: bool, tag: string, title: string, detail: string, to: string, count: int}
     */
    private function item(array $row, string $section, string $kind, bool $urgent, string $tag, string $title, string $detail, int $stage): array
    {
        return [
            'section' => $section, 'kind' => $kind, 'urgent' => $urgent, 'tag' => $tag, 'title' => $title, 'detail' => $row['label'].' · '.$detail,
            'to' => '/cargaconsolidada/'.($row['closed'] ? 'completados' : 'abiertos').'?etapas='.$row['id'].'&etapa='.$stage, 'count' => 1,
        ];
    }

    private function daysToClose(?string $closingOn): ?int
    {
        if ($closingOn === null) {
            return null;
        }
        $today = CarbonImmutable::now(BusinessHours::TIMEZONE)->toDateString();

        return (int) CarbonImmutable::parse($today)->diffInDays(CarbonImmutable::parse($closingOn), false);
    }

    private function closeTag(int $days): string
    {
        return match (true) {
            $days < 0 => 'Vencido',
            $days === 0 => 'Cierra hoy',
            $days === 1 => 'Cierra mañana',
            default => 'Cierra en '.$days.' días',
        };
    }
}
