<?php

namespace Database\Factories;

use App\Models\SalesExport;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SalesExport>
 */
class SalesExportFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->admin(),
            'days' => 30,
            'status' => SalesExport::STATUS_PENDING,
        ];
    }

    public function completed(string $path = 'exports/sales-test.csv'): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => SalesExport::STATUS_COMPLETED,
            'path' => $path,
            'row_count' => 0,
            'completed_at' => now(),
        ]);
    }
}
