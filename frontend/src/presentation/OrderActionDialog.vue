<script setup>
import { computed, onMounted, ref } from 'vue'
import { X, PackagePlus, Pencil } from '@lucide/vue'
import { availableOrderStatuses, eventResults, orderReasonLabel, orderStatuses, serializeEvent } from '../domain/operations.js'
import StatusBadge from './StatusBadge.vue'

const props = defineProps({ order: Object, submit: { type: Function, required: true } })
const emit = defineEmits(['close', 'saved'])
const dialog = ref(null)
const editing = computed(() => Boolean(props.order))
const title = computed(() => editing.value ? 'Alterar status' : 'Criar pedido')
const nextStatuses = computed(() => availableOrderStatuses(props.order?.status))
const now = new Date()
now.setMinutes(now.getMinutes() - now.getTimezoneOffset())
const form = ref({
  orderId: props.order?.order_id || '',
  type: props.order ? '' : 'created',
  occurredAt: now.toISOString().slice(0, 19),
  store: '',
  value: '',
})
const feedback = ref('')
const submitted = ref(false)
const confirmed = ref(false)
const busy = ref(false)
let lastAttempt
onMounted(() => dialog.value.showModal())

async function save() {
  if (busy.value || submitted.value) return
  if (editing.value && !nextStatuses.value.includes(form.value.type)) {
    feedback.value = 'Selecione um novo status.'
    return
  }

  busy.value = true
  feedback.value = ''
  try {
    const snapshot = JSON.stringify(form.value)
    if (lastAttempt?.snapshot !== snapshot) {
      lastAttempt = { snapshot, eventId: 'ops-' + crypto.randomUUID() }
    }

    const response = await props.submit(serializeEvent({ ...form.value, eventId: lastAttempt.eventId }))
    const result = response.results[0]
    confirmed.value = result.status === 'applied'
    if (confirmed.value) {
      feedback.value = editing.value ? 'Status alterado com sucesso.' : 'Pedido criado com sucesso.'
    } else {
      feedback.value = orderReasonLabel(result.reason) || eventResults[result.status] || result.status
    }
    submitted.value = ['applied', 'ignored', 'pending_dependency'].includes(result.status)
    if (submitted.value) emit('saved')
  } catch (error) {
    feedback.value = error.message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <dialog ref="dialog" class="order-action-dialog" aria-labelledby="order-action-title" @close="emit('close')" @click.self="dialog.close()">
    <form class="dialog-inner" @submit.prevent="save">
      <header class="dialog-header">
        <div>
          <p class="eyebrow"><Pencil v-if="editing" :size="16" /><PackagePlus v-else :size="16" /> Pedidos</p>
          <h2 id="order-action-title">{{ title }}</h2>
        </div>
        <button class="icon-button" type="button" aria-label="Fechar" @click="dialog.close()"><X :size="22" /></button>
      </header>
      <div v-if="editing" class="form-context">
        <strong>{{ order.order_id }}</strong><span>Status atual</span><StatusBadge :status="order.status" />
      </div>
      <div class="form-grid">
        <template v-if="editing">
          <div class="status-field wide">
            <label for="next-order-status">Novo status</label>
            <select id="next-order-status" v-model="form.type" required :disabled="submitted || busy">
              <option value="" disabled>Selecione um status</option>
              <option v-for="status in nextStatuses" :key="status" :value="status">{{ orderStatuses[status] }}</option>
            </select>
          </div>
        </template>
        <template v-else>
          <label class="wide">ID do pedido<input v-model="form.orderId" required maxlength="128" pattern="[A-Za-z0-9._:\-]{1,128}" placeholder="Ex. PED-400" :readonly="submitted || busy" /></label>
          <label>Loja<input v-model="form.store" required maxlength="255" placeholder="Nome da loja" :readonly="submitted || busy" /></label>
          <label>Valor do pedido (R$)<input v-model="form.value" required inputmode="decimal" placeholder="0,00" :readonly="submitted || busy" /></label>
        </template>
        <label class="wide">Data e hora local<input v-model="form.occurredAt" type="datetime-local" required step="1" :readonly="submitted || busy" /></label>
      </div>
      <p v-if="feedback" role="status" class="notice" :class="confirmed ? 'success' : submitted ? '' : 'danger'">{{ feedback }}</p>
      <div class="dialog-actions">
        <button class="secondary" type="button" @click="dialog.close()">{{ submitted ? 'Fechar' : 'Cancelar' }}</button>
        <button v-if="!submitted" class="primary" type="submit" :disabled="busy">{{ busy ? 'Salvando…' : editing ? 'Salvar status' : title }}</button>
      </div>
    </form>
  </dialog>
</template>
