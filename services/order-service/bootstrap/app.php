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
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', health: '/up', then: static function (): void {
        Route::post('/api/webhooks/marketplace', Webhook::class);
    })
    ->withMiddleware()
    ->withExceptions(static function (Exceptions $exceptions): void {
        $exceptions->render(static function (RedisException $exception, Request $request): ?JsonResponse {
            return $request->is('api/operations/login')
                ? response()->json(['message' => 'Não foi possível verificar as tentativas de acesso. Tente novamente.'], 503)
                : null;
        });
    })
    ->withCommands([ConfigureOperator::class, ImportOrders::class, ReportOrder::class, RelayOutbox::class, OrderMetrics::class])
    ->withSchedule(static function (Schedule $schedule): void {
        $schedule->command('orders:metrics --log')->everyMinute()->sendOutputTo('/dev/stdout');
    })
    ->create();
