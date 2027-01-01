import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick, ref } from 'vue'
import { mount, flushPromises } from '@vue/test-utils'
import { VaulterApiError } from '../src/api/errors'
import { useDocument } from '../src/composables/useDocument'
import VaulterDocumentNode from '../src/components/VaulterDocumentNode.vue'
import type { CollaborationEvidence } from '../src/collaboration-adapter'
import { makeDocument } from './support/nodes'
import { mountWith, withClient } from './support/mount'

const doc = (body: object, etag: string | null = '"20.1.1"') => ({
  type: 'richtext',
  schema_version: 1,
  state_version: 1,
  collab_epoch: 0,
  revision_id: null,
  content: body,
  etag,
})

const stale = () => new VaulterApiError({ status: 412, code: 'document_state_mismatch', title: 'Document changed' })

describe('H06 · document conflict protection', () => {
  beforeEach(() => vi.useFakeTimers())
  afterEach(() => vi.useRealTimers())

  it('separates base (B) from mutable content (L) and refreshed head (R) on 412, and blocks PUT on timer, flush, save, and load without forceDiscard', async () => {
    const contentFn = vi.fn()
      .mockResolvedValueOnce(doc({ v: 'B' }, '"20.1.1"'))
      .mockResolvedValueOnce(doc({ v: 'R' }, '"20.1.2"'))
    const update = vi.fn().mockRejectedValueOnce(stale())
    const { vm } = mountWith({ documents: { content: contentFn, update } }, () => useDocument('20', { debounceMs: 50 }))

    await vm.load()
    expect(vm.base.value?.etag).toBe('"20.1.1"')
    expect(vm.head.value?.etag).toBe('"20.1.1"')

    vm.setContent({ v: 'L' })
    await expect(vm.save()).rejects.toMatchObject({ status: 412 })

    // B stays original, R is refreshed head, L stays intact
    expect(vm.base.value?.content).toEqual({ v: 'B' })
    expect(vm.base.value?.etag).toBe('"20.1.1"')
    expect(vm.head.value?.content).toEqual({ v: 'R' })
    expect(vm.head.value?.etag).toBe('"20.1.2"')
    expect(vm.content.value).toEqual({ v: 'L' })
    expect(vm.saveState.value).toBe('conflict')

    // Timer does not trigger another PUT
    await vi.advanceTimersByTimeAsync(200)
    expect(update).toHaveBeenCalledTimes(1)

    // flush() does not trigger another PUT
    expect(await vm.flush()).toBeNull()
    expect(update).toHaveBeenCalledTimes(1)

    // Direct save() does not trigger another PUT even though head is refreshed
    await expect(vm.save()).rejects.toMatchObject({ status: 412 })
    expect(update).toHaveBeenCalledTimes(1)
    expect(vm.content.value).toEqual({ v: 'L' })

    // load() without forceDiscard refuses to discard L or clear conflict
    await expect(vm.load()).rejects.toMatchObject({ status: 412 })
    expect(vm.content.value).toEqual({ v: 'L' })
    expect(vm.conflict.value).not.toBeNull()
    expect(update).toHaveBeenCalledTimes(1)

    // Explicit forceDiscard reloads and clears conflict
    contentFn.mockResolvedValueOnce(doc({ v: 'R2' }, '"20.1.3"'))
    await vm.load({ forceDiscard: true })
    expect(vm.conflict.value).toBeNull()
    expect(vm.content.value).toEqual({ v: 'R2' })
    expect(vm.base.value?.etag).toBe('"20.1.3"')
  })

  it('drops a late response after nodeId scope change', async () => {
    let resolveFirst!: (value: ReturnType<typeof doc>) => void
    const first = new Promise<ReturnType<typeof doc>>((resolve) => { resolveFirst = resolve })
    const contentFn = vi.fn()
      .mockReturnValueOnce(first)
      .mockResolvedValueOnce(doc({ v: 'doc-2' }, '"2.1.1"'))
    const nodeId = ref('1')
    const { vm } = mountWith({ documents: { content: contentFn } }, () => useDocument(nodeId))

    const loadingFirst = vm.load()
    await flushPromises()
    const firstSignal = contentFn.mock.calls[0][1].signal
    expect(firstSignal.aborted).toBe(false)
    nodeId.value = '2'
    await nextTick()
    const loadingSecond = vm.load()
    expect(firstSignal.aborted).toBe(true)
    await loadingSecond
    expect(contentFn.mock.calls[1][1].signal.aborted).toBe(false)

    resolveFirst(doc({ v: 'doc-1-late' }, '"1.1.1"'))
    await Promise.all([loadingFirst, loadingSecond])

    expect(vm.content.value).toEqual({ v: 'doc-2' })
    expect(vm.base.value?.etag).toBe('"2.1.1"')
    expect(vm.head.value?.etag).toBe('"2.1.1"')
  })

  it('aborts an in-flight save when disposed', async () => {
    const update = vi.fn((_id, _body, _match, { signal }) => new Promise((_resolve, reject) => {
      signal.addEventListener('abort', () => reject(signal.reason))
    }))
    const { vm, unmount } = mountWith({
      documents: { content: async () => doc({ v: 'original' }), update },
    }, () => useDocument('20'))
    await vm.load()
    vm.setContent({ v: 'edited' })
    const saving = vm.save()
    await flushPromises()
    expect(update).toHaveBeenCalledOnce()
    unmount()
    await expect(saving).rejects.toMatchObject({ name: 'AbortError' })
  })

  it('never shows saved status after a checkpoint refusal in collaborative mode', async () => {
    const node = makeDocument()
    node.presentation!.capabilities.collaborative = true
    const evidence = ref<CollaborationEvidence>({
      stage: 'local_draft',
      localPendingCount: 1,
      draftBytes: 32,
      lastSyncedAt: null,
      lastPersistedAt: null,
      lastCheckpointedAt: null,
      lastCheckpointedRevisionId: null,
    })
    const status = ref<'pending' | 'saved' | 'error'>('error')
    const wrapper = mount(VaulterDocumentNode, {
      props: { node },
      ...withClient({ documents: { content: async () => doc({ v: '1' }) } }, {
        collaboration: {
          open: async () => ({
            status,
            readOnly: ref(false),
            evidence,
            draftPersistence: ref(false),
            doc: {},
            end() {},
          }),
        },
      }),
    })
    await flushPromises()
    expect(wrapper.attributes('data-save-state')).not.toBe('saved')
    expect(wrapper.attributes('data-save-state')).toBe('error')
    wrapper.unmount()
  })
})
