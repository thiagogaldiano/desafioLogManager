# Diagramas entidade-relacionamento

Os diagramas descrevem os bancos MySQL/InnoDB do Order Service e do Payment Service. Cada serviço possui seu próprio schema. O esquema `gateway_service` pertence ao simulador usado no perfil `demo`.

`PK` indica chave primária, `FK` indica chave estrangeira e `UK` indica restrição única de uma coluna. As tabelas abaixo dos diagramas listam os índices secundários e as restrições únicas, incluindo as compostas. Campos marcados como `NULL` aceitam ausência de valor. Em tipos como `bigint_unsigned`, o sublinhado representa um espaço no tipo SQL.

Os relacionamentos rotulados com **FK** são garantidos pelo MySQL. Os demais vínculos desenhados são lógicos e são mantidos pela aplicação.

## Order Service

Banco `order_service`. `orders.store_id` referencia `stores.id` com restrição de atualização e exclusão da loja referenciada. `order_keys` permite serializar o processamento de um pedido mesmo quando sua criação ainda está pendente. Um recebimento inválido pode ser registrado em `event_receipts` antes de haver um evento válido que sirva de referência.

```mermaid
erDiagram
    direction TB
    stores ||..o{ orders : "FK store_id"
    order_keys ||..o| orders : "lógico order_id"
    order_keys ||..o{ inbound_events : "lógico order_id"
    inbound_events |o..o{ event_receipts : "lógico event_id"
    orders ||..o{ outbox : "lógico order_id"
    operators |o..o{ sessions : "lógico user_id"

    stores {
        bigint_unsigned id PK
        varchar(255) name UK
        datetime(6) created_at
    }

    orders {
        varchar(128) order_id PK
        bigint_unsigned value_cents
        varchar(32) status
        datetime(6) created_occurred_at
        datetime(6) last_occurred_at
        bigint_unsigned version
        datetime(6) updated_at
        bigint_unsigned store_id FK
    }

    order_keys {
        varchar(128) order_id PK
    }

    inbound_events {
        varchar(128) event_id PK
        varchar(128) order_id
        varchar(32) type
        datetime(6) occurred_at
        longtext payload
        char(64) payload_hash
        varchar(32) status
        varchar(64) reason "NULL"
        int_unsigned attempts
        datetime(6) processed_at "NULL"
        datetime(6) received_at
        varchar(128) correlation_id
    }

    event_receipts {
        bigint_unsigned id PK
        varchar(128) event_id "NULL"
        varchar(32) result
        varchar(64) reason "NULL"
        datetime(6) received_at
        varchar(128) correlation_id
    }

    outbox {
        char(64) message_id PK
        varchar(128) order_id
        varchar(48) type
        json payload
        datetime(6) published_at "NULL"
        datetime(6) created_at
        datetime(6) available_at
        datetime(6) lease_until "NULL"
        char(36) claim_token "NULL"
        int_unsigned attempts
    }

    operators {
        bigint_unsigned id PK
        varchar(80) username UK
        varchar(255) password
        varchar(100) remember_token "NULL"
        timestamp created_at "NULL"
        timestamp updated_at "NULL"
    }

    sessions {
        varchar(255) id PK
        bigint_unsigned user_id "NULL"
        varchar(45) ip_address "NULL"
        text user_agent "NULL"
        longtext payload
        int last_activity
    }

    operator_order_actions {
        char(64) action_key PK
        char(64) fingerprint
        json result "NULL"
    }

    migrations {
        int_unsigned id PK
        varchar(255) migration
        int batch
    }
```

| Tabela | Tipo | Colunas na ordem do índice |
| --- | --- | --- |
| `stores` | Único | `(name)` |
| `orders` | Índice | `(status, updated_at)` |
| `orders` | Índice | `(store_id)` |
| `inbound_events` | Índice | `(status, received_at)` |
| `inbound_events` | Índice | `(order_id, status, occurred_at, event_id)` |
| `event_receipts` | Índice | `(event_id, received_at)` |
| `outbox` | Único | `(order_id, type)` |
| `outbox` | Índice | `(published_at, available_at)` |
| `operators` | Único | `(username)` |
| `sessions` | Índice | `(last_activity)` |
| `sessions` | Índice | `(user_id)` |

## Payment Service

Banco `payment_service`. Cada obrigação tem um `order_id` único. Tentativas e reconciliações referenciam a obrigação por `payment_id`. A inbox também registra mensagens que já foram entregues para um pedido, por isso uma mensagem registrada pode ficar sem uma obrigação associada diretamente.

```mermaid
erDiagram
    direction TB
    inbox ||..o| payments : "lógico message_id"
    payments ||..o{ payment_attempts : "FK payment_id"
    payments ||..o{ payment_reconciliations : "FK payment_id"

    payments {
        char(36) id PK
        varchar(128) order_id UK
        varchar(128) message_id
        varchar(128) correlation_id
        bigint_unsigned amount_cents
        varchar(24) status
        varchar(160) idempotency_key UK
        int_unsigned attempts
        int_unsigned attempt_limit
        tinyint(1) uncertain
        datetime(6) next_attempt_at "NULL"
        datetime(6) lease_until "NULL"
        char(36) claim_token "NULL"
        varchar(255) provider_reference "NULL"
        varchar(64) last_error "NULL"
        datetime(6) paid_at "NULL"
        timestamp(6) created_at "NULL"
        timestamp(6) updated_at "NULL"
    }

    inbox {
        varchar(128) message_id PK
        char(64) payload_hash
        datetime(6) received_at
        varchar(32) result
    }

    payment_attempts {
        bigint_unsigned id PK
        char(36) payment_id FK
        int_unsigned attempt_number
        varchar(24) outcome
        varchar(64) error_code "NULL"
        datetime(6) started_at
        datetime(6) finished_at "NULL"
    }

    payment_reconciliations {
        bigint_unsigned id PK
        char(36) payment_id FK
        varchar(128) actor
        varchar(64) result
        varchar(255) provider_reference "NULL"
        datetime(6) created_at
    }

    migrations {
        int_unsigned id PK
        varchar(255) migration
        int batch
    }
```

| Tabela | Tipo | Colunas na ordem do índice |
| --- | --- | --- |
| `payments` | Único | `(idempotency_key)` |
| `payments` | Único | `(order_id)` |
| `payments` | Índice | `(status, lease_until)` |
| `payments` | Índice | `(status, next_attempt_at)` |
| `payment_attempts` | Único | `(payment_id, attempt_number)` |
| `payment_reconciliations` | Índice | `(payment_id)` |

## Vínculos entre os serviços

A mensagem [`OrderDelivered.v1`](../contracts/order-delivered.v1.json) é publicada pelo relay a partir de `order_service.outbox` e consumida em `payment_service.inbox`. O `message_id` correlaciona as duas pontas, e o `order_id` correlaciona o pedido com a obrigação financeira. O vínculo atravessa o RabbitMQ e é mantido pelos serviços.

A [referência dos endpoints](endpoints.md) descreve as rotas HTTP e seus exemplos.
