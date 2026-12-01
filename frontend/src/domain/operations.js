export const orderStatuses = {
  created: 'Criado',
  ready_to_ship: 'Pronto para envio',
  shipped: 'Em transporte',
  delivered: 'Entregue',
  cancelled: 'Cancelado',
}

export const paymentStatuses = {
  pending: 'Pendente',
  processing: 'Em processamento',
  retry_scheduled: 'Retry agendado',
  paid: 'Pago',
  unknown: 'Em reconciliação',
  failed_permanent: 'Falha definitiva',
}

export const eventResults = {
  applied: 'Aplicado', ignored: 'Ignorado', rejected: 'Rejeitado',
  pending_dependency: 'Aguardando criação', error: 'Erro de processamento',
  paid: 'Pago', retryable: 'Falha recuperável', permanent: 'Falha definitiva', ambiguous: 'Resultado ambíguo',
}

const dates = new Intl.DateTimeFormat('pt-BR', { dateStyle: 'short', timeStyle: 'short' })
const reais = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' })

export function formatDate(value) {
  if (!value) return '—'
  const normalized = value.includes('T') ? value : value.replace(' ', 'T') + 'Z'
  const date = new Date(normalized)
  return Number.isNaN(date.getTime()) ? '—' : dates.format(date)
}

export function formatMoney(cents) {
  if (cents === null || cents === undefined) return '—'
  const value = BigInt(cents)
  const fraction = (value % 100n).toString().padStart(2, '0')
  return reais.formatToParts(value / 100n).map(part => part.type === 'fraction' ? fraction : part.value).join('')
}

export function serializeEvent({ eventId, orderId, type, occurredAt, store, value }) {
  const event = { event_id: eventId, order_id: orderId.trim(), type, occurred_at: new Date(occurredAt).toISOString() }
  if (type !== 'created') return JSON.stringify({ ...event, payload: {} })

  const decimal = value.trim().replace(',', '.')
  if (!/^(0|[1-9]\d*)(\.\d{1,2})?$/.test(decimal)) {
    throw new Error('Informe um valor em reais com até duas casas decimais.')
  }

  return JSON.stringify(event).slice(0, -1) + ',"payload":{"store":' + JSON.stringify(store.trim()) + ',"value":' + decimal + '}}'
}
