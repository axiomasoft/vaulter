export type MarkTuple = [number, number, string]
export type AnchorTuple = [string, string, number, number]

export interface TextEditRange {
  start: number
  end: number
  inserted: string
}

export interface TextDiffResult {
  changed: boolean
  edit: TextEditRange | null
  ambiguous: boolean
}

/**
 * Returns true if the UTF-16 offset falls between a high surrogate (0xD800-0xDBFF)
 * and a low surrogate (0xDC00-0xDFFF).
 */
export function isSurrogatePairSplit(text: string, offset: number): boolean {
  if (offset <= 0 || offset >= text.length) {
    return false
  }
  const prev = text.charCodeAt(offset - 1)
  const curr = text.charCodeAt(offset)
  return prev >= 0xd800 && prev <= 0xdbff && curr >= 0xdc00 && curr <= 0xdfff
}

export function isValidUtf16Range(text: string, start: number, end: number): boolean {
  if (!Number.isInteger(start) || !Number.isInteger(end)) {
    return false
  }
  if (start < 0 || end < start || end > text.length) {
    return false
  }
  return !isSurrogatePairSplit(text, start) && !isSurrogatePairSplit(text, end)
}

/**
 * Computes the minimal single-span UTF-16 edit transforming `base` into `target`.
 * Detects ambiguity when the shared prefix and suffix overlap on repeated characters
 * (e.g. "aaa" -> "aa").
 */
export function computeTextEdit(base: string, target: string): TextDiffResult {
  if (base === target) {
    return { changed: false, edit: null, ambiguous: false }
  }

  let prefix = 0
  const maxPrefix = Math.min(base.length, target.length)
  while (prefix < maxPrefix && base.charCodeAt(prefix) === target.charCodeAt(prefix)) {
    prefix += 1
  }

  let suffix = 0
  const maxSuffix = Math.min(base.length - prefix, target.length - prefix)
  while (
    suffix < maxSuffix &&
    base.charCodeAt(base.length - 1 - suffix) === target.charCodeAt(target.length - 1 - suffix)
  ) {
    suffix += 1
  }

  const end = base.length - suffix
  const inserted = target.slice(prefix, target.length - suffix)

  // Ambiguous deletion/replacement inside a repeated run (e.g., "aaa" -> "aa").
  let ambiguous = false
  if (inserted.length === 0 && end > prefix) {
    const deleted = base.slice(prefix, end)
    if (
      (prefix > 0 && base.charCodeAt(prefix - 1) === deleted.charCodeAt(0)) ||
      (end < base.length && base.charCodeAt(end) === deleted.charCodeAt(deleted.length - 1))
    ) {
      ambiguous = true
    }
  }

  return {
    changed: true,
    edit: { start: prefix, end, inserted },
    ambiguous,
  }
}

export function applyTextEdits(base: string, edits: readonly TextEditRange[]): string {
  const sorted = [...edits].sort((a, b) => a.start - b.start || a.end - b.end)
  let result = ''
  let cursor = 0
  for (const edit of sorted) {
    result += base.slice(cursor, edit.start) + edit.inserted
    cursor = edit.end
  }
  return result + base.slice(cursor)
}

export function shiftOffset(offset: number, edits: readonly TextEditRange[], includeEqual = false): number {
  let delta = 0
  for (const edit of edits) {
    if (edit.end < offset || (includeEqual && edit.end === offset)) {
      delta += edit.inserted.length - (edit.end - edit.start)
    }
  }
  return offset + delta
}

export function editsConflict(
  local: TextEditRange,
  remote: TextEditRange,
): 'text_overlap' | 'same_gap' | 'boundary_insert' | null {
  const localInsert = local.start === local.end
  const remoteInsert = remote.start === remote.end

  if (localInsert && remoteInsert) {
    return local.start === remote.start ? 'same_gap' : null
  }

  if (localInsert || remoteInsert) {
    const ins = localInsert ? local : remote
    const span = localInsert ? remote : local
    if (ins.start >= span.start && ins.start <= span.end) {
      return 'boundary_insert'
    }
    return null
  }

  // Two non-empty spans overlap if their half-open intervals intersect.
  if (local.start < remote.end && remote.start < local.end) {
    return 'text_overlap'
  }
  return null
}

export function rangeOverlapsEdit(start: number, end: number, edit: TextEditRange): boolean {
  if (edit.start === edit.end) {
    return edit.start > start && edit.start < end
  }
  return edit.start < end && start < edit.end
}

// Express a disjoint base edit in the other snapshot's coordinates.
export function editAfter(edit: TextEditRange | null, other: TextEditRange | null): TextEditRange | null {
  if (!edit || !other || other.end > edit.start) return edit
  const delta = other.inserted.length - (other.end - other.start)
  return { ...edit, start: edit.start + delta, end: edit.end + delta }
}

export function shiftMarks(marks: readonly MarkTuple[], edit: TextEditRange | null): readonly MarkTuple[]
export function shiftMarks(marks: readonly MarkTuple[], edit: TextEditRange | null, rejectOverlap: boolean): readonly MarkTuple[] | null
export function shiftMarks(
  marks: readonly MarkTuple[],
  edit: TextEditRange | null,
  rejectOverlap = false,
): readonly MarkTuple[] | null {
  if (!edit) return marks
  const result: MarkTuple[] = []
  for (const [start, end, type] of marks) {
    if (rejectOverlap && rangeOverlapsEdit(start, end, edit)) return null
    // Keep insertions at either boundary outside the marked text.
    result.push([
      shiftOffset(start, [edit], true),
      shiftOffset(end, [edit], edit.start !== edit.end),
      type,
    ])
  }
  return result
}

export function mergeMarks(
  baseMarks: readonly MarkTuple[],
  localMarks: readonly MarkTuple[],
  remoteMarks: readonly MarkTuple[],
): MarkTuple[] {
  const key = (m: MarkTuple): string => `${m[0]}:${m[1]}:${m[2]}`
  const baseSet = new Set(baseMarks.map(key))
  const remoteSet = new Set(remoteMarks.map(key))
  const seen = new Set<string>()
  const result: MarkTuple[] = []

  const add = (m: MarkTuple): void => {
    const k = key(m)
    if (!seen.has(k)) {
      seen.add(k)
      result.push([m[0], m[1], m[2]])
    }
  }

  for (const m of localMarks) {
    if (!baseSet.has(key(m)) || remoteSet.has(key(m))) add(m)
  }
  for (const m of remoteMarks) {
    if (!baseSet.has(key(m))) {
      add(m)
    }
  }
  return result
}

export function marksEqual(a: readonly MarkTuple[], b: readonly MarkTuple[]): boolean {
  if (a.length !== b.length) return false
  const sortedA = [...a].map(m => `${m[0]}:${m[1]}:${m[2]}`).sort()
  const sortedB = [...b].map(m => `${m[0]}:${m[1]}:${m[2]}`).sort()
  return sortedA.every((v, i) => v === sortedB[i])
}
