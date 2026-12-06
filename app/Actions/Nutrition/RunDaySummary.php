<?php

namespace App\Actions\Nutrition;

use App\Models\NutritionMeal;
use App\Models\NutritionMetric;
use App\Models\NutritionProfile;
use App\Support\Nutrition\Address;
use App\Support\Nutrition\Fmt;
use App\Support\Nutrition\MealDiary;
use App\Support\Nutrition\OpenAI;
use App\Support\Nutrition\PromptBuilder;
use App\Support\Nutrition\TelegramClient;
use Carbon\CarbonImmutable;

class RunDaySummary
{
    private const INSTRUCTION = <<<'TXT'
        что прошло по плану, что нарушено (интервалы между приёмами,
        пропуски, запрещёнка из фидбеков, шаги и вода против цели) и один фокус на завтра.
        Пиши тепло, по-дружески на «ты», 4–6 предложений. Без списков и заголовков.
        TXT;

    /**
     * Формирует и отправляет итог дня в чат профиля. При недоступности модели —
     * детерминированный fallback.
     */
    public function handle(NutritionProfile $profile, ?CarbonImmutable $now = null, ?int $chatId = null): void
    {
        $now ??= $profile->now();
        $chatId ??= $profile->main_chat_id;
        $tg = app(TelegramClient::class);
        $tg->profileId = $profile->id;

        $d = $now->format('Y-m-d');

        $prompt = PromptBuilder::dayContext($profile, $now, $chatId)."\n\n"
            .PromptBuilder::ratingsDigest($profile, $d, $d)."\n\n"
            .'Подведи итог дня для клиента '.$profile->displayName().': '.self::INSTRUCTION;

        $text = OpenAI::text(
            $prompt,
            (string) config('nutrition.models.chat'),
            600,
            $profile,
            instructions: $chatId !== null && $chatId < 0 ? PromptBuilder::system($profile, includePrivateProfile: false) : null,
        );

        $tg->send(Address::ensure($profile, $text ?? $this->fallback($profile, $now)), null, 'summary', $chatId);
    }

    private function fallback(NutritionProfile $profile, CarbonImmutable $now): string
    {
        $meals = NutritionMeal::query()
            ->where('profile_id', $profile->id)
            ->whereDate('date', $now->format('Y-m-d'))
            ->get();

        $onPlan = $meals->where('status', 'eaten')->count();
        $date = $now->toDateString();
        $extras = MealDiary::history($profile, $date, $date)->whereNull('planned_meal_id')->count();
        $missed = $meals->whereIn('status', ['missed', 'skipped'])->count();

        $steps = NutritionMetric::query()
            ->where('profile_id', $profile->id)
            ->whereDate('date', $now->format('Y-m-d'))
            ->where('type', 'steps')
            ->value('value');

        $water = NutritionMetric::query()
            ->where('profile_id', $profile->id)
            ->whereDate('date', $now->format('Y-m-d'))
            ->where('type', 'water')
            ->value('value');

        $stepsStr = $steps !== null ? (int) $steps : '—';
        $waterStr = $water !== null ? Fmt::num((float) $water) : '—';

        return implode("\n", [
            'Итог дня 🙌🏼',
            'Съедено по плану: '.$onPlan.'/4, пропущено: '.$missed.($extras > 0 ? ', вне плана: '.$extras : '').'.',
            'Шаги: '.$stepsStr.' / цель '.$profile->setting('steps_target').'.',
            'Вода: '.$waterStr.' л.',
            'Завтра держим ритм и не забываем про воду 👌🏻',
        ]);
    }
}
