<?php

namespace App\Actions\Nutrition;

use App\Jobs\AnalyzeNutritionMealDraft;
use App\Jobs\EvaluateNutritionMealEntry;
use App\Models\NutritionMeal;
use App\Models\NutritionMealDraft;
use App\Models\NutritionMealEntry;
use App\Models\NutritionMessage;
use App\Models\NutritionProfile;
use App\Support\Nutrition\ConfirmMealDraft;
use App\Support\Nutrition\DiaryIntent;
use App\Support\Nutrition\DiaryPhotoAnalysis;
use App\Support\Nutrition\DiaryTextComposition;
use App\Support\Nutrition\MealDiary;
use App\Support\Nutrition\MealDraftMessages;
use App\Support\Nutrition\MealDraftTarget;
use App\Support\Nutrition\MealPlan;
use App\Support\Nutrition\Planner;
use App\Support\Nutrition\TelegramClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class HandleMealDraft
{
    public function __construct(private MealDraftMessages $messages, private DiaryPhotoAnalysis $ai, private ConfirmMealDraft $confirmation) {}

    public function text(array $message, NutritionProfile $profile, int $chatId): bool
    {
        $text = trim((string) ($message['text'] ?? ''));
        if ($text === '' || str_starts_with($text, '/')) {
            return false;
        }
        if ($this->answerHistory($text, $profile, $chatId)) {
            return true;
        }

        $replyId = (int) ($message['reply_to_message']['message_id'] ?? 0);
        $reply = $replyId > 0 ? MealDraftTarget::fromReply($profile, $chatId, $replyId) : null;
        $open = $this->openDrafts($profile, $chatId);
        $draft = $this->relatedDraft($open, $reply, $replyId);

        if (MealDraftTarget::destinationCommand($text)) {
            return $this->setDestination($profile, $chatId, $message, $reply, $replyId, $open, $draft);
        }

        if ($draft?->state !== 'ready') {
            return false;
        }
        if (preg_match('/^(вс[её] верно|подтверждаю|верно)[.!]?$/iuD', $text)) {
            $this->confirm($draft, $profile, $draft->version);

            return true;
        }
        if (str_ends_with($text, '?') || preg_match('/^(?:добавь|добавил|добавила|добавить|досыпал|доложил)\b/iu', $text) || (! $draft->editing && $reply === null
            && ! preg_match('/^(без |это |там был[аио]? |нет,)/iu', $text))) {
            return false;
        }
        if (! $draft->editing && $reply !== null && blank($draft->question)
            && ! preg_match('/^(без |это |там был[аио]? |нет,)/iu', $text)) {
            return false;
        }

        $this->correct($draft, $profile, $text, $message);

        return true;
    }

    /** Returns the intent for actions handled by HandleQuestion. */
    public function routeText(array $message, NutritionProfile $profile, int $chatId, DiaryTextComposition $composition, ?string $selectedIntent = null): string
    {
        $text = trim((string) ($message['text'] ?? ''));
        $replyId = (int) ($message['reply_to_message']['message_id'] ?? 0);
        $reply = $replyId > 0 ? MealDraftTarget::fromReply($profile, $chatId, $replyId) : null;
        $open = $this->openDrafts($profile, $chatId);
        $draft = $this->relatedDraft($open, $reply, $replyId);
        $intent = $selectedIntent ?? DiaryIntent::classify($text, $draft !== null, $reply !== null, $draft?->question);

        if ($intent === 'correct_draft' && $draft?->state === 'ready') {
            $this->correct($draft, $profile, $text, $message);

            return 'handled';
        }

        if ($intent === 'move_photo' && MealDraftTarget::type($text) !== null) {
            if ($this->setDestination($profile, $chatId, $message, $reply, $replyId, $open, $draft)) {
                return 'handled';
            }
        }

        if ($intent === 'add_food' || $intent === 'meal_report') {
            $reference = $this->messageTime($message, $profile);
            $reports = $composition->extract($text, $reference, addition: $intent === 'add_food');
            if ($reports === [] || collect($reports)->every(fn (array $report) => $report['items'] === [])) {
                if ($selectedIntent === 'meal_report') {
                    $this->recordTextMeal($message, $profile, $chatId, ['meal' => MealDraftTarget::type($text)], 0);
                } else {
                    $this->telegram($profile)->send('Напиши, какие продукты и порции нужно записать.', chatId: $chatId);
                }

                return 'handled';
            }
            if ($intent === 'add_food') {
                $this->addFood($profile, $chatId, $message, $reports[0], $reply, $draft, $reference);
            } else {
                foreach ($reports as $index => $report) {
                    if ($report['items'] !== []) {
                        $this->recordTextMeal($message, $profile, $chatId, $report, $index);
                    }
                }
            }

            return 'handled';
        }

        return $intent;
    }

    private function setDestination(NutritionProfile $profile, int $chatId, array $message, ?NutritionMealDraft $reply, int $replyId, Collection $open, ?NutritionMealDraft $draft): bool
    {
        $text = trim((string) ($message['text'] ?? ''));
        $type = MealDraftTarget::type($text);
        if ($type === null) {
            return false;
        }
        $addition = MealDraftTarget::addition($text);

        if ($draft === null && $reply?->state === 'confirmed' && $addition) {
            $this->offerMove($reply, $profile, $replyId, $text);

            return true;
        }
        if ($draft !== null) {
            $updated = $this->change($draft, fn (NutritionMealDraft $current) => MealDraftTarget::apply($current, $profile, $text));
            if ($updated !== null && $updated->state === 'ready') {
                $this->messages->show($updated, $profile);
            }

            return true;
        }
        if ($open->count() > 1) {
            $this->telegram($profile)->send('Есть несколько фото. Ответь этой командой на нужное фото или на вопрос к нему.', chatId: $chatId);

            return true;
        }
        if ($addition) {
            $recent = $this->drafts($profile, $chatId)->where('state', 'confirmed')
                ->where('updated_at', '>=', now()->subMinutes(30))->latest('id')->limit(2)->get();
            if ($recent->count() === 1) {
                $this->offerMove($recent->first(), $profile, 0, $text);
            } else {
                $this->telegram($profile)->send('Ответь этой командой на фото, которое хочешь переместить.', chatId: $chatId);
            }

            return true;
        }
        if ($type === MealDiary::EXTRA_SNACK) {
            $this->recordTextSnack($message, $profile, $chatId, [], 0);

            return true;
        }

        return false;
    }

    private function openDrafts(NutritionProfile $profile, int $chatId): Collection
    {
        return $this->drafts($profile, $chatId)->whereIn('state', NutritionMealDraft::OPEN_STATES)
            ->where('updated_at', '>=', now()->subMinutes(30))->latest('id')->limit(4)->get();
    }

    private function relatedDraft(Collection $open, ?NutritionMealDraft $reply, int $replyId): ?NutritionMealDraft
    {
        if ($replyId > 0) {
            return in_array($reply?->state, NutritionMealDraft::OPEN_STATES, true) ? $reply : null;
        }
        $editing = $open->where('editing', true);

        return match (true) {
            $editing->count() === 1 => $editing->first(),
            $open->count() === 1 => $open->first(),
            default => null,
        };
    }

    private function messageTime(array $message, NutritionProfile $profile): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestampUTC((int) ($message['date'] ?? $profile->now()->timestamp))
            ->setTimezone($profile->tz());
    }

    private function addFood(NutritionProfile $profile, int $chatId, array $message, array $report, ?NutritionMealDraft $reply, ?NutritionMealDraft $draft, CarbonImmutable $reference): void
    {
        $items = $report['items'];
        $type = $report['meal'];
        $explicitDate = $report['date'] ?? MealDraftTarget::date((string) ($message['text'] ?? ''), $reference);
        $date = $explicitDate ?? $reference->toDateString();
        $matchesOpenDraft = $draft !== null && ($type === null || $draft->target_type === $type)
            && ($explicitDate === null || $this->messageTime(['date' => $draft->eaten_timestamp], $profile)->toDateString() === $explicitDate);
        if ($matchesOpenDraft) {
            $updated = $this->change($draft, fn (NutritionMealDraft $current) => $current->fill([
                'proposed_items' => MealDiary::merge($current->proposed_items ?? [], $items),
                'editing' => false,
            ]));
            if ($updated?->state === 'ready') {
                $this->messages->show($updated, $profile, replyTo: $message);
            }

            return;
        }

        $entries = MealDiary::entries($profile)->whereDate('meal_date', $date);
        if ($type !== null) {
            $entries->where('type', $type);
        } elseif ($reply?->state === 'confirmed' && $reply->entry_id !== null) {
            $entries = $explicitDate === null ? MealDiary::entries($profile)->whereKey($reply->entry_id) : $entries->whereKey($reply->entry_id);
        } else {
            $recent = $this->drafts($profile, $chatId)->where('state', 'confirmed')
                ->where('updated_at', '>=', now()->subMinutes(30))->select('entry_id');
            $entries->whereIn('id', $recent);
        }
        $matches = $entries->limit(2)->get();
        if ($matches->count() !== 1) {
            $this->telegram($profile)->send('Уточни, к какому приёму добавить продукты. Можно ответить на сообщение с записью.', chatId: $chatId);

            return;
        }
        $entry = $matches->first();
        $messageId = (int) ($message['message_id'] ?? 0);
        $addition = DB::transaction(function () use ($profile, $chatId, $entry, $messageId, $items): ?NutritionMealDraft {
            NutritionProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            if ($messageId > 0 && $this->drafts($profile, $chatId)->where('text_message_id', $messageId)->exists()) {
                return null;
            }

            return NutritionMealDraft::query()->create([
                'profile_id' => $profile->id, 'chat_id' => $chatId, 'text_message_id' => $messageId ?: null,
                'text_report_index' => 0, 'target_type' => $entry->type, 'target_explicit' => true,
                'target_entry_id' => $entry->id, 'target_planned_meal_id' => $entry->planned_meal_id,
                'target_version' => $entry->version, 'target_addition' => true, 'eaten_timestamp' => $entry->eaten_timestamp,
                'collect_until' => now()->timestamp, 'state' => 'ready', 'proposed_items' => $items,
            ]);
        }, attempts: 3);
        if ($addition !== null) {
            $this->messages->show($addition, $profile, replyTo: $message);
        }
    }

    public function recordTextSnack(array $message, NutritionProfile $profile, int $chatId, array $report, int $index): void
    {
        $this->recordTextMeal($message, $profile, $chatId, ['meal' => MealDiary::EXTRA_SNACK, ...$report], $index);
    }

    private function recordTextMeal(array $message, NutritionProfile $profile, int $chatId, array $report, int $index): void
    {
        $text = (string) ($message['text'] ?? '');
        $messageId = (int) ($message['message_id'] ?? 0);
        $reference = $this->messageTime($message, $profile);
        $date = $report['date'] ?? MealDraftTarget::date($text, $reference);
        $at = $date === null ? $reference : CarbonImmutable::parse($date.' '.$reference->format('H:i:s'), $profile->tz());
        if (isset($report['time'])) {
            $at = $at->setTimeFromTimeString($report['time']);
        }
        $type = $report['meal'] ?? null;
        $isSnack = $type === MealDiary::EXTRA_SNACK;
        $items = $report['items'] ?? [];
        if ($items === [] && filled($report['food'] ?? null)) {
            $items = DiaryPhotoAnalysis::items([['name' => $report['food']]]);
        }

        [$draft, $result] = DB::transaction(function () use ($profile, $chatId, $messageId, $index, $at, $items, $type, $isSnack): array {
            NutritionProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $existing = $messageId > 0 ? $this->drafts($profile, $chatId)
                ->where('text_message_id', $messageId)->where('text_report_index', $index)->first() : null;
            if ($existing !== null) {
                return [$existing, null];
            }

            $draft = new NutritionMealDraft([
                'profile_id' => $profile->id, 'chat_id' => $chatId, 'text_message_id' => $messageId ?: null,
                'text_report_index' => $index, 'eaten_timestamp' => $at->timestamp, 'collect_until' => now()->timestamp,
                'state' => 'ready', 'proposed_items' => $items, 'editing' => $items === [],
            ]);
            if ($isSnack) {
                MealDraftTarget::choose($draft, $profile, 'snack');
            } elseif (in_array($type, MealPlan::TYPES, true)) {
                Planner::ensureDay($profile, $at);
                $slot = NutritionMeal::query()->where('profile_id', $profile->id)
                    ->whereDate('date', $at->toDateString())->where('type', $type)->firstOrFail();
                MealDraftTarget::choose($draft, $profile, 's'.$slot->id);
            } else {
                MealDraftTarget::suggest($draft, $profile, $at);
            }
            $draft->save();

            return [$draft, $isSnack && $items !== [] ? $this->confirmation->handle($draft, $profile, $draft->version) : 'prompt'];
        }, attempts: 3);

        if ($result === 'saved') {
            $this->sendReceipt($draft, $profile);
        } elseif ($result === 'prompt') {
            $this->messages->show($draft, $profile);
        }
    }

    public function callback(array $callback, NutritionProfile $profile, int $chatId): void
    {
        [, $action, $id, $version, $target] = array_pad(explode(':', (string) $callback['data'], 5), 5, '');
        $tg = $this->telegram($profile);
        $tg->answerCallback((string) $callback['id']);
        $draft = ctype_digit($id) ? $this->drafts($profile, $chatId)->find($id) : null;
        if ($draft === null) {
            return;
        }
        if ($draft->version !== (int) $version) {
            if (in_array($draft->state, NutritionMealDraft::OPEN_STATES, true)) {
                $this->messages->show($draft, $profile, notice: 'Черновик обновился.');
            }

            return;
        }

        if ($draft->state === 'confirmed') {
            $this->confirmedAction($action, $target, $draft, $profile);

            return;
        }
        if (! in_array($draft->state, NutritionMealDraft::OPEN_STATES, true)) {
            return;
        }

        match ($action) {
            'ok' => $this->confirm($draft, $profile, (int) $version),
            'pick' => $this->messages->show($draft, $profile, chooseTarget: true),
            'set' => $this->choose($draft, $profile, $target),
            'retry' => $this->retry($draft),
            'edit' => $this->askCorrection($draft, $profile),
            'cancel' => $this->cancel($draft, $profile),
            default => null,
        };
    }

    public function editEntry(NutritionMealEntry $entry, NutritionProfile $profile, int $chatId, ?string $correction = null): void
    {
        $draft = NutritionMealDraft::query()->create([
            'profile_id' => $profile->id, 'chat_id' => $chatId, 'target_entry_id' => $entry->id,
            'target_planned_meal_id' => $entry->planned_meal_id, 'target_type' => $entry->type,
            'target_explicit' => true, 'eaten_timestamp' => $entry->eaten_timestamp,
            'collect_until' => now()->timestamp, 'target_version' => $entry->version, 'state' => 'ready',
            'proposed_items' => $entry->composition, 'editing' => true, 'replaces_composition' => true,
        ]);
        if ($correction !== null) {
            $this->correct($draft, $profile, $correction);

            return;
        }

        $this->messages->show($draft, $profile, notice: 'Напиши, какие продукты добавить, заменить или убрать.');
    }

    private function confirmedAction(string $action, string $target, NutritionMealDraft $draft, NutritionProfile $profile): void
    {
        $entry = MealDiary::entries($profile)->find($draft->entry_id);
        if ($entry === null) {
            return;
        }
        $tg = $this->telegram($profile);

        if ($action === 'eval') {
            if ($entry->evaluated_version === $entry->version && filled($entry->feedback)) {
                $tg->send(e($entry->feedback), null, 'meal_evaluation', $draft->chat_id);
            } else {
                EvaluateNutritionMealEntry::dispatch($draft->id, $entry->version)->onConnection('nutrition');
            }

            return;
        }
        if ($action === 'revise') {
            $this->editEntry($entry, $profile, $draft->chat_id);

            return;
        }
        if ($action === 'remove') {
            $tg->send('Отменить запись «'.MealDiary::label($entry->type).'» за '.$entry->eatenAt($profile->tz())->format('d.m H:i').'?', [
                [$this->messages->button($draft, 'Подтвердить отмену', 'delete', (string) $entry->version)],
            ], chatId: $draft->chat_id);

            return;
        }
        if ($action === 'delete' && ctype_digit($target)) {
            $cancelled = DB::transaction(function () use ($entry, $profile, $target): bool {
                $record = MealDiary::entries($profile)->lockForUpdate()->find($entry->id);
                if ($record === null || $record->version !== (int) $target) {
                    return false;
                }
                if ($record->plannedMeal !== null) {
                    Planner::cancelMeal($profile, $record->plannedMeal);
                } else {
                    MealDiary::cancelRecord($record);
                }

                return true;
            }, attempts: 3);
            $tg->send($cancelled ? 'Запись отменена.' : 'Запись обновилась. Проверь её в дневнике.', chatId: $draft->chat_id);
        }
    }

    private function answerHistory(string $text, NutritionProfile $profile, int $chatId): bool
    {
        $type = MealDraftTarget::type($text);
        $personal = preg_match('/(?:что\s+(?:я\s+)?(?:ел[аи]?|съел[аи]?)|что я записал[аи]?)/iu', $text);
        $aboutMeal = $type !== null && preg_match('/какой состав|что было в/iu', $text);
        if (! $personal && ! $aboutMeal) {
            return false;
        }
        $date = MealDraftTarget::date($text, $profile->now()) ?? $profile->now()->toDateString();
        $rows = MealDiary::history($profile, $date, $date)->filter(fn (array $row) => $type === null || $row['type'] === $type);
        $lines = $rows->map(fn (array $row) => $row['label'].($row['time'] === null ? '' : ' · '.$row['time'])
            .' — '.($row['composition'] === [] ? 'состав не записан' : e(MealDiary::describe($row['composition']))));
        $this->telegram($profile)->send($lines->isEmpty() ? 'В дневнике пока нет такой записи. Можно прислать фото или уточнить дату.' : $lines->implode("\n"), chatId: $chatId);

        return true;
    }

    private function choose(NutritionMealDraft $draft, NutritionProfile $profile, string $target): void
    {
        $updated = $this->change($draft, fn (NutritionMealDraft $current) => MealDraftTarget::choose($current, $profile, $target));
        if ($updated !== null) {
            $this->messages->show($updated, $profile);
        }
    }

    private function askCorrection(NutritionMealDraft $draft, NutritionProfile $profile): void
    {
        if ($draft->state !== 'ready') {
            return;
        }

        $updated = $this->change($draft, fn (NutritionMealDraft $current) => $current->editing = true);
        if ($updated !== null) {
            $this->messages->show($updated, $profile, notice: 'Напиши, какие продукты добавить, заменить или убрать.');
        }
    }

    private function correct(NutritionMealDraft $draft, NutritionProfile $profile, string $text, array $message = []): void
    {
        $messageId = (int) ($message['message_id'] ?? 0);
        if ($messageId > 0 && NutritionMessage::query()->where('profile_id', $profile->id)
            ->where('direction', 'out')->where('kind', 'meal_draft')->whereNotNull('telegram_message_id')
            ->where('meta->chat_id', $draft->chat_id)->where('meta->meal_draft_id', $draft->id)
            ->where('meta->reply_to_message_id', $messageId)->exists()) {
            return;
        }

        $question = filled($draft->question) ? 'На вопрос «'.$draft->question.'» ответили: ' : '';
        $items = $this->ai->revise($draft->proposed_items ?? [], $question.$text);
        if ($items === null && empty($draft->proposed_items) && $draft->editing) {
            $parts = preg_split('/[,;\n]+/u', $text) ?: [];
            $items = DiaryPhotoAnalysis::items(array_map(fn ($name) => ['name' => $name], $parts));
        }
        if ($items === null) {
            $this->messages->show($draft, $profile, notice: 'Уточни, какой продукт или порцию изменить.', replyTo: $message);

            return;
        }

        $updated = $this->change($draft, fn (NutritionMealDraft $current) => $current->fill([
            'proposed_items' => $items, 'question' => null, 'editing' => false,
        ]));
        if ($updated !== null) {
            $this->messages->show($updated, $profile, notice: 'Уточнение учтено.', replyTo: $message);
        }
    }

    private function confirm(NutritionMealDraft $draft, NutritionProfile $profile, int $version): void
    {
        $result = $this->confirmation->handle($draft, $profile, $version);
        if ($result === 'saved') {
            $this->sendReceipt($draft, $profile);
        } elseif ($result === 'changed') {
            $this->messages->show($draft->refresh(), $profile, notice: 'Запись обновилась. Проверь итоговый состав.');
        } elseif ($result === 'unavailable' && in_array($draft->refresh()->state, NutritionMealDraft::OPEN_STATES, true)) {
            $this->messages->show($draft, $profile);
        }
    }

    private function sendReceipt(NutritionMealDraft $draft, NutritionProfile $profile): void
    {
        $entry = MealDiary::entries($profile)->withCount('photos')->findOrFail($draft->refresh()->entry_id);
        $count = $entry->photos_count + (filled($entry->plannedMeal?->photo_file_id) ? 1 : 0);
        $text = 'Записал: '.MealDiary::label($entry->type).' · '.$entry->eatenAt($profile->tz())->format('d.m H:i')
            ."\n".e(MealDiary::describe($entry->composition)).($count > 0 ? "\nФото: ".$count : '');
        $buttons = [
            [$this->messages->button($draft, 'Изменить состав', 'revise'), $this->messages->button($draft, 'Разбор', 'eval')],
            [$this->messages->button($draft, 'Отменить запись', 'remove')],
        ];
        $this->telegram($profile)->send($text, $buttons, 'meal_saved', $draft->chat_id, ['meal_draft_id' => $draft->id]);
    }

    private function retry(NutritionMealDraft $draft): void
    {
        $this->change($draft, function (NutritionMealDraft $current): void {
            foreach ($current->photos()->get() as $photo) {
                if (($photo->observations['kind'] ?? null) === 'failed') {
                    $photo->update(['observations' => null]);
                }
            }

            $current->fill(['state' => 'collecting', 'collect_until' => now()->timestamp]);
            $current->media_revision++;
            AnalyzeNutritionMealDraft::dispatch($current->id, $current->media_revision)->onConnection('nutrition')->beforeCommit();
        });
    }

    private function cancel(NutritionMealDraft $draft, NutritionProfile $profile): void
    {
        if ($this->change($draft, fn (NutritionMealDraft $current) => $current->state = 'cancelled') !== null) {
            $this->telegram($profile)->send('Черновик отменён.', chatId: $draft->chat_id);
        }
    }

    private function offerMove(NutritionMealDraft $source, NutritionProfile $profile, int $replyId, string $text): void
    {
        $photo = $replyId > 0 ? $source->photos()->where('message_id', $replyId)->first() : null;
        $photos = $source->photos()->limit(2)->get();
        $photo ??= $photos->count() === 1 ? $photos->first() : null;
        if ($photo === null || $photo->entry_id === null) {
            $this->telegram($profile)->send('Ответь командой на конкретное фото, которое хочешь переместить.', chatId: $source->chat_id);

            return;
        }
        $items = $source->photos()->count() === 1 ? $source->confirmed_items : ($photo->observations['items'] ?? []);
        $draft = new NutritionMealDraft([
            'profile_id' => $profile->id, 'chat_id' => $source->chat_id, 'source_photo_id' => $photo->id,
            'eaten_timestamp' => $photo->sent_timestamp, 'collect_until' => now()->timestamp,
            'state' => 'ready', 'proposed_items' => $items ?? [], 'editing' => empty($items),
        ]);
        MealDraftTarget::apply($draft, $profile, $text);
        $draft->save();
        $this->messages->show($draft, $profile, notice: 'Подтверди перенос сохранённого фото.');
    }

    private function drafts(NutritionProfile $profile, int $chatId): Builder
    {
        return NutritionMealDraft::query()->where('profile_id', $profile->id)->where('chat_id', $chatId);
    }

    private function change(NutritionMealDraft $draft, callable $update): ?NutritionMealDraft
    {
        return DB::transaction(function () use ($draft, $update): ?NutritionMealDraft {
            $current = NutritionMealDraft::query()->lockForUpdate()->findOrFail($draft->id);
            if (! in_array($current->state, NutritionMealDraft::OPEN_STATES, true) || $current->version !== $draft->version) {
                return null;
            }
            if ($update($current) === false) {
                return null;
            }
            $current->version++;
            $current->save();

            return $current;
        }, attempts: 3);
    }

    private function telegram(NutritionProfile $profile): TelegramClient
    {
        $telegram = app(TelegramClient::class);
        $telegram->profileId = $profile->id;

        return $telegram;
    }
}
