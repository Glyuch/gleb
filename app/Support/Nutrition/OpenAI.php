<?php

namespace App\Support\Nutrition;

use App\Models\NutritionProfile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class OpenAI
{
    private const ENDPOINT = 'https://api.openai.com/v1/responses';

    public static function text(string $prompt, string $model, int $maxTokens = 1024, ?NutritionProfile $profile = null, ?string $instructions = null): ?string
    {
        return self::respond([['type' => 'input_text', 'text' => $prompt]], $model, $maxTokens, $profile, $instructions);
    }

    /** @param  array{media_type: string, data: string}  $image */
    public static function vision(array $image, string $prompt, int $maxTokens = 400, ?NutritionProfile $profile = null): ?string
    {
        return self::visionBatch([$image], $prompt, $maxTokens, $profile);
    }

    /** @param  list<array{media_type: string, data: string}>  $images */
    public static function visionBatch(array $images, string $prompt, int $maxTokens, ?NutritionProfile $profile = null, ?string $instructions = null): ?string
    {
        $content = array_map(fn (array $image) => [
            'type' => 'input_image',
            'image_url' => 'data:'.$image['media_type'].';base64,'.$image['data'],
            'detail' => 'auto',
        ], $images);
        $content[] = ['type' => 'input_text', 'text' => $prompt];

        return self::respond($content, (string) config('nutrition.models.vision'), $maxTokens, $profile, $instructions);
    }

    /** @param  list<array<string, string>>  $content */
    private static function respond(array $content, string $model, int $maxTokens, ?NutritionProfile $profile, ?string $instructions = null): ?string
    {
        $key = config('nutrition.openai_key');
        if (blank($key)) {
            Log::warning('Nutrition OpenAI: ключ API не настроен.');

            return null;
        }

        $request = Http::withToken($key);
        $proxy = config('nutrition.proxy_url');
        if (filled($proxy)) {
            $request->withOptions(['proxy' => $proxy]);
        }

        try {
            $response = $request
                ->connectTimeout(5)
                ->timeout(30)
                ->retry(2, 1000, fn (Throwable $e): bool => $e instanceof ConnectionException
                    || ($e instanceof RequestException && $e->response->serverError()), throw: false)
                ->post(self::ENDPOINT, [
                    'model' => $model,
                    'instructions' => $instructions ?? PromptBuilder::system($profile),
                    'input' => [
                        ['role' => 'user', 'content' => $content],
                    ],
                    'max_output_tokens' => $maxTokens,
                    'store' => false,
                ]);
        } catch (ConnectionException) {
            Log::warning('Nutrition OpenAI: ошибка соединения.', ['model' => $model]);

            return null;
        }

        if (! $response->successful()) {
            Log::warning('Nutrition OpenAI: запрос неуспешен.', [
                'model' => $model,
                'status' => $response->status(),
                'request_id' => $response->header('x-request-id'),
            ]);

            return null;
        }

        if ($response->json('status') !== 'completed') {
            Log::warning('Nutrition OpenAI: ответ не завершён.', ['model' => $model]);

            return null;
        }

        $text = collect($response->json('output'))
            ->where('type', 'message')
            ->pluck('content')
            ->collapse()
            ->where('type', 'output_text')
            ->pluck('text')
            ->implode('');

        if (blank($text)) {
            Log::warning('Nutrition OpenAI: пустой текстовый ответ.', ['model' => $model]);

            return null;
        }

        return $text;
    }
}
