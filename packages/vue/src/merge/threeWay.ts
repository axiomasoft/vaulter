import {
  applyTextEdits,
  computeTextEdit,
  editAfter,
  editsConflict,
  isValidUtf16Range,
  marksEqual,
  mergeMarks,
  rangeOverlapsEdit,
  shiftMarks,
  shiftOffset,
  type AnchorTuple,
  type MarkTuple,
  type TextEditRange,
} from './inlineRanges'

export interface MergeBlock {
  id: string | null
  text: string
  marks?: MarkTuple[]
  breaks?: number[]
}

export interface MergeSnapshot {
  blocks: MergeBlock[]
  anchors?: AnchorTuple[]
  suggestions?: AnchorTuple[]
  generation?: number
  writeMode?: string
  pending?: boolean
  format?: string
  origin?: string | null
  coverage?: 'complete' | 'partial' | 'blocked'
  projection?: string
  signed?: boolean
  layout?: string
  workspaceId?: string
  canEdit?: boolean
  protocol?: string
  schemaVersion?: number
}

export interface MergeConflict {
  code: string
  blockId?: string | null
}

export interface MergeLoss {
  code: string
  location: string
  severity: 'info' | 'warning' | 'blocking'
  action: 'degraded' | 'blocked' | 'dropped'
}

export type MergeDecision = 'merge' | 'conflict' | 'noop' | 'blocked' | 'copy'

export interface MergeResult {
  decision: MergeDecision
  reason?: string
  artifact?: 'rebuild_copy'
  candidate?: { blocks: MergeBlock[] }
  anchors?: AnchorTuple[]
  detached?: string[]
  suggestions?: AnchorTuple[]
  conflicts: MergeConflict[]
  losses: MergeLoss[]
}

function blocksEqual(a: readonly MergeBlock[], b: readonly MergeBlock[]): boolean {
  if (a.length !== b.length) return false
  for (let i = 0; i < a.length; i++) {
    const ba = a[i]!
    const bb = b[i]!
    if (ba.id !== bb.id || ba.text !== bb.text) return false
    if (!marksEqual(ba.marks ?? [], bb.marks ?? [])) return false
  }
  return true
}

function cloneBlock(b: MergeBlock): MergeBlock {
  const out: MergeBlock = { id: b.id, text: b.text }
  if (b.marks !== undefined) out.marks = b.marks.map(m => [m[0], m[1], m[2]])
  if (b.breaks !== undefined) out.breaks = [...b.breaks]
  return out
}

function indexBlocks(blocks: readonly MergeBlock[]): { map: Map<string, MergeBlock>; order: string[]; duplicate: boolean; unmapped: boolean } {
  const map = new Map<string, MergeBlock>()
  const order: string[] = []
  let duplicate = false
  let unmapped = false
  for (const b of blocks) {
    if (b.id === null || b.id === undefined || b.id === '') {
      unmapped = true
      continue
    }
    if (map.has(b.id)) {
      duplicate = true
      continue
    }
    map.set(b.id, b)
    order.push(b.id)
  }
  return { map, order, duplicate, unmapped }
}

function conflict(code: string, blockId?: string | null): MergeResult {
  return {
    decision: 'conflict',
    reason: code,
    conflicts: [blockId !== undefined ? { code, blockId } : { code }],
    losses: [],
  }
}

function blocked(reason: string, losses: MergeLoss[] = []): MergeResult {
  return { decision: 'blocked', reason, conflicts: [], losses }
}

function copy(reason: string, losses: MergeLoss[] = []): MergeResult {
  return { decision: 'copy', reason, conflicts: [], losses }
}

function gapInserts(baseOrder: readonly string[], targetOrder: readonly string[]): Map<number, string[]> {
  const baseSet = new Set(baseOrder)
  const basePos = new Map(baseOrder.map((id, idx) => [id, idx]))
  const gaps = new Map<number, string[]>()
  let lastBaseIdx = -1
  for (const id of targetOrder) {
    if (baseSet.has(id)) {
      lastBaseIdx = basePos.get(id)!
    } else {
      const gap = lastBaseIdx + 1
      const list = gaps.get(gap) ?? []
      list.push(id)
      gaps.set(gap, list)
    }
  }
  return gaps
}

function relativeOrderChanged(baseOrder: readonly string[], targetOrder: readonly string[]): boolean {
  const baseSet = new Set(baseOrder)
  const targetSet = new Set(targetOrder)
  const bFiltered = baseOrder.filter(id => targetSet.has(id))
  const tFiltered = targetOrder.filter(id => baseSet.has(id))
  if (bFiltered.length !== tFiltered.length) return true
  return bFiltered.some((id, i) => id !== tFiltered[i])
}

/**
 * Pure three-way merge for structured block documents.
 * Never mutates `base`, `local`, or `remote`.
 */
export function mergeDocuments(
  base: MergeSnapshot | null | undefined,
  local: MergeSnapshot,
  remote: MergeSnapshot,
): MergeResult {
  // 1. Pre-flight guards: base availability, scope, permissions, protocol, schema, generation.
  if (remote.canEdit === false) return blocked('permission_denied')
  if (remote.workspaceId !== undefined && base?.workspaceId !== remote.workspaceId) return blocked('scope_mismatch')
  if (remote.protocol === 'yjs' || remote.writeMode === 'journal') return blocked('requires_live_owner')
  if (remote.pending === true) return blocked('pending_checkpoint')
  if (remote.schemaVersion !== undefined && remote.schemaVersion > 2) return copy('unsupported_schema')
  if (!base) return copy('base_unavailable')
  if (remote.generation !== undefined && remote.generation !== (base.generation ?? 1)) {
    return conflict('generation_changed')
  }

  // 2. DOCX guards.
  const isDocx = base.format === 'docx' || local.format === 'docx' || remote.format === 'docx'
  if (isDocx) {
    if (local.origin === null || remote.origin === null || (base.origin !== undefined && local.origin !== base.origin)) {
      return copy('unmapped_origin')
    }
    if (local.coverage === 'blocked' || remote.coverage === 'blocked') {
      return blocked('unsafe_import', [{ code: 'DOCX_BLOCKED', location: 'document', severity: 'blocking', action: 'blocked' }])
    }
    if (local.coverage === 'partial' || remote.coverage === 'partial') {
      return copy('partial_import', [{ code: 'DOCX_PARTIAL', location: 'document', severity: 'warning', action: 'degraded' }])
    }
    if (
      (local.projection !== undefined && local.projection !== (base.projection ?? 'original')) ||
      (remote.projection !== undefined && remote.projection !== (base.projection ?? 'original'))
    ) {
      return conflict('projection_mismatch')
    }
    if (local.signed === true || remote.signed === true) {
      return copy('signed_package')
    }
  }

  // 3. Container/layout guard.
  const baseLayout = base.layout
  if (
    (local.layout !== undefined && local.layout !== baseLayout) ||
    (remote.layout !== undefined && remote.layout !== baseLayout)
  ) {
    return conflict('container_changed')
  }

  // 4. Block identity indexing.
  const bIdx = indexBlocks(base.blocks)
  const lIdx = indexBlocks(local.blocks)
  const rIdx = indexBlocks(remote.blocks)
  if (bIdx.duplicate || lIdx.duplicate || rIdx.duplicate) return blocked('duplicate_id')
  if (bIdx.unmapped || lIdx.unmapped || rIdx.unmapped) return copy('unmapped_identity')

  // 5. Check no-op cases.
  const localChanged = !blocksEqual(base.blocks, local.blocks)
  const remoteChanged = !blocksEqual(base.blocks, remote.blocks)
  if (!localChanged || blocksEqual(local.blocks, remote.blocks)) {
    return { decision: 'noop', reason: 'already_current', conflicts: [], losses: [] }
  }

  // 6. UTF-16 validity check for marks.
  for (const snap of [base, local, remote]) {
    for (const block of snap.blocks) {
      for (const mark of block.marks ?? []) {
        if (!isValidUtf16Range(block.text, mark[0], mark[1])) {
          return blocked('invalid_utf16')
        }
      }
    }
  }

  // 7. Ordering and gap checks.
  const localReordered = relativeOrderChanged(bIdx.order, lIdx.order)
  const remoteReordered = relativeOrderChanged(bIdx.order, rIdx.order)
  if (localReordered && remoteReordered) {
    return conflict('order_changed')
  }

  const localGaps = gapInserts(bIdx.order, lIdx.order)
  const remoteGaps = gapInserts(bIdx.order, rIdx.order)
  for (const gap of localGaps.keys()) {
    if (remoteGaps.has(gap)) {
      return conflict('same_gap')
    }
  }

  // 8. Merge individual blocks and track edits for anchors/suggestions.
  const mergedMap = new Map<string, MergeBlock>()
  const localEditsByBlock = new Map<string, TextEditRange[]>()
  const remoteEditsByBlock = new Map<string, TextEditRange[]>()
  const deletedBlocks = new Set<string>()

  const allIds = new Set([...bIdx.order, ...lIdx.order, ...rIdx.order])
  for (const id of allIds) {
    const bb = bIdx.map.get(id)
    const lb = lIdx.map.get(id)
    const rb = rIdx.map.get(id)

    if (!bb) {
      const added = lb ?? rb
      if (added) mergedMap.set(id, cloneBlock(added))
      continue
    }

    if (!lb && !rb) {
      deletedBlocks.add(id)
      continue
    }

    if (!lb && rb) {
      if (rb.text !== bb.text || !marksEqual(rb.marks ?? [], bb.marks ?? [])) {
        return conflict('delete_edit', id)
      }
      deletedBlocks.add(id)
      continue
    }

    if (lb && !rb) {
      if (lb.text !== bb.text || !marksEqual(lb.marks ?? [], bb.marks ?? [])) {
        return conflict('delete_edit', id)
      }
      deletedBlocks.add(id)
      continue
    }

    const lBlock = lb!
    const rBlock = rb!

    const lDiff = computeTextEdit(bb.text, lBlock.text)
    const rDiff = computeTextEdit(bb.text, rBlock.text)

    if (lDiff.ambiguous && rDiff.changed) {
      return conflict('ambiguous_alignment', id)
    }
    if (rDiff.ambiguous && lDiff.changed) {
      return conflict('ambiguous_alignment', id)
    }

    const lMarks = lBlock.marks ?? []
    const rMarks = rBlock.marks ?? []
    const bMarks = bb.marks ?? []
    const lMarksChanged = !marksEqual(bMarks, lMarks)
    const rMarksChanged = !marksEqual(bMarks, rMarks)

    let mergedText = bb.text
    const blockLocalEdits: TextEditRange[] = []
    const blockRemoteEdits: TextEditRange[] = []

    if (lDiff.edit && rDiff.edit) {
      const code = editsConflict(lDiff.edit, rDiff.edit)
      if (code !== null) {
        return conflict(code, id)
      }
      mergedText = applyTextEdits(bb.text, [lDiff.edit, rDiff.edit])
      blockLocalEdits.push(lDiff.edit)
      blockRemoteEdits.push(rDiff.edit)
    } else if (lDiff.edit) {
      mergedText = lBlock.text
      blockLocalEdits.push(lDiff.edit)
    } else if (rDiff.edit) {
      mergedText = rBlock.text
      blockRemoteEdits.push(rDiff.edit)
    }

    if (blockLocalEdits.length > 0) localEditsByBlock.set(id, blockLocalEdits)
    if (blockRemoteEdits.length > 0) remoteEditsByBlock.set(id, blockRemoteEdits)

    const out: MergeBlock = { id, text: mergedText }
    if (lMarksChanged || rMarksChanged || bb.marks !== undefined) {
      const remoteInLocal = editAfter(rDiff.edit, lDiff.edit)
      const localInRemote = editAfter(lDiff.edit, rDiff.edit)
      const localMarks = shiftMarks(lMarks, remoteInLocal, lMarksChanged)
      const remoteMarks = shiftMarks(rMarks, localInRemote, rMarksChanged)
      if (!localMarks || !remoteMarks) return conflict('mark_text_overlap', id)

      const baseMarks = shiftMarks(bMarks, lDiff.edit)
      out.marks = mergeMarks(shiftMarks(baseMarks, remoteInLocal), localMarks, remoteMarks)
    }
    if (bb.breaks !== undefined || lBlock.breaks !== undefined || rBlock.breaks !== undefined) {
      out.breaks = [...(lBlock.breaks ?? rBlock.breaks ?? bb.breaks ?? [])]
    }
    mergedMap.set(id, out)
  }

  for (const [id, block] of mergedMap) {
    for (const [start, end] of block.marks ?? []) {
      if (start >= end || !isValidUtf16Range(block.text, start, end)) {
        return conflict('mark_text_overlap', id)
      }
    }
  }

  // 9. Reconcile suggestions (review overlap check).
  const suggestionsOut: AnchorTuple[] = []
  for (const sug of remote.suggestions ?? []) {
    const [sugId, blockId, start, end] = sug
    const lEdits = localEditsByBlock.get(blockId) ?? []
    for (const edit of lEdits) {
      if (rangeOverlapsEdit(start, end, edit)) {
        return conflict('review_overlap', blockId)
      }
    }
    if (deletedBlocks.has(blockId)) {
      return conflict('review_overlap', blockId)
    }
    suggestionsOut.push([sugId, blockId, shiftOffset(start, lEdits), shiftOffset(end, lEdits)])
  }

  // 10. Reconcile anchors (shift or detach).
  const anchorsOut: AnchorTuple[] = []
  const detached: string[] = []
  for (const anchor of remote.anchors ?? []) {
    const [anchorId, blockId, start, end] = anchor
    if (deletedBlocks.has(blockId)) {
      detached.push(anchorId)
      continue
    }
    const lEdits = localEditsByBlock.get(blockId) ?? []
    anchorsOut.push([anchorId, blockId, shiftOffset(start, lEdits), shiftOffset(end, lEdits)])
  }

  // 11. Assemble final block order.
  const baseOrderToUse = localReordered ? lIdx.order : remoteReordered ? rIdx.order : bIdx.order
  const finalBlocks: MergeBlock[] = []
  for (let i = 0; i < baseOrderToUse.length; i++) {
    const id = baseOrderToUse[i]!
    if (!localReordered && !remoteReordered) {
      for (const insId of localGaps.get(i) ?? []) {
        const blk = mergedMap.get(insId)
        if (blk) finalBlocks.push(blk)
      }
      for (const insId of remoteGaps.get(i) ?? []) {
        const blk = mergedMap.get(insId)
        if (blk) finalBlocks.push(blk)
      }
    }
    const blk = mergedMap.get(id)
    if (blk) finalBlocks.push(blk)
  }
  if (!localReordered && !remoteReordered) {
    const endIdx = baseOrderToUse.length
    for (const insId of localGaps.get(endIdx) ?? []) {
      const blk = mergedMap.get(insId)
      if (blk) finalBlocks.push(blk)
    }
    for (const insId of remoteGaps.get(endIdx) ?? []) {
      const blk = mergedMap.get(insId)
      if (blk) finalBlocks.push(blk)
    }
  }

  const result: MergeResult = {
    decision: 'merge',
    candidate: { blocks: finalBlocks },
    conflicts: [],
    losses: [],
  }
  if (isDocx) result.artifact = 'rebuild_copy'
  if (remote.anchors !== undefined) {
    if (anchorsOut.length > 0) result.anchors = anchorsOut
    if (detached.length > 0) result.detached = detached
  }
  if (remote.suggestions !== undefined && suggestionsOut.length > 0) {
    result.suggestions = suggestionsOut
  }
  void remoteChanged
  return result
}
