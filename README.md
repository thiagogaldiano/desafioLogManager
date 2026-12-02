# Processador de entregas e pagamentos

Desafio técnico com dois serviços Laravel 11 em PHP 8.3, um painel Vue 3, MySQL/InnoDB, RabbitMQ e Redis. O Order Service registra e ordena as transições dos pedidos. O Payment Service cria uma obrigação por pedido entregue e registra cada tentativa de pagamento. A comissão em BRL é de 10%, arredondada ao centavo mais próximo.

```mermaid
flowchart LR
    Painel[Painel Vue] --> Sessao[Login e API Laravel]
    Sessao --> Orders
    Sessao --> Redis[(Redis)]
    API --> Redis
    Sessao --> API[API interna do Payment Service]
    API --> DB2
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

## Estrutura

```text
frontend/
  src/
    domain/           Status, centavos e serialização de eventos
    application/      Estado das consultas, filtros e detalhes
    infrastructure/   Adaptador HTTP para as APIs Laravel
    presentation/     Telas e componentes Vue
  test/
services/
  order-service/     Pedidos, sessão dos operadores e entrega do painel Vue
  payment-service/   Pagamentos, tentativas e API interna de reconciliação
contracts/           Contrato versionado de entrega
docs/                Referência dos endpoints, diagramas do banco e capturas do painel
fixtures/            Lote usado na demonstração
docker/              Imagens e inicialização do MySQL
scripts/             Aceite e teste de carga
compose.yaml
README.md
```

O projeto usa DDD pragmático. Os serviços Laravel mantêm seus contextos de pedidos e pagamentos em bancos separados, com as regras de negócio no backend. O painel usa a sessão Laravel do Order Service. As consultas e ações de pagamento passam pela API interna do Payment Service, que permanece na rede do Compose. O adaptador HTTP esconde os detalhes do transporte. A criação de pedidos e as mudanças de status reutilizam o processador de pedidos. A reconciliação é o mesmo caso de uso na interface web e no Artisan.

## Tutorial com Docker Compose

Use Docker Engine e Docker Compose V2. Abra um terminal na raiz do repositório.

### 1. Gerar o ambiente

```bash
test -f .env || cp .env.example .env
docker compose build order payment gateway
docker compose run --rm --no-deps order php artisan key:generate --show
openssl rand -hex 32
```

Copie a saída do Artisan para `APP_KEY` e a saída do OpenSSL para `OPS_INTERNAL_TOKEN` no `.env`. Para a demonstração, use `APP_ENV=local` e `OPS_DEMO_USER=true` antes de rodar as migrations. Preserve as chaves ao reiniciar. O Node é usado na construção dos arquivos Vue. O Laravel serve o painel.

### 2. Subir os serviços

```bash
docker compose --profile demo up -d
docker compose ps --all
```

As migrations concluem antes da subida das APIs e dos workers. `Exited (0)` em `order-migrate` ou `payment-migrate` indica que o comando terminou com sucesso.

### 3. Entrar no painel

Abra [http://127.0.0.1:8088/](http://127.0.0.1:8088/) no navegador. Se mudar `APP_PORT`, use a porta configurada.

| Acesso de demonstração | Valor |
| --- | --- |
| Usuário | `operador` |
| Senha | `RotaDemo#2026` |

A migration `2026_11_26_000001_create_operator_sessions` cria a conta com senha em hash quando `APP_ENV=local` e `OPS_DEMO_USER=true` na primeira execução. As credenciais são públicas para facilitar o teste local. Se a migration já rodou sem a conta, ou se quiser redefinir a senha, execute `docker compose exec order php artisan ops:user operador` e informe a senha quando solicitado. O comando encerra as sessões anteriores desse operador. Use `OPS_DEMO_USER=false` para instalações fora da demonstração.

### 4. Carregar pedidos de teste

```bash
docker compose exec order php artisan orders:process /fixtures/events.json
docker compose exec order php artisan orders:report
docker compose exec payment php artisan payments:metrics
docker compose exec gateway php -r 'echo file_get_contents("http://127.0.0.1:8080/stats"), PHP_EOL;'
```

Use **Lojas → Cadastrar loja** para adicionar uma loja ao catálogo. Na aba **Pedidos**, use **Criar pedido**, selecione uma loja cadastrada e informe o valor. O Laravel gera o UUID e registra o horário da criação. Nos detalhes, a loja vinculada aparece para consulta. Em um pedido em andamento, **Alterar status** registra o avanço ou cancelamento e o horário aparece no histórico.

Na aba **Pagamentos**, consulte o valor, as tentativas e a referência do provedor. O botão **Reconciliar** aparece em pagamentos ambíguos ou com falha definitiva. Uma tentativa adicional exige confirmação de ausência pelo provedor e suporte a idempotência.

O simulador começa em `fail_first`. Aguarde o scheduler e use **Atualizar** para conferir os dois pagamentos da fixture. `docker compose --profile demo down` encerra os serviços e preserva os volumes.

### Cache do painel e limite de login

O Docker Compose inicia o Redis na rede interna. Para atualizar uma instalação existente, reconstrua as imagens com `docker compose build order payment` e execute novamente `docker compose --profile demo up -d`.

| Uso | Comportamento |
| --- | --- |
| Catálogo de lojas | Cache de 60 segundos para a tela de lojas e o seletor na criação de pedidos. Um novo cadastro, inclusive via webhook ou importação, invalida o catálogo após o commit no MySQL. |
| Totais globais do painel | Cache de 10 segundos para contagens por status e total de pagamentos confirmados. Listas paginadas, detalhes e históricos consultam o MySQL a cada requisição. |
| Login de operadores | Todos os processos da API compartilham os contadores. Cinco falhas por usuário e IP bloqueiam novas tentativas por até um minuto. A rota também limita a 30 requisições por minuto por IP para visitantes. |

Com o Redis indisponível, as consultas do painel recorrem ao MySQL e novas tentativas de login recebem HTTP 503. Reiniciar o Redis local limpa seu cache e seus contadores. MySQL continua sendo a fonte de verdade dos pedidos, pagamentos e chaves de idempotência.

## Telas do painel

Capturas feitas no Chromium com o painel em execução no Docker Compose. As telas usam dados de demonstração.

### Login

![Tela de login do painel Rota com campos de usuário e senha](docs/screenshots/01-login.png)

### Lojas

![Catálogo de lojas com busca por nome e ação Cadastrar loja](docs/screenshots/09-lojas.png)

### Cadastro de loja

![Formulário de cadastro com o nome da loja](docs/screenshots/10-cadastrar-loja.png)

### Pedidos

![Lista de pedidos do ambiente de demonstração com o botão Criar pedido](docs/screenshots/02-pedidos.png)

### Detalhes do pedido

![Detalhes do pedido com a loja vinculada, UUID, data de criação e histórico de status](docs/screenshots/03-detalhe-pedido.png)

### Criar pedido

![Formulário Criar pedido com seletor de loja cadastrada e campo de valor](docs/screenshots/04-criar-pedido.png)

### Alterar status

![Formulário Alterar status com o UUID do pedido, o status atual e a seleção do próximo status](docs/screenshots/08-alterar-status.png)

### Pagamentos

![Lista com os dois pagamentos da fixture e o total confirmado de R$ 35,00](docs/screenshots/05-pagamentos.png)

### Detalhes do pagamento

![Comissão do PED-100, referência do provedor e histórico das duas tentativas](docs/screenshots/06-detalhe-pagamento.png)

### Reconciliação

![Detalhe de um pagamento com resposta perdida e ação de reconciliação](docs/screenshots/07-reconciliacao.png)

## Validação do cenário

O teste ponta a ponta processou os 10 eventos de [`fixtures/events.json`](fixtures/events.json) em um ambiente limpo com Docker Compose, MySQL, RabbitMQ e Redis.

| Pedido | Status final | Pagamento ao motorista |
| --- | --- | --- |
| `PED-100` | `delivered` | R$ 15,00, uma vez |
| `PED-200` | `cancelled` | Nenhum |
| `PED-300` | `delivered` | R$ 20,00, uma vez |

O gateway simulado recusou a primeira tentativa de cada pagamento antes de efetivá-lo. O serviço agendou novas tentativas e a segunda tentativa de cada uma foi confirmada. Foram **quatro chamadas e dois efeitos financeiros**, somando **R$ 35,00**. Depois de recriar MySQL, RabbitMQ, Redis e o gateway, preservando os volumes persistentes, o reenvio do lote registrou 10 duplicatas. A auditoria manteve os 20 recebimentos e o outbox registrou duas entregas publicadas. O gateway manteve o resultado `{"calls":4,"effects":2,"total_cents":3500}`.

| Evento | Resultado observado |
| --- | --- |
| `evt-003` | `shipped` chegou após `delivered` e foi ignorado com `stale_transition`. |
| `evt-004` repetido | Ignorado com `duplicate_event`. |
| `evt-012` | `shipped` chegou após o cancelamento e foi ignorado com `order_cancelled`. |
| `evt-020` | A entrega de `PED-300` chegou antes da criação e ficou em `pending_dependency`. Após `evt-021`, foi reaplicada com o valor registrado na criação. |

Persistir a entrega pendente permite registrá-la assim que houver dados para validar a transição e calcular a comissão. As pendências são reaplicadas por `occurred_at`, com desempate por `event_id`. Em um teste complementar, `ready_to_ship` recebido depois de `shipped` manteve o pedido em `shipped`. Um valor negativo foi rejeitado com `invalid_value`, e o evento válido seguinte foi aplicado.

O teste confirma a unicidade da obrigação no banco e do efeito no gateway simulado. No provedor real, a garantia contra duplicidade após uma resposta perdida depende de deduplicação atômica por pedido ou por chave idempotente. Sem essa garantia, o pagamento ambíguo permanece em `unknown` para reconciliação. Falhas recuperáveis ficam agendadas, e o esgotamento das tentativas preserva a obrigação e seu histórico.

## Entrada e comandos

A [referência dos endpoints](docs/endpoints.md) documenta o webhook, a sessão do operador, a API do painel e a API interna de pagamentos, com exemplos de uso e respostas HTTP.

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
docker compose run --rm --no-deps frontend-tools npm test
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
export APP_KEY="$(docker compose run --rm --no-deps order php artisan key:generate --show)"
docker compose up -d --wait mysql redis rabbitmq gateway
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

## Perguntas da conversa final

### 1. O que mudaria com 2 milhões de eventos por dia?

Dois milhões de eventos por dia equivalem a **23,1 eventos por segundo em média**. O dimensionamento considera os picos de chegada, a proporção de pedidos entregues e o limite de chamadas do gateway. Os alvos de 231 e 1.157 eventos/s representam hipóteses de pico de aproximadamente 10 e 50 vezes a média.

```bash
docker compose run --rm --no-deps -v "$PWD/scripts:/bench:ro" order \
  php /bench/load.php http://order:8080/api/webhooks/marketplace 231 3 64
docker compose run --rm --no-deps -v "$PWD/scripts:/bench:ro" order \
  php /bench/load.php http://order:8080/api/webhooks/marketplace 1157 3 64
```

Em uma execução local de 3 segundos por alvo e 64 requisições em voo, todas as requisições retornaram HTTP 200.

| Alvo (eventos/s) | Requisições | Vazão de conclusão (eventos/s) | p95 (com espera no cliente) |
| --- | ---: | ---: | ---: |
| 231 | 693 | 229,0 | 78,2 ms |
| 1.157 | 3.471 | 237,9 | 11,0 s |

O primeiro limite observado foi na ingestão. No segundo pico, a vazão ficou perto de 238 eventos/s, houve acúmulo de espera no cliente e o lote levou 14,6 segundos para concluir. O teste enviou apenas criações independentes. Para identificar qual componente saturou e medir a capacidade de pagamento, eu incluiria entregas e acompanharia tempo das transações, espera por locks no MySQL, idade do outbox, backlog no RabbitMQ e latência do gateway. Escalaria API, relay ou consumidores conforme o gargalo medido e limitaria a concorrência de pagamentos à capacidade do provedor.

### 2. O que pode dar errado com vários processos?

Dois processos podem tentar aplicar o mesmo evento, avançar o mesmo pedido ou iniciar o mesmo pagamento. A linha em `order_keys` serializa as transições por pedido, inclusive antes de existir uma linha em `orders`. Restrições únicas no banco protegem o ID do evento, o ID da mensagem e a obrigação por pedido.

A transição para entregue e a gravação no outbox usam a mesma transação. Se o relay cair após publicar, a mensagem pode chegar de novo. O consumidor deduplica pela inbox e confirma o recebimento após o commit. No pagamento, cada reivindicação tem um token e um lease. A chamada ao gateway ocorre fora da transação. Um worker cuja reivindicação expirou fica impedido de sobrescrever o resultado, e o retry seguro usa a mesma chave de idempotência e o mesmo valor.

### 3. Como persistir os dados em um banco relacional?

Cada serviço usa seu próprio banco MySQL/InnoDB. Os valores monetários são registrados em centavos inteiros.

Os [diagramas entidade-relacionamento](docs/der.md) mostram as colunas, as chaves, a cardinalidade dos relacionamentos e os índices de cada microserviço.

| Serviço | Tabelas e índices principais |
| --- | --- |
| Pedidos | `stores` tem chave `id` e nome único. Cada `orders.store_id` é obrigatório e referencia `stores.id`. `order_keys` e `orders` têm chave por `order_id`. `inbound_events` tem `event_id` único e índice `(order_id, status, occurred_at, event_id)` para recuperar pendências. `event_receipts` tem índice `(event_id, received_at)` para auditar cada chegada. O `outbox` tem `message_id` único, restrição única por `(order_id, type)` e índice `(published_at, available_at)` para o relay. |
| Pagamentos | A `inbox` tem `message_id` único. `payments` tem `order_id` e `idempotency_key` únicos, além dos índices `(status, next_attempt_at)` e `(status, lease_until)` para localizar retries e leases vencidos. `payment_attempts` tem `(payment_id, attempt_number)` único. `payment_reconciliations` guarda o resultado e o operador de cada verificação registrada. |

A migration popula o catálogo com as lojas dos pedidos já existentes. Em novas criações pelo webhook ou importador, o nome informado pelo marketplace é associado a uma loja do catálogo, criada quando necessário. O painel usa o ID de uma loja cadastrada.

### 4. Como investigar um pagamento que o motorista diz não ter recebido?

1. Consultar `orders:report {orderId}` para conferir se a entrega foi aplicada, qual valor foi registrado e se a mensagem saiu do outbox.
2. Localizar o `message_id` na inbox de pagamentos. Consultar a obrigação para verificar estado, valor, tentativas e a próxima execução agendada. Usar o `correlation_id` para localizar os logs relacionados.
3. Consultar o provedor pela referência ou chave de idempotência. Em caso de `unknown`, usar `payments:reconcile {orderId} --actor=<identidade>` para registrar o resultado antes de autorizar uma nova tentativa.

### 5. Como testar antes de colocar em produção?

- **Testes unitários** cobrem transições, eventos fora de ordem, arredondamento, classificação de falhas e a política de retry.
- **Testes de integração** usam MySQL e RabbitMQ reais para verificar concorrência, rollback de pedido e outbox, reentrega de mensagens e envio de mensagens inválidas à fila de descarte.
- **Testes ponta a ponta** simulam falha antes de pagar, perda de resposta após o pagamento, reinício e replay. O teste confere separadamente o número de chamadas, o número de efeitos financeiros e o total pago.
- **Pré-produção** inclui validar assinatura do webhook, idempotência e consulta no ambiente de testes do provedor. O teste de carga deve misturar transições, duplicatas e concentração de eventos no mesmo pedido, além de medir quanto tempo as filas levam para escoar após um pico ou uma indisponibilidade.
