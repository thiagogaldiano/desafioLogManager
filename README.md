# Processador de entregas e pagamentos

Desafio técnico com dois serviços Laravel 11 em PHP 8.3, MySQL/InnoDB e RabbitMQ. O Order Service registra e ordena as transições dos pedidos. O Payment Service cria uma obrigação por pedido entregue e registra cada tentativa de pagamento. A comissão em BRL é de 10%, arredondada ao centavo mais próximo.

```mermaid
flowchart LR
    Marketplace --> Webhook
    Fixture --> Importador
    Webhook --> Orders[Order Service]
    Importador --> Orders
    Orders --> DB1[(Orders, Inbox e Outbox)]
    DB1 --> Relay
    Relay --> RabbitMQ
    RabbitMQ --> Payments[Payment Service]
    Payments --> DB2[(Inbox, pagamentos e tentativas)]
    DB2 --> Scheduler
    Scheduler --> Gateway
    RabbitMQ --> DLQ
```

## Execução local

Com Docker Engine e Docker Compose V2 disponíveis na distribuição, execute na raiz:

```bash
cp .env.example .env
docker compose --profile demo up -d --build
docker compose exec order php artisan orders:process /fixtures/events.json
docker compose exec order php artisan orders:report
docker compose exec payment php artisan payments:metrics
docker compose exec gateway php -r 'echo file_get_contents("http://127.0.0.1:8080/stats"), PHP_EOL;'
```

A API escuta em `127.0.0.1:8088` por padrão. O Compose inicia migrations antes dos workers e guarda MySQL e RabbitMQ em volumes persistentes. O simulador começa em `fail_first`. A primeira chamada de cada pagamento falha antes da cobrança, e o scheduler agenda o retry. Após a conclusão:

| Pedido | Status | Efeito financeiro |
| --- | --- | --- |
| PED-100 | delivered | R$ 15,00 |
| PED-200 | cancelled | Nenhum |
| PED-300 | delivered | R$ 20,00 |

O simulador deve retornar `{"calls":4,"effects":2,"total_cents":3500}`. O replay da fixture aumenta os recebimentos auditados e mantém esses totais. `docker compose --profile demo down` preserva os volumes.

## Entrada e comandos

`POST /api/webhooks/marketplace` recebe um objeto JSON ou um array. Os IDs são ASCII, sensíveis a maiúsculas e têm até 128 caracteres. Use timestamps UTC em RFC 3339. A criação recebe `payload.store` e `payload.value` como número decimal em reais, com até duas casas. Status posteriores usam o valor persistido na criação.

```bash
curl -fsS http://127.0.0.1:8088/api/webhooks/marketplace \
  -H 'Content-Type: application/json' --data-binary @fixtures/events.json
```

O webhook retorna resultados individuais e um resumo. Um evento único pode retornar 200 para aplicado ou ignorado, 202 para dependência pendente, 409 para conflito de ID ou 422 para outra rejeição. Um lote válido usa 200 com status por item. JSON malformado retorna 400 e falha transitória retorna 503. O cliente pode reenviar o mesmo lote. Se houver um segredo configurado, envie `X-Marketplace-Signature: sha256=<HMAC do corpo bruto>`. Fora de `local` e `testing`, a falta do segredo bloqueia a entrada. Confirme o formato da assinatura com o marketplace antes de uma integração real.

| Comando Artisan | Serviço | Uso |
| --- | --- | --- |
| `orders:process {file}` | order | 0 para lote processado, 1 para falha transitória, 2 para arquivo inválido ou rejeições |
| `orders:report {orderId?} --limit=100` | order | Estado, pendências, histórico e metadados do outbox |
| `outbox:relay [--once]` | order | Publicação contínua ou até 100 mensagens elegíveis |
| `payments:work [--once]` | payment | Consumo contínuo ou até 100 mensagens disponíveis |
| `payments:retry-due --limit=4` | payment | Ciclo de reivindicação de pagamentos e recuperação de leases |
| `payments:reconcile {orderId} --actor=<identidade>` | payment | 0 para pagamento confirmado, 1 para resultado inconclusivo ou estado inelegível, 2 para argumentos inválidos |
| `payments:dead-letter [--replay=<sha256>]` | payment | Inspeção do primeiro item da DLQ. Reenvio exige conteúdo válido e hash correspondente |
| `orders:metrics [--log]`, `payments:metrics [--log]` | ambos | Contagens, idade de pendências, backlog, DLQ e tentativas |

`payments:reconcile` aceita `--retry-if-absent` quando o provedor informa ausência conclusiva e garante idempotência. A intervenção exige um operador identificado e autoriza uma tentativa adicional, registrada no banco. Inspecione o pedido, o outbox, a inbox, a obrigação e a referência do provedor antes de reprocessar. Para inspecionar as tentativas em MySQL, relacione `payments.id` a `payment_attempts.payment_id` e a `payment_reconciliations.payment_id` no banco `payment_service`. Um pagamento ambíguo permanece `unknown` enquanto a evidência externa for insuficiente. A mesma chave e o mesmo valor acompanham todos os retries elegíveis.

## Testes

```bash
docker compose build order payment gateway
for service in order payment; do
  docker compose run --rm --no-deps "$service" php artisan test --testsuite=Unit
  docker compose run --rm --no-deps "$service" vendor/bin/pint --test
  docker compose run --rm --no-deps "$service" vendor/bin/phpstan analyse --memory-limit=512M
done

# Use um projeto vazio para controlar o relógio, reiniciar a infraestrutura e repetir a fixture.
COMPOSE_PROJECT_NAME=delivery-acceptance ./scripts/acceptance.sh

# Use outro projeto com filas e bancos dedicados aos testes reais.
export COMPOSE_PROJECT_NAME=delivery-integration
export FAKE_GATEWAY_MODE=lose_first
docker compose up -d --wait mysql rabbitmq gateway
docker compose run --rm --no-deps order php artisan migrate --force
docker compose run --rm --no-deps payment php artisan migrate --force
docker compose run --rm --no-deps -e RUN_INTEGRATION=1 order php artisan test
docker compose run --rm --no-deps -e RUN_INTEGRATION=1 -e EXPECT_LOST_RESPONSE=1 payment php artisan test
```

`lose_first` grava a cobrança e interrompe a resposta antes de completá-la. Uma segunda chamada com a mesma chave devolve a referência original. Outros modos do simulador são `fail_first`, `fail_always` e `success`.

## Decisões e limites

- Todos os escritores do pedido bloqueiam a linha `order_keys`. Pendências são reaplicadas por timestamp e ID. Um conflito após decisão terminal fica auditado e exige verificação no marketplace. A ordem histórica real requer sequência autoritativa ou consulta antes da liquidação.
- O outbox usa confirmação de publicação e roteamento obrigatório. O consumidor dá ACK após commit. Ambas as pontas toleram entrega repetida. Banco, fila e provedor possuem janelas de falha independentes.
- O scheduler consulta MySQL a cada cinco segundos. O serviço registra a tentativa antes da chamada HTTP e condiciona a atualização ao token e ao lease. O adaptador legado aceita `pay(string $orderId, float $amount): void` e converte centavos na borda. A garantia externa depende de deduplicação atômica ou consulta conclusiva do provedor.
- Logs JSON correlacionam eventos, mensagens e tentativas. Os schedulers registram métricas a cada minuto. Pendências de criação com uma hora de idade geram alerta. A demonstração usa o servidor PHP incluído na imagem e o RabbitMQ de um nó.
- O requisito Laravel 11 está fixado em 11.57.2 nos lockfiles. Na geração, o Composer reportou cinco avisos para `laravel/framework`. Rode `composer audit` para ver a situação atual. O Compose é para uso local. Antes de expor a aplicação, migre para uma versão suportada e valide os contratos reais de assinatura, idempotência e reconciliação.
- Em 2 milhões de eventos/dia, a média é de aproximadamente 23,1/s. Use os alvos de 231 e 1.157 eventos/s como hipóteses de pico. O script abaixo mede requisições de criação independentes e inclui espera pelo cliente no p95. Use `orders:metrics` e `payments:metrics` para acompanhar filas e outbox em cenários que incluam entrega.

```bash
docker compose run --rm --no-deps -v "$PWD/scripts:/bench:ro" order \
  php /bench/load.php http://order:8080/api/webhooks/marketplace 231 3 64
docker compose run --rm --no-deps -v "$PWD/scripts:/bench:ro" order \
  php /bench/load.php http://order:8080/api/webhooks/marketplace 1157 3 64
```

Em uma execução local de 3 segundos por alvo e 64 requisições em voo, todos os pedidos retornaram HTTP 200.

| Alvo (eventos/s) | Requisições | Vazão de conclusão (eventos/s) | p95 (com espera no cliente) |
| --- | ---: | ---: | ---: |
| 231 | 693 | 229,0 | 78,2 ms |
| 1.157 | 3.471 | 237,9 | 11,0 s |

O segundo pico acumulou espera no cliente e levou 14,6 segundos para concluir. Os valores descrevem esta execução local.
