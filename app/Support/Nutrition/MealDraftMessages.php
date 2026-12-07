<?php

namespace App\Support\Nutrition;

use App\Models\NutritionMeal;
use App\Models\NutritionMealDraft;
use App\Models\NutritionProfile;
use Carbon\CarbonImmutable;

class MealDraftMessages
{
    public function show(NutritionMealDraft $draft, NutritionProfile $profile, bool $chooseTarget = false, ?string $notice = null, array $replyTo = []): bool
    {
        $entry = $draft->target_entry_id === null ? null : MealDiary::entries($profile)->find($draft->target_entry_id);
        $slot = $draft->target_planned_meal_id === null ? null : NutritionMeal::query()
            ->where('profile_id', $profile->id)->find($draft->target_planned_meal_id);
        $name = e($profile->displayName());
        $at = CarbonImmutable::createFromTimestampUTC($draft->eaten_timestamp)->setTimezone($profile->tz());
        $needsTarget = self::needsTarget($draft);
        $items = $draft->proposed_items ?? [];
        $target = match (true) {
            $draft->replaces_composition && $entry !== null => 'уточнение записи «'.MealDiary::label($entry->type).'» '.$entry->eatenAt($profile->tz())->format('d.m H:i'),
            $entry !== null => 'добавление к записи «'.MealDiary::label($entry->type).'» '.$entry->eatenAt($profile->tz())->format('d.m H:i'),
            $slot?->status === 'eaten' => 'добавление к записи «'.MealDiary::label($slot->type).'» '.$slot->date->format('d.m').' '.$slot->eaten_at?->format('H:i'),
            $slot !== null => MealDiary::label($slot->type).' · '.$at->format('d.m H:i'),
            $needsTarget && $draft->target_type !== null => 'выбор записи «'.MealDiary::label($draft->target_type).'»',
            $needsTarget => 'выбери приём · '.$at->format('d.m H:i'),
            $draft->target_type === MealDiary::EXTRA_SNACK => 'перекус вне плана · '.$at->format('d.m H:i'),
            default => 'новый приём · '.$at->format('d.m H:i'),
        };

        $lines = [$name.', '.$target.'.'];
        if ($notice !== null) {
            $lines[] = $notice;
        }

        $buttons = [];
        if ($draft->state === 'ready') {
            if ($items !== []) {
                $lines[] = ($draft->replaces_composition || $draft->text_report_index !== null ? 'Состав: ' : 'По фото: ')
                    .e(MealDiary::describe($items, includePreparation: true)).'.';
                if (filled($draft->question)) {
                    $lines[] = e($draft->question);
                }
                if ($entry !== null && $entry->composition !== [] && ! $draft->replaces_composition) {
                    $lines[] = 'После объединения: '.e(MealDiary::describe(MealDiary::merge($entry->composition, $items), includePreparation: true)).'.';
                    $existingNames = array_map(fn (array $item) => MealDiary::key($item['name']), $entry->composition);
                    $newNames = array_map(fn (array $item) => MealDiary::key($item['name']), $items);
                    if (array_intersect($existingNames, $newNames) !== []) {
                        $lines[] = 'Есть совпадение с сохранённым составом. Если это добавка, уточни итоговую порцию.';
                    }
                }
            } else {
                $lines[] = $draft->text_report_index !== null
                    ? 'Напиши, что было в этом приёме, ответом на это сообщение.'
                    : 'Напиши, что было на фото, ответом на это сообщение.';
            }

            if ($items !== [] && ! $needsTarget && ! $draft->editing) {
                $buttons[] = [$this->button($draft, $draft->source_photo_id ? 'Подтвердить перенос' : 'Всё верно', 'ok')];
            }
            $buttons[] = $draft->replaces_composition
                ? [$this->button($draft, 'Уточнить состав', 'edit')]
                : [$this->button($draft, 'Уточнить состав', 'edit'), $this->button($draft, 'Выбрать приём', 'pick')];
            if (! $draft->replaces_composition && ! $chooseTarget && ! $needsTarget && $draft->target_type !== MealDiary::EXTRA_SNACK) {
                $buttons[] = [$this->button($draft, 'Перекус', 'set', 'snack')];
            }
            if ($draft->photos()->get()->contains(fn ($photo) => ($photo->observations['kind'] ?? null) === 'failed')) {
                $buttons[] = [$this->button($draft, 'Повторить распознавание', 'retry')];
            }
        }

        if ($chooseTarget || $needsTarget) {
            foreach (MealDraftTarget::recent($draft, $profile, matchType: $needsTarget)->take(6) as $row) {
                $label = $row['label'].' · '.substr($row['date'], 5).($row['time'] !== null ? ' '.$row['time'] : '');
                $buttons[] = [$this->button($draft, $label, 'set', MealDraftTarget::code($row))];
            }
            if (! $needsTarget || $draft->target_type === null) {
                $date = $draft->target_date?->toDateString() ?? $at->toDateString();
                foreach (NutritionMeal::query()->where('profile_id', $profile->id)->whereDate('date', $date)
                    ->whereIn('status', ['pending', 'missed', 'skipped'])->orderBy('window_start')->get() as $candidate) {
                    $buttons[] = [$this->button($draft, MealDiary::label($candidate->type), 'set', 's'.$candidate->id)];
                }
            }
            $buttons[] = [$this->button($draft, 'Перекус', 'set', 'snack'), $this->button($draft, 'Новый приём', 'set', 'new')];
        }

        $buttons[] = [$this->button($draft, 'Отменить', 'cancel')];
        $tg = app(TelegramClient::class);
        $tg->profileId = $profile->id;
        $text = implode("\n", $lines);
        $replyId = (int) ($replyTo['message_id'] ?? 0);
        $editExisting = fn (): bool => $draft->prompt_message_id !== null && $tg->api('editMessageText', [
            'chat_id' => $draft->chat_id, 'message_id' => $draft->prompt_message_id, 'text' => $text,
            'parse_mode' => 'HTML', 'reply_markup' => ['inline_keyboard' => $buttons],
        ]) !== null;
        if ($replyId === 0 && $editExisting()) {
            return true;
        }

        $meta = ['meal_draft_id' => $draft->id];
        if ($replyId > 0) {
            $meta += ['reply_to_message_id' => $replyId, 'message_thread_id' => Tg::threadId($replyTo)];
        }
        $messageId = $tg->send($text, $buttons, 'meal_draft', $draft->chat_id, $meta);
        if ($messageId !== null) {
            NutritionMealDraft::query()->whereKey($draft->id)->where('version', $draft->version)
                ->update(['prompt_message_id' => $messageId]);
        }

        return $messageId !== null || ($replyId > 0 && $editExisting());
    }

    public static function needsTarget(NutritionMealDraft $draft): bool
    {
        return $draft->target_entry_id === null && $draft->target_planned_meal_id === null
            && ($draft->target_addition || ! in_array($draft->target_type, ['extra', MealDiary::EXTRA_SNACK], true));
    }

    public function button(NutritionMealDraft $draft, string $text, string $action, ?string $value = null): array
    {
        return [
            'text' => $text,
            'callback_data' => 'diary:'.$action.':'.$draft->id.':'.$draft->version.($value === null ? '' : ':'.$value),
        ];
    }
}
