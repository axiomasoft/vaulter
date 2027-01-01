import { computed, getCurrentScope, onScopeDispose, ref, shallowRef, toValue, watch, type ComputedRef, type MaybeRefOrGetter, type Ref, type ShallowRef } from 'vue'
import { useVaulterClient } from './useVaulterClient'
import { isStaleError } from './conflict'
import type { VaulterApiError } from '../api/errors'
import type { DocumentBody, DocumentContent, DocumentExport, NodeId } from '../api/types'

export type DocumentSaveState = 'loading' | 'idle' | 'dirty' | 'saving' | 'saved' | 'conflict' | 'error'

export type SaveAndCloseResult =
  | { ok: true; attempts: number }
  | { ok: false; reason: 'conflict' | 'dirty' | 'error'; attempts: number; error?: unknown }

export interface UseDocumentOptions {
  /** Autosave debounce window in ms (default 800). */
  debounceMs?: number
}

export interface DocumentLoadOptions {
  /** Explicitly discard local edits and an active conflict to reload the server head. */
  forceDiscard?: boolean
}

export interface UseDocumentReturn {
  /** The working content (what the editor shows); starts as the loaded head. */
  content: ShallowRef<DocumentBody | null>
  /** The base snapshot (with its ETag) the current local edits started from. */
  base: ShallowRef<DocumentContent | null>
  /** The latest observable server head content (updated on load, save, and conflict refresh). */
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
   * Set when a save answered 412. `content` keeps the local edits (L) and `base`
   * keeps the original snapshot (B). `head` holds the refreshed server version (R).
   * In conflict state, `save()`, `flush()`, and `load()` (without `forceDiscard`)
   * refuse to overwrite or discard L.
   */
  conflict: ShallowRef<VaulterApiError | null>
  /** Load the current-head content and capture its ETag. Refuses to discard an open conflict unless `forceDiscard: true`. */
  load: (options?: DocumentLoadOptions) => Promise<DocumentContent>
  /** Set the working content and schedule a debounced autosave. */
  setContent: (content: DocumentBody) => void
  /** Force-flush a pending autosave immediately (null when none is pending or in conflict). */
  flush: () => Promise<DocumentContent | null>
  /** Save now. Refuses to perform another PUT while a conflict is active. */
  save: () => Promise<DocumentContent>
  /** Wait for queued saves, retry on new edits up to `maxRetries`, and keep tab open on conflict/dirty/error. */
  saveAndClose: (options?: { maxRetries?: number }) => Promise<SaveAndCloseResult>
  /** Monotonically increasing counter incremented on every local edit. */
  editVersion: Ref<number>
  /** Capture an immutable snapshot of B, L, R and the current editVersion for a merge attempt. */
  captureMergeAttempt: () => { base: DocumentContent | null; local: DocumentBody | null; remote: DocumentContent | null; editVersion: number }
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
  const base = shallowRef<DocumentContent | null>(null)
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
  let controller = new AbortController()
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
      conflictGeneration += 1
      controller.abort()
      controller = new AbortController()
      queue = Promise.resolve()
      clearTimer()
      content.value = null
      base.value = null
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
      controller.abort()
      clearTimer()
    })
  }

  function enqueue<T>(task: () => Promise<T>): Promise<T> {
    const run = queue.then(task, task)
    queue = run.catch(() => undefined)

    return run
  }

  function load(loadOptions?: DocumentLoadOptions): Promise<DocumentContent> {
    const { signal } = controller
    return enqueue(() => {
      signal.throwIfAborted()
      return fetchHead(loadOptions)
    })
  }

  async function fetchHead(loadOptions?: DocumentLoadOptions): Promise<DocumentContent> {
    const myGen = generation
    const currentId = toValue(nodeId)
    if (conflict.value !== null && !loadOptions?.forceDiscard) {
      throw conflict.value
    }
    loading.value = true
    error.value = null
    // An explicit forceDiscard reload supersedes the conflict comparison even if the read is denied.
    if (conflict.value !== null) {
      conflict.value = null
      head.value = null
      base.value = null
    }
    try {
      const loaded = await client.documents.content(currentId, { signal: controller.signal })
      if (myGen === generation) {
        head.value = loaded
        base.value = loaded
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
    if (knownConflict !== conflictGeneration || conflict.value !== null) {
      throw conflict.value ?? new Error('[Vaulter] A conflict superseded this save.')
    }
    const currentId = toValue(nodeId)

    if (content.value === null) {
      throw new Error('[Vaulter] Nothing to save — content has not been loaded or set.')
    }

    const etag = base.value?.etag ?? head.value?.etag ?? null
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
      const saved = await client.documents.update(currentId, content.value, { etag }, { signal: controller.signal })
      if (myGen === generation) {
        head.value = saved
        base.value = saved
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
            const latest = await client.documents.content(currentId, { signal: controller.signal })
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

  async function saveAndClose(closeOptions?: { maxRetries?: number }): Promise<SaveAndCloseResult> {
    const maxRetries = closeOptions?.maxRetries ?? 3
    clearTimer()
    const myGen = generation
    const knownConflict = conflictGeneration
    let attempts = 0

    // Wait for any in-flight save/load in the queue first.
    await enqueue(async () => undefined)

    if (myGen !== generation || !canWrite()) {
      return { ok: false, reason: 'error', attempts }
    }
    if (conflict.value !== null || knownConflict !== conflictGeneration) {
      return { ok: false, reason: 'conflict', attempts, error: conflict.value ?? undefined }
    }

    while (dirty.value && attempts < maxRetries) {
      attempts += 1
      try {
        await enqueue(() => persist(myGen, knownConflict))
      } catch (caught) {
        if (conflict.value !== null || isStaleError(caught)) {
          return { ok: false, reason: 'conflict', attempts, error: conflict.value ?? caught }
        }
        return { ok: false, reason: 'error', attempts, error: caught }
      }
      if (conflict.value !== null) {
        return { ok: false, reason: 'conflict', attempts, error: conflict.value }
      }
    }

    if (dirty.value) {
      return { ok: false, reason: 'dirty', attempts }
    }
    return { ok: true, attempts }
  }

  function exportAs(format: string, exportOptions?: { revision?: string }): Promise<DocumentExport> {
    return client.documents.export(toValue(nodeId), format, exportOptions, { signal: controller.signal })
  }

  function cloneSnapshot<T>(value: T): T {
    if (value === null || typeof value !== 'object') {
      return value
    }
    try {
      return structuredClone(value)
    } catch {
      return JSON.parse(JSON.stringify(value)) as T
    }
  }

  function captureMergeAttempt(): { base: DocumentContent | null; local: DocumentBody | null; remote: DocumentContent | null; editVersion: number } {
    return {
      base: cloneSnapshot(base.value),
      local: cloneSnapshot(content.value),
      remote: cloneSnapshot(head.value),
      editVersion: editVersion.value,
    }
  }

  return {
    content,
    base,
    head,
    loading,
    saving,
    error,
    dirty,
    lastSavedAt,
    saveState,
    conflict,
    editVersion,
    load,
    setContent,
    flush,
    save,
    saveAndClose,
    captureMergeAttempt,
    exportAs,
  }
}
