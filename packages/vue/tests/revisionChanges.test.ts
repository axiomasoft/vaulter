import { expect, it } from 'vitest'
import { compareDocumentRevisions } from '../src/revisionChanges'

const doc = (...lines: string[]) => ({
  type: 'doc',
  content: lines.map(text => ({ type: 'paragraph', content: [{ type: 'text', text }] })),
})

it('aligns existing paragraphs, including duplicate text, across insertions and deletions', () => {
  const a = doc('a', 'b')
  const b = doc('a', 'a', '😀', 'b')
  expect(compareDocumentRevisions(a, b)).toEqual([
    { block: 2, before: '', after: 'a', kind: 'text' },
    { block: 3, before: '', after: '😀', kind: 'text' },
  ])
  expect(compareDocumentRevisions(b, a).map(c => c.before)).toEqual(['a', '😀'])
  expect(compareDocumentRevisions(a, a)).toEqual([])
})

it('preserves separate replacements and distinguishes formatting from text', () => {
  const current = doc('A', 'b', 'C')
  current.content[1].type = 'heading'
  expect(compareDocumentRevisions(doc('a', 'b', 'c'), current).map(c => c.kind)).toEqual(['text', 'structure', 'text'])
  expect(compareDocumentRevisions(null, doc('<b>literal</b>'))[0].after).toBe('<b>literal</b>')
  expect(() => compareDocumentRevisions({}, current)).toThrow()
})

it('loads the preceding page before comparing and rejects a mismatched snapshot', async () => {
  const { useRevisions } = await import('../src/composables/useRevisions')
  const rows = ['one', 'two'].map((id, i) => ({
    id, number: i + 1, content_hash: id, type: 'vaulter/rich-text', content: doc(id),
  }))
  let wrong = false
  const history = useRevisions('node', { documents: {
    revisions: async (_id: string, query?: { cursor: string }) => ({
      data: [rows[query?.cursor ? 0 : 1]], meta: { next_cursor: query?.cursor ? null : 'more' },
    }),
    revision: async (_id: string, id: string) => rows[wrong || id === 'one' ? 0 : 1],
  } } as unknown as import('../src/api/client').VaulterClient)
  await history.list()
  expect((await history.changes('two')).changes[0]).toMatchObject({ before: 'one', after: 'two' })
  wrong = true
  await expect(history.changes('two')).rejects.toThrow('Unexpected revision')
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
