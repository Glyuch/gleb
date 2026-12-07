<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nutrition_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained('nutrition_profiles')->cascadeOnDelete();
            $table->bigInteger('chat_id');
            $table->unsignedBigInteger('thread_id')->default(0);
            $table->timestamp('last_activity_at');
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->index(['profile_id', 'chat_id', 'thread_id', 'ended_at'], 'nutrition_conversation_scope');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nutrition_conversations');
    }
};
