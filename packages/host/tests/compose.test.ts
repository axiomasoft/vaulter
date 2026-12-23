import { describe, expect, it, vi } from 'vitest'
import {
  composeHostModules,
  ComposeError,
  computeEffectiveCapabilities,
  createContextGuard,
  resolveModuleGraph,
  validateHostConfig,
  validateModuleManifest,
  type ModuleManifest,
} from '../src'

function makeManifest(overrides: Partial<ModuleManifest> = {}): ModuleManifest {
  return {
    id: 'core/editor',
    version: '1.0.0',
    hostProtocolMajor: 1,
    dependencies: [],
    handlers: ['editor.open'],
    capabilities: ['read', 'write'],
    ...overrides,
  }
}

describe('manifest and config validation', () => {
  it('accepts a valid declarative manifest', () => {
    const result = validateModuleManifest(makeManifest())
    expect(result.valid).toBe(true)
    expect(result.errors).toEqual([])
  })

  it('rejects executable keys and tenant code-loading URLs in manifest', () => {
    const withScript = validateModuleManifest({
      ...makeManifest(),
      script: 'alert(1)',
    })
    expect(withScript.valid).toBe(false)
    expect(withScript.errors.some((e) => e.code === 'forbidden_key')).toBe(true)

    const withRemoteUrl = validateModuleManifest({
      ...makeManifest(),
      moduleUrl: 'https://tenant.example/remote.js',
    })
    expect(withRemoteUrl.valid).toBe(false)
    expect(withRemoteUrl.errors.some((e) => e.code === 'forbidden_key')).toBe(true)

    const withUrlInTitle = validateModuleManifest({
      ...makeManifest(),
      title: 'javascript:alert(1)',
    })
    expect(withUrlInTitle.valid).toBe(false)
    expect(withUrlInTitle.errors.some((e) => e.code === 'forbidden_code_url')).toBe(true)
  })

  it('validates local host config separately and forbids global tenant overrides', () => {
    const ok = validateHostConfig({
      instanceId: 'inst-1',
      locale: 'ru',
      theme: 'dark',
      abilities: ['read', 'write'],
      enabledModules: ['core/editor'],
    })
    expect(ok.valid).toBe(true)

    const bad = validateHostConfig({
      instanceId: 'inst-1',
      globalTenantConfig: { theme: 'light' },
      options: { cdnUrl: 'https://cdn.example/mod.js' },
    })
    expect(bad.valid).toBe(false)
    expect(bad.errors.some((e) => e.code === 'forbidden_key')).toBe(true)
  })
})

describe('resolveModuleGraph and composeHostModules', () => {
  it('resolves dependencies topologically', () => {
    const manifests = [
      makeManifest({ id: 'app/review', dependencies: [{ id: 'core/editor' }], handlers: ['review.open'] }),
      makeManifest({ id: 'core/editor', dependencies: [{ id: 'core/base' }], handlers: ['editor.open'] }),
      makeManifest({ id: 'core/base', dependencies: [], handlers: ['base.init'] }),
    ]

    const graph = resolveModuleGraph(manifests, 1)
    expect(graph.order).toEqual(['core/base', 'core/editor', 'app/review'])
    expect(graph.handlers.get('review.open')).toBe('app/review')
  })

  it('diagnoses dependency cycles with full path', () => {
    const manifests = [
      makeManifest({ id: 'a', dependencies: [{ id: 'b' }], handlers: ['a.h'] }),
      makeManifest({ id: 'b', dependencies: [{ id: 'c' }], handlers: ['b.h'] }),
      makeManifest({ id: 'c', dependencies: [{ id: 'a' }], handlers: ['c.h'] }),
    ]

    try {
      resolveModuleGraph(manifests, 1)
      expect.unreachable('should have thrown')
    } catch (err) {
      expect(err).toBeInstanceOf(ComposeError)
      const composeErr = err as ComposeError
      expect(composeErr.code).toBe('dependency_cycle')
      expect(composeErr.path).toEqual(['a', 'b', 'c', 'a'])
    }
  })

  it('rejects duplicate handler overrides before open', () => {
    const manifests = [
      makeManifest({ id: 'mod/one', handlers: ['doc.open'] }),
      makeManifest({ id: 'mod/two', handlers: ['doc.open'] }),
    ]

    expect(() => resolveModuleGraph(manifests, 1)).toThrowError(ComposeError)
    try {
      resolveModuleGraph(manifests, 1)
    } catch (err) {
      const composeErr = err as ComposeError
      expect(composeErr.code).toBe('duplicate_handler')
      expect(composeErr.handler).toBe('doc.open')
    }
  })

  it('rejects unsupported hostProtocolMajor before open', () => {
    const manifests = [
      makeManifest({ id: 'mod/v2', hostProtocolMajor: 2 }),
    ]

    try {
      resolveModuleGraph(manifests, 1)
      expect.unreachable('should have thrown')
    } catch (err) {
      const composeErr = err as ComposeError
      expect(composeErr.code).toBe('unsupported_major')
      expect(composeErr.moduleId).toBe('mod/v2')
    }
  })

  it('does not import missing optional dependency or disabled module', async () => {
    const baseLoader = vi.fn(async () => ({ name: 'base' }))
    const optionalLoader = vi.fn(async () => ({ name: 'opt' }))

    const composed = composeHostModules({
      manifests: [
        makeManifest({
          id: 'core/base',
          dependencies: [{ id: 'opt/missing', optional: true }],
          handlers: ['base.open'],
        }),
        makeManifest({ id: 'opt/disabled', handlers: ['opt.open'] }),
      ],
      loaders: {
        'core/base': baseLoader,
        'opt/disabled': optionalLoader,
      },
      supportedMajor: 1,
      enabledModules: ['core/base'],
    })

    const loaded = await composed.loadAllEnabled()
    expect(loaded.size).toBe(1)
    expect(baseLoader).toHaveBeenCalledTimes(1)
    expect(optionalLoader).not.toHaveBeenCalled()
    expect(await composed.load('opt/disabled')).toBeUndefined()
    expect(await composed.load('opt/missing')).toBeUndefined()
  })
})

describe('computeEffectiveCapabilities', () => {
  it('intersects session capabilities, resource abilities, and optional module capabilities', () => {
    const effective = computeEffectiveCapabilities(
      ['read', 'write', 'comment'],
      ['read', 'write', 'delete'],
      ['read', 'comment'],
    )
    expect(effective).toEqual(['read'])
  })
})

describe('createContextGuard', () => {
  it('awaits dispose on context switch and filters stale responses by instanceId and epoch', async () => {
    const events: string[] = []
    const guard = createContextGuard('inst-a', 1)

    guard.register({
      async dispose() {
        await Promise.resolve()
        events.push('worker-disposed')
      },
    })
    guard.register({
      dispose() {
        events.push('menu-disposed')
      },
    })

    expect(guard.isCurrent('inst-a', 1)).toBe(true)
    expect(guard.isCurrent('inst-b', 1)).toBe(false)

    await guard.switchContext(2)

    expect(events).toEqual(['worker-disposed', 'menu-disposed'])
    expect(guard.epoch).toBe(2)
    expect(guard.isCurrent('inst-a', 1)).toBe(false)
    expect(guard.isCurrent('inst-a', 2)).toBe(true)
  })
})
