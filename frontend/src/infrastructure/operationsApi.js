export function createOperationsApi(onSessionExpired) {
  let csrf = ''

  async function request(path, { body, signal, actionKey } = {}) {
    const headers = { Accept: 'application/json' }
    if (body !== undefined) {
      headers['Content-Type'] = 'application/json'
      headers['X-CSRF-TOKEN'] = csrf
      if (actionKey) headers['Idempotency-Key'] = actionKey
    }
    const response = await fetch('/api/operations' + path, {
      method: body === undefined ? 'GET' : 'POST', headers, body, signal, credentials: 'same-origin',
    })
    const data = await response.json().catch(() => ({}))
    if (!response.ok) {
      if (response.status === 401 || response.status === 419) onSessionExpired()
      throw new Error(data.message || (response.status === 419 ? 'A sessão expirou. Tente novamente.' : 'Não foi possível concluir a solicitação.'))
    }
    if (data.csrfToken) csrf = data.csrfToken
    return data
  }

  function query(resource, filters, signal) {
    const params = new URLSearchParams()
    for (const [key, value] of Object.entries(filters)) {
      if (value) params.set(key, String(value))
    }
    return request('/' + resource + '?' + params, { signal })
  }

  return {
    session: () => request('/session'),
    login: credentials => request('/login', { body: JSON.stringify(credentials) }),
    logout: () => request('/logout', { body: '{}' }),
    list: query,
    listStores: () => request('/stores'),
    createStore: name => request('/stores', { body: JSON.stringify({ name }) }),
    detail: (resource, orderId, signal) => request('/' + resource + '/' + encodeURIComponent(orderId), { signal }),
    createOrder: (data, actionKey) => request('/orders', { body: JSON.stringify(data), actionKey }),
    changeOrderStatus: (orderId, status, actionKey) => request('/orders/' + encodeURIComponent(orderId) + '/status', {
      body: JSON.stringify({ status }), actionKey,
    }),
    reconcile: (orderId, retry) => request('/payments/' + encodeURIComponent(orderId) + '/reconcile', { body: JSON.stringify({ retry }) }),
  }
}
