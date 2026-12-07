<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nutrition_messages', function (Blueprint $table) {
            $table->foreignId('conversation_id')->nullable()->constrained('nutrition_conversations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('nutrition_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('conversation_id');
        });
    }
};
