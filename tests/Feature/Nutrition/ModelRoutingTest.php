<?php

use App\Actions\Nutrition\HandleQuestion;
use App\Models\NutritionMeal;
use App\Support\Nutrition\MealIntent;
use App\Support\Nutrition\MealLogger;
use App\Support\Nutrition\Planner;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'nutrition.chat_id' => 123,
        'nutrition.bot_token' => 'test-token',
        'nutrition.openai_key' => 'test-key',
        'nutrition.models.vision' => 'gpt-5.4-mini',
        'nutrition.models.fast' => 'gpt-5.4-mini',
        'nutrition.models.chat' => 'gpt-5.4',
    ]);

    $this->profile = nutritionProfile();

    Http::preventStrayRequests();
});

it('routes the meal-intent classifier to the fast (GPT-5.4 mini) model', function () {
    Http::fake([
        'api.openai.com/*' => Http::response(nutritionAiResponse('{"intent":"question","reports":[],"reply":"ок"}')),
    ]);

    MealIntent::classify($this->profile, 'а можно банан на ужин?', $this->profile->now());

    // Классификатор гоняется на каждое сообщение — должен идти дешёвым GPT-5.4 mini (max_output_tokens 500).
    Http::assertSent(fn ($r) => str_contains($r->url(), 'api.openai.com')
        && $r['model'] === 'gpt-5.4-mini'
        && $r['max_output_tokens'] === 500);
});

it('routes the free-form question answer to the chat (GPT-5.4) model', function () {
    // OpenAI отдаёт не-JSON → classify вернёт null → фолбэк-ответ на вопрос.
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        'api.openai.com/*' => Http::response(nutritionAiResponse('обычный текстовый ответ, не json')),
    ]);

    app(HandleQuestion::class)->handle(['message' => ['text' => 'Можно банан на ужин?']], $this->profile);

    // Классификатор — на GPT-5.4 mini (500), а живой ответ на вопрос — на GPT-5.4 (800).
    Http::assertSent(fn ($r) => str_contains($r->url(), 'api.openai.com')
        && $r['model'] === 'gpt-5.4-mini'
        && $r['max_output_tokens'] === 500);
    Http::assertSent(fn ($r) => str_contains($r->url(), 'api.openai.com')
        && $r['model'] === 'gpt-5.4'
        && $r['max_output_tokens'] === 800);
});

it('routes the meal re-evaluation to the fast (GPT-5.4 mini) model', function () {
    Planner::ensureDay($this->profile, CarbonImmutable::now('Europe/Moscow'));
    $meal = NutritionMeal::query()->where('type', 'lunch')->first();

    Http::fake([
        'api.openai.com/*' => Http::response(nutritionAiResponse('{"feedback":"чистый белок","score":9,"composition_ok":true,"forbidden":[],"comment":"по тексту"}')),
    ]);

    MealLogger::reevaluate($this->profile, $meal, 'это куриная грудка на гриле');

    // Переоценка приёма — механика, идёт дешёвым GPT-5.4 mini (max_output_tokens 400).
    Http::assertSent(fn ($r) => str_contains($r->url(), 'api.openai.com')
        && $r['model'] === 'gpt-5.4-mini'
        && $r['max_output_tokens'] === 400);
});
