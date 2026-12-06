<?php

use App\Jobs\ProcessNutritionUpdate;
use App\Models\NutritionMeal;
use App\Models\NutritionMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    config([
        'nutrition.chat_id' => 123,
        'nutrition.bot_token' => '8640397639:TESTTOKEN',
        'nutrition.openai_key' => 'test-key',
        'nutrition.models.vision' => 'gpt-5.4-mini',
        'nutrition.models.chat' => 'gpt-5.4',
    ]);

    Http::preventStrayRequests();
    Http::fake([
        'api.telegram.org/bot*/getFile*' => Http::response(['ok' => true, 'result' => ['file_path' => 'photos/x.jpg']]),
        'api.telegram.org/file/*' => Http::response('BINARYIMAGE'),
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        'api.openai.com/*' => Http::response(nutritionAiResponse('Идеально! 🙌🏼')),
    ]);
});

it('ignores a foreign sender in a group without any outgoing message or inbound record', function () {
    nutritionProfile(['telegram_user_id' => 777]);

    (new ProcessNutritionUpdate(['message' => [
        'from' => ['id' => 999],
        'chat' => ['id' => -100500, 'type' => 'supergroup'],
        'text' => 'привет',
    ]]))->handle();

    Http::assertNothingSent();
    expect(NutritionMessage::count())->toBe(0);
});

it('sends the invite prompt to a foreign sender in a private chat', function () {
    nutritionProfile(['telegram_user_id' => 777]);

    (new ProcessNutritionUpdate(['message' => [
        'from' => ['id' => 999],
        'chat' => ['id' => 999, 'type' => 'private'],
        'text' => 'привет',
    ]]))->handle();

    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/sendMessage')
            && $request['chat_id'] == 999
            && str_contains($request['text'], 'персональный бот');
    });
    expect(NutritionMessage::count())->toBe(0);
});

it('handles /today from the owner in a group and replies into the source chat', function () {
    nutritionProfile(['telegram_user_id' => 777]);
    $this->travelTo(CarbonImmutable::create(2026, 7, 13, 11, 30, 0, 'Europe/Moscow'));

    (new ProcessNutritionUpdate(['message' => [
        'from' => ['id' => 777],
        'chat' => ['id' => -100500, 'type' => 'supergroup'],
        'message_id' => 5,
        'text' => '/today',
    ]]))->handle();

    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/sendMessage')
            && $request['chat_id'] == -100500
            && str_contains($request['text'], 'Обед');
    });

    $msg = NutritionMessage::query()->where('direction', 'in')->first();
    expect($msg)->not->toBeNull()
        ->and($msg->kind)->toBe('command')
        ->and($msg->meta['chat_id'])->toBe(-100500);
});

it('welcomes the group and logs when the owner adds the bot via new_chat_members', function () {
    nutritionProfile(['telegram_user_id' => 777]);
    Log::spy();

    (new ProcessNutritionUpdate(['message' => [
        'from' => ['id' => 777],
        'chat' => ['id' => -100777, 'type' => 'supergroup'],
        'new_chat_members' => [
            ['id' => 111, 'is_bot' => false],
            ['id' => 8640397639, 'is_bot' => true, 'username' => 'gleb_nutri_bot'],
        ],
    ]]))->handle();

    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/sendMessage')
            && $request['chat_id'] == -100777
            && str_contains($request['text'], 'нутрициолог');
    });
    Log::shouldHaveReceived('info')
        ->withArgs(fn ($message) => $message === 'nutrition: added to chat')
        ->once();
});

it('stays silent when a foreign user adds the bot to a group while the owner exists', function () {
    nutritionProfile(['telegram_user_id' => 777]);
    Log::spy();

    (new ProcessNutritionUpdate(['message' => [
        'from' => ['id' => 999],
        'chat' => ['id' => -100999, 'type' => 'supergroup'],
        'new_chat_members' => [
            ['id' => 8640397639, 'is_bot' => true, 'username' => 'gleb_nutri_bot'],
        ],
    ]]))->handle();

    Http::assertNothingSent();
    expect(NutritionMessage::count())->toBe(0);
    Log::shouldNotHaveReceived('info', fn ($message) => $message === 'nutrition: added to chat');
});

it('welcomes the group in bootstrap mode when no profiles exist yet', function () {
    Log::spy();

    (new ProcessNutritionUpdate(['message' => [
        'from' => ['id' => 999],
        'chat' => ['id' => -100777, 'type' => 'supergroup'],
        'new_chat_members' => [
            ['id' => 8640397639, 'is_bot' => true, 'username' => 'gleb_nutri_bot'],
        ],
    ]]))->handle();

    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/sendMessage')
            && $request['chat_id'] == -100777
            && str_contains($request['text'], 'нутрициолог');
    });
    Log::shouldHaveReceived('info')
        ->withArgs(fn ($message) => $message === 'nutrition: added to chat')
        ->once();
});

it('ignores a new_chat_members event that does not include the bot', function () {
    nutritionProfile(['telegram_user_id' => 777]);

    (new ProcessNutritionUpdate(['message' => [
        'chat' => ['id' => -100777, 'type' => 'supergroup'],
        'from' => ['id' => 777],
        'new_chat_members' => [['id' => 555, 'is_bot' => false]],
    ]]))->handle();

    Http::assertNothingSent();
    expect(NutritionMessage::count())->toBe(0);
});

it('handles a callback from the owner in a group and replies into the group', function () {
    nutritionProfile(['telegram_user_id' => 777]);
    $this->travelTo(CarbonImmutable::create(2026, 7, 13, 11, 30, 0, 'Europe/Moscow'));

    (new ProcessNutritionUpdate(['callback_query' => [
        'id' => 'cb1',
        'from' => ['id' => 777],
        'data' => 'ate:lunch',
        'message' => ['chat' => ['id' => -100500, 'type' => 'supergroup'], 'message_id' => 7],
    ]]))->handle();

    expect(NutritionMeal::query()->where('type', 'lunch')->value('status'))->toBe('eaten');
    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/sendMessage')
            && $request['chat_id'] == -100500
            && str_contains($request['text'], 'Обед');
    });
    Http::assertSent(fn ($request) => str_contains($request->url(), '/answerCallbackQuery'));
});

it('replies the checkup into the source group chat on /checkup', function () {
    nutritionProfile(['telegram_user_id' => 777]);

    (new ProcessNutritionUpdate(['message' => [
        'from' => ['id' => 777],
        'chat' => ['id' => -100500, 'type' => 'supergroup'],
        'message_id' => 9,
        'text' => '/checkup',
    ]]))->handle();

    // ИИ в этом фейке отвечает не-JSON текстом → уходит сырой ответ, и именно в группу.
    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/sendMessage')
            && $request['chat_id'] == -100500
            && str_contains($request['text'], 'Глеб, идеально');
    });
});

it('answers in the main group while keeping questionnaire answers in direct messages', function () {
    $profile = nutritionProfile([
        'telegram_user_id' => 777,
        'main_chat_id' => -100500,
        'status' => 'onboarding',
    ]);

    (new ProcessNutritionUpdate(['message' => [
        'from' => ['id' => 777],
        'chat' => ['id' => -100500, 'type' => 'group'],
        'text' => 'Какой ужин подойдёт сегодня?',
    ]]))->handle();

    expect($profile->fresh()->waiting('onboarding_answers'))->toBeNull()
        ->and(NutritionMessage::query()->where('direction', 'in')->count())->toBe(1);
    Http::assertSent(fn ($request) => str_contains($request->url(), '/sendMessage')
        && $request['chat_id'] === -100500);

    (new ProcessNutritionUpdate(['message' => [
        'from' => ['id' => 777],
        'chat' => ['id' => 777, 'type' => 'private'],
        'text' => 'Глеб, хочу больше энергии.',
    ]]))->handle();

    expect($profile->fresh()->waiting('onboarding_step'))->toBe(2);
    Http::assertSent(fn ($request) => str_contains($request->url(), '/sendMessage')
        && $request['chat_id'] === 777);
});

it('keeps the two group members separate and handles direct messages on the same profile', function () {
    $owner = nutritionProfile(['telegram_user_id' => 777, 'main_chat_id' => -100500]);
    $brother = nutritionProfile(['telegram_user_id' => 888, 'main_chat_id' => -100500, 'is_admin' => false]);

    foreach ([[777, -100500, 'group'], [888, -100500, 'group'], [888, 888, 'private']] as [$user, $chat, $type]) {
        (new ProcessNutritionUpdate(['message' => [
            'from' => ['id' => $user],
            'chat' => ['id' => $chat, 'type' => $type],
            'text' => '/today',
        ]]))->handle();
    }

    expect(NutritionMessage::query()->where('direction', 'in')->orderBy('id')->pluck('profile_id')->all())
        ->toBe([$owner->id, $brother->id, $brother->id]);

    $chats = Http::recorded()
        ->filter(fn (array $pair) => str_contains($pair[0]->url(), '/sendMessage'))
        ->map(fn (array $pair) => $pair[0]['chat_id'])->values()->all();
    expect($chats)->toBe([-100500, -100500, 888]);
});

it('keeps questionnaire completion and program start out of the group while onboarding', function () {
    $profile = nutritionProfile([
        'telegram_user_id' => 777,
        'main_chat_id' => -100500,
        'status' => 'onboarding',
        'program_started_on' => null,
    ]);

    foreach (['onboard:skip', 'program:start'] as $action) {
        (new ProcessNutritionUpdate(['callback_query' => [
            'id' => $action,
            'from' => ['id' => 777],
            'data' => $action,
            'message' => ['chat' => ['id' => -100500, 'type' => 'group']],
        ]]))->handle();
    }

    expect($profile->refresh()->status)->toBe('onboarding')
        ->and($profile->program_started_on)->toBeNull();
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'api.openai.com'));
});
