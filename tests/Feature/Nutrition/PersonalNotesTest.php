<?php

use App\Models\NutritionMessage;
use App\Models\NutritionNote;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['nutrition.photo_diary' => true, 'nutrition.bot_token' => '777:test', 'nutrition.openai_key' => 'test']);
    $this->profile = nutritionProfile(['telegram_user_id' => 101, 'main_chat_id' => -100500]);
    Http::preventStrayRequests();
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 8800]]),
        'api.openai.com/v1/responses' => function ($request) {
            $answer = ($request['text']['format']['name'] ?? null) === 'personal_note'
                ? '{"note":"Замечал голод после завтрака."}'
                : 'Давай разберёмся, когда это происходит.';

            return Http::response(nutritionAiResponse($answer));
        },
    ]);
});

it('proposes a private note on exit and adds it to private context only after confirmation', function () {
    nutritionProfile(['telegram_user_id' => 102, 'main_chat_id' => -100500, 'is_admin' => false]);
    conversationMessage(101, -100500, 3010, ['text' => '/chat']);
    conversationMessage(101, -100500, 3011, ['text' => 'После завтрака снова хочется есть.']);
    conversationMessage(101, -100500, 3012, ['text' => '/diary']);

    $note = NutritionNote::query()->sole();
    expect($note->status)->toBe('draft')->and($note->conversation_id)->not->toBeNull();
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/sendMessage')
        && ($request['chat_id'] ?? null) === -100500 && str_contains($request['text'] ?? '', 'Замечал голод'));

    conversationCallback(102, 102, 'note:save:'.$note->id.':1');
    conversationCallback(101, -100500, 'note:save:'.$note->id.':1');
    expect($note->refresh()->status)->toBe('draft');

    conversationMessage(101, 101, 3013, ['text' => '/chat']);
    conversationMessage(101, 101, 3014, ['text' => 'Что мы обсуждаем?']);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/responses')
        && str_contains($request['input'][0]['content'][0]['text'] ?? '', 'Что мы обсуждаем?')
        && ! str_contains($request['input'][0]['content'][0]['text'], 'Замечал голод'));

    conversationMessage(101, 101, 3015, ['text' => '/notes']);
    conversationCallback(101, 101, 'note:show:'.$note->id.':1');
    conversationCallback(101, 101, 'note:save:'.$note->id.':1');
    conversationCallback(101, 101, 'note:save:'.$note->id.':1');
    expect($note->refresh()->status)->toBe('saved')->and($note->version)->toBe(2);

    conversationMessage(101, 101, 3016, ['text' => 'Давай продолжим вчерашнюю тему.']);
    conversationMessage(101, -100500, 3017, ['text' => '/chat']);
    conversationMessage(101, -100500, 3018, ['text' => 'И в группе поговорим']);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/responses')
        && str_contains($request['input'][0]['content'][0]['text'] ?? '', 'Давай продолжим')
        && str_contains($request['input'][0]['content'][0]['text'], 'Замечал голод'));
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/responses')
        && str_contains($request['input'][0]['content'][0]['text'] ?? '', 'И в группе поговорим')
        && ! str_contains($request['input'][0]['content'][0]['text'], 'Замечал голод'));
});

it('keeps one explicit note on Telegram redelivery and supports private correction and deletion', function () {
    conversationMessage(101, -100500, 3020, ['text' => 'Запомни, что я обедаю позже по пятницам']);
    conversationMessage(101, -100500, 3020, ['text' => 'Запомни, что я обедаю позже по пятницам']);
    $note = NutritionNote::query()->sole();
    expect($note->status)->toBe('draft')
        ->and(NutritionMessage::query()->where('telegram_message_id', 3020)->count())->toBe(1);

    conversationCallback(101, 101, 'note:edit:'.$note->id.':1');
    conversationMessage(101, 101, 3021, [
        'text' => 'По пятницам обедаю в 14:00.',
        'reply_to_message' => ['message_id' => 8800],
    ]);
    expect($note->refresh()->content)->toBe('По пятницам обедаю в 14:00.')
        ->and($note->status)->toBe('draft')
        ->and($note->version)->toBe(2);

    conversationCallback(101, 101, 'note:save:'.$note->id.':1');
    expect($note->refresh()->status)->toBe('draft');
    conversationCallback(101, 101, 'note:save:'.$note->id.':2');
    conversationCallback(101, 101, 'note:delete:'.$note->id.':3');
    expect($note->refresh()->status)->toBe('saved');
    conversationCallback(101, 101, 'note:discard:'.$note->id.':3');
    expect($note->refresh()->status)->toBe('discarded')->and($note->content)->toBe('');
});
