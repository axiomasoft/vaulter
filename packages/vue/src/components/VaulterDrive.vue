<script setup lang="ts">
import { computed, onMounted, ref, watch, type Ref } from 'vue'
import { useDriveNodes } from '../composables/useNodes'
import { useVaulterClient } from '../composables/useVaulterClient'
import { useVaulterI18n } from '../i18n'
import VaulterBreadcrumb from './VaulterBreadcrumb.vue'
import VaulterFolderPicker from './VaulterFolderPicker.vue'
import VaulterNameDialog from './VaulterNameDialog.vue'
import VaulterNodeList, { type NodeAction } from './VaulterNodeList.vue'
import VaulterUploader from './VaulterUploader.vue'
import type { DriveId, Node, NodeId } from '../api/types'
import type { NodeIconKind } from './drive/nodeDisplay'
import { useSelection, type VaulterPreviewSlot, type VaulterSelectionChange, type VaulterSelectionProps } from './drive/selection'

// The headline Drive file-manager: a breadcrumb, a toolbar (new folder, upload,
// view toggle, search) and the node listing. Folder opens navigate internally;
// file/document opens emit `open-node` for the host to handle. Row actions wire to
// the node mutations, with a confirm on the destructive ones.
const props = withDefaults(
  defineProps<VaulterSelectionProps & {
    driveId: DriveId
    /** The folder to open initially (null/undefined = the drive root). */
    initialParentId?: NodeId | null
    viewMode?: 'list' | 'grid'
    /** Row actions to offer (still filtered per node abilities by the list). */
    actions?: NodeAction[]
    /** A confirm gate for the destructive actions (default: window.confirm). */
    confirm?: (message: string) => boolean | Promise<boolean>
  }>(),
  {
    initialParentId: null,
    viewMode: 'list',
    actions: () => ['rename', 'move', 'trash', 'download', 'share'],
    confirm: undefined,
  },
)

const emit = defineEmits<{
  /** A non-folder node was opened — the host opens/edits/previews it. */
  'open-node': [node: Node]
  /** A node was selected (single-click). */
  'node-selected': [node: Node]
  'update:selectedIds': [ids: readonly NodeId[]]
  'selection-change': [change: VaulterSelectionChange]
  /** The Share action was triggered on a node — open the share panel for it. */
  'share-node': [node: Node]
  /** The listed folder changed (navigation). */
  'navigate': [parentId: NodeId | null]
}>()

defineSlots<{
  toolbar?: (props: {
    newFolder: () => void
    canCreate: boolean
    view: 'list' | 'grid'
    setView: (view: 'list' | 'grid') => void
    searchTerm: string
    setSearchTerm: (value: string) => void
    runSearch: () => Promise<void>
    clearSearch: () => void
  }) => unknown
  empty?: () => unknown
  error?: (props: { error: unknown, message: string }) => unknown
  preview?: (props: VaulterPreviewSlot) => unknown
  icon?: (props: { node: Node, kind: NodeIconKind }) => unknown
  name?: (props: { node: Node }) => unknown
  actions?: (props: { node: Node, actions: NodeAction[], run: (action: NodeAction) => void }) => unknown
  loading?: () => unknown
}>()

const listSlots = ['preview', 'icon', 'name', 'actions', 'loading'] as const
// Vue's template type checker treats dynamic slot props as an intersection.
type ForwardedSlotProps = VaulterPreviewSlot & Parameters<NonNullable<InstanceType<typeof VaulterNodeList>['$slots']['actions']>>[0]

const client = useVaulterClient()
const { t } = useVaulterI18n()

const {
  nodes, parentId, cursor, loading, error, conflict,
  refresh: refreshNodes, loadMore, navigate, createFolder,
  rename, move, trash, restore, purge,
} = useDriveNodes(props.driveId, () => props.initialParentId ?? null, removeFromSelection)

const view = ref<'list' | 'grid'>(props.viewMode)
const selectedId = ref<NodeId | null>(null)
const searchTerm = ref('')
const appliedSearchTerm = ref('')
const requestedSearchTerm = ref('')
const searchRemovedIds = new Set<NodeId>()
const selectionScope = ref(0)
/** The visible ancestry of the current folder (root → here). */
const breadcrumb: Ref<Array<{ id: NodeId, name: string }>> = ref([])
const canCreate = ref(false)
/** When a search is active we list search hits instead of the folder children. */
const searchResults = ref<Node[] | null>(null)
const searchCursor = ref<string | null>(null)
const searchLoading = ref(false)
/** The MOVE target picker: which node is being moved, and whether it's shown. */
const moveTarget = ref<Node | null>(null)
const pickerOpen = ref(false)

/**
 * The NAME-input dialog state, shared by new-folder and rename (replaces the old
 * browser name prompts). One instance serves both via the `mode`: 'new' creates a
 * folder from the entered name; 'rename' renames `node` (skipping an unchanged
 * name). `null` = closed. The `open` flag drives the dialog's open→seed/focus.
 */
type NameDialogState =
  | { mode: 'new', title: string, initialValue: string }
  | { mode: 'rename', node: Node, title: string, initialValue: string }
const nameDialog = ref<NameDialogState | null>(null)
const nameDialogOpen = ref(false)

const displayNodes = computed<Node[]>(() => searchResults.value ?? nodes.value)
const selection = useSelection(props, () => displayNodes.value, () => selectedId.value, (change) => {
  if (!selection.multiple.value) selectedId.value = change.ids[0] ?? null
  emit('update:selectedIds', change.ids)
  emit('selection-change', change)
})
const { ids: displayedSelection } = selection

function canSelectDisplayed(node: Node): boolean {
  return requestedSearchTerm.value === appliedSearchTerm.value && (props.isSelectable?.(node) ?? true)
}

function removeFromSelection(id: NodeId): void {
  searchRemovedIds.add(id)
  if (searchResults.value !== null) {
    searchResults.value = searchResults.value.filter((node) => node.id !== id)
  }
  selection.commit(selection.ids.value.filter((candidate) => candidate !== id), 'unavailable')
}

function resetSelectionScope(): void {
  selection.commit([], 'navigation')
  selectionScope.value += 1
}

function defaultConfirm(message: string): boolean {
  return typeof window !== 'undefined' ? window.confirm(message) : true
}

async function confirmAction(message: string): Promise<boolean> {
  return props.confirm ? props.confirm(message) : defaultConfirm(message)
}

/**
 * Run a node mutation, surfacing any failure into the shared `error` ref instead of
 * leaving an unhandled promise rejection. The dialogs/pickers dismiss BEFORE the
 * mutation is awaited, so a server reject (422 validation, 403 authorization, a name
 * conflict) would otherwise vanish with no feedback — the user would see neither the
 * change nor an error. `error` is cleared on the next `refresh`.
 */
async function runMutation(action: () => Promise<unknown>): Promise<void> {
  try {
    await action()
  } catch (caught) {
    error.value = caught
  }
}

/** A human-readable line for the current error — the API/Error message when present,
 *  else a neutral fallback (the error covers BOTH a failed listing and a failed mutation). */
const errorMessage = computed<string>(() => {
  if (conflict.value !== null) {
    return t('drive.conflict')
  }
  const caught = error.value
  if (caught instanceof Error && caught.message !== '') {
    return caught.message
  }
  return t('drive.genericError')
})

/** Refresh the breadcrumb for the current folder (root → here), if not at root. */
/** Bumped by every search, clear and navigation: only the newest search may show its hits. */
let searchSeq = 0
let breadcrumbSeq = 0
async function refreshBreadcrumb(): Promise<void> {
  const seq = ++breadcrumbSeq
  canCreate.value = false
  try {
    if (parentId.value == null) {
      breadcrumb.value = []
      const drive = await client.drives.get(props.driveId)
      const root = await client.nodes.get(drive.root_node_id)
      if (seq === breadcrumbSeq) {
        canCreate.value = root.abilities.create
      }
      return
    }
    const node = await client.nodes.getWithIncludes(parentId.value, ['breadcrumb'])
    // The user opened another folder meanwhile: this trail belongs to the one they left.
    if (seq === breadcrumbSeq) {
      breadcrumb.value = node.breadcrumb ?? []
      canCreate.value = node.abilities.create
    }
  } catch {
    // A breadcrumb fetch failure must not blank the listing.
    if (seq === breadcrumbSeq) {
      breadcrumb.value = []
      canCreate.value = false
    }
  }
}

async function refresh(): Promise<void> {
  await refreshNodes()
  await refreshBreadcrumb()
}

function resetFolderScope(): void {
  breadcrumbSeq += 1
  canCreate.value = false
  // Opening a folder ends any search: its answer must not replace the listing.
  searchSeq += 1
  searchResults.value = null
  searchCursor.value = null
  searchLoading.value = false
  searchTerm.value = ''
  appliedSearchTerm.value = ''
  requestedSearchTerm.value = ''
  searchRemovedIds.clear()
  resetSelectionScope()
}

async function goTo(into: NodeId | null): Promise<void> {
  resetFolderScope()
  await navigate(into)
  await refreshBreadcrumb()
  emit('navigate', into)
}

function onSelect(node: Node): void {
  emit('node-selected', node)
}

function onSelectionChange(change: VaulterSelectionChange): void {
  selection.commit(change.ids, change.reason)
}

function onOpen(node: Node): void {
  if (node.kind === 'folder') {
    void goTo(node.id)
    return
  }
  emit('open-node', node)
}

function onNewFolder(): void {
  if (!canCreate.value) return
  // Open the name dialog in "new folder" mode; createFolder runs on `submit`.
  nameDialog.value = { mode: 'new', title: t('drive.newFolder'), initialValue: '' }
  nameDialogOpen.value = true
}

async function onAction(action: NodeAction, node: Node): Promise<void> {
  switch (action) {
    case 'rename': {
      // Open the name dialog prefilled with the current name; rename runs on `submit`.
      nameDialog.value = { mode: 'rename', node, title: t('action.rename'), initialValue: node.name }
      nameDialogOpen.value = true
      break
    }
    case 'move': {
      // Open the folder-target picker for this node; the move runs on `picked`.
      moveTarget.value = node
      pickerOpen.value = true
      break
    }
    case 'trash': {
      if (await confirmAction(t('drive.confirmTrash', { name: node.name }))) {
        await runMutation(async () => {
          await trash(node)
          removeFromSelection(node.id)
        })
      }
      break
    }
    case 'restore': {
      await runMutation(() => restore(node))
      break
    }
    case 'purge': {
      if (await confirmAction(t('drive.confirmPurge', { name: node.name }))) {
        await runMutation(async () => {
          await purge(node)
          removeFromSelection(node.id)
        })
      }
      break
    }
    case 'download': {
      if (typeof window !== 'undefined') {
        window.open(client.files.downloadUrl(node.id), '_blank')
      }
      break
    }
    case 'share': {
      // Sharing UI lives in VaulterSharePanel — surface the share intent and selection to the host.
      emit('share-node', node)
      if (!selection.multiple.value) emit('node-selected', node)
      break
    }
  }
}

/** The picker chose a destination (null = root) — run the move, then close. */
async function onMovePicked(targetId: NodeId | null): Promise<void> {
  const node = moveTarget.value
  pickerOpen.value = false
  moveTarget.value = null
  if (node) {
    await runMutation(async () => {
      const moved = await move(node, targetId)
      if (moved.parent_id !== parentId.value) removeFromSelection(node.id)
    })
  }
}

/** The picker was dismissed — just close, no move. */
function onMovePickerClose(): void {
  pickerOpen.value = false
  moveTarget.value = null
}

/**
 * The name dialog confirmed a (trimmed, non-empty) name — run the right mutation
 * for the active mode, then close. Rename skips an unchanged name (the backend
 * would reject the no-op); new-folder always creates. Mirrors onMovePicked.
 */
async function onNameSubmit(name: string): Promise<void> {
  const state = nameDialog.value
  nameDialogOpen.value = false
  nameDialog.value = null
  if (!state) {
    return
  }
  if (state.mode === 'new') {
    await runMutation(() => createFolder({ name }))
  } else if (name !== state.node.name) {
    await runMutation(() => rename(state.node, name))
  }
}

/** The name dialog was dismissed — just close, no mutation. */
function onNameDialogClose(): void {
  nameDialogOpen.value = false
  nameDialog.value = null
}

function clearSearch(): void {
  searchTerm.value = ''
  void runSearch()
}

function setSearchTerm(value: string): void {
  searchTerm.value = value
}

function onSearchInputEvent(): void {
  if (searchTerm.value.trim() === '' && (appliedSearchTerm.value !== '' || searchResults.value !== null)) {
    void runSearch()
  }
}

async function runSearch(): Promise<void> {
  const term = searchTerm.value.trim()
  // An empty query also supersedes a search that is still in flight.
  const seq = ++searchSeq
  if (term !== requestedSearchTerm.value) {
    requestedSearchTerm.value = term
    resetSelectionScope()
    searchRemovedIds.clear()
  }
  if (term === '') {
    appliedSearchTerm.value = ''
    searchResults.value = null
    searchCursor.value = null
    searchLoading.value = false
    return
  }
  searchLoading.value = true
  try {
    const page = await client.nodes.search(props.driveId, term)
    if (seq !== searchSeq) {
      return
    }
    appliedSearchTerm.value = term
    searchResults.value = page.data.filter((node) => !searchRemovedIds.has(node.id))
    searchCursor.value = page.meta.next_cursor ?? null
    error.value = null
  } catch (caught) {
    if (seq === searchSeq) {
      requestedSearchTerm.value = appliedSearchTerm.value
      error.value = caught
    }
  } finally {
    if (seq === searchSeq) {
      searchLoading.value = false
    }
  }
}

async function loadMoreSearch(): Promise<void> {
  const term = appliedSearchTerm.value
  const next = searchCursor.value
  if (term === '' || next === null || searchLoading.value) {
    return
  }
  const seq = searchSeq
  searchLoading.value = true
  try {
    const page = await client.nodes.search(props.driveId, term, { cursor: next })
    if (seq !== searchSeq) {
      return
    }
    searchResults.value = [...(searchResults.value ?? []), ...page.data.filter((node) => !searchRemovedIds.has(node.id))]
    searchCursor.value = page.meta.next_cursor ?? null
    error.value = null
  } catch (caught) {
    if (seq === searchSeq) {
      error.value = caught
    }
  } finally {
    if (seq === searchSeq) {
      searchLoading.value = false
    }
  }
}

function onUploaded(): void {
  // A direct/resumable upload landed — re-list so the new node appears.
  if (searchResults.value === null) {
    void refresh().catch(() => undefined)
  }
}

watch(() => props.viewMode, (next) => { view.value = next })
watch(() => props.initialParentId, () => {
  resetFolderScope()
  void refreshBreadcrumb()
})

onMounted(() => {
  void refresh().catch(() => undefined)
})

defineExpose({
  refresh,
  goTo,
  nodes,
  displayNodes,
  selectedId,
  view,
  searchTerm,
  appliedSearchTerm,
  runSearch,
  clearSearch,
  searchCursor,
  loadMoreSearch,
})
</script>

<template>
  <div class="vaulter-drive" :data-view="view">
    <div class="vaulter-drive__toolbar">
      <slot
        name="toolbar"
        :new-folder="onNewFolder"
        :can-create="canCreate"
        :view="view"
        :set-view="(v: 'list' | 'grid') => (view = v)"
        :search-term="searchTerm"
        :set-search-term="setSearchTerm"
        :run-search="runSearch"
        :clear-search="clearSearch"
      >
        <button v-if="canCreate" type="button" class="vaulter-drive__new-folder" @click="onNewFolder">{{ t('drive.newFolder') }}</button>

        <VaulterUploader
          v-if="canCreate"
          class="vaulter-drive__uploader"
          :drive-id="driveId"
          :parent-id="parentId"
          @uploaded="onUploaded"
        >
          <template #dropzone="{ openPicker }">
            <button type="button" class="vaulter-drive__upload-label" @click.stop="openPicker">{{ t('drive.upload') }}</button>
          </template>
        </VaulterUploader>

        <div class="vaulter-drive__view-toggle" role="group" :aria-label="t('drive.viewMode')">
          <button
            type="button"
            class="vaulter-drive__view-list"
            :aria-pressed="view === 'list'"
            @click="view = 'list'"
          >
            {{ t('drive.viewList') }}
          </button>
          <button
            type="button"
            class="vaulter-drive__view-grid"
            :aria-pressed="view === 'grid'"
            @click="view = 'grid'"
          >
            {{ t('drive.viewGrid') }}
          </button>
        </div>

        <input
          v-model="searchTerm"
          class="vaulter-drive__search"
          type="search"
          :placeholder="t('drive.searchPlaceholder')"
          :aria-label="t('drive.searchLabel')"
          @keydown.enter.prevent="runSearch"
          @search="onSearchInputEvent"
        >
      </slot>
    </div>

    <VaulterBreadcrumb
      class="vaulter-drive__breadcrumb"
      :path="breadcrumb"
      @navigate="goTo"
    />

    <div v-if="searchResults !== null" class="vaulter-drive__search-status" role="status">
      <span class="vaulter-drive__search-summary">
        {{ t('drive.searchResults', { query: appliedSearchTerm, count: String(searchResults.length) }) }}
      </span>
      <button type="button" class="vaulter-drive__search-clear" @click="clearSearch">
        {{ t('drive.clearSearch') }}
      </button>
    </div>

    <p v-if="error" class="vaulter-drive__error" role="alert">
      <slot name="error" :error="error" :message="errorMessage">{{ errorMessage }}</slot>
    </p>

    <VaulterNodeList
      :key="selectionScope"
      class="vaulter-drive__list"
      :nodes="displayNodes"
      :view-mode="view"
      :selected-ids="displayedSelection"
      :selection-mode="selectionMode"
      :is-selectable="canSelectDisplayed"
      :actions="actions"
      :loading="searchResults === null && loading"
      @select="onSelect"
      @selection-change="onSelectionChange"
      @open="onOpen"
      @action="onAction"
    >
      <!-- The same name on both sides carries that slot's props. -->
      <template v-for="name in listSlots.filter((slot) => $slots[slot])" #[name]="slotProps">
        <slot :name="name" v-bind="slotProps as ForwardedSlotProps" />
      </template>
      <template #empty>
        <slot name="empty">
          <p class="vaulter-drive__empty">{{ searchResults ? t('drive.noMatches') : t('drive.empty') }}</p>
        </slot>
      </template>
    </VaulterNodeList>

    <button
      v-if="(searchResults === null && cursor?.next_cursor) || (searchResults !== null && searchCursor !== null)"
      type="button"
      class="vaulter-drive__more"
      @click="searchResults !== null ? loadMoreSearch() : loadMore()"
    >
      {{ t('drive.loadMore') }}
    </button>

    <VaulterFolderPicker
      v-if="moveTarget"
      class="vaulter-drive__folder-picker"
      :drive-id="driveId"
      :node="moveTarget"
      :open="pickerOpen"
      @picked="onMovePicked"
      @close="onMovePickerClose"
    />

    <VaulterNameDialog
      v-if="nameDialog"
      class="vaulter-drive__name-dialog"
      :open="nameDialogOpen"
      :title="nameDialog.title"
      :initial-value="nameDialog.initialValue"
      :confirm-label="nameDialog.mode === 'rename' ? t('action.rename') : t('name.create')"
      :placeholder="t('name.placeholder')"
      @submit="onNameSubmit"
      @close="onNameDialogClose"
    />
  </div>
</template>

<style scoped>
.vaulter-drive {
  color: var(--vaulter-text, inherit);
  background-color: var(--vaulter-surface, transparent);
  border-radius: var(--vaulter-radius, 0);
  box-shadow: inset 0 0 0 1px var(--vaulter-border, transparent);
}
.vaulter-drive__toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
}
.vaulter-drive__search {
  min-width: 0;
  flex: 1 1 10rem;
}
.vaulter-drive__search-status {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
  color: var(--vaulter-muted, inherit);
}
.vaulter-drive__error { color: var(--vaulter-danger, inherit); }
.vaulter-drive__empty { color: var(--vaulter-muted, inherit); }
</style>
