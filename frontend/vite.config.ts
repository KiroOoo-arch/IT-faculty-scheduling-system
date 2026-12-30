import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'

/*
 * Local Track A demonstration server configuration:
 * - Binds strictly to loopback 127.0.0.1 on port 5173 (strictPort refuses
 *   silent fallback to an unexpected port).
 * - Proxies `/api` and `/sanctum` to Laravel on http://127.0.0.1:8000 so
 *   both `VITE_API_BASE_URL=/api` (frontend/.env.example) and direct loopback
 *   origins work cleanly during local demonstration.
 */
export default defineConfig({
  plugins: [react(), tailwindcss()],
  server: {
    host: '127.0.0.1',
    port: 5173,
    strictPort: true,
    proxy: {
      '/api': {
        target: 'http://127.0.0.1:8000',
        changeOrigin: true,
      },
      '/sanctum': {
        target: 'http://127.0.0.1:8000',
        changeOrigin: true,
      },
    },
  },
})
