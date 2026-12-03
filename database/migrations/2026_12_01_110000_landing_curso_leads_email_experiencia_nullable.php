<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CFG-26-0061: la landing de Curso de importación (CI y CI META) ya no pide correo ni experiencia importando.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('landing_curso_leads') || DB::getDriverName() !== 'mysql') {
            return;
        }
        DB::statement('ALTER TABLE landing_curso_leads MODIFY email VARCHAR(255) NULL');
        DB::statement("ALTER TABLE landing_curso_leads MODIFY experiencia_importando ENUM('si','no','poca') NULL");
    }

    public function down(): void
    {
        if (!Schema::hasTable('landing_curso_leads') || DB::getDriverName() !== 'mysql') {
            return;
        }
        DB::statement("UPDATE landing_curso_leads SET email = '' WHERE email IS NULL");
        DB::statement("UPDATE landing_curso_leads SET experiencia_importando = 'no' WHERE experiencia_importando IS NULL");
        DB::statement('ALTER TABLE landing_curso_leads MODIFY email VARCHAR(255) NOT NULL');
        DB::statement("ALTER TABLE landing_curso_leads MODIFY experiencia_importando ENUM('si','no','poca') NOT NULL");
    }
};
