<?php

namespace Tests\Unit;

use App\Services\ChinaReception\ChinaBlGoods;
use PHPUnit\Framework\TestCase;

class ChinaBlGoodsTest extends TestCase
{
    public function test_lee_producto_y_hs_code_en_los_formatos_que_se_escriben(): void
    {
        $goods = ChinaBlGoods::parse("RADIATORS | 8708.91\n\nWATER PUMP - HS CODE 8413.30\r\nGENERADOR DIÉSEL 8502\nSILLA MODELO 20");

        $this->assertSame([
            ['name' => 'RADIATORS', 'hs_code' => '8708.91'],
            ['name' => 'WATER PUMP', 'hs_code' => '8413.30'],
            ['name' => 'GENERADOR DIÉSEL', 'hs_code' => '8502'],
            ['name' => 'SILLA MODELO 20', 'hs_code' => null],
        ], $goods);
    }

    public function test_esta_listo_con_consignatario_y_tres_productos_con_codigo(): void
    {
        $three = "A | 1111\nB | 2222\nC | 3333";
        $this->assertTrue(ChinaBlGoods::summary('ACME', $three)['ready']);
        $this->assertSame(['consignee'], ChinaBlGoods::summary(' ', $three)['missing']);
        $this->assertSame(['hs_codes'], ChinaBlGoods::summary('ACME', $three."\nD")['missing']);
        $this->assertSame(['consignee', 'goods'], ChinaBlGoods::summary(null, null)['missing']);
    }
}
