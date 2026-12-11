<?php

namespace Tests\Unit;

use App\Models\Grupo;
use App\Models\Usuario;
use App\Services\CargaConsolidada\Clientes\ExcelConfirmacionDocumentosService;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Protection;
use ReflectionMethod;
use Tests\TestCase;

class ExcelConfirmacionBloqueoClienteTest extends TestCase
{
    public function test_bloquea_codigo_y_nombre_y_deja_el_resto_editable(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $unlocked = ['protection' => ['locked' => Protection::PROTECTION_UNPROTECTED]];

        $sheet->getStyle('A1:L40')->applyFromArray($unlocked);
        $sheet->setCellValueExplicit('D5', 'NOMBRE COMPLETO:', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('E5', 'ANA LOPEZ', DataType::TYPE_STRING);
        $sheet->setCellValue('A2', '=UPPER($E$5)');
        $sheet->setCellValueExplicit('J13', 'CÓDIGO DE  PROVEEDOR (ROTULADO)', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('J14', 'MIAL20-1', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('G14', '5', DataType::TYPE_STRING);

        $service = new ExcelConfirmacionDocumentosService();
        $bloquear = new ReflectionMethod($service, 'bloquearCodigoYNombreCliente');
        $bloquear->setAccessible(true);
        $bloquear->invoke($service, $sheet, 'ANA LOPEZ', 20);

        $proteger = new ReflectionMethod($service, 'asegurarProteccionHoja');
        $proteger->setAccessible(true);
        $proteger->invoke($service, $sheet);

        $path = tempnam(sys_get_temp_dir(), 'excel-conf-lock-');
        $this->assertNotFalse($path);
        $xlsx = $path . '.xlsx';
        rename($path, $xlsx);
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($xlsx);

        $reloaded = IOFactory::load($xlsx);
        $out = $reloaded->getActiveSheet();
        @unlink($xlsx);

        $this->assertTrue($out->getProtection()->getSheet());
        $this->assertSame(Protection::PROTECTION_PROTECTED, $out->getStyle('E5')->getProtection()->getLocked());
        $this->assertSame(Protection::PROTECTION_PROTECTED, $out->getStyle('D5')->getProtection()->getLocked());
        $this->assertSame(Protection::PROTECTION_PROTECTED, $out->getStyle('J14')->getProtection()->getLocked());
        $this->assertSame(Protection::PROTECTION_PROTECTED, $out->getStyle('J13')->getProtection()->getLocked());
        $this->assertSame(Protection::PROTECTION_PROTECTED, $out->getStyle('A2')->getProtection()->getLocked());
        $this->assertSame(Protection::PROTECTION_UNPROTECTED, $out->getStyle('G14')->getProtection()->getLocked());
    }

    public function test_el_cliente_no_puede_editar_el_codigo_de_proveedor(): void
    {
        $this->assertFalse($this->usuarioConRol('Socio')->puedeEditarCodigoProveedor());
        $this->assertFalse($this->usuarioConRol('Cotizador')->puedeEditarCodigoProveedor());
        $this->assertTrue($this->usuarioConRol('Coordinación')->puedeEditarCodigoProveedor());
        $this->assertTrue($this->usuarioConRol('Jefe Importacion')->puedeEditarCodigoProveedor());
        $this->assertTrue($this->usuarioConRol('Contabilidad')->puedeEditarCodigoProveedor());
        $this->assertTrue($this->usuarioConRol('Administración')->puedeEditarCodigoProveedor());
    }

    private function usuarioConRol(string $rol): Usuario
    {
        $grupo = new Grupo();
        $grupo->No_Grupo = $rol;
        $usuario = new Usuario();
        $usuario->setRelation('grupo', $grupo);

        return $usuario;
    }
}
