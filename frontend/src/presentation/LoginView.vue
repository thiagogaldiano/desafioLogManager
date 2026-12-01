<script setup>
import { ref } from 'vue'
import { Route, LockKeyhole, UserRound, Eye, EyeOff } from '@lucide/vue'

defineProps({ busy: Boolean, error: String })
const emit = defineEmits(['login'])
const username = ref('')
const password = ref('')
const showPassword = ref(false)
</script>

<template>
  <main class="login-layout">
    <section class="login-identity">
      <div class="brand"><span class="brand-icon"><Route :size="23" /></span><span>Rota <small>OPERAÇÕES</small></span></div>
      <div class="login-art" aria-hidden="true"><i></i><i></i><i></i><b></b><b></b><b></b></div>
      <div class="login-copy">
        <p>Entregas e pagamentos</p>
        <h1>Acompanhe cada etapa da entrega.</h1>
      </div>
    </section>
    <section class="login-content">
      <form class="login-card" @submit.prevent="emit('login', { username, password })">
        <div class="login-icon"><LockKeyhole :size="25" /></div>
        <h2>Acessar o painel</h2>
        <p>Entre com sua conta de operador.</p>
        <label for="username">Usuário</label>
        <div class="input-icon"><UserRound :size="18" /><input id="username" v-model="username" required maxlength="80" autocomplete="username" placeholder="Seu usuário" /></div>
        <label for="password">Senha</label>
        <div class="input-icon">
          <LockKeyhole :size="18" /><input id="password" v-model="password" required autocomplete="current-password" :type="showPassword ? 'text' : 'password'" placeholder="Sua senha" />
          <button type="button" class="icon-button" :aria-label="showPassword ? 'Ocultar senha' : 'Mostrar senha'" @click="showPassword = !showPassword"><EyeOff v-if="showPassword" :size="18" /><Eye v-else :size="18" /></button>
        </div>
        <p v-if="error" class="notice danger" role="alert">{{ error }}</p>
        <button class="primary login-submit" :disabled="busy" type="submit">{{ busy ? 'Entrando…' : 'Entrar' }}</button>
      </form>
    </section>
  </main>
</template>
