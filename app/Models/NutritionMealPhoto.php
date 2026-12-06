<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NutritionMealPhoto extends Model
{
    protected $fillable = [
        'draft_id', 'entry_id', 'chat_id', 'message_id', 'file_id', 'sent_timestamp', 'caption', 'observations',
    ];

    protected function casts(): array
    {
        return ['chat_id' => 'integer', 'message_id' => 'integer', 'sent_timestamp' => 'integer', 'observations' => 'array'];
    }
}
