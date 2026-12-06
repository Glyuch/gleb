<?php

namespace App\Support\Nutrition;

use App\Models\NutritionMeal;
use App\Models\NutritionMealDraft;
use App\Models\NutritionProfile;
use Carbon\CarbonImmutable;

class MealDraftMessages
{
    public function show(NutritionMealDraft $draft, NutritionProfile $profile, bool $chooseTarget = false, ?string $notice = null): bool
    {
        $entry = $draft->target_entry_id === null ? null : MealDiary::entries($profile)->find($draft->target_entry_id);
        $slot = $draft->target_planned_meal_id === null ? null : NutritionMeal::query()
            ->where('profile_id', $profile->id)->find($draft->target_planned_meal_id);
        $name = e($profile->displayName());
        $at = CarbonImmutable::createFromTimestampUTC($draft->eaten_timestamp)->setTimezone($profile->tz());
        $needsTarget = self::needsTarget($draft);
        $items = $draft->proposed_items ?? [];
        $target = match (true) {
            $entry !== null => 'добавление к записи «'.MealDiary::label($entry->type).'» '.$entry->eatenAt($profile->tz())->format('d.m H:i'),
            $slot?->status === 'eaten' => 'добавление к записи «'.MealDiary::label($slot->type).'» '.$slot->date->format('d.m').' '.$slot->eaten_at?->format('H:i'),
            $slot !== null => MealDiary::label($slot->type).' · '.$at->format('d.m H:i'),
            $needsTarget => 'выбор записи «'.MealDiary::label($draft->target_type).'»',
            default => 'новый приём · '.$at->format('d.m H:i'),
        };

        $lines = [$name.', '.$target.'.'];
        if ($notice !== null) {
            $lines[] = $notice;
        }

        $buttons = [];
        if ($draft->state === 'ready') {
            if ($items !== []) {
                $lines[] = 'По фото: '.e(MealDiary::describe($items)).'.';
                if (filled($draft->question)) {
                    $lines[] = e($draft->question);
                }
                if ($entry !== null && $entry->composition !== []) {
                    $lines[] = 'После объединения: '.e(MealDiary::describe(MealDiary::merge($entry->composition, $items))).'.';
                }
            } else {
                $lines[] = 'Напиши, что было на фото, ответом на это сообщение.';
            }

            if ($items !== [] && ! $needsTarget && ! $draft->editing) {
                $buttons[] = [$this->button($draft, $draft->source_photo_id ? 'Подтвердить перенос' : 'Всё верно', 'ok')];
            }
            $buttons[] = [$this->button($draft, 'Уточнить состав', 'edit'), $this->button($draft, 'Выбрать приём', 'pick')];
            if ($draft->photos()->get()->contains(fn ($photo) => ($photo->observations['kind'] ?? null) === 'failed')) {
                $buttons[] = [$this->button($draft, 'Повторить распознавание', 'retry')];
            }
        }

        if ($chooseTarget || $needsTarget) {
            foreach (MealDraftTarget::recent($draft, $profile)->take(6) as $row) {
                $label = $row['label'].' · '.substr($row['date'], 5).($row['time'] !== null ? ' '.$row['time'] : '');
                $buttons[] = [$this->button($draft, $label, 'set', MealDraftTarget::code($row))];
            }
            if (! $needsTarget) {
                $date = $draft->target_date?->toDateString() ?? $at->toDateString();
                foreach (NutritionMeal::query()->where('profile_id', $profile->id)->whereDate('date', $date)
                    ->whereIn('status', ['pending', 'missed', 'skipped'])->orderBy('window_start')->get() as $candidate) {
                    $buttons[] = [$this->button($draft, MealDiary::label($candidate->type), 'set', 's'.$candidate->id)];
                }
            }
            $buttons[] = [$this->button($draft, 'Новый приём', 'set', 'new')];
        }

        $buttons[] = [$this->button($draft, 'Отменить', 'cancel')];
        $tg = app(TelegramClient::class);
        $tg->profileId = $profile->id;
        $messageId = $tg->send(implode("\n", $lines), $buttons, 'meal_draft', $draft->chat_id, ['meal_draft_id' => $draft->id]);
        if ($messageId !== null) {
            NutritionMealDraft::query()->whereKey($draft->id)->where('version', $draft->version)
                ->update(['prompt_message_id' => $messageId]);
        }

        return $messageId !== null;
    }

    public static function needsTarget(NutritionMealDraft $draft): bool
    {
        return $draft->target_explicit && $draft->target_entry_id === null && $draft->target_planned_meal_id === null
            && $draft->target_type !== null && $draft->target_type !== 'extra';
    }

    public function button(NutritionMealDraft $draft, string $text, string $action, ?string $value = null): array
    {
        return [
            'text' => $text,
            'callback_data' => 'diary:'.$action.':'.$draft->id.':'.$draft->version.($value === null ? '' : ':'.$value),
        ];
    }
}
