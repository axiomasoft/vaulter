import { describe, expect, it, vi } from 'vitest'
import { h, nextTick } from 'vue'
import { mount } from '@vue/test-utils'
import type { VaulterClient } from '../src/api/client'
import VaulterBreadcrumb from '../src/components/VaulterBreadcrumb.vue'
import VaulterDrive from '../src/components/VaulterDrive.vue'
import VaulterNameDialog from '../src/components/VaulterNameDialog.vue'
import VaulterNodeList from '../src/components/VaulterNodeList.vue'
import { vaulterClientKey } from '../src/composables/useVaulterClient'
import { createVaulterI18n, vaulterI18nKey } from '../src/i18n'
import { builtinViewers } from '../src/viewers/builtin'
import { createViewerRegistry, viewerRegistryKey } from '../src/viewers/registry'
import { makeNode, pageOf } from './support/nodes'

function withLocaleClient(client: unknown, locale = 'ru') {
  return {
    global: {
      provide: {
        [vaulterClientKey as symbol]: client as VaulterClient,
        [viewerRegistryKey as symbol]: createViewerRegistry(builtinViewers()),
        [vaulterI18nKey as symbol]: createVaulterI18n({ locale }),
      },
    },
  }
}

async function flushAll(): Promise<void> {
  for (let i = 0; i < 4; i += 1) {
    await Promise.resolve()
    await nextTick()
  }
}

describe('VaulterBreadcrumb — middle collapse, compact mode & i18n', () => {
  const eightFolders = Array.from({ length: 8 }, (_, idx) => ({
    id: `f-${idx + 1}`,
    name: `Folder ${idx + 1}`,
  }))

  it('collapses an 8-folder path in the middle and navigates via the overflow menu', async () => {
    const wrapper = mount(VaulterBreadcrumb, {
      attachTo: document.body,
      props: { path: eightFolders },
      ...withLocaleClient({}, 'ru'),
    })

    try {
      expect(wrapper.attributes('aria-label')).toBe('Путь')
      expect(wrapper.attributes('data-collapsed')).toBe('true')
      expect(wrapper.get('.vaulter-breadcrumb__root').text()).toBe('Диск')

      const visibleCrumbs = wrapper.findAll('.vaulter-breadcrumb__crumb:not(.vaulter-breadcrumb__root)').map((c) => c.text())
      expect(visibleCrumbs).toEqual(['Folder 6', 'Folder 7', 'Folder 8'])

      const toggle = wrapper.get('.vaulter-breadcrumb__toggle')
      expect(toggle.attributes('aria-label')).toBe('Показать скрытые папки')
      expect(toggle.attributes('aria-expanded')).toBe('false')

      await toggle.trigger('click')
      expect(toggle.attributes('aria-expanded')).toBe('true')

      const items = wrapper.findAll('.vaulter-breadcrumb__menu-item')
      expect(items.map((i) => i.text())).toEqual(['Folder 1', 'Folder 2', 'Folder 3', 'Folder 4', 'Folder 5'])

      await items[2].trigger('click')
      expect(wrapper.emitted('navigate')?.[0]).toEqual(['f-3'])
      expect(wrapper.find('.vaulter-breadcrumb__menu').exists()).toBe(false)
    } finally {
      wrapper.unmount()
    }
  })

  it('closes the overflow menu on Escape and outside pointerdown', async () => {
    const wrapper = mount(VaulterBreadcrumb, {
      attachTo: document.body,
      props: { path: eightFolders },
      ...withLocaleClient({}, 'en'),
    })

    try {
      const toggle = wrapper.get('.vaulter-breadcrumb__toggle')
      await toggle.trigger('click')
      expect(wrapper.find('.vaulter-breadcrumb__menu').exists()).toBe(true)

      await wrapper.trigger('keydown', { key: 'Escape' })
      expect(wrapper.find('.vaulter-breadcrumb__menu').exists()).toBe(false)
      expect(document.activeElement).toBe(toggle.element)

      await toggle.trigger('click')
      expect(wrapper.find('.vaulter-breadcrumb__menu').exists()).toBe(true)
      document.body.dispatchEvent(new Event('pointerdown', { bubbles: true }))
      await nextTick()
      expect(wrapper.find('.vaulter-breadcrumb__menu').exists()).toBe(false)
    } finally {
      wrapper.unmount()
    }
  })

  it('keeps parent and current visible in compact mode with root and ancestors inside menu', async () => {
    const wrapper = mount(VaulterBreadcrumb, {
      props: { path: eightFolders, compact: true },
      ...withLocaleClient({}, 'ru'),
    })

    expect(wrapper.find('.vaulter-breadcrumb__root').exists()).toBe(false)
    const visible = wrapper.findAll('.vaulter-breadcrumb__crumb').map((c) => c.text())
    expect(visible).toEqual(['Folder 7', 'Folder 8'])

    await wrapper.get('.vaulter-breadcrumb__toggle').trigger('click')
    const menuItems = wrapper.findAll('.vaulter-breadcrumb__menu-item').map((i) => i.text())
    expect(menuItems).toEqual(['Диск', 'Folder 1', 'Folder 2', 'Folder 3', 'Folder 4', 'Folder 5', 'Folder 6'])

    await wrapper.get('.vaulter-breadcrumb__menu-root').trigger('click')
    expect(wrapper.emitted('navigate')?.[0]).toEqual([null])
  })
})

describe('VaulterDrive, VaulterNodeList & VaulterNameDialog — Russian localization & search reset', () => {
  it('renders Russian labels without English command leakage and supports search clear', async () => {
    const file = makeNode({ id: 'file-1', kind: 'file', name: 'Договор.pdf' })
    const hit = makeNode({ id: 'hit-1', kind: 'file', name: 'Счёт.pdf' })
    const rootFolder = makeNode({ id: 'root', kind: 'folder', name: 'Root', abilities: { create: true } })
    const children = vi.fn().mockResolvedValue(pageOf([file]))
    const search = vi.fn().mockResolvedValue(pageOf([hit], 'next-page'))

    const wrapper = mount(VaulterDrive, {
      props: { driveId: '7' },
      ...withLocaleClient({
        drives: { get: vi.fn().mockResolvedValue({ id: '7', root_node_id: 'root' }) },
        nodes: { children, get: vi.fn().mockResolvedValue(rootFolder), search, getWithIncludes: vi.fn() },
        folders: { create: vi.fn() },
        files: { downloadUrl: (id: string) => `/dl/${id}` },
      }, 'ru'),
    })

    await flushAll()

    const text = wrapper.text()
    expect(text).toContain('Новая папка')
    expect(text).toContain('Загрузить')
    expect(text).toContain('Список')
    expect(text).toContain('Плитка')
    expect(text).toContain('Диск')
    expect(text).toContain('Переименовать')
    expect(text).toContain('Переместить')
    expect(text).toContain('В корзину')
    expect(text).toContain('Скачать')
    expect(text).toContain('Поделиться')

    for (const english of ['New folder', 'Upload', 'Load more', 'This folder is empty.', 'No matches.']) {
      expect(text).not.toContain(english)
    }

    expect(wrapper.get('.vaulter-drive__search').attributes('placeholder')).toBe('Поиск…')
    expect(wrapper.get('.vaulter-drive__search').attributes('aria-label')).toBe('Поиск файлов')
    expect(wrapper.get('.vaulter-drive__view-toggle').attributes('aria-label')).toBe('Вид списка')
    expect(wrapper.get('[role="listbox"]').attributes('aria-label')).toBe('Файлы')

    // Open New Folder dialog and verify Russian labels.
    await wrapper.get('.vaulter-drive__new-folder').trigger('click')
    await flushAll()
    expect(wrapper.get('.vaulter-name-dialog__title').text()).toBe('Новая папка')
    expect(wrapper.get('.vaulter-name-dialog__submit').text()).toBe('Создать')
    expect(wrapper.get('.vaulter-name-dialog__cancel').text()).toBe('Отмена')
    expect(wrapper.get('.vaulter-name-dialog__close').attributes('aria-label')).toBe('Закрыть')
    await wrapper.get('.vaulter-name-dialog__cancel').trigger('click')
    await flushAll()

    // Search shows localized status bar + Load more + clear button restoring folder listing.
    await wrapper.get('.vaulter-drive__search').setValue('Счёт')
    await wrapper.get('.vaulter-drive__search').trigger('keydown.enter')
    await flushAll()

    expect(wrapper.get('.vaulter-drive__search-status').text()).toContain('Результаты по запросу «Счёт»: 1')
    expect(wrapper.get('.vaulter-drive__search-clear').text()).toBe('Сбросить поиск')
    expect(wrapper.get('.vaulter-drive__more').text()).toBe('Загрузить ещё')
    expect(wrapper.findAll('.vaulter-node-list__name').map((n) => n.text())).toEqual(['Счёт.pdf'])

    await wrapper.get('.vaulter-drive__search-clear').trigger('click')
    await flushAll()

    expect(wrapper.find('.vaulter-drive__search-status').exists()).toBe(false)
    expect(wrapper.findAll('.vaulter-node-list__name').map((n) => n.text())).toEqual(['Договор.pdf'])
  })

  it('exposes search controls in the toolbar slot', async () => {
    const file = makeNode({ id: 'file-1', kind: 'file', name: 'a.txt' })
    const search = vi.fn().mockResolvedValue(pageOf([]))
    let slotApi!: { setSearchTerm: (v: string) => void; runSearch: () => Promise<void>; clearSearch: () => void }

    const wrapper = mount(VaulterDrive, {
      props: { driveId: '7' },
      slots: {
        toolbar: (slot) => {
          slotApi = slot
          return h('div', { class: 'custom-toolbar' }, slot.searchTerm)
        },
      },
      ...withLocaleClient({
        drives: { get: vi.fn().mockResolvedValue({ id: '7', root_node_id: 'root' }) },
        nodes: { children: vi.fn().mockResolvedValue(pageOf([file])), get: vi.fn().mockResolvedValue(makeNode({ id: 'root', kind: 'folder' })), search, getWithIncludes: vi.fn() },
        folders: { create: vi.fn() },
        files: {},
      }, 'ru'),
    })

    await flushAll()
    slotApi.setSearchTerm('missing')
    await slotApi.runSearch()
    await flushAll()
    expect(search).toHaveBeenCalledWith('7', 'missing')
    expect(wrapper.get('.vaulter-drive__empty').text()).toBe('Ничего не найдено.')

    slotApi.clearSearch()
    await flushAll()
    expect(wrapper.findAll('.vaulter-node-list__name').map((n) => n.text())).toEqual(['a.txt'])
  })

  it('localizes VaulterNameDialog and VaulterNodeList defaults in Russian', async () => {
    const dialog = mount(VaulterNameDialog, {
      props: { open: true, initialValue: '' },
      ...withLocaleClient({}, 'ru'),
    })
    await nextTick()
    expect(dialog.get('.vaulter-name-dialog__title').text()).toBe('Название')
    expect(dialog.get('.vaulter-name-dialog__input').attributes('aria-label')).toBe('Название')
    expect(dialog.get('.vaulter-name-dialog__submit').text()).toBe('Сохранить')
    expect(dialog.get('.vaulter-name-dialog__cancel').text()).toBe('Отмена')
    expect(dialog.get('.vaulter-name-dialog__close').attributes('aria-label')).toBe('Закрыть')

    const emptyList = mount(VaulterNodeList, {
      props: { nodes: [] },
      ...withLocaleClient({}, 'ru'),
    })
    expect(emptyList.get('.vaulter-node-list__empty').text()).toBe('Эта папка пуста.')
  })
})
