import { computed, ref, watch, type Ref } from 'vue'

export interface DocumentPanels {
  panel: Ref<string | undefined>
  outlineOpen: Ref<boolean>
  narrow: Readonly<Ref<boolean>>
  marginCards: Readonly<Ref<boolean>>
  togglePanel: (name: string) => void
  closePanel: () => void
}

/** Use the actual host and canvas widths, including embedded editors. */
export function useDocumentPanels(deskWidth: Ref<number>, canvasWidth: Ref<number>): DocumentPanels {
  const panel = ref<string>()
  const outlineOpen = ref(false)
  const narrow = computed(() => deskWidth.value < 760)
  const marginCards = computed(() => !panel.value && canvasWidth.value >= 1120)
  function closePanel() { panel.value = undefined }
  function togglePanel(name: string) { panel.value = panel.value === name ? undefined : name }
  watch([narrow, panel], () => {
    if (narrow.value && panel.value) outlineOpen.value = false
  })
  watch(outlineOpen, open => {
    if (open && narrow.value) closePanel()
  })
  return { panel, outlineOpen, narrow, marginCards, togglePanel, closePanel }
}
