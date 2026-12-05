<?php

use App\Support\Nutrition\OpenAI;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    config([
        'nutrition.openai_key' => 'test-key',
        'nutrition.models.vision' => 'gpt-5.4-mini',
    ]);
    Http::preventStrayRequests();
});

it('reads all assistant text blocks even when another output item comes first', function () {
    $payload = nutritionAiResponse('Привет', '!');
    array_unshift($payload['output'], ['type' => 'reasoning']);
    Http::fake(['api.openai.com/v1/responses' => Http::response($payload)]);

    expect(OpenAI::text('Хай', 'gpt-5.4'))->toBe('Привет!');
});

it('sends the prompt and profile instructions with bearer authentication', function () {
    Http::fake(['api.openai.com/v1/responses' => Http::response(nutritionAiResponse('ok'))]);
    $profile = nutritionProfile(['ai_profile' => 'Личный контекст тестового профиля']);

    OpenAI::text('Хай', 'gpt-5.4', profile: $profile);

    Http::assertSent(fn ($request) => $request->url() === 'https://api.openai.com/v1/responses'
        && $request->hasHeader('Authorization', 'Bearer test-key')
        && $request['model'] === 'gpt-5.4'
        && $request['max_output_tokens'] === 1024
        && $request['input'] === [
            ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'Хай']]],
        ]
        && str_contains($request['instructions'], 'Личный контекст тестового профиля')
        && $request['store'] === false);
});

it('returns null without sending a request when the key is missing', function () {
    config(['nutrition.openai_key' => null]);
    Http::fake();

    expect(OpenAI::text('Хай', 'gpt-5.4'))->toBeNull();

    Http::assertNothingSent();
});

it('retries an HTTP 500 response and returns null if the retry also fails', function () {
    Http::fake(['api.openai.com/v1/responses' => Http::sequence()->pushStatus(500)->pushStatus(500)]);
    Log::spy();

    expect(OpenAI::text('Хай', 'gpt-5.4'))->toBeNull();

    Http::assertSentCount(2);
    Log::shouldHaveReceived('warning')->atLeast()->once();
});

it('does not retry forbidden requests', function () {
    Http::fake(['api.openai.com/v1/responses' => Http::response([], 403)]);

    expect(OpenAI::text('Хай', 'gpt-5.4'))->toBeNull();

    Http::assertSentCount(1);
});

it('returns null when the response has no text content', function () {
    Http::fake(['api.openai.com/v1/responses' => Http::response(nutritionAiResponse())]);
    Log::spy();

    expect(OpenAI::text('Хай', 'gpt-5.4'))->toBeNull();
    Log::shouldHaveReceived('warning')->atLeast()->once();
});

it('discards partial text from an incomplete response', function () {
    $payload = nutritionAiResponse('Часть ответа');
    $payload['status'] = 'incomplete';
    Http::fake(['api.openai.com/v1/responses' => Http::response($payload)]);

    expect(OpenAI::text('Хай', 'gpt-5.4'))->toBeNull();
});

it('never throws when the transport raises a connection error', function () {
    Http::fake(function () {
        throw new ConnectionException('boom');
    });
    Log::spy();

    expect(OpenAI::text('Хай', 'gpt-5.4'))->toBeNull();
    Log::shouldHaveReceived('warning')->atLeast()->once();
});

it('sends the photo and prompt with the vision model', function () {
    Http::fake(['api.openai.com/v1/responses' => Http::response(nutritionAiResponse('Хорошая тарелка'))]);

    $image = ['media_type' => 'image/jpeg', 'data' => 'BASE64DATA'];

    expect(OpenAI::vision($image, 'Оцени приём'))->toBe('Хорошая тарелка');

    Http::assertSent(fn ($request) => $request['model'] === 'gpt-5.4-mini'
        && $request['max_output_tokens'] === 400
        && $request['input'][0]['content'] === [
            ['type' => 'input_image', 'image_url' => 'data:image/jpeg;base64,BASE64DATA', 'detail' => 'auto'],
            ['type' => 'input_text', 'text' => 'Оцени приём'],
        ]);
});
