<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NutritionMealEntry extends Model
{
    protected $fillable = [
        'profile_id', 'planned_meal_id', 'meal_date', 'type', 'eaten_timestamp', 'composition',
        'version', 'score', 'rating', 'feedback', 'evaluated_version', 'cancelled_at', 'legacy_fact',
    ];

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return [
            'meal_date' => 'immutable_date', 'eaten_timestamp' => 'integer', 'composition' => 'array',
            'version' => 'integer', 'score' => 'integer', 'rating' => 'array',
            'evaluated_version' => 'integer', 'legacy_fact' => 'boolean', 'cancelled_at' => 'immutable_datetime',
        ];
    }

    public function plannedMeal(): BelongsTo
    {
        return $this->belongsTo(NutritionMeal::class, 'planned_meal_id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(NutritionMealPhoto::class, 'entry_id');
    }

    public function drafts(): HasMany
    {
        return $this->hasMany(NutritionMealDraft::class, 'entry_id');
    }

    public function eatenAt(string $timezone): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestampUTC($this->eaten_timestamp)->setTimezone($timezone);
    }
}
