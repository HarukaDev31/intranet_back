<?php

namespace Tests\Unit;

use App\Services\Clientes\ReglaEntregaImportacion;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\TestCase;

class ReglaEntregaImportacionTest extends TestCase
{
    private $resolverAnterior;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolverAnterior = Model::getConnectionResolver();

        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->bootEloquent();

        $schema = $capsule->getConnection()->getSchemaBuilder();
        $schema->create('cotizaciones_prueba', function ($table) {
            $table->integer('id');
            $table->integer('id_contenedor');
            $table->string('cargo_entrega_pdf_firmado_url')->nullable();
        });
        $schema->create('contenedores_prueba', function ($table) {
            $table->integer('id');
            $table->string('carga');
            $table->date('f_cierre')->nullable();
        });
        foreach (['lima', 'province'] as $destino) {
            $schema->create("consolidado_delivery_form_{$destino}_conformidad", function ($table) {
                $table->integer('id');
                $table->integer('id_cotizacion');
            });
        }

        $db = $capsule->getConnection();
        $db->table('contenedores_prueba')->insert([
            ['id' => 1, 'carga' => '20', 'f_cierre' => '2026-10-01'],
            ['id' => 2, 'carga' => '6', 'f_cierre' => '2025-05-01'],
            ['id' => 3, 'carga' => '1', 'f_cierre' => '2027-01-10'],
            ['id' => 4, 'carga' => '2', 'f_cierre' => null],
        ]);
        $db->table('cotizaciones_prueba')->insert([
            ['id' => 1, 'id_contenedor' => 1, 'cargo_entrega_pdf_firmado_url' => null], // solo Lima
            ['id' => 2, 'id_contenedor' => 1, 'cargo_entrega_pdf_firmado_url' => null], // solo provincia
            ['id' => 3, 'id_contenedor' => 1, 'cargo_entrega_pdf_firmado_url' => 'cargo.pdf'],
            ['id' => 4, 'id_contenedor' => 2, 'cargo_entrega_pdf_firmado_url' => null], // carga 6 de 2025
            ['id' => 5, 'id_contenedor' => 3, 'cargo_entrega_pdf_firmado_url' => null], // carga 1 de 2027
            ['id' => 6, 'id_contenedor' => 4, 'cargo_entrega_pdf_firmado_url' => ''],
        ]);
        // El id de la constancia no coincide con el de la cotización
        $db->table('consolidado_delivery_form_lima_conformidad')->insert(['id' => 90, 'id_cotizacion' => 1]);
        $db->table('consolidado_delivery_form_province_conformidad')->insert(['id' => 91, 'id_cotizacion' => 2]);
    }

    protected function tearDown(): void
    {
        if ($this->resolverAnterior) {
            Model::setConnectionResolver($this->resolverAnterior);
        } else {
            Model::unsetConnectionResolver();
        }
        parent::tearDown();
    }

    private function ids($metodo)
    {
        $query = CotizacionPrueba::query();
        ReglaEntregaImportacion::$metodo($query);

        return $query->orderBy('id')->pluck('id')->all();
    }

    public function test_entregadas_y_en_trayecto_no_se_cruzan_ni_se_pierde_ninguna()
    {
        $this->assertSame([1, 2, 3, 4], $this->ids('soloEntregadas'));
        $this->assertSame([5, 6], $this->ids('soloNoEntregadas'));
    }
}

class CotizacionPrueba extends Model
{
    protected $table = 'cotizaciones_prueba';

    public function contenedor()
    {
        return $this->belongsTo(ContenedorPrueba::class, 'id_contenedor');
    }
}

class ContenedorPrueba extends Model
{
    protected $table = 'contenedores_prueba';
}
