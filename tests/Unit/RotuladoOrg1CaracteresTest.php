<?php

namespace Tests\Unit;

use App\Services\CargaConsolidada\RotuladoPdfService;
use App\Support\Organizacion\SocioOplogistics;
use Tests\TestCase;

class RotuladoOrg1CaracteresTest extends TestCase
{
    /**
     * Caracteres que en la etiqueta salían como recuadros cuando DomPDF
     * pedía negrita y caía a DejaVu.
     *
     * @return array<int, string>
     */
    private function frases()
    {
        return array(
            '秘鲁',
            '公司',
            '联系人',
            '目的国',
            '货号',
            '这里写产品货号（多款式写每款货号和数量）',
            '装箱数',
            '净重',
            '毛重',
            '箱子规格',
            '供应商编号',
            'PERÚ',
            'PROBUSINESS',
            'HECHO EN CHINA',
            'PRO MUNDO COMEX S.A.C',
            'MAYS19-1',
            'PE-PRO',
        );
    }

    public function test_el_pdf_de_org1_contiene_los_caracteres_de_la_etiqueta()
    {
        $this->assertTrue(
            RotuladoPdfService::fontInstalled(),
            'Falta la fuente Noto Sans SC'
        );

        $service = new RotuladoPdfService();
        $html = $service->buildHtml('MARIA YSABEL CUBA ORE', 'MAYS19-1', '20', array(
            'organizacion_id' => 1,
            'company' => 'PRO MUNDO COMEX S.A.C',
            'pais_destino' => 'PERU',
            'iso2' => 'pe',
        ));
        $pdf = $service->renderPdf($html);

        $this->assertStringContainsString('NotoSansSC', $pdf);
        $this->assertSame(1, $this->paginasDelPdf($pdf), 'La cabecera y la etiqueta deben entrar en una hoja');
        $text = $this->textoDelPdf($pdf);
        foreach ($this->frases() as $frase) {
            $this->assertTrue(mb_strpos($text, $frase) !== false, 'Falta en el PDF: ' . $frase);
        }
    }

    public function test_org2_y_org3_usan_la_tarjeta_de_su_pais()
    {
        $service = new RotuladoPdfService();

        $ecuador = $service->buildHtml('CONTACTO', 'COD-1', '11', array(
            'organizacion_id' => 2,
            'company' => 'DAVID SAC',
            'pais_destino' => 'PERU',
            'iso2' => 'pe',
        ));
        $this->assertStringContainsString('ECU1-DAV', $ecuador);
        $this->assertStringContainsString('SOCIO', $ecuador);
        $this->assertStringContainsString('DAVID', $ecuador);
        $this->assertStringContainsString('#0455C3', $ecuador);
        $this->assertStringContainsString('ECUADOR', $ecuador);
        $this->assertStringContainsString('厄瓜多尔', $ecuador);

        $bolivia = $service->buildHtml('CONTACTO', 'COD-1', '11', array(
            'organizacion_id' => 3,
            'company' => 'GENUINO SAC',
            'pais_destino' => 'PERU',
            'iso2' => 'pe',
        ));
        $this->assertStringContainsString('>BOL2-GE<', $bolivia);
        $this->assertStringContainsString('GENUINO', $bolivia);
        $this->assertStringContainsString('#00AA4E', $bolivia);
        $this->assertStringContainsString('BOLIVIA', $bolivia);
        $this->assertStringContainsString('玻利维亚', $bolivia);

        $chile = $service->buildHtml('CONTACTO', 'CHL2-SEME1-1', '01', array(
            'organizacion_id' => 3,
            'company' => 'GENUINO SAC',
            'pais_destino' => 'CHILE',
            'iso2' => 'cl',
            'iso3' => 'CHL',
        ));
        $this->assertStringContainsString('>CHL2-GE<', $chile);
        $this->assertStringContainsString('GENUINO', $chile);
        $this->assertStringContainsString('#00887A', $chile);
        $this->assertStringNotContainsString('智利', $chile);
        $this->assertStringNotContainsString('<td class="flag-cell">', $chile);
        // Formato aprobado: franja delgada sin texto, sin fila «TO» ni «CHILE», encabezado más grande.
        $this->assertStringNotContainsString('<span class="banner-es">', $chile);
        $this->assertStringNotContainsString('class="col-label">TO ', $chile);
        $this->assertStringNotContainsString('CHILE', $chile);
        $this->assertStringContainsString('font-size: 54pt', $chile);
        $this->assertStringContainsString('.brand-num{font-size:48pt', $chile);
        $this->assertStringContainsString('CHL2-SEME1-1', $chile);
        $this->assertStringContainsString('class="col-label">TO ', $bolivia);
        $this->assertStringNotContainsString('.brand-num{font-size:48pt', $bolivia);
        $this->assertStringNotContainsString('BOLIVIA', $chile);

        SocioOplogistics::fijarCache(array(4 => false, 9 => true));
        $opl = $service->buildHtml('CONTACTO', 'ECU4-JUPE1-1', '01', array(
            'organizacion_id' => 9,
            'company' => 'OPLOGISTICS',
            'pais_destino' => 'ECUADOR',
            'iso2' => 'ec',
            'iso3' => 'ECU',
        ));
        $this->assertStringContainsString('>ECU4-OPL<', $opl);
        $this->assertStringContainsString('#D81B60', $opl);
        $this->assertStringContainsString('厄瓜多尔', $opl);
        $this->assertStringNotContainsString('DAVID', $opl);

        $otra = $service->buildHtml('CONTACTO', 'COD-1', '11', array(
            'organizacion_id' => 4,
        ));
        $this->assertStringNotContainsString('ECU1-DAV', $otra);
        $this->assertStringNotContainsString('{{sheet_color}}', $otra);
    }

    /**
     * DomPDF escribe el texto como UTF-16BE dentro de literales del content stream.
     *
     * @param string $pdf
     * @return string
     */
    private function textoDelPdf($pdf)
    {
        $decoded = '';
        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams)) {
            foreach ($streams[1] as $raw) {
                $try = @gzuncompress($raw);
                if ($try === false) {
                    $try = @gzinflate($raw);
                }
                $decoded .= ($try === false ? $raw : $try);
            }
        }

        $text = '';
        $len = strlen($decoded);
        for ($i = 0; $i < $len; $i++) {
            if ($decoded[$i] !== '(') {
                continue;
            }
            $bin = '';
            $i++;
            while ($i < $len) {
                $c = $decoded[$i];
                if ($c === '\\') {
                    $i++;
                    if ($i >= $len) {
                        break;
                    }
                    $n = $decoded[$i];
                    if ($n >= '0' && $n <= '7') {
                        $oct = $n;
                        for ($k = 0; $k < 2 && ($i + 1) < $len && $decoded[$i + 1] >= '0' && $decoded[$i + 1] <= '7'; $k++) {
                            $i++;
                            $oct .= $decoded[$i];
                        }
                        $bin .= chr(octdec($oct));
                    } else {
                        $esc = array('n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\x0C");
                        $bin .= isset($esc[$n]) ? $esc[$n] : $n;
                    }
                } elseif ($c === ')') {
                    break;
                } else {
                    $bin .= $c;
                }
                $i++;
            }
            if ($bin === '' || strlen($bin) > 400 || strlen($bin) % 2 !== 0) {
                continue;
            }
            $text .= mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE') . "\n";
        }

        return $text;
    }

    /**
     * @param string $pdf
     * @return int
     */
    private function paginasDelPdf($pdf)
    {
        preg_match_all('/\/Type\s*\/Page(?!s)/', $pdf, $pages);

        return count($pages[0]);
    }
}
