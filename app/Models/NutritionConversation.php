<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NutritionConversation extends Model
{
    public const IDLE_MINUTES = 60;

    protected $fillable = ['profile_id', 'chat_id', 'thread_id', 'last_activity_at', 'ended_at'];

    protected function casts(): array
    {
        return [
            'chat_id' => 'integer',
            'thread_id' => 'integer',
            'last_activity_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
        ];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(NutritionMessage::class, 'conversation_id');
    }
}
