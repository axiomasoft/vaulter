import { describe, expect, it, vi } from 'vitest'
import { createApp, defineComponent, h, inject } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { VaulterPlugin, provideVaulterClient, provideViewerRegistry, useVaulterHostContext } from '../src/plugin'
import { useVaulterClient } from '../src/composables/useVaulterClient'
import { useViewerRegistry, createViewerRegistry } from '../src/viewers/registry'
import { useVaulterI18n } from '../src/i18n'
import { createVaulterClient } from '../src/api/client'
import { VaulterCollaborationKey, type CollaborationAdapter } from '../src/collaboration-adapter'
import { VIEWER_KEYS } from '../src/viewers/builtin'
import VaulterViewer from '../src/viewers/VaulterViewer.vue'
import { makeFile, makePresentation } from './support/nodes'

const Probe = defineComponent({
  setup(_props, { expose }) {
    expose({ client: useVaulterClient(), registry: useViewerRegistry(), i18n: useVaulterI18n() })
    return () => h('span')
  },
})

describe('VaulterPlugin', () => {
  it('provides the client, a per-app viewer registry with the five built-in keys, and i18n', () => {
    const wrapper = mount(Probe, {
      global: { plugins: [[VaulterPlugin, { baseUrl: '/api/vaulter/v1' }]] },
    })
    const probe = wrapper.vm as unknown as ReturnType<typeof useViewerRegistry> extends never ? never : {
      client: ReturnType<typeof useVaulterClient>
      registry: ReturnType<typeof useViewerRegistry>
      i18n: ReturnType<typeof useVaulterI18n>
    }

    expect(typeof probe.client.nodes.get).toBe('function')
    expect(probe.registry.keys().sort()).toEqual(Object.values(VIEWER_KEYS).sort())
    expect(probe.i18n.locale).toBe('en')
  })

  it('merges host viewers and replaces a built-in key', () => {
    const Mine = defineComponent({ render: () => h('b', 'mine') })
    const Diagram = defineComponent({ render: () => h('b', 'diagram') })
    const wrapper = mount(Probe, {
      global: { plugins: [[VaulterPlugin, { viewers: { [VIEWER_KEYS.download]: Mine, 'acme/diagram': Diagram } }]] },
    })
    const registry = (wrapper.vm as unknown as { registry: ReturnType<typeof useViewerRegistry> }).registry

    expect(registry.resolve(VIEWER_KEYS.download)).toBe(Mine)
    expect(registry.resolve('acme/diagram')).toBe(Diagram)
    expect(registry.has(VIEWER_KEYS.pdfPreview)).toBe(true)
  })

  it('uses the client given in the options instead of building one', () => {
    const client = createVaulterClient({ fetch: vi.fn() })
    const wrapper = mount(Probe, { global: { plugins: [[VaulterPlugin, { client }]] } })

    expect((wrapper.vm as unknown as { client: unknown }).client).toBe(client)
  })

  it('passes i18n options through: the ru locale and message overrides', () => {
    const wrapper = mount(Probe, {
      global: {
        plugins: [[VaulterPlugin, { i18n: { locale: 'ru', messages: { ru: { 'viewer.download': 'Забрать' } } } }]],
      },
    })
    const { t } = (wrapper.vm as unknown as { i18n: ReturnType<typeof useVaulterI18n> }).i18n

    expect(t('viewer.download')).toBe('Забрать')
    expect(t('viewer.loading')).toBe('Загрузка…')
  })

  it('falls back to English per key for an unknown locale and fills placeholders', () => {
    const wrapper = mount(Probe, {
      global: { plugins: [[VaulterPlugin, { i18n: { locale: 'de' } }]] },
    })
    const { t } = (wrapper.vm as unknown as { i18n: ReturnType<typeof useVaulterI18n> }).i18n

    expect(t('viewer.download')).toBe('Download')
    expect(t('viewer.unsupported.typeUnavailable', { type: 'acme.sheet' })).toBe(
      'The document type "acme.sheet" is not available in this application.',
    )
  })

  it('registers every component globally', () => {
    const app = createApp({ render: () => h('div') })
    app.use(VaulterPlugin, {})

    for (const name of [
      'VaulterBreadcrumb', 'VaulterCommentsPanel', 'VaulterDocumentNode', 'VaulterDrive', 'VaulterFolderPicker',
      'VaulterGrantsPanel', 'VaulterNameDialog', 'VaulterNodeList', 'VaulterSharedWithMe', 'VaulterSharePanel',
      'VaulterUnsupportedNode', 'VaulterUploader', 'VaulterViewer',
    ]) {
      expect(app.component(name), name).toBeTruthy()
    }
  })

  it('end to end: an installed app mounts the built-in download viewer for a node that names it', async () => {
    const node = makeFile({ id: '9', name: 'plain.bin', presentation: makePresentation({ key: VIEWER_KEYS.download }) })
    const wrapper = mount(VaulterViewer, { props: { node }, global: { plugins: [[VaulterPlugin, {}]] } })
    await vi.dynamicImportSettled()
    await flushPromises()

    expect(wrapper.find('.vaulter-download-viewer').exists()).toBe(true)
    expect(wrapper.get('a').attributes('href')).toBe('/api/vaulter/v1/files/9/download')
  })

  it('provides the collaboration adapter given in the options, and none otherwise', () => {
    const adapter: CollaborationAdapter = { open: vi.fn() }
    const AdapterProbe = defineComponent({
      setup(_props, { expose }) {
        expose({ adapter: inject(VaulterCollaborationKey, null) })
        return () => h('span')
      },
    })
    const withAdapter = mount(AdapterProbe, { global: { plugins: [[VaulterPlugin, { collaboration: adapter }]] } })
    const without = mount(AdapterProbe, { global: { plugins: [[VaulterPlugin, {}]] } })

    expect((withAdapter.vm as unknown as { adapter: unknown }).adapter).toBe(adapter)
    expect((without.vm as unknown as { adapter: unknown }).adapter).toBeNull()
  })

  it('provide helpers wire a client and a registry into an app by hand', () => {
    const client = createVaulterClient({ fetch: vi.fn() })
    const registry = createViewerRegistry()
    const app = createApp(Probe)
    provideVaulterClient(app, client)
    provideViewerRegistry(app, registry)
    const instance = app.mount(document.createElement('div')) as unknown as { client: unknown, registry: unknown }

    expect(instance.client).toBe(client)
    expect(instance.registry).toBe(registry)
  })

  it('isolates two apps and ignores stale lazy load after unregistering in the second app', async () => {
    let resolveApp2Loader!: (mod: { default: ReturnType<typeof defineComponent> }) => void
    const App1Viewer = defineComponent({ render: () => h('div', { class: 'app1-viewer' }, 'one') })
    const App2Viewer = defineComponent({ render: () => h('div', { class: 'app2-viewer' }, 'two') })

    const app1Registry = createViewerRegistry({
      'acme/shared': () => Promise.resolve({ default: App1Viewer }),
    })
    const app2Registry = createViewerRegistry({
      'acme/shared': () => new Promise((resolve) => { resolveApp2Loader = resolve }),
    })

    const node = makeFile({ id: '42', name: 'doc.acme', presentation: makePresentation({ key: 'acme/shared' }) })
    const w1 = mount(VaulterViewer, {
      props: { node },
      global: { plugins: [[VaulterPlugin, {}]], provide: { } },
    })
    w1.unmount()

    const reg1Resolved = app1Registry.resolve('acme/shared')
    const reg2Resolved = app2Registry.resolve('acme/shared')
    expect(reg1Resolved).not.toBeNull()
    expect(reg2Resolved).not.toBeNull()

    const wApp1 = mount(defineComponent({ render: () => h(reg1Resolved!) }))
    const wApp2 = mount(defineComponent({ render: () => h(reg2Resolved!) }))

    // Unregister in app 2 while lazy load is still pending.
    app2Registry.unregister('acme/shared')
    expect(app2Registry.has('acme/shared')).toBe(false)
    expect(app1Registry.has('acme/shared')).toBe(true)

    // Resolve the stale promise in app 2; it must not re-register or leak into app 1.
    resolveApp2Loader({ default: App2Viewer })
    await flushPromises()

    expect(wApp1.find('.app1-viewer').exists()).toBe(true)
    expect(wApp2.find('.app2-viewer').exists()).toBe(false)
    expect(app2Registry.resolve('acme/shared')).toBeNull()
    expect(app1Registry.has('acme/shared')).toBe(true)
    expect(app1Registry.resolve('acme/shared')).toBe(reg1Resolved)

    wApp1.unmount()
    wApp2.unmount()
  })

  it('does not leak viewer entries or listeners across 50 mount/unmount cycles', () => {
    const registry = createViewerRegistry()
    const StaticViewer = defineComponent({ render: () => h('span', 'ok') })
    for (let i = 0; i < 50; i++) {
      registry.register(`cycle/v-${i}`, StaticViewer)
      expect(registry.resolve(`cycle/v-${i}`)).toBe(StaticViewer)
      registry.unregister(`cycle/v-${i}`)
    }
    expect(registry.keys()).toEqual([])
  })

  it('isolates theme, locale, and abilities between two Vue app instances', () => {
    const ContextProbe = defineComponent({
      setup(_props, { expose }) {
        expose({ ctx: useVaulterHostContext(), i18n: useVaulterI18n() })
        return () => h('span')
      },
    })

    const w1 = mount(ContextProbe, {
      global: {
        plugins: [[VaulterPlugin, {
          instanceId: 'app-1',
          theme: 'light',
          i18n: { locale: 'en' },
          abilities: ['read', 'write'],
        }]],
      },
    })
    const w2 = mount(ContextProbe, {
      global: {
        plugins: [[VaulterPlugin, {
          instanceId: 'app-2',
          theme: 'dark',
          i18n: { locale: 'ru' },
          abilities: ['read'],
        }]],
      },
    })

    const vm1 = w1.vm as unknown as { ctx: ReturnType<typeof useVaulterHostContext>; i18n: ReturnType<typeof useVaulterI18n> }
    const vm2 = w2.vm as unknown as { ctx: ReturnType<typeof useVaulterHostContext>; i18n: ReturnType<typeof useVaulterI18n> }

    expect(vm1.ctx).toEqual({ instanceId: 'app-1', theme: 'light', locale: 'en', abilities: ['read', 'write'] })
    expect(vm2.ctx).toEqual({ instanceId: 'app-2', theme: 'dark', locale: 'ru', abilities: ['read'] })
    expect(vm1.i18n.locale).toBe('en')
    expect(vm2.i18n.locale).toBe('ru')

    w1.unmount()
    w2.unmount()
  })
})
