<?php

namespace App\Actions\Nutrition;

use App\Models\NutritionConversation;
use App\Models\NutritionMessage;
use App\Models\NutritionNote;
use App\Models\NutritionProfile;
use App\Support\Nutrition\OpenAI;
use App\Support\Nutrition\TelegramClient;
use App\Support\Nutrition\Tg;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

class HandlePersonalNotes
{
    private const MAX_LENGTH = 1200;

    public function handle(NutritionProfile $profile, NutritionMessage $incoming, array $message): bool
    {
        $chatId = (int) ($message['chat']['id'] ?? 0);
        if ($chatId === 0 || ! isset($message['text'])) {
            return false;
        }
        $threadId = Tg::threadId($message);
        $text = Tg::messageText($message);
        $reply = (int) ($message['reply_to_message']['message_id'] ?? 0);
        if ($reply > 0 && $this->privateChat($profile, $message)) {
            $prompt = NutritionMessage::query()->where('profile_id', $profile->id)->where('direction', 'out')
                ->where('kind', 'personal_note')->where('telegram_message_id', $reply)->where('meta->chat_id', $chatId)
                ->whereNotNull('meta->edit_note_id')->latest('id')->first();
            if ($prompt !== null && ! str_starts_with($text, '/')) {
                $incoming->update(['kind' => 'personal_note']);
                $this->edit($profile, $chatId, $threadId, $prompt, $text);

                return true;
            }
        }

        if (preg_match('/^\/notes(?:@\w+)?(?:\s+(\d{1,3}))?$/iD', $text, $match) === 1) {
            $this->privateChat($profile, $message)
                ? $this->showList($profile, $chatId, $threadId, max(1, (int) ($match[1] ?? 1)))
                : $this->send($profile->id, $chatId, $threadId, 'Открой личку с Нутрией и отправь /notes.');

            return true;
        }

        if (preg_match('/^(?:запомни|сохрани\s+заметку)(?:[,.!]?\s+([\s\S]+))?[.!]?$/iuD', $text, $match) !== 1) {
            return false;
        }

        $incoming->update(['kind' => 'personal_note']);
        $conversation = NutritionConversation::query()->where('profile_id', $profile->id)->where('chat_id', $chatId)
            ->where('thread_id', $threadId)->latest('id')->first();
        $content = trim($match[1] ?? '');
        $note = $content === ''
            ? ($conversation === null ? null : $this->propose($conversation))
            : $this->create($profile->id, 'message:'.$incoming->id, $conversation?->id, $content);
        if ($note?->status === 'draft') {
            $this->present($note, $profile->id, $chatId, $threadId);
        } elseif ($note === null) {
            $this->send($profile->id, $chatId, $threadId, 'Напиши «запомни» и саму мысль, которую хочешь сохранить.');
        }

        return true;
    }

    public function afterConversation(NutritionConversation $conversation): void
    {
        $note = $this->propose($conversation);
        if ($note?->status === 'draft') {
            $this->present($note, (int) $conversation->profile_id, $conversation->chat_id, $conversation->thread_id);
        }
    }

    private function propose(NutritionConversation $conversation): ?NutritionNote
    {
        $profileId = (int) $conversation->profile_id;
        $key = 'conversation:'.$conversation->id;

        return Cache::lock('nutrition:notes:'.$key, 120)->get(function () use ($conversation, $profileId, $key): ?NutritionNote {
            $existing = $this->notes($profileId)->where('source_key', $key)->first();
            if ($existing !== null) {
                return $existing;
            }

            $firstMessageId = $conversation->messages()->where('direction', 'in')->oldest('id')->value('id');
            $messages = $conversation->messages()->where('id', '>', $firstMessageId ?? 0)
                ->where(fn (Builder $query) => $query->where('direction', 'in')->where('kind', 'text')
                    ->orWhere(fn (Builder $out) => $out->where('direction', 'out')->where('kind', 'conversation')->whereNotNull('telegram_message_id')))
                ->whereNotNull('content')->latest('id')->limit(18)->get()->reverse();

            if (! $messages->contains(fn (NutritionMessage $message) => $message->direction === 'in' && filled($message->content))) {
                return null;
            }

            $transcript = $messages->map(fn (NutritionMessage $message) => [
                'role' => $message->direction === 'in' ? 'Пользователь' : 'Нутрия',
                'text' => mb_substr(html_entity_decode((string) $message->content, ENT_QUOTES | ENT_HTML5), 0, 2500),
            ])->values()->all();
            $answer = OpenAI::text(
                json_encode($transcript, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                (string) config('nutrition.models.fast'),
                420,
                instructions: 'Выдели полезное наблюдение пользователя или явно согласованный следующий шаг. Верни одну короткую личную заметку по-русски. Сохраняй временный характер наблюдений. Не добавляй диагнозы, предположения и советы, которые пользователь не принимал. Для приветствий и разговора без вывода верни null.',
                format: [
                    'type' => 'json_schema', 'name' => 'personal_note', 'strict' => true,
                    'schema' => [
                        'type' => 'object', 'properties' => ['note' => ['type' => ['string', 'null']]],
                        'required' => ['note'], 'additionalProperties' => false,
                    ],
                ],
            );
            $note = json_decode($answer ?? '', true)['note'] ?? null;

            return is_string($note) && filled($note) ? $this->create($profileId, $key, $conversation->id, $note) : null;
        });
    }

    private function create(int $profileId, string $sourceKey, ?int $conversationId, string $content): NutritionNote
    {
        return NutritionNote::query()->firstOrCreate(
            ['profile_id' => $profileId, 'source_key' => $sourceKey],
            ['conversation_id' => $conversationId, 'content' => mb_substr(trim($content), 0, self::MAX_LENGTH)],
        );
    }

    public function callback(NutritionProfile $profile, array $callback): void
    {
        $this->telegram($profile->id)->answerCallback((string) $callback['id']);
        $message = $callback['message'] ?? [];
        if (! $this->privateChat($profile, $message)) {
            return;
        }
        $chatId = (int) $message['chat']['id'];
        $threadId = Tg::threadId($message);
        [, $action, $id, $version] = array_pad(explode(':', (string) $callback['data'], 4), 4, '');
        if (! ctype_digit($id)) {
            return;
        }
        if ($action === 'list') {
            $this->showList($profile, $chatId, $threadId, max(1, min(999, (int) $id)));

            return;
        }

        $note = $this->notes($profile->id)->where('status', '!=', 'discarded')->find($id);
        if ($note === null) {
            return;
        }

        if ($action === 'show' || (int) $version !== $note->version) {
            $this->show($note, $chatId, $threadId);

            return;
        }

        match ($action) {
            'save' => $this->changeStatus($note, $chatId, $threadId, 'saved'),
            'discard' => $this->changeStatus($note, $chatId, $threadId, 'discarded'),
            'delete' => $this->send($profile->id, $chatId, $threadId, 'Удалить эту заметку из личного контекста?', [[
                ['text' => 'Подтвердить удаление', 'callback_data' => $this->callbackData('discard', $note)],
            ]]),
            'edit' => $this->send($profile->id, $chatId, $threadId, 'Ответь на это сообщение полным текстом заметки.', meta: [
                'edit_note_id' => $note->id, 'edit_note_version' => $note->version, 'force_reply' => true,
            ]),
            default => null,
        };
    }

    private function changeStatus(NutritionNote $note, int $chatId, int $threadId, string $status): void
    {
        if ($status === 'saved' && $note->status !== 'draft') {
            return;
        }

        $patch = ['status' => $status, 'version' => $note->version + 1];
        if ($status === 'discarded') {
            $patch['content'] = '';
        }
        if ($this->notes((int) $note->profile_id)->whereKey($note->id)->where('version', $note->version)->update($patch) === 1) {
            $this->send((int) $note->profile_id, $chatId, $threadId, $status === 'saved' ? 'Заметка сохранена.' : 'Заметка удалена.');
        }
    }

    private function edit(NutritionProfile $profile, int $chatId, int $threadId, NutritionMessage $prompt, string $text): void
    {
        $note = $this->notes($profile->id)->where('status', '!=', 'discarded')->find($prompt->meta['edit_note_id']);
        if ($note === null || $text === '') {
            return;
        }
        $version = (int) ($prompt->meta['edit_note_version'] ?? 0);
        $this->notes($profile->id)->whereKey($note->id)->where('version', $version)->update([
            'content' => mb_substr(trim($text), 0, self::MAX_LENGTH), 'version' => $version + 1,
        ]);
        $this->show($note->refresh(), $chatId, $threadId);
    }

    public function context(NutritionConversation $conversation): array
    {
        if ($conversation->chat_id <= 0) {
            return [];
        }

        return $this->notes((int) $conversation->profile_id)->where('status', 'saved')
            ->latest('updated_at')->limit(8)->get(['content', 'created_at'])
            ->map(fn (NutritionNote $note) => ['date' => $note->created_at->toDateString(), 'text' => $note->content])->all();
    }

    private function present(NutritionNote $note, int $profileId, int $chatId, int $threadId): void
    {
        if ($chatId > 0) {
            $this->show($note, $chatId, $threadId);
        } else {
            $this->send($profileId, $chatId, $threadId, 'Черновик личной заметки готов. Открой личку с Нутрией и отправь /notes.');
        }
    }

    private function showList(NutritionProfile $profile, int $chatId, int $threadId, int $page): void
    {
        $notes = $this->notes($profile->id)->where('status', '!=', 'discarded')->latest('updated_at')->latest('id')
            ->offset(($page - 1) * 8)->limit(9)->get();
        if ($notes->isEmpty()) {
            $this->send($profile->id, $chatId, $threadId, 'На этой странице пока нет заметок.');

            return;
        }

        $buttons = $notes->take(8)->map(fn (NutritionNote $note) => [[
            'text' => ($note->status === 'draft' ? 'Черновик · ' : '').mb_substr($note->content, 0, 55),
            'callback_data' => $this->callbackData('show', $note),
        ]])->all();
        $navigation = [];
        if ($page > 1) {
            $navigation[] = ['text' => 'Назад', 'callback_data' => 'note:list:'.($page - 1)];
        }
        if ($notes->count() > 8) {
            $navigation[] = ['text' => 'Дальше', 'callback_data' => 'note:list:'.($page + 1)];
        }
        if ($navigation !== []) {
            $buttons[] = $navigation;
        }
        $this->send($profile->id, $chatId, $threadId, 'Твои личные заметки', $buttons);
    }

    private function show(NutritionNote $note, int $chatId, int $threadId): void
    {
        if ($note->status === 'discarded') {
            return;
        }
        $draft = $note->status === 'draft';
        $heading = ($draft ? 'Черновик личной заметки' : 'Личная заметка').' · '.$note->created_at->format('d.m.Y');
        $buttons = [[
            ['text' => 'Исправить', 'callback_data' => $this->callbackData('edit', $note)],
            ['text' => $draft ? 'Отклонить' : 'Удалить', 'callback_data' => $this->callbackData($draft ? 'discard' : 'delete', $note)],
        ]];
        if ($draft) {
            array_unshift($buttons, [['text' => 'Сохранить', 'callback_data' => $this->callbackData('save', $note)]]);
        }

        $this->send((int) $note->profile_id, $chatId, $threadId, $heading."\n\n".$note->content, $buttons);
    }

    private function notes(int $profileId): Builder
    {
        return NutritionNote::query()->where('profile_id', $profileId);
    }

    private function privateChat(NutritionProfile $profile, array $message): bool
    {
        return ($message['chat']['type'] ?? null) === 'private' && (int) ($message['chat']['id'] ?? 0) === $profile->telegram_user_id;
    }

    private function callbackData(string $action, NutritionNote $note): string
    {
        return 'note:'.$action.':'.$note->id.':'.$note->version;
    }

    private function telegram(int $profileId): TelegramClient
    {
        $telegram = app(TelegramClient::class);
        $telegram->profileId = $profileId;

        return $telegram;
    }

    private function send(int $profileId, int $chatId, int $threadId, string $text, ?array $buttons = null, array $meta = []): ?int
    {
        return $this->telegram($profileId)->send(e($text), $buttons, 'personal_note', $chatId, ['message_thread_id' => $threadId] + $meta);
    }
}
