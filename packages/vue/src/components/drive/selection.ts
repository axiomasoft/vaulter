import { computed, shallowRef } from 'vue'
import type { Node, NodeId } from '../../api/types'
import type { NodeIconKind } from './nodeDisplay'

export type VaulterSelectionMode = 'single' | 'multiple'
export type VaulterSelectionReason = 'pointer' | 'keyboard' | 'navigation' | 'unavailable'

export interface VaulterSelectionProps {
  selectionMode?: VaulterSelectionMode
  selectedIds?: readonly NodeId[]
  isSelectable?: (node: Node) => boolean
}

export interface VaulterSelectionChange {
  readonly ids: readonly NodeId[]
  readonly visibleNodes: readonly Node[]
  readonly reason: VaulterSelectionReason
}

export interface VaulterPreviewSlot {
  node: Node
  kind: NodeIconKind
  selected: boolean
}

export function useSelection(
  props: VaulterSelectionProps,
  nodes: () => readonly Node[],
  legacyId: () => NodeId | null,
  changed: (change: VaulterSelectionChange) => void,
) {
  const localIds = shallowRef<readonly NodeId[]>([])
  const multiple = computed(() => props.selectionMode === 'multiple')
  const ids = computed(() => {
    const id = legacyId()
    const source = props.selectedIds ?? (multiple.value ? localIds.value : id === null ? [] : [id])
    return multiple.value ? [...new Set(source)] : source.slice(0, 1)
  })
  // Missing rows can belong to another cursor page. Only a known ineligible row
  // invalidates its ID, unless the host explicitly removes it after an operation.
  const unavailable = computed(() => new Set(nodes().filter((node) => !canSelect(node)).map((node) => node.id)))
  const selected = computed(() => new Set(ids.value.filter((id) => !unavailable.value.has(id))))

  function canSelect(node: Node): boolean {
    return node.abilities.view && (props.isSelectable?.(node) ?? true)
  }

  function commit(candidate: readonly NodeId[], reason: VaulterSelectionReason): void {
    const next = [...new Set(candidate)].filter((id) => !unavailable.value.has(id))
    if (!multiple.value) next.splice(1)
    const result = new Set(next)
    if (ids.value.length === next.length && ids.value.every((id) => result.has(id))) return

    if (multiple.value && props.selectedIds === undefined) localIds.value = next
    changed({ ids: next, visibleNodes: nodes().filter((node) => result.has(node.id)), reason })
  }

  return { ids, multiple, selected, unavailable, canSelect, commit }
}
