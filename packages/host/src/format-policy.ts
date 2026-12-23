export const FORMAT_LOSS_PROTOCOL_VERSION = 1 as const

export type FormatChannel = 'drive' | 'desktop' | 'ai' | 'indexer'

export type LossSeverity = 'info' | 'warning' | 'blocking'

export type LossAction = 'info' | 'warn' | 'copyWithConsent' | 'block'

export type FormatAllowedAction = 'view' | 'downloadOriginal' | 'copy' | 'replace' | 'publish'

export interface FormatBudget {
  inputBytes: number
  parts: number
  partBytes: number
  expandedBytes: number
  nesting: number
  objects: number
  timeMs: number
  memoryBytes: number
}

export const DEFAULT_OOXML_BUDGET: Readonly<FormatBudget> = Object.freeze({
  inputBytes: 32 * 1024 * 1024,
  parts: 4096,
  partBytes: 32 * 1024 * 1024,
  expandedBytes: 128 * 1024 * 1024,
  nesting: 0,
  objects: 100_000,
  timeMs: 30_000,
  memoryBytes: 256 * 1024 * 1024,
})

export type FormatPolicyErrorCode =
  | 'input_bytes_exceeded'
  | 'parts_exceeded'
  | 'part_bytes_exceeded'
  | 'expanded_bytes_exceeded'
  | 'nesting_exceeded'
  | 'objects_exceeded'
  | 'time_exceeded'
  | 'memory_exceeded'
  | 'path_traversal'
  | 'duplicate_entry'
  | 'nested_container_forbidden'
  | 'size_mismatch'
  | 'external_load_forbidden'
  | 'active_content_forbidden'
  | 'xml_external_entity_forbidden'
  | 'corrupted_entry'
  | 'aborted'
  | 'worker_timeout'
  | 'worker_incomplete_report'
  | 'unknown_required_element'

export class FormatPolicyError extends Error {
  readonly code: FormatPolicyErrorCode
  readonly location: string

  constructor(code: FormatPolicyErrorCode, location: string, message?: string) {
    super(message ?? `${code}:${location}`)
    this.name = 'FormatPolicyError'
    this.code = code
    this.location = location
  }
}

export interface LossEntry {
  code: string
  severity: LossSeverity
  location: string
  action: LossAction
  sourceCode?: string
}

export interface LossReportV1 {
  v: typeof FORMAT_LOSS_PROTOCOL_VERSION
  sourceRevision: string
  profile: string
  losses: LossEntry[]
  allowed: FormatAllowedAction[]
}

export interface FormatMetrics {
  formatType: string
  durationMs: number
  peakMemoryBytes: number
  reasonCode: FormatPolicyErrorCode | 'ok'
}

export interface ContainerEntryMeta {
  name: string
  declaredBytes: number
  actualBytes: number
  isNestedContainer?: boolean
  hasExternalLoad?: boolean
  hasActiveContent?: boolean
  hasXmlExternalEntity?: boolean
  corrupted?: boolean
}

export function mergeBudgets(host: FormatBudget, format: Partial<FormatBudget>): FormatBudget {
  return {
    inputBytes: Math.min(host.inputBytes, format.inputBytes ?? host.inputBytes),
    parts: Math.min(host.parts, format.parts ?? host.parts),
    partBytes: Math.min(host.partBytes, format.partBytes ?? host.partBytes),
    expandedBytes: Math.min(host.expandedBytes, format.expandedBytes ?? host.expandedBytes),
    nesting: Math.min(host.nesting, format.nesting ?? host.nesting),
    objects: Math.min(host.objects, format.objects ?? host.objects),
    timeMs: Math.min(host.timeMs, format.timeMs ?? host.timeMs),
    memoryBytes: Math.min(host.memoryBytes, format.memoryBytes ?? host.memoryBytes),
  }
}

interface SharedCounters {
  inputBytes: number
  parts: number
  expandedBytes: number
  nesting: number
  objects: number
  peakMemoryBytes: number
  startedAt: number
}

export interface BudgetTracker {
  readonly signal: AbortSignal
  addInputBytes(bytes: number, location?: string): void
  addPart(location?: string): void
  addPartBytes(bytes: number, location?: string): void
  addExpandedBytes(bytes: number, location?: string): void
  enterNesting(location?: string): void
  leaveNesting(): void
  addObjects(count: number, location?: string): void
  recordMemory(bytes: number, location?: string): void
  checkTime(nowMs?: number, location?: string): void
  abort(reason?: FormatPolicyErrorCode): void
  createChildTracker(): BudgetTracker
  snapshot(): {
    inputBytes: number
    parts: number
    expandedBytes: number
    nesting: number
    objects: number
    peakMemoryBytes: number
  }
}

export function createBudgetTracker(
  budget: FormatBudget,
  options?: { signal?: AbortSignal; startedAt?: number },
): BudgetTracker {
  const controller = new AbortController()
  const counters: SharedCounters = {
    inputBytes: 0,
    parts: 0,
    expandedBytes: 0,
    nesting: 0,
    objects: 0,
    peakMemoryBytes: 0,
    startedAt: options?.startedAt ?? Date.now(),
  }

  if (options?.signal) {
    if (options.signal.aborted) {
      controller.abort(options.signal.reason ?? 'aborted')
    } else {
      options.signal.addEventListener(
        'abort',
        () => controller.abort(options.signal!.reason ?? 'aborted'),
        { once: true },
      )
    }
  }

  function assertNotAborted(location: string): void {
    if (controller.signal.aborted) {
      const code =
        controller.signal.reason === 'worker_timeout' ? 'worker_timeout' : 'aborted'
      throw new FormatPolicyError(code, location)
    }
  }

  function makeView(): BudgetTracker {
    return {
      get signal(): AbortSignal {
        return controller.signal
      },
      addInputBytes(bytes: number, location = 'input'): void {
        assertNotAborted(location)
        const next = counters.inputBytes + bytes
        if (next > budget.inputBytes) {
          throw new FormatPolicyError('input_bytes_exceeded', location)
        }
        counters.inputBytes = next
      },
      addPart(location = 'parts'): void {
        assertNotAborted(location)
        const next = counters.parts + 1
        if (next > budget.parts) {
          throw new FormatPolicyError('parts_exceeded', location)
        }
        counters.parts = next
      },
      addPartBytes(bytes: number, location = 'part'): void {
        assertNotAborted(location)
        if (bytes > budget.partBytes) {
          throw new FormatPolicyError('part_bytes_exceeded', location)
        }
      },
      addExpandedBytes(bytes: number, location = 'expanded'): void {
        assertNotAborted(location)
        const next = counters.expandedBytes + bytes
        if (next > budget.expandedBytes) {
          throw new FormatPolicyError('expanded_bytes_exceeded', location)
        }
        counters.expandedBytes = next
      },
      enterNesting(location = 'nesting'): void {
        assertNotAborted(location)
        const next = counters.nesting + 1
        if (next > budget.nesting) {
          throw new FormatPolicyError('nesting_exceeded', location)
        }
        counters.nesting = next
      },
      leaveNesting(): void {
        if (counters.nesting > 0) {
          counters.nesting -= 1
        }
      },
      addObjects(count: number, location = 'objects'): void {
        assertNotAborted(location)
        const next = counters.objects + count
        if (next > budget.objects) {
          throw new FormatPolicyError('objects_exceeded', location)
        }
        counters.objects = next
      },
      recordMemory(bytes: number, location = 'memory'): void {
        assertNotAborted(location)
        if (bytes > counters.peakMemoryBytes) {
          counters.peakMemoryBytes = bytes
        }
        if (bytes > budget.memoryBytes) {
          throw new FormatPolicyError('memory_exceeded', location)
        }
      },
      checkTime(nowMs = Date.now(), location = 'time'): void {
        assertNotAborted(location)
        if (nowMs - counters.startedAt > budget.timeMs) {
          throw new FormatPolicyError('time_exceeded', location)
        }
      },
      abort(reason: FormatPolicyErrorCode = 'aborted'): void {
        if (!controller.signal.aborted) {
          controller.abort(reason)
        }
      },
      createChildTracker(): BudgetTracker {
        return makeView()
      },
      snapshot() {
        return {
          inputBytes: counters.inputBytes,
          parts: counters.parts,
          expandedBytes: counters.expandedBytes,
          nesting: counters.nesting,
          objects: counters.objects,
          peakMemoryBytes: counters.peakMemoryBytes,
        }
      },
    }
  }

  return makeView()
}

export function normalizeArchivePath(rawPath: string): string {
  if (rawPath.includes('\0')) {
    throw new FormatPolicyError('path_traversal', 'entry.path')
  }
  const unified = rawPath.replace(/\\/g, '/')
  if (unified.startsWith('/') || /^[a-zA-Z]:/.test(unified)) {
    throw new FormatPolicyError('path_traversal', 'entry.path')
  }
  const segments = unified.split('/')
  const resolved: string[] = []
  for (const segment of segments) {
    if (segment === '' || segment === '.') {
      continue
    }
    if (segment === '..') {
      if (resolved.length === 0) {
        throw new FormatPolicyError('path_traversal', 'entry.path')
      }
      resolved.pop()
      continue
    }
    resolved.push(segment.toLowerCase())
  }
  if (resolved.length === 0) {
    throw new FormatPolicyError('path_traversal', 'entry.path')
  }
  return resolved.join('/')
}

export function validateContainerEntries(
  entries: readonly ContainerEntryMeta[],
  budget: FormatBudget,
  tracker: BudgetTracker = createBudgetTracker(budget),
): { ok: true; metrics: FormatMetrics } | { ok: false; code: FormatPolicyErrorCode; location: string; metrics: FormatMetrics } {
  const startedAt = Date.now()
  const seen = new Set<string>()
  try {
    for (let i = 0; i < entries.length; i += 1) {
      const entry = entries[i]
      const loc = `entry[${i}]`
      if (entry.corrupted) {
        throw new FormatPolicyError('corrupted_entry', loc)
      }
      const normalized = normalizeArchivePath(entry.name)
      if (seen.has(normalized)) {
        throw new FormatPolicyError('duplicate_entry', loc)
      }
      seen.add(normalized)

      if (entry.isNestedContainer && budget.nesting === 0) {
        throw new FormatPolicyError('nested_container_forbidden', loc)
      }
      if (entry.hasExternalLoad) {
        throw new FormatPolicyError('external_load_forbidden', loc)
      }
      if (entry.hasActiveContent) {
        throw new FormatPolicyError('active_content_forbidden', loc)
      }
      if (entry.hasXmlExternalEntity) {
        throw new FormatPolicyError('xml_external_entity_forbidden', loc)
      }
      if (entry.declaredBytes !== entry.actualBytes) {
        throw new FormatPolicyError('size_mismatch', loc)
      }
      tracker.addPart(loc)
      tracker.addPartBytes(entry.actualBytes, loc)
      tracker.addExpandedBytes(entry.actualBytes, loc)
    }
    return {
      ok: true,
      metrics: {
        formatType: 'ooxml',
        durationMs: Date.now() - startedAt,
        peakMemoryBytes: tracker.snapshot().peakMemoryBytes,
        reasonCode: 'ok',
      },
    }
  } catch (err) {
    if (err instanceof FormatPolicyError) {
      return {
        ok: false,
        code: err.code,
        location: err.location,
        metrics: {
          formatType: 'ooxml',
          durationMs: Date.now() - startedAt,
          peakMemoryBytes: tracker.snapshot().peakMemoryBytes,
          reasonCode: err.code,
        },
      }
    }
    throw err
  }
}

export interface BudgetReader {
  readNext(): Uint8Array | null
  readonly bytesRead: number
}

export function createTestReader(
  chunks: readonly Uint8Array[],
  budget: FormatBudget,
  options?: { signal?: AbortSignal; tracker?: BudgetTracker },
): BudgetReader {
  const tracker = options?.tracker ?? createBudgetTracker(budget, { signal: options?.signal })
  let index = 0
  let totalRead = 0

  return {
    get bytesRead(): number {
      return totalRead
    },
    readNext(): Uint8Array | null {
      if (tracker.signal.aborted) {
        throw new FormatPolicyError('aborted', 'reader')
      }
      if (index >= chunks.length) {
        return null
      }
      const chunk = chunks[index]
      index += 1
      tracker.addInputBytes(chunk.byteLength, `reader[${index - 1}]`)
      totalRead += chunk.byteLength
      return chunk
    },
  }
}

const LEGACY_LOSS_MAP: Readonly<Record<string, { severity: LossSeverity; action: LossAction }>> = {
  SHEET_STATE_UNSUPPORTED: { severity: 'blocking', action: 'block' },
  DOCX_UNKNOWN_REQUIRED_PART: { severity: 'blocking', action: 'block' },
  XLSX_UNKNOWN_REQUIRED_ELEMENT: { severity: 'blocking', action: 'block' },
  WORKER_TIMEOUT: { severity: 'blocking', action: 'block' },
  WORKER_INCOMPLETE_REPORT: { severity: 'blocking', action: 'block' },
  DOCX_MACRO_DETECTED: { severity: 'blocking', action: 'block' },
  XLSX_EXTERNAL_LINK: { severity: 'blocking', action: 'block' },
  DOCX_TRACKED_CHANGES_DROPPED: { severity: 'warning', action: 'copyWithConsent' },
  XLSX_PIVOT_CACHE_STATIC: { severity: 'warning', action: 'copyWithConsent' },
  DOCX_COMMENT_FORMATTING_LOST: { severity: 'info', action: 'info' },
  XLSX_CHART_STYLE_FALLBACK: { severity: 'info', action: 'info' },
}

export function mapLegacyLossCode(code: string): { severity: LossSeverity; action: LossAction } {
  return LEGACY_LOSS_MAP[code] ?? { severity: 'warning', action: 'copyWithConsent' }
}

export function buildLossReport(
  sourceRevision: string,
  profile: string,
  losses: readonly LossEntry[],
): LossReportV1 {
  const hasBlocking = losses.some((l) => l.severity === 'blocking' || l.action === 'block')
  const hasWarning = losses.some((l) => l.severity === 'warning')

  let allowed: FormatAllowedAction[]
  if (hasBlocking) {
    allowed = ['view', 'downloadOriginal']
  } else if (hasWarning) {
    allowed = ['view', 'downloadOriginal', 'copy']
  } else {
    allowed = ['view', 'downloadOriginal', 'copy', 'replace', 'publish']
  }

  return {
    v: FORMAT_LOSS_PROTOCOL_VERSION,
    sourceRevision,
    profile,
    losses: [...losses],
    allowed,
  }
}

export function evaluateEntryByChannel(
  channel: FormatChannel,
  entries: readonly ContainerEntryMeta[],
  budget: FormatBudget,
): {
  channel: FormatChannel
  ok: boolean
  code?: FormatPolicyErrorCode
  location?: string
  metrics: FormatMetrics
} {
  const result = validateContainerEntries(entries, budget)
  if (result.ok) {
    return {
      channel,
      ok: true,
      metrics: result.metrics,
    }
  }
  return {
    channel,
    ok: false,
    code: result.code,
    location: result.location,
    metrics: result.metrics,
  }
}
