<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NutritionNote extends Model
{
    protected $fillable = ['profile_id', 'conversation_id', 'source_key', 'content', 'status', 'version'];

    protected $attributes = ['status' => 'draft', 'version' => 1];

    protected function casts(): array
    {
        return ['version' => 'integer'];
    }
}
