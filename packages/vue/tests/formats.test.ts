import { describe, expect, it, vi } from 'vitest'
import { createFormatRegistry, FORMAT_CONTRACT_MAJOR, type FormatManifest } from '../../host/src/formats'
import { createVaulterI18n } from '../src/i18n'

const PNG_SIG = new Uint8Array([0x89, 0x50, 0x4e, 0x47])
const OTHER_BYTES = new Uint8Array([0x00, 0x01, 0x02, 0x03])

function makeManifest(overrides: Partial<FormatManifest> = {}): FormatManifest {
  return {
    id: 'acme/image',
    contractMajor: FORMAT_CONTRACT_MAJOR,
    extensions: ['.png'],
    mime: ['image/png'],
    signatureProbe: (bytes) => bytes.length >= 4 && bytes[0] === 0x89 && bytes[1] === 0x50,
    viewerKey: 'vaulter/image-preview',
    modes: ['view', 'import', 'create'],
    commands: [
      {
        id: 'open',
        titleKey: 'format.menu.openWith',
        shortcut: 'Mod+O',
        run: vi.fn(),
      },
    ],
    ...overrides,
  }
}

describe('FormatRegistry (H03)', () => {
  it('builds extension -> probes table and derives snapshot for OS associations and menus', () => {
    const registry = createFormatRegistry()
    const manifest = makeManifest()
    registry.register(manifest)

    expect(registry.probesForExtension('PNG').map((m) => m.id)).toEqual(['acme/image'])

    const snap = registry.snapshot()
    expect(snap.supportedMajor).toBe(FORMAT_CONTRACT_MAJOR)
    expect(snap.osAssociations).toEqual([
      {
        id: 'acme/image',
        extensions: ['.png'],
        mime: ['image/png'],
        viewerKey: 'vaulter/image-preview',
        modes: ['view', 'import', 'create'],
      },
    ])
    expect(snap.importDialog).toHaveLength(1)
    expect(snap.createMenu).toHaveLength(1)
    expect(snap.openWithMenu).toHaveLength(1)
  })

  it('rejects duplicate format ids unless allowOverride is explicitly set', () => {
    const registry = createFormatRegistry()
    registry.register(makeManifest({ id: 'acme/doc', extensions: ['.doc'], viewerKey: 'v1' }))

    expect(() => registry.register(makeManifest({ id: 'acme/doc', extensions: ['.doc'], viewerKey: 'v2' })))
      .toThrow(/allowOverride/)

    registry.register(makeManifest({ id: 'acme/doc', extensions: ['.doc'], viewerKey: 'v2' }), { allowOverride: true })
    expect(registry.get('acme/doc')?.viewerKey).toBe('v2')
  })

  it('re-checks permission when invoking a command after menu construction', async () => {
    let allowed = true
    const run = vi.fn()
    const registry = createFormatRegistry({
      checkPermission: () => allowed,
    })
    registry.register(makeManifest({
      commands: [{ id: 'edit', titleKey: 'format.menu.openWith', run }],
    }))

    expect(registry.snapshot().openWithMenu).toHaveLength(1)

    allowed = false
    const denied = await registry.invokeCommand('acme/image', 'edit', { workspaceId: 'ws-1', focus: 'editor' })
    expect(denied).toEqual({ invoked: false, reason: 'denied' })
    expect(run).not.toHaveBeenCalled()

    allowed = true
    const ok = await registry.invokeCommand('acme/image', 'edit', { workspaceId: 'ws-1', focus: 'editor' })
    expect(ok).toEqual({ invoked: true })
    expect(run).toHaveBeenCalledWith({ workspaceId: 'ws-1', focus: 'editor' })
  })

  it('requires explicit user choice and disables source write when two probes tie on priority', () => {
    const registry = createFormatRegistry()
    registry.register(makeManifest({ id: 'acme/a', priority: 10 }))
    registry.register(makeManifest({ id: 'acme/b', priority: 10 }))

    const result = registry.probe('.png', PNG_SIG)
    expect(result.requiresChoice).toBe(true)
    expect(result.reason).toBe('ambiguous')
    expect(result.selected).toBeNull()
    expect(result.allowSourceWrite).toBe(false)
    expect(result.fallbackAction).toBe('choose')
    expect(result.candidates.map((c) => c.manifest.id)).toEqual(['acme/a', 'acme/b'])
  })

  it('falls back to safe download without source write on signature mismatch', () => {
    const registry = createFormatRegistry()
    registry.register(makeManifest())

    const result = registry.probe('.png', OTHER_BYTES)
    expect(result.requiresChoice).toBe(true)
    expect(result.reason).toBe('signature-mismatch')
    expect(result.selected).toBeNull()
    expect(result.allowSourceWrite).toBe(false)
    expect(result.fallbackAction).toBe('download')
  })

  it('hides commands and associations for unsupported contractMajor', async () => {
    const run = vi.fn()
    const registry = createFormatRegistry()
    registry.register(makeManifest({
      id: 'acme/future',
      contractMajor: FORMAT_CONTRACT_MAJOR + 1,
      extensions: ['.fut'],
      commands: [{ id: 'open', titleKey: 'format.menu.openWith', run }],
    }))

    const snap = registry.snapshot()
    expect(snap.osAssociations).toEqual([])
    expect(snap.createMenu).toEqual([])
    expect(snap.openWithMenu).toEqual([])

    const probe = registry.probe('.fut', PNG_SIG)
    expect(probe.reason).toBe('unsupported-major')
    expect(probe.allowSourceWrite).toBe(false)
    expect(probe.fallbackAction).toBe('download')

    const call = await registry.invokeCommand('acme/future', 'open', { workspaceId: 'ws-1' })
    expect(call).toEqual({ invoked: false, reason: 'unsupported-major' })
    expect(run).not.toHaveBeenCalled()
  })

  it('provides en and ru i18n keys for format menus and choices', () => {
    const en = createVaulterI18n({ locale: 'en' })
    const ru = createVaulterI18n({ locale: 'ru' })

    expect(en.t('format.menu.new')).toBe('New')
    expect(en.t('format.menu.openWith')).toBe('Open with')
    expect(ru.t('format.menu.new')).toBe('Создать')
    expect(ru.t('format.menu.openWith')).toBe('Открыть с помощью')
    expect(ru.t('format.choice.downloadSafe')).toBe('Безопасно скачать')
  })
})
