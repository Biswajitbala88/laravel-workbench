<?php

namespace App\Models;

use Database\Factories\SalesExportFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class SalesExport extends Model
{
    /** @use HasFactory<SalesExportFactory> */
    use HasFactory, Prunable;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    /** Disk the CSV files are written to (private: served only through a signed URL). */
    public const DISK = 'local';

    protected $fillable = [
        'user_id',
        'days',
        'status',
        'path',
        'row_count',
        'failure_reason',
        'completed_at',
    ];

    protected $attributes = [
        'status' => self::STATUS_PENDING,
    ];

    protected function casts(): array
    {
        return [
            'days' => 'integer',
            'row_count' => 'integer',
            'completed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    /**
     * Exports (and their files) are kept for 7 days (`php artisan model:prune`, scheduled daily).
     *
     * Prunable, not MassPrunable: pruning() must run per row to delete the file.
     */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(7));
    }

    protected function pruning(): void
    {
        if ($this->path !== null) {
            Storage::disk(self::DISK)->delete($this->path);
        }
    }
}
