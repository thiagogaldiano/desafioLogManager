<?php

declare(strict_types=1);

namespace App\Infrastructure;

use App\Application\Order\Ports\OrderStore;
use App\Infrastructure\Persistence\SqlOrderStore;
use Illuminate\Database\Connection;
use Illuminate\Support\ServiceProvider as BaseProvider;

final class ServiceProvider extends BaseProvider
{
    public function register(): void
    {
        $this->app->bind(Connection::class, static fn ($app) => $app['db']->connection());
        $this->app->bind(OrderStore::class, SqlOrderStore::class);
    }
}
