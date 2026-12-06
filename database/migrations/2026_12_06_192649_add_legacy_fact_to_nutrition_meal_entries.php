<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nutrition_meal_entries', function (Blueprint $table) {
            $table->boolean('legacy_fact')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('nutrition_meal_entries', function (Blueprint $table) {
            $table->dropColumn('legacy_fact');
        });
    }
};
