<?php

declare(strict_types=1);

use App\Presentation\Console\ConsumePayments;
use App\Presentation\Console\DeadLetter;
use App\Presentation\Console\PaymentMetrics;
use App\Presentation\Console\ReconcilePayment;
use App\Presentation\Console\RunPayments;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(health: '/up', then: static function (): void {
        Route::group([], __DIR__.'/../routes/operations.php');
    })
    ->withMiddleware()
    ->withExceptions()
    ->withCommands([ConsumePayments::class, ReconcilePayment::class, RunPayments::class, PaymentMetrics::class, DeadLetter::class])
    ->withSchedule(static function (Schedule $schedule): void {
        $schedule->command('payments:retry-due')->everyFiveSeconds()->sendOutputTo('/dev/stdout');
        $schedule->command('payments:metrics --log')->everyMinute()->sendOutputTo('/dev/stdout');
    })
    ->create();
