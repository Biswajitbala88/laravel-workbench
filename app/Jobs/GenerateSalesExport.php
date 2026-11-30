<?php

namespace App\Jobs;

use App\Models\Order;
use App\Models\SalesExport;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Writes the sales CSV for one SalesExport row.
 *
 * Safe to run more than once: the file path is fixed per export (a retry
 * overwrites it) and a completed export is skipped. ShouldBeUnique only stops
 * a second copy being QUEUED for the same export; it is not what makes it safe.
 */
class GenerateSalesExport implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Seconds to wait before retry 1 and 2. */
    public array $backoff = [30, 120];

    /** Kept below the connection's retry_after (90 s), or a second worker could pick up a job still running. */
    public int $timeout = 60;

    /** How long the uniqueness lock lives if the job never finishes (seconds). */
    public int $uniqueFor = 600;

    public function __construct(public readonly int $salesExportId)
    {
        $this->onQueue('exports');
    }

    public function uniqueId(): string
    {
        return (string) $this->salesExportId;
    }

    public function handle(): void
    {
        $export = SalesExport::find($this->salesExportId);

        if (! $export || $export->isCompleted()) {
            return;
        }

        $export->update(['status' => SalesExport::STATUS_PROCESSING]);

        $path = "exports/sales-{$export->id}.csv";
        $stream = fopen('php://temp', 'w+');
        fputcsv($stream, ['order_id', 'ordered_at', 'product_id', 'product_name', 'unit_price', 'quantity', 'line_total'], escape: '');

        $rows = 0;

        // lazyById: streams in chunks of 500 by primary key, so memory stays flat
        // whatever the number of order lines (no OFFSET, no loading everything).
        DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', '!=', Order::STATUS_CANCELLED)
            ->where('orders.created_at', '>=', $export->created_at->copy()->subDays($export->days))
            ->select([
                'order_items.id',
                'order_items.order_id',
                'orders.created_at as ordered_at',
                'order_items.product_id',
                'order_items.product_name',
                'order_items.unit_price',
                'order_items.quantity',
                'order_items.line_total',
            ])
            ->lazyById(500, 'order_items.id', 'id')
            ->each(function (object $line) use ($stream, &$rows) {
                fputcsv($stream, [
                    $line->order_id,
                    $line->ordered_at,
                    $line->product_id,
                    $this->neutralizeFormula($line->product_name),
                    $this->money($line->unit_price),
                    $line->quantity,
                    $this->money($line->line_total),
                ], escape: '');
                $rows++;
            });

        rewind($stream);
        Storage::disk(SalesExport::DISK)->writeStream($path, $stream);
        fclose($stream);

        $export->update([
            'status' => SalesExport::STATUS_COMPLETED,
            'path' => $path,
            'row_count' => $rows,
            'completed_at' => now(),
        ]);
    }

    /**
     * Called once all tries are used up (or the job timed out); the job is then in failed_jobs.
     *
     * Runs on a fresh instance, so it reloads the export instead of relying on handle()'s state.
     */
    public function failed(?Throwable $exception): void
    {
        SalesExport::whereKey($this->salesExportId)->update([
            'status' => SalesExport::STATUS_FAILED,
            'failure_reason' => 'The export could not be generated. Please request a new one.',
        ]);

        Log::error('Sales export failed', [
            'sales_export_id' => $this->salesExportId,
            'exception' => $exception,
        ]);
    }

    /** Always 2 decimals ("2.50"), whatever the database driver returns ("2.5" on SQLite). */
    private function money(string|int|float $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }

    /**
     * CSV injection: a cell starting with = + - @ (or tab / CR) runs as a formula
     * when the file is opened in Excel or Sheets. Product names are user input,
     * so prefix such values with a quote to force them to plain text.
     */
    private function neutralizeFormula(?string $value): ?string
    {
        if ($value !== null && $value !== '' && str_contains("=+-@\t\r", $value[0])) {
            return "'".$value;
        }

        return $value;
    }
}
