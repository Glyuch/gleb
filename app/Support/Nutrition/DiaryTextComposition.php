<?php

namespace App\Support\Nutrition;

use Carbon\CarbonImmutable;

class DiaryTextComposition
{
    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'reports' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'meal' => ['type' => ['string', 'null'], 'enum' => ['breakfast', 'lunch', 'snack', 'dinner', 'extra_snack', null]],
                        'date' => ['type' => ['string', 'null']],
                        'time' => ['type' => ['string', 'null']],
                        'items' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'name' => ['type' => 'string'],
                                    'portion' => ['type' => ['string', 'null']],
                                    'preparation' => ['type' => ['string', 'null']],
                                ],
                                'required' => ['name', 'portion', 'preparation'],
                                'additionalProperties' => false,
                            ],
                        ],
                    ],
                    'required' => ['meal', 'date', 'time', 'items'],
                    'additionalProperties' => false,
                ],
            ],
        ],
        'required' => ['reports'],
        'additionalProperties' => false,
    ];

    /** @return list<array{meal: ?string, date: ?string, time: ?string, items: array}> */
    public function extract(string $text, CarbonImmutable $reference, bool $addition = false): array
    {
        $instruction = <<<'PROMPT'
            Извлеки только названные продукты, порции и способ приготовления. Используй null для неизвестных порций. Явную долю штучного продукта записывай с единицей, например «пол груши» → «½ шт.».
            Верни по одному отчёту на каждый описанный приём в порядке упоминания.
            Для поля meal используй явно названный тип. Внеплановый перекус — extra_snack, плановый полдник — snack.
            Верни календарную дату YYYY-MM-DD и время HH:MM только когда пользователь их указал или дал однозначное смещение от отправки («полчаса назад»). Без часового времени верни null.
            PROMPT;
        if ($addition) {
            $instruction .= ' Это дополнение к приёму. Верни один отчёт только с добавленными продуктами. Слова «добавь в завтрак» сами по себе не являются продуктами.';
        }

        $raw = OpenAI::text(
            'Местное время отправки '.$reference->format('Y-m-d H:i:s')."\nСообщение пользователя\n".$text,
            (string) config('nutrition.models.fast'),
            900,
            instructions: $instruction,
            format: ['type' => 'json_schema', 'name' => 'diary_composition', 'strict' => true, 'schema' => self::SCHEMA],
        );

        $reports = json_decode($raw ?? '', true)['reports'] ?? [];
        if (! is_array($reports) || ! array_is_list($reports)) {
            return [];
        }

        return array_map(function (mixed $report): array {
            $report = is_array($report) ? $report : [];
            $meal = $report['meal'] ?? null;
            $date = $report['date'] ?? null;
            $time = $report['time'] ?? null;

            return [
                'meal' => in_array($meal, [...MealPlan::TYPES, MealDiary::EXTRA_SNACK], true) ? $meal : null,
                'date' => is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
                    && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $date : null,
                'time' => is_string($time) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time) ? $time : null,
                'items' => DiaryPhotoAnalysis::items($report['items'] ?? []),
            ];
        }, array_slice($reports, 0, 8));
    }
}
