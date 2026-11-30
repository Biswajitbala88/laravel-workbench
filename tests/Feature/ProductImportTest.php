<?php

namespace Tests\Feature;

use App\Jobs\ImportProductsChunk;
use App\Models\Product;
use App\Models\ProductImport;
use App\Models\User;
use Illuminate\Bus\PendingBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductImportTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<int, string>  $lines
     */
    private function csv(array $lines, string $name = 'products.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, implode("\n", $lines)."\n");
    }

    /**
     * @return array<int, string>
     */
    private function validLines(int $rows): array
    {
        $lines = ['name,description,price,stock'];

        for ($i = 1; $i <= $rows; $i++) {
            $lines[] = "Product {$i},\"Desc, with comma\",{$i}.5,{$i}";
        }

        return $lines;
    }

    public function test_an_import_is_split_into_a_batch_of_chunk_jobs_and_returns_202(): void
    {
        Bus::fake();
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);

        $response = $this->postJson('/api/products/imports', ['file' => $this->csv($this->validLines(250))])
            ->assertAccepted()
            ->assertJsonPath('data.total_rows', 250)
            ->assertJsonPath('data.filename', 'products.csv');

        $response->assertHeader('Location', route('products.imports.show', $response->json('data.id')));

        Bus::assertBatched(function (PendingBatch $batch) {
            return $batch->jobs->count() === 3
                && $batch->queue() === 'imports'
                && $batch->allowsFailures()
                && count($batch->jobs[2]->rows) === 50;
        });
    }

    public function test_the_batch_creates_the_products_and_reports_completion(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);

        $id = $this->postJson('/api/products/imports', ['file' => $this->csv($this->validLines(150))])
            ->assertAccepted()->json('data.id');

        $this->assertSame(150, Product::count());
        $this->assertDatabaseHas('products', ['name' => 'Product 7', 'description' => 'Desc, with comma', 'price' => '7.50', 'stock' => 7]);

        $this->getJson("/api/products/imports/{$id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.progress', 100)
            ->assertJsonPath('data.jobs', ['total' => 2, 'pending' => 0, 'failed' => 0]);
    }

    public function test_optional_columns_may_be_omitted_and_header_is_normalised(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);

        $this->postJson('/api/products/imports', ['file' => $this->csv(["\xEF\xBB\xBF Name ,PRICE", 'Mug,3'])])
            ->assertAccepted();

        $this->assertDatabaseHas('products', ['name' => 'Mug', 'price' => '3.00', 'stock' => 0, 'description' => null]);
    }

    public function test_invalid_rows_reject_the_whole_file_with_row_numbers(): void
    {
        Bus::fake();
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);

        $this->postJson('/api/products/imports', ['file' => $this->csv([
            'name,price,stock',
            'Good,1.00,1',
            ',2.00,1',
            'Bad price,abc,1',
            'Bad stock,1.00,-4',
        ])])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rows.3.name', 'rows.4.price', 'rows.5.stock']);

        $this->assertSame(0, Product::count());
        $this->assertSame(0, ProductImport::count());
        Bus::assertNothingBatched();
    }

    public function test_bad_headers_and_empty_files_are_rejected(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);

        $this->postJson('/api/products/imports', ['file' => $this->csv(['name,cost', 'Mug,3'])])
            ->assertUnprocessable()
            ->assertJsonPath('errors.file.0', 'The header row must contain name and price, and may contain description and stock. Missing: price. Unknown: cost.');

        $this->postJson('/api/products/imports', ['file' => $this->csv(['name,price'])])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');

        $this->postJson('/api/products/imports', ['file' => UploadedFile::fake()->image('products.png')])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');

        $this->postJson('/api/products/imports')->assertUnprocessable()->assertJsonValidationErrors('file');
    }

    public function test_only_admins_can_import(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->postJson('/api/products/imports', ['file' => $this->csv($this->validLines(1))])->assertForbidden();
        $this->assertSame(0, Product::count());
    }

    public function test_a_running_import_can_be_cancelled_once(): void
    {
        Queue::fake(); // the batch is stored, but its jobs never run
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);
        $id = $this->postJson('/api/products/imports', ['file' => $this->csv($this->validLines(5))])
            ->assertAccepted()
            ->assertJsonPath('data.status', 'processing')
            ->json('data.id');

        $this->deleteJson("/api/products/imports/{$id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->deleteJson("/api/products/imports/{$id}")->assertConflict();
    }

    public function test_a_chunk_from_a_cancelled_batch_creates_nothing(): void
    {
        Queue::fake();
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);
        $id = $this->postJson('/api/products/imports', ['file' => $this->csv($this->validLines(5))])->json('data.id');
        $this->deleteJson("/api/products/imports/{$id}")->assertOk();

        $job = (new ImportProductsChunk([['name' => 'X', 'description' => null, 'price' => '1.00', 'stock' => 1]]))
            ->withBatchId(ProductImport::find($id)->batch_id);
        $job->handle();

        $this->assertSame(0, Product::count());
    }

    public function test_another_admins_import_is_not_found(): void
    {
        $owner = User::factory()->admin()->create();
        $import = ProductImport::create(['user_id' => $owner->id, 'filename' => 'a.csv', 'total_rows' => 1]);
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);

        $this->getJson("/api/products/imports/{$import->id}")->assertNotFound();
        $this->deleteJson("/api/products/imports/{$import->id}")->assertNotFound();
    }
}
