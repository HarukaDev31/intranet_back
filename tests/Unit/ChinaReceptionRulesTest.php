<?php

namespace Tests\Unit;

use App\Exceptions\ChinaBillingException;
use App\Services\ChinaReception\ChinaReceptionRules;
use App\Services\ChinaReception\ChinaReceptionService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ChinaReceptionRulesTest extends TestCase
{
    public function test_el_total_suma_cajas_y_pallets(): void
    {
        $reception = ChinaReceptionRules::normalize([
            'qty_box' => '20', 'box_cbm' => '1,5', 'box_kg' => 100, 'qty_pallet' => 2,
            'pallets' => [$this->pallet(120, 100, 150, 300), $this->pallet(1.2, 1, 1.5, 250.5)],
        ]);

        $this->assertSame(120.0, $reception['pallets'][1]['length'], '1.2 m se guarda como 120 cm');
        $this->assertSame(
            ['qty_box_china' => 20.0, 'qty_pallet_china' => 2, 'cbm_total_china' => 5.1, 'peso_china' => 650.5],
            ChinaReceptionRules::totals($reception)
        );
    }

    public function test_con_peso_total_no_se_pide_peso_por_pallet(): void
    {
        $reception = ChinaReceptionRules::normalize(['qty_pallet' => 1, 'pallet_weight_total' => '480', 'pallets' => [$this->pallet(100, 100, 100, null)]]);

        $this->assertNull($reception['pallets'][0]['weight']);
        $this->assertSame(480.0, ChinaReceptionRules::totals($reception)['peso_china']);
        $this->assertSame([], ChinaReceptionRules::missing($reception, 1, 1));
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('invalid')]
    public function test_no_guarda_datos_incompletos(array $input): void
    {
        $this->expectException(ChinaBillingException::class);
        ChinaReceptionRules::normalize($input);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function invalid(): array
    {
        $full = ['length' => 100, 'width' => 100, 'height' => 100, 'weight' => 50];

        return [
            'menos medidas que pallets' => [['qty_pallet' => 2, 'pallets' => [$full]]],
            'mas medidas que pallets' => [['qty_pallet' => 1, 'pallets' => [$full, $full]]],
            'pallet sin alto' => [['qty_pallet' => 1, 'pallets' => [['height' => 0] + $full]]],
            'pallet sin peso' => [['qty_pallet' => 1, 'pallets' => [['weight' => ''] + $full]]],
            'peso total en cero' => [['qty_pallet' => 1, 'pallet_weight_total' => 0, 'pallets' => [$full]]],
            'pallets con decimales' => [['qty_pallet' => 1.5, 'pallets' => [$full]]],
            'mas de 99 pallets' => [['qty_pallet' => 100, 'pallets' => array_fill(0, 100, $full)]],
            'numero negativo' => [['qty_box' => -1]],
            'texto' => [['box_cbm' => 'abc']],
        ];
    }

    public function test_lo_que_falta_para_completar(): void
    {
        $empty = ChinaReceptionRules::resolve(['qty_box' => 0, 'qty_pallet' => 0, 'cbm' => 0, 'kg' => 0], null, []);
        $boxes = ChinaReceptionRules::resolve(['qty_box' => 5, 'qty_pallet' => 0, 'cbm' => 0.4, 'kg' => 0], null, []);
        $pallets = ChinaReceptionRules::resolve(['qty_box' => 0, 'qty_pallet' => 2, 'cbm' => 3, 'kg' => 200], null, []);

        $this->assertSame(['packages', 'documents', 'photos'], ChinaReceptionRules::missing($empty, 0, 0));
        $this->assertSame(['kg', 'photos'], ChinaReceptionRules::missing($boxes, 1, 0));
        $this->assertSame(['pallets'], ChinaReceptionRules::missing($pallets, 1, 1));
    }

    public function test_si_el_total_cambia_en_otra_pantalla_las_cajas_se_recalculan(): void
    {
        $detail = ['box_cbm' => 0.345, 'box_kg' => 10.0, 'pallet_weight_total' => null];
        $pallets = [['length' => 100.0, 'width' => 100.0, 'height' => 100.0, 'weight' => 50.0]];

        // 1.345 guardado como 1.35 en una columna de 2 decimales: es el mismo dato.
        $same = ChinaReceptionRules::resolve(['qty_box' => 3, 'qty_pallet' => 1, 'cbm' => 1.35, 'kg' => 60], $detail, $pallets);
        $edited = ChinaReceptionRules::resolve(['qty_box' => 3, 'qty_pallet' => 1, 'cbm' => 2.5, 'kg' => 40], $detail, $pallets);

        $this->assertSame([0.345, 10.0], [$same['box_cbm'], $same['box_kg']]);
        $this->assertSame([1.5, 0.0], [$edited['box_cbm'], $edited['box_kg']]);
    }

    public function test_el_cliente_se_completa_solo_con_todos_sus_proveedores(): void
    {
        $this->assertTrue(ChinaReceptionService::customerComplete([1 => [], 2 => []]));
        $this->assertFalse(ChinaReceptionService::customerComplete([1 => [], 2 => ['photos']]));
        $this->assertFalse(ChinaReceptionService::customerComplete([]));
    }

    /** @return array<string, float|int|null> */
    private function pallet(float $length, float $width, float $height, ?float $weight): array
    {
        return ['length' => $length, 'width' => $width, 'height' => $height, 'weight' => $weight];
    }
}
