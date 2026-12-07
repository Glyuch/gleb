<?php

namespace App\Jobs;

use App\Models\NutritionMealDraft;
use App\Models\NutritionMealPhoto;
use App\Models\NutritionMetric;
use App\Models\NutritionProfile;
use App\Support\Nutrition\DiaryPhotoAnalysis;
use App\Support\Nutrition\MealDiary;
use App\Support\Nutrition\MealDraftMessages;
use App\Support\Nutrition\TelegramClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class AnalyzeNutritionMealDraft implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $draftId, public int $mediaRevision) {}

    public function handle(DiaryPhotoAnalysis $vision, MealDraftMessages $messages): void
    {
        $draft = NutritionMealDraft::query()->find($this->draftId);
        if ($draft === null || $draft->media_revision !== $this->mediaRevision || $draft->state !== 'collecting') {
            return;
        }
        if ($draft->collect_until > now()->timestamp) {
            $this->release($draft->collect_until - now()->timestamp);

            return;
        }

        $profile = NutritionProfile::query()->find($draft->profile_id);
        if ($profile === null || $profile->status === 'paused') {
            return;
        }

        $frames = $draft->photos()->whereNull('observations')->orderBy('message_id')->limit(4)->get();
        $tg = app(TelegramClient::class);
        $tg->profileId = $profile->id;
        $images = [];
        $observations = [];
        foreach ($frames as $photo) {
            $image = $tg->downloadPhotoBase64($photo->file_id, timeout: 7);
            if ($image !== null) {
                $images[$photo->id] = $image;
            }
            $observations[$photo->id] = ['kind' => 'failed'];
        }

        $recognized = $images === [] ? null : $vision->inspect(array_values($images));
        foreach (array_keys($images) as $index => $photoId) {
            $observations[$photoId] = $recognized[$index] ?? ['kind' => 'failed'];
        }

        $ready = DB::transaction(function () use ($profile, $observations): ?NutritionMealDraft {
            $draft = NutritionMealDraft::query()->lockForUpdate()->find($this->draftId);
            if ($draft === null || $draft->media_revision !== $this->mediaRevision || $draft->state !== 'collecting') {
                return null;
            }

            foreach ($observations as $id => $observation) {
                NutritionMealPhoto::query()->where('draft_id', $draft->id)->findOrFail($id)->update(['observations' => $observation]);
            }

            if ($draft->photos()->whereNull('observations')->exists()) {
                self::dispatch($draft->id, $draft->media_revision)->onConnection('nutrition')->beforeCommit();

                return null;
            }

            $results = $draft->photos()->orderBy('message_id')->get()->pluck('observations');
            $food = $results->where('kind', 'food');
            $steps = $results->where('kind', 'steps')->whereNotNull('steps')->last()['steps'] ?? null;
            if ($food->isEmpty() && $results->where('kind', 'failed')->isEmpty()) {
                if ($steps !== null) {
                    NutritionMetric::query()->updateOrCreate(
                        ['profile_id' => $profile->id, 'date' => $profile->now()->toDateString(), 'type' => 'steps'],
                        ['value' => $steps],
                    );
                }
                $draft->update(['state' => 'cancelled']);

                return $draft;
            }

            $items = MealDiary::merge(...$food->pluck('items')->push($draft->proposed_items ?? [])->all());
            $draft->update([
                'state' => 'ready',
                'proposed_items' => $items,
                'question' => $food->pluck('question')->filter()->first(),
                'editing' => $items === [],
            ]);

            return $draft;
        }, attempts: 3);

        if ($ready === null) {
            return;
        }
        if ($ready->state === 'cancelled') {
            $stepCount = $ready->photos()->get()->pluck('observations')->where('kind', 'steps')->whereNotNull('steps')->last()['steps'] ?? null;
            $tg->send($stepCount === null ? 'Похоже, на фото нет еды или шагомера.' : 'Записал шаги: '.$stepCount.' 👌🏻', chatId: $ready->chat_id);

            return;
        }

        $messages->show($ready, $profile);
    }
}
