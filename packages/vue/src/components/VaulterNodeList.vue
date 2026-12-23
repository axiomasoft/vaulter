<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useVaulterI18n, type VaulterMessageKey } from '../i18n'
import { humanByteSize, nodeIconKind, type NodeIconKind } from './drive/nodeDisplay'
import { useSelection, type VaulterPreviewSlot, type VaulterSelectionChange, type VaulterSelectionProps } from './drive/selection'
import type { Node, NodeId } from '../api/types'

// The Drive node listing — a list or grid of nodes with a kind/mime icon, name, size and
// modified date, built as a WAI-ARIA listbox. Selection + double-click/Enter → open.
// Keyboard: Up/Down/Home/End move focus (one tab stop, roving tabindex), Enter opens,
// Space selects or toggles, F2 asks to rename, Delete asks to trash. After a node leaves the list
// (trash, move, purge) focus lands on its neighbour instead of falling back to the page.
// Per-row actions are gated on `node.abilities` (an action the actor can't do is never
// offered, by button or by key) and surfaced both as default buttons and via the `actions`
// slot. Headless by default: minimal scoped styles, class hooks + slots throughout.

/** The destructive/standard row actions the list can offer. */
export type NodeAction = 'rename' | 'move' | 'copy' | 'trash' | 'restore' | 'purge' | 'download' | 'share'

/** Maps a {@link NodeAction} to the ability that must be true to offer it. */
const ACTION_ABILITY: Record<NodeAction, keyof Node['abilities']> = {
  rename: 'edit',
  move: 'move',
  copy: 'copy',
  trash: 'trash',
  restore: 'restore',
  purge: 'delete',
  download: 'download',
  share: 'share',
}

const props = withDefaults(
  defineProps<VaulterSelectionProps & {
    nodes: Node[]
    viewMode?: 'list' | 'grid'
    /** The currently-selected node id (single-select). */
    selectedId?: NodeId | null
    /** Which row actions to offer (still filtered by each node's abilities). */
    actions?: NodeAction[]
    loading?: boolean
    /** The accessible name of the listbox. */
    label?: string
  }>(),
  {
    viewMode: 'list',
    selectedId: null,
    actions: () => ['rename', 'move', 'trash', 'download', 'share'],
    loading: false,
    label: undefined,
  },
)

const { t } = useVaulterI18n()

const resolvedLabel = computed(() => props.label ?? t('list.label'))

function actionLabel(action: NodeAction): string {
  return t(`action.${action}` as VaulterMessageKey)
}

const emit = defineEmits<{
  'select': [node: Node]
  'update:selectedIds': [ids: readonly NodeId[]]
  'selection-change': [change: VaulterSelectionChange]
  /** A double-click (or Enter) — the host opens the node (navigate/edit/preview). */
  'open': [node: Node]
  /** A row action was invoked — the host/parent runs the matching composable call. */
  'action': [action: NodeAction, node: Node]
}>()

defineSlots<{
  preview?: (props: VaulterPreviewSlot) => unknown
  icon?: (props: { node: Node, kind: NodeIconKind }) => unknown
  name?: (props: { node: Node }) => unknown
  actions?: (props: { node: Node, actions: NodeAction[], run: (action: NodeAction) => void }) => unknown
  empty?: () => unknown
  loading?: () => unknown
}>()

const selection = useSelection(props, () => props.nodes, () => props.selectedId, (change) => {
  emit('update:selectedIds', change.ids)
  emit('selection-change', change)
})
const { multiple, selected } = selection
const isEmpty = computed(() => !props.loading && props.nodes.length === 0)

const list = ref<HTMLElement | null>(null)
/** The row that owns the single tab stop and the keyboard focus. */
const focusedId = ref<NodeId | null>(null)
let anchorId: NodeId | null = null

/** The actions offered for a node: the requested set ∩ the node's abilities. */
function actionsFor(node: Node): NodeAction[] {
  return node.abilities.view ? props.actions.filter((action) => node.abilities[ACTION_ABILITY[action]]) : []
}

/** Exactly one row is a tab stop: the focused one, else the selected one, else the first. */
const tabStop = computed(() => props.nodes.find((node) => node.id === focusedId.value)?.id
  ?? props.nodes.find((node) => selected.value.has(node.id))?.id
  ?? props.nodes[0]?.id)

function itemElement(nodeId: NodeId): HTMLElement | null {
  const rows = list.value?.querySelectorAll<HTMLElement>('[data-node-id]') ?? []

  return Array.from(rows).find((row) => row.dataset.nodeId === nodeId) ?? null
}

/** Move keyboard focus to a row. */
function focusNode(nodeId: NodeId): void {
  focusedId.value = nodeId
  void nextTick(() => itemElement(nodeId)?.focus())
}

function onSelect(node: Node, event: MouseEvent | KeyboardEvent): void {
  if (!selection.canSelect(node)) return
  focusedId.value = node.id
  const keyboard = event instanceof KeyboardEvent
  const reason = keyboard ? 'keyboard' : 'pointer'

  if (!multiple.value) {
    selection.commit([node.id], reason)
    emit('select', node)
    return
  }

  if (event.shiftKey) {
    const end = props.nodes.indexOf(node)
    const start = props.nodes.findIndex((candidate) => candidate.id === anchorId && selection.canSelect(candidate))
    if (start >= 0) {
      const range = props.nodes.slice(Math.min(start, end), Math.max(start, end) + 1)
      selection.commit(range.filter(selection.canSelect).map((candidate) => candidate.id), reason)
      return
    }
  }

  anchorId = node.id
  if (!event.shiftKey && (keyboard || event.ctrlKey || event.metaKey)) {
    const next = new Set(selected.value)
    if (!next.delete(node.id)) next.add(node.id)
    selection.commit([...next], reason)
  } else {
    selection.commit([node.id], reason)
  }
}

function isRowClick(event: MouseEvent): boolean {
  return !(event.target as Element).closest('button, input, select, textarea, a[href], [contenteditable]')
}

function onOpen(node: Node): void {
  if (node.abilities.view) emit('open', node)
}

function onAction(action: NodeAction, id: NodeId, event?: KeyboardEvent): void {
  if (props.loading) return
  const node = props.nodes.find((row) => row.id === id)
  if (node && actionsFor(node).includes(action)) {
    event?.preventDefault()
    emit('action', action, node)
  }
}

function onKeydown(event: KeyboardEvent, node: Node, index: number): void {
  // Keys pressed on a button inside the row belong to that button.
  if (event.target !== event.currentTarget) {
    return
  }

  if (multiple.value && (event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'a') {
    event.preventDefault()
    const visible = props.nodes.filter(selection.canSelect).map((candidate) => candidate.id)
    selection.commit([...selected.value, ...visible], 'keyboard')
    return
  }

  const last = props.nodes.length - 1
  const move = (to: number): void => {
    event.preventDefault()
    const target = props.nodes[Math.max(0, Math.min(last, to))]
    if (target) {
      focusNode(target.id)
    }
  }

  switch (event.key) {
    case 'ArrowDown': return move(index + 1)
    case 'ArrowUp': return move(index - 1)
    case 'Home': return move(0)
    case 'End': return move(last)
    case 'Enter':
      event.preventDefault()
      return onOpen(node)
    case ' ':
      event.preventDefault()
      return onSelect(node, event)
    case 'F2': return onAction('rename', node.id, event)
    case 'Delete': return onAction('trash', node.id, event)
  }
}

// When the focused row disappears (trashed, moved, purged) hand the focus to its neighbour:
// the row that took its place, or the new last row when it was the last one.
watch(selection.unavailable, (unavailable, previous) => {
  if (selection.ids.value.some((id) => unavailable.has(id) && !previous.has(id))) {
    selection.commit(selection.ids.value, 'unavailable')
  }
})

watch(() => props.selectedIds, (ids) => {
  if (ids?.length === 0) anchorId = null
})

watch(
  () => props.nodes.map((node) => node.id),
  (ids, previousIds) => {
    const gone = focusedId.value !== null && !ids.includes(focusedId.value)

    if (gone) {
      // The watcher runs before the DOM patch, so the removed row still holds the focus here.
      const hadFocus = list.value?.contains(document.activeElement) ?? false
      const neighbour = ids[Math.min(previousIds.indexOf(focusedId.value!), ids.length - 1)] ?? null
      focusedId.value = neighbour
      if (hadFocus && neighbour !== null) {
        void nextTick(() => itemElement(neighbour)?.focus())
      }
    }
  },
)

defineExpose({ focusNode })
</script>

<template>
  <div class="vaulter-node-list" :data-view="viewMode">
    <slot v-if="loading" name="loading">
      <p class="vaulter-node-list__loading" role="status">{{ t('viewer.loading') }}</p>
    </slot>
    <slot v-else-if="isEmpty" name="empty">
      <p class="vaulter-node-list__empty">{{ t('drive.empty') }}</p>
    </slot>
    <ul
      v-else
      ref="list"
      class="vaulter-node-list__items"
      role="listbox"
      :aria-label="resolvedLabel"
      :aria-multiselectable="multiple || undefined"
    >
      <li
        v-for="(node, index) in nodes"
        :key="node.id"
        class="vaulter-node-list__item"
        :class="{ 'is-selected': selected.has(node.id) }"
        :data-node-id="node.id"
        :data-kind="node.kind"
        :data-starred="node.viewer.starred ? 'true' : undefined"
        :data-document-type="node.presentation?.document_type ?? undefined"
        role="option"
        :aria-selected="selected.has(node.id)"
        :aria-disabled="!node.abilities.view || undefined"
        :tabindex="tabStop === node.id ? 0 : -1"
        @click="isRowClick($event) && onSelect(node, $event)"
        @dblclick="isRowClick($event) && onOpen(node)"
        @focusin="focusedId = node.id"
        @keydown="onKeydown($event, node, index)"
      >
        <slot
          v-if="node.abilities.view && $slots.preview"
          name="preview"
          :node="node"
          :kind="nodeIconKind(node)"
          :selected="selected.has(node.id)"
        >
          <span class="vaulter-node-list__icon" :class="`vaulter-node-icon--${nodeIconKind(node)}`" aria-hidden="true">
            <slot name="icon" :node="node" :kind="nodeIconKind(node)">{{ nodeIconKind(node) }}</slot>
          </span>
        </slot>
        <span v-else class="vaulter-node-list__icon" :class="`vaulter-node-icon--${nodeIconKind(node)}`" aria-hidden="true">
          <slot name="icon" :node="node" :kind="nodeIconKind(node)">{{ nodeIconKind(node) }}</slot>
        </span>
        <span class="vaulter-node-list__name">
          <slot name="name" :node="node">{{ node.name }}</slot>
        </span>
        <span class="vaulter-node-list__size">{{ node.kind === 'folder' ? '' : humanByteSize(node.size_bytes) }}</span>
        <span class="vaulter-node-list__modified">{{ node.content_modified_at ?? node.updated_at }}</span>
        <span class="vaulter-node-list__actions">
          <slot name="actions" :node="node" :actions="actionsFor(node)" :run="(action: NodeAction) => onAction(action, node.id)">
            <button
              v-for="action in actionsFor(node)"
              :key="action"
              type="button"
              class="vaulter-node-list__action"
              :class="`vaulter-node-list__action--${action}`"
              :aria-label="`${actionLabel(action)} ${node.name}`"
              @click.stop="onAction(action, node.id)"
            >
              {{ actionLabel(action) }}
            </button>
          </slot>
        </span>
      </li>
    </ul>
  </div>
</template>

<style scoped>
.vaulter-node-list[data-view='grid'] .vaulter-node-list__items {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(100%, var(--vaulter-tile-min, 8rem)), 1fr));
  gap: 0.5rem;
}
.vaulter-node-list__items {
  list-style: none;
  margin: 0;
  padding: 0;
}
.vaulter-node-list {
  color: var(--vaulter-text, inherit);
  background-color: var(--vaulter-surface, transparent);
}
.vaulter-node-list__item {
  min-height: var(--vaulter-row-height, 0);
  border-radius: var(--vaulter-radius, 0);
}
.vaulter-node-list__item.is-selected {
  outline: 2px solid var(--vaulter-accent, currentColor);
  background-color: var(--vaulter-selected, transparent);
}
.vaulter-node-list__item:focus-visible {
  outline-color: var(--vaulter-accent, currentColor);
}
.vaulter-node-list__size,
.vaulter-node-list__modified,
.vaulter-node-list__loading,
.vaulter-node-list__empty {
  color: var(--vaulter-muted, inherit);
}
</style>
