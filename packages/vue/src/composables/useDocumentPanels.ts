import { computed, nextTick, onScopeDispose, ref, watch, type Ref } from 'vue'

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
  const exclusive = computed(() => deskWidth.value < 1400)
  watch([exclusive, panel], () => {
    if (exclusive.value && panel.value) outlineOpen.value = false
  })
  watch(outlineOpen, open => {
    if (open && exclusive.value) closePanel()
  })
  return { panel, outlineOpen, narrow, marginCards, togglePanel, closePanel }
}

export interface DocumentDock {
  expanded: Readonly<Ref<boolean>>
  focused: Ref<boolean>
  triggerFocused: Ref<boolean>
  enter: () => void
  leave: () => void
  activate: () => void
  collapse: () => void
  transfer: () => void
}

/** The host keeps the prompt, captures the selection and renders its own controls. */
export function useDocumentDock(options: {
  enabled: () => boolean
  hasDraft: () => boolean
  pending: () => boolean
  capture: () => void
  focus: () => void
}): DocumentDock {
  const open = ref(false)
  const focused = ref(false)
  const triggerFocused = ref(false)
  const expanded = computed(() => open.value || focused.value || options.pending())
  let timer: ReturnType<typeof setTimeout> | undefined
  function cancel() {
    clearTimeout(timer)
    timer = undefined
  }
  onScopeDispose(cancel)
  function enter() {
    if (!options.enabled()) return
    cancel()
    if (!open.value) options.capture()
    open.value = true
  }
  function leave() {
    cancel()
    timer = setTimeout(() => {
      if (!focused.value && !options.hasDraft() && !options.pending()) open.value = false
    }, 180)
  }
  function activate() {
    enter()
    void nextTick(() => { if (open.value) options.focus() })
  }
  function collapse() {
    cancel()
    open.value = focused.value = triggerFocused.value = false
  }
  function transfer() {
    if (!open.value) options.capture()
    collapse()
  }
  return { expanded, focused, triggerFocused, enter, leave, activate, collapse, transfer }
}
