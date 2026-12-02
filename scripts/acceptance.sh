#!/usr/bin/env bash
set -euo pipefail

# Run on a fresh Compose project and leave its volumes available for inspection.
docker compose up -d --wait --wait-timeout 120 mysql redis rabbitmq gateway
docker compose run --rm --no-deps order php artisan migrate --force
docker compose run --rm --no-deps payment php artisan migrate --force

transfer() {
    docker compose run --rm --no-deps order php artisan outbox:relay --once
    docker compose run --rm --no-deps payment php artisan payments:work --once
}

docker compose run --rm --no-deps order php artisan orders:process /fixtures/events.json
transfer
docker compose run --rm --no-deps payment php tests/acceptance.php run
docker compose up -d --force-recreate --wait --wait-timeout 120 mysql redis rabbitmq gateway
docker compose run --rm --no-deps order php artisan orders:process /fixtures/events.json
transfer
docker compose run --rm --no-deps payment php artisan payments:retry-due
docker compose run --rm --no-deps payment php tests/acceptance.php check
docker compose run --rm --no-deps order php tests/acceptance.php
docker compose run --rm --no-deps order php artisan orders:report
