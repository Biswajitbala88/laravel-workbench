<?php

namespace App\Providers;

use App\Repositories\CachedProductRepository;
use App\Repositories\Contracts\ProductRepository;
use App\Repositories\EloquentProductRepository;
use App\Services\ProductCache;
use Illuminate\Contracts\Support\DeferrableProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Deferred provider: Laravel doesn't load it on every request, only the
 * first time something asks the container for a class in provides().
 */
class RepositoryServiceProvider extends ServiceProvider implements DeferrableProvider
{
    public function register(): void
    {
        // Interface → implementation, wrapped in the caching decorator.
        // singleton: one instance per request (per app lifecycle).
        $this->app->singleton(ProductRepository::class, fn ($app) => new CachedProductRepository(
            $app->make(EloquentProductRepository::class),
            $app->make(ProductCache::class),
        ));
    }

    /** @return array<int, class-string> */
    public function provides(): array
    {
        return [ProductRepository::class];
    }
}
