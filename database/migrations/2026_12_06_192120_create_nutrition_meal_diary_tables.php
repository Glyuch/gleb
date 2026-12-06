<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nutrition_meal_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained('nutrition_profiles');
            $table->foreignId('planned_meal_id')->nullable()->unique()->constrained('nutrition_meals');
            $table->date('meal_date');
            $table->string('type', 16);
            $table->unsignedBigInteger('eaten_timestamp');
            $table->json('composition');
            $table->unsignedInteger('version')->default(1);
            $table->unsignedTinyInteger('score')->nullable();
            $table->json('rating')->nullable();
            $table->text('feedback')->nullable();
            $table->unsignedInteger('evaluated_version')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['profile_id', 'meal_date', 'eaten_timestamp'], 'nutrition_diary_profile_date_idx');
        });

        Schema::create('nutrition_meal_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained('nutrition_profiles');
            $table->bigInteger('chat_id');
            $table->string('album_id', 64)->nullable();
            $table->foreignId('target_entry_id')->nullable()->constrained('nutrition_meal_entries');
            $table->foreignId('target_planned_meal_id')->nullable()->constrained('nutrition_meals');
            $table->foreignId('entry_id')->nullable()->constrained('nutrition_meal_entries');
            $table->foreignId('source_photo_id')->nullable();
            $table->string('target_type', 16)->nullable();
            $table->date('target_date')->nullable();
            $table->boolean('target_explicit')->default(false);
            $table->unsignedBigInteger('eaten_timestamp');
            $table->unsignedBigInteger('collect_until');
            $table->unsignedInteger('media_revision')->default(1);
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('target_version')->nullable();
            $table->string('state', 16)->default('collecting');
            $table->json('proposed_items')->nullable();
            $table->json('confirmed_items')->nullable();
            $table->string('question')->nullable();
            $table->boolean('editing')->default(false);
            $table->unsignedBigInteger('prompt_message_id')->nullable();
            $table->timestamps();
            $table->unique(['profile_id', 'chat_id', 'album_id'], 'nutrition_drafts_album_unique');
            $table->index(['profile_id', 'chat_id', 'state'], 'nutrition_drafts_chat_state_idx');
        });

        Schema::create('nutrition_meal_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('draft_id')->constrained('nutrition_meal_drafts');
            $table->foreignId('entry_id')->nullable()->constrained('nutrition_meal_entries');
            $table->bigInteger('chat_id');
            $table->unsignedBigInteger('message_id');
            $table->string('file_id');
            $table->unsignedBigInteger('sent_timestamp');
            $table->text('caption')->nullable();
            $table->json('observations')->nullable();
            $table->timestamps();
            $table->unique(['chat_id', 'message_id'], 'nutrition_photos_message_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nutrition_meal_photos');
        Schema::dropIfExists('nutrition_meal_drafts');
        Schema::dropIfExists('nutrition_meal_entries');
    }
};
