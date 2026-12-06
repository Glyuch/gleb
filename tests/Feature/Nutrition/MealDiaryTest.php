<?php

use App\Models\NutritionMealDraft;
use App\Models\NutritionMealEntry;
use App\Models\NutritionMealPhoto;
use Illuminate\Database\UniqueConstraintViolationException;

it('stores multiple frames for one diary entry and rejects duplicate Telegram messages', function () {
    $profile = nutritionProfile();
    $timestamp = now()->timestamp;
    $entry = NutritionMealEntry::query()->create([
        'profile_id' => $profile->id, 'meal_date' => '2026-12-06', 'type' => 'snack',
        'eaten_timestamp' => $timestamp, 'composition' => [['name' => 'Гречка']],
    ]);
    $draft = NutritionMealDraft::query()->create([
        'profile_id' => $profile->id, 'chat_id' => -100500, 'eaten_timestamp' => $timestamp,
        'collect_until' => $timestamp, 'state' => 'confirmed', 'entry_id' => $entry->id,
    ]);
    foreach ([10, 11] as $messageId) {
        $draft->photos()->create([
            'entry_id' => $entry->id, 'chat_id' => -100500, 'message_id' => $messageId,
            'file_id' => 'test-photo', 'sent_timestamp' => $timestamp,
        ]);
    }

    expect($entry->photos()->count())->toBe(2)
        ->and($entry->refresh()->composition)->toBe([['name' => 'Гречка']]);

    expect(fn () => NutritionMealPhoto::query()->create($draft->photos()->first()->getAttributes()))
        ->toThrow(UniqueConstraintViolationException::class);
});
