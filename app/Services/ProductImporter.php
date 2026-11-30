<?php

namespace App\Services;

use App\Jobs\ImportProductsChunk;
use App\Models\ProductImport;
use App\Models\User;
use Illuminate\Bus\Batch;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use SplFileObject;

/**
 * Validate synchronously, process asynchronously.
 *
 * Every row is validated inside the request, so the client gets one 422 with
 * all bad rows instead of discovering them later in a half-finished import.
 * Only then are the rows split into chunks and queued as ONE batch, whose
 * progress the client polls through GET /api/products/imports/{id}.
 */
class ProductImporter
{
    public const MAX_ROWS = 5000;

    public const CHUNK_SIZE = 100;

    /** Errors reported back are capped, so a broken 5000-row file doesn't produce a 5000-entry response. */
    private const MAX_REPORTED_ERRORS = 50;

    private const REQUIRED_COLUMNS = ['name', 'price'];

    private const OPTIONAL_COLUMNS = ['description', 'stock'];

    public function start(User $user, UploadedFile $file): ProductImport
    {
        $rows = $this->validatedRows($file);

        $import = ProductImport::create([
            'user_id' => $user->id,
            'filename' => mb_substr($file->getClientOriginalName(), 0, 255),
            'total_rows' => count($rows),
        ]);

        $importId = $import->id;
        $jobs = array_map(
            fn (array $chunk) => new ImportProductsChunk($chunk),
            array_chunk($rows, self::CHUNK_SIZE),
        );

        $batch = Bus::batch($jobs)
            ->name("product-import:{$importId}")
            ->onQueue('imports')
            // Chunks are independent and each one is atomic, so one failed chunk
            // should not cancel the others; the failure count is reported instead.
            ->allowFailures()
            // finally() runs once every job has run (succeeded or failed for good).
            // Callbacks are serialized: they capture the id, never $this or a model.
            ->finally(function (Batch $batch) use ($importId) {
                ProductImport::whereKey($importId)->update(['finished_at' => now()]);
            })
            ->dispatch();

        $import->update(['batch_id' => $batch->id]);

        return $import->refresh();
    }

    /**
     * @return array<int, array{name: string, description: string|null, price: string, stock: int}>
     *
     * @throws ValidationException
     */
    private function validatedRows(UploadedFile $file): array
    {
        $csv = new SplFileObject($file->getRealPath());
        $csv->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY | SplFileObject::READ_AHEAD | SplFileObject::DROP_NEW_LINE);
        $csv->setCsvControl(',', '"', '');

        $header = null;
        $rows = [];
        $errors = [];

        foreach ($csv as $index => $values) {
            if ($values === [null] || $values === false) {
                continue;
            }

            if ($header === null) {
                $header = $this->header($values);

                continue;
            }

            if (count($rows) >= self::MAX_ROWS) {
                throw ValidationException::withMessages([
                    'file' => ['The file may not contain more than '.self::MAX_ROWS.' rows.'],
                ]);
            }

            $line = $index + 1;
            $row = $this->combine($header, $values);
            $validator = Validator::make($row, [
                'name' => ['required', 'string', 'max:255'],
                'description' => ['nullable', 'string', 'max:5000'],
                'price' => ['required', 'numeric', 'min:0', 'max:99999999.99'],
                'stock' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            ]);

            if ($validator->fails()) {
                foreach ($validator->errors()->messages() as $field => $messages) {
                    if (count($errors) < self::MAX_REPORTED_ERRORS) {
                        $errors["rows.{$line}.{$field}"] = $messages;
                    }
                }

                continue;
            }

            $rows[] = [
                'name' => $row['name'],
                'description' => $row['description'],
                'price' => number_format((float) $row['price'], 2, '.', ''),
                'stock' => (int) ($row['stock'] ?? 0),
            ];
        }

        if ($header === null) {
            throw ValidationException::withMessages(['file' => ['The file is empty.']]);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if ($rows === []) {
            throw ValidationException::withMessages(['file' => ['The file has a header but no product rows.']]);
        }

        return $rows;
    }

    /**
     * @param  array<int, string|null>  $values
     * @return array<int, string>
     */
    private function header(array $values): array
    {
        // Strip a UTF-8 BOM (Excel adds one) and normalise "Name " → "name".
        $header = array_map(
            fn (?string $column) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $column))),
            $values,
        );

        $missing = array_diff(self::REQUIRED_COLUMNS, $header);
        $unknown = array_diff($header, [...self::REQUIRED_COLUMNS, ...self::OPTIONAL_COLUMNS]);

        if ($missing !== [] || $unknown !== []) {
            throw ValidationException::withMessages([
                'file' => [
                    'The header row must contain name and price, and may contain description and stock.'
                    .($missing ? ' Missing: '.implode(', ', $missing).'.' : '')
                    .($unknown ? ' Unknown: '.implode(', ', $unknown).'.' : ''),
                ],
            ]);
        }

        return $header;
    }

    /**
     * @param  array<int, string>  $header
     * @param  array<int, string|null>  $values
     * @return array{name: string|null, description: string|null, price: string|null, stock: string|null}
     */
    private function combine(array $header, array $values): array
    {
        $row = ['name' => null, 'description' => null, 'price' => null, 'stock' => null];

        foreach ($header as $position => $column) {
            $value = isset($values[$position]) ? trim($values[$position]) : '';
            $row[$column] = $value === '' ? null : $value;
        }

        return $row;
    }
}
