<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gateways', function (Blueprint $table) {
            $table->string('pixup_uri')->nullable()->default('https://api.pixupbr.com/v2/');
            $table->string('pixup_client_id')->nullable();
            $table->string('pixup_client_secret')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gateways', function (Blueprint $table) {
            $table->dropColumn([
                'pixup_uri',
                'pixup_client_id',
                'pixup_client_secret',
            ]);
        });
    }
};
