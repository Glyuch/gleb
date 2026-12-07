<?php

namespace App\Actions\Nutrition;

use App\Models\NutritionConversation;
use App\Models\NutritionMessage;
use App\Models\NutritionProfile;
use App\Support\Nutrition\TelegramClient;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class HandleConversationPhoto
{
    public function offer(HandleConversation $chat, NutritionConversation $conversation, NutritionProfile $profile, NutritionMessage $incoming, ?string $preferred = null): void
    {
        $chat->attach($conversation, $incoming);
        $photos = $this->photos($conversation, $incoming);
        $first = $photos->first();
        $choice = $first->meta['conversation_photo_choice'] ?? $preferred;
        if (is_string($choice)) {
            $this->select($chat, $conversation, $profile, $incoming, $choice);

            return;
        }
        if (! $chat->alreadyReplied($conversation, $first, 'conversation_photo_prompt')) {
            $chat->send($conversation, 'Обсудим фото или запишем его в дневник?', 'conversation_photo_prompt', $first, [[
                ['text' => 'Обсудить фото', 'callback_data' => 'conv:photo_talk:'.$first->id],
                ['text' => 'Записать в дневник', 'callback_data' => 'conv:photo_food:'.$first->id],
            ], [
                ['text' => 'Закончить разговор', 'callback_data' => 'conv:finish:'.$conversation->id],
            ]]);
        }
    }

    public function select(HandleConversation $chat, NutritionConversation $conversation, NutritionProfile $profile, NutritionMessage $source, string $choice): void
    {
        $photos = $this->photos($conversation, $source);
        $first = $photos->first();
        Cache::lock('nutrition:conversation:photo:'.$first->id, 200)->get(function () use ($chat, $conversation, $profile, $photos, $first, $choice): void {
            $first->refresh();
            $previous = $first->meta['conversation_photo_choice'] ?? null;
            if ($previous !== null && $previous !== $choice) {
                return;
            }

            $pending = $photos->filter(fn (NutritionMessage $photo) => ! ($photo->meta['conversation_photo_processed'] ?? false));
            if ($pending->isEmpty()) {
                return;
            }

            if ($choice === 'photo_food') {
                foreach ($pending as $photo) {
                    app(HandlePhoto::class)->handle(['message' => $photo->meta['message']], $profile);
                    $this->markProcessed($photo, $choice);
                }

                return;
            }

            $telegram = app(TelegramClient::class);
            $telegram->profileId = $profile->id;
            $images = [];
            $included = [];
            foreach ($pending->take(4) as $photo) {
                $sizes = $photo->meta['message']['photo'] ?? [];
                $fileId = (string) (end($sizes)['file_id'] ?? '');
                $image = $fileId === '' ? null : $telegram->downloadPhotoBase64($fileId, timeout: 7);
                if ($image !== null) {
                    $images[] = $image;
                    $included[] = $photo;
                }
            }

            if ($images === []) {
                $chat->send($conversation, 'Фото сейчас не загрузилось. Можешь повторить выбор.', 'conversation_photo_retry', $first);

                return;
            }
            if ($chat->answerPhotos($conversation, $first, $images, (string) $first->content)) {
                $first->update(['meta' => ['conversation_photo_choice' => $choice] + $first->meta]);
                foreach ($included as $photo) {
                    $this->markProcessed($photo, $choice);
                }
            }
        });
    }

    private function photos(NutritionConversation $conversation, NutritionMessage $incoming): Collection
    {
        $album = $incoming->meta['message']['media_group_id'] ?? null;

        return $conversation->messages()->where('direction', 'in')->where('kind', 'photo')
            ->when($album === null, fn ($query) => $query->whereKey($incoming->id),
                fn ($query) => $query->where('meta->message->media_group_id', $album))
            ->orderBy('id')->get();
    }

    private function markProcessed(NutritionMessage $photo, string $choice): void
    {
        $photo->update(['meta' => [
            'conversation_photo_choice' => $choice, 'conversation_photo_processed' => true,
        ] + $photo->meta]);
    }
}
