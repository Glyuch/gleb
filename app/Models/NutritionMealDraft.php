<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NutritionMealDraft extends Model
{
    public const OPEN_STATES = ['collecting', 'ready'];

    protected $fillable = [
        'profile_id', 'chat_id', 'album_id', 'target_entry_id', 'target_planned_meal_id',
        'entry_id', 'source_photo_id', 'target_type', 'target_date', 'target_explicit',
        'eaten_timestamp', 'collect_until', 'media_revision', 'version', 'target_version',
        'state', 'proposed_items', 'confirmed_items', 'question', 'editing', 'prompt_message_id', 'replaces_composition',
        'text_message_id', 'text_report_index', 'target_addition',
    ];

    protected $attributes = ['state' => 'collecting', 'version' => 1, 'media_revision' => 1];

    protected function casts(): array
    {
        return [
            'chat_id' => 'integer', 'target_date' => 'immutable_date', 'target_explicit' => 'boolean',
            'eaten_timestamp' => 'integer', 'collect_until' => 'integer', 'media_revision' => 'integer',
            'version' => 'integer', 'target_version' => 'integer', 'proposed_items' => 'array',
            'confirmed_items' => 'array', 'editing' => 'boolean', 'prompt_message_id' => 'integer', 'replaces_composition' => 'boolean',
            'text_message_id' => 'integer', 'text_report_index' => 'integer', 'target_addition' => 'boolean',
        ];
    }

    public function photos(): HasMany
    {
        return $this->hasMany(NutritionMealPhoto::class, 'draft_id');
    }
}
