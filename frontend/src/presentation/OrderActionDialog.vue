<script setup>
import { computed, onMounted, ref } from 'vue'
import { X, PackagePlus, Pencil } from '@lucide/vue'
import { availableOrderStatuses, eventResults, formatDate, normalizeOrderValue, orderReasonLabel, orderStatuses } from '../domain/operations.js'
import StatusBadge from './StatusBadge.vue'

const props = defineProps({
  order: Object,
  createOrder: { type: Function, required: true },
  changeOrderStatus: { type: Function, required: true },
  listStores: { type: Function, required: true },
})
const emit = defineEmits(['close', 'saved', 'manage-stores'])
const dialog = ref(null)
const editing = computed(() => Boolean(props.order))
const title = computed(() => editing.value ? 'Alterar status' : 'Criar pedido')
const nextStatuses = computed(() => availableOrderStatuses(props.order?.status))
const form = ref({
  type: props.order ? '' : 'created',
  storeId: '',
  value: '',
})
const feedback = ref('')
const submitted = ref(false)
const completedAction = ref(null)
const busy = ref(false)
const stores = ref([])
const loadingStores = ref(false)
const storesError = ref('')
let lastAttempt
onMounted(() => {
  dialog.value.showModal()
  if (!editing.value) loadStores()
})

async function loadStores() {
  loadingStores.value = true
  storesError.value = ''
  try {
    stores.value = (await props.listStores()).items
  } catch (error) {
    storesError.value = error.message
  } finally {
    loadingStores.value = false
  }
}

async function save() {
  if (busy.value || submitted.value) return
  if (editing.value && !nextStatuses.value.includes(form.value.type)) {
    feedback.value = 'Selecione um novo status.'
    return
  }

  if (!editing.value && !form.value.storeId) return

  busy.value = true
  feedback.value = ''
  try {
    const data = editing.value ? { status: form.value.type } : {
      store_id: form.value.storeId,
      value: normalizeOrderValue(form.value.value),
    }
    const snapshot = JSON.stringify(data)
    if (lastAttempt?.snapshot !== snapshot) {
      lastAttempt = { snapshot, key: crypto.randomUUID() }
    }

    const result = editing.value
      ? await props.changeOrderStatus(props.order.order_id, data.status, lastAttempt.key)
      : await props.createOrder(data, lastAttempt.key)
    if (result.status === 'applied') {
      completedAction.value = result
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
          <div class="status-field wide">
            <label for="order-store">Loja</label>
            <select id="order-store" v-model="form.storeId" required :disabled="submitted || busy || loadingStores || !stores.length">
              <option value="" disabled>{{ loadingStores ? 'Carregando lojas…' : 'Selecione uma loja' }}</option>
              <option v-for="store in stores" :key="store.id" :value="store.id">{{ store.name }}</option>
            </select>
          </div>
          <label>Valor do pedido (R$)<input v-model="form.value" required inputmode="decimal" placeholder="0,00" :readonly="submitted || busy" /></label>
        </template>
      </div>
      <div v-if="!editing && storesError" class="store-retry">
        <p class="notice danger" role="alert">{{ storesError }}</p>
        <button class="secondary store-retry" type="button" @click="loadStores">Tentar novamente</button>
      </div>
      <div v-else-if="!editing && !loadingStores && !stores.length" class="store-retry">
        <p class="notice">Cadastre uma loja antes de criar o pedido.</p>
        <button class="secondary store-retry" type="button" @click="emit('manage-stores')">Ir para lojas</button>
      </div>
      <p v-if="feedback" role="status" class="notice" :class="completedAction ? 'success' : submitted ? '' : 'danger'">{{ feedback }}</p>
      <div v-if="completedAction" class="form-context action-result">
        <strong>{{ completedAction.order_id }}</strong>
        <span>{{ formatDate(completedAction.occurred_at, true) }}</span>
      </div>
      <div class="dialog-actions">
        <button class="secondary" type="button" @click="dialog.close()">{{ submitted ? 'Fechar' : 'Cancelar' }}</button>
        <button v-if="!submitted" class="primary" type="submit" :disabled="busy || (!editing && !form.storeId)">{{ busy ? 'Salvando…' : editing ? 'Salvar status' : title }}</button>
      </div>
    </form>
  </dialog>
</template>
