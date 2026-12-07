<?php

use App\Actions\Nutrition\HandleMealDraft;
use App\Jobs\AnalyzeNutritionMealDraft;
use App\Jobs\EvaluateNutritionMealEntry;
use App\Jobs\ProcessNutritionUpdate;
use App\Models\NutritionMeal;
use App\Models\NutritionMealDraft;
use App\Models\NutritionMealEntry;
use App\Models\NutritionMealPhoto;
use App\Models\NutritionMetric;
use App\Support\Nutrition\MealDiary;
use App\Support\Nutrition\Planner;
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

function fakeDiaryRequests(string $kind = 'food'): void
{
    Http::preventStrayRequests();
    Http::fake([
        'api.telegram.org/bot*/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'photos/test.jpg']]),
        'api.telegram.org/file/*' => Http::response('image bytes'),
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9000]]),
        'api.openai.com/*' => function ($request) use ($kind) {
            $input = $request['input'][0]['content'];
            $prompt = $input[array_key_last($input)]['text'];
            $count = count($input) - 1;
            if ($count > 0 && $kind === 'steps') {
                $payload = ['frames' => [['kind' => 'steps', 'steps' => 8120]]];
            } elseif ($count > 0 && $kind === 'uncertain') {
                $payload = ['frames' => [[
                    'kind' => 'food', 'items' => [['name' => 'Печенье'], ['name' => 'Фрукт']],
                    'uncertainty' => ['field' => 'product', 'subject' => 'фрукт'],
                ]]];
            } elseif ($count > 0) {
                $foods = $count === 2 ? ['Гречка', 'Курица'] : ['Салат'];
                $payload = ['frames' => array_map(fn (string $food) => ['kind' => 'food', 'items' => [['name' => $food]], 'question' => null], $foods)];
            } elseif ($kind === 'uncertain' && str_contains($prompt, 'Это груша')) {
                $payload = ['items' => [['name' => 'Печенье'], ['name' => 'Груша', 'preparation' => 'свежая']]];
            } elseif (str_contains($prompt, 'только огурец')) {
                $payload = ['items' => [['name' => 'Огурец']]];
            } elseif (str_contains($prompt, 'Поправь список')) {
                $payload = ['items' => [['name' => 'Гречка'], ['name' => 'Курица'], ['name' => 'Огурец']]];
            } else {
                $payload = ['feedback' => 'Разбор готов.', 'score' => 8, 'composition_ok' => true];
            }

            return Http::response(nutritionAiResponse(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
        },
    ]);
}

function diaryPhoto(int $from, int $chatId, int $messageId, string $caption = '', ?string $albumId = null, ?int $reply = null): void
{
    (new ProcessNutritionUpdate(['message' => [
        'from' => ['id' => $from], 'chat' => ['id' => $chatId, 'type' => 'group'],
        'message_id' => $messageId, 'date' => now()->timestamp, 'caption' => $caption,
        'media_group_id' => $albumId, 'reply_to_message' => ['message_id' => $reply], 'photo' => [['file_id' => 'photo-'.$messageId]],
    ]]))->handle();
}

function diaryText(int $from, int $chatId, string $text, ?int $reply = null, ?int $messageId = null): void
{
    (new ProcessNutritionUpdate(['message' => [
        'from' => ['id' => $from], 'chat' => ['id' => $chatId, 'type' => 'group'], 'date' => now()->timestamp, 'message_id' => $messageId, 'text' => $text,
        'reply_to_message' => ['message_id' => $reply],
    ]]))->handle();
}

function diaryCallback(int $from, int $chatId, NutritionMealDraft $draft, string $action, ?string $argument = null): void
{
    (new ProcessNutritionUpdate(['callback_query' => [
        'from' => ['id' => $from], 'id' => 'test-callback',
        'data' => 'diary:'.$action.':'.$draft->id.':'.$draft->version.($argument === null ? '' : ':'.$argument),
        'message' => ['chat' => ['id' => $chatId, 'type' => 'group']],
    ]]))->handle();
}

function analyzeDiaryDraft(NutritionMealDraft $draft): void
{
    app()->call([(new AnalyzeNutritionMealDraft($draft->id, $draft->media_revision)), 'handle']);
}

it('moves a confirmed photo into a legacy meal on confirmation without shifting the old time', function () {
    config(['nutrition.photo_diary' => true, 'nutrition.bot_token' => '777:test', 'nutrition.openai_key' => 'test']);
    $this->travelTo(CarbonImmutable::parse('2026-12-06 22:30:00', 'Europe/Moscow'));
    $profile = nutritionProfile(['telegram_user_id' => 101, 'main_chat_id' => -100500]);
    $slot = NutritionMeal::query()->create([
        'profile_id' => $profile->id, 'date' => $profile->now()->toDateString(),
        'status' => 'eaten', 'type' => 'snack', 'eaten_at' => $profile->now()->setTime(16, 5),
        'photo_file_id' => 'legacy-photo',
    ]);
    Queue::fake();
    fakeDiaryRequests();

    diaryPhoto(101, -100500, 3010);
    $first = NutritionMealDraft::query()->sole();
    analyzeDiaryDraft($first);
    diaryCallback(101, -100500, $first->refresh(), 'set', 'new');
    diaryCallback(101, -100500, $first->refresh(), 'ok');
    $standalone = NutritionMealEntry::query()->sole();

    diaryText(101, -100500, 'добавь в полдник', 3010);
    $move = NutritionMealDraft::query()->latest('id')->firstOrFail();
    expect($move->target_planned_meal_id)->toBe($slot->id)
        ->and($standalone->refresh()->cancelled_at)->toBeNull();

    diaryCallback(101, -100500, $move->refresh(), 'ok');

    $history = MealDiary::history($profile);
    expect($history)->toHaveCount(1)
        ->and($history[0]['time'])->toBe('16:05')
        ->and($history[0]['photo_count'])->toBe(2)
        ->and($standalone->refresh()->cancelled_at)->not->toBeNull();
});

it('replaces confirmed composition and cancels the diary entry together with the linked slot', function () {
    config(['nutrition.photo_diary' => true, 'nutrition.bot_token' => '777:test', 'nutrition.openai_key' => 'test']);
    $this->travelTo(CarbonImmutable::parse('2026-12-06 16:00:00', 'Europe/Moscow'));
    $profile = nutritionProfile(['telegram_user_id' => 101, 'main_chat_id' => -100500]);
    Queue::fake();
    fakeDiaryRequests();
    diaryPhoto(101, -100500, 4010, 'Полдник');
    $draft = NutritionMealDraft::query()->sole();
    analyzeDiaryDraft($draft);
    diaryCallback(101, -100500, $draft->refresh(), 'ok');
    $confirmed = NutritionMealEntry::query()->sole();
    expect($confirmed->composition)->toBe([['name' => 'Салат']]);

    diaryCallback(101, -100500, $draft->refresh(), 'revise');
    diaryText(101, -100500, 'только огурец');
    $edit = NutritionMealDraft::query()->latest('id')->firstOrFail();
    diaryCallback(101, -100500, $edit, 'ok');

    expect($confirmed->refresh()->composition)->toBe([['name' => 'Огурец']])
        ->and($confirmed->photos()->count())->toBe(1);

    diaryCallback(101, -100500, $edit->refresh(), 'delete', (string) $confirmed->version);

    expect($confirmed->refresh()->cancelled_at)->not->toBeNull()
        ->and($confirmed->plannedMeal->status)->toBe('pending')
        ->and(MealDiary::history($profile))->toBeEmpty();
});

it('keeps the successful step screenshot path and leaves no meal draft to confirm', function () {
    config(['nutrition.photo_diary' => true, 'nutrition.bot_token' => '777:test', 'nutrition.openai_key' => 'test']);
    $profile = nutritionProfile(['telegram_user_id' => 101, 'main_chat_id' => -100500]);
    Queue::fake();
    fakeDiaryRequests('steps');
    diaryPhoto(101, -100500, 5010);
    $draft = NutritionMealDraft::query()->sole();

    analyzeDiaryDraft($draft);

    expect($draft->refresh()->state)->toBe('cancelled')
        ->and(NutritionMetric::query()->where('profile_id', $profile->id)->where('type', 'steps')->value('value'))->toEqual(8120)
        ->and(NutritionMealEntry::query()->count())->toBe(0);
});

it('records a text snack once and preserves the scheduled meals and windows', function () {
    config(['nutrition.photo_diary' => true, 'nutrition.bot_token' => '777:test', 'nutrition.openai_key' => 'test']);
    $now = CarbonImmutable::parse('2026-12-06 11:15:00', 'Europe/Moscow');
    $this->travelTo($now);
    $profile = nutritionProfile(['telegram_user_id' => 101, 'main_chat_id' => -100500]);
    Planner::ensureDay($profile, $now);
    $schedule = NutritionMeal::query()->orderBy('id')->get()->toArray();
    Queue::fake();
    Http::preventStrayRequests();
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9000]]),
        'api.openai.com/v1/decisions' => function ($request) {
            $input = json_decode($request['input'], true);

            return Http::response(diaryDecision($input['message'] === 'Можно перекусить?' ? 'question' : 'meal_report'));
        },
        'api.openai.com/v1/responses' => function ($request) {
            if (! isset($request['text']['format'])) {
                return Http::response(nutritionAiResponse('Это вопрос.'));
            }
            $report = ['meal' => 'extra_snack', 'time' => '11:10', 'items' => [['name' => 'Яблоко', 'portion' => '1 шт.']]];

            return Http::response(nutritionAiResponse(json_encode(['reports' => [$report]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
        },
    ]);

    diaryText(101, -100500, 'Можно перекусить?', messageId: 6100);
    expect(NutritionMealDraft::query()->count())->toBe(0);
    diaryText(101, -100500, 'Перекусил яблоком в 11:10', messageId: 6101);
    diaryText(101, -100500, 'Перекусил яблоком в 11:10', messageId: 6101);
    $entry = NutritionMealEntry::query()->sole();
    expect($entry->type)->toBe(MealDiary::EXTRA_SNACK)
        ->and($entry->planned_meal_id)->toBeNull()
        ->and($entry->eatenAt($profile->tz())->format('H:i'))->toBe('11:10')
        ->and($entry->composition)->toBe([['name' => 'Яблоко', 'portion' => '1 шт.']])
        ->and(NutritionMeal::query()->orderBy('id')->get()->toArray())->toBe($schedule);
    expect(NutritionMealDraft::query()->sole()->text_message_id)->toBe(6101);
    Queue::assertPushed(EvaluateNutritionMealEntry::class, 1);

    diaryText(101, -100500, '/today');
    diaryText(101, -100500, 'Что я ел на перекус?');
    Http::assertSent(fn ($request) => str_contains($request->url(), '/sendMessage') && str_contains($request['text'] ?? '', 'План на сегодня')
        && str_contains($request['text'] ?? '', 'Перекус вне плана (в 11:10) — Яблоко'));
    Http::assertSent(fn ($request) => str_contains($request->url(), '/sendMessage') && str_contains($request['text'] ?? '', 'Перекус вне плана · 11:10 — Яблоко'));
});

it('offers a separate snack button and saves it without consuming the afternoon slot', function () {
    config(['nutrition.photo_diary' => true, 'nutrition.bot_token' => '777:test', 'nutrition.openai_key' => 'test']);
    $this->travelTo(CarbonImmutable::parse('2026-12-06 16:00:00', 'Europe/Moscow'));
    nutritionProfile(['telegram_user_id' => 101, 'main_chat_id' => -100500]);
    Queue::fake();
    fakeDiaryRequests();

    diaryPhoto(101, -100500, 6200, 'Полдник');
    $draft = NutritionMealDraft::query()->sole();
    $slot = NutritionMeal::query()->findOrFail($draft->target_planned_meal_id);
    analyzeDiaryDraft($draft);
    Http::assertSent(fn ($request) => str_contains($request['reply_markup'] ?? '', ':set:'.($draft->id).':'.$draft->version.':snack'));

    diaryCallback(101, -100500, $draft->refresh(), 'set', 'snack');
    expect($draft->refresh()->target_type)->toBe(MealDiary::EXTRA_SNACK);
    diaryCallback(101, -100500, $draft, 'ok');

    $entry = NutritionMealEntry::query()->sole();
    expect($entry->type)->toBe(MealDiary::EXTRA_SNACK)
        ->and($entry->planned_meal_id)->toBeNull()
        ->and($slot->refresh()->status)->toBe('pending');

    diaryPhoto(101, -100500, 6201, 'Перекус между обедом и ужином');
    $next = NutritionMealDraft::query()->latest('id')->firstOrFail();
    expect($next->target_type)->toBe(MealDiary::EXTRA_SNACK)
        ->and($next->target_planned_meal_id)->toBeNull();
});

it('can attach a later photo by replying to the original text that recorded a snack', function () {
    config(['nutrition.photo_diary' => true, 'nutrition.bot_token' => '777:test', 'nutrition.openai_key' => 'test']);
    $profile = nutritionProfile(['telegram_user_id' => 101, 'main_chat_id' => -100500]);
    Queue::fake();
    fakeDiaryRequests();
    app(HandleMealDraft::class)->recordTextSnack(
        ['message_id' => 6300, 'text' => 'Перекусил яблоком'], $profile, -100500, ['items' => [['name' => 'Яблоко']]], 0,
    );
    $entry = NutritionMealEntry::query()->sole();
    $timestamp = $entry->eaten_timestamp;
    $this->travel(2)->hours();
    diaryPhoto(101, -100500, 6301, reply: 6300);
    $draft = NutritionMealDraft::query()->latest('id')->firstOrFail();
    expect($draft->target_entry_id)->toBe($entry->id);
    analyzeDiaryDraft($draft);
    diaryCallback(101, -100500, $draft->refresh(), 'ok');

    expect(NutritionMealEntry::query()->count())->toBe(1)
        ->and($entry->refresh()->eaten_timestamp)->toBe($timestamp)
        ->and(array_column($entry->composition, 'name'))->toBe(['Яблоко', 'Салат']);
});

it('suggests a late breakfast and adds the next photo to that breakfast without changing its time', function () {
    config(['nutrition.photo_diary' => true, 'nutrition.bot_token' => '777:test', 'nutrition.openai_key' => 'test']);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 09:22:00', 'Europe/Moscow'));
    $profile = nutritionProfile(['telegram_user_id' => 101, 'main_chat_id' => -100500]);
    Planner::ensureDay($profile, $profile->now());
    NutritionMeal::query()->where('type', 'breakfast')->update([
        'window_start' => '2026-12-07 07:30:00', 'window_end' => '2026-12-07 08:30:00',
    ]);
    Queue::fake();
    fakeDiaryRequests();

    diaryPhoto(101, -100500, 6400);
    $first = NutritionMealDraft::query()->sole();
    expect($first->target_type)->toBe('breakfast')->and($first->target_explicit)->toBeFalse();
    analyzeDiaryDraft($first);
    diaryCallback(101, -100500, $first->refresh(), 'ok');
    $entry = NutritionMealEntry::query()->sole();

    $this->travel(8)->minutes();
    diaryPhoto(101, -100500, 6401);
    $second = NutritionMealDraft::query()->latest('id')->firstOrFail();
    expect($second->target_entry_id)->toBe($entry->id)->and($second->target_explicit)->toBeFalse();
    analyzeDiaryDraft($second);
    diaryCallback(101, -100500, $second->refresh(), 'ok');

    expect(NutritionMealEntry::query()->count())->toBe(1)
        ->and($entry->photos()->count())->toBe(2)
        ->and($entry->eatenAt($profile->tz())->format('H:i'))->toBe('09:22');
});

it('uses the meal order before lunch and asks when no meal is plausible', function () {
    config(['nutrition.photo_diary' => true, 'nutrition.bot_token' => '777:test', 'nutrition.openai_key' => 'test']);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 10:49:00', 'Europe/Moscow'));
    $profile = nutritionProfile(['telegram_user_id' => 101, 'main_chat_id' => -100500]);
    Planner::ensureDay($profile, $profile->now());
    NutritionMeal::query()->where('type', 'breakfast')->update([
        'window_start' => '2026-12-07 09:30:00', 'window_end' => '2026-12-07 10:30:00',
    ]);
    NutritionMeal::query()->where('type', 'lunch')->update(['window_start' => '2026-12-07 11:00:00']);
    Queue::fake();
    fakeDiaryRequests();

    diaryPhoto(101, -100500, 6410);
    expect(NutritionMealDraft::query()->sole()->target_type)->toBe('breakfast');

    $this->travelTo(CarbonImmutable::parse('2026-12-07 04:00:00', 'Europe/Moscow'));
    diaryPhoto(101, -100500, 6411);
    $unassigned = NutritionMealDraft::query()->latest('id')->firstOrFail();
    analyzeDiaryDraft($unassigned);
    diaryCallback(101, -100500, $unassigned->refresh(), 'ok');

    expect($unassigned->refresh()->target_type)->toBeNull()
        ->and(NutritionMealEntry::query()->count())->toBe(0);
    Http::assertSent(fn ($request) => str_contains($request['text'] ?? '', 'выбери приём')
        && ! str_contains(json_encode($request['reply_markup']), ':ok:'));
});

function diaryDecision(string $choice, float $probability = 0.96, string $alternative = 'unclear'): array
{
    return ['answers' => [[
        'type' => 'choice', 'choice' => $choice, 'probabilities' => [
            ['value' => $choice, 'probability' => $probability],
            ['value' => $alternative, 'probability' => 1 - $probability],
        ],
    ]]];
}

it('routes a text addition separately from extraction and evaluates only the confirmed combined meal', function () {
    config(['nutrition.photo_diary' => true, 'nutrition.bot_token' => '777:test', 'nutrition.openai_key' => 'test']);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 09:27:00', 'Europe/Moscow'));
    $profile = nutritionProfile(['telegram_user_id' => 101, 'main_chat_id' => -100500]);
    $other = nutritionProfile(['telegram_user_id' => 102, 'main_chat_id' => -100500, 'is_admin' => false]);
    $at = $profile->now()->subMinutes(5);
    $makeBreakfast = fn ($owner) => NutritionMealEntry::query()->create([
        'profile_id' => $owner->id, 'meal_date' => $at->toDateString(), 'type' => 'breakfast',
        'eaten_timestamp' => $at->timestamp, 'composition' => [['name' => 'Творог', 'portion' => '120 г']],
    ]);
    $entry = $makeBreakfast($profile);
    $otherEntry = $makeBreakfast($other);
    $otherMeal = NutritionMealEntry::query()->create([
        'profile_id' => $profile->id, 'meal_date' => $at->toDateString(), 'type' => 'lunch',
        'eaten_timestamp' => $at->timestamp, 'composition' => [['name' => 'Салат']],
    ]);
    $otherDraft = NutritionMealDraft::query()->create([
        'profile_id' => $profile->id, 'chat_id' => -100500, 'eaten_timestamp' => $at->timestamp,
        'collect_until' => $at->timestamp, 'state' => 'confirmed', 'entry_id' => $otherMeal->id,
    ]);
    $otherDraft->photos()->create([
        'entry_id' => $otherMeal->id, 'chat_id' => -100500, 'message_id' => 6449,
        'file_id' => 'lunch-photo', 'sent_timestamp' => $at->timestamp,
    ]);
    Queue::fake();
    Http::preventStrayRequests();
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9000]]),
        'api.openai.com/v1/decisions' => Http::response(diaryDecision('add_food')),
        'api.openai.com/v1/responses' => function ($request) {
            if (($request['text']['format']['name'] ?? null) === 'diary_composition') {
                $payload = ['reports' => [[
                    'meal' => 'breakfast', 'date' => null, 'time' => null,
                    'items' => [['name' => 'Печенье'], ['name' => 'Груша', 'portion' => '½']],
                ]]];
            } else {
                expect($request['input'][0]['content'][0]['text'])->toContain('Творог', 'Печенье', 'Груша');
                $payload = ['feedback' => 'Разбор подтверждённого завтрака.', 'score' => 8, 'composition_ok' => true];
            }

            return Http::response(nutritionAiResponse(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
        },
    ]);

    diaryText(101, -100500, 'Добавь в завтрак печенье и пол груши', reply: 6449, messageId: 6450);
    $draft = NutritionMealDraft::query()->where('text_message_id', 6450)->sole();
    expect($draft->target_entry_id)->toBe($entry->id)
        ->and($draft->source_photo_id)->toBeNull()
        ->and(array_column($entry->refresh()->composition, 'name'))->toBe(['Творог'])
        ->and(array_column($draft->proposed_items, 'name'))->toBe(['Печенье', 'Груша']);
    Queue::assertNotPushed(EvaluateNutritionMealEntry::class);
    $requests = Http::recorded()->pluck('0')->filter(fn ($request) => str_contains($request->url(), 'api.openai.com'))->values();
    expect($requests->map(fn ($request) => basename($request->url()))->all())->toBe(['decisions', 'responses'])
        ->and($requests[0]['model'])->toBe('gpt-6-luna')
        ->and($requests[1]['model'])->toBe('gpt-5.4-mini')
        ->and($requests[1]['text']['format']['strict'])->toBeTrue();

    diaryCallback(101, -100500, $draft, 'ok');
    $entry->refresh();
    expect(array_column($entry->composition, 'name'))->toBe(['Творог', 'Печенье', 'Груша'])
        ->and($entry->eaten_timestamp)->toBe($at->timestamp)
        ->and($otherEntry->refresh()->composition)->toBe([['name' => 'Творог', 'portion' => '120 г']])
        ->and($otherMeal->refresh()->composition)->toBe([['name' => 'Салат']]);
    Queue::assertPushed(EvaluateNutritionMealEntry::class, 1);
    app()->call([(new EvaluateNutritionMealEntry($draft->id, $entry->version)), 'handle']);
    expect($entry->refresh()->score)->toBe(8);
});

it('asks for clarification when decision choices are close without extracting or adding a meal', function () {
    config(['nutrition.photo_diary' => true, 'nutrition.bot_token' => '777:test', 'nutrition.openai_key' => 'test']);
    nutritionProfile(['telegram_user_id' => 101, 'main_chat_id' => -100500]);
    Http::preventStrayRequests();
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9000]]),
        'api.openai.com/v1/decisions' => Http::response(diaryDecision('add_food', 0.53, 'question')),
    ]);

    diaryText(101, -100500, 'А если ещё грушу', messageId: 6451);

    expect(NutritionMealDraft::query()->count())->toBe(0);
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/responses'));
    Http::assertSent(fn ($request) => str_contains($request['text'] ?? '', 'Уточни, пожалуйста, что сделать'));
});

it('applies a clarification to the photo being edited when another draft is open', function () {
    config(['nutrition.photo_diary' => true, 'nutrition.bot_token' => '777:test', 'nutrition.openai_key' => 'test']);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 09:30:00', 'Europe/Moscow'));
    nutritionProfile(['telegram_user_id' => 101, 'main_chat_id' => -100500]);
    Queue::fake();
    fakeDiaryRequests('uncertain');

    diaryPhoto(101, -100500, 6452, 'Завтрак');
    $first = NutritionMealDraft::query()->sole();
    analyzeDiaryDraft($first);
    diaryPhoto(101, -100500, 6453, 'Завтрак');
    $second = NutritionMealDraft::query()->latest('id')->firstOrFail();
    analyzeDiaryDraft($second);
    diaryCallback(101, -100500, $second->refresh(), 'edit');
    diaryText(101, -100500, 'Это груша, свежая', messageId: 6454);
    diaryText(101, -100500, 'Это груша, свежая', messageId: 6454);

    $replies = Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage')
        && ($request['reply_parameters']['message_id'] ?? null) === 6454);
    expect($replies)->toHaveCount(1)
        ->and($replies->first()[0]['text'])->toContain('Уточнение учтено.', 'Груша (свежая)');
    expect(array_column($first->refresh()->proposed_items, 'name'))->toBe(['Печенье', 'Фрукт'])
        ->and(array_column($second->refresh()->proposed_items, 'name'))->toBe(['Печенье', 'Груша'])
        ->and(NutritionMealEntry::query()->count())->toBe(0);
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/decisions'));
});
