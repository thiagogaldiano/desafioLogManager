<?php

declare(strict_types=1);

// Exercise single-event requests at a fixed target rate. Each request uses an independent order.
$url = $argv[1] ?? 'http://order:8080/api/webhooks/marketplace';
$rate = (int) ($argv[2] ?? 231);
$seconds = (int) ($argv[3] ?? 5);
$concurrency = (int) ($argv[4] ?? 64);
if ($rate < 1 || $seconds < 1 || $seconds > 60 || $concurrency < 1 || $concurrency > 256 || $rate * $seconds > 100_000) {
    fwrite(STDERR, "Usage: php load.php URL requests_per_second seconds concurrency\n");
    exit(2);
}

$total = $rate * $seconds;
$batch = bin2hex(random_bytes(6));
$multi = curl_multi_init();
$active = [];
$latencies = [];
$statuses = [];
$sent = 0;
$start = hrtime(true);
$time = gmdate('Y-m-d\TH:i:s\Z');

while ($sent < $total || $active !== []) {
    while ($sent < $total && count($active) < $concurrency) {
        $scheduled = $start + (int) ($sent * 1_000_000_000 / $rate);
        if (hrtime(true) < $scheduled) {
            break;
        }
        $id = 'bench-'.$batch.'-'.$sent++;
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Correlation-Id: '.$batch],
            CURLOPT_POSTFIELDS => json_encode([
                'event_id' => $id, 'order_id' => $id, 'type' => 'created', 'occurred_at' => $time,
                'payload' => ['store' => 'Carga', 'value' => 1],
            ], JSON_THROW_ON_ERROR),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
        ]);
        $active[spl_object_id($curl)] = $scheduled;
        curl_multi_add_handle($multi, $curl);
    }

    curl_multi_exec($multi, $running);
    while (($info = curl_multi_info_read($multi)) !== false) {
        $curl = $info['handle'];
        $key = spl_object_id($curl);
        $code = $info['result'] === CURLE_OK ? curl_getinfo($curl, CURLINFO_RESPONSE_CODE) : 'network_error';
        $statuses[$code] = ($statuses[$code] ?? 0) + 1;
        $latencies[] = (hrtime(true) - $active[$key]) / 1_000_000;
        unset($active[$key]);
        curl_multi_remove_handle($multi, $curl);
    }

    if ($active !== []) {
        if (curl_multi_select($multi, 0.001) === -1) {
            usleep(500);
        }
    } elseif ($sent < $total) {
        usleep(500);
    }
}
curl_multi_close($multi);

sort($latencies, SORT_NUMERIC);
$duration = (hrtime(true) - $start) / 1_000_000_000;
echo json_encode([
    'target_per_second' => $rate, 'requests' => $total, 'status_counts' => $statuses,
    'duration_seconds' => round($duration, 3), 'completed_per_second' => round($total / $duration, 1),
    'p95_ms_including_scheduling_delay' => round($latencies[(int) ceil(count($latencies) * 0.95) - 1], 1),
], JSON_THROW_ON_ERROR).PHP_EOL;

exit(($statuses[200] ?? 0) === $total ? 0 : 1);
