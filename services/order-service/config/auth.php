<?php

declare(strict_types=1);

use App\Infrastructure\Operations\Operator;

return [
    'defaults' => ['guard' => 'web'],
    'guards' => ['web' => ['driver' => 'session', 'provider' => 'operators']],
    'providers' => ['operators' => ['driver' => 'eloquent', 'model' => Operator::class]],
];
