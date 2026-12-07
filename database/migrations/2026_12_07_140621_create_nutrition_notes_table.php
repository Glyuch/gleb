<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nutrition_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained('nutrition_profiles')->cascadeOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained('nutrition_conversations')->nullOnDelete();
            $table->string('source_key', 80);
            $table->text('content');
            $table->string('status', 12)->default('draft');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['profile_id', 'source_key']);
            $table->index(['profile_id', 'status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nutrition_notes');
    }
};
