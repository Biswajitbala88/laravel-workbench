<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

class IdempotencyKey extends Model
{
    use Prunable;

    protected $fillable = ['user_id', 'key', 'fingerprint', 'response_status', 'response_body'];

    /** Keys are remembered for 24 hours (`php artisan model:prune`, scheduled daily). */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDay());
    }
}
