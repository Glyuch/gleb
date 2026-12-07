<?php

namespace App\Actions\Nutrition;

use App\Models\NutritionInvite;
use App\Models\NutritionMeal;
use App\Models\NutritionMetric;
use App\Models\NutritionProfile;
use App\Support\Nutrition\Fmt;
use App\Support\Nutrition\MealDiary;
use App\Support\Nutrition\MealPlan;
use App\Support\Nutrition\Planner;
use App\Support\Nutrition\ProgramStatus;
use App\Support\Nutrition\SettingInput;
use App\Support\Nutrition\TelegramClient;
use App\Support\Nutrition\Tg;
use Illuminate\Support\Facades\URL;

class HandleCommand
{
    private const STATUS_EMOJI = [
        'eaten' => '✅',
        'pending' => '⏳',
        'skipped' => '⏭',
        'missed' => '❌',
    ];

    public function handle(array $update, NutritionProfile $profile): void
    {
        // Любая команда выводит из режима ожидания значения настройки, времени приёма, пояса и имени.
        $profile->clearWaiting('setting');
        $profile->clearWaiting('meal_time');
        $profile->clearWaiting('meal_time_chat');
        $profile->clearWaiting('timezone');
        $profile->clearWaiting('name');

        $tg = app(TelegramClient::class);
        $tg->profileId = $profile->id;
        $chatId = Tg::chatId($update);

        $text = trim((string) ($update['message']['text'] ?? ''));
        $parts = preg_split('/\s+/', $text, 2) ?: [];
        $command = strtolower($parts[0] ?? '');
        $arg = trim($parts[1] ?? '');

        match ($command) {
            '/start' => $this->start($tg, $profile, $chatId),
            '/help' => $this->help($tg, $chatId),
            '/today' => $this->today($tg, $profile, $chatId),
            '/stats' => $this->stats($tg, $profile, $chatId),
            '/weight' => $this->metric($tg, $profile, 'weight', $arg, $chatId),
            '/steps' => $this->metric($tg, $profile, 'steps', $arg, $chatId),
            '/water' => $this->metric($tg, $profile, 'water', $arg, $chatId),
            '/skip' => $this->skip($tg, $profile, $chatId),
            '/checkup' => $this->checkup($tg, $profile, $chatId),
            '/settings' => $this->settings($tg, $profile, $chatId),
            '/timezone' => $this->timezone($tg, $profile, $arg, $chatId),
            '/name' => $this->name($tg, $profile, $arg, $chatId),
            '/invite' => $this->invite($tg, $profile, $chatId),
            default => $tg->send('Не знаю такой команды. /help — список команд.', chatId: $chatId),
        };
    }

    private function start(TelegramClient $tg, NutritionProfile $profile, ?int $chatId = null): void
    {
        $lines = [
            'Привет! Я твой нутрициолог 🙌🏼',
            '',
            'Как мы работаем:',
            '• 2–4 приёма пищи по окнам — присылай фото каждого, дам обратную связь.',
            '• Вес — по четвергам и воскресеньям утром (командой /weight или просто числом).',
            '• Шаги и воду — вечером (/steps, /water или скрин шагомера).',
            '• Вопросы по питанию — задавай в любой момент, просто напиши текстом.',
            '• Материалы программы буду присылать по расписанию.',
            '',
        ];

        $keyboard = null;

        if ($profile->status === 'onboarding') {
            $lines[] = 'Для запуска программы и напоминаний отправь /start боту в личке и пройди анкету.';
        } elseif ($profile->program_started_on === null) {
            $lines[] = '📍 Программа ещё не запущена.';
            $keyboard = [[['text' => '🚀 Начать программу 10 недель', 'callback_data' => 'program:start']]];
        } elseif ($profile->phase === 'maintenance') {
            $lines[] = '📍 Режим поддержки.';
        } else {
            $lines[] = '📍 Идёт день '.ProgramStatus::day($profile).' программы.';
        }

        $lines[] = '';
        $lines[] = '<b>Команды</b>';
        $lines[] = '/today — план и статусы приёмов';
        $lines[] = '/stats — вес, шаги, вода';
        $lines[] = '/checkup — недельный чек-ап';
        $lines[] = '/weight, /steps, /water — записать показатели';
        $lines[] = '/skip — пропустить ближайший приём';
        $lines[] = '/settings — режим дня и цели';
        $lines[] = '/timezone — часовой пояс';
        $lines[] = '/name — как к тебе обращаться';
        $lines[] = '/help — справка';

        $tg->send(implode("\n", $lines), $keyboard, chatId: $chatId);
    }

    private function help(TelegramClient $tg, ?int $chatId = null): void
    {
        $lines = [
            'Привет! Я твой нутрициолог 🙌🏼',
            '',
            'Присылай фото еды — разберу приём. Пришли скрин шагомера — запишу шаги. Задавай вопросы по питанию.',
            '',
            '<b>Команды</b>',
            '/chat — просто поболтать',
            '/diary — вернуться к дневнику',
            '/notes — личные заметки',
            '/today — план и статусы приёмов',
            '/stats — вес, шаги, вода',
            '/weight 82.3 — записать вес',
            '/steps 11200 — записать шаги',
            '/water 2.5 — записать воду',
            '/skip — пропустить ближайший приём',
            '/checkup — недельный чек-ап',
            '/settings — режим дня и цели',
            '/timezone — часовой пояс',
            '/name Ваня — сменить имя',
        ];

        $tg->send(implode("\n", $lines), chatId: $chatId);
    }

    private function today(TelegramClient $tg, NutritionProfile $profile, ?int $chatId = null): void
    {
        $now = $profile->now();
        Planner::ensureDay($profile, $now);

        $meals = NutritionMeal::query()
            ->where('profile_id', $profile->id)
            ->whereDate('date', $now->format('Y-m-d'))
            ->get()
            ->keyBy('type');

        $lines = ['<b>План на сегодня</b>', ''];
        $date = $now->toDateString();
        $diary = MealDiary::history($profile, $date, $date);
        $plannedFacts = $diary->whereNotNull('planned_meal_id')->keyBy('planned_meal_id');

        foreach (MealPlan::TYPES as $type) {
            $meal = $meals[$type] ?? null;
            if ($meal === null) {
                continue;
            }

            $emoji = self::STATUS_EMOJI[$meal->status] ?? '•';
            $window = ($meal->window_start !== null && $meal->window_end !== null)
                ? $meal->window_start->format('H:i').'–'.$meal->window_end->format('H:i')
                : '—';

            $line = $emoji.' '.MealPlan::LABELS[$type].' '.$window;
            if ($meal->status === 'eaten' && $meal->eaten_at !== null) {
                $line .= ' (в '.$meal->eaten_at->format('H:i').')';
            }

            $fact = $plannedFacts->get($meal->id);
            if (filled($fact['composition'] ?? null)) {
                $line .= ' — '.e(MealDiary::describe($fact['composition']));
            }
            if (($fact['photo_count'] ?? 0) > 0) {
                $line .= ' · фото '.$fact['photo_count'];
            }
            $lines[] = $line;
        }

        foreach ($diary->whereNull('planned_meal_id') as $fact) {
            $lines[] = '• '.$fact['label'].' (в '.$fact['time'].') — '.e(MealDiary::describe($fact['composition']))
                .($fact['photo_count'] > 0 ? ' · фото '.$fact['photo_count'] : '');
        }

        $lines[] = '';
        $lines[] = 'Цели: шаги '.$profile->setting('steps_target').', вода 2 л, отбой '.$profile->setting('sleep_time').'.';

        $tg->send(implode("\n", $lines), chatId: $chatId);
    }

    private function stats(TelegramClient $tg, NutritionProfile $profile, ?int $chatId = null): void
    {
        $now = $profile->now();
        $from = $now->subDays(6)->format('Y-m-d');
        $to = $now->format('Y-m-d');

        $lines = ['<b>Вес</b>'];
        $weights = NutritionMetric::query()
            ->where('profile_id', $profile->id)
            ->where('type', 'weight')
            ->orderByDesc('date')
            ->limit(8)
            ->get()
            ->sortBy(fn ($m) => $m->date->format('Y-m-d'))
            ->values();

        if ($weights->isEmpty()) {
            $lines[] = '— нет данных';
        } else {
            foreach ($weights as $w) {
                $lines[] = '— '.$w->date->format('d.m').' → '.Fmt::num((float) $w->value).' кг';
            }
            $delta = (float) $weights->last()->value - (float) $weights->first()->value;
            $sign = $delta > 0 ? '+' : '';
            $lines[] = 'Динамика: '.$sign.Fmt::num($delta).' кг';
        }

        $lines[] = '';
        $lines[] = '<b>Шаги (7 дней)</b>';
        $steps = NutritionMetric::query()
            ->where('profile_id', $profile->id)
            ->where('type', 'steps')
            ->whereDate('date', '>=', $from)
            ->whereDate('date', '<=', $to)
            ->get();
        $lines[] = $steps->isEmpty()
            ? '— нет данных'
            : 'Среднее: '.(int) round((float) $steps->avg('value')).' / цель '.$profile->setting('steps_target');

        $lines[] = '';
        $lines[] = '<b>Вода (7 дней)</b>';
        $water = NutritionMetric::query()
            ->where('profile_id', $profile->id)
            ->where('type', 'water')
            ->whereDate('date', '>=', $from)
            ->whereDate('date', '<=', $to)
            ->get();
        $lines[] = $water->isEmpty()
            ? '— нет данных'
            : 'Среднее: '.Fmt::num((float) $water->avg('value')).' л';

        $lines[] = '';
        $urls = clone URL::getFacadeRoot();
        if (app()->isProduction()) {
            $urls->forceHttps();
        }
        $lines[] = 'Дневник и графики: '.$urls->signedRoute('nutrition.stats', ['profile' => $profile->id]);

        $tg->send(implode("\n", $lines), chatId: $chatId);
    }

    private function metric(TelegramClient $tg, NutritionProfile $profile, string $type, string $arg, ?int $chatId = null): void
    {
        $raw = str_replace(',', '.', trim($arg));

        if ($raw === '' || ! is_numeric($raw)) {
            $tg->send($this->formatHint($type), chatId: $chatId);

            return;
        }

        $value = (float) $raw;

        if (! $this->inRange($type, $value)) {
            $tg->send($this->formatHint($type), chatId: $chatId);

            return;
        }

        $today = $profile->now()->format('Y-m-d');

        NutritionMetric::query()->updateOrCreate(
            ['profile_id' => $profile->id, 'date' => $today, 'type' => $type],
            ['value' => $value],
        );

        $tg->send('Записал: '.$this->metricConfirm($type, $value).' 👌🏻', chatId: $chatId);
    }

    private function skip(TelegramClient $tg, NutritionProfile $profile, ?int $chatId = null): void
    {
        $now = $profile->now();
        Planner::ensureDay($profile, $now);

        $meal = Planner::currentMeal($profile, $now);
        if ($meal === null) {
            $tg->send('Нет ближайшего приёма для пропуска 👌🏻', chatId: $chatId);

            return;
        }

        $label = MealPlan::LABELS[$meal->type];
        $meal->update(['status' => 'skipped']);
        Planner::recalculate($profile, $now->startOfDay());

        $lines = [$label.' пропущен ⏭', '', 'Остаток дня:'];
        $rest = NutritionMeal::query()
            ->where('profile_id', $profile->id)
            ->whereDate('date', $now->format('Y-m-d'))
            ->where('status', 'pending')
            ->orderBy('window_start')
            ->get();

        if ($rest->isEmpty()) {
            $lines[] = '— приёмов больше нет';
        } else {
            foreach ($rest as $m) {
                $lines[] = '⏳ '.MealPlan::LABELS[$m->type].' '
                    .$m->window_start->format('H:i').'–'.$m->window_end->format('H:i');
            }
        }

        $tg->send(implode("\n", $lines), chatId: $chatId);
    }

    private function checkup(TelegramClient $tg, NutritionProfile $profile, ?int $chatId = null): void
    {
        app(RunCheckup::class)->handle($profile, onDemand: true, chatId: $chatId);
    }

    /**
     * /invite: только для админ-профиля. Генерирует одноразовый инвайт-код и
     * объясняет, как им воспользоваться. Не-админу — вежливый отказ.
     */
    private function invite(TelegramClient $tg, NutritionProfile $profile, ?int $chatId = null): void
    {
        if (! $profile->is_admin) {
            $tg->send('Инвайты может создавать только владелец 🙂', chatId: $chatId);

            return;
        }

        $invite = NutritionInvite::generate($profile);

        $tg->send(
            'Код: <b>'.$invite->code.'</b>. Друг пишет его боту в личку — и стартует онбординг.',
            chatId: $chatId,
        );
    }

    /**
     * /timezone: с аргументом ставит пояс сразу; без — показывает текущий пояс и
     * местное время и ждёт следующий ввод (город/смещение), который перехватит
     * SettingInput::interceptTimezone.
     */
    private function timezone(TelegramClient $tg, NutritionProfile $profile, string $arg, ?int $chatId = null): void
    {
        if ($arg !== '') {
            SettingInput::applyTimezone($tg, $profile, $arg, $chatId);

            return;
        }

        $profile->setWaiting('timezone', true);

        $lines = [
            'Часовой пояс: <b>'.$profile->tz().'</b>.',
            'Сейчас у тебя '.$profile->now()->format('H:i').'.',
            '',
            'Пришли город (Берлин, Belgrade, Ереван…) или смещение (+2, -5, +5:30).',
        ];

        $tg->send(implode("\n", $lines), null, 'timezone_request', $chatId);
    }

    /**
     * /name: с аргументом сразу ставит имя (по которому бот обращается к клиенту);
     * без — показывает текущее имя и ждёт следующий ввод, который перехватит
     * SettingInput::interceptName. Невалидный аргумент — подсказка, имя не меняется.
     */
    private function name(TelegramClient $tg, NutritionProfile $profile, string $arg, ?int $chatId = null): void
    {
        if ($arg !== '') {
            $name = SettingInput::normalizeName($arg);
            if ($name === null) {
                $tg->send(SettingInput::NAME_HINT, null, 'name_request', $chatId);

                return;
            }

            $profile->name = $name;
            $profile->save();
            $tg->send('Готово, '.$name.'! Теперь буду обращаться к тебе так 👌🏻', chatId: $chatId);

            return;
        }

        $profile->setWaiting('name', true);

        $lines = [
            'Сейчас обращаюсь к тебе: <b>'.$profile->displayName().'</b>.',
            '',
            'Как к тебе обращаться? Пришли имя.',
        ];

        $tg->send(implode("\n", $lines), null, 'name_request', $chatId);
    }

    private function settings(TelegramClient $tg, NutritionProfile $profile, ?int $chatId = null): void
    {
        $windows = $profile->setting('default_windows');
        $windowStrings = [];
        foreach (MealPlan::TYPES as $type) {
            if (isset($windows[$type])) {
                $windowStrings[] = MealPlan::LABELS[$type].' '.$windows[$type]['start'].'–'.$windows[$type]['end'];
            }
        }

        $portion = (int) $profile->setting('portion_adjustment');
        $portionStr = ($portion > 0 ? '+' : '').$portion.'%';
        $phase = $profile->phase === 'program' ? 'Программа TriDaily' : 'Поддержка';
        $day = $profile->program_started_on === null ? '—' : (string) ProgramStatus::day($profile);

        $lines = [
            '<b>Настройки</b>',
            'Подъём: '.$profile->setting('wake_time'),
            'Отбой: '.$profile->setting('sleep_time'),
            'Окна: '.implode(', ', $windowStrings),
            'Цель шагов: '.$profile->setting('steps_target'),
            'Поправка порций: '.$portionStr,
            'Фаза: '.$phase,
            'День программы: '.$day,
        ];

        $keyboard = [
            [['text' => '⏰ Подъём', 'callback_data' => 'set:wake_time']],
            [['text' => '🌙 Отбой', 'callback_data' => 'set:sleep_time']],
            [['text' => '👣 Цель шагов', 'callback_data' => 'set:steps_target']],
        ];

        $tg->send(implode("\n", $lines), $keyboard, chatId: $chatId);
    }

    /**
     * Диапазоны значений — те же, что в HandleNumbers: вес 40–150, шаги 0–100000, вода 0–10.
     */
    private function inRange(string $type, float $value): bool
    {
        return match ($type) {
            'weight' => $value >= 40 && $value <= 150,
            'steps' => $value >= 0 && $value <= 100000,
            'water' => $value > 0 && $value <= 10,
            default => true,
        };
    }

    private function metricConfirm(string $type, float $value): string
    {
        return match ($type) {
            'weight' => 'вес '.Fmt::num($value).' кг',
            'steps' => 'шаги '.(int) round($value),
            'water' => 'вода '.Fmt::num($value).' л',
            default => Fmt::num($value),
        };
    }

    private function formatHint(string $type): string
    {
        return match ($type) {
            'weight' => 'Не понял число. Формат: /weight 82.3',
            'steps' => 'Не понял число. Формат: /steps 11200',
            'water' => 'Не понял число. Формат: /water 2.5',
            default => 'Не понял число.',
        };
    }
}
