<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import type { NodeId } from '../api/types'
import { useVaulterI18n } from '../i18n'

// Drive breadcrumb: the root → current-node ancestry as clickable crumbs. Fed the node's
// `breadcrumb` (`include=breadcrumb`: only the ancestors the caller may see, root-first).
// Navigation is emit-only — the host (VaulterDrive) decides what `navigate(null=root)` does.
// Long paths collapse in the middle into an accessible menu of hidden ancestor levels.
// In `compact` mode (narrow screens), the parent and current folder stay visible while
// the root and earlier ancestors move into the menu so full names remain reachable.
const props = withDefaults(
  defineProps<{
    /** Root → current ancestry. Empty = at the root. */
    path?: Array<{ id: NodeId, name: string }>
    /** The label of the root crumb (defaults to the localized breadcrumb.root message). */
    rootLabel?: string
    /** Maximum number of visible trailing crumbs before middle levels collapse into a menu. */
    maxVisible?: number
    /** Compact narrow-screen presentation keeping parent + current visible with earlier levels in the menu. */
    compact?: boolean
  }>(),
  {
    path: () => [],
    rootLabel: undefined,
    maxVisible: 3,
    compact: false,
  },
)

const emit = defineEmits<{
  /** Navigate to an ancestor (or `null` for the drive root). */
  navigate: [nodeId: NodeId | null]
}>()

const { t } = useVaulterI18n()

const rootRef = ref<HTMLElement | null>(null)
const toggleRef = ref<HTMLButtonElement | null>(null)
const menuOpen = ref(false)

const effectiveRootLabel = computed(() => props.rootLabel ?? t('breadcrumb.root'))
const navLabel = computed(() => t('breadcrumb.label'))
const showHiddenLabel = computed(() => t('breadcrumb.showHidden'))

const visibleLimit = computed(() => {
  const configured = Math.max(1, props.maxVisible)
  return props.compact ? Math.min(2, configured) : configured
})

const hideRootInMenu = computed(() => props.compact && props.path.length > visibleLimit.value)

const splitIndex = computed(() => Math.max(0, props.path.length - visibleLimit.value))

const hiddenCrumbs = computed(() => props.path.slice(0, splitIndex.value))
const visibleCrumbs = computed(() => props.path.slice(splitIndex.value))
const hasHiddenMenu = computed(() => hiddenCrumbs.value.length > 0 || hideRootInMenu.value)

function go(nodeId: NodeId | null): void {
  menuOpen.value = false
  emit('navigate', nodeId)
}

function toggleMenu(): void {
  menuOpen.value = !menuOpen.value
}

function closeMenu(returnFocus = false): void {
  if (!menuOpen.value) return
  menuOpen.value = false
  if (returnFocus) {
    toggleRef.value?.focus()
  }
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape' && menuOpen.value) {
    event.preventDefault()
    event.stopPropagation()
    closeMenu(true)
  }
}

function onDocumentPointerDown(event: Event): void {
  if (!menuOpen.value) return
  const target = event.target as globalThis.Node | null
  if (target && rootRef.value?.contains(target)) return
  closeMenu(false)
}

watch(() => props.path, () => {
  menuOpen.value = false
})

onMounted(() => {
  if (typeof document !== 'undefined') {
    document.addEventListener('pointerdown', onDocumentPointerDown)
  }
})

onBeforeUnmount(() => {
  if (typeof document !== 'undefined') {
    document.removeEventListener('pointerdown', onDocumentPointerDown)
  }
})
</script>

<template>
  <nav
    ref="rootRef"
    class="vaulter-breadcrumb"
    :class="{ 'is-compact': compact, 'is-collapsed': hasHiddenMenu }"
    :data-collapsed="hasHiddenMenu ? 'true' : undefined"
    :aria-label="navLabel"
    @keydown="onKeydown"
  >
    <button
      v-if="!hideRootInMenu"
      type="button"
      class="vaulter-breadcrumb__root vaulter-breadcrumb__crumb"
      :title="effectiveRootLabel"
      @click="go(null)"
    >
      <slot name="root">{{ effectiveRootLabel }}</slot>
    </button>

    <template v-if="hasHiddenMenu">
      <span v-if="!hideRootInMenu" class="vaulter-breadcrumb__sep" aria-hidden="true">/</span>
      <span class="vaulter-breadcrumb__overflow">
        <button
          ref="toggleRef"
          type="button"
          class="vaulter-breadcrumb__toggle"
          :aria-label="showHiddenLabel"
          :aria-expanded="menuOpen"
          aria-haspopup="menu"
          @click="toggleMenu"
        >
          …
        </button>
        <div
          v-if="menuOpen"
          class="vaulter-breadcrumb__menu"
          role="menu"
          :aria-label="showHiddenLabel"
        >
          <button
            v-if="hideRootInMenu"
            type="button"
            role="menuitem"
            class="vaulter-breadcrumb__menu-item vaulter-breadcrumb__menu-root"
            :title="effectiveRootLabel"
            @click="go(null)"
          >
            <slot name="root">{{ effectiveRootLabel }}</slot>
          </button>
          <button
            v-for="crumb in hiddenCrumbs"
            :key="crumb.id"
            type="button"
            role="menuitem"
            class="vaulter-breadcrumb__menu-item"
            :title="crumb.name"
            @click="go(crumb.id)"
          >
            <slot name="crumb" :node="crumb" :is-current="false">{{ crumb.name }}</slot>
          </button>
        </div>
      </span>
    </template>

    <template v-for="(crumb, index) in visibleCrumbs" :key="crumb.id">
      <span
        v-if="index > 0 || !hideRootInMenu || hasHiddenMenu"
        class="vaulter-breadcrumb__sep"
        aria-hidden="true"
      >/</span>
      <button
        type="button"
        class="vaulter-breadcrumb__crumb"
        :class="{ 'is-parent': index === visibleCrumbs.length - 2, 'is-current': index === visibleCrumbs.length - 1 }"
        :title="crumb.name"
        :aria-current="index === visibleCrumbs.length - 1 ? 'page' : undefined"
        @click="go(crumb.id)"
      >
        <slot name="crumb" :node="crumb" :is-current="index === visibleCrumbs.length - 1">{{ crumb.name }}</slot>
      </button>
    </template>
  </nav>
</template>

<style scoped>
.vaulter-breadcrumb {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.25rem;
  min-width: 0;
  color: var(--vaulter-text, inherit);
}
.vaulter-breadcrumb__crumb {
  max-width: 14rem;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.vaulter-breadcrumb__sep {
  color: var(--vaulter-muted, inherit);
  flex-shrink: 0;
}
.vaulter-breadcrumb__overflow {
  position: relative;
  display: inline-flex;
  align-items: center;
}
.vaulter-breadcrumb__menu {
  position: absolute;
  top: 100%;
  left: 0;
  z-index: 20;
  min-width: 10rem;
  max-width: min(20rem, 90vw);
  margin-top: 0.25rem;
  padding: 0.25rem;
  display: flex;
  flex-direction: column;
  gap: 0.125rem;
  background: var(--vaulter-surface, #fff);
  color: var(--vaulter-text, inherit);
  border: 1px solid var(--vaulter-border, #e2e8f0);
  border-radius: var(--vaulter-radius, 0.5rem);
  box-shadow: 0 8px 24px rgba(0, 0, 0, 0.12);
}
.vaulter-breadcrumb__menu-item {
  width: 100%;
  text-align: left;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
@media (max-width: 480px) {
  .vaulter-breadcrumb__crumb {
    max-width: 9rem;
  }
}
</style>
