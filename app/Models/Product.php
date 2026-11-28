<?php

namespace App\Models;

use App\Observers\ProductObserver;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[ObservedBy(ProductObserver::class)]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'description',
        'price',
        'stock',
    ];

    protected $attributes = [
        'stock' => 0,
        'version' => 0,
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'stock' => 'integer',
            'version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        // Eloquent saves bump the version too, so an optimistic writer holding
        // an old version can't overwrite a change made through PATCH /products.
        static::updating(function (Product $product) {
            if ($product->isDirty() && ! $product->isDirty('version')) {
                $product->version = $product->getOriginal('version') + 1;
            }
        });
    }
}
