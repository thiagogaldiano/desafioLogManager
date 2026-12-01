<?php

declare(strict_types=1);

use App\Presentation\Console\ConfigureOperator;
use App\Presentation\Console\ImportOrders;
use App\Presentation\Console\OrderMetrics;
use App\Presentation\Console\RelayOutbox;
use App\Presentation\Console\ReportOrder;
use App\Presentation\Http\Webhook;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', health: '/up', then: static function (): void {
        Route::post('/api/webhooks/marketplace', Webhook::class);
    })
    ->withMiddleware()
    ->withExceptions()
    ->withCommands([ConfigureOperator::class, ImportOrders::class, ReportOrder::class, RelayOutbox::class, OrderMetrics::class])
    ->withSchedule(static function (Schedule $schedule): void {
        $schedule->command('orders:metrics --log')->everyMinute()->sendOutputTo('/dev/stdout');
    })
    ->create();
