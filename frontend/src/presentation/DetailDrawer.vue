<script setup>
import { onMounted, ref } from 'vue'
import { X, Package, CreditCard, RotateCcw, Pencil } from '@lucide/vue'
import { availableOrderStatuses, formatDate, formatMoney, orderReasonLabel, orderStatuses } from '../domain/operations.js'
import StatusBadge from './StatusBadge.vue'

defineProps({ detail: { type: Object, required: true }, feedback: String, busy: Boolean })
const emit = defineEmits(['close', 'change-status', 'payment', 'reconcile'])
const dialog = ref(null)
const allowRetry = ref(false)
onMounted(() => dialog.value.showModal())
</script>

<template>
  <dialog ref="dialog" class="drawer" aria-labelledby="order-detail-title" @close="emit('close')" @click.self="dialog.close()">
    <div class="drawer-inner">
      <header class="dialog-header">
        <div><p class="eyebrow"><Package v-if="detail.resource === 'orders'" :size="17" /><CreditCard v-else :size="17" /> {{ detail.resource === 'orders' ? 'Pedido' : 'Pagamento' }}</p><h2 id="order-detail-title">{{ detail.orderId }}</h2></div>
        <button class="icon-button" type="button" aria-label="Fechar detalhes" @click="dialog.close()"><X :size="23" /></button>
      </header>
      <p v-if="detail.loading" class="empty">Carregando detalhes…</p>
      <p v-else-if="detail.error" class="notice danger" role="alert">{{ detail.error }}</p>
      <template v-else-if="detail.data?.order">
        <div class="detail-summary">
          <div><span>Loja</span><strong>{{ detail.data.order.store }}</strong></div>
          <div><span>Valor do pedido</span><strong>{{ formatMoney(detail.data.order.value_cents) }}</strong></div>
          <div><span>Situação</span><StatusBadge :status="detail.data.order.status" /></div>
          <div><span>Criado em</span><strong>{{ formatDate(detail.data.order.created_occurred_at, true) }}</strong></div>
          <div><span>Status atual desde</span><strong>{{ formatDate(detail.data.order.last_occurred_at, true) }}</strong></div>
        </div>
        <div class="drawer-actions">
          <button v-if="availableOrderStatuses(detail.data.order.status).length" class="primary" type="button" @click="emit('change-status', detail.data.order)"><Pencil :size="16" /> Alterar status</button>
          <button v-if="detail.data.order.status === 'delivered'" class="secondary" type="button" @click="emit('payment', detail.orderId)"><CreditCard :size="17" /> Ver pagamento</button>
        </div>
        <h3>Histórico de status</h3>
        <ol class="timeline">
          <li v-for="event in detail.data.history" :key="event.event_id">
            <div><strong>{{ orderStatuses[event.type] || event.type }}</strong><StatusBadge :status="event.status" /></div>
            <p>{{ formatDate(event.occurred_at, true) }} · {{ event.event_id }}</p>
            <p v-if="event.reason" class="technical">{{ orderReasonLabel(event.reason) }}</p>
          </li>
        </ol>
        <template v-if="detail.data.receipts.length">
          <h3>Reenvios e conflitos</h3>
          <ol class="timeline"><li v-for="(receipt, index) in detail.data.receipts" :key="index"><div><strong>{{ receipt.event_id }}</strong><StatusBadge :status="receipt.result" /></div><p>{{ formatDate(receipt.received_at) }} · {{ orderReasonLabel(receipt.reason) }}</p></li></ol>
        </template>
      </template>
      <template v-else-if="detail.data?.payment">
        <div class="detail-summary">
          <div><span>Valor da comissão</span><strong>{{ formatMoney(detail.data.payment.amount_cents) }}</strong></div>
          <div><span>Situação</span><StatusBadge :status="detail.data.payment.status" /></div>
          <div><span>Próxima tentativa</span><strong>{{ formatDate(detail.data.payment.next_attempt_at) }}</strong></div>
          <div><span>Pago em</span><strong>{{ formatDate(detail.data.payment.paid_at) }}</strong></div>
          <div class="wide"><span>Referência do provedor</span><strong class="technical">{{ detail.data.payment.provider_reference || '—' }}</strong></div>
        </div>
        <div v-if="['unknown', 'failed_permanent'].includes(detail.data.payment.status)" class="reconcile">
          <label class="checkbox"><input v-model="allowRetry" type="checkbox" /> Agendar uma tentativa se o provedor confirmar ausência de pagamento.</label>
          <button class="primary" type="button" :disabled="busy" @click="emit('reconcile', allowRetry)"><RotateCcw :size="16" /> {{ busy ? 'Consultando…' : 'Reconciliar' }}</button>
        </div>
        <p v-if="feedback" class="notice" role="status">{{ feedback }}</p>
        <h3>Tentativas de pagamento</h3>
        <p v-if="!detail.data.attempts.length" class="muted">Nenhuma tentativa registrada.</p>
        <ol v-else class="timeline">
          <li v-for="attempt in detail.data.attempts" :key="attempt.attempt_number">
            <div><strong>Tentativa {{ attempt.attempt_number }}</strong><StatusBadge :status="attempt.outcome" /></div>
            <p>{{ formatDate(attempt.started_at) }}<template v-if="attempt.error_code"> · {{ attempt.error_code }}</template></p>
          </li>
        </ol>
        <template v-if="detail.data.reconciliations.length">
          <h3>Reconciliações</h3>
          <ol class="timeline"><li v-for="item in detail.data.reconciliations" :key="item.id"><div><strong>{{ item.actor }}</strong><StatusBadge :status="item.result" /></div><p>{{ formatDate(item.created_at) }}</p></li></ol>
        </template>
      </template>
    </div>
  </dialog>
</template>
