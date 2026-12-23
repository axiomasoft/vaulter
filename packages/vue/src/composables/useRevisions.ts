import type { VaulterClient } from '../api/client'
import { ref, shallowRef, type Ref, type ShallowRef } from 'vue'
import { compareDocumentRevisions, type RevisionChange } from '../revisionChanges'
import { useVaulterClient } from './useVaulterClient'
import { createListGuard } from './listGuard'
import type { DocumentContent, DocumentRevision, DocumentRevisionWithContent, IfMatch, NodeId, PageMeta } from '../api/types'

export interface RevisionPairResult {
  from: DocumentRevisionWithContent | null
  to: DocumentRevisionWithContent
  fromMeta: DocumentRevision | null
  toMeta: DocumentRevision
  baseUnavailable: boolean
  changes: RevisionChange[]
}

export interface UseRevisionsReturn {
  revisions: ShallowRef<DocumentRevision[]>
  cursor: ShallowRef<PageMeta | null>
  loading: Ref<boolean>
  error: Ref<unknown>
  list: () => Promise<DocumentRevision[]>
  loadMore: () => Promise<DocumentRevision[]>
  /** Compare a listed rich text checkpoint to its preceding available checkpoint. */
  changes: (revisionId: string) => Promise<{ snapshot: DocumentRevisionWithContent, previous: DocumentRevision | null, changes: RevisionChange[] }>
  /** Compare any two listed rich text checkpoints (or single preview when `fromRevisionId` is null). */
  comparePair: (fromRevisionId: string | null, toRevisionId: string) => Promise<RevisionPairResult>
  clearCache: () => void
  /** Snapshot the current content as a (named) revision. */
  snapshot: (options?: { label?: string | null, keepForever?: boolean }) => Promise<DocumentRevision>
  setRetention: (revisionId: string, keepForever: boolean) => Promise<DocumentRevision>
  /**
   * Make a revision the current content. Needs the ETag of the content being replaced
   * (`useDocument().head.etag`): restoring over somebody else's newer save answers 412.
   */
  restore: (revisionId: string, options: IfMatch) => Promise<DocumentContent>
}

const MAX_CACHE_ENTRIES = 24

function isAccessDenied(caught: unknown): boolean {
  const status = (caught as { status?: number })?.status
  return status === 401 || status === 403 || status === 404 || status === 410
}

/** Reactive revision history of a document node. */
export function useRevisions(nodeId: NodeId, client: VaulterClient = useVaulterClient()): UseRevisionsReturn {
  const revisions = shallowRef<DocumentRevision[]>([])
  const cursor = shallowRef<PageMeta | null>(null)
  const loading = ref(false)
  const error = ref<unknown>(null)
  const guard = createListGuard()
  const cache = new Map<string, DocumentRevisionWithContent>()

  let epoch = 0
  function clearCache(): void {
    epoch++
    cache.clear()
  }

  async function findListed(id: string): Promise<DocumentRevision | null> {
    const visited = new Set<string>()
    let found = revisions.value.find(row => row.id === id)
    while (!found && cursor.value?.next_cursor) {
      const before = cursor.value.next_cursor
      if (visited.has(before)) throw new Error('Repeated revision cursor')
      visited.add(before)
      await loadMore()
      found = revisions.value.find(row => row.id === id)
      if (cursor.value?.next_cursor === before) break
    }
    return found ?? null
  }

  async function read(row: DocumentRevision, expectedType: string): Promise<DocumentRevisionWithContent> {
    const ticket = epoch
    const key = `${nodeId}:${row.id}:${row.content_hash}`
    const cached = cache.get(key)
    if (cached) return cached
    let result: DocumentRevisionWithContent
    try {
      result = await client.documents.revision(nodeId, row.id)
    } catch (caught) {
      if (isAccessDenied(caught)) clearCache()
      throw caught
    }
    if (ticket !== epoch) throw new Error('Revision access changed')
    if (result.number !== row.number || result.collab_epoch !== row.collab_epoch || result.id !== row.id || result.content_hash !== row.content_hash || result.type !== expectedType)
      throw new Error('Unexpected revision')
    if (cache.size >= MAX_CACHE_ENTRIES) {
      const firstKey = cache.keys().next().value
      if (firstKey !== undefined) cache.delete(firstKey)
    }
    cache.set(key, result)
    return result
  }

  async function list(): Promise<DocumentRevision[]> {
    const token = guard.begin()
    loading.value = true
    error.value = null
    try {
      const page = await client.documents.revisions(nodeId)
      if (guard.isCurrent(token)) {
        clearCache()
        revisions.value = page.data
        cursor.value = page.meta
      }
      return revisions.value
    } catch (caught) {
      if (isAccessDenied(caught)) clearCache()
      if (guard.isCurrent(token)) {
        error.value = caught
      }
      throw caught
    } finally {
      loading.value = !guard.end()
    }
  }

  let pendingPage: Promise<DocumentRevision[]> | undefined
  function loadMore(): Promise<DocumentRevision[]> {
    return pendingPage ??= fetchMore().finally(() => { pendingPage = undefined })
  }

  async function fetchMore(): Promise<DocumentRevision[]> {
    const next = cursor.value?.next_cursor
    const token = next == null ? null : guard.beginMore()
    if (next == null || token === null) {
      return revisions.value
    }
    try {
      error.value = null
      const page = await client.documents.revisions(nodeId, { cursor: next })
      if (guard.isCurrent(token)) {
        const seen = new Set(revisions.value.map(r => r.id))
        revisions.value = [...revisions.value, ...page.data.filter(r => !seen.has(r.id))]
        cursor.value = page.meta
      }
      return revisions.value
    } catch (caught) {
      if (isAccessDenied(caught)) clearCache()
      if (guard.isCurrent(token)) {
        error.value = caught
      }
      throw caught
    } finally {
      guard.endMore()
    }
  }

  async function comparePair(fromRevisionId: string | null, toRevisionId: string): Promise<RevisionPairResult> {
    const ticket = epoch
    const toMeta = await findListed(toRevisionId)
    if (!toMeta || toMeta.type !== 'vaulter/rich-text') throw new TypeError('Expected a listed rich text revision')
    let fromMeta: DocumentRevision | null = null
    let baseUnavailable = false
    if (fromRevisionId !== null && fromRevisionId !== toRevisionId) {
      fromMeta = await findListed(fromRevisionId)
      if (!fromMeta || fromMeta.type !== toMeta.type) {
        baseUnavailable = true
        fromMeta = null
      }
    }
    if (ticket !== epoch) throw new Error('Revision access changed')
    const to = await read(toMeta, toMeta.type)
    let from: DocumentRevisionWithContent | null = null
    if (fromMeta) {
      try {
        from = await read(fromMeta, toMeta.type)
      } catch (caught) {
        if (!isAccessDenied(caught) || (caught as { status?: number })?.status === 401) throw caught
        baseUnavailable = true
        fromMeta = null
      }
    }
    return {
      from,
      to,
      fromMeta,
      toMeta,
      baseUnavailable,
      changes: from ? compareDocumentRevisions(from.content, to.content) : [],
    }
  }

  async function changes(revisionId: string) {
    const index = revisions.value.findIndex(row => row.id === revisionId)
    const current = revisions.value[index]
    if (!current || current.type !== 'vaulter/rich-text') throw new TypeError('Expected a listed rich text revision')
    if (index + 1 === revisions.value.length && cursor.value?.next_cursor) await loadMore()
    if (current !== revisions.value[index]) throw new Error('Revision list changed')
    const previous = revisions.value[index + 1] ?? null
    if (previous && previous.number >= current.number) throw new Error('Missing earlier revision')
    const [before, after] = await Promise.all([previous ? read(previous, current.type) : null, read(current, current.type)])
    return { snapshot: after, previous, changes: compareDocumentRevisions(before?.content ?? null, after.content) }
  }

  async function snapshot(options?: { label?: string | null, keepForever?: boolean }): Promise<DocumentRevision> {
    const created = await client.documents.snapshot(nodeId, options)
    guard.invalidate()
    revisions.value = [created, ...revisions.value]
    return created
  }

  async function setRetention(revisionId: string, keepForever: boolean): Promise<DocumentRevision> {
    const updated = await client.documents.setRevisionRetention(nodeId, revisionId, keepForever)
    guard.invalidate()
    revisions.value = revisions.value.map((revision) => (revision.id === revisionId ? updated : revision))
    return updated
  }

  function restore(revisionId: string, options: IfMatch): Promise<DocumentContent> {
    return client.documents.restoreRevision(nodeId, revisionId, options)
  }

  return { revisions, cursor, loading, error, list, loadMore, changes, comparePair, clearCache, snapshot, setRetention, restore }
}
