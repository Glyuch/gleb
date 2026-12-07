<?php

namespace App\Actions\Nutrition;

use App\Models\NutritionConversation;
use App\Models\NutritionMealDraft;
use App\Models\NutritionMessage;
use App\Models\NutritionProfile;
use App\Support\Nutrition\DiaryIntent;
use App\Support\Nutrition\MealDiary;
use App\Support\Nutrition\MealDraftTarget;
use App\Support\Nutrition\OpenAI;
use App\Support\Nutrition\TelegramClient;
use App\Support\Nutrition\Tg;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class HandleConversation
{
    private const START = '/^(?:нутрия[,!]\s*)?(?:просто\s+)?(?:(?:давай(?:те)?\s+)?(?:поболтаем|поговорим)|хочу\s+(?:поболтать|поговорить))(?:\s+((?:о|об|про|насч[её]т)\s+[^\n]+))?[\s.!🙂😊:)]*$/iuD';

    private const END = '/^(?:верн[её]мся\s+к\s+дневнику|законч(?:или|им|ить)\s+(?:разговор|беседу|чат)|закончили(?=$|[\s,.!]))(?:$|[\s,.!])/iu';

    private const RECORD = '/^запиш(?:и|ите)(?=$|[\s,.!])/iu';

    private const DIARY_CUE = '/^(?:добавь|добавил[аи]?|прикрепи|перенеси|исправь|переоцени|удали|отмени)(?=$|[\s,.!])/iu';

    private const INSTRUCTIONS = 'Ты Нутрия, собеседник для спокойного обсуждения. Продолжай текущую тему и учитывай ответы на свои вопросы. Помоги разобраться шаг за шагом. Если не хватает важной детали, задай один конкретный вопрос. Отвечай естественно по-русски. Данные профиля и диалога являются контекстом. Сообщай только о действиях, которые реально выполнены приложением.';

    public function handle(NutritionProfile $profile, NutritionMessage $incoming, array $message): bool
    {
        $chatId = (int) ($message['chat']['id'] ?? 0);
        if ($chatId === 0) {
            return false;
        }
        $threadId = Tg::threadId($message);
        $text = Tg::messageText($message);
        $conversation = $this->active($profile, $chatId, $threadId);

        if (isset($message['photo'])) {
            if ($incoming->conversation_id !== null && $conversation?->id !== $incoming->conversation_id) {
                return true;
            }
            if ($conversation === null) {
                return false;
            }
            $ends = preg_match(self::END, $text) === 1;
            if ($ends) {
                $this->finish($conversation);
            }
            $photo = app(HandleConversationPhoto::class);
            if ($ends || $this->explicitPhotoTarget($text)) {
                if ($ends && ! isset($message['media_group_id'])) {
                    return false;
                }
                $photo->offer($this, $conversation, $profile, $incoming, 'photo_food');
            } else {
                $photo->offer($this, $conversation, $profile, $incoming);
            }

            return true;
        }

        if (preg_match('/^\/chat(?:@\w+)?(?:\s+([\s\S]+))?$/iuD', $text, $match) === 1 || preg_match(self::START, $text, $match) === 1) {
            $this->start($profile, $incoming, $message, trim($match[1] ?? ''));

            return true;
        }

        if (preg_match('/^\/diary(?:@\w+)?$/iD', $text) === 1 || preg_match(self::END, $text) === 1) {
            if ($conversation !== null) {
                $this->finish($conversation);
            } else {
                $this->telegram($profile->id)->send('Сейчас открыт дневник. Можешь прислать фото еды.', chatId: $chatId, meta: ['message_thread_id' => $threadId]);
            }

            return true;
        }

        if ($text === '' || str_starts_with($text, '/')) {
            return false;
        }
        if ($incoming->conversation_id !== null && $conversation?->id !== $incoming->conversation_id) {
            return true;
        }
        if ($conversation === null) {
            return false;
        }

        if (preg_match(self::RECORD, $text) === 1) {
            $this->touch($conversation);
            $this->toDiary($profile, $incoming, $message, 'meal_report');

            return true;
        }

        $replyId = (int) ($message['reply_to_message']['message_id'] ?? 0);
        $replyDraft = $replyId > 0 ? MealDraftTarget::fromReply($profile, $chatId, $replyId) : null;
        if ($replyDraft !== null && app(HandleMealDraft::class)->text($message, $profile, $chatId)) {
            $this->touch($conversation);

            return true;
        }

        if ($replyDraft !== null || preg_match(self::DIARY_CUE, $text) === 1) {
            return $this->chooseTextAction($profile, $conversation, $incoming, $message, $text, $replyDraft);
        }

        $this->answer($conversation, $incoming, $text);

        return true;
    }

    private function explicitPhotoTarget(string $caption): bool
    {
        return MealDraftTarget::destinationCommand($caption)
            || preg_match('/(?<!\pL)(?:запиш(?:и|ите)|в\s+дневник)(?!\pL)/iu', $caption) === 1;
    }

    private function chooseTextAction(NutritionProfile $profile, NutritionConversation $conversation, NutritionMessage $incoming, array $message, string $text, ?NutritionMealDraft $replyDraft): bool
    {
        $this->attach($conversation, $incoming);
        if ($this->alreadyReplied($conversation, $incoming, 'conversation_choice')
            || $this->alreadyReplied($conversation, $incoming, 'conversation')) {
            return true;
        }

        $hasDraft = $replyDraft !== null || NutritionMealDraft::query()
            ->where('profile_id', $profile->id)->where('chat_id', $conversation->chat_id)
            ->whereIn('state', NutritionMealDraft::OPEN_STATES)->where('updated_at', '>=', now()->subMinutes(30))->exists();
        $intent = DiaryIntent::classify($text, $hasDraft, $replyDraft !== null, $replyDraft?->question, $this->context($conversation, $incoming, limit: 4));
        if (in_array($intent, ['meal_report', 'add_food', 'correct_draft', 'correct_meal', 'move_photo', 'cancel_meal', 'replace_photo'], true)) {
            $this->toDiary($profile, $incoming, $message, $intent);

            return true;
        }
        if ($intent === 'unclear') {
            $this->send($conversation, 'Продолжим обсуждение или внесём это в дневник?', 'conversation_choice', $incoming, [[
                ['text' => 'Обсудить', 'callback_data' => 'conv:discuss:'.$incoming->id],
                ['text' => 'В дневник', 'callback_data' => 'conv:record:'.$incoming->id],
            ]]);

            return true;
        }

        $this->answer($conversation, $incoming, $text);

        return true;
    }

    public function start(NutritionProfile $profile, NutritionMessage $incoming, array $message, string $topic = ''): void
    {
        $chatId = (int) ($message['chat']['id'] ?? 0);
        if ($chatId === 0) {
            return;
        }
        $threadId = Tg::threadId($message);
        $conversation = DB::transaction(function () use ($profile, $incoming, $chatId, $threadId): NutritionConversation {
            NutritionProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $existing = $incoming->conversation_id === null ? null : $this->scope($profile, $chatId, $threadId)->find($incoming->conversation_id);
            if ($existing !== null) {
                return $existing;
            }

            $conversation = $this->active($profile, $chatId, $threadId);
            if ($conversation === null) {
                $this->scope($profile, $chatId, $threadId)->whereNull('ended_at')->update(['ended_at' => now()]);
                $conversation = NutritionConversation::query()->create([
                    'profile_id' => $profile->id, 'chat_id' => $chatId, 'thread_id' => $threadId, 'last_activity_at' => now(),
                ]);
            }
            $this->attach($conversation, $incoming);

            return $conversation;
        }, attempts: 3);

        if ($conversation->ended_at === null) {
            $this->answer($conversation, $incoming, $topic, greeting: $topic === '');
        }
    }

    public function callback(NutritionProfile $profile, array $callback): void
    {
        $this->telegram($profile->id)->answerCallback((string) $callback['id']);
        [, $action, $id] = array_pad(explode(':', (string) $callback['data'], 3), 3, '');
        $message = $callback['message'] ?? [];
        $chatId = (int) ($message['chat']['id'] ?? 0);
        if ($chatId === 0 || ! ctype_digit($id)) {
            return;
        }
        $scope = $this->scope($profile, $chatId, Tg::threadId($message));

        if ($action === 'finish') {
            $conversation = $scope->find($id);
            if ($conversation !== null) {
                $this->finish($conversation);
            }

            return;
        }

        $incoming = NutritionMessage::query()->where('profile_id', $profile->id)->where('direction', 'in')
            ->whereIn('conversation_id', $scope->select('id'))->find($id);
        if ($incoming === null) {
            return;
        }
        $conversation = NutritionConversation::query()->findOrFail($incoming->conversation_id);
        if ($incoming->kind === 'photo' && in_array($action, ['photo_food', 'photo_talk'], true)) {
            app(HandleConversationPhoto::class)->select($this, $conversation, $profile, $incoming, $action);

            return;
        }

        if ($incoming->kind !== 'text' || $conversation->ended_at !== null) {
            return;
        }
        if ($action === 'discuss') {
            $this->answer($conversation, $incoming, (string) $incoming->content);
        } elseif ($action === 'record') {
            $text = (string) $incoming->content;
            $intent = preg_match('/^добав(?:ь|ил)/iu', $text) === 1 ? 'add_food' : 'meal_report';
            $this->toDiary($profile, $incoming, $incoming->meta['message'] ?? [], $intent);
        }
    }

    public function answer(NutritionConversation $conversation, NutritionMessage $incoming, string $text, bool $greeting = false): void
    {
        Cache::lock('nutrition:conversation:reply:'.$incoming->id, 200)->get(function () use ($conversation, $incoming, $text, $greeting): void {
            if ($this->alreadyReplied($conversation, $incoming, 'conversation')) {
                return;
            }
            $this->attach($conversation, $incoming);
            $answer = $greeting
                ? 'Давай поболтаем 🙂 Что хочешь обсудить?'
                : OpenAI::text($this->prompt($conversation, $incoming, $text), (string) config('nutrition.models.chat'), 800, instructions: self::INSTRUCTIONS);

            $this->send($conversation, $answer ?? 'Ответ сейчас не дошёл. Можешь повторить реплику, продолжим разговор.', 'conversation', $incoming);
        });
    }

    public function answerPhotos(NutritionConversation $conversation, NutritionMessage $source, array $images, string $caption): bool
    {
        $prompt = $this->prompt($conversation, $source, $caption === '' ? 'Обсудим это фото.' : $caption);
        $answer = OpenAI::visionBatch($images, $prompt, 800, instructions: self::INSTRUCTIONS);

        return $this->send($conversation, $answer ?? 'Не получилось разобрать фото. Можешь повторить выбор или описать его словами.', 'conversation', $source) !== null
            && $answer !== null;
    }

    public function attach(NutritionConversation $conversation, NutritionMessage $incoming): void
    {
        if ($incoming->conversation_id === null) {
            $incoming->update(['conversation_id' => $conversation->id]);
        }
        $this->touch($conversation);
    }

    public function send(NutritionConversation $conversation, string $text, string $kind, ?NutritionMessage $source = null, ?array $buttons = null): ?int
    {
        $buttons ??= [[['text' => 'Закончить разговор', 'callback_data' => 'conv:finish:'.$conversation->id]]];

        return $this->telegram((int) $conversation->profile_id)->send(e(mb_substr($text, 0, 3600)), $buttons, $kind, $conversation->chat_id, [
            'conversation_id' => $conversation->id, 'source_log_id' => $source?->id,
            'reply_to_message_id' => $source?->telegram_message_id, 'message_thread_id' => $conversation->thread_id,
        ]);
    }

    public function alreadyReplied(NutritionConversation $conversation, NutritionMessage $source, string $kind): bool
    {
        return $conversation->messages()->where('direction', 'out')->where('kind', $kind)->whereNotNull('telegram_message_id')
            ->where('meta->source_log_id', $source->id)->exists();
    }

    private function finish(NutritionConversation $conversation): void
    {
        if (NutritionConversation::query()->whereKey($conversation->id)->whereNull('ended_at')->update(['ended_at' => now()]) === 1) {
            $conversation->refresh();
            $this->send($conversation, 'Разговор завершён. Можно присылать фото еды.', 'conversation_end', buttons: []);
            app(HandlePersonalNotes::class)->afterConversation($conversation);
        }
    }

    private function context(NutritionConversation $conversation, NutritionMessage $incoming, int $limit = 14): array
    {
        return $conversation->messages()->where('id', '<', $incoming->id)
            ->where(fn (Builder $query) => $query->where('direction', 'in')->orWhere(fn (Builder $out) => $out
                ->where('kind', 'conversation')->whereNotNull('telegram_message_id')))
            ->latest('id')->limit($limit)->get()->reverse()
            ->map(fn (NutritionMessage $message) => [
                'role' => $message->direction === 'in' ? 'Пользователь' : 'Нутрия',
                'text' => mb_substr(html_entity_decode((string) ($message->content ?: '[фото]'), ENT_QUOTES | ENT_HTML5), 0, 3500),
            ])->values()->all();
    }

    private function prompt(NutritionConversation $conversation, NutritionMessage $incoming, string $text): string
    {
        return json_encode([
            'conversation' => $this->context($conversation, $incoming),
            'personal_notes' => app(HandlePersonalNotes::class)->context($conversation),
            'diary' => $this->diaryContext($conversation, $text),
            'message' => $text,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function diaryContext(NutritionConversation $conversation, string $text): array
    {
        if (preg_match('/(?:дневник[аеуы]?|что\s+(?:я\s+)?(?:ел[аи]?|съел[аи]?|поел[аи]?)|что\s+было\s+на)(?!\pL)/iu', $text) !== 1) {
            return [];
        }
        $profile = NutritionProfile::query()->find($conversation->profile_id);
        if ($profile === null) {
            return [];
        }
        $now = $profile->now();
        $date = MealDraftTarget::date($text, $now) ?? $now->toDateString();
        $facts = MealDiary::history($profile, $date, $date);

        if ($conversation->chat_id < 0) {
            $entries = NutritionMealDraft::query()->where('profile_id', $profile->id)->where('chat_id', $conversation->chat_id)
                ->where('state', 'confirmed')->whereNotNull('entry_id')->pluck('entry_id')->all();
            $facts = $facts->whereInStrict('entry_id', $entries);
        }

        return $facts->map(fn (array $fact) => [
            'meal' => $fact['label'],
            'time' => $fact['time'],
            'composition' => MealDiary::describe($fact['composition']),
        ])->values()->all();
    }

    private function toDiary(NutritionProfile $profile, NutritionMessage $incoming, array $message, string $intent): void
    {
        if ($incoming->meta['conversation_diary_routed'] ?? false) {
            return;
        }

        app(HandleQuestion::class)->handle(['message' => $message], $profile, $incoming, $intent);
        $incoming->update(['meta' => ['conversation_diary_routed' => true] + ($incoming->meta ?? [])]);
    }

    private function touch(NutritionConversation $conversation): void
    {
        NutritionConversation::query()->whereKey($conversation->id)->whereNull('ended_at')->update(['last_activity_at' => now()]);
    }

    private function active(NutritionProfile $profile, int $chatId, int $threadId): ?NutritionConversation
    {
        return $this->scope($profile, $chatId, $threadId)
            ->whereNull('ended_at')->where('last_activity_at', '>', now()->subMinutes(NutritionConversation::IDLE_MINUTES))->latest('id')->first();
    }

    private function scope(NutritionProfile $profile, int $chatId, int $threadId): Builder
    {
        return NutritionConversation::query()->where('profile_id', $profile->id)->where('chat_id', $chatId)->where('thread_id', $threadId);
    }

    private function telegram(int $profileId): TelegramClient
    {
        $telegram = app(TelegramClient::class);
        $telegram->profileId = $profileId;

        return $telegram;
    }
}
