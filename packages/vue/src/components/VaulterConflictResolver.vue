<script setup lang="ts">
import { ref } from 'vue'
import {
  useConflictResolution,
  type ConflictChoice,
  type ConflictResolutionEntry,
  type ConflictResolutionPorts,
  type MergePlanSnapshot,
} from '../composables/useConflictResolution'
import { useVaulterI18n } from '../i18n'

const props = withDefaults(
  defineProps<{
    plan: MergePlanSnapshot
    ports: ConflictResolutionPorts
    initialResolutions?: readonly ConflictResolutionEntry[]
    canExport?: boolean
    showBase?: boolean
  }>(),
  {
    initialResolutions: undefined,
    canExport: false,
    showBase: false,
  },
)

const emit = defineEmits<{
  close: []
  committed: [resultRevision: string | null]
  revoked: []
}>()

const { t } = useVaulterI18n()
const baseVisible = ref(props.showBase)

const resolver = useConflictResolution({
  plan: props.plan,
  ports: props.ports,
  initialResolutions: props.initialResolutions,
  canExport: props.canExport,
  onRevoked: () => emit('revoked'),
})

function onChoiceChange(id: string, choice: ConflictChoice): void {
  const current = resolver.resolutions.value[id]
  resolver.selectChoice(id, choice, choice === 'manual' ? (current?.text ?? '') : undefined)
}

function onManualInput(id: string, event: Event): void {
  const target = event.target as HTMLInputElement
  resolver.selectChoice(id, 'manual', target.value)
}

async function onApply(): Promise<void> {
  await resolver.submit()
  if (resolver.status.value === 'committed') {
    emit('committed', resolver.resultRevision.value)
  }
}

async function onDefer(): Promise<void> {
  await resolver.defer()
  emit('close')
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    event.preventDefault()
    void onDefer()
    return
  }
  if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
    event.preventDefault()
    resolver.nextConflict()
  }
}
</script>

<template>
  <section
    class="vaulter-conflict-resolver"
    role="region"
    :aria-label="t('conflict.title')"
    tabindex="-1"
    @keydown="onKeydown"
  >
    <p v-if="resolver.status.value === 'revoked'" class="vaulter-conflict-resolver__alert" role="alert">
      {{ t('conflict.revoked') }}
    </p>

    <template v-else-if="resolver.snapshot.value">
      <header class="vaulter-conflict-resolver__header">
        <h2>{{ t('conflict.title') }}</h2>
        <span class="vaulter-conflict-resolver__counter" role="status" aria-live="polite">
          {{ t('conflict.unresolved', { count: String(resolver.unresolvedCount.value) }) }}
        </span>
      </header>

      <p v-if="resolver.status.value === 'stale'" class="vaulter-conflict-resolver__alert" role="alert">
        {{ t('conflict.staleRemote') }}
      </p>
      <p v-else-if="resolver.status.value === 'checking' || resolver.status.value === 'unknown'" role="status" aria-live="polite">
        {{ t('conflict.checking') }}
      </p>

      <div class="vaulter-conflict-resolver__toolbar">
        <button type="button" @click="baseVisible = !baseVisible">
          {{ baseVisible ? t('conflict.hideBase') : t('conflict.showBase') }}
        </button>
        <button type="button" @click="resolver.prevConflict()">{{ t('conflict.prev') }}</button>
        <button type="button" @click="resolver.nextConflict()">{{ t('conflict.next') }}</button>
      </div>

      <article
        v-for="(fragment, index) in resolver.conflicts.value"
        :key="fragment.id"
        class="vaulter-conflict-resolver__item"
        :data-active="index === resolver.activeIndex.value ? 'true' : 'false'"
        :data-conflict-id="fragment.id"
      >
        <h3>{{ fragment.label ?? fragment.location }}</h3>
        <p v-if="fragment.author">{{ fragment.author }}</p>

        <div class="vaulter-conflict-resolver__versions">
          <div v-if="baseVisible && fragment.baseValue !== undefined">
            <strong>{{ t('conflict.base') }}</strong>
            <span>{{ fragment.baseValue }}</span>
          </div>
          <div>
            <strong>{{ t('conflict.local') }}</strong>
            <span>{{ fragment.localValue }}</span>
          </div>
          <div>
            <strong>{{ t('conflict.remote') }}</strong>
            <span>{{ fragment.remoteValue }}</span>
          </div>
        </div>

        <p v-if="resolver.hints.value[fragment.id]" class="vaulter-conflict-resolver__hint">
          {{ t('conflict.hintReused') }}
        </p>

        <div role="radiogroup" :aria-label="fragment.label ?? fragment.location" class="vaulter-conflict-resolver__choices">
          <label v-for="choice in fragment.choices" :key="choice">
            <input
              type="radio"
              :name="`conflict-${fragment.id}`"
              :value="choice"
              :checked="resolver.resolutions.value[fragment.id]?.choice === choice"
              @change="onChoiceChange(fragment.id, choice)"
            >
            <span>{{ t(`conflict.choice.${choice}` as 'conflict.choice.local' | 'conflict.choice.remote' | 'conflict.choice.manual') }}</span>
          </label>
        </div>

        <input
          v-if="resolver.resolutions.value[fragment.id]?.choice === 'manual'"
          type="text"
          :value="resolver.resolutions.value[fragment.id]?.text ?? ''"
          :aria-label="t('conflict.manualInput')"
          @input="onManualInput(fragment.id, $event)"
        >
      </article>

      <footer class="vaulter-conflict-resolver__footer">
        <button type="button" @click="onDefer">{{ t('conflict.defer') }}</button>
        <button v-if="resolver.canExport.value && props.ports.saveCopy" type="button" @click="resolver.saveCopy()">
          {{ t('conflict.saveCopy') }}
        </button>
        <button
          v-if="resolver.status.value === 'checking' || resolver.status.value === 'unknown'"
          type="button"
          @click="resolver.checkPendingStatus()"
        >
          {{ t('conflict.checkStatus') }}
        </button>
        <button
          type="button"
          :disabled="!resolver.canApply.value"
          @click="onApply"
        >
          {{ t('conflict.apply') }}
        </button>
      </footer>
    </template>
  </section>
</template>

<style scoped>
.vaulter-conflict-resolver {
  display: grid;
  gap: 12px;
  padding: 12px;
  border: 1px solid var(--vaulter-border, #d0d7de);
  border-radius: var(--vaulter-radius, 8px);
}
.vaulter-conflict-resolver__header,
.vaulter-conflict-resolver__toolbar,
.vaulter-conflict-resolver__footer,
.vaulter-conflict-resolver__choices {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
}
.vaulter-conflict-resolver__versions {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
  gap: 8px;
}
.vaulter-conflict-resolver__item {
  border: 1px solid var(--vaulter-border, #d0d7de);
  border-radius: 6px;
  padding: 10px;
}
.vaulter-conflict-resolver__item[data-active='true'] {
  outline: 2px solid var(--vaulter-accent, #0969da);
}
.vaulter-conflict-resolver__alert {
  color: var(--vaulter-danger, #cf222e);
}
</style>
