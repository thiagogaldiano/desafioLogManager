<?php

declare(strict_types=1);

function respond(int $code, array $body): never
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_THROW_ON_ERROR);
    exit;
}

function paid(array $row): array
{
    return [
        'status' => 'paid', 'reference' => $row['reference'], 'order_id' => $row['order_id'],
        'amount_cents' => (int) $row['amount_cents'], 'currency' => 'BRL',
    ];
}

function provision(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS gateway_keys (
        idempotency_key VARBINARY(160) PRIMARY KEY,
        order_id VARBINARY(128) NOT NULL,
        amount_cents BIGINT UNSIGNED NOT NULL,
        calls INT UNSIGNED NOT NULL DEFAULT 0
    ) ENGINE=InnoDB');
    $db->exec('CREATE TABLE IF NOT EXISTS gateway_effects (
        idempotency_key VARBINARY(160) PRIMARY KEY,
        order_id VARBINARY(128) NOT NULL,
        amount_cents BIGINT UNSIGNED NOT NULL,
        reference VARCHAR(128) NOT NULL UNIQUE
    ) ENGINE=InnoDB');
    $db->exec('CREATE TABLE IF NOT EXISTS gateway_calls (
        id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
        idempotency_key VARBINARY(160) NOT NULL,
        outcome VARCHAR(48) NOT NULL,
        occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
    ) ENGINE=InnoDB');
}

function effect(PDO $db, string $key): ?array
{
    $query = $db->prepare('SELECT * FROM gateway_effects WHERE idempotency_key = ?');
    $query->execute([$key]);
    $row = $query->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
try {
    $db = new PDO(
        'mysql:host='.getenv('DB_HOST').';dbname=gateway_service;charset=utf8mb4',
        'gateway_service',
        (string) getenv('DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false],
    );

    if ($method === 'GET' && $path === '/health') {
        provision($db);
        respond(200, ['status' => 'ok']);
    }
    if ($method === 'GET' && $path === '/stats') {
        respond(200, [
            'calls' => (int) $db->query('SELECT COUNT(*) FROM gateway_calls')->fetchColumn(),
            'effects' => (int) $db->query('SELECT COUNT(*) FROM gateway_effects')->fetchColumn(),
            'total_cents' => (int) $db->query('SELECT COALESCE(SUM(amount_cents), 0) FROM gateway_effects')->fetchColumn(),
        ]);
    }
    $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
    if ($key === '' || strlen($key) > 160) {
        respond(422, ['code' => 'validation_failed']);
    }
    if ($method === 'GET' && $path === '/payments/lookup') {
        $row = effect($db, $key);
        $row === null ? respond(404, ['code' => 'not_found']) : respond(200, paid($row));
    }
    if ($method !== 'POST' || $path !== '/payments') {
        respond(404, ['code' => 'route_not_found']);
    }

    $input = json_decode((string) file_get_contents('php://input'), true);
    $order = $input['order_id'] ?? null;
    $amount = $input['amount_cents'] ?? null;
    if (! is_string($order) || strlen($order) > 128 || $order === '' || ! is_int($amount) || $amount < 0
        || ($input['currency'] ?? null) !== 'BRL') {
        respond(422, ['code' => 'validation_failed']);
    }

    $db->beginTransaction();
    $db->prepare('INSERT INTO gateway_keys (idempotency_key, order_id, amount_cents) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE calls = calls')
        ->execute([$key, $order, $amount]);
    $select = $db->prepare('SELECT * FROM gateway_keys WHERE idempotency_key = ? FOR UPDATE');
    $select->execute([$key]);
    $original = $select->fetch(PDO::FETCH_ASSOC);
    if ($original['order_id'] !== $order || (int) $original['amount_cents'] !== $amount) {
        $db->rollBack();
        respond(409, ['code' => 'idempotency_conflict']);
    }

    $db->prepare('UPDATE gateway_keys SET calls = calls + 1 WHERE idempotency_key = ?')->execute([$key]);
    $row = effect($db, $key);
    $mode = getenv('FAKE_GATEWAY_MODE') ?: 'fail_first';
    $outcome = match (true) {
        $row !== null => 'deduplicated',
        $mode === 'fail_always', $mode === 'fail_first' && (int) $original['calls'] === 0 => 'unavailable_before_payment',
        $mode === 'lose_first' => 'charged_response_lost',
        default => 'charged',
    };
    if ($row === null && in_array($outcome, ['charged', 'charged_response_lost'], true)) {
        $row = [
            'order_id' => $order, 'amount_cents' => $amount,
            'reference' => 'sim-'.hash('sha256', $key),
        ];
        $db->prepare('INSERT INTO gateway_effects (idempotency_key, order_id, amount_cents, reference) VALUES (?, ?, ?, ?)')
            ->execute([$key, $order, $amount, $row['reference']]);
    }

    $db->prepare('INSERT INTO gateway_calls (idempotency_key, outcome) VALUES (?, ?)')->execute([$key, $outcome]);
    $db->commit();

    if ($outcome === 'unavailable_before_payment') {
        header('Retry-After: 1');
        respond(503, ['code' => $outcome]);
    }
    if ($outcome === 'charged_response_lost') {
        // Commit the financial effect, then close the connection before the promised response is complete.
        header('Content-Type: application/json');
        header('Content-Length: 512');
        echo '{"status":';
        exit;
    }

    respond(200, paid($row));
} catch (Throwable $error) {
    error_log($error::class);
    respond(503, ['code' => 'simulator_unavailable']);
}
