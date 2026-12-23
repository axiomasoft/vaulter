import type { DocumentBody } from './api/types'

export interface RevisionChange {
  /** One-based top-level block in the new revision (insertion point for deletions). */
  block: number
  before: string
  after: string
  kind: 'text' | 'structure'
}

function text(node: unknown): string {
  if (!node || typeof node !== 'object') return ''
  if ('text' in node && typeof node.text === 'string') return node.text
  if ('type' in node && node.type === 'hardBreak') return '\n'
  if (!('content' in node) || !Array.isArray(node.content)) return ''
  const inline = 'type' in node && (node.type === 'paragraph' || node.type === 'heading')
  return node.content.map(text).join(inline ? '' : '\n')
}

function blocks(body: DocumentBody): unknown[] {
  if (Array.isArray(body) || body.type !== 'doc' || !Array.isArray(body.content))
    throw new TypeError('Expected a rich text document')
  return body.content
}

/**
 * Compare TipTap checkpoints as inert text. Unchanged leading and trailing blocks
 * align insertions and deletions without a quadratic matrix for long documents.
 * Never attribute edits to a participant inferred from presence.
 */
export function compareDocumentRevisions(previous: DocumentBody | null, current: DocumentBody): RevisionChange[] {
  const a = previous === null ? [] : blocks(previous)
  const b = blocks(current)
  const changes: RevisionChange[] = []
  let left = 0
  let endA = a.length
  let endB = b.length
  const equal = (i: number, j: number) => JSON.stringify(a[i]) === JSON.stringify(b[j])
  while (left < endA && left < endB && equal(left, left)) left++
  while (left < endA && left < endB && equal(endA - 1, endB - 1)) {
    endA--
    endB--
  }
  for (let i = left; i < Math.max(endA, endB); i++) {
    if (i < endA && i < endB && equal(i, i)) continue
    const before = i < endA ? text(a[i]) : ''
    const after = i < endB ? text(b[i]) : ''
    changes.push({ block: Math.min(i, endB) + 1, before, after, kind: before === after ? 'structure' : 'text' })
  }
  return changes
}
