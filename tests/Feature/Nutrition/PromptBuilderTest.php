<?php

use App\Models\NutritionMeal;
use App\Models\NutritionMessage;
use App\Models\NutritionMetric;
use App\Support\Nutrition\PromptBuilder;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->profile = nutritionProfile();
});

it('builds a system prompt with the persona, knowledge base and the profile ai_profile', function () {
    $this->profile->update(['ai_profile' => 'Глеб, цель — снижение веса. Липиды — зона внимания.']);

    $system = PromptBuilder::system($this->profile);

    expect($system)->toContain('TriDaily')
        ->and($system)->toContain('Перекусов НЕТ никогда')
        ->and($system)->toContain('# Профиль клиента')
        ->and($system)->toContain('Липиды — зона внимания');
});

it('personalizes the persona and day context with the profile name, not the owner', function () {
    $andrey = nutritionProfile(['telegram_user_id' => 333, 'name' => 'Андрей', 'is_admin' => false]);

    $system = PromptBuilder::system($andrey);
    $context = PromptBuilder::dayContext($andrey, CarbonImmutable::parse('2026-07-13', 'Europe/Moscow'));

    expect($system)->toContain('Андрей')
        ->and($system)->not->toContain('Глеб')
        ->and($context)->toContain('Андрей')
        ->and($context)->not->toContain('Глеб');
});

it('falls back to «клиент» in the persona when the name is empty', function () {
    $nameless = nutritionProfile(['telegram_user_id' => 444, 'name' => '', 'is_admin' => false]);

    expect(PromptBuilder::system($nameless))->toContain('клиент');
});

it('includes meal labels and weight metrics in the day context', function () {
    $date = CarbonImmutable::parse('2026-07-13', 'Europe/Moscow');
    $this->travelTo($date);

    $this->profile->update(['phase' => 'program', 'program_started_on' => '2026-07-01']);

    NutritionMeal::query()->create([
        'profile_id' => $this->profile->id,
        'date' => $date->format('Y-m-d'),
        'type' => 'lunch',
        'window_start' => $date->setTime(11, 0)->format('Y-m-d H:i:s'),
        'window_end' => $date->setTime(12, 30)->format('Y-m-d H:i:s'),
        'eaten_at' => $date->setTime(11, 40)->format('Y-m-d H:i:s'),
        'ai_feedback' => 'Отличная тарелка!',
        'status' => 'eaten',
    ]);

    NutritionMetric::query()->create([
        'profile_id' => $this->profile->id,
        'date' => $date->format('Y-m-d'),
        'type' => 'weight',
        'value' => 82.4,
    ]);

    $context = PromptBuilder::dayContext($this->profile, $date);

    expect($context)->toContain('Обед')
        ->and($context)->toContain('82.4')
        ->and($context)->toContain('11:40')
        ->and($context)->toContain('Отличная тарелка!')
        ->and($context)->toContain('День 13 программы');
});

it('falls back to maintenance phase when the program is not started', function () {
    $this->profile->update(['phase' => 'maintenance']);

    $context = PromptBuilder::dayContext($this->profile, CarbonImmutable::parse('2026-07-13', 'Europe/Moscow'));

    expect($context)->toContain('Режим поддержки');
});

it('labels meal statuses explicitly and distinctly in the day context', function () {
    $date = CarbonImmutable::parse('2026-07-13', 'Europe/Moscow');

    // Поздно съеденный обед (16:02) не должен путаться с ещё не отмеченным полдником.
    NutritionMeal::query()->create([
        'profile_id' => $this->profile->id,
        'date' => $date->format('Y-m-d'),
        'type' => 'lunch',
        'window_start' => $date->setTime(11, 0)->format('Y-m-d H:i:s'),
        'window_end' => $date->setTime(12, 30)->format('Y-m-d H:i:s'),
        'eaten_at' => $date->setTime(16, 2)->format('Y-m-d H:i:s'),
        'score' => 6,
        'status' => 'eaten',
    ]);

    NutritionMeal::query()->create([
        'profile_id' => $this->profile->id,
        'date' => $date->format('Y-m-d'),
        'type' => 'snack',
        'window_start' => $date->setTime(19, 2)->format('Y-m-d H:i:s'),
        'window_end' => $date->setTime(20, 2)->format('Y-m-d H:i:s'),
        'status' => 'pending',
    ]);

    $context = PromptBuilder::dayContext($this->profile, $date);

    expect($context)->toContain('Обед: СЪЕДЕН в 16:02')
        ->and($context)->toContain('Полдник: ЖДЁТ (окно 19:02–20:02')
        ->and($context)->toContain('ещё не отмечен')
        // Метки разные — полдник не должен быть помечен как СЪЕДЕН.
        ->and($context)->not->toContain('Полдник: СЪЕДЕН');
});

it('isolates day context data between profiles', function () {
    $date = CarbonImmutable::parse('2026-07-13', 'Europe/Moscow');
    $other = nutritionProfile(['telegram_user_id' => 222, 'is_admin' => false]);

    NutritionMetric::query()->create([
        'profile_id' => $other->id, 'date' => $date->format('Y-m-d'), 'type' => 'weight', 'value' => 99.9,
    ]);

    $context = PromptBuilder::dayContext($this->profile, $date);

    expect($context)->not->toContain('99.9');
});

it('keeps private profile details and messages out of group model context', function () {
    $profile = nutritionProfile(['telegram_user_id' => 909090, 'ai_profile' => 'Приватная анкета']);
    foreach ([[123, 'Ответ в личке'], [-100500, 'Реплика в группе']] as [$chat, $text]) {
        NutritionMessage::query()->create([
            'profile_id' => $profile->id, 'direction' => 'in', 'kind' => 'text',
            'content' => $text, 'meta' => ['chat_id' => $chat],
        ]);
    }

    expect(PromptBuilder::system($profile, includePrivateProfile: false))->not->toContain('Приватная анкета')
        ->and(PromptBuilder::dayContext($profile, $profile->now(), -100500))->toContain('Реплика в группе')->not->toContain('Ответ в личке');
});
