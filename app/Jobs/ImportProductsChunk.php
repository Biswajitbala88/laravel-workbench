<?php

namespace App\Jobs;

use App\Models\Product;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Creates one chunk of products from an import batch.
 *
 * The chunk is one transaction: it either commits fully or not at all,
 * so a retry after a failure cannot create half the chunk twice.
 */
class ImportProductsChunk implements ShouldQueue
{
    use Batchable, Queueable;

    public int $tries = 3;

    /** Seconds to wait before retry 1 and 2. */
    public array $backoff = [5, 30];

    public int $timeout = 60;

    /**
     * @param  array<int, array{name: string, description: string|null, price: string, stock: int}>  $rows
     */
    public function __construct(public readonly array $rows)
    {
        $this->onQueue('imports');
    }

    public function handle(): void
    {
        // A cancelled batch keeps its remaining jobs on the queue; they must stop themselves.
        if ($this->batch()?->cancelled()) {
            return;
        }

        DB::transaction(function () {
            foreach ($this->rows as $row) {
                Product::create($row);
            }
        });
    }
}
