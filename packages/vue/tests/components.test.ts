import { describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import VaulterCommentsPanel from '../src/components/VaulterCommentsPanel.vue'
import { pageOf } from './support/nodes'
import { withClient } from './support/mount'

/** A client mock exposing just the comment surface the panel drives. */
function mockClient(overrides: Record<string, unknown> = {}) {
  return {
    comments: {
      list: vi.fn().mockResolvedValue(pageOf([])),
      add: vi.fn(),
      resolve: vi.fn(),
      remove: vi.fn(),
      ...overrides,
    },
  }
}

describe('VaulterCommentsPanel', () => {
  it('shows a deleted placeholder and the surviving reply', async () => {
    const client = mockClient({
      list: vi.fn().mockResolvedValue(pageOf([
        { id: '1', deleted_at: '2026-01-01T00:00:00Z', body: '' },
        { id: '2', parent_id: '1', deleted_at: null, author: { type: 'user', id: '2' }, body: 'Reply' },
      ])),
    })
    const wrapper = mount(VaulterCommentsPanel, { props: { nodeId: '42' }, ...withClient(client) })
    await flushPromises()
    expect(wrapper.findAll('li').map((item) => item.text())).toEqual(['Comment deleted', 'user#2: Reply'])
  })

  it('mounts and loads the node\'s comments on mount', async () => {
    const client = mockClient({
      list: vi.fn().mockResolvedValue(pageOf([
        { id: '1', node_id: '42', parent_id: null, author: { type: 'user', id: '1' }, body: 'Hi', anchor: null, resolved_at: null, resolved_by: null, created_at: '2026-01-01T00:00:00Z' },
      ])),
    })
    const wrapper = mount(VaulterCommentsPanel, { props: { nodeId: '42' }, ...withClient(client) })

    expect(wrapper.classes()).toContain('vaulter-comments-panel')
    await flushPromises()
    expect(client.comments.list).toHaveBeenCalledWith('42')
    expect(wrapper.text()).toContain('Hi')
  })

  it('does not auto-load when autoLoad is false', () => {
    const client = mockClient()
    mount(VaulterCommentsPanel, { props: { nodeId: '42', autoLoad: false }, ...withClient(client) })

    expect(client.comments.list).not.toHaveBeenCalled()
  })

  it('keeps a denied comment response local to its host and preserves the error slot', async () => {
    const response = {
      id: 'note', node_id: '42', parent_id: null, author: { type: 'user', id: '1' }, body: 'Private thread',
      anchor: null, resolved_at: null, resolved_by: null, created_at: '2026-01-01T00:00:00Z',
    }
    const permitted = mockClient({ list: vi.fn().mockResolvedValue(pageOf([response])) })
    const forbidden = mockClient({ list: vi.fn().mockRejectedValue(new Error('Forbidden')) })
    const props = { nodeId: '42' }
    const left = mount(VaulterCommentsPanel, { props, ...withClient(permitted) })
    const right = mount(VaulterCommentsPanel, {
      props,
      slots: { error: ({ error }) => h('span', { class: 'host-error' }, error instanceof Error ? error.message : String(error)) },
      ...withClient(forbidden),
    })
    await flushPromises()
    expect(permitted.comments.list).toHaveBeenCalledWith('42')
    expect(forbidden.comments.list).toHaveBeenCalledWith('42')
    expect(left.text()).toContain('Private thread')
    expect(left.find('[role="alert"]').exists()).toBe(false)
    expect(right.find('.vaulter-comments-panel__item').exists()).toBe(false)
    expect(right.get('[role="alert"] .host-error').text()).toBe('Forbidden')
  })

  it('announces a failed load and offers the next page', async () => {
    const failing = mockClient({ list: vi.fn().mockRejectedValue(new Error('boom')) })
    const failed = mount(VaulterCommentsPanel, { props: { nodeId: '42' }, ...withClient(failing) })
    await flushPromises()
    expect(failed.find('[role="alert"]').text()).toBe('Could not load comments.')

    const paged = mockClient({ list: vi.fn().mockResolvedValue(pageOf([], 'next-cursor')) })
    const more = mount(VaulterCommentsPanel, { props: { nodeId: '42' }, ...withClient(paged) })
    await flushPromises()
    expect(more.find('.vaulter-comments-panel__more').exists()).toBe(true)
  })
})
