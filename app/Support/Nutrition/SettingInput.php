<?php

namespace App\Support\Nutrition;

use App\Models\NutritionMeal;
use App\Models\NutritionMessage;
use App\Models\NutritionProfile;

/**
 * Перехват следующего сообщения как значения интерактивной настройки или времени
 * приёма.
 *
 * Когда пользователь нажал кнопку в /settings, ключ настройки лежит в
 * awaiting['setting'] профиля. После кнопки «🕐 Поел раньше» тип приёма лежит в
 * awaiting['meal_time']. Ближайшее текстовое/числовое сообщение трактуется как
 * значение и обрабатывается здесь — до обычной логики HandleNumbers/HandleQuestion.
 */
class SettingInput
{
    /** Подсказка при невалидном имени (общая для /name и awaiting-перехвата). */
    public const NAME_HINT = 'Имя не понял. Пришли 1–32 символа, например «Ваня».';

    /**
     * @param  array<string, mixed>  $update
     * @return bool true, если сообщение поглощено как значение настройки/времени приёма
     */
    public static function intercept(array $update, NutritionProfile $profile): bool
    {
        // Ожидание имени — раньше остальных ожиданий.
        if (self::interceptName($update, $profile)) {
            return true;
        }

        // Ожидание часового пояса — раньше настройки/времени приёма.
        if (self::interceptTimezone($update, $profile)) {
            return true;
        }

        // Ожидание времени приёма — раньше настройки (ключи взаимоисключающи).
        if (self::interceptMealTime($update, $profile)) {
            return true;
        }

        $key = $profile->waiting('setting');
        if (! is_string($key) || $key === '') {
            return false;
        }

        // Ожидание актуально, только пока запрос значения — последнее исходящее.
        // Если после него бот успел спросить что-то ещё (вес, шаги), число юзера
        // относится к тому запросу: сбрасываем устаревший awaiting и отдаём
        // сообщение обычной обработке.
        if (self::lastOutKind($profile) !== 'setting_request') {
            $profile->clearWaiting('setting');

            return false;
        }

        $tg = app(TelegramClient::class);
        $chatId = Tg::chatId($update);
        $text = trim((string) ($update['message']['text'] ?? ''));

        return match ($key) {
            // Подъём: 04:00–12:00.
            'wake_time' => self::applyTime($tg, $profile, $chatId, 'wake_time', $text, 240, 720, 'подъём', '☀️'),
            // Отбой: ночной/вечерний, с эвристикой «12»→полночь (см. applySleepTime).
            'sleep_time' => self::applySleepTime($tg, $profile, $chatId, $text),
            'steps_target' => self::applySteps($tg, $profile, $chatId, $text),
            // Неизвестный ключ — сбрасываем и отдаём сообщение обычной обработке.
            default => self::abandon($profile),
        };
    }

    /**
     * Ожидание времени приёма (после «🕐 Поел раньше»): следующее ЧЧ:ММ — время
     * приёма. Пока ожидание активно И запрос времени — последнее исходящее, любое
     * сообщение трактуется как попытка ввода времени (невалидное → подсказка,
     * ожидание сохраняется). Если бот успел спросить что-то ещё (вес/шаги), ввод
     * относится к тому запросу: сбрасываем устаревший awaiting и пропускаем дальше.
     *
     * @param  array<string, mixed>  $update
     */
    public static function interceptMealTime(array $update, NutritionProfile $profile): bool
    {
        $type = $profile->waiting('meal_time');
        if (! is_string($type) || ! in_array($type, MealPlan::TYPES, true)) {
            return false;
        }

        $chatId = Tg::chatId($update);
        $requestChat = $profile->waiting('meal_time_chat');
        if (is_int($requestChat) && $requestChat !== $chatId) {
            return false;
        }
        if (self::lastOutKind($profile, is_int($requestChat) ? $requestChat : null) !== 'meal_time_request') {
            self::clearMealTime($profile);

            return false;
        }

        $tg = app(TelegramClient::class);
        $text = trim((string) ($update['message']['text'] ?? ''));

        if (! preg_match('/^(\d{1,2}):(\d{2})$/', $text, $m)) {
            $tg->send('Не понял время. Пришли в формате ЧЧ:ММ, например 10:00', null, 'meal_time_request', $chatId);

            return true;
        }

        $hours = (int) $m[1];
        $minutes = (int) $m[2];

        if ($hours > 23 || $minutes > 59) {
            $tg->send('Такого времени не бывает. Пришли в формате ЧЧ:ММ, например 10:00', null, 'meal_time_request', $chatId);

            return true;
        }

        $now = $profile->now();
        Planner::ensureDay($profile, $now);

        $meal = NutritionMeal::query()
            ->where('profile_id', $profile->id)
            ->whereDate('date', $now->format('Y-m-d'))
            ->where('type', $type)
            ->first();

        // Уже отмеченный приём не перезаписываем (иначе затрём eaten_at/фото/фидбек).
        if ($meal !== null && $meal->status === 'eaten') {
            self::clearMealTime($profile);
            $tg->send(MealPlan::LABELS[$type].' уже отмечен 👌🏻', chatId: $chatId);

            return true;
        }

        if ($meal !== null) {
            Planner::markEaten($profile, $meal, $now->setTime($hours, $minutes), null, null);
        }

        self::clearMealTime($profile);

        $reply = 'Записал '.MealPlan::LABELS[$type].' в '.sprintf('%02d:%02d', $hours, $minutes).' 👌🏻';
        $tail = MealLogger::windowsTail($profile, $now);
        if ($tail !== '') {
            $reply .= "\n\n".$tail;
        }

        $tg->send($reply, chatId: $chatId);

        return true;
    }

    private static function clearMealTime(NutritionProfile $profile): void
    {
        $profile->clearWaiting('meal_time');
        $profile->clearWaiting('meal_time_chat');
    }

    /**
     * Ожидание имени (после /name без аргумента): следующее сообщение трактуется как
     * новое имя. Пока запрос имени — последнее исходящее, ввод — попытка задать имя
     * (невалидное → подсказка, ожидание сохраняется). Если бот успел спросить
     * что-то ещё — сбрасываем устаревший awaiting и пропускаем дальше.
     *
     * @param  array<string, mixed>  $update
     */
    private static function interceptName(array $update, NutritionProfile $profile): bool
    {
        if ($profile->waiting('name') !== true) {
            return false;
        }

        if (self::lastOutKind($profile) !== 'name_request') {
            $profile->clearWaiting('name');

            return false;
        }

        $tg = app(TelegramClient::class);
        $chatId = Tg::chatId($update);
        $input = (string) ($update['message']['text'] ?? '');

        $name = self::normalizeName($input);
        if ($name === null) {
            $tg->send(self::NAME_HINT, null, 'name_request', $chatId);

            return true;
        }

        $profile->name = $name;
        $profile->save();
        $profile->clearWaiting('name');

        $tg->send('Готово, '.$name.'! Теперь буду обращаться к тебе так 👌🏻', chatId: $chatId);

        return true;
    }

    /**
     * Нормализует свободный ввод в имя обращения или возвращает null, если невалидно.
     * Берётся первая строка (имя не многострочное), обрезаются пробелы. Отклоняются:
     * пустое, длиннее 32 символов, начинающееся с «/» (команда), и не содержащее
     * ни одной буквы (только цифры/пунктуация).
     */
    public static function normalizeName(string $input): ?string
    {
        $first = trim((string) (preg_split('/\r\n|\r|\n/', $input)[0] ?? ''));

        if ($first === '' || mb_strlen($first) > 32) {
            return null;
        }

        if (str_starts_with($first, '/')) {
            return null;
        }

        if (! preg_match('/\p{L}/u', $first)) {
            return null;
        }

        return $first;
    }

    /**
     * Ожидание часового пояса (после /timezone): следующее сообщение парсится как
     * город/смещение/IANA. Пока запрос пояса — последнее исходящее, ввод трактуется
     * как попытка пояса (невалидное → подсказка, ожидание сохраняется). Если бот
     * успел спросить что-то ещё — сбрасываем устаревший awaiting и пропускаем дальше.
     *
     * @param  array<string, mixed>  $update
     */
    private static function interceptTimezone(array $update, NutritionProfile $profile): bool
    {
        if ($profile->waiting('timezone') !== true) {
            return false;
        }

        if (self::lastOutKind($profile) !== 'timezone_request') {
            $profile->clearWaiting('timezone');

            return false;
        }

        $tg = app(TelegramClient::class);
        $chatId = Tg::chatId($update);
        $text = trim((string) ($update['message']['text'] ?? ''));

        self::applyTimezone($tg, $profile, $text, $chatId);

        return true;
    }

    /**
     * Ставит часовой пояс профиля из свободного ввода (город/смещение/IANA),
     * пересчитывает окна ещё не съеденных приёмов дня под новое местное время и
     * отвечает новыми окнами. Съеденные приёмы и их eaten_at не трогаются.
     * Невалидный ввод — подсказка, ожидание сохраняется, возвращает false.
     */
    public static function applyTimezone(TelegramClient $tg, NutritionProfile $profile, string $input, ?int $chatId): bool
    {
        $tz = Timezone::parse($input);
        if ($tz === null) {
            $tg->send('Не распознал пояс. Пришли город (например «Берлин») или смещение (+2).', null, 'timezone_request', $chatId);

            return false;
        }

        $profile->timezone = $tz;
        $profile->save();
        $profile->clearWaiting('timezone');

        // Пересчёт остатка дня под новое местное время.
        $now = $profile->now();
        Planner::ensureDay($profile, $now);
        Planner::recalculate($profile, $now);

        $lines = [$profile->displayName().', поставил пояс '.$tz.'. Сейчас у тебя '.$now->format('H:i').'.'];

        $rest = NutritionMeal::query()
            ->where('profile_id', $profile->id)
            ->whereDate('date', $now->format('Y-m-d'))
            ->where('status', 'pending')
            ->orderBy('window_start')
            ->get();

        if ($rest->isNotEmpty()) {
            $lines[] = '';
            $lines[] = 'Окна на сегодня:';
            foreach ($rest as $meal) {
                if ($meal->window_start === null || $meal->window_end === null) {
                    continue;
                }
                $lines[] = '⏳ '.MealPlan::LABELS[$meal->type].' '
                    .$meal->window_start->format('H:i').'–'.$meal->window_end->format('H:i');
            }
        }

        $tg->send(implode("\n", $lines), chatId: $chatId);

        return true;
    }

    private static function applyTime(TelegramClient $tg, NutritionProfile $profile, ?int $chatId, string $key, string $text, int $min, int $max, string $label, string $emoji): bool
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})$/', $text, $m)) {
            $tg->send('Не понял время. Пришли в формате ЧЧ:ММ, например 07:30', null, 'setting_request', $chatId);

            return true;
        }

        $hours = (int) $m[1];
        $minutes = (int) $m[2];

        if ($hours > 23 || $minutes > 59) {
            $tg->send('Такого времени не бывает. Пришли в формате ЧЧ:ММ, например 07:30', null, 'setting_request', $chatId);

            return true;
        }

        $total = $hours * 60 + $minutes;
        if ($total < $min || $total > $max) {
            $range = sprintf('%02d:%02d–%02d:%02d', intdiv($min, 60), $min % 60, intdiv($max, 60), $max % 60);
            $tg->send('Время вне разумного диапазона ('.$range.'). Пришли ещё раз в формате ЧЧ:ММ.', null, 'setting_request', $chatId);

            return true;
        }

        $value = sprintf('%02d:%02d', $hours, $minutes);
        $profile->setSetting($key, $value);
        $profile->clearWaiting('setting');

        if ($key === 'sleep_time') {
            // Окна сегодняшних приёмов зависят от отбоя; на пустом дне отработает вхолостую.
            Planner::recalculate($profile, $profile->now()->startOfDay());
        }

        $tg->send('Готово, '.$label.' теперь '.$value.' '.$emoji, chatId: $chatId);

        return true;
    }

    /**
     * Отбой: разбирает ввод через Bedtime («12»/«в 12» → полночь; дневное значение
     * → переспрос). Валидный отбой сохраняет и пересчитывает окна дня; невалидный
     * или дневной — подсказывает и сохраняет ожидание (ключ setting не чистим,
     * запрос переотправляем kind='setting_request', чтобы следующий ввод перехватился).
     */
    private static function applySleepTime(TelegramClient $tg, NutritionProfile $profile, ?int $chatId, string $text): bool
    {
        $parsed = Bedtime::fromText($text);

        if ($parsed['status'] === 'invalid') {
            $tg->send('Не понял время. Пришли в формате ЧЧ:ММ, например 23:00', null, 'setting_request', $chatId);

            return true;
        }

        if ($parsed['status'] === 'reask') {
            $tg->send('Во сколько ложишься спать? Напиши как 23:00 или «в 12 ночи».', null, 'setting_request', $chatId);

            return true;
        }

        $value = $parsed['value'];
        $profile->setSetting('sleep_time', $value);
        $profile->clearWaiting('setting');

        // Окна сегодняшних приёмов зависят от отбоя; на пустом дне отработает вхолостую.
        Planner::recalculate($profile, $profile->now()->startOfDay());

        $tg->send('Готово, отбой теперь '.$value.' 🌙', chatId: $chatId);

        return true;
    }

    private static function applySteps(TelegramClient $tg, NutritionProfile $profile, ?int $chatId, string $text): bool
    {
        if (! preg_match('/^\d+$/', $text)) {
            $tg->send('Пришли число шагов в день (3000–30000)', null, 'setting_request', $chatId);

            return true;
        }

        $steps = (int) $text;
        if ($steps < 3000 || $steps > 30000) {
            $tg->send('Цель вне диапазона. Пришли число от 3000 до 30000.', null, 'setting_request', $chatId);

            return true;
        }

        $profile->setSetting('steps_target', $steps);
        $profile->clearWaiting('setting');
        $tg->send('Новая цель: '.$steps.' шагов 👣', chatId: $chatId);

        return true;
    }

    private static function abandon(NutritionProfile $profile): bool
    {
        $profile->clearWaiting('setting');

        return false;
    }

    /**
     * Последний kind исходящего сообщения именно этого профиля (staleness-guard).
     */
    private static function lastOutKind(NutritionProfile $profile, ?int $chatId = null): ?string
    {
        return NutritionMessage::query()
            ->where('profile_id', $profile->id)
            ->where('direction', 'out')
            ->outsideConversation()
            ->when($chatId !== null, fn ($query) => $query->where('meta->chat_id', $chatId))
            ->orderByDesc('id')
            ->value('kind');
    }
}
