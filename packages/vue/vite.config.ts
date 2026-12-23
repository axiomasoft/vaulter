import { readFile } from 'node:fs/promises'
import { fileURLToPath, URL } from 'node:url'
import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import dts from 'vite-plugin-dts'

// Library build: type-check + emit declarations, externalize Vue (and the editor stack),
// ship ES + UMD bundles.
export default defineConfig({
  plugins: [
    vue(),
    dts({
      tsconfigPath: './tsconfig.json',
      include: ['src'],
      exclude: ['tests', 'src/env.d.ts'],
      copyDtsFiles: true,
      // The private workspace is bundled by Vite. Ship its declarations alongside the bundle.
      beforeWriteFile(filePath, content) {
        const prefix = filePath.endsWith('/host/http.d.ts') ? '../' : './'
        return { content: content.replaceAll('@vaulter/host', prefix + 'host-contract/index') }
      },
    }),
    {
      name: 'vaulter-theme',
      async generateBundle() {
        const source = await readFile(new URL('./src/theme.css', import.meta.url))
        this.emitFile({ type: 'asset', fileName: 'theme.css', source })
      },
    },
  ],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url)),
    },
  },
  build: {
    lib: {
      entry: fileURLToPath(new URL('./src/index.ts', import.meta.url)),
      name: 'VaulterVue',
      fileName: 'vaulter-vue',
    },
    rollupOptions: {
      external: ['vue', /^@tiptap\//],
      output: {
        exports: 'named',
        globals: {
          'vue': 'Vue',
        },
      },
    },
  },
  test: {
    environment: 'happy-dom',
  },
})
