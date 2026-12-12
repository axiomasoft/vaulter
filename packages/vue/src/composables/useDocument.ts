import { computed, getCurrentScope, onScopeDispose, ref, shallowRef, toValue, watch, type ComputedRef, type MaybeRefOrGetter, type Ref, type ShallowRef } from 'vue'
import { useVaulterClient } from './useVaulterClient'
import { isStaleError } from './conflict'
import type { VaulterApiError } from '../api/errors'
import type { DocumentBody, DocumentContent, DocumentExport, NodeId } from '../api/types'

export type DocumentSaveState = 'loading' | 'idle' | 'dirty' | 'saving' | 'saved' | 'conflict' | 'error'

export interface UseDocumentOptions {
  /** Autosave debounce window in ms (default 800). */
  debounceMs?: number
}

export interface UseDocumentReturn {
  /** The working content (what the editor shows); starts as the loaded head. */
  content: ShallowRef<DocumentBody | null>
  /** The last content the server confirmed, with the ETag the next save sends in `If-Match`. */
  head: ShallowRef<DocumentContent | null>
  loading: Ref<boolean>
  saving: Ref<boolean>
  error: Ref<unknown>
  /** Whether the local working content has unpersisted edits. */
  dirty: ComputedRef<boolean>
  /** ISO timestamp of the latest persisted save in this session. */
  lastSavedAt: Ref<string | null>
  /** Unified save-lifecycle state for status indicators. */
  saveState: ComputedRef<DocumentSaveState>
  /**
   * Set when a save answered 412. `content` keeps the local edits. Compare with
   * the refreshed `head` before an explicit overwrite. A failed refresh or
   * unconfirmed overwrite invalidates `head`. A successful `load()` replaces the draft.
   */
  conflict: ShallowRef<VaulterApiError | null>
  /** Load the current-head content and capture its ETag. */
  load: () => Promise<DocumentContent>
  /** Set the working content and schedule a debounced autosave. */
  setContent: (content: DocumentBody) => void
  /** Force-flush a pending autosave immediately (null when none is pending). */
  flush: () => Promise<DocumentContent | null>
  /** Save now. Only a call made after a conflict is reported can overwrite that version. */
  save: () => Promise<DocumentContent>
  exportAs: (format: string, options?: { revision?: string }) => Promise<DocumentExport>
}

/**
 * Reactive editing of a document node: load its head content, edit it with a debounced
 * autosave, export it. Saves send the ETag of the content they were based on; a stale tag
 * (412) re-reads the head and sets `conflict` instead of silently overwriting. A missing tag
 * in both the response body and the exposed headers is an integration error and throws.
 */
export function useDocument(nodeId: MaybeRefOrGetter<NodeId>, options: UseDocumentOptions = {}): UseDocumentReturn {
  return useDocumentSession(nodeId, options, () => true)
}

/** @internal The component also checks current permissions when queued work actually runs. */
export function useDocumentSession(
  nodeId: MaybeRefOrGetter<NodeId>,
  options: UseDocumentOptions,
  canWrite: () => boolean,
): UseDocumentReturn {
  const client = useVaulterClient()
  const debounceMs = options.debounceMs ?? 800

  const content = shallowRef<DocumentBody | null>(null)
  const head = shallowRef<DocumentContent | null>(null)
  const loading = ref(false)
  const saving = ref(false)
  const error = ref<unknown>(null)
  const conflict = shallowRef<VaulterApiError | null>(null)
  const lastSavedAt = ref<string | null>(null)
  const editVersion = ref(0)
  // Null means the current head came from a read, even if an earlier save has a timestamp.
  const savedEditVersion = ref<number | null>(null)

  const dirty = computed<boolean>(() => editVersion.value > (savedEditVersion.value ?? 0))
  const saveState = computed<DocumentSaveState>(() => {
    if (loading.value) return 'loading'
    if (conflict.value !== null) return 'conflict'
    if (error.value !== null) return 'error'
    if (saving.value) return 'saving'
    if (dirty.value) return 'dirty'
    if (savedEditVersion.value !== null) return 'saved'
    return 'idle'
  })

  let generation = 0
  let conflictGeneration = 0
  let timer: ReturnType<typeof setTimeout> | null = null
  // Loads and saves run one at a time. A second save started while the first is in flight must
  // carry the tag the first answered, or it repeats the old one, loses the race with itself (412)
  // and can have its conflict wiped by the older success arriving late; a load must not be
  // overtaken by a save response that was already on its way.
  let queue: Promise<unknown> = Promise.resolve()

  function clearTimer(): void {
    if (timer !== null) {
      clearTimeout(timer)
      timer = null
    }
  }

  watch(
    () => toValue(nodeId),
    () => {
      generation += 1
      clearTimer()
      content.value = null
      head.value = null
      loading.value = false
      saving.value = false
      error.value = null
      conflict.value = null
      lastSavedAt.value = null
      editVersion.value = 0
      savedEditVersion.value = null
    },
  )

  watch(canWrite, allowed => {
    if (!allowed) clearTimer()
  })

  if (getCurrentScope()) {
    onScopeDispose(() => {
      generation += 1
      clearTimer()
    })
  }

  function enqueue<T>(task: () => Promise<T>): Promise<T> {
    const run = queue.then(task, task)
    queue = run.catch(() => undefined)

    return run
  }

  function load(): Promise<DocumentContent> {
    return enqueue(fetchHead)
  }

  async function fetchHead(): Promise<DocumentContent> {
    const myGen = generation
    const currentId = toValue(nodeId)
    loading.value = true
    error.value = null
    // A requested reload supersedes the comparison even if the read is denied.
    if (conflict.value !== null) {
      conflict.value = null
      head.value = null
    }
    try {
      const loaded = await client.documents.content(currentId)
      if (myGen === generation) {
        head.value = loaded
        content.value = loaded.content
        editVersion.value = 0
        savedEditVersion.value = null
      }
      return loaded
    } catch (caught) {
      if (myGen === generation) {
        error.value = caught
      }
      throw caught
    } finally {
      if (myGen === generation) {
        loading.value = false
      }
    }
  }

  function autosavePaused(): boolean {
    // A conflict needs an explicit decision. A failed retry needs a fresh head.
    return conflict.value !== null || (head.value === null && error.value !== null)
  }

  function setContent(next: DocumentBody): void {
    content.value = next
    editVersion.value += 1
    clearTimer()
    if (autosavePaused()) {
      return
    }
    const armedGen = generation
    const armedConflict = conflictGeneration
    timer = setTimeout(() => {
      timer = null
      // A failed autosave is surfaced through `error`/`conflict`; do not leave a rejection unhandled.
      void enqueue(async () => {
        // A conflict or failed overwrite may have invalidated the head while queued.
        if (armedGen === generation && canWrite() && !autosavePaused()) {
          await persist(armedGen, armedConflict)
        }
      }).catch(() => undefined)
    }, debounceMs)
  }

  async function flush(): Promise<DocumentContent | null> {
    if (timer === null || autosavePaused()) {
      return null
    }
    clearTimer()
    return save()
  }

  function save(): Promise<DocumentContent> {
    // An explicit save carries the latest content, so a pending autosave has nothing left to add.
    clearTimer()
    const myGen = generation
    const knownConflict = conflictGeneration

    return enqueue(() => persist(myGen, knownConflict))
  }

  async function persist(myGen: number, knownConflict: number): Promise<DocumentContent> {
    if (myGen !== generation || !canWrite()) {
      throw new Error('[Vaulter] This document is no longer editable.')
    }
    // A queued save may use a preceding success's tag, but never a tag read after
    // a 412 the caller had not seen. Preserve the comparison and the working draft.
    if (knownConflict !== conflictGeneration) {
      throw conflict.value ?? new Error('[Vaulter] A conflict superseded this save.')
    }
    const currentId = toValue(nodeId)

    if (content.value === null) {
      throw new Error('[Vaulter] Nothing to save — content has not been loaded or set.')
    }

    // An explicit overwrite starts a new attempt. Its outcome supersedes the old 412.
    const retrying = conflict.value !== null
    conflict.value = null
    const etag = head.value?.etag ?? null
    if (etag === null) {
      const missingTag = new Error(
        '[Vaulter] The document ETag is unknown: the server response did not expose it. '
        + 'Expose X-Vaulter-ETag and ETag through CORS, then load the document again.',
      )
      if (myGen === generation) {
        error.value = missingTag
      }
      throw missingTag
    }

    const versionAtStart = editVersion.value
    saving.value = true
    error.value = null
    try {
      const saved = await client.documents.update(currentId, content.value, { etag })
      if (myGen === generation) {
        head.value = saved
        lastSavedAt.value = new Date().toISOString()
        savedEditVersion.value = Math.max(savedEditVersion.value ?? 0, versionAtStart)
      }
      return saved
    } catch (caught) {
      if (myGen === generation) {
        if (isStaleError(caught)) {
          // Edits typed while the save was in flight armed an autosave: it would overwrite the
          // other author with the tag we are about to re-read.
          clearTimer()
          try {
            const latest = await client.documents.content(currentId)
            if (myGen === generation) {
              head.value = latest
            }
          } catch {
            // The precondition failed. The old head is no longer a comparison target.
            if (myGen === generation) {
              head.value = null
            }
          }
          if (myGen === generation) {
            // Edits can also arm a timer during the re-read. Publish the new
            // generation only now, when callers can actually see the conflict.
            clearTimer()
            conflictGeneration += 1
            conflict.value = caught
          }
        } else if (retrying) {
          // A lost response can mean the server committed. A denial can mean access changed.
          // Neither permits continuing to compare against the pre-retry head.
          clearTimer()
          head.value = null
        }
        if (myGen === generation) {
          error.value = caught
        }
      }
      throw caught
    } finally {
      if (myGen === generation) {
        saving.value = false
      }
    }
  }

  function exportAs(format: string, exportOptions?: { revision?: string }): Promise<DocumentExport> {
    return client.documents.export(toValue(nodeId), format, exportOptions)
  }

  return {
    content,
    head,
    loading,
    saving,
    error,
    dirty,
    lastSavedAt,
    saveState,
    conflict,
    load,
    setContent,
    flush,
    save,
    exportAs,
  }
}
