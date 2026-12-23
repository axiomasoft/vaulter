/**
 * Format manifest and registry contracts for host composition (H03).
 *
 * A host supplies trusted format factories at build time — no arbitrary code
 * is loaded from URLs. From one registered set, the host derives:
 * - "Create" menu entries
 * - "Open with" menu entries
 * - Import picker entries
 * - OS file association snapshot
 *
 * Menu presence never grants permission: every command invocation re-checks
 * the session permission guard before running.
 */

export const FORMAT_CONTRACT_MAJOR = 1 as const

export type FormatMode = 'view' | 'edit' | 'create' | 'import' | 'preview' | 'download'

export interface FormatCommandContext {
  workspaceId: string
  resourceId?: string
  focus?: string
  locale?: string
  abilities?: readonly string[]
}

export interface FormatCommand {
  id: string
  titleKey: string
  shortcut?: string
  enabledReason?: string
  run(context: FormatCommandContext): void | Promise<void>
}

export type SignatureProbe = (bytes: Uint8Array) => boolean

export interface FormatManifest {
  id: string
  contractMajor: number
  extensions: readonly string[]
  mime: readonly string[]
  signatureProbe?: SignatureProbe
  viewerKey: string
  modes: readonly FormatMode[]
  commands: readonly FormatCommand[]
  optionalPorts?: readonly string[]
  localeKeys?: readonly string[]
  /** Higher values win when multiple probes match the same bytes. */
  priority?: number
}

export type FormatPermissionChecker = (
  manifest: FormatManifest,
  command: FormatCommand,
  context: FormatCommandContext,
) => boolean

export interface FormatProbeCandidate {
  manifest: FormatManifest
  priority: number
  signatureMatched: boolean
}

export interface FormatProbeResult {
  extension: string
  candidates: FormatProbeCandidate[]
  selected: FormatManifest | null
  /** True when ambiguous probes, failed signature, or unsupported major require user choice. */
  requiresChoice: boolean
  reason?: 'no-match' | 'ambiguous' | 'signature-mismatch' | 'unsupported-major'
  /** Source writing stays disabled until the format is unambiguously confirmed. */
  allowSourceWrite: boolean
  fallbackAction: 'none' | 'choose' | 'download'
}

export interface OsAssociationSnapshot {
  id: string
  extensions: string[]
  mime: string[]
  viewerKey: string
  modes: FormatMode[]
}

export interface ImportDialogEntry {
  id: string
  extensions: string[]
  mime: string[]
  viewerKey: string
}

export interface FormatMenuItem {
  formatId: string
  commandId: string
  titleKey: string
  shortcut?: string
  enabledReason?: string
  viewerKey: string
}

export interface FormatRegistrySnapshot {
  supportedMajor: number
  osAssociations: OsAssociationSnapshot[]
  importDialog: ImportDialogEntry[]
  createMenu: FormatMenuItem[]
  openWithMenu: FormatMenuItem[]
}

export interface FormatRegistryOptions {
  supportedMajor?: number
  checkPermission?: FormatPermissionChecker
}

export interface RegisterFormatOptions {
  /** Duplicate format ids are rejected unless the host explicitly opts into overriding. */
  allowOverride?: boolean
}

function normalizeExtension(ext: string): string {
  const trimmed = ext.trim().toLowerCase()
  return trimmed.startsWith('.') ? trimmed : `.${trimmed}`
}

export interface FormatRegistry {
  register(manifest: FormatManifest, options?: RegisterFormatOptions): void
  unregister(id: string): boolean
  get(id: string): FormatManifest | undefined
  list(): FormatManifest[]
  /** Extension -> registered manifests (including probes). */
  probesForExtension(extension: string): FormatManifest[]
  /** Evaluate bytes against registered probes for an extension. */
  probe(extension: string, bytes: Uint8Array): FormatProbeResult
  /** Invoke a command by format id and command id, always re-checking permissions. */
  invokeCommand(
    formatId: string,
    commandId: string,
    context: FormatCommandContext,
  ): Promise<{ invoked: boolean; reason?: 'not-found' | 'unsupported-major' | 'denied' }>
  /** Snapshot for OS associations, import picker, and menus. */
  snapshot(): FormatRegistrySnapshot
}

export function createFormatRegistry(options: FormatRegistryOptions = {}): FormatRegistry {
  const supportedMajor = options.supportedMajor ?? FORMAT_CONTRACT_MAJOR
  const checkPermission: FormatPermissionChecker = options.checkPermission ?? (() => true)
  const manifests = new Map<string, FormatManifest>()
  const byExtension = new Map<string, FormatManifest[]>()

  function indexManifest(manifest: FormatManifest): void {
    for (const rawExt of manifest.extensions) {
      const ext = normalizeExtension(rawExt)
      const list = byExtension.get(ext) ?? []
      const existingIdx = list.findIndex((item) => item.id === manifest.id)
      if (existingIdx >= 0) {
        list[existingIdx] = manifest
      } else {
        list.push(manifest)
      }
      byExtension.set(ext, list)
    }
  }

  function unindexManifest(manifest: FormatManifest): void {
    for (const rawExt of manifest.extensions) {
      const ext = normalizeExtension(rawExt)
      const list = byExtension.get(ext)
      if (!list) {
        continue
      }
      const next = list.filter((item) => item.id !== manifest.id)
      if (next.length === 0) {
        byExtension.delete(ext)
      } else {
        byExtension.set(ext, next)
      }
    }
  }

  return {
    register(manifest, registerOptions = {}) {
      const existing = manifests.get(manifest.id)
      if (existing && !registerOptions.allowOverride) {
        throw new Error(
          `[Vaulter] Format "${manifest.id}" is already registered. Pass { allowOverride: true } to override it explicitly.`,
        )
      }
      if (existing) {
        unindexManifest(existing)
      }
      manifests.set(manifest.id, manifest)
      indexManifest(manifest)
    },

    unregister(id) {
      const existing = manifests.get(id)
      if (!existing) {
        return false
      }
      manifests.delete(id)
      unindexManifest(existing)
      return true
    },

    get(id) {
      return manifests.get(id)
    },

    list() {
      return Array.from(manifests.values())
    },

    probesForExtension(extension) {
      const ext = normalizeExtension(extension)
      return [...(byExtension.get(ext) ?? [])]
    },

    probe(extension, bytes) {
      const ext = normalizeExtension(extension)
      const registered = byExtension.get(ext) ?? []
      if (registered.length === 0) {
        return {
          extension: ext,
          candidates: [],
          selected: null,
          requiresChoice: true,
          reason: 'no-match',
          allowSourceWrite: false,
          fallbackAction: 'download',
        }
      }

      const supported = registered.filter((m) => m.contractMajor === supportedMajor)
      if (supported.length === 0) {
        return {
          extension: ext,
          candidates: [],
          selected: null,
          requiresChoice: true,
          reason: 'unsupported-major',
          allowSourceWrite: false,
          fallbackAction: 'download',
        }
      }

      const candidates: FormatProbeCandidate[] = []
      let hadSignatureFailure = false

      for (const manifest of supported) {
        let matched = false
        if (manifest.signatureProbe) {
          try {
            matched = manifest.signatureProbe(bytes)
          } catch {
            matched = false
            hadSignatureFailure = true
          }
          if (!matched) {
            hadSignatureFailure = true
          }
        } else {
          // No byte probe means extension-only fallback match at lower effective certainty.
          matched = false
        }

        if (matched) {
          candidates.push({
            manifest,
            priority: manifest.priority ?? 0,
            signatureMatched: true,
          })
        }
      }

      if (candidates.length === 0) {
        return {
          extension: ext,
          candidates: [],
          selected: null,
          requiresChoice: true,
          reason: hadSignatureFailure ? 'signature-mismatch' : 'no-match',
          allowSourceWrite: false,
          fallbackAction: 'download',
        }
      }

      candidates.sort((a, b) => b.priority - a.priority)
      const topPriority = candidates[0].priority
      const topCandidates = candidates.filter((c) => c.priority === topPriority)

      if (topCandidates.length > 1) {
        return {
          extension: ext,
          candidates: topCandidates,
          selected: null,
          requiresChoice: true,
          reason: 'ambiguous',
          allowSourceWrite: false,
          fallbackAction: 'choose',
        }
      }

      return {
        extension: ext,
        candidates: topCandidates,
        selected: topCandidates[0].manifest,
        requiresChoice: false,
        allowSourceWrite: true,
        fallbackAction: 'none',
      }
    },

    async invokeCommand(formatId, commandId, context) {
      const manifest = manifests.get(formatId)
      if (!manifest) {
        return { invoked: false, reason: 'not-found' }
      }
      if (manifest.contractMajor !== supportedMajor) {
        return { invoked: false, reason: 'unsupported-major' }
      }
      const command = manifest.commands.find((cmd) => cmd.id === commandId)
      if (!command) {
        return { invoked: false, reason: 'not-found' }
      }
      if (!checkPermission(manifest, command, context)) {
        return { invoked: false, reason: 'denied' }
      }
      await command.run(context)
      return { invoked: true }
    },

    snapshot() {
      const osAssociations: OsAssociationSnapshot[] = []
      const importDialog: ImportDialogEntry[] = []
      const createMenu: FormatMenuItem[] = []
      const openWithMenu: FormatMenuItem[] = []

      for (const manifest of manifests.values()) {
        // Unsupported contract major hides commands and associations.
        if (manifest.contractMajor !== supportedMajor) {
          continue
        }

        const extensions = manifest.extensions.map(normalizeExtension)
        const mime = [...manifest.mime]
        const modes = [...manifest.modes]

        osAssociations.push({
          id: manifest.id,
          extensions,
          mime,
          viewerKey: manifest.viewerKey,
          modes,
        })

        if (modes.includes('import')) {
          importDialog.push({
            id: manifest.id,
            extensions,
            mime,
            viewerKey: manifest.viewerKey,
          })
        }

        for (const cmd of manifest.commands) {
          const item: FormatMenuItem = {
            formatId: manifest.id,
            commandId: cmd.id,
            titleKey: cmd.titleKey,
            shortcut: cmd.shortcut,
            enabledReason: cmd.enabledReason,
            viewerKey: manifest.viewerKey,
          }
          if (modes.includes('create')) {
            createMenu.push(item)
          }
          if (modes.includes('view') || modes.includes('edit') || modes.includes('preview')) {
            openWithMenu.push(item)
          }
        }
      }

      return {
        supportedMajor,
        osAssociations,
        importDialog,
        createMenu,
        openWithMenu,
      }
    },
  }
}
