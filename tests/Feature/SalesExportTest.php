<?php

namespace Tests\Feature;

use App\Jobs\GenerateSalesExport;
use App\Models\Order;
use App\Models\Product;
use App\Models\SalesExport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class SalesExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(SalesExport::DISK);
    }

    private function placeOrder(Product $product, int $quantity): int
    {
        return $this->postJson('/api/orders', ['items' => [['product_id' => $product->id, 'quantity' => $quantity]]])
            ->assertCreated()->json('data.id');
    }

    public function test_requesting_an_export_returns_202_with_a_location_and_queues_the_job(): void
    {
        Queue::fake();
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);

        $response = $this->postJson('/api/reports/sales-exports', ['days' => 7])
            ->assertAccepted()
            ->assertJsonPath('data.status', SalesExport::STATUS_PENDING)
            ->assertJsonPath('data.days', 7)
            ->assertJsonMissingPath('data.download_url');

        $id = $response->json('data.id');
        $response->assertHeader('Location', route('reports.sales-exports.show', $id));

        Queue::assertPushedOn('exports', GenerateSalesExport::class, fn (GenerateSalesExport $job) => $job->salesExportId === $id);
    }

    public function test_the_job_writes_a_csv_of_non_cancelled_sales_with_formulas_neutralised(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);
        $formula = Product::factory()->create(['name' => '=HYPERLINK("http://evil")', 'price' => '2.50', 'stock' => 10]);
        $plain = Product::factory()->create(['name' => 'Plain mug', 'price' => '4.00', 'stock' => 10]);

        $this->placeOrder($formula, 2);
        $cancelled = $this->placeOrder($plain, 1);
        $this->postJson("/api/orders/{$cancelled}/cancel")->assertOk();

        $id = $this->postJson('/api/reports/sales-exports')->assertAccepted()->json('data.id');

        $this->getJson("/api/reports/sales-exports/{$id}")
            ->assertOk()
            ->assertJsonPath('data.status', SalesExport::STATUS_COMPLETED)
            ->assertJsonPath('data.row_count', 1);

        $csv = Storage::disk(SalesExport::DISK)->get("exports/sales-{$id}.csv");
        $lines = array_map('str_getcsv', array_filter(explode("\n", $csv)));

        $this->assertSame(['order_id', 'ordered_at', 'product_id', 'product_name', 'unit_price', 'quantity', 'line_total'], $lines[0]);
        $this->assertCount(2, $lines);
        $this->assertSame('\'=HYPERLINK("http://evil")', $lines[1][3]);
        $this->assertSame(['2.50', '2', '5.00'], array_slice($lines[1], 4));
    }

    public function test_orders_outside_the_requested_window_are_excluded(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);
        $product = Product::factory()->create(['stock' => 10]);
        $oldOrder = $this->placeOrder($product, 1);
        Order::whereKey($oldOrder)->update(['created_at' => now()->subDays(10)]);
        $this->placeOrder($product, 1);

        $this->postJson('/api/reports/sales-exports', ['days' => 7])
            ->assertAccepted()
            ->assertJsonPath('data.row_count', 1);
    }

    public function test_only_admins_can_request_exports(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->postJson('/api/reports/sales-exports')->assertForbidden();
        $this->assertSame(0, SalesExport::count());
    }

    public function test_days_is_validated(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);

        $this->postJson('/api/reports/sales-exports', ['days' => 0])->assertUnprocessable()->assertJsonValidationErrors('days');
        $this->postJson('/api/reports/sales-exports', ['days' => 366])->assertUnprocessable()->assertJsonValidationErrors('days');
    }

    public function test_another_admins_export_is_not_found(): void
    {
        $export = SalesExport::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);

        $this->getJson("/api/reports/sales-exports/{$export->id}")
            ->assertNotFound()
            ->assertJsonPath('message', 'Sales Export not found.');
    }

    public function test_the_signed_download_url_works_without_a_token(): void
    {
        $admin = User::factory()->admin()->create();
        $export = SalesExport::factory()->for($admin)->completed('exports/sales-x.csv')->create();
        Storage::disk(SalesExport::DISK)->put('exports/sales-x.csv', "order_id\n1\n");
        Sanctum::actingAs($admin, ['*']);
        $url = $this->getJson("/api/reports/sales-exports/{$export->id}")->json('data.download_url');

        $this->app['auth']->forgetGuards();
        $response = $this->get($url)->assertOk();

        $this->assertSame("order_id\n1\n", $response->streamedContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString("sales-export-{$export->id}.csv", $response->headers->get('Content-Disposition'));
    }

    public function test_tampered_unsigned_or_expired_download_urls_are_forbidden(): void
    {
        $admin = User::factory()->admin()->create();
        $export = SalesExport::factory()->for($admin)->completed()->create();
        $other = SalesExport::factory()->completed()->create();
        Sanctum::actingAs($admin, ['*']);
        $url = $this->getJson("/api/reports/sales-exports/{$export->id}")->json('data.download_url');

        $tampered = str_replace("/sales-exports/{$export->id}/", "/sales-exports/{$other->id}/", $url);
        $this->getJson($tampered)->assertForbidden();
        $this->getJson("/api/reports/sales-exports/{$export->id}/download")->assertForbidden();
        // A missing id is indistinguishable from an existing one without a valid signature.
        $this->getJson('/api/reports/sales-exports/999/download')->assertForbidden();

        $this->travel(16)->minutes();
        $this->getJson($url)->assertForbidden();
    }

    public function test_a_job_that_runs_out_of_retries_marks_the_export_failed(): void
    {
        $export = SalesExport::factory()->create();

        (new GenerateSalesExport($export->id))->failed(new RuntimeException('disk full'));

        $export->refresh();
        $this->assertSame(SalesExport::STATUS_FAILED, $export->status);
        $this->assertStringNotContainsString('disk full', $export->failure_reason);
    }

    public function test_a_completed_export_is_not_regenerated_when_the_job_runs_again(): void
    {
        $export = SalesExport::factory()->completed('exports/kept.csv')->create(['row_count' => 42]);

        (new GenerateSalesExport($export->id))->handle();

        $this->assertSame(42, $export->refresh()->row_count);
        Storage::disk(SalesExport::DISK)->assertMissing("exports/sales-{$export->id}.csv");
    }

    public function test_pruning_deletes_old_exports_and_their_files(): void
    {
        Storage::disk(SalesExport::DISK)->put('exports/old.csv', 'x');
        Storage::disk(SalesExport::DISK)->put('exports/new.csv', 'x');
        $old = SalesExport::factory()->completed('exports/old.csv')->create(['created_at' => now()->subDays(8)]);
        $new = SalesExport::factory()->completed('exports/new.csv')->create();

        $this->artisan('model:prune', ['--model' => [SalesExport::class]])->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelExists($new);
        Storage::disk(SalesExport::DISK)->assertMissing('exports/old.csv');
        Storage::disk(SalesExport::DISK)->assertExists('exports/new.csv');
    }
}
