<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\SalesExportResource;
use App\Jobs\GenerateSalesExport;
use App\Models\SalesExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Async request pattern: POST returns 202 + Location at once, the CSV is built
 * by a queued job, the client polls the Location until "completed", then
 * follows the short-lived signed download_url.
 */
class SalesExportController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('view-reports');

        $validated = $request->validate([
            'days' => ['sometimes', 'integer', 'between:1,365'],
        ]);

        $export = $request->user()->salesExports()->create([
            'days' => (int) ($validated['days'] ?? 30),
        ]);

        GenerateSalesExport::dispatch($export->id);

        $location = route('reports.sales-exports.show', $export->id);

        return response()->json([
            'message' => 'Export queued. Poll the Location URL for its status.',
            'data' => new SalesExportResource($export->refresh()),
        ], 202)->header('Location', $location);
    }

    public function show(Request $request, int $salesExport): JsonResponse
    {
        Gate::authorize('view-reports');

        // Scoped to the requester: another admin's export is a 404.
        $export = $request->user()->salesExports()->findOrFail($salesExport);

        return response()->json([
            'data' => new SalesExportResource($export),
        ]);
    }

    /**
     * No bearer token on this route: the `signed` middleware is the credential.
     * The signature covers the export id and the expiry, so the link can't be
     * edited to point at another export or used after it expires (403).
     *
     * int, not route-model binding: bindings resolve BEFORE the signature is
     * checked, so an unsigned request could tell existing ids (403) from
     * missing ones (404). Looking the export up here means every bad link is a 403.
     */
    public function download(int $salesExport): StreamedResponse
    {
        $salesExport = SalesExport::findOrFail($salesExport);

        abort_unless($salesExport->isCompleted() && $salesExport->path !== null, 404);

        $response = Storage::disk(SalesExport::DISK)->download(
            $salesExport->path,
            "sales-export-{$salesExport->id}.csv",
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );

        // The URL itself is the secret: never let a shared cache keep the file.
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
