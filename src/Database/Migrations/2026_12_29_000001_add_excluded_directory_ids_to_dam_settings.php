<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['dam_role_settings', 'dam_api_key_settings'] as $name) {
            Schema::table($name, static function (Blueprint $table): void {
                $table->json('excluded_directory_ids')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['dam_role_settings', 'dam_api_key_settings'] as $name) {
            Schema::table($name, static function (Blueprint $table): void {
                $table->dropColumn('excluded_directory_ids');
            });
        }
    }
};
