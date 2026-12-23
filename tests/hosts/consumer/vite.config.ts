import { defineConfig } from 'vite'

export default defineConfig({
  build: {
    lib: {
      entry: './main.ts',
      formats: ['es'],
      fileName: 'consumer',
    },
    rollupOptions: {
      external: ['vue'],
    },
  },
})
