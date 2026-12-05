<?php

use App\Jobs\ProcessNutritionUpdate;
use App\Models\NutritionSetting;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'nutrition.bot_token' => '123:test-token',
        'nutrition.telegram_polling' => true,
        'nutrition.webhook_secret' => 'test-secret',
    ]);
    Http::preventStrayRequests();
});

it('queues each Telegram update once and uses the committed offset on its next poll', function () {
    Http::fake([
        'api.telegram.org/bot123:test-token/getUpdates' => Http::sequence()
            ->push(['ok' => true, 'result' => [['update_id' => 42], ['update_id' => 41], ['update_id' => 42]]])
            ->push(['ok' => true, 'result' => []]),
    ]);

    $this->artisan('nutrition:poll')->assertSuccessful();
    $this->artisan('nutrition:poll')->assertSuccessful();

    $requests = Http::recorded()->map(fn (array $pair) => $pair[0]);
    expect($requests->map(fn ($request) => $request['offset'])->all())->toBe([0, 43])
        ->and($requests[0]['allowed_updates'])->toBe(['message', 'callback_query']);

    $jobs = DB::table('jobs')->orderBy('id')->get();
    expect($jobs)->toHaveCount(2)
        ->and($jobs->pluck('queue')->all())->toBe(['nutrition', 'nutrition']);
    $updates = $jobs->map(function ($job) {
        $payload = json_decode($job->payload, true, flags: JSON_THROW_ON_ERROR);
        $command = unserialize($payload['data']['command'], ['allowed_classes' => [ProcessNutritionUpdate::class]]);

        return $command->update['update_id'];
    });
    expect($updates->all())->toBe([41, 42])
        ->and(NutritionSetting::query()->where('key', 'telegram_update_offset:123')->firstOrFail()->value)->toBe(43);
});

it('keeps the previous offset on a Telegram error', function () {
    $checkpoint = NutritionSetting::query()->create(['key' => 'telegram_update_offset:123', 'value' => 43]);
    Http::fake([
        'api.telegram.org/bot123:test-token/getUpdates' => Http::response(['ok' => false, 'error_code' => 409], 409),
    ]);

    $this->artisan('nutrition:poll')->assertFailed();

    expect($checkpoint->refresh()->value)->toBe(43)
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('requests the first unconfirmed update if Telegram may have reset its sequence', function () {
    $checkpoint = NutritionSetting::query()->create(['key' => 'telegram_update_offset:123', 'value' => 200]);
    $this->travel(7)->days();
    Http::fake([
        'api.telegram.org/bot123:test-token/getUpdates' => Http::response(['ok' => true, 'result' => [['update_id' => 15]]]),
    ]);

    $this->artisan('nutrition:poll')->assertSuccessful();

    Http::assertSent(fn ($request) => $request['offset'] === 0);
    expect($checkpoint->refresh()->value)->toBe(16);
});

it('disables the webhook route and registration while polling is enabled', function () {
    Http::fake();

    $this->postJson('/nutrition-bot/webhook', headers: ['X-Telegram-Bot-Api-Secret-Token' => 'test-secret'])
        ->assertNotFound();
    $this->artisan('nutrition:set-webhook')->assertFailed();

    Http::assertNothingSent();
});

it('rolls back queued updates if saving the offset fails', function () {
    Http::fake([
        'api.telegram.org/bot123:test-token/getUpdates' => Http::response(['ok' => true, 'result' => [['update_id' => 42]]]),
    ]);
    NutritionSetting::creating(static function () {
        throw new RuntimeException('Checkpoint write failed.');
    });

    expect(fn () => Artisan::call('nutrition:poll'))
        ->toThrow(RuntimeException::class, 'Checkpoint write failed.');

    expect(NutritionSetting::query()->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0);
});
