<?php

namespace App\Console\Commands;

use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * Reproduces a race condition for real: N separate PHP processes try to buy
 * 1 unit each of a product that has fewer units than buyers.
 *
 *   php artisan demo:race naive        # oversells
 *   php artisan demo:race atomic       # never oversells
 *   php artisan demo:race pessimistic  # never oversells (FOR UPDATE)
 *   php artisan demo:race optimistic   # never oversells (version check + retry)
 *
 * Needs a real server database (MySQL). SQLite locks the whole file and
 * :memory: is not shared between processes, so there is nothing to race.
 */
class RaceDemo extends Command
{
    protected $signature = 'demo:race
        {mode : naive|atomic|pessimistic|optimistic}
        {--buyers=10 : Number of concurrent processes}
        {--stock=3 : Starting stock}
        {--worker= : (internal) product id, run as a single buyer}';

    protected $description = 'Run N concurrent buyers against one product to show (and fix) a race condition';

    private const MODES = ['naive', 'atomic', 'pessimistic', 'optimistic'];

    public function handle(): int
    {
        $mode = $this->argument('mode');

        if (! in_array($mode, self::MODES, true)) {
            $this->error('Mode must be one of: '.implode(', ', self::MODES));

            return self::INVALID;
        }

        if ($this->option('worker') !== null) {
            $this->line(json_encode(['bought' => $this->buy($mode, (int) $this->option('worker'))]));

            return self::SUCCESS;
        }

        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->error('demo:race needs MySQL/PostgreSQL; SQLite cannot show this race.');

            return self::FAILURE;
        }

        return $this->orchestrate($mode);
    }

    private function orchestrate(string $mode): int
    {
        $buyers = max(2, (int) $this->option('buyers'));
        $stock = max(0, (int) $this->option('stock'));
        $product = Product::create(['name' => "[demo:race] {$mode}", 'price' => 1, 'stock' => $stock]);

        try {
            $processes = [];
            for ($i = 0; $i < $buyers; $i++) {
                $process = new Process([PHP_BINARY, base_path('artisan'), 'demo:race', $mode, '--worker='.$product->id]);
                $process->setTimeout(60);
                $process->start();
                $processes[] = $process;
            }

            $bought = 0;
            foreach ($processes as $process) {
                $process->wait();
                $result = json_decode(trim($process->getOutput()), true);
                if (! is_array($result)) {
                    $this->error('Worker failed: '.trim($process->getErrorOutput() ?: $process->getOutput()));

                    continue;
                }
                $bought += $result['bought'] ? 1 : 0;
            }

            $final = (int) $product->refresh()->stock;
            $oversold = max(0, $bought - $stock);

            $this->table(['mode', 'buyers', 'start stock', 'successful buys', 'final stock', 'oversold'], [
                [$mode, $buyers, $stock, $bought, $final, $oversold],
            ]);

            $consistent = $oversold === 0 && $final === $stock - $bought;
            $consistent
                ? $this->info('Consistent: every sale is backed by a unit of stock.')
                : $this->error('RACE CONDITION: more units were sold than existed (lost updates).');

            return self::SUCCESS;
        } finally {
            $product->delete();
        }
    }

    /** One buyer. Returns true if it bought a unit. */
    private function buy(string $mode, int $productId): bool
    {
        return match ($mode) {
            // Check-then-act with a gap: every process reads "3 left", every one writes.
            'naive' => (function () use ($productId) {
                $stock = Product::whereKey($productId)->value('stock');
                usleep(100_000); // widen the window between read and write
                if ($stock < 1) {
                    return false;
                }
                Product::whereKey($productId)->update(['stock' => $stock - 1]);

                return true;
            })(),

            // Check and write in ONE statement; the row lock inside UPDATE serialises them.
            'atomic' => Product::whereKey($productId)->where('stock', '>=', 1)->decrement('stock') === 1,

            // Lock the row on read; others wait until we commit, then see the new value.
            'pessimistic' => DB::transaction(function () use ($productId) {
                $product = Product::whereKey($productId)->lockForUpdate()->first();
                usleep(100_000);
                if ($product->stock < 1) {
                    return false;
                }
                Product::whereKey($productId)->update(['stock' => $product->stock - 1]);

                return true;
            }),

            // No lock: write only if nobody changed the row since we read it, else re-read and retry.
            'optimistic' => (function () use ($productId) {
                for ($attempt = 1; $attempt <= 20; $attempt++) {
                    $product = Product::whereKey($productId)->first(['stock', 'version']);
                    usleep(100_000);
                    if ($product->stock < 1) {
                        return false;
                    }
                    $won = Product::whereKey($productId)->where('version', $product->version)
                        ->update(['stock' => $product->stock - 1, 'version' => $product->version + 1]) === 1;
                    if ($won) {
                        return true;
                    }
                    usleep(random_int(5_000, 30_000)); // jitter so retries don't collide again
                }

                return false;
            })(),
        };
    }
}
