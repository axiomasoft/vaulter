import { expect, it } from 'vitest'
import { compareDocumentRevisions } from '../src/revisionChanges'
import type { DocumentRevision } from '../src/api/types'

const doc = (...lines: string[]) => ({
  type: 'doc',
  content: lines.map(text => ({ type: 'paragraph', content: [{ type: 'text', text }] })),
})

const rev = (id: string, number: number, created_at: string, overrides: Partial<DocumentRevision> = {}): DocumentRevision => ({
  id,
  number,
  schema_version: 2,
  collab_protocol: '2',
  collab_state_format: 'yjs-v2',
  type: 'vaulter/rich-text',
  collab_epoch: 1,
  label: null,
  is_autosave: true,
  keep_forever: false,
  content_hash: id,
  is_head: false,
  created_by: null,
  created_at,
  ...overrides,
})

it('aligns existing paragraphs, including duplicate text, across insertions and deletions', () => {
  const a = doc('a', 'b')
  const b = doc('a', 'a', '😀', 'b')
  expect(compareDocumentRevisions(a, b)).toEqual([
    { block: 2, before: '', after: 'a', kind: 'text', blockId: null },
    { block: 3, before: '', after: '😀', kind: 'text', blockId: null },
  ])
  expect(compareDocumentRevisions(b, a).map(c => c.before)).toEqual(['a', '😀'])
  expect(compareDocumentRevisions(a, a)).toEqual([])
})

it('aligns blocks by stable blockId across section insertion above and preserves structure-only edits', () => {
  const v1 = {
    type: 'doc',
    content: [
      { type: 'heading', attrs: { blockId: 'h1', level: 2 }, content: [{ type: 'text', text: 'Terms' }] },
      { type: 'paragraph', attrs: { blockId: 'p1' }, content: [{ type: 'text', text: 'Pay in 10 days' }] },
    ],
  }
  const v2 = {
    type: 'doc',
    content: [
      { type: 'heading', attrs: { blockId: 'h0', level: 2 }, content: [{ type: 'text', text: 'Intro' }] },
      { type: 'heading', attrs: { blockId: 'h1', level: 2 }, content: [{ type: 'text', text: 'Terms' }] },
      { type: 'paragraph', attrs: { blockId: 'p1' }, content: [{ type: 'text', text: 'Pay in 15 days' }] },
    ],
  }
  expect(compareDocumentRevisions(v1, v2)).toEqual([
    { block: 1, before: '', after: 'Intro', kind: 'text', blockId: 'h0' },
    { block: 3, before: 'Pay in 10 days', after: 'Pay in 15 days', kind: 'text', blockId: 'p1' },
  ])
})

it('preserves separate replacements and distinguishes formatting from text', () => {
  const current = doc('A', 'b', 'C')
  current.content[1].type = 'heading'
  expect(compareDocumentRevisions(doc('a', 'b', 'c'), current).map(c => c.kind)).toEqual(['text', 'structure', 'text'])
  expect(compareDocumentRevisions(null, doc('<b>literal</b>'))[0].after).toBe('<b>literal</b>')
  expect(() => compareDocumentRevisions({}, current)).toThrow()
})

it('loads cross-page pairs, tolerates non-contiguous numbers, clears cache on 403, and rejects mismatched snapshots', async () => {
  const { useRevisions } = await import('../src/composables/useRevisions')
  const rows = [
    { ...rev('one', 1, '2026-12-22T10:00:00Z'), content: doc('one') },
    { ...rev('four', 4, '2026-12-23T10:00:00Z'), content: doc('four') },
  ]
  let wrong = false
  let deny = false
  const reads: string[] = []
  const history = useRevisions('node', { documents: {
    revisions: async (_id: string, query?: { cursor: string }) => ({
      data: [rows[query?.cursor ? 0 : 1]], meta: { next_cursor: query?.cursor ? null : 'more' },
    }),
    revision: async (_id: string, id: string) => {
      reads.push(id)
      if (deny) throw Object.assign(new Error('Forbidden'), { status: 403 })
      return rows[wrong || id === 'one' ? 0 : 1]
    },
  } } as unknown as import('../src/api/client').VaulterClient)
  await history.list()
  expect((await history.changes('four')).changes[0]).toMatchObject({ before: 'one', after: 'four' })
  const pair = await history.comparePair('one', 'four')
  expect(pair.changes[0]).toMatchObject({ before: 'one', after: 'four' })
  expect(reads).toEqual(['one', 'four'])
  history.clearCache()
  const missingBase = await history.comparePair('missing', 'four')
  expect(missingBase.baseUnavailable).toBe(true)
  expect(missingBase.to.id).toBe('four')
  history.clearCache()
  wrong = true
  await expect(history.changes('four')).rejects.toThrow('Unexpected revision')
  wrong = false
  deny = true
  await expect(history.comparePair('one', 'four')).rejects.toThrow('Forbidden')
})

it('keeps only one overlay open on a narrow host and frees the page margin', async () => {
  const { ref, nextTick } = await import('vue')
  const { useDocumentPanels } = await import('../src/composables/useDocumentPanels')
  const width = ref(1450)
  const layout = useDocumentPanels(width, width)
  expect(layout.marginCards.value).toBe(true)
  layout.outlineOpen.value = true
  layout.togglePanel('history')
  await nextTick()
  expect(layout.marginCards.value).toBe(false)
  expect(layout.outlineOpen.value).toBe(true)
  width.value = 390
  await nextTick()
  expect(layout.outlineOpen.value).toBe(false)
  layout.outlineOpen.value = true
  await nextTick()
  expect(layout.panel.value).toBeUndefined()
})

it('cancels the hover timeout and keeps the selected range on transfer', async () => {
  const { effectScope, nextTick } = await import('vue')
  const { useDocumentDock } = await import('../src/composables/useDocumentPanels')
  const scope = effectScope()
  const actions: string[] = []
  const dock = scope.run(() => useDocumentDock({
    enabled: () => true, hasDraft: () => false, pending: () => false,
    focus: () => actions.push('focus'), capture: () => actions.push('capture'),
  }))!
  dock.enter()
  dock.leave()
  dock.activate()
  await nextTick()
  dock.transfer()
  expect(actions).toEqual(['capture', 'focus'])
  expect(dock.expanded.value).toBe(false)
  scope.stop()
})

it('fences late snapshots after the consumer clears access', async () => {
  const { useRevisions } = await import('../src/composables/useRevisions')
  const row = rev('r', 1, '2026-12-23')
  const history = useRevisions('node', { documents: {
    revisions: async () => ({ data: [row], meta: {} }),
    revision: async () => {
      history.clearCache()
      return { ...row, content: doc('private') }
    },
  } } as unknown as import('../src/api/client').VaulterClient)
  await history.list()
  await expect(history.comparePair(null, 'r')).rejects.toThrow()
})
