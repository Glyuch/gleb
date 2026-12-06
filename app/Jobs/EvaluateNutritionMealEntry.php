<?php

namespace App\Jobs;

use App\Models\NutritionMealDraft;
use App\Models\NutritionMealEntry;
use App\Models\NutritionProfile;
use App\Support\Nutrition\DiaryPhotoAnalysis;
use App\Support\Nutrition\MealDraftMessages;
use App\Support\Nutrition\Planner;
use App\Support\Nutrition\TelegramClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class EvaluateNutritionMealEntry implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $draftId, public int $version) {}

    public function handle(DiaryPhotoAnalysis $model, MealDraftMessages $messages): void
    {
        $draft = NutritionMealDraft::query()->find($this->draftId);
        $entry = $draft?->entry_id === null ? null : NutritionMealEntry::query()->find($draft->entry_id);
        if ($entry === null || $entry->cancelled_at !== null || $entry->version !== $this->version
            || $entry->evaluated_version === $this->version || $entry->composition === []) {
            return;
        }

        $profile = NutritionProfile::query()->findOrFail($entry->profile_id);
        if ($profile->status === 'paused') {
            return;
        }
        $evaluation = $model->evaluate($entry);
        $tg = app(TelegramClient::class);
        $tg->profileId = $profile->id;
        if ($evaluation === null) {
            if ($entry->refresh()->version === $this->version && $entry->cancelled_at === null) {
                $tg->send('Состав в дневнике. Разбор пока недоступен.', [
                    [$messages->button($draft, 'Повторить разбор', 'eval')],
                ], 'meal_evaluation', $draft->chat_id, ['meal_draft_id' => $draft->id]);
            }

            return;
        }

        $saved = DB::transaction(function () use ($entry, $profile, $evaluation): bool {
            $current = NutritionMealEntry::query()->lockForUpdate()->findOrFail($entry->id);
            if ($current->version !== $this->version || $current->evaluated_version === $this->version
                || $current->cancelled_at !== null) {
                return false;
            }

            if ($current->plannedMeal !== null) {
                Planner::updateEvaluation($profile, $current->plannedMeal, $evaluation);
            }
            $current->update([
                'feedback' => $evaluation['feedback'], 'score' => $evaluation['score'],
                'rating' => $current->plannedMeal?->rating ?? $evaluation['extra'],
                'evaluated_version' => $this->version,
            ]);

            return true;
        }, attempts: 3);

        if ($saved) {
            $tg->send(e($profile->displayName()).', '.e($evaluation['feedback']), null,
                'meal_evaluation', $draft->chat_id, ['meal_draft_id' => $draft->id]);
        }
    }
}
