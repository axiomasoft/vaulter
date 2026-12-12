import { describe, expect, it } from 'vitest'
import type { VaulterClient } from '../../src/api/client'
import { VaulterApiError } from '../../src/api/errors'
import { applyChangePage, bootstrapSyncCache, emptySyncCache } from '../../src/api/sync'
import type { CursorPage, Node } from '../../src/api/types'
import { makeFile, makeNode, pageOf, stubClient } from '../support/nodes'

// [recipe:office-tree]
async function readOfficeTree(client: VaulterClient, driveId: string) {
  const cursor = await client.changes.start(driveId)
  const nodes = new Map<string, Node>()
  const folders: string[] = []

  async function collect(read: (after: string | null) => Promise<CursorPage<Node>>) {
    const seen = new Set<string>()
    let after: string | null = null
    do {
      const page = await read(after)
      for (const node of page.data) {
        if (node.drive_id !== driveId || node.parent_id === null) continue
        if (!node.sync_key) throw new Error('Missing reader key')
        if (node.kind === 'folder' && !nodes.has(node.id)) folders.push(node.id)
        nodes.set(node.id, node)
      }
      after = page.meta.next_cursor
      if (after !== null) {
        if (seen.has(after)) throw new Error('Repeated list cursor')
        seen.add(after)
      }
    } while (after !== null)
  }

  try {
    await collect(after => client.nodes.children(driveId, { cursor: after }))
  } catch (error) {
    // A drive can have visible nested grants while its root is hidden.
    if (!(error instanceof VaulterApiError && error.status === 404 && error.code === 'drive_not_found')) throw error
    nodes.clear()
    folders.length = 0
  }
  await collect(after => client.nodes.shared({ cursor: after }))
  for (const parent of folders) {
    await collect(after => client.nodes.children(driveId, { parent, cursor: after }))
  }
  return { cursor, nodes: [...nodes.values()] }
}
// [/recipe]

describe('reader tree after a cursor expires', () => {
  it.each([true, false])('replaces hidden branches and applies one rename with root access %s', async (root) => {
    const fields = { drive_id: 'd1', parent_id: 'root', kind: 'folder' as const }
    const published = makeNode({ ...fields, id: 'public', sync_key: 'k1' })
    const nested = makeNode({ ...fields, id: 'appendix', parent_id: 'hidden', sync_key: 'k2' })
    const file = makeFile({ ...fields, kind: 'file', id: 'f', parent_id: 'appendix', sync_key: 'k3', name: 'After.txt' })
    const stale = makeFile({ ...fields, kind: 'file', id: 'old', parent_id: 'hidden', sync_key: 'old-key', name: 'Before.txt' })
    const other = makeNode({ ...fields, drive_id: 'd2', id: 'foreign', sync_key: 'foreign-key' })
    const { client, calls } = stubClient((_method, url) => {
      switch (url) {
        case '/drives/d1/changes?cursor=expired':
          return new Response(JSON.stringify({ code: 'cursor_expired' }), { status: 410, headers: { 'Content-Type': 'application/problem+json' } })
        case '/drives/d1/changes/start': return { data: { cursor: 'fresh' } }
        case '/drives/d1/nodes': return root ? pageOf([published]) : new Response(
          JSON.stringify({ code: 'drive_not_found' }), { status: 404, headers: { 'Content-Type': 'application/problem+json' } },
        )
        case '/shared': return pageOf([], 'more')
        case '/shared?cursor=more': return pageOf([published, other, nested])
        case '/drives/d1/nodes?parent=public': return pageOf([])
        case '/drives/d1/nodes?parent=appendix': return pageOf([file])
        case '/drives/d1/changes?cursor=fresh':
          return {
            data: [{ operation: 'upsert', sync_key: file.sync_key, node_id: 'f', node: { ...file, name: 'Final.txt' } }],
            meta: { next_cursor: 'done', has_more: false },
          }
        case '/drives/d1/changes?cursor=done': return { data: [], meta: { next_cursor: 'done', has_more: false } }
        default: throw new Error(url)
      }
    })

    let cache = bootstrapSyncCache(emptySyncCache(), 'expired', [published, stale])
    try {
      await client.changes.list('d1', { cursor: cache.cursor! })
      throw new Error('Expected expiry')
    } catch (error) {
      if (!(error instanceof VaulterApiError && error.status === 410 && error.code === 'cursor_expired')) throw error
      cache = emptySyncCache()
      const replacement = await readOfficeTree(client, 'd1')
      cache = bootstrapSyncCache(cache, replacement.cursor, replacement.nodes)
    }
    expect(Object.keys(cache.nodes)).toEqual(['public', 'appendix', 'f'])
    expect(calls.filter(item => item.url.endsWith('parent=public'))).toHaveLength(1)
    for (let i = 0; i < 2; i++) {
      cache = applyChangePage(cache, await client.changes.list('d1', { cursor: cache.cursor! }))
    }
    expect(cache.scanned).toBe(1)
    expect(cache.nodes.f?.name).toBe('Final.txt')
    expect(cache.cursor).toBe('done')
  })

  it('refuses partial trees on repeated cursors, missing keys and failed reads', async () => {
    const bad = makeFile({ drive_id: 'd1', parent_id: 'p', sync_key: null })
    for (const [page, error] of [
      [pageOf([], 'loop'), 'Repeated list cursor'],
      [pageOf([bad]), 'Missing reader key'],
      [new Response(null, { status: 503 }), '503'],
    ] as const) {
      const { client } = stubClient((_method, url) => url.endsWith('/start') ? { data: { cursor: 'fresh' } } : page)
      await expect(readOfficeTree(client, 'd1')).rejects.toThrow(error)
    }
  })
})
