<?php

use App\Jobs\AnalyzeNutritionMealDraft;
use App\Models\NutritionConversation;
use App\Models\NutritionMealDraft;
use App\Models\NutritionMessage;
use App\Models\NutritionMetric;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config(['nutrition.photo_diary' => true, 'nutrition.bot_token' => '777:test', 'nutrition.openai_key' => 'test']);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 12:24:00', 'Europe/Moscow'));
    $this->profile = nutritionProfile(['telegram_user_id' => 101, 'main_chat_id' => -100500]);
    Http::preventStrayRequests();
});

it('keeps the previous question in conversation and reads visible rich message text', function () {
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9900]]),
        'api.openai.com/v1/responses' => Http::response(nutritionAiResponse('Когда именно возвращается голод?')),
    ]);

    conversationMessage(101, -100500, 1010, ['text' => 'Просто поболтаем :)']);
    conversationMessage(101, -100500, 1011, ['text' => 'Хочу есть всё время']);
    conversationMessage(101, -100500, 1011, ['text' => 'Хочу есть всё время']);
    conversationMessage(101, -100500, 1012, ['rich_message' => ['blocks' => [
        ['type' => 'heading', 'text' => 'Мои наблюдения'],
        ['type' => 'list', 'items' => [[
            'blocks' => [['type' => 'paragraph', 'text' => [['type' => 'bold', 'text' => 'Обед'], ' был позже обычного.']]],
        ]]],
    ]]]);

    $conversation = NutritionConversation::query()->sole();
    expect($conversation->messages()->where('direction', 'in')->count())->toBe(3)
        ->and($conversation->messages()->where('telegram_message_id', 1012)->sole()->content)->toBe("Мои наблюдения\nОбед был позже обычного.")
        ->and(NutritionMealDraft::query()->count())->toBe(0);
    $calls = Http::recorded()->pluck('0')->filter(fn ($request) => str_contains($request->url(), 'api.openai.com'))->values();
    expect($calls)->toHaveCount(2);
    $prompt = json_decode($calls[0]['input'][0]['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
    expect($prompt['message'])->toBe('Хочу есть всё время')
        ->and($prompt['conversation'][1]['text'])->toContain('Что хочешь обсудить?');
});

it('ends immediately with a command or a photo caption and expires after sixty idle minutes', function () {
    Queue::fake();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9900]])]);

    conversationMessage(101, -100500, 1020, ['text' => '/chat']);
    conversationMessage(101, -100500, 1021, ['caption' => 'Закончили, запиши это на обед', 'photo' => [['file_id' => 'lunch']]]);
    expect(NutritionConversation::query()->sole()->ended_at)->not->toBeNull()
        ->and(NutritionMealDraft::query()->sole()->target_type)->toBe('lunch');
    conversationMessage(101, -100500, 1022, ['text' => '/chat']);
    conversationMessage(101, -100500, 1023, ['text' => 'Вернёмся к дневнику']);
    expect(NutritionConversation::query()->latest('id')->first()->ended_at)->not->toBeNull();

    conversationMessage(101, -100500, 1024, ['text' => '/chat']);
    $this->travel(60)->minutes();
    conversationMessage(101, -100500, 1025, ['photo' => [['file_id' => 'after-timeout']]]);
    expect(NutritionMealDraft::query()->count())->toBe(2);
    Queue::assertPushed(AnalyzeNutritionMealDraft::class, 2);
});

it('chooses once for an album and only its owner can send the photos into the diary', function () {
    nutritionProfile(['telegram_user_id' => 102, 'main_chat_id' => -100500, 'is_admin' => false]);
    Queue::fake();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9900]])]);

    conversationMessage(101, -100500, 1030, ['text' => '/chat']);
    conversationMessage(101, -100500, 1031, ['media_group_id' => 'album', 'photo' => [['file_id' => 'p1']]]);
    conversationMessage(101, -100500, 1032, ['media_group_id' => 'album', 'photo' => [['file_id' => 'p2']]]);
    $photo = NutritionMessage::query()->where('telegram_message_id', 1031)->sole();
    expect(NutritionMessage::query()->where('kind', 'conversation_photo_prompt')->count())->toBe(1)
        ->and(NutritionMealDraft::query()->count())->toBe(0);

    conversationCallback(102, -100500, 'conv:photo_food:'.$photo->id);
    expect(NutritionMealDraft::query()->count())->toBe(0);
    conversationCallback(101, -100500, 'conv:photo_food:'.$photo->id);
    conversationCallback(101, -100500, 'conv:photo_food:'.$photo->id);
    conversationMessage(101, -100500, 1033, ['media_group_id' => 'album', 'photo' => [['file_id' => 'p3']]]);

    expect(NutritionMealDraft::query()->sole()->photos()->count())->toBe(3)
        ->and(NutritionConversation::query()->sole()->ended_at)->toBeNull();
    Queue::assertPushed(AnalyzeNutritionMealDraft::class, 3);
});

it('keeps conversations scoped to the participant chat and leaves numbers as conversation text', function () {
    nutritionProfile(['telegram_user_id' => 102, 'main_chat_id' => -100500, 'is_admin' => false]);
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9900]]),
        'api.openai.com/v1/responses' => Http::response(nutritionAiResponse('Давай обсудим.')),
    ]);

    conversationMessage(101, -100500, 1040, ['text' => '/chat']);
    conversationMessage(102, -100500, 1041, ['text' => '/chat']);
    conversationMessage(101, 101, 1042, ['text' => '/chat']);
    conversationMessage(101, -100500, 1043, ['text' => 'Число из группы 101']);
    conversationMessage(102, -100500, 1044, ['text' => 'Только 102']);
    conversationMessage(101, 101, 1045, ['text' => '3']);

    $calls = Http::recorded()->pluck('0')->filter(fn ($request) => str_contains($request->url(), 'api.openai.com'))->values();
    expect($calls)->toHaveCount(3);
    $privatePrompt = $calls[2]['input'][0]['content'][0]['text'];
    expect($privatePrompt)->not->toContain('Число из группы 101', 'Только 102')
        ->and(NutritionMetric::query()->count())->toBe(0);
});

it('uses Luna only for a diary ambiguity inside a conversation', function () {
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9900]]),
        'api.openai.com/v1/responses' => Http::response(nutritionAiResponse('Ты говоришь о завтраке?')),
        'api.openai.com/v1/decisions' => Http::response(['answers' => [[
            'type' => 'choice', 'choice' => 'add_food', 'probabilities' => [
                ['value' => 'add_food', 'probability' => 0.53],
                ['value' => 'continue_chat', 'probability' => 0.47],
            ],
        ]]]),
    ]);

    conversationMessage(101, -100500, 1050, ['text' => '/chat']);
    conversationMessage(101, -100500, 1051, ['text' => 'А яблоко сюда подходит?']);
    conversationMessage(101, -100500, 1052, ['text' => 'Добавь ещё яблоко']);

    $calls = Http::recorded()->pluck('0')->filter(fn ($request) => str_contains($request->url(), 'api.openai.com'))->values();
    expect($calls->map(fn ($request) => basename($request->url()))->all())->toBe(['responses', 'decisions'])
        ->and($calls[1]['input'])->toContain('Ты говоришь о завтраке?', 'Добавь ещё яблоко')
        ->and(NutritionMessage::query()->where('kind', 'conversation_choice')->count())->toBe(1)
        ->and(NutritionMealDraft::query()->count())->toBe(0);
});

it('discusses a selected photo without creating a diary draft', function () {
    Http::fake([
        'api.telegram.org/bot*/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'photos/test.jpg']]),
        'api.telegram.org/file/*' => Http::response('image bytes'),
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9900]]),
        'api.openai.com/v1/responses' => Http::response(nutritionAiResponse('Давай обсудим состав на фото.')),
    ]);

    conversationMessage(101, -100500, 1060, ['text' => '/chat']);
    conversationMessage(101, -100500, 1061, ['photo' => [['file_id' => 'photo-to-discuss']]]);
    $photo = NutritionMessage::query()->where('telegram_message_id', 1061)->sole();
    conversationCallback(101, -100500, 'conv:photo_talk:'.$photo->id);
    conversationCallback(101, -100500, 'conv:photo_talk:'.$photo->id);

    expect(NutritionMealDraft::query()->count())->toBe(0)
        ->and($photo->refresh()->meta['conversation_photo_processed'])->toBeTrue();
    $calls = Http::recorded()->pluck('0')->filter(fn ($request) => str_ends_with($request->url(), '/responses'))->values();
    expect($calls)->toHaveCount(1)
        ->and($calls[0]['input'][0]['content'][0]['type'])->toBe('input_image');
});
