<?php

namespace App\Console\Commands;

use App\Jobs\ProcessNutritionUpdate;
use App\Models\NutritionSetting;
use App\Support\Nutrition\TelegramClient;
use Illuminate\Console\Command;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

class NutritionPoll extends Command
{
    protected $signature = 'nutrition:poll';

    protected $description = 'Получает обновления Telegram и ставит их в очередь Нутрии';

    public function handle(TelegramClient $telegram): int
    {
        $botId = Str::before((string) config('nutrition.bot_token'), ':');
        if (! config('nutrition.telegram_polling') || ! ctype_digit($botId)) {
            $this->error('Опрос Telegram не включён или токен бота не настроен.');

            return self::FAILURE;
        }

        $queue = Queue::connection('nutrition');
        if (! $queue instanceof DatabaseQueue || $queue->getDatabase() !== DB::connection()) {
            $this->error('Очередь Нутрии должна использовать базу приложения.');

            return self::FAILURE;
        }

        $status = Cache::lock('nutrition:poll:'.$botId, 45)
            ->get(fn () => $this->poll($telegram, $queue, $botId));

        return $status === false ? self::SUCCESS : $status;
    }

    private function poll(TelegramClient $telegram, DatabaseQueue $queue, string $botId): int
    {
        $key = 'telegram_update_offset:'.$botId;
        $cursor = NutritionSetting::query()->where('key', $key)->first();
        // Telegram может сменить последовательность update_id после недели без обновлений.
        $offset = $cursor?->updated_at?->gt(now()->subDays(6)) ? (int) $cursor->value : 0;
        $updates = $telegram->api('getUpdates', [
            'offset' => $offset,
            'timeout' => 8,
            'allowed_updates' => ['message', 'callback_query'],
        ]);

        if ($updates === null) {
            $this->error('Telegram getUpdates не ответил успешно.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($queue, $key, $offset, $updates): void {
            $nextOffset = $offset;
            foreach (collect($updates)->sortBy('update_id') as $update) {
                $id = $update['update_id'] ?? null;
                if (! is_int($id) || $id < $nextOffset) {
                    continue;
                }

                $queue->push((new ProcessNutritionUpdate($update))->beforeCommit());
                $nextOffset = $id + 1;
            }

            if ($nextOffset > $offset) {
                NutritionSetting::query()->updateOrCreate(['key' => $key], ['value' => $nextOffset]);
            }
        });

        return self::SUCCESS;
    }
}
