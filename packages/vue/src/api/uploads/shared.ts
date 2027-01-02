import { VaulterApiError } from '../errors'
import type { retryDelay } from '../transport'
import type { Node, UploadSession } from '../types'

export const DEFAULT_CHUNK_SIZE = 5 * 1024 * 1024

export interface ResumableUploadOptions {
  /** Chunk size in bytes; defaults to the size the server advertises for the session. */
  chunkSize?: number
  /** Progress callback: (bytesSent, totalBytes). */
  onProgress?: (sent: number, total: number) => void
}

/** What a protocol runner needs from a running upload. */
export interface UploadRun {
  signal: AbortSignal
  retryDelay: typeof retryDelay
  total: number
  chunkSize: number
  onProgress?: (sent: number, total: number) => void
}

/** A driveable resumable upload (hand-rolled, no external tus dependency). */
export interface ResumableUpload {
  /** Available after session creation, including after a failed transfer. */
  readonly uploadId: string | null
  /** Run the upload to completion, resuming from the server offset. Resolves to the created node. */
  start(): Promise<Node>
  /** Request abort: the in-flight loop stops and the session is aborted on the server. */
  abort(): Promise<void>
}

export const MAX_RETRIES = 4

export async function retryChunk(error: unknown, attempt: number, { signal, retryDelay }: UploadRun): Promise<void> {
  signal.throwIfAborted()
  const transient = error instanceof VaulterApiError
    ? error.status === 429 || (error.status >= 500 && error.status < 600)
    : error instanceof TypeError || (error instanceof DOMException && error.name === 'NetworkError')
  if (!transient || attempt >= MAX_RETRIES) throw error

  const backoff = Math.min(250 * 2 ** attempt, 1000)
  const requested = error instanceof VaulterApiError ? (error.retryAfterSeconds ?? 0) * 1000 : 0
  if (requested > 2_147_483_647) throw error
  await retryDelay(Math.max(backoff, requested), signal)
}

export function createUploadRun(
  session: UploadSession,
  file: Blob,
  opts: ResumableUploadOptions,
  signal: AbortSignal,
  retryDelay: UploadRun['retryDelay'],
): UploadRun {
  if (session.protocol === 'direct' || (session.total_size_bytes != null && session.total_size_bytes !== file.size)) {
    throw new Error('[Vaulter] Incompatible upload session or file size.')
  }
  const chunkSize = opts.chunkSize ?? (session.chunk_size > 0 ? session.chunk_size : DEFAULT_CHUNK_SIZE)
  if (!Number.isSafeInteger(chunkSize) || chunkSize <= 0) throw new Error('[Vaulter] Invalid chunk size.')
  return { signal, retryDelay, total: file.size, chunkSize, onProgress: opts.onProgress }
}
