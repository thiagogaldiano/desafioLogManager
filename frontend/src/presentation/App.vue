<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { Route, Package, CreditCard, Search, RotateCcw, Plus, LogOut, Truck, CircleCheck, Ban, Clock3, CircleAlert, Layers3, ChevronLeft, ChevronRight, Wallet, UserRound, Store } from '@lucide/vue'
import { useOperations } from '../application/useOperations.js'
import { eventResults, formatDate, formatMoney, orderStatuses, paymentStatuses } from '../domain/operations.js'
import { createOperationsApi } from '../infrastructure/operationsApi.js'
import DetailDrawer from './DetailDrawer.vue'
import OrderActionDialog from './OrderActionDialog.vue'
import LoginView from './LoginView.vue'
import StatusBadge from './StatusBadge.vue'
import StoresView from './StoresView.vue'

const user = ref(null)
const initializing = ref(true)
const sessionError = ref('')
const loginBusy = ref(false)
const loginError = ref('')
const search = ref('')
const orderAction = ref(null)
const reconciliationMessage = ref('')
const reconciling = ref(false)
const api = createOperationsApi(() => loadSession())
const { resource, filters, records, detail, loading, error, refresh, openDetail, closeDetail, changeResource } = useOperations(api, user)
const orders = computed(() => resource.value === 'orders')
const stores = computed(() => resource.value === 'stores')
const resourceTitle = computed(() => ({ orders: 'Pedidos', payments: 'Pagamentos', stores: 'Lojas' })[resource.value])
const statuses = computed(() => orders.value ? orderStatuses : paymentStatuses)

const reconcileResults = {
  paid: 'Pagamento confirmado pelo provedor.',
  manual_retry_scheduled: 'Uma tentativa adicional foi agendada.',
  not_found: 'O provedor não encontrou o pagamento.',
  lookup_unsupported: 'O provedor não oferece consulta por chave.',
  lookup_unavailable: 'O provedor está indisponível no momento.',
  lookup_unconfirmed: 'A consulta não confirmou o resultado.',
  state_changed: 'O estado mudou durante a consulta. Confira o resultado atual.',
}

const cards = computed(() => {
  const counts = records.value?.counts || {}
  const sum = (...keys) => records.value ? keys.reduce((total, key) => total + Number(counts[key] || 0), 0) : '—'
  return orders.value
    ? [
      { label: 'Total de pedidos', value: sum(...Object.keys(orderStatuses)), icon: Layers3, tone: 'blue' },
      { label: 'Em andamento', value: sum('created', 'ready_to_ship', 'shipped'), icon: Truck, tone: 'amber' },
      { label: 'Entregues', value: sum('delivered'), icon: CircleCheck, tone: 'green' },
      { label: 'Cancelados', value: sum('cancelled'), icon: Ban, tone: 'red' },
    ]
    : [
      { label: 'Total pago', value: formatMoney(records.value?.paidCents), icon: Wallet, tone: 'blue' },
      { label: 'Pagamentos confirmados', value: sum('paid'), icon: CircleCheck, tone: 'green' },
      { label: 'Em andamento', value: sum('pending', 'processing', 'retry_scheduled'), icon: Clock3, tone: 'amber' },
      { label: 'Requer atenção', value: sum('unknown', 'failed_permanent'), icon: CircleAlert, tone: 'red' },
    ]
})

async function loadSession() {
  sessionError.value = ''
  try {
    user.value = (await api.session()).user
  } catch (failure) {
    sessionError.value = failure.message
  } finally {
    initializing.value = false
  }
}

async function login(credentials) {
  loginError.value = ''
  loginBusy.value = true
  try {
    user.value = (await api.login(credentials)).user
  } catch (failure) {
    loginError.value = failure.message
  } finally {
    loginBusy.value = false
  }
}

async function logout() {
  loginError.value = ''
  try {
    await api.logout()
    user.value = null
  } catch (failure) {
    sessionError.value = failure.message
  }
}

function selectResource(next) {
  orderAction.value = null
  if (next !== resource.value) search.value = ''
  changeResource(next)
}

function showDetail(orderId) {
  reconciliationMessage.value = ''
  openDetail(orderId)
}

function showPayment(orderId) {
  selectResource('payments')
  showDetail(orderId)
}

function updateFilter(key, value) {
  filters.value = { ...filters.value, [key]: value, page: 1 }
}

function refreshAfterOrderChange() {
  refresh()
  if (detail.value) openDetail(detail.value.orderId)
}

async function reconcile(retry) {
  const orderId = detail.value?.orderId
  if (!orderId || reconciling.value) return
  reconciling.value = true
  reconciliationMessage.value = ''
  try {
    const { result } = await api.reconcile(orderId, retry)
    if (detail.value?.orderId === orderId) {
      reconciliationMessage.value = reconcileResults[result] || eventResults[result] || paymentStatuses[result] || result
      await openDetail(orderId)
    }
    refresh()
  } catch (failure) {
    reconciliationMessage.value = failure.message
  } finally {
    reconciling.value = false
  }
}

watch(user, value => {
  if (!value) orderAction.value = null
})
onMounted(loadSession)
</script>

<template>
  <main v-if="initializing || (sessionError && !user)" class="startup">
    <p v-if="initializing" role="status">Carregando painel…</p>
    <template v-else><p role="alert">{{ sessionError }}</p><button class="primary" @click="loadSession">Tentar novamente</button></template>
  </main>
  <LoginView v-else-if="!user" :busy="loginBusy" :error="loginError" @login="login" />
  <div v-else class="shell">
    <aside class="sidebar">
      <div class="brand"><span class="brand-icon"><Route :size="22" /></span><span>Rota <small>OPERAÇÕES</small></span></div>
      <p class="navigation-label">OPERAÇÃO</p>
      <nav class="navigation" aria-label="Operações">
        <button type="button" :aria-current="orders ? 'page' : undefined" :class="{ active: orders }" @click="selectResource('orders')"><Package :size="19" /> Pedidos</button>
        <button type="button" :aria-current="resource === 'payments' ? 'page' : undefined" :class="{ active: resource === 'payments' }" @click="selectResource('payments')"><CreditCard :size="19" /> Pagamentos</button>
        <button type="button" :aria-current="stores ? 'page' : undefined" :class="{ active: stores }" @click="selectResource('stores')"><Store :size="19" /> Lojas</button>
      </nav>
      <footer class="sidebar-footer">
        <span class="avatar"><UserRound :size="18" /></span><span class="identity">{{ user.username }}<small>Operador</small></span>
        <button class="icon-button logout" type="button" aria-label="Sair" title="Sair" @click="logout"><LogOut :size="19" /></button>
      </footer>
    </aside>
    <main class="workspace">
      <header class="workspace-header"><span>Operações <span class="divider">/</span> <strong>{{ resourceTitle }}</strong></span><button v-if="!stores" class="text-button" type="button" :disabled="loading" @click="refresh"><RotateCcw :size="16" /> Atualizar</button></header>
      <StoresView v-if="stores" :api="api" />
      <div v-else class="workspace-content">
        <section class="page-intro">
          <div><h1>{{ orders ? 'Pedidos' : 'Pagamentos' }}</h1><p>{{ orders ? 'Acompanhe as entregas e o histórico de cada pedido.' : 'Consulte comissões, tentativas e reconciliações.' }}</p></div>
          <button v-if="orders" class="primary" type="button" @click="orderAction = {}"><Plus :size="19" /> Criar pedido</button>
        </section>
        <p v-if="sessionError" class="notice danger" role="alert">{{ sessionError }}</p>
        <div class="metrics">
          <article v-for="card in cards" :key="card.label" class="metric">
            <div><p>{{ card.label }}</p><strong>{{ card.value }}</strong></div><span class="metric-icon" :class="card.tone"><component :is="card.icon" :size="22" /></span>
          </article>
        </div>
        <section class="table-card" :aria-busy="loading">
          <div class="table-toolbar">
            <div><h2>{{ orders ? 'Lista de pedidos' : 'Obrigações financeiras' }}</h2><p v-if="records">{{ records.total }} {{ records.total === 1 ? 'registro encontrado' : 'registros encontrados' }}</p></div>
            <div class="filters">
              <form class="search-form" @submit.prevent="updateFilter('q', search.trim())">
                <input v-model="search" aria-label="Buscar" maxlength="128" type="search" :placeholder="orders ? 'ID ou loja' : 'ID do pedido'" @search="!search && updateFilter('q', '')" />
                <button class="icon-button" type="submit" aria-label="Pesquisar" title="Pesquisar"><Search :size="19" /></button>
              </form>
              <select aria-label="Filtrar por situação" :value="filters.status" @change="updateFilter('status', $event.target.value)"><option value="">Todos os status</option><option v-for="(label, value) in statuses" :key="value" :value="value">{{ label }}</option></select>
            </div>
          </div>
          <p v-if="error" class="notice danger table-notice" role="alert">{{ error }}</p>
          <p v-else-if="loading && !records" class="empty" role="status">Carregando registros…</p>
          <div v-else-if="records?.items.length" class="table-scroll">
            <table>
              <thead><tr><th>Pedido</th><th v-if="orders">Loja</th><th>Status</th><th>{{ orders ? 'Valor do pedido' : 'Comissão' }}</th><th v-if="!orders">Tentativas</th><th>Atualização</th><th><span class="visually-hidden">Ações</span></th></tr></thead>
              <tbody><tr v-for="item in records.items" :key="item.order_id">
                <td><button type="button" class="order-link" @click="showDetail(item.order_id)">{{ item.order_id }}</button></td>
                <td v-if="orders">{{ item.store }}</td><td><StatusBadge :status="item.status" /></td>
                <td class="amount">{{ formatMoney(orders ? item.value_cents : item.amount_cents) }}</td>
                <td v-if="!orders">{{ item.attempts }}</td><td>{{ formatDate(item.updated_at) }}</td>
                <td><button type="button" class="detail-button" :aria-label="'Ver detalhes de ' + item.order_id" @click="showDetail(item.order_id)">Detalhes</button></td>
              </tr></tbody>
            </table>
          </div>
          <p v-else class="empty">Nenhum registro encontrado.</p>
          <footer v-if="records && records.lastPage > 1" class="pagination">
            <span>Página {{ records.page }} de {{ records.lastPage }}</span>
            <button class="icon-button" type="button" aria-label="Página anterior" :disabled="loading || records.page <= 1" @click="filters = { ...filters, page: records.page - 1 }"><ChevronLeft :size="19" /></button>
            <button class="icon-button" type="button" aria-label="Próxima página" :disabled="loading || records.page >= records.lastPage" @click="filters = { ...filters, page: records.page + 1 }"><ChevronRight :size="19" /></button>
          </footer>
        </section>
      </div>
    </main>
    <DetailDrawer v-if="detail" :key="detail.resource + detail.orderId" :detail="detail" :busy="reconciling" :feedback="reconciliationMessage" @close="closeDetail" @change-status="order => orderAction = { order }" @payment="showPayment" @reconcile="reconcile" />
    <OrderActionDialog v-if="orderAction" :order="orderAction.order" :create-order="api.createOrder" :change-order-status="api.changeOrderStatus" :list-stores="api.listStores" @close="orderAction = null" @saved="refreshAfterOrderChange" @manage-stores="selectResource('stores')" />
  </div>
</template>
