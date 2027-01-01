import { VaulterApiError } from '../errors'
import { retryDelay } from '../transport'
import type { Node } from '../types'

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

export function abortedError(): Error {
  return new Error('[Vaulter] Resumable upload aborted.')
}

export const MAX_RETRIES = 4

export async function retryChunk(error: unknown, attempt: number, signal: AbortSignal): Promise<void> {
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
