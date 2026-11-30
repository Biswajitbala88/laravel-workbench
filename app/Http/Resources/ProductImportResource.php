<?php

namespace App\Http\Resources;

use App\Models\ProductImport;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Bus;

/** @mixin ProductImport */
class ProductImportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $batch = $this->batch_id ? Bus::findBatch($this->batch_id) : null;

        // The batch's own finished_at stays null while any job has failed
        // (allowFailures), so "done" comes from our finally() callback instead.
        $status = match (true) {
            $batch === null => 'pending',
            $batch->cancelled() => 'cancelled',
            $this->finished_at !== null => $batch->failedJobs > 0 ? 'completed_with_errors' : 'completed',
            default => 'processing',
        };

        return [
            'id' => $this->id,
            'status' => $status,
            'filename' => $this->filename,
            'total_rows' => $this->total_rows,
            'progress' => $batch?->progress() ?? 0,
            'jobs' => [
                'total' => $batch?->totalJobs ?? 0,
                'pending' => $batch?->pendingJobs ?? 0,
                'failed' => $batch?->failedJobs ?? 0,
            ],
            'created_at' => $this->created_at,
            'finished_at' => $this->finished_at,
        ];
    }
}
