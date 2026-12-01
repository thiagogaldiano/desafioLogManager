<script setup>
import { onMounted, ref } from 'vue'
import { X, CalendarClock } from '@lucide/vue'
import { eventResults, orderStatuses, serializeEvent } from '../domain/operations.js'

const props = defineProps({ orderId: String, submit: { type: Function, required: true } })
const emit = defineEmits(['close', 'saved'])
const dialog = ref(null)
const now = new Date()
now.setMinutes(now.getMinutes() - now.getTimezoneOffset())
const form = ref({ orderId: props.orderId || '', type: props.orderId ? 'ready_to_ship' : 'created', occurredAt: now.toISOString().slice(0, 16), store: '', value: '' })
const eventId = 'ops-' + crypto.randomUUID()
const feedback = ref('')
const submitted = ref(false)
const busy = ref(false)
onMounted(() => dialog.value.showModal())

async function save() {
  if (busy.value || submitted.value) return
  busy.value = true
  feedback.value = ''
  try {
    const payload = serializeEvent({ ...form.value, eventId })
    const response = await props.submit(payload)
    const result = response.results[0]
    feedback.value = [eventResults[result.status] || result.status, result.reason].filter(Boolean).join(' · ')
    submitted.value = result.status === 'applied' || result.status === 'ignored' || result.status === 'pending_dependency'
    if (submitted.value) emit('saved')
  } catch (error) {
    feedback.value = error.message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <dialog ref="dialog" class="event-dialog" aria-labelledby="event-dialog-title" @close="emit('close')" @click.self="dialog.close()">
    <form class="dialog-inner" @submit.prevent="save">
      <header class="dialog-header"><div><p class="eyebrow"><CalendarClock :size="16" /> Pedidos</p><h2 id="event-dialog-title">Registrar evento</h2></div><button class="icon-button" type="button" aria-label="Fechar" @click="dialog.close()"><X :size="22" /></button></header>
      <div class="form-grid">
        <label>Pedido<input v-model="form.orderId" required maxlength="128" pattern="[A-Za-z0-9._:\-]{1,128}" placeholder="Ex. PED-400" :readonly="Boolean(orderId)" /></label>
        <label>Evento<select v-model="form.type"><option v-for="(label, value) in orderStatuses" :key="value" :value="value">{{ label }}</option></select></label>
        <label class="wide">Data e hora local<input v-model="form.occurredAt" type="datetime-local" required step="1" /></label>
        <template v-if="form.type === 'created'">
          <label>Loja<input v-model="form.store" required maxlength="255" placeholder="Nome da loja" /></label>
          <label>Valor do pedido (R$)<input v-model="form.value" required inputmode="decimal" placeholder="0,00" /></label>
        </template>
      </div>
      <p v-if="feedback" role="status" class="notice" :class="submitted ? 'success' : 'danger'">{{ feedback }}</p>
      <div class="dialog-actions">
        <button class="secondary" type="button" @click="dialog.close()">{{ submitted ? 'Fechar' : 'Cancelar' }}</button>
        <button v-if="!submitted" class="primary" type="submit" :disabled="busy">{{ busy ? 'Enviando…' : 'Registrar evento' }}</button>
      </div>
    </form>
  </dialog>
</template>
