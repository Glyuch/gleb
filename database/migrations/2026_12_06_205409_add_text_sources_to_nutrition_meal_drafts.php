<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nutrition_meal_drafts', function (Blueprint $table) {
            $table->unsignedBigInteger('text_message_id')->nullable();
            $table->unsignedSmallInteger('text_report_index')->nullable();
            $table->boolean('target_addition')->default(false);
            $table->unique(['profile_id', 'chat_id', 'text_message_id', 'text_report_index'], 'nutrition_drafts_text_unique');
        });
    }

    public function down(): void
    {
        Schema::table('nutrition_meal_drafts', function (Blueprint $table) {
            $table->dropUnique('nutrition_drafts_text_unique');
            $table->dropColumn(['text_message_id', 'text_report_index', 'target_addition']);
        });
    }
};
