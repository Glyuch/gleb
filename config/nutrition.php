<?php

return [
    'bot_token' => env('NUTRITION_BOT_TOKEN'),
    'user_id' => env('NUTRITION_USER_ID'),
    'chat_id' => env('NUTRITION_CHAT_ID'),
    'openai_key' => env('OPENAI_API_KEY'),
    'webhook_secret' => env('NUTRITION_WEBHOOK_SECRET'),
    'photo_diary' => env('NUTRITION_PHOTO_DIARY', false),
    'telegram_polling' => env('NUTRITION_TELEGRAM_POLLING', false),
    'proxy_url' => env('NUTRITION_PROXY_URL'),
    'timezone' => 'Europe/Moscow',
    'models' => [
        'vision' => 'gpt-5.4-mini',
        'fast' => 'gpt-5.4-mini',
        'intent' => 'gpt-6-luna',
        'chat' => 'gpt-5.4-mini',
        'checkup' => 'gpt-6.2-sol',
    ],
    'reminders' => [
        // Пре-напоминание: за сколько минут до окна.
        'lead_minutes' => 30,
        // Шаг наджей внутри окна и грейс-периода.
        'nudge_interval' => 30,
        // Через сколько минут после window_end приём уходит в missed
        // (единый источник для Planner::markMissed и жизни слотов напоминаний).
        'missed_after' => 90,
    ],
];
