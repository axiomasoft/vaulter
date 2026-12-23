import type { Change, ChangeRemove, ChangeUpsert, ChangePage, Node } from './types'

/**
 * A client copy of what the change feed shows one reader. The cursor and the nodes
 * move together: a page is applied as a whole and the next cursor is stored with its result.
 */
export interface SyncCache {
  /** The cursor to continue from; null before the first page. It moves only when a page is fully reconciled. */
  cursor: string | null
  /** The next cursor of a page whose subtree upserts are still being reconciled; it becomes `cursor` once `reconcile` is empty. */
  pendingCursor: string | null
  /** Folder ids whose subtree upsert is applied but whose descendants still have to be listed again (root reconciliation). */
  reconcile: string[]
  /** Nodes by id, each with the reader-scoped `sync_key` a remove names it by. */
  nodes: Record<string, Node>
  /** The trash view: listed on its own and never touched by a feed remove, which speaks of the live view. */
  trash: Record<string, Node>
  /** Ids the user pinned explicitly (kept for offline use); a pin is not a cache entry. */
  pinned: string[]
  /** Pinned ids that lost their ancestor in a remove: each is fetched on its own before it is trusted or dropped. */
  revalidate: string[]
  /** Changes applied since the last bootstrap; a page that cannot be applied does not move it. */
  scanned: number
}

export const emptySyncCache = (): SyncCache => ({ cursor: null, pendingCursor: null, reconcile: [], nodes: {}, trash: {}, pinned: [], revalidate: [], scanned: 0 })

const isRemove = (change: Change): change is ChangeRemove => change.operation === 'remove'

const hasKey = (node: Node): node is Node & { sync_key: string } => typeof node.sync_key === 'string' && node.sync_key !== ''

/**
 * A cache holding a node without a string `sync_key` (live or in the trash view) was built before keyed
 * removes: it cannot be reconciled by key and must be discarded and listed again.
 */
export const isValidSyncCache = (cache: SyncCache): boolean =>
  [...Object.values(cache.nodes), ...Object.values(cache.trash ?? {})].every(hasKey)

interface SyncIndex {
  byKey: Map<string, string>
  children: Map<string | null, Set<string>>
}

function addIndexEntry(index: SyncIndex, node: Node): void {
  if (typeof node.sync_key === 'string' && node.sync_key !== '') {
    index.byKey.set(node.sync_key, node.id)
  }
  const parentId = node.parent_id ?? null
  let bucket = index.children.get(parentId)
  if (bucket === undefined) {
    bucket = new Set()
    index.children.set(parentId, bucket)
  }
  bucket.add(node.id)
}

function removeIndexEntry(index: SyncIndex, node: Node): void {
  if (typeof node.sync_key === 'string' && index.byKey.get(node.sync_key) === node.id) {
    index.byKey.delete(node.sync_key)
  }
  const parentId = node.parent_id ?? null
  const bucket = index.children.get(parentId)
  if (bucket !== undefined) {
    bucket.delete(node.id)
    if (bucket.size === 0) index.children.delete(parentId)
  }
}

function buildIndex(nodes: Record<string, Node>): SyncIndex {
  const index: SyncIndex = { byKey: new Map(), children: new Map() }
  for (const node of Object.values(nodes)) {
    addIndexEntry(index, node)
  }
  return index
}

/**
 * Drop `id` and every node below it iteratively, with cycle protection.
 * A pinned node below it is not trusted any more, but it is not proven gone either —
 * the reader may see it through a grant of its own — so it is queued for revalidation.
 */
function forget(
  nodes: Record<string, Node>,
  index: SyncIndex,
  id: string,
  pinned: ReadonlySet<string>,
  revalidate: Set<string>,
  includeRoot = true,
): void {
  const visited = new Set<string>()
  const stack: string[] = []

  if (includeRoot) {
    stack.push(id)
  } else {
    const direct = index.children.get(id)
    if (direct !== undefined) {
      for (const childId of direct) stack.push(childId)
      index.children.delete(id)
    }
  }

  while (stack.length > 0) {
    const currentId = stack.pop()!
    if (visited.has(currentId)) continue
    visited.add(currentId)

    const current = nodes[currentId]
    if (current !== undefined) {
      removeIndexEntry(index, current)
      delete nodes[currentId]
    }
    if (currentId !== id && pinned.has(currentId)) {
      revalidate.add(currentId)
    }

    const direct = index.children.get(currentId)
    if (direct !== undefined) {
      for (const childId of direct) {
        if (!visited.has(childId)) stack.push(childId)
      }
      index.children.delete(currentId)
    }
  }
}

/** Drop every node below `id` (not `id` itself); a pinned one is queued for revalidation, as in `forget`. */
function forgetBelow(
  nodes: Record<string, Node>,
  index: SyncIndex,
  id: string,
  pinned: ReadonlySet<string>,
  revalidate: Set<string>,
): void {
  forget(nodes, index, id, pinned, revalidate, false)
}

/**
 * Apply one page atomically: the result holds every change and the page's next cursor, or the
 * call throws and the given cache is left as it was. A remove matches by `sync_key`; a key the
 * cache does not know is harmless. An upsert without a key (a legacy server) is refused.
 *
 * A plain upsert replaces one entry. An upsert with `subtree` starts root reconciliation: the folder is
 * replaced, everything cached below it is no longer trusted or shown (a pinned one is queued to revalidate
 * on its own), and the page's cursor waits in `pendingCursor` until `resolveSubtreeReconciliation` has
 * listed every such folder again. No further page is applied meanwhile.
 */
export function applyChangePage(cache: SyncCache, page: ChangePage): SyncCache {
  const nodes: Record<string, Node> = { ...cache.nodes }
  const index = buildIndex(nodes)
  const pinned = new Set(cache.pinned)
  const revalidate = new Set(cache.revalidate)
  const reconcile = new Set(cache.reconcile ?? [])
  if (reconcile.size > 0) {
    throw new Error('[Vaulter] A subtree reconciliation is pending; finish it before applying the next page.')
  }
  for (const change of page.data) {
    if (isRemove(change)) {
      if (typeof change.sync_key !== 'string' || change.sync_key === '') {
        throw new Error('[Vaulter] A remove change without a sync_key cannot be applied; list the drive again.')
      }
      const targetId = index.byKey.get(change.sync_key)
      if (targetId !== undefined) {
        forget(nodes, index, targetId, pinned, revalidate)
        // The node itself left this reader's view: its pin stays but there is nothing to revalidate.
        revalidate.delete(targetId)
        reconcile.delete(targetId)
      }
      continue
    }
    const upsert: ChangeUpsert = change
    if (!hasKey(upsert.node)) {
      throw new Error('[Vaulter] A change without a sync_key cannot be applied; list the drive again.')
    }
    if (upsert.node_id !== undefined && upsert.node_id !== upsert.node.id) {
      throw new Error('[Vaulter] A change node_id does not match node.id.')
    }
    if (upsert.sync_key !== undefined && upsert.sync_key !== upsert.node.sync_key) {
      throw new Error('[Vaulter] A change sync_key does not match node.sync_key.')
    }
    const keyOwner = index.byKey.get(upsert.node.sync_key)
    if (keyOwner !== undefined && keyOwner !== upsert.node.id) {
      throw new Error('[Vaulter] Duplicate sync_key in change page.')
    }
    const prev = nodes[upsert.node.id]
    if (prev !== undefined) removeIndexEntry(index, prev)
    nodes[upsert.node.id] = upsert.node
    addIndexEntry(index, upsert.node)
    revalidate.delete(upsert.node.id)
    if (upsert.subtree) {
      forgetBelow(nodes, index, upsert.node.id, pinned, revalidate)
      reconcile.add(upsert.node.id)
    }
  }
  // A folder that a later remove of the same page dropped has nothing left to reconcile.
  const roots = [...reconcile].filter(id => nodes[id] !== undefined)
  const scanned = cache.scanned + page.data.length
  if (roots.length === 0) {
    return { ...cache, cursor: page.meta.next_cursor, pendingCursor: null, reconcile: [], nodes, revalidate: [...revalidate], scanned }
  }
  return { ...cache, pendingCursor: page.meta.next_cursor, reconcile: roots, nodes, revalidate: [...revalidate], scanned }
}

/**
 * The answer of listing the descendants of a reconciled folder again: the cached ones below it are replaced
 * by the keyed listing (so a stale inherited node is gone and a newly visible one appears), and a pinned node
 * already proven on its own is kept. A null (404) means the reader no longer sees the folder: it and what is
 * below it go. The page's cursor becomes the checkpoint only when the last folder is done; a listing without a
 * key throws and leaves the given cache as it was, still at the old cursor.
 */
export function resolveSubtreeReconciliation(cache: SyncCache, rootId: string, listing: Node[] | null): SyncCache {
  const pending = cache.reconcile ?? []
  if (!pending.includes(rootId)) return cache
  if (listing !== null && !listing.every(hasKey)) {
    throw new Error('[Vaulter] A subtree listing without sync_key cannot be trusted; list the folder again.')
  }
  const nodes: Record<string, Node> = { ...cache.nodes }
  const index = buildIndex(nodes)
  const pinned = new Set(cache.pinned)
  const revalidate = new Set(cache.revalidate)
  const proven = Object.values(nodes).filter(node => pinned.has(node.id) && node.id !== rootId && !revalidate.has(node.id))
  if (listing === null) {
    forget(nodes, index, rootId, pinned, revalidate)
    revalidate.delete(rootId)
  } else {
    forgetBelow(nodes, index, rootId, pinned, revalidate)
    for (const node of proven) {
      if (nodes[node.id] === undefined && isBelow(cache.nodes, node.id, rootId)) {
        nodes[node.id] = node
        addIndexEntry(index, node)
        revalidate.delete(node.id)
      }
    }
    for (const node of listing) {
      if (node.id === rootId) continue
      const prev = nodes[node.id]
      if (prev !== undefined) removeIndexEntry(index, prev)
      nodes[node.id] = node
      addIndexEntry(index, node)
      revalidate.delete(node.id)
    }
  }
  const remaining = pending.filter(id => id !== rootId)
  const done = remaining.length === 0
  return {
    ...cache,
    cursor: done ? (cache.pendingCursor ?? cache.cursor) : cache.cursor,
    pendingCursor: done ? null : cache.pendingCursor,
    reconcile: remaining,
    nodes,
    revalidate: [...revalidate],
  }
}

const isBelow = (nodes: Record<string, Node>, id: string, ancestor: string): boolean => {
  const seen = new Set<string>()
  for (let parent = nodes[id]?.parent_id; parent != null && !seen.has(parent); parent = nodes[parent]?.parent_id) {
    if (parent === ancestor) return true
    seen.add(parent)
  }
  return false
}

/**
 * The start cursor taken before a full listing plus that listing: the committed bootstrap. Everything
 * after the cursor is replayed by the feed, so a change made while the listing ran is not lost. Pins survive;
 * a listing node without a key is refused whole.
 */
export function bootstrapSyncCache(previous: SyncCache, startCursor: string, listing: Node[]): SyncCache {
  if (!listing.every(hasKey)) throw new Error('[Vaulter] A listing without sync_key cannot seed the cache; update the server.')
  const listedIds = new Set(listing.map(node => node.id))
  return {
    ...emptySyncCache(),
    cursor: startCursor,
    nodes: Object.fromEntries(listing.map(node => [node.id, node])),
    pinned: previous.pinned,
    // A pin outside the listing has to prove itself on its own.
    revalidate: previous.pinned.filter(id => !listedIds.has(id)),
  }
}

/** Replace the trash view with a trash listing; the live view and the cursor are not involved. */
export function setTrashView(cache: SyncCache, listing: Node[]): SyncCache {
  if (!listing.every(hasKey)) throw new Error('[Vaulter] A trash listing without sync_key cannot be cached.')
  return { ...cache, trash: Object.fromEntries(listing.map(node => [node.id, node])) }
}

export const pinNode = (cache: SyncCache, id: string): SyncCache =>
  cache.pinned.includes(id) ? cache : { ...cache, pinned: [...cache.pinned, id] }

export const unpinNode = (cache: SyncCache, id: string): SyncCache => ({
  ...cache,
  pinned: cache.pinned.filter(p => p !== id),
  revalidate: cache.revalidate.filter(p => p !== id),
})

/**
 * The answer of reading a queued pinned node on its own: the node (keyed) is trusted again, a null
 * (404) means the reader no longer sees it and the pin is released.
 */
export function resolveRevalidation(cache: SyncCache, id: string, current: Node | null): SyncCache {
  if (!cache.revalidate.includes(id)) {
    throw new Error(`[Vaulter] Revalidation for "${id}" is not pending.`)
  }
  if (current === null) return unpinNode({ ...cache, nodes: Object.fromEntries(Object.entries(cache.nodes).filter(([key]) => key !== id)) }, id)
  if (!hasKey(current)) throw new Error('[Vaulter] A node without a sync_key cannot be trusted; update the server.')
  if (current.id !== id) {
    throw new Error(`[Vaulter] Revalidation response id mismatch: expected "${id}", got "${current.id}".`)
  }
  return { ...cache, nodes: { ...cache.nodes, [current.id]: current }, revalidate: cache.revalidate.filter(p => p !== id) }
}

/** The feed answered 400 `invalid_cursor` or 410 `cursor_expired`: the cache is rebuilt from a listing. */
export const shouldResetSync = (status: number, cache: SyncCache | null = null): boolean =>
  (status === 400 || status === 410) && (cache === null || cache.cursor !== null)

/**
 * What a wake-up of the feed (the tab came back, the network returned) has to do first: a cache that is
 * keyless or has no cursor is rebuilt, one with unfinished subtree reconciliation finishes it, one with queued pins revalidates them, otherwise the feed continues.
 */
export const nextSyncStep = (cache: SyncCache): 'bootstrap' | 'reconcile' | 'revalidate' | 'feed' =>
  cache.cursor === null || !isValidSyncCache(cache)
    ? 'bootstrap'
    : (cache.reconcile ?? []).length > 0
      ? 'reconcile'
      : cache.revalidate.length > 0
        ? 'revalidate'
        : 'feed'
