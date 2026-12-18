<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddWebhookRecepcionToApiClients extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('api_clients', 'webhook_recepcion_url')) {
            Schema::table('api_clients', function (Blueprint $table) {
                $table->string('webhook_recepcion_url', 500)->nullable()->after('last_used_ip');
                $table->string('webhook_recepcion_secret', 64)->nullable()->after('webhook_recepcion_url');
            });
        }
    }

    public function down()
    {
        if (Schema::hasColumn('api_clients', 'webhook_recepcion_url')) {
            Schema::table('api_clients', function (Blueprint $table) {
                $table->dropColumn(['webhook_recepcion_url', 'webhook_recepcion_secret']);
            });
        }
    }
}
