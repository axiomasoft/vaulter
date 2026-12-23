import type { DocumentBody } from './api/types'

export interface RevisionChange {
  /** One-based top-level block in the new revision (insertion point for deletions). */
  block: number
  before: string
  after: string
  kind: 'text' | 'structure'
  blockId?: string | null
}

export interface HistoryEditRange {
  unit: 'text' | 'node'
  path: number[]
  offset: number
  insert: number
  remove: number
  format: number
  block_id?: string
}

export interface HistoryEditItem {
  actor: string
  at: string
  revision_id?: string
  ranges: HistoryEditRange[]
  truncated: boolean
  ai_assisted?: boolean
}

export interface HistoryEditEvidence {
  items: HistoryEditItem[]
  truncated: boolean
  epochChanged?: boolean
  missingRevisions?: boolean
}

export interface HistoryReviewPinMeta {
  revisionId: string
  number?: number
  pinnedAt?: string
  pinnedBy?: string | null
  reason?: string | null
}

export interface HistoryLastSeenState {
  revisionId: string | null
  number: number | null
  seenAt?: string | null
}

export interface HistoryTargetRef {
  revisionId?: string | null
  blockId?: string | null
  changeKey?: string | null
  fallbackQuote?: string | null
}

export interface HistoryTargetResolution {
  status: 'opened' | 'pending_checkpoint' | 'unavailable'
  changeKey?: string | null
  blockId?: string | null
  reason?: string
}

function text(node: unknown): string {
  if (!node || typeof node !== 'object') return ''
  if ('text' in node && typeof node.text === 'string') return node.text
  if ('type' in node && node.type === 'hardBreak') return '\n'
  if (!('content' in node) || !Array.isArray(node.content)) return ''
  const inline = 'type' in node && (node.type === 'paragraph' || node.type === 'heading')
  return node.content.map(text).join(inline ? '' : '\n')
}

function blocks(body: DocumentBody): Record<string, unknown>[] {
  if (Array.isArray(body) || body.type !== 'doc' || !Array.isArray(body.content))
    throw new TypeError('Expected a rich text document')
  return body.content as Record<string, unknown>[]
}

function blockIdOf(node: Record<string, unknown> | undefined): string | null {
  const id = (node?.attrs as Record<string, unknown> | undefined)?.blockId
  return typeof id === 'string' && id !== '' ? id : null
}

/**
 * Compare TipTap checkpoints as inert text. Aligns unique blockIds first, then
 * unchanged leading and trailing blocks, preserving formatting and structural edits.
 */
export function compareDocumentRevisions(previous: DocumentBody | null, current: DocumentBody): RevisionChange[] {
  const a = previous === null ? [] : blocks(previous)
  const b = blocks(current)
  const changes: RevisionChange[] = []
  const byId = (list: Record<string, unknown>[]) => {
    const map = new Map<string, number | null>()
    list.forEach((n, i) => {
      const id = blockIdOf(n)
      if (id) map.set(id, map.has(id) ? null : i)
    })
    return map
  }
  const idsA = byId(a)
  const idsB = byId(b)
  const matchedA = new Set<number>()
  const matchedB = new Set<number>()
  const eq = (x: unknown, y: unknown) => JSON.stringify(x) === JSON.stringify(y)
  for (const [id, i] of idsA) {
    const j = idsB.get(id)
    if (i === null || j == null) continue
    matchedA.add(i)
    matchedB.add(j)
    if (!eq(a[i], b[j])) {
      const before = text(a[i])
      const after = text(b[j])
      changes.push({ block: j + 1, before, after, kind: before === after ? 'structure' : 'text', blockId: id })
    }
  }
  const remA = a.map((n, i) => ({ n, i })).filter(x => !matchedA.has(x.i))
  const remB = b.map((n, i) => ({ n, i })).filter(x => !matchedB.has(x.i))
  let left = 0
  let endA = remA.length
  let endB = remB.length
  while (left < endA && left < endB && eq(remA[left].n, remB[left].n)) left++
  while (left < endA && left < endB && eq(remA[endA - 1].n, remB[endB - 1].n)) {
    endA--
    endB--
  }
  for (let i = left; i < Math.max(endA, endB); i++) {
    if (i < endA && i < endB && eq(remA[i].n, remB[i].n)) continue
    const na = i < endA ? remA[i] : undefined
    const nb = i < endB ? remB[i] : undefined
    const before = na ? text(na.n) : ''
    const after = nb ? text(nb.n) : ''
    changes.push({
      block: nb ? nb.i + 1 : Math.min(remB[Math.min(i, remB.length - 1)]?.i ?? b.length, b.length) + 1,
      before,
      after,
      kind: before === after ? 'structure' : 'text',
      blockId: blockIdOf(nb?.n) ?? blockIdOf(na?.n),
    })
  }
  return changes.sort((x, y) => x.block - y.block)
}
