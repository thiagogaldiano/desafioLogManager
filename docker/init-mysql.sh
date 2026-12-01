#!/usr/bin/env bash
set -euo pipefail

for name in ORDER PAYMENT GATEWAY; do
    key="${name}_DB_PASSWORD"
    password="${!key}"
    if [[ ! $password =~ ^[a-zA-Z0-9_@%.+-]+$ ]]; then
        echo "Invalid local password for $key" >&2
        exit 1
    fi
    database="${name,,}_service"
    mysql --protocol=socket -uroot -p"${MYSQL_ROOT_PASSWORD}" <<SQL
CREATE DATABASE IF NOT EXISTS \`${database}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;
CREATE USER IF NOT EXISTS '${database}'@'%' IDENTIFIED BY '${password}';
GRANT ALL ON \`${database}\`.* TO '${database}'@'%';
SQL
done
