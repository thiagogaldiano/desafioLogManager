import { ref, watch, onScopeDispose } from 'vue'

export function useOperations(api, user) {
  const resource = ref('orders')
  const filters = ref({ q: '', status: '', page: 1 })
  const records = ref(null)
  const detail = ref(null)
  const loading = ref(false)
  const error = ref('')
  let activeList
  let activeDetail

  async function refresh() {
    activeList?.abort()
    if (!user.value || resource.value === 'stores') {
      loading.value = false
      return
    }
    const controller = new AbortController()
    activeList = controller
    loading.value = true
    error.value = ''
    try {
      const page = await api.list(resource.value, filters.value, controller.signal)
      if (activeList === controller && user.value) records.value = page
    } catch (failure) {
      if (failure.name !== 'AbortError' && activeList === controller) error.value = failure.message
    } finally {
      if (activeList === controller) loading.value = false
    }
  }

  function closeDetail() {
    activeDetail?.abort()
    detail.value = null
  }

  async function openDetail(orderId) {
    activeDetail?.abort()
    const controller = new AbortController()
    activeDetail = controller
    const tab = resource.value
    detail.value = { orderId, resource: tab, loading: true }
    try {
      const data = await api.detail(tab, orderId, controller.signal)
      if (detail.value && activeDetail === controller) detail.value = { orderId, resource: tab, data }
    } catch (failure) {
      if (failure.name !== 'AbortError' && detail.value && activeDetail === controller) {
        detail.value = { orderId, resource: tab, error: failure.message }
      }
    }
  }

  function changeResource(next) {
    if (next === resource.value) return
    closeDetail()
    records.value = null
    resource.value = next
    filters.value = { q: '', status: '', page: 1 }
  }

  watch([resource, filters, user], refresh)
  watch(user, value => {
    if (!value) {
      records.value = null
      closeDetail()
    }
  })
  onScopeDispose(() => { activeList?.abort(); activeDetail?.abort() })

  return { resource, filters, records, detail, loading, error, refresh, openDetail, closeDetail, changeResource }
}
