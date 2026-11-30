<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Operator view of the failed_jobs table: what failed, retry it, or drop it.
 *
 * The listing reads the table directly (paginated) because the failer's all()
 * loads every failed job, payloads included, into memory.
 */
class FailedJobController extends Controller
{
    public function __construct(private readonly FailedJobProviderInterface $failer) {}

    public function index(): AnonymousResourceCollection
    {
        Gate::authorize('manage-queues');

        $failedJobs = DB::connection(config('queue.failed.database'))
            ->table(config('queue.failed.table'))
            ->select(['id', 'uuid', 'connection', 'queue', 'payload', 'exception', 'failed_at'])
            ->orderByDesc('id')
            ->paginate(20);

        // Same {data, links, meta} shape as every other paginated list.
        return JsonResource::collection($failedJobs->through(fn (object $job) => $this->present($job)));
    }

    public function retry(string $failedJob): JsonResponse
    {
        Gate::authorize('manage-queues');

        abort_if($this->failer->find($failedJob) === null, 404, 'Failed job not found.');

        // Same code path as `php artisan queue:retry <uuid>`: pushes the original
        // payload back onto its queue and removes it from failed_jobs.
        Artisan::call('queue:retry', ['id' => [$failedJob]]);

        return response()->json(['message' => 'Job pushed back onto the queue.'], 202);
    }

    public function destroy(string $failedJob): JsonResponse
    {
        Gate::authorize('manage-queues');

        abort_unless($this->failer->forget($failedJob), 404, 'Failed job not found.');

        return response()->json(['message' => 'Failed job deleted.']);
    }

    /**
     * Only the exception's first line: the full trace stays in the logs and the
     * table, never in an API response.
     *
     * @return array{id: string, connection: string, queue: string, job: string|null, exception: string, failed_at: string}
     */
    private function present(object $job): array
    {
        $payload = json_decode($job->payload, true);

        return [
            'id' => $job->uuid,
            'connection' => $job->connection,
            'queue' => $job->queue,
            'job' => $payload['displayName'] ?? null,
            'exception' => Str::limit(strtok($job->exception, "\n"), 300),
            'failed_at' => $job->failed_at,
        ];
    }
}
