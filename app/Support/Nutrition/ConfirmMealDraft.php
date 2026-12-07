<?php

namespace App\Support\Nutrition;

use App\Jobs\EvaluateNutritionMealEntry;
use App\Models\NutritionMeal;
use App\Models\NutritionMealDraft;
use App\Models\NutritionMealEntry;
use App\Models\NutritionMealPhoto;
use App\Models\NutritionProfile;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ConfirmMealDraft
{
    public function handle(NutritionMealDraft $requested, NutritionProfile $profile, int $version): string
    {
        return DB::transaction(function () use ($requested, $profile, $version): string {
            NutritionProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $draft = NutritionMealDraft::query()->where('profile_id', $profile->id)->lockForUpdate()->findOrFail($requested->id);
            if ($draft->state === 'confirmed') {
                return 'confirmed';
            }
            if ($draft->state !== 'ready' || $draft->version !== $version || $draft->editing
                || empty($draft->proposed_items) || MealDraftMessages::needsTarget($draft)) {
                return 'unavailable';
            }

            $slot = $draft->target_planned_meal_id === null ? null : NutritionMeal::query()
                ->where('profile_id', $profile->id)->lockForUpdate()->findOrFail($draft->target_planned_meal_id);
            $entry = $draft->target_entry_id === null ? null : MealDiary::entries($profile)->lockForUpdate()->find($draft->target_entry_id);
            if ($entry === null && $slot !== null) {
                $entry = NutritionMealEntry::query()->where('profile_id', $profile->id)
                    ->where('planned_meal_id', $slot->id)->lockForUpdate()->first();
            }
            if ($draft->target_entry_id !== null && ($entry === null || $entry->cancelled_at !== null)) {
                $draft->fill(['target_entry_id' => null, 'target_version' => null, 'target_planned_meal_id' => null]);
                $draft->version++;
                $draft->save();

                return 'changed';
            }
            if ($entry !== null && $entry->cancelled_at === null && $draft->target_version !== $entry->version) {
                $draft->fill(['target_entry_id' => $entry->id, 'target_version' => $entry->version]);
                if ($draft->replaces_composition) {
                    $draft->fill(['proposed_items' => $entry->composition, 'editing' => true]);
                }
                $draft->version++;
                $draft->save();

                return 'changed';
            }

            $photo = $draft->source_photo_id === null ? null : NutritionMealPhoto::query()->whereHas('draft',
                fn ($query) => $query->where('profile_id', $profile->id)->where('chat_id', $draft->chat_id)
            )->lockForUpdate()->find($draft->source_photo_id);
            if ($draft->source_photo_id !== null && ($photo === null || $photo->entry_id === null || $photo->entry_id === $entry?->id)) {
                return 'unavailable';
            }

            $at = CarbonImmutable::createFromTimestampUTC($draft->eaten_timestamp)->setTimezone($profile->tz());
            if ($slot?->status === 'eaten' && $slot->eaten_at !== null) {
                $at = CarbonImmutable::parse($slot->eaten_at->format('Y-m-d H:i:s'), $profile->tz());
            }

            if ($entry === null || $entry->cancelled_at !== null) {
                $entry ??= new NutritionMealEntry(['profile_id' => $profile->id, 'planned_meal_id' => $slot?->id]);
                $entry->fill([
                    'meal_date' => $slot?->date->toDateString() ?? $at->toDateString(),
                    'type' => $slot?->type ?? ($draft->target_type === MealDiary::EXTRA_SNACK ? MealDiary::EXTRA_SNACK : 'extra'),
                    'eaten_timestamp' => $at->timestamp,
                    'composition' => [], 'cancelled_at' => null, 'legacy_fact' => $slot?->status === 'eaten',
                ]);
            }

            $entry->fill([
                'composition' => $draft->replaces_composition ? $draft->proposed_items : MealDiary::merge($entry->composition, $draft->proposed_items),
                'version' => $entry->exists ? $entry->version + 1 : 1,
                'score' => null, 'rating' => null, 'feedback' => null, 'evaluated_version' => null,
            ]);
            $entry->save();
            if ($slot !== null && $slot->status !== 'eaten') {
                Planner::markEaten($profile, $slot, $at, null, null);
            }

            $draft->update([
                'state' => 'confirmed', 'entry_id' => $entry->id, 'confirmed_items' => $draft->proposed_items,
            ]);
            if ($photo !== null) {
                $this->movePhoto($photo, $draft, $entry, $profile);
            } else {
                $draft->photos()->update(['entry_id' => $entry->id]);
            }

            EvaluateNutritionMealEntry::dispatch($draft->id, $entry->version)->onConnection('nutrition')->beforeCommit();

            return 'saved';
        }, attempts: 3);
    }

    private function movePhoto(NutritionMealPhoto $photo, NutritionMealDraft $draft, NutritionMealEntry $target, NutritionProfile $profile): void
    {
        $source = MealDiary::entries($profile)->lockForUpdate()->findOrFail($photo->entry_id);
        $sourceDraft = NutritionMealDraft::query()->lockForUpdate()->findOrFail($photo->draft_id);
        $photo->update(['entry_id' => $target->id, 'draft_id' => $draft->id]);

        $remaining = $sourceDraft->photos()->get();
        $movedItems = $remaining->isEmpty() ? $sourceDraft->confirmed_items ?? [] : $photo->observations['items'] ?? [];
        $movedNames = array_map(fn (array $item) => MealDiary::key($item['name']), $movedItems);
        $sourceNames = $source->photos()->get()->flatMap(fn ($frame) => $frame->observations['items'] ?? [])
            ->map(fn (array $item) => MealDiary::key($item['name']))->all();
        $textNames = $source->drafts()->where('state', 'confirmed')->whereNotNull('text_report_index')->get()
            ->flatMap(fn ($textDraft) => $textDraft->confirmed_items ?? [])
            ->map(fn (array $item) => MealDiary::key($item['name']))->all();
        $remove = array_diff($movedNames, $sourceNames, $textNames);
        $sourceDraft->update(['confirmed_items' => $remaining->isEmpty() ? [] : array_values(array_filter(
            $sourceDraft->confirmed_items ?? [],
            fn (array $item) => ! in_array(MealDiary::key($item['name']), $remove, true),
        ))]);
        $composition = array_values(array_filter($source->composition,
            fn (array $item) => ! in_array(MealDiary::key($item['name']), $remove, true)));
        $cancelled = $composition === [] && $source->photos()->doesntExist() && ! $source->legacy_fact;
        $source->update([
            'composition' => $composition, 'version' => $source->version + 1, 'score' => null,
            'rating' => null, 'feedback' => null, 'evaluated_version' => null,
            'cancelled_at' => $cancelled ? now() : null,
        ]);

        if ($cancelled && $source->plannedMeal !== null) {
            Planner::cancelMeal($profile, $source->plannedMeal);
        } elseif ($composition !== []) {
            EvaluateNutritionMealEntry::dispatch($sourceDraft->id, $source->version)->onConnection('nutrition')->beforeCommit();
        }
    }
}
