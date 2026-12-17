// Run after npm run build. Playwright is a test-only dependency of the browser host.
import { strict as assert } from 'node:assert'
import { readFile } from 'node:fs/promises'
import { createServer } from 'node:http'
import { createRequire } from 'node:module'
import { build } from 'vite'
import vue from '@vitejs/plugin-vue'
import contentExample from '../../../../openapi/examples/document-content.json' with { type: 'json' }
import nodeExample from '../../../../openapi/examples/node.json' with { type: 'json' }

const { chromium } = createRequire(import.meta.url)('playwright')
const { output } = await build({
  configFile: false,
  plugins: [vue()],
  logLevel: 'error',
  build: {
    write: false,
    rollupOptions: { input: import.meta.dirname + '/main.js', output: { inlineDynamicImports: true } },
  },
})
const script = output.find(asset => asset.type === 'chunk').code
const { output: themed } = await build({
  configFile: false,
  logLevel: 'error',
  plugins: [{
    name: 'vaulter-theme-host',
    resolveId(id) { return id === 'vaulter-theme-host' ? '\0vaulter-theme-host' : null },
    load(id) {
      if (id !== '\0vaulter-theme-host') return null
      return `
        import { createApp, h, ref } from 'vue'
        import { VaulterDocumentNode, VaulterGrantsPanel, VaulterNodeList, VaulterPlugin } from '@vaulter/vue'
        import '@vaulter/vue/theme.css'

        const example = ${JSON.stringify(nodeExample.body.data)}
        const document = { ...example, id: '13', name: 'Editor', kind: 'document' }
        const rows = ['a', 'b', 'c', 'd'].map(id => ({
          ...example, id, name: id, abilities: { ...example.abilities, view: id !== 'b' },
        }))
        for (const host of ['light', 'dark', 'fallback']) {
          const selected = ref(host === 'dark' ? ['d'] : [])
          const nodes = ref(rows)
          const view = ref('grid')
          if (host === 'light') {
            window.selectionFixture = {
              list: () => { view.value = 'list' },
              revoke: () => { nodes.value = rows.map(row => row.id === 'c'
                ? { ...row, abilities: { ...row.abilities, view: false } } : row) },
              reset: () => { selected.value = [] },
            }
          }
          createApp({ render: () => [
            h(VaulterNodeList, {
              selectionMode: 'multiple', selectedIds: selected.value, nodes: nodes.value,
              viewMode: view.value, actions: [],
              'onUpdate:selectedIds': ids => { selected.value = ids },
            }, {
              preview: ({ node }) => h('span', { 'data-preview': node.id }),
            }),
            host === 'light' ? h(VaulterGrantsPanel, { nodeId: '13', autoLoad: false }) : null,
            host === 'dark' ? h(VaulterDocumentNode, { node: document, collaboration: false }) : null,
          ] }).use(VaulterPlugin).mount('#' + host)
        }
      `
    },
  }],
  build: {
    write: false,
    rollupOptions: { input: 'vaulter-theme-host', output: { inlineDynamicImports: true } },
  },
})
const themedScript = themed.find(asset => asset.type === 'chunk').code
const themedStyle = themed.filter(asset => asset.fileName.endsWith('.css')).map(asset => asset.source).join('')

// A loopback-only HTTP fixture with a single shared conditional write. Both tabs use
// the shipped fetch transport. No database or application credentials are needed.
let head
const writes = []
const server = createServer(async (req, res) => {
  const path = new URL(req.url, 'http://localhost').pathname
  if (path === '/') {
    res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' })
    res.end('<!doctype html><meta name="viewport" content="width=device-width"><meta name="color-scheme" content="light dark"><style>'
      + output.filter(asset => asset.fileName.endsWith('.css')).map(asset => asset.source).join('')
      + '</style><main id="app"></main><script type="module" src="/host.js"></script>')
  } else if (path === '/selection') {
    res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' })
    res.end(`<!doctype html><meta name="viewport" content="width=device-width"><style>
      ${themedStyle}
      section { width: 420px; }
      #dark {
        --vaulter-surface: #111827;
        --vaulter-text: #f9fafb;
        --vaulter-selected: #1e3a8a;
        --vaulter-row-height: 60px;
        --vaulter-tile-min: 250px;
        --vaulter-radius: 12px;
      }
      </style><section id="light" data-vaulter-theme></section>
      <section id="dark" data-vaulter-theme></section><section id="fallback"></section>
      <script type="module" src="/selection-host.js"></script>`)
  } else if (path === '/selection-host.js') {
    res.writeHead(200, { 'Content-Type': 'application/javascript' })
    res.end(themedScript)
  } else if (path === '/host.js') {
    res.writeHead(200, { 'Content-Type': 'application/javascript' })
    res.end(script)
  } else if (path === '/api/vaulter/v1/documents/13/content') {
    res.setHeader('X-Vaulter-Api-Version', '1')
    res.setHeader('Content-Type', 'application/json')
    res.setHeader('Cache-Control', 'no-store')
    if (req.method === 'PUT') {
      let body = ''
      for await (const part of req) body += part
      writes.push(req.headers['if-match'])
      if (req.headers['if-match'] !== head.etag) {
        res.writeHead(412, { 'Content-Type': 'application/problem+json' })
        res.end(JSON.stringify({ status: 412, code: 'document_state_mismatch', title: 'Stale content' }))
        return
      }
      head.content = JSON.parse(body).content
      head.etag = '"13.0.' + (++head.state_version) + '"'
    }
    res.setHeader('ETag', head.etag)
    res.end(JSON.stringify({ data: head }))
  } else {
    res.writeHead(404).end()
  }
})

async function checkThemes(browser, baseUrl) {
  head = structuredClone(contentExample.body.data)
  const page = await browser.newPage()
  page.setDefaultTimeout(5000)
  const errors = []
  page.on('pageerror', error => errors.push(error.message))
  try {
    await page.goto(`${baseUrl}/selection`)
    await page.locator('#dark .vaulter-document-node').waitFor()
    const light = page.locator('#light')
    const dark = page.locator('#dark')
    const row = (host, id) => host.locator(`[data-node-id="${id}"]`)
    const picked = (host) => host.locator('[aria-selected="true"]').evaluateAll(rows => rows.map(row => row.dataset.nodeId))
    const measured = await page.evaluate(() => {
      const styles = (host) => {
        const row = getComputedStyle(document.querySelector(`#${host} [role="option"]`))
        const list = getComputedStyle(document.querySelector(`#${host} [role="listbox"]`))
        return {
          color: row.color, radius: row.borderRadius, rowHeight: row.minHeight,
          columns: list.gridTemplateColumns.split(' ').length,
        }
      }
      const panel = getComputedStyle(document.querySelector('#light .vaulter-grants-panel'))
      const editor = getComputedStyle(document.querySelector('#dark .vaulter-document-node'))
      return {
        light: styles('light'), dark: styles('dark'), fallback: styles('fallback'),
        panel: panel.backgroundColor, editor: editor.backgroundColor,
        rootToken: getComputedStyle(document.documentElement).getPropertyValue('--vaulter-surface'),
      }
    })
    assert.deepEqual(measured.light, { color: 'rgb(31, 41, 55)', radius: '8px', rowHeight: '44px', columns: 2 })
    assert.deepEqual(measured.dark, { color: 'rgb(249, 250, 251)', radius: '12px', rowHeight: '60px', columns: 1 })
    assert.equal(measured.fallback.rowHeight, '0px')
    assert.equal(measured.fallback.columns, 3)
    assert.equal(measured.panel, 'rgb(255, 255, 255)')
    assert.equal(measured.editor, 'rgb(17, 24, 39)')
    assert.equal(measured.rootToken, '')
    assert.deepEqual(await picked(dark), ['d'])
    assert.equal(await row(dark, 'd').evaluate(row => getComputedStyle(row).backgroundColor), 'rgb(30, 58, 138)')
    assert.equal(await row(light, 'b').locator('[data-preview]').count(), 0)
    await row(light, 'a').click()
    await row(light, 'c').click({ modifiers: ['Shift'] })
    assert.deepEqual(await picked(light), ['a', 'c'])
    await row(light, 'c').press('Control+a')
    assert.deepEqual(await picked(light), ['a', 'c', 'd'])
    assert.equal(await row(light, 'c').evaluate(row => getComputedStyle(row).backgroundColor), 'rgb(239, 246, 255)')
    await page.evaluate(() => window.selectionFixture.list())
    assert.deepEqual(await picked(light), ['a', 'c', 'd'])
    await page.evaluate(() => window.selectionFixture.revoke())
    assert.deepEqual(await picked(light), ['a', 'd'])
    assert.equal(await row(light, 'c').locator('[data-preview]').count(), 0)
    await page.evaluate(() => window.selectionFixture.reset())
    assert.deepEqual(await picked(light), [])
    assert.deepEqual(await picked(dark), ['d'])
    assert.deepEqual(errors, [])
    console.log('Theme and selection PASS', JSON.stringify(measured))
  } finally {
    await page.close()
  }
}

await new Promise(resolve => server.listen(0, '127.0.0.1', resolve))
let browser
try {
  browser = await chromium.launch()
  console.log('Chromium', browser.version())
  if (!process.argv.includes('--measure')) await checkThemes(browser, 'http://127.0.0.1:' + server.address().port)
  for (const locale of ['en', 'ru']) {
    head = structuredClone(contentExample.body.data)
    writes.length = 0
    const ru = locale === 'ru'
    const context = await browser.newContext({ viewport: { width: ru ? 640 : 360, height: 720 }, colorScheme: ru ? 'dark' : 'light' })
    const errors = []
    const [first, second] = await Promise.all([context.newPage(), context.newPage()])
    for (const page of [first, second]) {
      page.setDefaultTimeout(5000)
      page.on('pageerror', error => errors.push(error.message))
      await page.goto('http://127.0.0.1:' + server.address().port + '/?' + locale)
      if (ru) await page.evaluate(() => { document.documentElement.style.zoom = '2' })
      await page.keyboard.press('Tab')
      assert.equal(await page.locator(':focus').getAttribute('role'), 'option')
      await page.keyboard.press('Enter')
      await page.waitForSelector('textarea:focus')
      assert.equal(await page.locator(':focus').inputValue(), 'Hello')
      if (!process.argv.includes('--measure')) {
        assert.equal(await page.getByRole('status').textContent(), ru ? 'Просмотр документа' : 'Viewing document')
      }
    }

    if (process.argv.includes('--measure')) {
      const result = await second.evaluate(async () => {
        const input = document.querySelector('textarea')
        const full = 'x'.repeat(2048)
        const series = []
        for (let run = 0; run < 4; run++) {
          const samples = []
          for (let i = 0; i < 30; i++) {
            const start = performance.now()
            for (let j = 0; j < 20; j++) {
              input.value = full + String(i * 20 + j)
              input.dispatchEvent(new Event('input'))
              await Promise.resolve()
            }
            samples.push(performance.now() - start)
          }
          if (run > 0) {
            samples.sort((a, b) => a - b)
            series.push({ p50: samples[14], p95: samples[28] })
          }
        }
        return { series, state: document.querySelector('[data-save-state]').dataset.saveState }
      })
      assert.equal(result.state, 'dirty')
      assert.equal(writes.length, 0)
      console.log(locale, 'ms per 20 input events, 2KiB, 3 x 30 warm observations', JSON.stringify(result))
      await context.close()
      continue
    }

    const edit = async (page, value) => {
      await page.keyboard.press('Control+a')
      await page.keyboard.insertText(value)
      await page.getByRole('status').filter({ hasText: ru ? 'Правки в этой вкладке' : 'Edits in this tab' }).waitFor()
      await page.keyboard.press('Tab')
      await page.keyboard.press('Enter')
    }
    const confirmation = Promise.withResolvers()
    await first.route('**/documents/13/content', async route => {
      await confirmation.promise
      await route.continue()
    }, { times: 1 })
    await edit(first, 'One')
    await first.getByRole('status').filter({ hasText: ru ? 'Ждём подтверждения' : 'Waiting for confirmation' }).waitFor()
    confirmation.resolve()
    await first.getByRole('status').filter({ hasText: ru ? 'Сохранено' : 'Saved' }).waitFor()
    await second.evaluate(() => {
      window.alerts = []
      new MutationObserver(() => {
        const alert = document.querySelector('[role=alert]')
        if (alert) window.alerts.push(alert.textContent)
      }).observe(document.body, { childList: true, subtree: true, characterData: true })
    })
    await edit(second, 'Two')
    await second.getByRole('alert').waitFor()
    const inputs = second.getByRole('textbox')
    assert.equal(await inputs.nth(0).inputValue(), 'Two')
    assert.equal(await inputs.nth(1).inputValue(), 'One')
    assert.equal(await inputs.nth(1).isEditable(), false)
    assert.equal(await second.getByRole('status').textContent(), '')
    assert.equal(await second.getByRole('alert').count(), 1)
    assert.match(await second.getByRole('alert').textContent(), ru ? /Другой автор/ : /Someone saved/)
    assert.equal(await second.evaluate(() => window.alerts.length), 1)
    assert.equal(await second.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true)

    await second.keyboard.press('Tab')
    await second.keyboard.press('Tab')
    assert.equal(await second.locator(':focus').textContent(), ru ? 'Скачать мой вариант' : 'Download my version')
    const downloaded = second.waitForEvent('download')
    await second.keyboard.press('Enter')
    const file = await downloaded
    assert.deepEqual(JSON.parse(await readFile(await file.path(), 'utf8')), {
      type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Two' }] }],
    })
    await second.keyboard.press('Escape')
    await second.waitForSelector('[role=option]:focus')
    assert.equal(await second.locator(':focus').getAttribute('data-node-id'), '13')
    await second.keyboard.press('Enter')
    await second.waitForSelector('textarea:focus')
    assert.equal(await second.locator(':focus').inputValue(), 'Two')
    assert.deepEqual(writes, ['"13.0.1"', '"13.0.1"'])
    assert.equal(head.content.content[0].content[0].text, 'One')

    await second.evaluate(() => window.replaceNode('13', { edit: false, download: false }))
    assert.equal(await inputs.first().isEditable(), false)
    assert.equal(await inputs.first().inputValue(), 'Two')
    assert.equal(await second.getByRole('button', { name: ru ? 'Скачать мой вариант' : 'Download my version' }).count(), 0)
    await second.evaluate(() => window.replaceNode('14'))
    assert.equal(await second.locator('textarea').count(), 0)
    assert.equal(await second.getByRole('option').getAttribute('data-node-id'), '14')
    await second.evaluate(() => window.replaceNode('13'))
    await second.getByRole('option').press('Enter')
    await second.waitForSelector('textarea:focus')
    assert.equal(await inputs.first().inputValue(), 'One')
    await second.evaluate(() => window.replaceNode('13', { view: false }))
    assert.equal(await second.locator('textarea, [role=option]').count(), 0)
    await second.evaluate(() => window.replaceNode('13'))
    assert.equal(await second.locator('textarea').count(), 0)

    // Drop a response after the fixture has committed. A save is still unconfirmed here.
    await first.route('**/documents/13/content', async route => {
      await route.fetch()
      await route.abort()
    })
    await first.keyboard.press('Escape')
    await first.waitForSelector('[role=option]:focus')
    await first.keyboard.press('Enter')
    await first.waitForSelector('textarea:focus')
    await edit(first, 'Unconfirmed')
    await first.getByRole('alert').waitFor()
    assert.match(await first.getByRole('alert').textContent(), ru ? /Нет подтверждения/ : /Save not confirmed/)
    assert.equal(await first.getByRole('status').textContent(), '')
    assert.equal(head.content.content[0].content[0].text, 'Unconfirmed')
    await first.keyboard.press('Escape')
    await first.waitForSelector('[role=option]:focus')
    assert.equal(await first.locator(':focus').getAttribute('data-node-id'), '13')
    assert.deepEqual(errors, [])
    console.log(locale, 'PASS, two tabs, 412, local copy, focus, permission changes and response loss', JSON.stringify(writes))
    await context.close()
  }
} finally {
  await browser?.close()
  server.close()
}
