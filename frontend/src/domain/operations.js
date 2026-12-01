export const orderStatuses = {
  created: 'Criado',
  ready_to_ship: 'Pronto para envio',
  shipped: 'Em transporte',
  delivered: 'Entregue',
  cancelled: 'Cancelado',
}

const orderProgress = ['created', 'ready_to_ship', 'shipped', 'delivered']

export function availableOrderStatuses(current) {
  const position = orderProgress.indexOf(current)
  return position < 0 || current === 'delivered'
    ? []
    : [...orderProgress.slice(position + 1), 'cancelled']
}

const orderReasons = {
  already_in_state: 'O pedido já está nesse status.',
  before_creation: 'A data informada é anterior à criação do pedido.',
  created_conflict: 'Já existe um pedido com esse identificador.',
  duplicate_event: 'Esta solicitação já foi registrada.',
  event_id_conflict: 'Esta solicitação entrou em conflito com um registro anterior.',
  invalid_event: 'Confira os dados informados.',
  invalid_store: 'Informe um nome de loja válido.',
  invalid_timestamp: 'Informe uma data e hora válidas.',
  invalid_type: 'Selecione um status válido.',
  invalid_value: 'O valor informado é inválido.',
  order_cancelled: 'O pedido está cancelado.',
  stale_transition: 'O pedido já avançou para um status posterior.',
  terminal_conflict: 'O pedido já tem um status final.',
}

export function orderReasonLabel(reason) {
  return orderReasons[reason] || reason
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
const preciseDates = new Intl.DateTimeFormat('pt-BR', { dateStyle: 'short', timeStyle: 'medium' })
const reais = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' })

export function formatDate(value, withSeconds = false) {
  if (!value) return '—'
  const normalized = value.includes('T') ? value : value.replace(' ', 'T') + 'Z'
  const date = new Date(normalized)
  return Number.isNaN(date.getTime()) ? '—' : (withSeconds ? preciseDates : dates).format(date)
}

export function formatMoney(cents) {
  if (cents === null || cents === undefined) return '—'
  const value = BigInt(cents)
  const fraction = (value % 100n).toString().padStart(2, '0')
  return reais.formatToParts(value / 100n).map(part => part.type === 'fraction' ? fraction : part.value).join('')
}

export function normalizeOrderValue(value) {
  const decimal = value.trim().replace(',', '.')
  if (!/^(0|[1-9]\d*)(\.\d{1,2})?$/.test(decimal)) {
    throw new Error('Informe um valor em reais com até duas casas decimais.')
  }

  return decimal
}
