<?php

namespace App\Actions\Nutrition;

use App\Jobs\AnalyzeNutritionMealDraft;
use App\Models\NutritionMealDraft;
use App\Models\NutritionMealPhoto;
use App\Models\NutritionProfile;
use App\Support\Nutrition\MealDraftTarget;
use App\Support\Nutrition\Tg;
use Illuminate\Support\Facades\DB;

class CollectMealPhoto
{
    public function handle(array $update, NutritionProfile $profile): void
    {
        $message = $update['message'];
        $chatId = Tg::chatId($update);
        $messageId = (int) ($message['message_id'] ?? 0);
        $photos = $message['photo'];
        $fileId = (string) (end($photos)['file_id'] ?? '');
        if ($chatId === null || $messageId < 1 || $fileId === '') {
            return;
        }

        $sent = (int) ($message['date'] ?? $profile->now()->timestamp);
        $caption = trim((string) ($message['caption'] ?? ''));
        $albumId = filled($message['media_group_id'] ?? null) ? (string) $message['media_group_id'] : null;
        $replyId = (int) ($message['reply_to_message']['message_id'] ?? 0);

        DB::transaction(function () use ($profile, $chatId, $messageId, $fileId, $albumId, $sent, $caption, $replyId): void {
            NutritionProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            if (NutritionMealPhoto::query()->where('chat_id', $chatId)->where('message_id', $messageId)->exists()) {
                return;
            }

            $reply = $replyId > 0 ? MealDraftTarget::fromReply($profile, $chatId, $replyId) : null;
            $album = $albumId === null ? null : NutritionMealDraft::query()
                ->where('profile_id', $profile->id)->where('chat_id', $chatId)->where('album_id', $albumId)
                ->lockForUpdate()->first();
            $draft = $album ?? ($albumId === null && in_array($reply?->state, NutritionMealDraft::OPEN_STATES, true) ? $reply : null);
            if ($draft === null || ! in_array($draft->state, NutritionMealDraft::OPEN_STATES, true)) {
                $album?->update(['album_id' => null]);
                $draft = new NutritionMealDraft([
                    'profile_id' => $profile->id, 'chat_id' => $chatId,
                    'album_id' => $albumId, 'eaten_timestamp' => $sent,
                ]);
                $reply = $album?->state === 'confirmed' ? $album : $reply;
            } elseif ($draft->exists) {
                $draft = NutritionMealDraft::query()->lockForUpdate()->findOrFail($draft->id);
                $draft->media_revision++;
                $draft->version++;
                $draft->eaten_timestamp = min($draft->eaten_timestamp, $sent);
            }

            $delay = $albumId === null ? 0 : 3;
            $draft->fill(['state' => 'collecting', 'collect_until' => now()->timestamp + $delay]);
            if (filled($caption) || ! $draft->exists) {
                MealDraftTarget::apply($draft, $profile, $caption, $reply);
                if ($reply === null && $replyId > 0) {
                    $legacySlot = MealDraftTarget::legacySlotFromReply($profile, $chatId, $replyId);
                    if ($legacySlot !== null) {
                        MealDraftTarget::choose($draft, $profile, 's'.$legacySlot->id);
                    }
                }
            }
            $replacement = $profile->waiting('replace_photo');
            if (! $draft->exists && ! $draft->target_explicit && is_numeric($replacement)) {
                MealDraftTarget::choose($draft, $profile, 's'.$replacement);
                $profile->clearWaiting('replace_photo');
            }
            $draft->save();
            $draft->photos()->create([
                'chat_id' => $chatId, 'message_id' => $messageId, 'file_id' => $fileId,
                'sent_timestamp' => $sent, 'caption' => $caption === '' ? null : $caption,
            ]);

            AnalyzeNutritionMealDraft::dispatch($draft->id, $draft->media_revision)
                ->onConnection('nutrition')->delay($delay)->beforeCommit();
        }, attempts: 3);
    }
}
