import { test } from 'node:test'
import assert from 'node:assert/strict'
import { availableOrderStatuses, formatMoney, normalizeOrderValue } from '../src/domain/operations.js'

test('exibe centavos inteiros sem perda de precisão', () => {
  const normalized = formatMoney('922337203685477580').replace(/\s/gu, ' ')
  assert.equal(normalized, 'R$ 9.223.372.036.854.775,80')
})

test('normaliza reais sem perder precisão no Number do navegador', () => {
  assert.equal(normalizeOrderValue('92233720368547758,02'), '92233720368547758.02')
  assert.throws(() => normalizeOrderValue('1,001'))
})

test('oferece apenas avanços de status e cancelamento antes da entrega', () => {
  assert.deepEqual(availableOrderStatuses('created'), ['ready_to_ship', 'shipped', 'delivered', 'cancelled'])
  assert.deepEqual(availableOrderStatuses('ready_to_ship'), ['shipped', 'delivered', 'cancelled'])
  assert.deepEqual(availableOrderStatuses('shipped'), ['delivered', 'cancelled'])
  assert.deepEqual(availableOrderStatuses('delivered'), [])
  assert.deepEqual(availableOrderStatuses('cancelled'), [])
  assert.deepEqual(availableOrderStatuses('desconhecido'), [])
})
