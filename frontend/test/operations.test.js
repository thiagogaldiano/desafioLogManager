import { test } from 'node:test'
import assert from 'node:assert/strict'
import { availableOrderStatuses, formatMoney, serializeEvent } from '../src/domain/operations.js'

test('exibe centavos inteiros sem perda de precisão', () => {
  const normalized = formatMoney('922337203685477580').replace(/\s/gu, ' ')
  assert.equal(normalized, 'R$ 9.223.372.036.854.775,80')
})

test('envia um valor decimal sem passar pelo Number do navegador', () => {
  const payload = serializeEvent({
    eventId: 'event-1', orderId: 'PED-1', type: 'created', occurredAt: '2026-11-26T09:00:00Z',
    store: 'Loja "A"', value: '92233720368547758,02',
  })
  assert.match(payload, /"value":92233720368547758\.02/)
  assert.equal(JSON.parse(payload).payload.store, 'Loja "A"')
})

test('oferece apenas avanços de status e cancelamento antes da entrega', () => {
  assert.deepEqual(availableOrderStatuses('created'), ['ready_to_ship', 'shipped', 'delivered', 'cancelled'])
  assert.deepEqual(availableOrderStatuses('ready_to_ship'), ['shipped', 'delivered', 'cancelled'])
  assert.deepEqual(availableOrderStatuses('shipped'), ['delivered', 'cancelled'])
  assert.deepEqual(availableOrderStatuses('delivered'), [])
  assert.deepEqual(availableOrderStatuses('cancelled'), [])
  assert.deepEqual(availableOrderStatuses('desconhecido'), [])
})
