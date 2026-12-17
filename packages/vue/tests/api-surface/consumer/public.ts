// Consumer fixture: imports ONLY the published entrypoint name (resolved to the emitted public declarations, never ../src).
import { VaulterPlugin, createVaulterClient, useVaulterI18n } from '@vaulter/vue'
import type { VaulterClient, VaulterClientOptions, VaulterPluginOptions } from '@vaulter/vue'

export const client: (options: VaulterClientOptions) => VaulterClient = createVaulterClient
export const plugin: unknown = VaulterPlugin
export const i18n: unknown = useVaulterI18n
export type PluginOptions = VaulterPluginOptions

// Exported .vue component through the public entrypoint: $props optionality/types and $emit typing.
import { VaulterBreadcrumb } from '@vaulter/vue'

type Crumb = InstanceType<typeof VaulterBreadcrumb>
export const minimalProps: Crumb['$props'] = {}
export const fullProps: Crumb['$props'] = {
  path: [{ id: 'n1' as never, name: 'Docs' }],
  rootLabel: 'Drive',
  onNavigate: (id) => { const v: string | null = id; void v },
}
export const emitsNavigate = (c: Crumb): void => { c.$emit('navigate', null) }
// @ts-expect-error unknown event name
export const emitsUnknown = (c: Crumb): void => { c.$emit('nope') }
// @ts-expect-error payload must be a node id or null
export const emitsBadPayload = (c: Crumb): void => { c.$emit('navigate', 42) }
// @ts-expect-error rootLabel is a string
export const badProp: Crumb['$props'] = { rootLabel: 42 }

// The old editor props still work. Both the direct shell and the built-in viewer
// forward typed status slots, including the localized announcement.
import { VaulterDocumentNode, VaulterViewer } from '@vaulter/vue'
import type { Node, DocumentSaveState } from '@vaulter/vue'
type Shell = InstanceType<typeof VaulterDocumentNode>
type Viewer = InstanceType<typeof VaulterViewer>
export const documentProps = (node: Node): Shell['$props'] => ({ node })
export const statusLabel = (slot: Parameters<NonNullable<Viewer['$slots']['status']>>[0]): string => {
  const state: DocumentSaveState = slot.saveState
  return state === 'error' ? slot.message : slot.announcement
}

// The packed consumer also compiles this fixture with strict side-effect import checking.
import '@vaulter/vue/theme.css'
import { VaulterDrive, VaulterNodeList } from '@vaulter/vue'
import type { NodeId, VaulterPreviewSlot, VaulterSelectionChange, VaulterSelectionMode, VaulterSelectionProps, VaulterSelectionReason } from '@vaulter/vue'

type Drive = InstanceType<typeof VaulterDrive>
type List = InstanceType<typeof VaulterNodeList>
export const legacyListProps: List['$props'] = { nodes: [], selectedId: 'first' }
export const legacySelect = (list: List, node: Node): void => { list.$emit('select', node) }
export const legacyDriveSelect = (drive: Drive, node: Node): void => { drive.$emit('node-selected', node) }
export const multipleMode: VaulterSelectionMode = 'multiple'
export const selectionProps: VaulterSelectionProps = { selectionMode: multipleMode, selectedIds: ['first'] }
export const driveSelection: Drive['$props'] = {
  driveId: 'drive',
  ...selectionProps,
  'onUpdate:selectedIds': (ids) => { const selected: readonly NodeId[] = ids; void selected },
  'onSelection-change': (event) => { const reason: VaulterSelectionReason = event.reason; void reason },
}
export const driveChange = (drive: Drive, change: VaulterSelectionChange): void => { drive.$emit('selection-change', change) }
export const listChange = (list: List, ids: readonly NodeId[]): void => { list.$emit('update:selectedIds', ids) }
export const drivePreview = (slot: Parameters<NonNullable<Drive['$slots']['preview']>>[0]): VaulterPreviewSlot => slot
export const listPreview = (slot: Parameters<NonNullable<List['$slots']['preview']>>[0]): VaulterPreviewSlot => slot
// @ts-expect-error a selection uses string node IDs
export const invalidSelection: List['$props'] = { nodes: [], selectedIds: [42] }
// @ts-expect-error an update carries IDs, not nodes
export const invalidUpdate = (drive: Drive, node: Node): void => { drive.$emit('update:selectedIds', [node]) }
