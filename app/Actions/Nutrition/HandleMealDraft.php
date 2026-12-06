<?php

namespace App\Actions\Nutrition;

use App\Jobs\AnalyzeNutritionMealDraft;
use App\Jobs\EvaluateNutritionMealEntry;
use App\Models\NutritionMealDraft;
use App\Models\NutritionMealEntry;
use App\Models\NutritionProfile;
use App\Support\Nutrition\ConfirmMealDraft;
use App\Support\Nutrition\DiaryPhotoAnalysis;
use App\Support\Nutrition\MealDiary;
use App\Support\Nutrition\MealDraftMessages;
use App\Support\Nutrition\MealDraftTarget;
use App\Support\Nutrition\Planner;
use App\Support\Nutrition\TelegramClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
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
        $type = MealDraftTarget::type($text);
        $typeOnly = $type !== null && preg_match('/^\pL+[.!]?$/u', $text);
        if ($type === MealDiary::EXTRA_SNACK && preg_match('/^(?:это\s+|внеплановый\s+|ранний\s+)*перекус[.!]?$/iu', $text)) {
            $typeOnly = true;
        }
        $destination = $type !== null && (MealDraftTarget::addition($text) || $typeOnly);
        $open = $this->drafts($profile, $chatId)->whereIn('state', NutritionMealDraft::OPEN_STATES)
            ->latest('id')->limit(3)->get();
        $draft = in_array($reply?->state, NutritionMealDraft::OPEN_STATES, true) ? $reply : null;

        if ($destination) {
            if ($draft === null && $reply?->state === 'confirmed' && MealDraftTarget::addition($text)) {
                $this->offerMove($reply, $profile, $replyId, $text);

                return true;
            }
            if ($draft === null && $open->count() === 1) {
                $draft = $open->first();
            }
            if ($draft !== null) {
                $command = $text;
                $updated = $this->change($draft, function (NutritionMealDraft $current) use ($profile, $command): void {
                    MealDraftTarget::apply($current, $profile, $command);
                });
                if ($updated !== null) {
                    $this->messages->show($updated, $profile);
                }

                return true;
            }
            if ($open->count() > 1) {
                $this->telegram($profile)->send('Есть несколько фото. Ответь этой командой на нужное фото или на вопрос к нему.', chatId: $chatId);

                return true;
            }
            if (MealDraftTarget::addition($text)) {
                $recent = $this->drafts($profile, $chatId)->where('state', 'confirmed')
                    ->where('updated_at', '>=', now()->subMinutes(30))->latest('id')->limit(2)->get();
                if ($recent->count() === 1) {
                    $this->offerMove($recent->first(), $profile, 0, $text);
                } else {
                    $this->telegram($profile)->send('Ответь этой командой на фото, которое хочешь переместить.', chatId: $chatId);
                }

                return true;
            }

            if ($type === MealDiary::EXTRA_SNACK && $typeOnly) {
                $this->recordTextSnack($message, $profile, $chatId, [], 0);

                return true;
            }

            return false;
        }

        if ($replyId === 0 && $open->count() === 1) {
            $only = $open->first();
            if ($only->editing || preg_match('/^(вс[её] верно|подтверждаю|без |это |там был[аио]? |нет,)/iu', $text)) {
                $draft = $only;
            }
        }
        if ($draft?->state !== 'ready') {
            return false;
        }

        if (preg_match('/^(вс[её] верно|подтверждаю|верно)[.!]?$/iu', $text)) {
            $this->confirm($draft, $profile, $draft->version);

            return true;
        }
        if (str_ends_with($text, '?') && ! $draft->editing) {
            return false;
        }

        $this->correct($draft, $profile, $text);

        return true;
    }

    public function recordTextSnack(array $message, NutritionProfile $profile, int $chatId, array $report, int $index): void
    {
        $text = (string) ($message['text'] ?? '');
        $messageId = (int) ($message['message_id'] ?? 0);
        $reference = CarbonImmutable::createFromTimestampUTC((int) ($message['date'] ?? $profile->now()->timestamp))
            ->setTimezone($profile->tz());
        $date = $report['date'] ?? MealDraftTarget::date($text, $reference);
        $at = $date === null ? $reference : CarbonImmutable::parse($date.' '.$reference->format('H:i:s'), $profile->tz());
        if (isset($report['time'])) {
            $at = $at->setTimeFromTimeString($report['time']);
        }
        $items = $report['items'] ?? [];
        if ($items === [] && filled($report['food'] ?? null)) {
            $items = DiaryPhotoAnalysis::items([['name' => $report['food']]]);
        }

        [$draft, $result] = DB::transaction(function () use ($profile, $chatId, $messageId, $index, $at, $items): array {
            NutritionProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $existing = $messageId > 0 ? $this->drafts($profile, $chatId)
                ->where('text_message_id', $messageId)->where('text_report_index', $index)->first() : null;
            if ($existing !== null) {
                return [$existing, null];
            }

            $draft = NutritionMealDraft::query()->create([
                'profile_id' => $profile->id, 'chat_id' => $chatId, 'text_message_id' => $messageId > 0 ? $messageId : null,
                'text_report_index' => $index, 'target_type' => MealDiary::EXTRA_SNACK, 'target_explicit' => true,
                'eaten_timestamp' => $at->timestamp, 'collect_until' => now()->timestamp,
                'state' => 'ready', 'proposed_items' => $items, 'editing' => $items === [],
            ]);

            return [$draft, $items === [] ? 'prompt' : $this->confirmation->handle($draft, $profile, $draft->version)];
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

    private function correct(NutritionMealDraft $draft, NutritionProfile $profile, string $text): void
    {
        $question = filled($draft->question) ? 'На вопрос «'.$draft->question.'» ответили: ' : '';
        $items = $this->ai->revise($draft->proposed_items ?? [], $question.$text);
        if ($items === null && empty($draft->proposed_items) && $draft->editing) {
            $parts = preg_split('/[,;\n]+/u', $text) ?: [];
            $items = DiaryPhotoAnalysis::items(array_map(fn ($name) => ['name' => $name], $parts));
        }
        if ($items === null) {
            $this->messages->show($draft, $profile, notice: 'Уточни, какой продукт или порцию изменить.');

            return;
        }

        $updated = $this->change($draft, fn (NutritionMealDraft $current) => $current->fill([
            'proposed_items' => $items, 'question' => null, 'editing' => false,
        ]));
        if ($updated !== null) {
            $this->messages->show($updated, $profile);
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
