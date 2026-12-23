<script setup lang="ts">
import { computed, inject, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { VaulterApiError } from '../api/errors'
import type { DocumentBody, Node } from '../api/types'
import { VaulterCollaborationKey, type CollaborationHandle } from '../collaboration-adapter'
import { useDocumentSession, type DocumentLoadOptions, type DocumentSaveState } from '../composables/useDocument'
import { useVaulterClient } from '../composables/useVaulterClient'
import { useVaulterI18n } from '../i18n'

// The headless editing shell of a document node (the built-in `vaulter/tiptap` viewer): it
// loads the head content with its ETag, runs the debounced autosave, and — when the host installed
// a collaboration adapter and the node's presentation says it is
// collaborative — opens a realtime session through it. The EDITOR is the host's: fill the default
// slot (or register your own viewer under the key), bind `ydoc` to TipTap via the Collaboration
// extension in collaborative mode, and call `set-content` otherwise.
//
// Without an adapter, or when the adapter answers 404 (the route of an inactive module) or
// 409 collaboration_unavailable, the autosave path runs with the document's `state_version`.
//
// In collaborative mode the debounced autosave is bypassed (the hub persists the updates) and the
// slot gets NO `content`: the hub seeds the room once on the server, and an editor that also set
// the JSON would duplicate it. When the hub ends the room's generation (a restore), `ydoc` is
// replaced by a new document — rebind to it — and the content (and its ETag) is re-read. Any
// other session failure (network, 429, 5xx) leaves the editor read-only and emits
// `collaboration-failed`: autosaving into a document that has a Yjs state would reset it and
// throw the other participants out.
const props = withDefaults(
  defineProps<{
    node: Node
    readonly?: boolean
    autoLoad?: boolean
    debounceMs?: number
    /**
     * Use realtime collaboration when an adapter is installed and the node's presentation
     * declares it (`capabilities.collaborative`). Default true — set false to force the autosave path.
     */
    collaboration?: boolean
    /**
     * The document schema version the host's editor supports. A collaboration session in a
     * newer schema opens read-only and emits `schema-outdated`.
     */
    supportedSchemaVersion?: number
    /**
     * Phased import state forwarded to the slot. While not `'complete'`, the editor stays
     * read-only and no autosave/update is sent to the server.
     */
    importState?: 'reading' | 'preview' | 'complete' | 'cancelled' | 'failed'
  }>(),
  {
    readonly: false,
    autoLoad: true,
    debounceMs: 800,
    collaboration: true,
    supportedSchemaVersion: undefined,
    importState: 'complete',
  },
)

const emit = defineEmits<{
  /** The head content was loaded. */
  ready: [node: Node]
  /** A new content version was persisted (autosave or flush). */
  saved: [content: DocumentBody]
  /** A collaborative session was opened (collaborative mode only). */
  collaborating: [readonly: boolean]
  /** The document is in a newer schema than the editor supports: update the application. */
  'schema-outdated': [schemaVersion: number]
  /** The collaboration session failed for a transient/unknown reason; the editor is read-only (call `load()` to retry). */
  'collaboration-failed': [error: unknown]
  /** A save lost the race: the server's version was re-read, the local edits are kept. */
  conflict: [error: VaulterApiError]
}>()

const client = useVaulterClient()
const { t } = useVaulterI18n()
const adapter = inject(VaulterCollaborationKey, null)

// The collaboration session is opened lazily — only when an adapter is installed, the node is
// collaborative AND collaboration is enabled.
const session = shallowRef<CollaborationHandle | null>(null)
const collaborative = ref(false)
const opening = ref(props.autoLoad)

/** The session could not be opened for a reason that does not make autosave safe. */
const sessionFailed = ref(false)
const sessionError = shallowRef<unknown>(null)

// Every load() and the unmount start a new generation: a session answer that belongs to an older
// one is dropped (its session ended), or it would stay open next to the live one.
let loadGeneration = 0
let emittedOutdated = false

/**
 * The documented answers for "realtime editing is not offered here": 409 collaboration_unavailable,
 * or 404 (the route of a module that is not active).
 */
function collaborationUnavailable(caught: unknown): boolean {
  return caught instanceof VaulterApiError
    && (caught.status === 404 || (caught.status === 409 && caught.code === 'collaboration_unavailable'))
}

function endSession(): void {
  session.value?.end()
  session.value = null
}

// Collaborative with no live session (it is being reopened): nothing may be typed meanwhile.
const sessionReadOnly = computed<boolean>(() =>
  collaborative.value && (session.value === null || session.value.readOnly.value))

const isPreviewReadonly = computed<boolean>(() => props.importState !== 'complete')

/** Read-only is forced by the prop, the caller's abilities, a failed session, a read-only session, or an incomplete import. */
const isReadonly = computed<boolean>(() =>
  props.readonly
  || opening.value
  || isPreviewReadonly.value
  || !props.node.abilities.view
  || !props.node.abilities.edit
  || props.node.presentation?.type_available === false
  || sessionFailed.value
  || sessionReadOnly.value)

const {
  content,
  base,
  head,
  loading,
  saving,
  error,
  conflict,
  dirty: restDirty,
  lastSavedAt: restLastSavedAt,
  saveState: restSaveState,
  load: loadContent,
  setContent,
  flush,
  save: saveRest,
  saveAndClose,
} = useDocumentSession(
  () => props.node.id,
  { debounceMs: props.debounceMs },
  () => !isReadonly.value && !collaborative.value,
)

const connected = computed<boolean>(() => session.value?.connected?.value ?? false)
const collaborators = computed(() => session.value?.collaborators?.value ?? [])
const status = computed(() => session.value?.status.value ?? null)
const sessionEvidence = computed(() => session.value?.evidence?.value ?? null)
const sessionDraft = computed(() => session.value?.draft?.value ?? null)
const sessionDraftPersistence = computed(() => session.value?.draftPersistence?.value ?? false)

const dirty = computed<boolean>(() => {
  if (!collaborative.value) {
    return restDirty.value
  }
  const ev = sessionEvidence.value
  if (ev !== null) {
    return ev.localPendingCount > 0 || ev.stage === 'local_draft'
  }
  return status.value === 'pending'
})

const lastSavedAt = computed<string | null>(() => {
  if (!collaborative.value) {
    return restLastSavedAt.value
  }
  const ev = sessionEvidence.value
  return ev?.lastCheckpointedAt ?? ev?.lastPersistedAt ?? null
})

const saveState = computed<DocumentSaveState>(() => {
  if (opening.value || loading.value) {
    return 'loading'
  }
  if (sessionFailed.value || (collaborative.value && error.value !== null)) {
    return 'error'
  }
  if (!collaborative.value) {
    return restSaveState.value
  }
  const handle = session.value
  if (handle === null) {
    return 'loading'
  }
  if (handle.error?.value != null || handle.status.value === 'error') {
    return 'error'
  }
  const ev = handle.evidence?.value
  if (ev !== undefined) {
    switch (ev.stage) {
      case 'error':
        return 'error'
      case 'local_draft':
        return 'dirty'
      case 'synced_to_peers':
        return 'saving'
      case 'persisted':
      case 'checkpointed_revision':
        return ev.localPendingCount > 0 || handle.status.value === 'pending' ? 'saving' : 'saved'
      case 'idle':
        return 'idle'
    }
  }
  switch (handle.status.value) {
    case 'pending':
      return 'saving'
    case 'saved':
      return 'saved'
    case 'synchronized':
      return 'idle'
  }
})

const message = computed(() => {
  switch (saveState.value) {
    case 'loading': return t('viewer.loading')
    case 'idle': return head.value ? t(isReadonly.value ? 'document.readonly' : 'document.viewing') : ''
    case 'dirty': return t('document.dirty')
    case 'saving': return t('document.saving')
    case 'saved': return t('document.saved')
    case 'conflict': return t(head.value ? 'document.conflict' : 'document.refreshFailed')
    case 'error':
      if (sessionFailed.value) return t('document.sessionFailed')
      return t(dirty.value || collaborative.value ? 'document.saveFailed' : 'document.loadFailed')
  }
})

// Errors and conflicts have their own alert. Keep a single, stable polite region for other updates.
const announcement = computed(() => conflict.value || error.value ? '' : message.value)

const canDownloadDraft = computed(() => conflict.value !== null && head.value !== null && dirty.value
  && !isReadonly.value && props.node.abilities.download)

function downloadDraft(): void {
  if (!canDownloadDraft.value || content.value === null) return
  const blob = new Blob([JSON.stringify(content.value)], { type: 'application/json' })
  const link = document.createElement('a')
  link.href = URL.createObjectURL(blob)
  link.download = 'draft.json'
  link.click()
  setTimeout(() => URL.revokeObjectURL(link.href), 0)
}

async function discardSessionDraft(): Promise<void> {
  await session.value?.discardDraft?.()
}

function onChange(next: DocumentBody): void {
  // In collaborative mode the realtime session persists changes (no client autosave); in
  // read-only mode there is nothing to persist.
  if (isReadonly.value || collaborative.value) {
    return
  }
  setContent(next)
}

async function persist(): Promise<void> {
  if (isReadonly.value || collaborative.value) {
    return
  }
  await flush()
}

async function saveAll(): Promise<void> {
  if (isReadonly.value || collaborative.value || conflict.value !== null) {
    return
  }
  await saveRest()
}

async function loadAll(options?: DocumentLoadOptions): Promise<void> {
  if (conflict.value !== null && !options?.forceDiscard) {
    return
  }
  const mine = ++loadGeneration
  opening.value = true
  emittedOutdated = false
  sessionFailed.value = false
  sessionError.value = null
  collaborative.value = false
  endSession()

  if (adapter !== null && props.collaboration && props.node.presentation?.capabilities.collaborative === true) {
    try {
      const opened = await adapter.open(props.node.id, {
        client,
        supportedSchemaVersion: props.supportedSchemaVersion,
        onEpochChanged: async () => {
          await loadContent()
        },
      })
      if (mine !== loadGeneration) {
        // A newer load() (or the unmount) took over: it decides, this one just stops.
        opened.end()
        return
      }
      session.value = opened
      collaborative.value = true
      emit('collaborating', opened.readOnly.value)
    } catch (caught) {
      if (mine !== loadGeneration) {
        return
      }

      collaborative.value = false

      if (!collaborationUnavailable(caught)) {
        // Anything but "not offered here" (network, 429, 5xx, 403) says nothing about the
        // document. A document that HAS a Yjs state must not be autosaved over from here: the
        // update moves its epoch, drops the state and throws every other participant out.
        // Stay read-only on the loaded content; a later load() retries the session.
        sessionFailed.value = true
        sessionError.value = caught
        emit('collaboration-failed', caught)
      }
    }
  }

  try {
    await loadContent(options)
  } finally {
    if (mine === loadGeneration) opening.value = false
  }
  await nextTick()
  if (mine === loadGeneration) {
    emit('ready', props.node)
  }
}

watch(conflict, (next) => {
  if (next !== null) {
    emit('conflict', next)
  }
})

watch(restLastSavedAt, (savedAt) => {
  if (savedAt !== null && head.value !== null && !collaborative.value) {
    emit('saved', head.value.content)
  }
})

watch(
  () => (session.value?.schemaOutdated?.value === true ? (session.value?.schemaVersion?.value ?? null) : null),
  (version) => {
    if (version !== null && !emittedOutdated) {
      emittedOutdated = true
      emit('schema-outdated', version)
    }
  },
  { immediate: true },
)

watch(
  () => props.node.id,
  () => {
    if (props.autoLoad) {
      void loadAll().catch(() => undefined)
    }
  },
)

onMounted(() => {
  if (props.autoLoad) {
    // A load failure is captured in `error` (shown via the error slot).
    void loadAll().catch(() => undefined)
  }
})

onBeforeUnmount(() => {
  loadGeneration += 1
  endSession()
})

defineExpose({
  load: loadAll,
  flush: persist,
  save: saveAll,
  saveAndClose,
  content,
  base,
  head,
  dirty,
  saveState,
  lastSavedAt,
  saving,
  error,
  loading,
  conflict,
  collaborative,
  sessionFailed,
  sessionError,
  connected,
  collaborators,
  status,
  session,
})
</script>

<template>
  <div
    class="vaulter-document-node"
    :data-document-type="node.presentation?.document_type ?? undefined"
    :data-collaborative="collaborative ? 'true' : 'false'"
    :data-save-state="saveState"
  >
    <slot
      name="status"
      :save-state="saveState"
      :readonly="isReadonly"
      :message="message"
      :announcement="announcement"
      :dirty="dirty"
      :last-saved-at="lastSavedAt"
      :collaborative="collaborative"
      :status="status"
      :evidence="sessionEvidence"
      :draft="sessionDraft"
      :draft-persistence="sessionDraftPersistence"
      :discard-draft="discardSessionDraft"
    >
      <p class="vaulter-document-node__status" role="status" aria-atomic="true">{{ announcement }}</p>
    </slot>

    <!-- Some editors initialize editable only once, when their slot mounts. -->
    <slot v-if="opening || loading" name="loading" :message="message" />

    <slot
      v-else
      :node="node"
      :content="collaborative ? null : content"
      :head="collaborative ? null : head"
      :message="message"
      :readonly="isReadonly"
      :set-content="onChange"
      :flush="persist"
      :save="saveAll"
      :collaborative="collaborative"
      :ydoc="collaborative ? session?.doc ?? null : null"
      :connected="connected"
      :collaborators="collaborators"
      :status="status"
      :save-state="saveState"
      :dirty="dirty"
      :last-saved-at="lastSavedAt"
      :conflict="conflict"
      :import-state="props.importState"
    >
      <!-- Fallback: no editor was mounted in the slot. -->
      <div class="vaulter-document-node__fallback">
        <slot name="fallback" :node="node" :content="content">
          <p class="vaulter-document-node__fallback-note">
            {{ t('document.noEditor', { key: node.presentation?.viewer.key ?? 'vaulter/tiptap' }) }}
          </p>
        </slot>
      </div>
    </slot>

    <slot v-if="sessionFailed" name="session-failed" :error="sessionError" :reload="loadAll" />

    <p v-if="conflict && saveState === 'conflict'" class="vaulter-document-node__conflict" role="alert">
      <slot
        name="conflict"
        :error="conflict"
        :head="head"
        :base="base"
        :content="content"
        :save="saveAll"
        :reload="loadAll"
        :message="message"
        :can-download-draft="canDownloadDraft"
        :download-draft="downloadDraft"
      >
        {{ message }}
      </slot>
    </p>

    <button v-if="canDownloadDraft && !$slots.conflict" type="button" @click="downloadDraft">
      {{ t('document.downloadDraft') }}
    </button>

    <p v-if="error && saveState === 'error'" class="vaulter-document-node__error" role="alert">
      <slot name="error" :error="error" :message="message">{{ message }}</slot>
    </p>
  </div>
</template>

<style scoped>
.vaulter-document-node {
  color: var(--vaulter-text, inherit);
  background-color: var(--vaulter-surface, transparent);
  border-radius: var(--vaulter-radius, 0);
  box-shadow: inset 0 0 0 1px var(--vaulter-border, transparent);
}
.vaulter-document-node__status,
.vaulter-document-node__fallback-note { color: var(--vaulter-muted, inherit); }
.vaulter-document-node__conflict,
.vaulter-document-node__error { color: var(--vaulter-danger, inherit); }
</style>
