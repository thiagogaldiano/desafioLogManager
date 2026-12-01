<script setup>
import { computed, onMounted, ref } from 'vue'
import { Plus, Store, X } from '@lucide/vue'
import { formatDate } from '../domain/operations.js'

const props = defineProps({ api: { type: Object, required: true } })
const stores = ref([])
const search = ref('')
const loading = ref(false)
const error = ref('')
const dialog = ref(null)
const name = ref('')
const saveError = ref('')
const busy = ref(false)
const feedback = ref('')
const filtered = computed(() => {
  const query = search.value.trim().toLocaleLowerCase('pt-BR')
  return stores.value.filter(store => store.name.toLocaleLowerCase('pt-BR').includes(query))
})

async function loadStores() {
  loading.value = true
  error.value = ''
  try {
    stores.value = (await props.api.listStores()).items
  } catch (failure) {
    error.value = failure.message
  } finally {
    loading.value = false
  }
}

function openCreate() {
  name.value = ''
  saveError.value = ''
  feedback.value = ''
  dialog.value.showModal()
}

async function save() {
  if (busy.value) return
  busy.value = true
  saveError.value = ''
  try {
    await props.api.createStore(name.value.trim())
    dialog.value.close()
    search.value = ''
    feedback.value = 'Loja cadastrada com sucesso.'
    await loadStores()
  } catch (failure) {
    saveError.value = failure.message
  } finally {
    busy.value = false
  }
}

onMounted(loadStores)
</script>

<template>
  <div class="workspace-content">
    <section class="page-intro">
      <div><h1>Lojas</h1><p>Cadastre as lojas que podem ser vinculadas aos pedidos.</p></div>
      <button class="primary" type="button" @click="openCreate"><Plus :size="19" /> Cadastrar loja</button>
    </section>
    <p v-if="feedback" class="notice success store-notice" role="status">{{ feedback }}</p>
    <section class="table-card" :aria-busy="loading">
      <div class="table-toolbar">
        <div><h2>Lojas cadastradas</h2><p v-if="!loading && !error">{{ filtered.length }} {{ filtered.length === 1 ? 'registro encontrado' : 'registros encontrados' }}</p></div>
        <input v-model="search" aria-label="Buscar loja" type="search" placeholder="Nome da loja" />
      </div>
      <div v-if="error" class="table-notice">
        <p class="notice danger" role="alert">{{ error }}</p>
        <button class="secondary store-retry" type="button" @click="loadStores">Tentar novamente</button>
      </div>
      <p v-else-if="loading" class="empty" role="status">Carregando lojas…</p>
      <div v-else-if="filtered.length" class="table-scroll">
        <table>
          <thead><tr><th>Loja</th><th>Cadastro</th></tr></thead>
          <tbody><tr v-for="store in filtered" :key="store.id"><td><strong>{{ store.name }}</strong></td><td>{{ formatDate(store.created_at) }}</td></tr></tbody>
        </table>
      </div>
      <p v-else class="empty">{{ search.trim() ? 'Nenhuma loja encontrada.' : 'Nenhuma loja cadastrada.' }}</p>
    </section>
    <dialog ref="dialog" class="order-action-dialog" aria-labelledby="store-dialog-title" @click.self="dialog.close()">
      <form class="dialog-inner" @submit.prevent="save">
        <header class="dialog-header">
          <div><p class="eyebrow"><Store :size="16" /> Lojas</p><h2 id="store-dialog-title">Cadastrar loja</h2></div>
          <button class="icon-button" type="button" aria-label="Fechar" @click="dialog.close()"><X :size="22" /></button>
        </header>
        <div class="form-grid">
          <label class="wide">Nome da loja<input v-model="name" required maxlength="255" :readonly="busy" placeholder="Ex. Loja D" /></label>
        </div>
        <p v-if="saveError" class="notice danger" role="alert">{{ saveError }}</p>
        <div class="dialog-actions">
          <button class="secondary" type="button" @click="dialog.close()">Cancelar</button>
          <button class="primary" type="submit" :disabled="busy">{{ busy ? 'Cadastrando…' : 'Cadastrar loja' }}</button>
        </div>
      </form>
    </dialog>
  </div>
</template>
