<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('games_keys', function (Blueprint $table) {
            $table->string('maxapigames_agent_code')->nullable();
            $table->string('maxapigames_agent_token')->nullable();
            $table->string('maxapigames_agent_secret')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('games_keys', function (Blueprint $table) {
            $table->dropColumn([
                'maxapigames_agent_code',
                'maxapigames_agent_token',
                'maxapigames_agent_secret',
            ]);
        });
    }
};
