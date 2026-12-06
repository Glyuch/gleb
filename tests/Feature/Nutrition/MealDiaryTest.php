<?php

use App\Jobs\AnalyzeNutritionMealDraft;
use App\Jobs\EvaluateNutritionMealEntry;
use App\Jobs\ProcessNutritionUpdate;
use App\Models\NutritionMealDraft;
use App\Models\NutritionMealEntry;
use App\Models\NutritionMealPhoto;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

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

it('confirms an album then applies a separate follow-up command to a later photo of the same meal', function () {
    config(['nutrition.photo_diary' => true, 'nutrition.bot_token' => '777:test', 'nutrition.openai_key' => 'test']);
    $this->travelTo(CarbonImmutable::parse('2026-12-06 16:26:00', 'Europe/Moscow'));
    $profile = nutritionProfile(['telegram_user_id' => 101, 'main_chat_id' => -100500]);
    Queue::fake();
    fakeDiaryRequests();

    diaryPhoto(101, -100500, 1010, 'Полдник', 'album-1');
    diaryPhoto(101, -100500, 1011, '', 'album-1');
    diaryPhoto(101, -100500, 1011, '', 'album-1');
    $draft = NutritionMealDraft::query()->sole();
    expect($draft->photos()->count())->toBe(2)
        ->and(NutritionMealEntry::query()->count())->toBe(0);
    Queue::assertPushed(AnalyzeNutritionMealDraft::class, 2);

    $this->travel(4)->seconds();
    analyzeDiaryDraft($draft->refresh());
    expect($draft->refresh()->state)->toBe('ready')
        ->and(array_column($draft->proposed_items, 'name'))->toBe(['Гречка', 'Курица']);

    diaryText(101, -100500, 'Без соуса, добавь огурец', 1010);
    expect(array_column($draft->refresh()->proposed_items, 'name'))->toBe(['Гречка', 'Курица', 'Огурец']);
    $this->travel(25)->minutes();
    diaryCallback(101, -100500, $draft, 'ok');
    diaryCallback(101, -100500, $draft, 'ok');

    $entry = NutritionMealEntry::query()->sole();
    expect($entry->eatenAt($profile->tz())->format('H:i'))->toBe('16:26')
        ->and($entry->photos()->count())->toBe(2);

    $this->travel(2)->hours();
    diaryPhoto(101, -100500, 1012);
    diaryText(101, -100500, 'добавь в полдник');
    $later = NutritionMealDraft::query()->latest('id')->firstOrFail();
    expect($later->target_entry_id)->toBe($entry->id)->and($later->state)->toBe('collecting');

    analyzeDiaryDraft($later);
    diaryCallback(101, -100500, $later->refresh(), 'ok');
    $entry->refresh();
    expect(NutritionMealEntry::query()->count())->toBe(1)
        ->and($entry->photos()->count())->toBe(3)
        ->and($entry->eatenAt($profile->tz())->format('H:i'))->toBe('16:26')
        ->and(array_column($entry->composition, 'name'))->toBe(['Гречка', 'Курица', 'Огурец', 'Салат']);

    app()->call([(new EvaluateNutritionMealEntry($later->id, $entry->version)), 'handle']);
    expect($entry->refresh()->score)->toBe(8)->and($entry->evaluated_version)->toBe($entry->version);

    diaryText(101, -100500, 'Что я ел в полдник?');
    diaryText(101, -100500, '/today');
    Http::assertSent(fn ($request) => str_contains($request->url(), '/sendMessage')
        && str_contains($request['text'] ?? '', '16:26')
        && str_contains($request['text'] ?? '', 'Гречка, Курица, Огурец, Салат'));
    Http::assertSent(fn ($request) => str_contains($request->url(), '/sendMessage')
        && str_contains($request['text'] ?? '', 'План на сегодня')
        && str_contains($request['text'] ?? '', 'фото 3'));
});

it('keeps draft commands and confirmation scoped to the participant in a shared chat', function () {
    config(['nutrition.photo_diary' => true, 'nutrition.bot_token' => '777:test', 'nutrition.openai_key' => 'test']);
    nutritionProfile(['telegram_user_id' => 101, 'main_chat_id' => -100500]);
    nutritionProfile(['telegram_user_id' => 102, 'main_chat_id' => -100500, 'is_admin' => false]);
    Queue::fake();
    fakeDiaryRequests();
    diaryPhoto(101, -100500, 2010);
    diaryPhoto(101, -100500, 2011);
    $first = NutritionMealDraft::query()->oldest('id')->firstOrFail();
    $second = NutritionMealDraft::query()->latest('id')->firstOrFail();
    diaryText(101, -100500, 'добавь в полдник');
    expect($first->refresh()->target_explicit)->toBeFalse()
        ->and($second->refresh()->target_explicit)->toBeFalse();

    diaryText(101, -100500, 'добавь в полдник', 2010);
    expect($first->refresh()->target_type)->toBe('snack');
    analyzeDiaryDraft($second);
    diaryCallback(102, -100500, $second->refresh(), 'ok');
    expect(NutritionMealEntry::query()->count())->toBe(0);
});

function fakeDiaryRequests(): void
{
    Http::preventStrayRequests();
    Http::fake([
        'api.telegram.org/bot*/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'photos/test.jpg']]),
        'api.telegram.org/file/*' => Http::response('image bytes'),
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9000]]),
        'api.openai.com/*' => function ($request) {
            $input = $request['input'][0]['content'];
            $prompt = $input[array_key_last($input)]['text'];
            $count = count($input) - 1;
            if ($count > 0) {
                $foods = $count === 2 ? ['Гречка', 'Курица'] : ['Салат'];
                $payload = ['frames' => array_map(fn (string $food) => ['kind' => 'food', 'items' => [['name' => $food]], 'question' => null], $foods)];
            } elseif (str_contains($prompt, 'Поправь список')) {
                $payload = ['items' => [['name' => 'Гречка'], ['name' => 'Курица'], ['name' => 'Огурец']]];
            } else {
                $payload = ['feedback' => 'Разбор готов.', 'score' => 8, 'composition_ok' => true];
            }

            return Http::response(nutritionAiResponse(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
        },
    ]);
}

function diaryPhoto(int $from, int $chatId, int $messageId, string $caption = '', ?string $albumId = null): void
{
    (new ProcessNutritionUpdate(['message' => [
        'from' => ['id' => $from], 'chat' => ['id' => $chatId, 'type' => 'group'],
        'message_id' => $messageId, 'date' => now()->timestamp, 'caption' => $caption,
        'media_group_id' => $albumId, 'photo' => [['file_id' => 'photo-'.$messageId]],
    ]]))->handle();
}

function diaryText(int $from, int $chatId, string $text, ?int $reply = null): void
{
    (new ProcessNutritionUpdate(['message' => [
        'from' => ['id' => $from], 'chat' => ['id' => $chatId, 'type' => 'group'], 'text' => $text,
        'reply_to_message' => ['message_id' => $reply],
    ]]))->handle();
}

function diaryCallback(int $from, int $chatId, NutritionMealDraft $draft, string $action): void
{
    (new ProcessNutritionUpdate(['callback_query' => [
        'from' => ['id' => $from], 'id' => 'test-callback',
        'data' => 'diary:'.$action.':'.$draft->id.':'.$draft->version,
        'message' => ['chat' => ['id' => $chatId, 'type' => 'group']],
    ]]))->handle();
}

function analyzeDiaryDraft(NutritionMealDraft $draft): void
{
    app()->call([(new AnalyzeNutritionMealDraft($draft->id, $draft->media_revision)), 'handle']);
}
