import { describe, expect, it } from 'vitest'
import { applyChangePage, bootstrapSyncCache, emptySyncCache } from '../../src/api/sync'
import type { ChangePage, Node } from '../../src/api/types'

const makeWideTree = (n: number): Node[] =>
  Array.from({ length: n }, (_, i) => ({
    id: `node_${i}`,
    sync_key: `k${i}`,
    parent_id: i === 0 ? null : 'node_0',
  })) as unknown as Node[]

const makeDeepTree = (n: number): Node[] =>
  Array.from({ length: n }, (_, i) => ({
    id: `node_${i}`,
    sync_key: `k${i}`,
    parent_id: i === 0 ? null : `node_${i - 1}`,
  })) as unknown as Node[]

const removeRootPage: ChangePage = {
  data: [{ operation: 'remove', sync_key: 'k0' }],
  meta: { next_cursor: 't', has_more: false },
} as unknown as ChangePage

const p95 = (samples: number[]): number => {
  const sorted = [...samples].sort((a, b) => a - b)
  const idx = Math.ceil(sorted.length * 0.95) - 1
  return sorted[Math.max(0, idx)]!
}

describe('sync cache scale', () => {
  it('removes a wide 4000-node subtree with p95 <= 100 ms', () => {
    const cache = bootstrapSyncCache(emptySyncCache(), 's', makeWideTree(4000))
    const samples: number[] = []
    for (let i = 0; i < 20; i++) {
      const start = performance.now()
      const next = applyChangePage(cache, removeRootPage)
      samples.push(performance.now() - start)
      expect(Object.keys(next.nodes).length).toBe(0)
    }
    expect(p95(samples)).toBeLessThanOrEqual(100)
  })

  it('removes a deep 4000-node chain iteratively without stack overflow', () => {
    const cache = bootstrapSyncCache(emptySyncCache(), 's', makeDeepTree(4000))
    const next = applyChangePage(cache, removeRootPage)
    expect(Object.keys(next.nodes).length).toBe(0)
    expect(next.cursor).toBe('t')
  })

  it('handles a cycle in parent_id links without looping forever', () => {
    const cyclic: Node[] = [
      { id: 'a', sync_key: 'ka', parent_id: 'b' },
      { id: 'b', sync_key: 'kb', parent_id: 'a' },
    ] as unknown as Node[]
    const cache = bootstrapSyncCache(emptySyncCache(), 's', cyclic)
    const next = applyChangePage(cache, {
      data: [{ operation: 'remove', sync_key: 'ka' }],
      meta: { next_cursor: 't', has_more: false },
    } as unknown as ChangePage)
    expect(Object.keys(next.nodes).length).toBe(0)
    expect(next.cursor).toBe('t')
  })
})
