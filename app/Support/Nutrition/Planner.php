<?php

namespace App\Support\Nutrition;

use App\Models\NutritionMeal;
use App\Models\NutritionProfile;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class Planner
{
    /**
     * Создаёт 4 строки nutrition_meals профиля на дату с дефолтными окнами (идемпотентно).
     */
    public static function ensureDay(NutritionProfile $profile, CarbonImmutable $date): void
    {
        $defaultWindows = $profile->setting('default_windows');
        $day = $date->startOfDay();

        foreach (MealPlan::TYPES as $type) {
            NutritionMeal::query()->firstOrCreate(
                ['profile_id' => $profile->id, 'date' => $day, 'type' => $type],
                [
                    'window_start' => $date->setTimeFromTimeString($defaultWindows[$type]['start'])->format('Y-m-d H:i:s'),
                    'window_end' => $date->setTimeFromTimeString($defaultWindows[$type]['end'])->format('Y-m-d H:i:s'),
                    'status' => 'pending',
                ],
            );
        }
    }

    /**
     * Перечитывает факты из БД и обновляет окна pending-приёмов профиля на дату.
     */
    public static function recalculate(NutritionProfile $profile, CarbonImmutable $date): void
    {
        $meals = self::mealsForDate($profile, $date);

        $facts = [];
        foreach (MealPlan::TYPES as $type) {
            $meal = $meals[$type] ?? null;
            $facts[$type] = [
                'status' => $meal?->status ?? 'pending',
                'eaten_at' => self::toLocal($meal?->eaten_at, $profile->tz()),
            ];
        }

        $windows = MealPlan::windows(
            $date,
            $profile->setting('default_windows'),
            $facts,
            $profile->setting('sleep_time'),
        );

        foreach ($windows as $type => $window) {
            $meal = $meals[$type] ?? null;
            if ($meal === null) {
                continue;
            }

            $meal->update([
                'window_start' => $window['start']->format('Y-m-d H:i:s'),
                'window_end' => $window['end']->format('Y-m-d H:i:s'),
            ]);
        }
    }

    /**
     * Отмечает приём съеденным и пересчитывает окна оставшихся.
     *
     * $score — балл 1–10 от ИИ (null для кнопки «Поел» и не-JSON ответов).
     * $ratingExtra — ИИ-составляющие рейтинга {composition_ok, forbidden, comment};
     * null → в rating попадают только детерминированные interval_ok/window_ok.
     *
     * @param  array{composition_ok?: ?bool, forbidden?: array<int, string>, comment?: ?string}|null  $ratingExtra
     */
    public static function markEaten(NutritionProfile $profile, NutritionMeal $meal, CarbonImmutable $at, ?string $photoFileId, ?string $feedback, ?int $score = null, ?array $ratingExtra = null): void
    {
        // Детерминированные флаги считаем ДО перевода приёма в eaten:
        // interval_ok опирается на предыдущий съеденный приём сегодня.
        $rating = ($ratingExtra ?? []) + [
            'interval_ok' => self::intervalOk($profile, $meal, $at),
            'window_ok' => self::windowOk($meal, $at, $profile->tz()),
        ];

        $meal->update([
            'status' => 'eaten',
            'eaten_at' => $at->format('Y-m-d H:i:s'),
            'photo_file_id' => $photoFileId,
            'ai_feedback' => $feedback,
            'score' => $score,
            'rating' => $rating,
        ]);

        self::recalculate($profile, self::dateOf($meal, $profile->tz()));
    }

    /**
     * Доклеивает фото/разбор к УЖЕ съеденному приёму (отмечен кнопкой), НЕ трогая
     * eaten_at, статус и окна — иначе поздний фидбэк сдвинул бы время приёма и
     * пересчитал бы окна следующих. Детерминированные флаги считаем от исходного
     * eaten_at.
     */
    public static function attachPhoto(NutritionProfile $profile, NutritionMeal $meal, ?string $photoFileId, ?string $feedback, ?int $score = null, ?array $ratingExtra = null): void
    {
        $at = self::toLocal($meal->eaten_at, $profile->tz()) ?? $profile->now();

        $rating = ($ratingExtra ?? []) + [
            'interval_ok' => self::intervalOk($profile, $meal, $at),
            'window_ok' => self::windowOk($meal, $at, $profile->tz()),
        ];

        $meal->update([
            'photo_file_id' => $photoFileId,
            'ai_feedback' => $feedback,
            'score' => $score,
            'rating' => $rating,
        ]);
    }

    /**
     * Отмена/сброс зафиксированного приёма: слот НЕ удаляем (его предсоздаёт
     * ensureDay), а возвращаем в pending, очищая факт еды — eaten_at, фото, фидбек,
     * балл и rating. Затем пересчитываем окна: съеденный приём сдвигал окна
     * последующих (anchor = eaten_at), откат должен вернуть их к дефолту/цепочке
     * без этого приёма. После сброса клиент может прислать фото заново — обычный
     * фото-поток подхватит pending-слот (или его перезапишет replace_photo-поток).
     */
    public static function cancelMeal(NutritionProfile $profile, NutritionMeal $meal): void
    {
        DB::transaction(function () use ($profile, $meal): void {
            $entry = MealDiary::entries($profile)->where('planned_meal_id', $meal->id)->lockForUpdate()->first();
            if ($entry !== null) {
                MealDiary::cancelRecord($entry);
            }

            $meal->update([
                'status' => 'pending',
                'eaten_at' => null,
                'photo_file_id' => null,
                'ai_feedback' => null,
                'score' => null,
                'rating' => null,
            ]);

            self::recalculate($profile, self::dateOf($meal, $profile->tz()));
        }, attempts: 3);
    }

    /**
     * Переоценка УЖЕ съеденного приёма по уточнению клиента: обновляет
     * score/rating/ai_feedback, НЕ трогая eaten_at, status, окна и photo_file_id
     * (паттерн attachPhoto). Детерминированные interval_ok/window_ok пересчитываем
     * от исходного eaten_at (окна не сдвигаются), в rating ставим reevaluated=true —
     * пометка, что оценка правилась по словам клиента. recalculate не зовём: время
     * приёма не изменилось.
     *
     * Защита от потери данных при сбое/кривом ответе модели: null-поля НЕ пишутся
     * поверх ненулевых. feedback=null → прежний фидбек сохранён; score=null (проза,
     * балл вне 1–10, сбой API) → прежний балл сохранён; extra=null (полный сбой) →
     * rating не трогаем. Полностью пустой eval → приём не изменяется вовсе.
     *
     * @param  array{feedback: ?string, score: ?int, extra: array{composition_ok?: ?bool, forbidden?: array<int, string>, comment?: ?string}|null}  $eval
     */
    public static function updateEvaluation(NutritionProfile $profile, NutritionMeal $meal, array $eval): void
    {
        $at = self::toLocal($meal->eaten_at, $profile->tz()) ?? $profile->now();

        $attributes = [];

        // Фидбек обновляем, только если модель дала непустой; null (сбой модели) НЕ
        // затирает прежний осмысленный фидбек приёма.
        if (($eval['feedback'] ?? null) !== null) {
            $attributes['ai_feedback'] = $eval['feedback'];
        }

        // Балл НИКОГДА не обнуляем: невалидный/отсутствующий score (проза модели,
        // балл вне 1–10, сбой API) оставляет прежний балл приёма нетронутым.
        if (($eval['score'] ?? null) !== null) {
            $attributes['score'] = $eval['score'];
        }

        // extra есть (модель дала структуру) → обновляем rating с детерминированными
        // флагами + reevaluated. extra null (полный сбой API) → rating не трогаем.
        if (($eval['extra'] ?? null) !== null) {
            $attributes['rating'] = $eval['extra'] + [
                'interval_ok' => self::intervalOk($profile, $meal, $at),
                'window_ok' => self::windowOk($meal, $at, $profile->tz()),
                'reevaluated' => true,
            ];
        }

        // Нечего писать (полностью пустой результат сбоя модели) → приём не трогаем.
        if ($attributes !== []) {
            $meal->update($attributes);
        }
    }

    /**
     * Запись фото приёма: приём ещё не съеден — помечаем съеденным (markEaten);
     * уже съеден (кнопкой) — только доклеиваем фото/разбор (attachPhoto),
     * сохраняя исходные eaten_at/окна.
     */
    public static function recordFoodPhoto(NutritionProfile $profile, NutritionMeal $meal, CarbonImmutable $now, ?string $photoFileId, ?string $feedback, ?int $score = null, ?array $ratingExtra = null): void
    {
        if ($meal->status === 'eaten') {
            self::attachPhoto($profile, $meal, $photoFileId, $feedback, $score, $ratingExtra);

            return;
        }

        self::markEaten($profile, $meal, $now, $photoFileId, $feedback, $score, $ratingExtra);
    }

    /**
     * Интервал между приёмами: 2.5–4.5 ч от прошлого съеденного приёма сегодня.
     * Первый приём дня (нет предыдущего eaten) → true.
     */
    private static function intervalOk(NutritionProfile $profile, NutritionMeal $meal, CarbonImmutable $at): bool
    {
        $prev = NutritionMeal::query()
            ->where('profile_id', $profile->id)
            ->whereDate('date', self::dateOf($meal, $profile->tz())->format('Y-m-d'))
            ->where('status', 'eaten')
            ->whereNotNull('eaten_at')
            ->where('id', '!=', $meal->id)
            ->where('eaten_at', '<=', $at->format('Y-m-d H:i:s'))
            ->orderByDesc('eaten_at')
            ->first();

        if ($prev === null || $prev->eaten_at === null) {
            return true;
        }

        $prevAt = self::toLocal($prev->eaten_at, $profile->tz());
        $minutes = abs($prevAt->diffInMinutes($at));

        return $minutes >= 150 && $minutes <= 270;
    }

    /**
     * Попадание во временное окно приёма: eaten_at в [window_start, window_end+15м].
     * Нет окна → null (не оцениваем).
     */
    private static function windowOk(NutritionMeal $meal, CarbonImmutable $at, string $tz): ?bool
    {
        if ($meal->window_start === null || $meal->window_end === null) {
            return null;
        }

        $start = self::toLocal($meal->window_start, $tz);
        $end = self::toLocal($meal->window_end, $tz)->addMinutes(15);

        return $at->greaterThanOrEqualTo($start) && $at->lessThanOrEqualTo($end);
    }

    /**
     * Первый pending-приём профиля, чьё окно ещё не закрыто (window_end >= now), иначе null.
     */
    public static function currentMeal(NutritionProfile $profile, CarbonImmutable $now): ?NutritionMeal
    {
        return NutritionMeal::query()
            ->where('profile_id', $profile->id)
            ->whereDate('date', $now->format('Y-m-d'))
            ->where('status', 'pending')
            ->where('window_end', '>=', $now->format('Y-m-d H:i:s'))
            ->orderBy('window_start')
            ->first();
    }

    /**
     * Переводит просроченные pending-приёмы профиля (window_end < now - missed_after) в missed и пересчитывает.
     */
    public static function markMissed(NutritionProfile $profile, CarbonImmutable $now): void
    {
        $missedAfter = (int) config('nutrition.reminders.missed_after', 90);
        $threshold = $now->subMinutes($missedAfter)->format('Y-m-d H:i:s');

        $missed = NutritionMeal::query()
            ->where('profile_id', $profile->id)
            ->whereDate('date', $now->format('Y-m-d'))
            ->where('status', 'pending')
            ->where('window_end', '<', $threshold)
            ->update(['status' => 'missed']);

        if ($missed > 0) {
            self::recalculate($profile, $now->startOfDay());
        }
    }

    /**
     * @return array<string, NutritionMeal>
     */
    private static function mealsForDate(NutritionProfile $profile, CarbonImmutable $date): array
    {
        return NutritionMeal::query()
            ->where('profile_id', $profile->id)
            ->whereDate('date', $date->format('Y-m-d'))
            ->get()
            ->keyBy('type')
            ->all();
    }

    /**
     * Наивный локальный datetime из БД → CarbonImmutable в поясе профиля $tz.
     */
    private static function toLocal(mixed $value, string $tz): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        return CarbonImmutable::parse($value->format('Y-m-d H:i:s'), $tz);
    }

    private static function dateOf(NutritionMeal $meal, string $tz): CarbonImmutable
    {
        return CarbonImmutable::parse($meal->date->format('Y-m-d'), $tz);
    }
}
