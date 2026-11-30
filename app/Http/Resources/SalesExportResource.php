<?php

namespace App\Http\Resources;

use App\Models\SalesExport;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

/** @mixin SalesExport */
class SalesExportResource extends JsonResource
{
    /** Minutes a download link stays valid. */
    public const DOWNLOAD_LINK_MINUTES = 15;

    public function toArray(Request $request): array
    {
        $expiresAt = now()->addMinutes(self::DOWNLOAD_LINK_MINUTES);

        return [
            'id' => $this->id,
            'status' => $this->status,
            'days' => $this->days,
            'row_count' => $this->row_count,
            'failure_reason' => $this->failure_reason,
            // A short-lived signed URL: works in a browser / <a href> without the
            // bearer token, and can't be guessed or altered (the id is signed).
            'download_url' => $this->when($this->isCompleted(), fn () => URL::temporarySignedRoute(
                'reports.sales-exports.download', $expiresAt, ['salesExport' => $this->id],
            )),
            'download_expires_at' => $this->when($this->isCompleted(), fn () => $expiresAt->toIso8601String()),
            'created_at' => $this->created_at,
            'completed_at' => $this->completed_at,
        ];
    }
}
