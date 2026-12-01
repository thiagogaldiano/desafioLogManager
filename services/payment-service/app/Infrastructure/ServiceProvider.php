<?php

declare(strict_types=1);

namespace App\Infrastructure;

use App\Application\Payment\Ports\DeliveryInbox;
use App\Application\Payment\Ports\DriverPaymentGateway;
use App\Application\Payment\Ports\PaymentStore;
use App\Application\Payment\Ports\ReconciliationStore;
use App\Domain\Payment\Policies\RetryPolicy;
use App\Infrastructure\Gateways\HttpPaymentGateway;
use App\Infrastructure\Persistence\SqlPaymentStore;
use Illuminate\Database\Connection;
use Illuminate\Support\ServiceProvider as BaseProvider;
use Psr\Clock\ClockInterface;

final class ServiceProvider extends BaseProvider
{
    public function register(): void
    {
        $this->app->bind(Connection::class, static fn ($app) => $app['db']->connection());
        $this->app->bind(ClockInterface::class, SystemClock::class);
        $this->app->bind(PaymentStore::class, SqlPaymentStore::class);
        $this->app->bind(ReconciliationStore::class, SqlPaymentStore::class);
        $this->app->bind(DeliveryInbox::class, SqlPaymentStore::class);
        $this->app->bind(RetryPolicy::class, static fn () => new RetryPolicy(random_int(...)));
        $this->app->bind(DriverPaymentGateway::class, static fn () => new HttpPaymentGateway(
            (string) config('delivery.gateway.url'), (bool) config('delivery.gateway.idempotent'), (bool) config('delivery.gateway.lookup'),
        ));
    }
}
