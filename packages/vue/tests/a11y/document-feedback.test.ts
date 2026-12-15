import { mount, flushPromises } from '@vue/test-utils'
import { defineComponent, h, nextTick, onMounted, ref } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import type { CollaborationEvidence } from '../../src/collaboration-adapter'
import { VaulterApiError } from '../../src/api/errors'
import { useDocument } from '../../src/composables/useDocument'
import { createVaulterI18n, vaulterI18nKey } from '../../src/i18n'
import VaulterDocumentNode from '../../src/components/VaulterDocumentNode.vue'
import VaulterViewer from '../../src/viewers/VaulterViewer.vue'
import { makeDocument } from '../support/nodes'
import { mountWith, withClient } from '../support/mount'

const head = (text: string, etag: string | null = '"1"') => ({ content: { text }, etag })
const edit = '<template #default="{ setContent }"><button @click="setContent({ text: \'edited\' })">Edit</button></template>'
const stale = () => new VaulterApiError({ status: 412, code: 'document_state_mismatch' })

afterEach(() => vi.useRealTimers())

describe('document feedback', () => {
  it.each([true, false])('mounts a content editor once with the final initial permissions (edit=%s)', async (canEdit) => {
    const mounted: boolean[] = []
    // TipTap consumers initialize Editor.editable in onMounted, before later prop updates.
    const Editor = defineComponent({
      props: { readonly: Boolean },
      setup(props) {
        onMounted(() => mounted.push(props.readonly))
        return () => h('textarea')
      },
    })
    const wrapper = mount(VaulterDocumentNode, {
      props: { node: makeDocument({ abilities: { edit: canEdit } }) },
      slots: { default: ({ content, readonly }) => content ? h(Editor, { readonly }) : null },
      ...withClient({ documents: { content: async () => head('original') } }),
    })
    await flushPromises()
    expect(mounted).toEqual([!canEdit])
    wrapper.unmount()
  })

  it('stops scheduled and explicit writes when the host revokes edit rights', async () => {
    vi.useFakeTimers()
    const node = makeDocument()
    const update = vi.fn().mockResolvedValue(head('edited'))
    const wrapper = mount(VaulterDocumentNode, {
      props: { node, debounceMs: 100 },
      slots: { default: edit },
      ...withClient({ documents: { content: async () => head('original'), update } }),
    })
    await flushPromises()
    await wrapper.get('button').trigger('click')
    await wrapper.setProps({ node: { ...node, abilities: { ...node.abilities, edit: false } } })
    await vi.advanceTimersByTimeAsync(100)
    await wrapper.vm.save()
    expect(update).not.toHaveBeenCalled()
    expect(wrapper.vm.content).toEqual({ text: 'edited' })
    expect(wrapper.vm.dirty).toBe(true)
    wrapper.unmount()
  })

  it.each([
    ['transport failure', new Error('dropped-after-commit')],
    ['revocation', new VaulterApiError({ status: 403, code: 'permission_denied' })],
  ] as const)('announces the current failure during an explicit retry after 412 (%s)', async (_, failure) => {
    vi.useFakeTimers()
    let reject!: (reason: unknown) => void
    const retry = new Promise((_, fail) => { reject = fail })
    const update = vi.fn().mockRejectedValueOnce(stale()).mockReturnValueOnce(retry)
    const content = vi.fn().mockResolvedValueOnce(head('original')).mockResolvedValueOnce(head('other', '"2"'))
    const wrapper = mount(VaulterDocumentNode, {
      props: { node: makeDocument(), debounceMs: 100 },
      slots: { default: edit },
      ...withClient({ documents: { content, update } }),
    })
    await flushPromises()
    await wrapper.get('button').trigger('click')
    await vi.advanceTimersByTimeAsync(100)
    expect(wrapper.get('[role=alert]').text()).toContain('Someone saved')
    expect(wrapper.text()).toContain('Download my version')
    const pending = wrapper.vm.save()
    await flushPromises()
    expect(wrapper.get('[role=status]').text()).toBe('Waiting for confirmation')
    expect(wrapper.find('[role=alert]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Download my version')
    reject(failure)
    await expect(pending).rejects.toBe(failure)
    await flushPromises()
    expect(wrapper.vm.saveState).toBe('error')
    expect(wrapper.vm.head).toBeNull()
    expect(wrapper.vm.conflict).toBeNull()
    expect(wrapper.vm.content).toEqual({ text: 'edited' })
    expect(wrapper.vm.dirty).toBe(true)
    expect(wrapper.get('[role=status]').text()).toBe('')
    expect(wrapper.findAll('[role=alert]')).toHaveLength(1)
    expect(wrapper.get('[role=alert]').text()).toContain('Save not confirmed')
    expect(wrapper.text()).not.toContain('Download my version')
    expect(wrapper.emitted('saved')).toBeUndefined()
    await wrapper.get('button').trigger('click')
    await vi.advanceTimersByTimeAsync(100)
    expect(update).toHaveBeenCalledTimes(2)
    expect(wrapper.vm.error).toBe(failure)
    wrapper.unmount()
  })

  it.each([
    ['en', 'Viewing document', 'Edits in this tab', 'Waiting for confirmation', 'Saved', 'Read only'],
    ['ru', 'Просмотр документа', 'Правки в этой вкладке', 'Ждём подтверждения', 'Сохранено', 'Только чтение'],
  ])('announces only confirmed saves and clears the previous result on reload (%s)', async (locale, viewing, dirty, waiting, saved, readonly) => {
    vi.useFakeTimers()
    let resolve!: (value: ReturnType<typeof head>) => void
    const promise = new Promise<ReturnType<typeof head>>(done => { resolve = done })
    const update = vi.fn().mockReturnValueOnce(promise)
    const setup = withClient({ documents: { content: async () => head('original'), update } })
    setup.global.provide[vaulterI18nKey as symbol] = createVaulterI18n({ locale })
    const wrapper = mount(VaulterDocumentNode, {
      props: { node: makeDocument(), debounceMs: 100 },
      slots: { default: edit },
      ...setup,
    })
    await flushPromises()
    const status = () => wrapper.get('[role=status]').text()
    expect(status()).toBe(viewing)
    await wrapper.get('button').trigger('click')
    expect(status()).toBe(dirty)
    await vi.advanceTimersByTimeAsync(100)
    expect(status()).toBe(waiting)
    await wrapper.get('button').trigger('click')
    resolve(head('confirmed', '"2"'))
    await flushPromises()
    expect(status()).toBe(dirty)
    update.mockResolvedValueOnce(head('edited', '"3"'))
    await vi.advanceTimersByTimeAsync(100)
    expect(status()).toBe(saved)
    await wrapper.vm.load()
    expect(status()).toBe(viewing)
    await wrapper.setProps({ readonly: true })
    expect(status()).toBe(readonly)
    wrapper.unmount()
  })

  it('passes the message and read-only flag through the viewer without a second live region', async () => {
    const setup = withClient({ documents: { content: async () => head('loaded') } })
    setup.global.provide[vaulterI18nKey as symbol] = createVaulterI18n({ messages: { en: { 'document.readonly': 'Reader' } } })
    const wrapper = mount(VaulterViewer, {
      props: { node: makeDocument({ abilities: { edit: false } }) },
      slots: {
        status: '<template #status="{ announcement, readonly }"><span role="status">{{ announcement }} {{ readonly }}</span></template>',
        default: '<template #default="{ message }"><span class="editor">{{ message }}</span></template>',
      },
      ...setup,
    })
    await vi.waitFor(() => expect(wrapper.find('.editor').exists()).toBe(true))
    expect(wrapper.findAll('[role=status]')).toHaveLength(1)
    expect(wrapper.get('[role=status]').text()).toBe('Reader true')
    expect(wrapper.get('.editor').text()).toBe('Reader')
  })

  it('keeps the previous receipt timestamp without presenting a fresh load as a save', async () => {
    const { vm } = mountWith({
      documents: { content: async () => head('newer'), update: async () => head('edited', '"2"') },
    }, () => useDocument('1'))
    await vm.load()
    vm.setContent({ text: 'edited' })
    await vm.save()
    const previous = vm.lastSavedAt.value
    expect(previous).not.toBeNull()
    await vm.load()
    expect(vm.lastSavedAt.value).toBe(previous)
    expect(vm.saveState.value).toBe('idle')
  })

  it('announces a missing precondition and keeps the edit for recovery', async () => {
    const { vm } = mountWith({ documents: { content: async () => head('old', null) } }, () => useDocument('1'))
    await vm.load()
    vm.setContent({ text: 'mine' })
    await expect(vm.save()).rejects.toThrow('ETag')
    expect(vm.saveState.value).toBe('error')
    expect(vm.content.value).toEqual({ text: 'mine' })
  })

  it('shows a single error and no saved message if an autosave is unconfirmed', async () => {
    vi.useFakeTimers()
    const update = vi.fn().mockRejectedValue(new Error('offline'))
    const wrapper = mount(VaulterDocumentNode, {
      props: { node: makeDocument(), debounceMs: 10 },
      slots: { default: edit },
      ...withClient({ documents: { content: async () => head('original'), update } }),
    })
    await flushPromises()
    await wrapper.get('button').trigger('click')
    await vi.advanceTimersByTimeAsync(10)
    expect(wrapper.findAll('[role=alert]')).toHaveLength(1)
    expect(wrapper.get('[role=alert]').text()).toContain('Save not confirmed')
    expect(wrapper.get('[role=status]').text()).toBe('')
    expect(wrapper.emitted('saved')).toBeUndefined()
    expect(wrapper.vm.dirty).toBe(true)
  })

  it('does not present a stale baseline as the latest head after a failed conflict refresh', async () => {
    const content = vi.fn().mockResolvedValueOnce(head('old')).mockRejectedValueOnce(new Error('offline'))
    const update = vi.fn().mockRejectedValueOnce(stale())
    const { vm } = mountWith({ documents: { content, update } }, () => useDocument('1'))
    await vm.load()
    vm.setContent({ text: 'mine' })
    await expect(vm.save()).rejects.toMatchObject({ status: 412 })
    expect(vm.head.value).toBeNull()
    expect(vm.content.value).toEqual({ text: 'mine' })
    expect(vm.saveState.value).toBe('conflict')
    await expect(vm.save()).rejects.toThrow('ETag')
    expect(update).toHaveBeenCalledOnce()
  })

  it('retires a comparison if the host requests a reload after a conflict and access has ended', async () => {
    const denied = new VaulterApiError({ status: 403, code: 'permission_denied' })
    const content = vi.fn().mockResolvedValueOnce(head('original'))
      .mockResolvedValueOnce(head('other', '"2"')).mockRejectedValueOnce(denied)
    const update = vi.fn().mockRejectedValueOnce(stale())
    const { vm } = mountWith({ documents: { content, update } }, () => useDocument('1'))
    await vm.load()
    vm.setContent({ text: 'mine' })
    await expect(vm.save()).rejects.toMatchObject({ status: 412 })
    expect(vm.head.value?.content).toEqual({ text: 'other' })
    await expect(vm.load()).rejects.toBe(denied)
    expect(vm.saveState.value).toBe('error')
    expect(vm.head.value).toBeNull()
    expect(vm.conflict.value).toBeNull()
    expect(vm.content.value).toEqual({ text: 'mine' })
  })

  it('does not expose local downloads without download permission', async () => {
    vi.useFakeTimers()
    const update = vi.fn().mockRejectedValueOnce(stale())
    const wrapper = mount(VaulterDocumentNode, {
      props: { node: makeDocument({ abilities: { download: false } }), debounceMs: 10 },
      slots: { default: edit },
      ...withClient({ documents: { content: async () => head('other'), update } }),
    })
    await flushPromises()
    await wrapper.get('button').trigger('click')
    await vi.advanceTimersByTimeAsync(10)
    expect(wrapper.get('[role=alert]').text()).toContain('Someone saved')
    expect(wrapper.text()).not.toContain('Download my version')
    expect(wrapper.findAll('button')).toHaveLength(1)
  })

  it('never promotes stale collaboration evidence or peer sync to a save', async () => {
    const node = makeDocument()
    node.presentation!.capabilities.collaborative = true
    const evidence = ref<CollaborationEvidence>({
      stage: 'persisted', localPendingCount: 1, draftBytes: 16,
      lastSyncedAt: null, lastPersistedAt: '2026-01-01', lastCheckpointedAt: null, lastCheckpointedRevisionId: null,
    })
    const status = ref<'saved' | 'pending'>('saved')
    const wrapper = mount(VaulterDocumentNode, {
      props: { node },
      ...withClient({ documents: { content: async () => head('1') } }, {
        collaboration: { open: async () => ({ status, readOnly: ref(false), evidence, doc: {}, end() {} }) },
      }),
    })
    await flushPromises()
    expect(wrapper.attributes('data-save-state')).toBe('saving')
    evidence.value.localPendingCount = 0
    evidence.value.stage = 'synced_to_peers'
    await nextTick()
    expect(wrapper.get('[role=status]').text()).toBe('Waiting for confirmation')
    evidence.value.stage = 'checkpointed_revision'
    status.value = 'pending'
    await nextTick()
    expect(wrapper.attributes('data-save-state')).toBe('saving')
    status.value = 'saved'
    await nextTick()
    expect(wrapper.get('[role=status]').text()).toBe('Saved')
  })
})
