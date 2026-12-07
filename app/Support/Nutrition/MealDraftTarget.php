<?php

namespace App\Support\Nutrition;

use App\Models\NutritionMeal;
use App\Models\NutritionMealDraft;
use App\Models\NutritionMealPhoto;
use App\Models\NutritionMessage;
use App\Models\NutritionProfile;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class MealDraftTarget
{
    private const TYPES = [
        'breakfast' => 'завтрак[ауе]?',
        'lunch' => 'обед[ауе]?',
        'snack' => 'полдник[ауе]?',
        'dinner' => 'ужин[ауе]?',
    ];

    public static function type(string $text): ?string
    {
        if (preg_match('/(?<!\pL)перекус(?:[ауме]|ил[аи]?|ы)?(?!\pL)|между\s+(?:при[её]мами|завтраком\s+и|обедом\s+и|полдником\s+и)/iu', $text)) {
            return MealDiary::EXTRA_SNACK;
        }

        foreach (self::TYPES as $type => $pattern) {
            if (preg_match('/(?<!\pL)(?:'.$pattern.')(?!\pL)/iu', $text)) {
                return $type;
            }
        }

        return null;
    }

    public static function addition(string $text): bool
    {
        return preg_match('/добав(?:ь|ься|ить|ляю)|прикреп(?:и|ить)|перенес(?:и|ти)|перенести/iu', $text) === 1;
    }

    public static function destinationCommand(string $text): bool
    {
        $types = implode('|', [...self::TYPES, 'перекус[ауме]?']);
        $prefix = '(?:(?:(?:добавь(?:те)?|добавить|прикрепи(?:те)?|прикрепить|перенеси(?:те)?|перенести)\s+(?:(?:это\s+)?фото\s+|это\s+)?(?:в|на|к)\s+)|это\s+)?';
        $when = '(?:\s+(?:сегодня|вчера|позавчера|\d{4}-\d{2}-\d{2}|в\s+\d{1,2}:\d{2}))*';

        return preg_match('/^'.$prefix.'(?:(?:внеплановый|ранний|вчерашнему|сегодняшнему)\s+)?(?:'.$types.')'.$when.'[.!]?$/iuD', $text) === 1;
    }

    public static function date(string $text, CarbonImmutable $reference): ?string
    {
        if (preg_match('/\b(\d{4}-\d{2}-\d{2})\b/u', $text, $match)) {
            return CarbonImmutable::canBeCreatedFromFormat($match[1], 'Y-m-d') ? $match[1] : null;
        }
        if (preg_match('/позавчера/iu', $text)) {
            return $reference->subDays(2)->toDateString();
        }
        if (preg_match('/вчера/iu', $text)) {
            return $reference->subDay()->toDateString();
        }
        if (preg_match('/сегодня|сегодняшн/iu', $text)) {
            return $reference->toDateString();
        }

        return null;
    }

    public static function fromReply(NutritionProfile $profile, int $chatId, int $messageId): ?NutritionMealDraft
    {
        $outgoing = NutritionMessage::query()->where('profile_id', $profile->id)
            ->where('direction', 'out')->where('telegram_message_id', $messageId)
            ->where('meta->chat_id', $chatId)->latest('id')->value('meta');
        $meta = is_string($outgoing) ? json_decode($outgoing, true) : $outgoing;
        $draftId = $meta['meal_draft_id'] ?? NutritionMealPhoto::query()->where('chat_id', $chatId)
            ->where('message_id', $messageId)->value('draft_id');

        $drafts = NutritionMealDraft::query()->where('profile_id', $profile->id)->where('chat_id', $chatId);
        if ($draftId !== null) {
            return $drafts->find($draftId);
        }

        $textDrafts = $drafts->where('text_message_id', $messageId)->limit(2)->get();

        return $textDrafts->count() === 1 ? $textDrafts->first() : null;
    }

    public static function legacySlotFromReply(NutritionProfile $profile, int $chatId, int $messageId): ?NutritionMeal
    {
        $message = NutritionMessage::query()->where('profile_id', $profile->id)
            ->where('direction', 'in')->where('kind', 'photo')->where('telegram_message_id', $messageId)
            ->where('meta->chat_id', $chatId)->first();
        $photos = $message?->meta['message']['photo'] ?? [];
        $file = end($photos)['file_id'] ?? null;

        return is_string($file) ? NutritionMeal::query()->where('profile_id', $profile->id)
            ->where('status', 'eaten')->where('photo_file_id', $file)->first() : null;
    }

    public static function apply(NutritionMealDraft $draft, NutritionProfile $profile, string $text, ?NutritionMealDraft $reply = null): void
    {
        $reference = CarbonImmutable::createFromTimestampUTC($draft->eaten_timestamp)->setTimezone($profile->tz());
        $date = self::date($text, $reference);
        $type = self::type($text);

        if ($date !== null) {
            $draft->eaten_timestamp = CarbonImmutable::parse($date.' '.$reference->format('H:i:s'), $profile->tz())->timestamp;
        }

        $hasTime = preg_match('/(?<!\d)([01]?\d|2[0-3]):([0-5]\d)(?!\d)/', $text, $time) === 1;
        if ($hasTime) {
            $draft->eaten_timestamp = ($date === null ? $reference : CarbonImmutable::parse($date, $profile->tz()))
                ->setTime((int) $time[1], (int) $time[2])->timestamp;
        }

        if ($type === null && $reply?->state === 'confirmed' && $reply->entry_id !== null) {
            self::choose($draft, $profile, 'e'.$reply->entry_id);

            return;
        }

        if ($type === null) {
            if (! $draft->target_explicit) {
                $at = CarbonImmutable::createFromTimestampUTC($draft->eaten_timestamp)->setTimezone($profile->tz());
                self::suggest($draft, $profile, $at, includeRecentEntry: $date === null && ! $hasTime);
            }

            return;
        }

        $draft->fill([
            'target_type' => $type, 'target_date' => $date, 'target_entry_id' => null,
            'target_planned_meal_id' => null, 'target_version' => null, 'target_explicit' => true,
            'target_addition' => self::addition($text),
        ]);
        if ($draft->target_addition) {
            $matches = self::recent($draft, $profile);
            $today = $matches->where('date', $reference->toDateString());
            $exact = $date === null ? $today : $matches;
            if ($exact->count() === 1) {
                $choice = $exact->first();
                self::choose($draft, $profile, self::code($choice));
            }

            return;
        }

        if ($type === MealDiary::EXTRA_SNACK) {
            self::choose($draft, $profile, 'snack');

            return;
        }

        $at = CarbonImmutable::parse($date ?? $reference->toDateString(), $profile->tz());
        Planner::ensureDay($profile, $at);
        $slot = NutritionMeal::query()->where('profile_id', $profile->id)
            ->whereDate('date', $at->toDateString())->where('type', $type)->first();
        if ($slot !== null) {
            self::choose($draft, $profile, 's'.$slot->id);
        }
    }

    public static function choose(NutritionMealDraft $draft, NutritionProfile $profile, string $choice): bool
    {
        if (in_array($choice, ['new', 'snack'], true)) {
            $draft->fill([
                'target_entry_id' => null, 'target_planned_meal_id' => null, 'target_version' => null,
                'target_type' => $choice === 'snack' ? MealDiary::EXTRA_SNACK : 'extra',
                'target_explicit' => true, 'target_addition' => false,
            ]);

            return true;
        }

        $id = substr($choice, 1);
        if (! ctype_digit($id)) {
            return false;
        }

        if ($choice[0] === 's') {
            $slot = NutritionMeal::query()->where('profile_id', $profile->id)->find($id);
            if ($slot === null) {
                return false;
            }
            $entry = MealDiary::entries($profile)->where('planned_meal_id', $slot->id)->first();
            $draft->fill([
                'target_entry_id' => $entry?->id, 'target_planned_meal_id' => $slot->id,
                'target_version' => $entry?->version, 'target_type' => $slot->type, 'target_explicit' => true,
            ]);

            return true;
        }

        $entry = $choice[0] === 'e' ? MealDiary::entries($profile)->find($id) : null;
        if ($entry === null) {
            return false;
        }

        $draft->fill([
            'target_entry_id' => $entry->id, 'target_planned_meal_id' => $entry->planned_meal_id,
            'target_version' => $entry->version, 'target_type' => $entry->type, 'target_explicit' => true,
        ]);

        return true;
    }

    public static function recent(NutritionMealDraft $draft, NutritionProfile $profile, bool $matchType = true): Collection
    {
        $date = $draft->target_date?->toDateString();
        $from = $date ?? $profile->now()->subDays(6)->toDateString();

        return MealDiary::history($profile, $from, $date, 35)
            ->filter(fn (array $row) => ! $matchType || $draft->target_type === null || $draft->target_type === $row['type'])
            ->values();
    }

    public static function code(array $row): string
    {
        return $row['entry_id'] !== null ? 'e'.$row['entry_id'] : 's'.$row['planned_meal_id'];
    }

    public static function suggest(NutritionMealDraft $draft, NutritionProfile $profile, CarbonImmutable $at, bool $includeRecentEntry = false): void
    {
        $draft->fill([
            'target_type' => null, 'target_entry_id' => null, 'target_planned_meal_id' => null, 'target_version' => null,
        ]);

        Planner::ensureDay($profile, $at);
        $wallTime = $at->format('Y-m-d H:i:s');
        $slots = NutritionMeal::query()->where('profile_id', $profile->id)
            ->whereDate('date', $at->toDateString())->get()->keyBy('type');
        $ordered = collect(MealPlan::TYPES)->map(fn (string $type) => $slots->get($type));
        $lastEatenIndex = $ordered->filter(fn (NutritionMeal $slot) => $slot->status === 'eaten')->keys()->last();
        $remaining = $ordered->filter(fn (NutritionMeal $slot, int $index) => ($lastEatenIndex === null || $index > $lastEatenIndex)
            && in_array($slot->status, ['pending', 'missed'], true));
        $inWindow = $remaining->filter(fn (NutritionMeal $slot) => $slot->window_start->format('Y-m-d H:i:s') <= $wallTime
            && $slot->window_end->format('Y-m-d H:i:s') >= $wallTime);

        if ($inWindow->count() > 1) {
            return;
        }

        $slot = $inWindow->first();
        if ($slot === null && $includeRecentEntry && self::suggestRecentEntry($draft, $profile, $at, $remaining)) {
            return;
        }

        $slot ??= $remaining->filter(fn (NutritionMeal $candidate) => $candidate->window_end->format('Y-m-d H:i:s') < $wallTime
            && $candidate->window_end->format('Y-m-d H:i:s') >= $at->subMinutes(60)->format('Y-m-d H:i:s'))
            ->sortByDesc('window_end')->first();
        if ($slot !== null) {
            $draft->fill(['target_planned_meal_id' => $slot->id, 'target_type' => $slot->type]);
        }
    }

    private static function suggestRecentEntry(NutritionMealDraft $draft, NutritionProfile $profile, CarbonImmutable $at, Collection $remaining): bool
    {
        $confirmed = NutritionMealDraft::query()->where('profile_id', $profile->id)->where('chat_id', $draft->chat_id)
            ->where('state', 'confirmed')->whereBetween('updated_at', [
                $at->subMinutes(20)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'),
                $at->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'),
            ])->select('entry_id');
        $entries = MealDiary::entries($profile)->whereIn('id', $confirmed)
            ->whereDate('meal_date', $at->toDateString())->where('eaten_timestamp', '<=', $at->timestamp)
            ->limit(2)->get();
        if ($entries->count() !== 1) {
            return false;
        }
        $entry = $entries->first();
        $eaten = $entry->eatenAt($profile->tz())->format('Y-m-d H:i:s');
        $wallTime = $at->format('Y-m-d H:i:s');
        if ($remaining->contains(fn (NutritionMeal $slot) => $slot->window_start->format('Y-m-d H:i:s') > $eaten
            && $slot->window_start->format('Y-m-d H:i:s') <= $wallTime)) {
            return false;
        }

        $draft->fill([
            'target_entry_id' => $entry->id, 'target_planned_meal_id' => $entry->planned_meal_id,
            'target_version' => $entry->version, 'target_type' => $entry->type,
        ]);

        return true;
    }
}
