import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

export default defineConfig({
  plugins: [vue()],
  base: '/dashboard/',
  server: { proxy: { '/api/operations': 'http://127.0.0.1:8088' } },
})
