<?php

namespace App\Support\Nutrition;

use App\Models\NutritionMealEntry;

class DiaryPhotoAnalysis
{
    /** @param  list<array{media_type: string, data: string}>  $images */
    public function inspect(array $images): ?array
    {
        $prompt = <<<'PROMPT'
            Верни только JSON {"frames":[{"kind":"food|steps|other","items":[{"name":"продукт","portion":"известное количество","preparation":"способ"}],"question":"короткий вопрос или null","steps":null}]}.
            Один элемент frames на каждое фото, в том же порядке. Фото еды: перечисли различимые продукты, неизвестные количества опусти, задай один конкретный вопрос, если детали не видны. Скрин шагомера: верни явное число шагов в steps. Для иных фото ставь other. Опирайся на видимое, без оценки рациона и без догадок о калориях.
            PROMPT;
        $frames = self::decode(OpenAI::visionBatch($images, $prompt, 1200, instructions: 'Ты распознаёшь фото для дневника питания. Ответь по-русски.'))['frames'] ?? null;
        if (! is_array($frames) || ! array_is_list($frames) || count($frames) !== count($images)) {
            return null;
        }

        return array_map(function ($frame) {
            if (! is_array($frame) || ! in_array($frame['kind'] ?? null, ['food', 'steps', 'other'], true)) {
                return null;
            }

            return [
                'kind' => $frame['kind'],
                'items' => self::items($frame['items'] ?? []),
                'question' => is_string($frame['question'] ?? null) ? mb_substr(trim($frame['question']), 0, 220) : null,
                'steps' => is_int($frame['steps'] ?? null) && $frame['steps'] >= 0 && $frame['steps'] <= 100000 ? $frame['steps'] : null,
            ];
        }, $frames);
    }

    public function revise(array $items, string $correction): ?array
    {
        $context = json_encode(['items' => $items, 'correction' => $correction], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $raw = OpenAI::text(
            'Поправь список продуктов по словам пользователя. Сохрани незатронутые позиции, явные удаления примени. Реплика может быть ответом на вопрос о соусе или порции. Не додумывай. Если по реплике нельзя внести поправку, верни {"items":null}. Иначе верни только JSON {"items":[{"name":"продукт","portion":"если известно","preparation":"если известно"}]}. Данные: '.$context,
            (string) config('nutrition.models.fast'),
            700,
            instructions: 'Ты редактируешь черновик дневника питания. Ответь по-русски.',
        );

        $data = self::decode($raw);

        return is_array($data['items'] ?? null) ? self::items($data['items']) : null;
    }

    public function evaluate(NutritionMealEntry $entry): ?array
    {
        $example = MealPlan::COMPOSITION[$entry->type] ?? 'Оцени разнообразие и состав отправленного приёма';
        $raw = OpenAI::text(
            'Дай короткую обратную связь по подтверждённому списку. Предложи одно конкретное улучшение, если уместно. Не выдавай порции и калории за известные, если их не прислали. Верни только JSON {"feedback":"короткий ответ","score":8,"composition_ok":true,"forbidden":[],"comment":"заметка"}. Схема приёма: '.$example.'. Состав: '.MealDiary::describe($entry->composition),
            (string) config('nutrition.models.fast'),
            450,
            instructions: 'Ты даёшь обратную связь по составу приёма пищи. Ответь по-русски, без медицинских выводов.',
        );

        $data = self::decode($raw);
        if (! is_string($data['feedback'] ?? null) || blank($data['feedback'])) {
            return null;
        }

        return MealLogger::parseFood($raw);
    }

    public static function items(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $items = [];
        foreach (array_slice($value, 0, 35) as $item) {
            if (! is_array($item) || ! is_string($item['name'] ?? null) || blank($item['name'])) {
                continue;
            }

            $normalized = ['name' => mb_substr(trim($item['name']), 0, 100)];
            foreach (['portion', 'preparation'] as $field) {
                if (is_string($item[$field] ?? null) && filled($item[$field])) {
                    $normalized[$field] = mb_substr(trim($item[$field]), 0, 65);
                }
            }

            $items[] = $normalized;
        }

        return MealDiary::merge($items);
    }

    private static function decode(?string $raw): array
    {
        $text = preg_replace('/^'.chr(96).'{3}(?:json)?\s*|\s*'.chr(96).'{3}$/i', '', trim((string) $raw));
        $decoded = json_decode((string) $text, true);

        return is_array($decoded) ? $decoded : [];
    }
}
