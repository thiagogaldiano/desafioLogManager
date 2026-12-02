# Endpoints dos microserviços

A estrutura dos dois bancos e seus relacionamentos está nos [diagramas entidade-relacionamento](der.md).

| Serviço | Endereço no Docker Compose | Acesso |
| --- | --- | --- |
| Order Service | `http://127.0.0.1:8088` | Porta local do painel, API de operações e webhook. Use `APP_PORT` se tiver alterado a porta. |
| Payment Service | `http://payment-api:8080` | Rede interna do Compose. O painel acessa seus dados por meio do Order Service. |

Os exemplos de API usam `Accept: application/json`. Envie `Content-Type: application/json` nos POSTs. Nas consultas, `value_cents`, `amount_cents` e `paidCents` são strings com valores inteiros em centavos de BRL. Datas retornadas pelo banco usam UTC. No webhook, `payload.value` é um número decimal em reais.

## Order Service

### Painel e saúde

| Método e caminho | Resposta |
| --- | --- |
| `GET /` | Interface Vue. A sessão permite carregar os dados operacionais. |
| `GET /up` | HTTP 200 quando o Laravel está ativo. |

### Webhook do marketplace

`POST /api/webhooks/marketplace` recebe um evento ou um array de eventos. Quando `MARKETPLACE_WEBHOOK_SECRET` está configurado, envie `X-Marketplace-Signature: sha256=<HMAC-SHA256 do corpo bruto>`. Fora dos ambientes `local` e `testing`, a falta do segredo bloqueia o webhook. O cabeçalho opcional `X-Correlation-Id` acompanha os logs e retorna na resposta de processamento. O serviço gera um identificador quando o cabeçalho está ausente ou é inválido.

Os IDs aceitam até 128 caracteres ASCII entre letras, números, ponto, sublinhado, dois-pontos e hífen. `occurred_at` precisa estar em UTC. `created` exige `payload.store` e `payload.value` com até duas casas decimais. Os demais tipos usam o valor persistido no pedido.

Em um ambiente local sem segredo configurado, envie o evento abaixo.

```bash
curl -fsS http://127.0.0.1:8088/api/webhooks/marketplace \
  -H 'Content-Type: application/json' \
  --data-binary '{"event_id":"evt-api-01","order_id":"PED-API","type":"created","occurred_at":"2026-11-26T09:00:00Z","payload":{"store":"Loja API","value":150.00}}'
```

```json
{
  "results": [{"event_id": "evt-api-01", "status": "applied", "reason": null}],
  "summary": {"applied": 1}
}
```

| HTTP | Condição |
| --- | --- |
| 200 | Evento aplicado ou ignorado. Para um lote, consulte o resultado de cada item. |
| 202 | Evento único aguardando a criação do pedido. |
| 400 | JSON malformado. |
| 401 | Assinatura inválida. |
| 409 | Evento único com ID já registrado para conteúdo diferente. |
| 422 | Outras rejeições de um evento único. |
| 503 | Assinatura sem configuração obrigatória ou falha de processamento. O cliente pode retransmitir o mesmo lote em caso de falha transitória. |

Os itens têm `event_id`, `status` e `reason`. Os estados de processamento são `applied`, `ignored`, `rejected`, `pending_dependency` e `error`. Um reenvio idêntico é ignorado com `duplicate_event`. Uma entrega aplicada gera uma mensagem RabbitMQ [`OrderDelivered.v1`](../contracts/order-delivered.v1.json).

### Sessão do operador

As rotas abaixo usam a sessão Laravel por cookie. Envie `X-CSRF-TOKEN` em operações POST. Leia o token em `GET /api/operations/session` e atualize-o após o login e o logout.

| Método e caminho | Corpo | Resposta |
| --- | --- | --- |
| `GET /api/operations/session` | — | HTTP 200 com `user` e `csrfToken`. `user` é `null` para visitantes. |
| `POST /api/operations/login` | `{"username":"operador","password":"<senha>"}` | HTTP 200 com `user.username` e novo token CSRF. HTTP 422 para credenciais ou campos inválidos e 429 após o limite de tentativas. Se o Redis estiver indisponível, retorna 503. |
| `POST /api/operations/logout` | `{}` | HTTP 200 com `user` igual a `null` e novo token CSRF. Invalida a sessão anterior. |

Rotas protegidas retornam HTTP 401 sem sessão quando a requisição pede JSON. Um POST com token CSRF ausente ou inválido retorna HTTP 419.

### Operações de lojas

| Método e caminho | Entrada | Resposta |
| --- | --- | --- |
| `GET /api/operations/stores` | — | HTTP 200 com `items` ordenados por nome. Cada item tem `id`, `name` e `created_at`. |
| `POST /api/operations/stores` | `{"name":"Loja Norte"}` | HTTP 201 com `id` e `name`, 409 se o nome já existir ou 422 para nome inválido. |

O identificador da loja é retornado como string. Use esse valor em `store_id` ao criar um pedido pelo painel. A lista fica em cache por até 60 segundos e é invalidada quando uma nova loja é cadastrada.

### Operações de pedidos

| Método e caminho | Entrada | Resposta |
| --- | --- | --- |
| `GET /api/operations/orders` | `q` para buscar por ID ou loja, `status` e `page` opcionais | HTTP 200 com `items`, `page`, `lastPage`, `total` e `counts`. |
| `POST /api/operations/orders` | `{"store_id":"1","value":"120.00"}` | HTTP 201 com o UUID e a data de criação gerados no servidor. HTTP 422 se a loja não estiver cadastrada. |
| `GET /api/operations/orders/{orderId}` | ID do pedido | HTTP 200 com `order` incluindo `store_id` e `store` (nome), os últimos 50 eventos em `history` e até 25 reenvios ou conflitos em `receipts`. HTTP 404 se não existir. |
| `POST /api/operations/orders/{orderId}/status` | `{"status":"ready_to_ship"}` | HTTP 200 com o resultado e a data e hora registradas no servidor. HTTP 404 se o pedido não existir. |
| `POST /api/operations/orders/events` | Um objeto de evento completo no formato do webhook | HTTP 200 com `results` e `summary`, inclusive para um evento rejeitado pelas regras de negócio. HTTP 400 para JSON malformado, 422 se a entrada não for um objeto, ou 503 em falha de processamento. |

As ações **Criar pedido** e **Alterar status** enviam `Idempotency-Key` com um UUID por ação. Repita a mesma chave e os mesmos dados se precisar reenviar a solicitação. O serviço devolve o resultado original, incluindo `order_id`, `occurred_at` em UTC, `status` de processamento e `reason`. Reutilizar a chave para dados diferentes retorna HTTP 409. Um UUID inválido, um status inválido ou uma tentativa de enviar `occurred_at` retorna HTTP 422. Na criação, o valor em reais é enviado como string decimal e o `order_id` é reservado ao servidor.

O vínculo é definido na criação. Tentar enviar `store_id` ou `store` na alteração de status retorna HTTP 422. Na ingestão pelo webhook ou importador, `payload.store` identifica a loja por nome e pode cadastrar uma nova loja automaticamente.

Os estados dos pedidos aceitos no filtro são `created`, `ready_to_ship`, `shipped`, `delivered` e `cancelled`. As listas retornam 12 itens por página. `total` respeita os filtros. `counts` agrega todos os registros por estado e fica em cache por até 10 segundos.

### Operações de pagamentos pelo painel

| Método e caminho | Entrada | Resposta |
| --- | --- | --- |
| `GET /api/operations/payments` | `q` para buscar pelo ID do pedido, `status` e `page` opcionais | HTTP 200 com a página de pagamentos, contagens globais e `paidCents`. |
| `GET /api/operations/payments/{orderId}` | ID do pedido | HTTP 200 com `payment`, `attempts` e `reconciliations`, ou HTTP 404. |
| `POST /api/operations/payments/{orderId}/reconcile` | `{"retry":false}` | Retorna `result` com o desfecho. O Order Service usa o usuário autenticado como operador da reconciliação. |

Essas rotas podem retornar HTTP 503 se o Payment Service estiver indisponível ou sem configuração válida de comunicação entre serviços. Os formatos de consulta e a interpretação da resposta de reconciliação estão na seção do Payment Service.

### Exemplo de login, consulta e saída

O exemplo usa `curl` e `jq`. Use as credenciais da seção [Entrar no painel](../README.md#3-entrar-no-painel) para o ambiente de demonstração.

```bash
(
set -euo pipefail
api=http://127.0.0.1:8088/api/operations
tmp=$(mktemp -d)
tmp_cookies="$tmp/cookies"
trap 'rm -f "$tmp_cookies"; rmdir "$tmp"' EXIT
read -r -s -p 'Senha do operador: ' ops_password
printf '\n'

csrf=$(curl -fsS -c "$tmp_cookies" -H 'Accept: application/json' "$api/session" | jq -er '.csrfToken')
login=$(jq -nc --arg username operador --arg password "$ops_password" '{username: $username, password: $password}' |
  curl -fsS -b "$tmp_cookies" -c "$tmp_cookies" -H 'Accept: application/json' \
    -H 'Content-Type: application/json' -H "X-CSRF-TOKEN: $csrf" --data-binary @- "$api/login")
unset ops_password
csrf=$(printf '%s' "$login" | jq -er '.csrfToken')

curl -fsS -b "$tmp_cookies" -H 'Accept: application/json' "$api/orders?status=delivered&page=1"
curl -fsS -b "$tmp_cookies" -H 'Accept: application/json' "$api/payments/PED-100"
curl -fsS -b "$tmp_cookies" -H 'Accept: application/json' \
  -H 'Content-Type: application/json' -H "X-CSRF-TOKEN: $csrf" --data '{}' "$api/logout"
)
```

## Payment Service

`GET /up` responde HTTP 200 quando o Laravel está ativo. Os endpoints operacionais usam `Authorization: Bearer <OPS_INTERNAL_TOKEN>`. O token tem pelo menos 32 caracteres e precisa ser o mesmo nos dois serviços. Token ausente, inválido ou sem configuração retorna HTTP 403.

| Método e caminho interno | Entrada | Resposta |
| --- | --- | --- |
| `GET /internal/operations/payments` | `q`, `status` e `page` opcionais | HTTP 200 com `items`, `page`, `lastPage`, `total`, `counts` e `paidCents`. |
| `GET /internal/operations/payments/{orderId}` | ID do pedido | HTTP 200 com `payment`, até 50 tentativas em `attempts` e até 25 reconciliações em `reconciliations`. HTTP 404 se não existir. |
| `POST /internal/operations/payments/{orderId}/reconcile` | `{"actor":"operador","retry":false}` | HTTP 200 com `result` para os desfechos da consulta. HTTP 404 se o pagamento não existir ou 422 para entrada inválida ou retry incompatível com a configuração. |

Os estados de pagamento aceitos no filtro são `pending`, `processing`, `retry_scheduled`, `paid`, `unknown` e `failed_permanent`. Cada página tem 12 itens. `counts` agrega todos os estados e `paidCents` soma apenas pagamentos confirmados, independentemente dos filtros. Esses totais ficam em cache por até 10 segundos. Ambos os serviços retornam HTTP 422 para parâmetros de filtro inválidos.

`retry: false` consulta a situação do pagamento. Com `retry: true`, uma única tentativa adicional pode ser agendada se o provedor confirmar a ausência do pagamento e oferecer idempotência. A reconciliação operacional é usada em pagamentos `unknown` ou `failed_permanent`. Um pagamento já confirmado retorna `paid`. Confira o desfecho em `result`, pois HTTP 200 também pode trazer `not_found`, `lookup_unavailable`, `lookup_unconfirmed` ou `state_changed`.

Com a fixture concluída, a lista de pagamentos retorna dados como os do exemplo abaixo.

```json
{
  "items": [
    {"order_id":"PED-100","status":"paid","amount_cents":"1500","attempts":2,"updated_at":"2026-11-26 12:01:00.000000"},
    {"order_id":"PED-300","status":"paid","amount_cents":"2000","attempts":2,"updated_at":"2026-11-26 12:01:00.000000"}
  ],
  "page": 1,
  "lastPage": 1,
  "total": 2,
  "counts": {"paid": 2},
  "paidCents": "3500"
}
```
