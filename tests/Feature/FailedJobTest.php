<?php

namespace Tests\Feature;

use App\Jobs\GenerateSalesExport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FailedJobTest extends TestCase
{
    use RefreshDatabase;

    private function logFailedJob(): string
    {
        $uuid = (string) Str::uuid();
        $payload = json_encode([
            'uuid' => $uuid,
            'displayName' => GenerateSalesExport::class,
            'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
            'data' => ['commandName' => GenerateSalesExport::class, 'command' => serialize(new GenerateSalesExport(1))],
            'attempts' => 3,
        ]);

        app('queue.failer')->log('database', 'exports', $payload, "RuntimeException: disk full in /app/Jobs/GenerateSalesExport.php:80\nStack trace:\n#0 secret/path.php(1)");

        return $uuid;
    }

    public function test_admins_can_list_failed_jobs_without_stack_traces(): void
    {
        $uuid = $this->logFailedJob();
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);

        $this->getJson('/api/admin/failed-jobs')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $uuid)
            ->assertJsonPath('data.0.queue', 'exports')
            ->assertJsonPath('data.0.job', GenerateSalesExport::class)
            ->assertJsonPath('data.0.exception', 'RuntimeException: disk full in /app/Jobs/GenerateSalesExport.php:80')
            ->assertJsonMissingPath('data.0.payload');
    }

    public function test_retrying_pushes_the_job_back_onto_its_queue(): void
    {
        config(['queue.default' => 'database']);
        $uuid = $this->logFailedJob();
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);

        $this->postJson("/api/admin/failed-jobs/{$uuid}/retry")->assertAccepted();

        $this->assertDatabaseMissing('failed_jobs', ['uuid' => $uuid]);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'exports')->count());
    }

    public function test_a_failed_job_can_be_deleted(): void
    {
        $uuid = $this->logFailedJob();
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);

        $this->deleteJson("/api/admin/failed-jobs/{$uuid}")->assertOk();

        $this->assertDatabaseMissing('failed_jobs', ['uuid' => $uuid]);
    }

    public function test_unknown_failed_jobs_are_not_found(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create(), ['*']);
        $uuid = (string) Str::uuid();

        $this->postJson("/api/admin/failed-jobs/{$uuid}/retry")->assertNotFound();
        $this->deleteJson("/api/admin/failed-jobs/{$uuid}")->assertNotFound();
    }

    public function test_non_admins_cannot_see_or_touch_failed_jobs(): void
    {
        $uuid = $this->logFailedJob();
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->getJson('/api/admin/failed-jobs')->assertForbidden();
        $this->postJson("/api/admin/failed-jobs/{$uuid}/retry")->assertForbidden();
        $this->deleteJson("/api/admin/failed-jobs/{$uuid}")->assertForbidden();
        $this->assertDatabaseHas('failed_jobs', ['uuid' => $uuid]);
    }
}
