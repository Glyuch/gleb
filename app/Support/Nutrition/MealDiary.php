<?php

namespace App\Support\Nutrition;

use App\Models\NutritionMeal;
use App\Models\NutritionMealEntry;
use App\Models\NutritionProfile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class MealDiary
{
    public const EXTRA_SNACK = 'extra_snack';

    /** @return Builder<NutritionMealEntry> */
    public static function entries(NutritionProfile $profile): Builder
    {
        return NutritionMealEntry::query()->where('profile_id', $profile->id)->whereNull('cancelled_at');
    }

    /** @return Collection<int, array{entry_id: ?int, planned_meal_id: ?int, date: string, type: string, label: string, time: ?string, score: ?int, rating: array, composition: array, photo_count: int}> */
    public static function history(NutritionProfile $profile, ?string $from = null, ?string $to = null, ?int $limit = null): Collection
    {
        $entries = self::entries($profile)->with('plannedMeal')->withCount('photos');
        $slots = NutritionMeal::query()
            ->where('profile_id', $profile->id)
            ->where('status', 'eaten')
            ->whereNotIn('id', self::entries($profile)->whereNotNull('planned_meal_id')->select('planned_meal_id'));

        if ($from !== null) {
            $entries->whereDate('meal_date', '>=', $from);
            $slots->whereDate('date', '>=', $from);
        }
        if ($to !== null) {
            $entries->whereDate('meal_date', '<=', $to);
            $slots->whereDate('date', '<=', $to);
        }

        $entries->orderByDesc('eaten_timestamp');
        $slots->orderByDesc('date')->orderByDesc('eaten_at');
        if ($limit !== null) {
            $entries->limit($limit);
            $slots->limit($limit);
        }

        $facts = $entries->get()->map(fn (NutritionMealEntry $entry) => [
            'entry_id' => $entry->id,
            'planned_meal_id' => $entry->planned_meal_id,
            'date' => $entry->meal_date->toDateString(),
            'type' => $entry->type,
            'label' => self::label($entry->type),
            'time' => $entry->eatenAt($profile->tz())->format('H:i'),
            'score' => $entry->score,
            'rating' => $entry->rating ?? [],
            'composition' => $entry->composition,
            'photo_count' => $entry->photos_count + (filled($entry->plannedMeal?->photo_file_id) ? 1 : 0),
        ]);

        $legacy = $slots->get()->map(fn (NutritionMeal $slot) => [
            'entry_id' => null,
            'planned_meal_id' => $slot->id,
            'date' => $slot->date->toDateString(),
            'type' => $slot->type,
            'label' => self::label($slot->type),
            'time' => $slot->eaten_at?->format('H:i'),
            'score' => $slot->score,
            'rating' => $slot->rating ?? [],
            'composition' => [],
            'photo_count' => filled($slot->photo_file_id) ? 1 : 0,
        ]);

        $result = $facts->concat($legacy)->sortByDesc(fn (array $row) => $row['date'].' '.($row['time'] ?? ''))->values();

        return $limit === null ? $result : $result->take($limit);
    }

    public static function cancelRecord(NutritionMealEntry $entry): void
    {
        $entry->update(['cancelled_at' => now(), 'version' => $entry->version + 1]);
        $entry->photos()->update(['entry_id' => null]);
        $entry->drafts()->where('state', 'confirmed')->update(['state' => 'cancelled']);
    }

    public static function label(string $type): string
    {
        return $type === self::EXTRA_SNACK ? 'Перекус вне плана' : (MealPlan::LABELS[$type] ?? 'Приём вне плана');
    }

    public static function describe(array $items, bool $includePreparation = false): string
    {
        return implode(', ', array_map(function (array $item) use ($includePreparation): string {
            $details = array_filter([
                $item['portion'] ?? null,
                $includePreparation ? ($item['preparation'] ?? null) : null,
            ], filled(...));

            return $item['name'].($details !== [] ? ' ('.implode(', ', $details).')' : '');
        }, $items));
    }

    public static function key(string $name): string
    {
        return str_replace('ё', 'е', mb_strtolower(trim($name)));
    }

    /** @param  list<array>  ...$compositions */
    public static function merge(array ...$compositions): array
    {
        $merged = [];
        foreach ($compositions as $items) {
            foreach ($items as $item) {
                $key = self::key($item['name']);
                $merged[$key] = array_replace($merged[$key] ?? [], $item);
            }
        }

        return array_values($merged);
    }
}
