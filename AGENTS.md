# Processador de eventos de entrega e pagamento

## 1. Objetivo

Implementar um desafio técnico executável em PHP 8.2+ e Laravel 11, com DDD pragmático, SOLID, arquitetura hexagonal, microsserviços, idempotência persistente, retry e testes unitários com Pest PHP. Priorizar consistência financeira, rastreabilidade e simplicidade. Não introduzir infraestrutura sem necessidade demonstrável.

## 2. Regras de negócio e decisões

- Eventos: `created`, `ready_to_ship`, `shipped`, `delivered`, `cancelled`.
- Progressão monotônica: `created < ready_to_ship < shipped < delivered`. Permitir saltos porque webhooks intermediários podem faltar; não fabricar eventos intermediários.
- `delivered` e `cancelled` são terminais. Cancelamento é permitido antes de uma entrega confirmada.
- Um evento recebido antes de `created` fica persistido como `pending_dependency`. Ao receber `created`, reavaliar pendências por `occurred_at`, com desempate determinístico por `event_id`. Não descartar entregas sem valor conhecido.
- Eventos de progressão inferiores ou iguais ao status corrente são ignorados com motivo `stale_transition` ou `already_in_state`. Eventos posteriores ao cancelamento são ignorados com `order_cancelled`.
- Validar timestamps UTC; eventos anteriores à criação são inválidos. `occurred_at` não substitui um número de sequência autoritativo. Conflitos entre cancelamento e entrega recebidos fora de ordem após uma decisão terminal devem gerar alerta e reconciliação, sem reverter automaticamente um pagamento. Para garantir a ordem histórica verdadeira em todos os casos, seria necessário consultar o estado autoritativo do marketplace ou receber uma sequência/watermark confiável antes de liquidar.
- `created` exige loja e valor não negativo, representado em centavos inteiros. Não alterar o valor com outro `created` conflitante.
- Pagamento = 10% do valor do pedido, arredondado ao centavo mais próximo (half-up). Ex.: 15000 centavos -> 1500 centavos. Usar `intdiv($valueCents + 5, 10)` após validar limites de valor. Converter para float somente no adaptador legado do gateway.
- Entrega e pagamento são estados independentes: pedido entregue continua entregue mesmo quando pagamento falha.
- Um pagamento por pedido, persistente entre reinicializações e concorrência.

## 3. Arquitetura

Dois bounded contexts e dois serviços Laravel independentes, com bancos próprios (podem compartilhar uma instância MySQL local, mas não tabelas ou transações):

```mermaid
flowchart LR
    M[Marketplace] --> O[Order Service]
    CLI[CLI de importação JSON] --> O
    O --> OD[(Orders + Inbox + Outbox)]
    OD --> R[Outbox Relay]
    R --> Q[RabbitMQ durável]
    Q --> P[Payment Service]
    P --> PD[(Payments + Inbox)]
    P --> G[Payment Gateway]
    P --> L[Logs e métricas]
    O --> L
```

Order Service recebe webhooks/lotes e decide transições. Payment Service consome `OrderDelivered.v1`, cria uma obrigação financeira e executa pagamentos. RabbitMQ transporta mensagens pelo menos uma vez; nenhuma garantia de entrega exatamente uma vez deve ser presumida. Para um MVP, usar polling do outbox e publisher confirms. Redis é opcional para cache, nunca fonte de verdade financeira. Não usar transações distribuídas.

## 4. Organização de código

```text
services/
  order-service/
    app/Domain/Order/{Entities,Enums,ValueObjects,Events,Repositories,Exceptions}/
    app/Application/Order/{UseCases,DTOs,Ports}/
    app/Infrastructure/{Persistence,Messaging}/
    app/Presentation/{Http,Console}/
    tests/{Unit,Feature,Integration}/
  payment-service/
    app/Domain/Payment/{Entities,Enums,ValueObjects,Repositories,Policies}/
    app/Application/Payment/{UseCases,DTOs,Ports}/
    app/Infrastructure/{Persistence,Messaging,Gateways}/
    app/Presentation/Console/
    tests/{Unit,Feature,Integration}/
  contracts/order-delivered.v1.json
  fixtures/events.json
  compose.yaml
  README.md
```

Domain: PHP puro, sem Eloquent, Facades, Laravel Jobs ou chamadas HTTP. Application: casos de uso e portas; Infrastructure: Eloquent, RabbitMQ, gateway e transações; Presentation: Form Requests, Controllers e Artisan. Registrar bindings nos Service Providers. Usar `declare(strict_types=1)`, enums backed, DTOs readonly, tipos de retorno, injeção por construtor, PSR-12, Laravel Pint e PHPStan/Larastan. Evitar controllers gordos, interfaces artificiais, service locator, herança desnecessária e lógica de domínio em models Eloquent.

### Padrões de projeto

| Padrão | Aplicação |
|---|---|
| Aggregate Root | Order protege transições; DriverPayment protege estados financeiros |
| Value Object | Money, OrderId, EventId |
| State machine | Regras explícitas de transição usando enum e método de domínio; não exige classe por status |
| Repository | Contratos de persistência com adapters Eloquent |
| Strategy / Adapter | Gateway real e fake, política de retry substituível |
| Dependency Injection | Casos de uso dependem de portas |
| Transactional Inbox | Deduplicação persistente de eventos e mensagens |
| Transactional Outbox | Publicação confiável sem dual write |
| Domain Event | OrderDelivered com ID estável e valor congelado |

## 5. Banco relacional

Usar MySQL/InnoDB, migrations Laravel, timestamps UTC com microssegundos quando necessário. IDs externos com collation sensível a maiúsculas se o contrato exigir.

| Serviço / tabela | Campos principais | Restrições e índices |
|---|---|---|
| Order / order_keys | order_id | PK order_id; linha de coordenação mesmo antes de created |
| Order / orders | order_id, store, value_cents, status, created_occurred_at, last_occurred_at, version | PK order_id; índice status, updated_at |
| Order / inbound_events | event_id, order_id, type, occurred_at, payload, payload_hash, status, reason, attempts, processed_at | UNIQUE event_id; índice (order_id,status,occurred_at,event_id) |
| Order / event_receipts | id, event_id, result, reason, received_at, correlation_id | índice (event_id,received_at) |
| Order / outbox | message_id, order_id, type, payload, published_at, available_at, lease_until, attempts | PK message_id; UNIQUE (order_id,type) para OrderDelivered; índice (published_at,available_at) |
| Payment / inbox | message_id, payload_hash, received_at | PK message_id |
| Payment / payments | id, order_id, amount_cents, status, idempotency_key, attempts, next_attempt_at, lease_until, claim_token, provider_reference, last_error, paid_at | UNIQUE order_id; UNIQUE idempotency_key; índice (status,next_attempt_at); índice (status,lease_until) |
| Payment / payment_attempts | id, payment_id, attempt_number, outcome, error_code, started_at, finished_at | UNIQUE (payment_id,attempt_number); FK payment_id |

`event_receipts` registra cada chegada, inclusive duplicatas; `inbound_events` registra o evento canônico e seu estado final. Duplicata com mesmo ID e conteúdo diferente: erro `event_id_conflict`, alerta, preservação do original. Hash de representação JSON canônica, não da string bruta. Não apagar chaves financeiras de idempotência sem política de retenção segura.

## 6. Fluxo de processamento de pedidos

1. Validar schema; retornar erro individual para entrada inválida e não abortar o lote inteiro.
2. Abrir transação. Criar linha em `order_keys` com upsert atômico e obter `SELECT ... FOR UPDATE` nela. Todos os escritores do pedido seguem a mesma ordem de locks. Isso também resolve a corrida quando ainda não existe pedido.
3. Inserir evento na inbox com restrição UNIQUE; tratar violação de unicidade especificamente (não silenciar outros erros). Comparar hash em caso de repetição, registrar recebimento ignorado e não repetir efeitos.
4. Se não existir pedido e evento não for `created`, persistir pendência e confirmar a transação.
5. Aplicar regra do agregado. Na criação, reavaliar pendências persistidas. Registrar motivos, atualizar agregado e registrar `OrderDelivered.v1` no outbox na mesma transação da entrega.
6. Confirmar transação antes de responder sucesso. Em falhas transitórias de banco, retry limitado de transação; em falha definitiva, registrar erro e responder de modo que a origem possa reenviar. Não executar chamadas externas dentro dessa transação.

Exemplo conceitual de domínio:

```php
public function advance(OrderStatus $target): TransitionResult
{
    if ($this->status === $target) {
        return TransitionResult::ignored('already_in_state');
    }
    if ($this->status->isTerminal()) {
        return TransitionResult::ignored('terminal_state');
    }
    if ($target !== OrderStatus::Cancelled &&
        $target->rank() <= $this->status->rank()) {
        return TransitionResult::ignored('stale_transition');
    }
    $this->status = $target;
    return TransitionResult::applied();
}
```

O exemplo pressupõe validação temporal e de criação no caso de uso/agregado. Implementar eventos de domínio somente na primeira transição efetiva para delivered.

## 7. Pagamento: garantia e limitação fundamental

O contrato original é:

```php
interface PaymentGateway
{
    public function pay(string $orderId, float $amount): void;
}
```

**Esse contrato sozinho não garante pagamento exatamente uma vez.** Se o gateway efetivar o pagamento e a resposta se perder, o serviço não sabe se pode repetir. Locks, filas e índices únicos não resolvem essa janela de falha externa.

Manter o contrato original para o desafio, mas documentar que o gateway precisa deduplicar atomicamente por `orderId`, ou que um adaptador de produção deve transmitir uma chave estável de idempotência aceita pelo provedor e permitir consulta/reconciliação. Exemplo de porta interna:

```php
interface DriverPaymentGateway
{
    public function pay(PaymentRequest $request): PaymentResult;
}
```

A requisição contém `orderId`, `Money` e `idempotencyKey` (ex.: `driver-payment:PED-100:v1`). Repetir sempre a mesma chave e o mesmo valor. Não gerar uma chave por tentativa. Se o provedor não oferecer idempotência nem consulta conclusiva, resultados ambíguos ficam em `unknown`, exigindo reconciliação; não repetir cegamente. Nesse cenário não é possível prometer simultaneamente ausência de duplicidade e conclusão automática de todo pagamento.

### Fluxo financeiro

- Relay publica outbox em fila durável, mensagens persistentes, publisher confirms e roteamento confirmado; só marca publicado após confirmação. Crash após publicar pode gerar duplicatas, esperadas.
- Consumidor grava inbox e obrigação financeira em uma única transação local. ACK somente após commit. `UNIQUE(order_id)` impede segunda obrigação mesmo com message_id diferente. Divergência de valor é conflito, não atualização silenciosa.
- Worker reivindica pagamento elegível atomicamente em transação curta (`FOR UPDATE SKIP LOCKED` ou update condicional), gera claim_token, lease e registra tentativa. Commit antes da chamada HTTP.
- Chamar gateway fora da transação. Atualizar estado com condição sobre claim_token; worker antigo não pode sobrescrever resultado novo. Lease expirado deve ser tratado como resultado potencialmente ambíguo. Idempotência no provedor continua necessária mesmo com lease.
- Estados: `pending`, `processing`, `retry_scheduled`, `paid`, `unknown`, `failed_permanent`. `paid` é terminal. Agendador recupera pendências e leases expirados. Falhas permanentes e ambiguidades não resolvidas permanecem persistidas para ação operacional.

### Retry

Política inicial: até 8 tentativas automáticas (incluindo a inicial), backoff exponencial com jitter e teto de 15 minutos; base 5 segundos. Respeitar Retry-After quando aplicável. Timeout HTTP de conexão 3s, total 15s, lease inicial 60s (ajustar por métricas). Não usar sleep no worker para agendar novas tentativas.

| Resultado | Tratamento |
|---|---|
| Falha confirmada antes de efetivar | retry_scheduled |
| 429 / indisponibilidade | retry conforme contrato do provedor; se ambíguo, mesma chave idempotente ou reconciliação |
| Timeout / conexão perdida após envio | unknown ou retry seguro com chave idempotente |
| Erro permanente de validação | failed_permanent, alerta |
| Sucesso confirmado | paid, referência e timestamp |
| Tentativas esgotadas | preservar obrigação, alerta e reprocessamento controlado |

Fonte única da política financeira: tabela payments + scheduler. Retries de transporte não devem multiplicar tentativas HTTP inadvertidamente. DLQ para mensagens venenosas, com inspeção e replay controlado. Laravel Scheduler pode executar comando de recuperação periodicamente; não depender exclusivamente de um job em memória.

## 8. Testes obrigatórios (Pest PHP)

Adotar TDD para regras críticas: Red -> Green -> Refactor. Testes unitários devem executar sem banco, Laravel, RabbitMQ ou rede. Usar repositórios in-memory, gateway fake, relógio e gerador de jitter injetáveis. Não testar detalhes privados de implementação. Complementar com testes de integração reais para garantias de persistência e concorrência que mocks não demonstram.

### Matriz de testes unitários

| Unidade | Cenários obrigatórios |
|---|---|
| Order | criação válida; progressão natural; salto direto para delivered; status antigo ignorado; cancelamento antes da entrega; cancelamento após entrega ignorado/alertado; estado terminal; valor inválido |
| Money | cálculo de 10%; arredondamento; zero; rejeição de negativo e overflow |
| ProcessInboundEvent | duplicata com mesmo conteúdo; mesmo ID com conteúdo divergente; evento antes da criação; replay de pendências; entrega gera exatamente um evento de domínio; evento inválido; isolamento entre pedidos |
| DriverPayment | transições permitidas; paid terminal; mesma obrigação não recriada; divergência de valor; claim expirado |
| ExecutePayment | falha inicial e sucesso após retry; pagamento já pago não chama gateway; erro permanente; timeout ambíguo; chave estável; tentativa antiga não sobrescreve estado |
| RetryPolicy | backoff; teto; jitter determinístico; limite de tentativas; classificação de falhas; Retry-After |

Exemplos de testes de domínio (contratos ilustrativos a implementar):

```php
<?php

declare(strict_types=1);

use App\Domain\Order\Entities\Order;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\ValueObjects\Money;

it('permite entrega mesmo sem estados intermediários', function () {
    $order = Order::create('PED-300', 'Loja C', Money::fromCents(20000));

    expect($order->advance(OrderStatus::Delivered)->isApplied())->toBeTrue()
        ->and($order->status())->toBe(OrderStatus::Delivered)
        ->and($order->driverFee()->cents())->toBe(2000);
});

it('não retrocede após entrega', function () {
    $order = Order::create('PED-100', 'Loja A', Money::fromCents(15000));
    $order->advance(OrderStatus::Delivered);

    expect($order->advance(OrderStatus::Shipped)->isApplied())->toBeFalse()
        ->and($order->status())->toBe(OrderStatus::Delivered);
});

it('não entrega pedido cancelado', function () {
    $order = Order::create('PED-200', 'Loja B', Money::fromCents(8000));
    $order->advance(OrderStatus::Cancelled);

    expect($order->advance(OrderStatus::Delivered)->isApplied())->toBeFalse()
        ->and($order->status())->toBe(OrderStatus::Cancelled);
});

it('calcula comissão em centavos', function (int $value, int $expected) {
    expect(Money::fromCents($value)->tenPercent()->cents())->toBe($expected);
})->with([[15000, 1500], [20000, 2000], [105, 11], [0, 0]]);
```

### Testes de integração e feature

- MySQL real: dois workers processando o mesmo evento simultaneamente; eventos distintos para o mesmo pedido; criação concorrente da linha de coordenação; rollback de pedido e outbox; unicidade de pagamento.
- RabbitMQ real: redelivery, crash antes do ACK, publicação duplicada após crash do relay; mensagem inválida na DLQ.
- Gateway fake persistente (ou serviço HTTP simulado): falha antes de cobrar na primeira tentativa, sucesso na segunda; cenário separado em que cobra e perde resposta, deduplicando por chave estável. Registrar tentativas e efeitos efetivos separadamente. O fake in-memory é suficiente apenas para testes unitários, não para provar idempotência entre processos.
- Crash depois de pagar e antes de salvar paid; recuperação de lease; reinício dos containers; replay do lote inteiro; pagamento pendente após limite de tentativas.
- E2E: importar fixture, executar relay/consumidor/retry com relógio controlado e verificar resultados finais e histórico.

Comandos por serviço: `php artisan test --testsuite=Unit`, `php artisan test`, `vendor/bin/pint --test`, `vendor/bin/phpstan analyse`. Configurar CI para falhar com testes, lint ou análise estática inválidos. Meta sugerida: cobertura de 90% do domínio e políticas de retry, sem substituir cenários críticos por métricas de cobertura.

## 9. Fixture e resultado esperado

Salvar em `fixtures/events.json`:

```json
[
  {"event_id":"evt-001","order_id":"PED-100","type":"created","occurred_at":"2026-11-26T09:00:00Z","payload":{"store":"Loja A","value":150.00}},
  {"event_id":"evt-002","order_id":"PED-100","type":"ready_to_ship","occurred_at":"2026-11-26T09:10:00Z","payload":{}},
  {"event_id":"evt-004","order_id":"PED-100","type":"delivered","occurred_at":"2026-11-26T11:00:00Z","payload":{}},
  {"event_id":"evt-003","order_id":"PED-100","type":"shipped","occurred_at":"2026-11-26T09:30:00Z","payload":{}},
  {"event_id":"evt-004","order_id":"PED-100","type":"delivered","occurred_at":"2026-11-26T11:00:00Z","payload":{}},
  {"event_id":"evt-010","order_id":"PED-200","type":"created","occurred_at":"2026-11-26T10:00:00Z","payload":{"store":"Loja B","value":80.00}},
  {"event_id":"evt-011","order_id":"PED-200","type":"cancelled","occurred_at":"2026-11-26T10:05:00Z","payload":{}},
  {"event_id":"evt-012","order_id":"PED-200","type":"shipped","occurred_at":"2026-11-26T10:20:00Z","payload":{}},
  {"event_id":"evt-020","order_id":"PED-300","type":"delivered","occurred_at":"2026-11-26T12:00:00Z","payload":{}},
  {"event_id":"evt-021","order_id":"PED-300","type":"created","occurred_at":"2026-11-26T08:00:00Z","payload":{"store":"Loja C","value":200.00}}
]
```

| Chegada | Resultado |
|---|---|
| evt-001 | applied |
| evt-002 | applied |
| evt-004 | applied, obrigação emitida |
| evt-003 | ignored: stale_transition |
| evt-004 repetido | ignored: duplicate_event |
| evt-010 | applied |
| evt-011 | applied |
| evt-012 | ignored: order_cancelled |
| evt-020 | pending_dependency, depois applied |
| evt-021 | applied, dispara replay de evt-020 |

| Pedido | Status final | Pagamento confirmado após retry |
|---|---|---|
| PED-100 | delivered | R$ 15,00, uma vez |
| PED-200 | cancelled | nenhum |
| PED-300 | delivered | R$ 20,00, uma vez |

Total R$ 35,00; quatro chamadas ao gateway no cenário simples (duas falhas antes da efetivação e dois sucessos), dois efeitos financeiros. Reimportar o lote após conclusão não gera novos pagamentos. Pendências sem criação permanecem auditáveis e devem gerar alerta por idade.

## 10. Contrato e operação

Implementar `POST /api/webhooks/marketplace` e comando `orders:process {file}`. Validar assinatura do webhook em produção conforme contrato do marketplace; evitar exposição de payloads sensíveis. O CLI preserva ordem de chegada e imprime resultados individuais e resumo. Oferecer comando `orders:report` para consulta do estado atual e histórico, `outbox:relay`, `payments:work`, `payments:retry-due` e `payments:reconcile {orderId}`. Documentar flags, códigos de saída e ambiente. Resultado pendente deve ser explícito, não apresentado como pagamento confirmado.

Evento interno versionado: `message_id`, `type=OrderDelivered.v1`, `order_id`, `amount_cents` (comissão), `currency=BRL`, `occurred_at`, `correlation_id`. Schema validado no consumidor. Não incluir dados desnecessários. Não confiar em valores monetários de eventos de status posteriores.

## 11. Escalabilidade, observabilidade e entrevista

2 milhões de eventos/dia equivalem a aproximadamente 23,1 eventos/s em média. Dimensionar por pico, tamanho das mensagens, latência do gateway e SLO, não só pela média. Simular picos de 10x e 50x como hipóteses de carga. Primeiro gargalo provável depende de medição: latência/rate limit do gateway, contenção por pedido ou escrita de inbox/auditoria/outbox. Escalar consumidores horizontalmente, limitar concorrência de pagamentos ao provedor, usar prefetch e backpressure, lotes de publicação, índices seletivos e retenção de históricos. Particionar por order_id se necessário; serializar por pedido sem bloquear pedidos independentes. Não particionar tabelas com UNIQUE global sem preservar a garantia de unicidade.

Logs JSON: event_id, order_id, message_id, correlation_id, payment_id, attempt, reason, duration. Métricas: eventos aplicados/ignorados/pendentes, idade do outbox, filas/DLQ, latência do gateway, pagamentos pendentes/unknown, retries e divergências. Usar OpenTelemetry/Prometheus/Grafana opcionalmente. Não usar IDs de pedido como labels de métricas de alta cardinalidade.

Investigação de reclamação: localizar pedido, conferir histórico e valor congelado, verificar outbox, inbox financeira, estado da obrigação e tentativas, consultar referência/chave no provedor, reconciliar antes de reprocessar. Nunca recriar pagamento manualmente sem deduplicação e autorização auditada.

## 12. Roteiro de implementação e critérios de aceite

- [ ] Criar Docker Compose com dois serviços Laravel, bancos isolados e RabbitMQ; health checks e `.env.example`, sem segredos reais.
- [ ] Criar testes unitários primeiro para Order, Money, Payment e RetryPolicy.
- [ ] Implementar entidades, enums, portas, DTOs e casos de uso.
- [ ] Criar migrations, adapters Eloquent e transações com locks e índices.
- [ ] Implementar importador, webhook, inbox, replay de pendências e outbox.
- [ ] Implementar relay e consumidor com confirms/ACK após persistência.
- [ ] Implementar gateway fake, scheduler, retry, recuperação de lease e reconciliação.
- [ ] Executar testes unitários, integração, concorrência e E2E; repetir fixture sem reset do banco.
- [ ] Documentar execução local desde ambiente limpo, comandos, diagrama, decisões e limitações no README.
- [ ] Demonstrar resultados esperados e trilha de auditoria; não declarar testes aprovados sem executá-los.

Entregar código funcional, não apenas stubs. Para o desafio, evitar Kubernetes, Kafka, event sourcing completo ou CQRS sem justificativa; RabbitMQ e MySQL são suficientes como ponto de partida. Se o prazo exigir reduzir infraestrutura, preservar os bounded contexts em um monólito modular com outbox e worker, documentando a diferença em relação aos dois microsserviços propostos.
