<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Product\ImportProductsRequest;
use App\Http\Resources\ProductImportResource;
use App\Models\Product;
use App\Services\ProductImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;

class ProductImportController extends Controller
{
    public function store(ImportProductsRequest $request, ProductImporter $importer): JsonResponse
    {
        $import = $importer->start($request->user(), $request->file('file'));

        return response()->json([
            'message' => 'Import queued. Poll the Location URL for its progress.',
            'data' => new ProductImportResource($import),
        ], 202)->header('Location', route('products.imports.show', $import->id));
    }

    public function show(Request $request, int $productImport): JsonResponse
    {
        Gate::authorize('create', Product::class);

        $import = $request->user()->productImports()->findOrFail($productImport);

        return response()->json([
            'data' => new ProductImportResource($import),
        ]);
    }

    /**
     * Cancels the chunks that haven't run yet. Chunks already imported stay:
     * a batch is not a transaction and is never rolled back.
     */
    public function destroy(Request $request, int $productImport): JsonResponse
    {
        Gate::authorize('create', Product::class);

        $import = $request->user()->productImports()->findOrFail($productImport);
        $batch = $import->batch_id ? Bus::findBatch($import->batch_id) : null;

        if ($batch === null || $import->finished_at !== null || $batch->cancelled()) {
            return response()->json(['message' => 'This import has already finished or been cancelled.'], 409);
        }

        $batch->cancel();

        return response()->json([
            'message' => 'Import cancelled. Rows already imported are kept.',
            'data' => new ProductImportResource($import),
        ]);
    }
}
