import { VaulterApiError } from '../errors'
import type { Transport } from '../transport'
import type { Node } from '../types'
import { MAX_RETRIES, retryChunk, type UploadRun } from './shared'

const TUS_VERSION = '1.0.0'

/** The authoritative server-side offset: HEAD reports min(on-disk, received_bytes). */
export async function tusOffset(transport: Transport, uploadId: string, signal?: AbortSignal): Promise<number> {
  const response = await transport.raw('HEAD', `/uploads/${uploadId}`, {
    signal,
    headers: { 'Tus-Resumable': TUS_VERSION, Accept: '*/*' },
  })
  const header = response.headers.get('Upload-Offset')
  const offset = header === null || !/^\d+$/.test(header) ? Number.NaN : Number(header)
  if (!Number.isSafeInteger(offset)) {
    throw new Error('[Vaulter] Resumable upload did not report an offset.')
  }

  return offset
}

/**
 * The tus PATCH loop: always resumes from the SERVER offset, never its own guess, and
 * finishes on the 201 that carries the created node. A zero-byte file still sends one
 * empty PATCH, because the server commits on the final chunk.
 */
export async function runTus(transport: Transport, uploadId: string, file: Blob, run: UploadRun): Promise<Node> {
  let offset: number | null = null
  let highest = 0
  let retries = 0

  function report(next: number): void {
    if (!Number.isSafeInteger(next) || next < 0 || next > run.total) {
      throw new Error('[Vaulter] Invalid upload offset.')
    }
    if (next > highest) {
      highest = next
      retries = 0
    }
    run.onProgress?.(next, run.total)
  }

  while (true) {
    run.signal.throwIfAborted()
    if (offset === null) {
      try {
        offset = await tusOffset(transport, uploadId, run.signal)
      } catch (error) {
        await retryChunk(error, retries++, run.signal)
        continue
      }
      report(offset)
    }

    const slice = file.slice(offset, Math.min(offset + run.chunkSize, run.total))
    let response: Response
    try {
      response = await transport.raw('PATCH', `/uploads/${uploadId}`, {
        signal: run.signal,
        headers: {
          'Tus-Resumable': TUS_VERSION,
          'Content-Type': 'application/offset+octet-stream',
          'Upload-Offset': String(offset),
        },
        body: slice,
      })
    } catch (error) {
      if (error instanceof VaulterApiError && error.status === 409) {
        const header = error.response?.headers.get('Upload-Offset')
        const resumed = header && /^\d+$/.test(header) ? Number(header) : Number.NaN
        if (!Number.isSafeInteger(resumed) || resumed > run.total || resumed === offset || retries++ >= MAX_RETRIES) {
          throw error
        }
        offset = resumed
        report(offset)
      } else {
        await retryChunk(error, retries++, run.signal)
        // The PATCH may have landed even though its response was lost.
        offset = null
      }
      continue
    }

    const next = Number(response.headers.get('Upload-Offset') ?? offset + slice.size)
    report(next)

    // 204 = more chunks expected; 201 = all bytes are in and the node exists.
    if (response.status === 201) {
      return ((await response.json()) as { data: Node }).data
    }
    if (next <= offset || next === run.total) {
      throw new Error('[Vaulter] Resumable upload ended without a created node.')
    }
    offset = next
  }
}

export async function abortTus(transport: Transport, uploadId: string): Promise<void> {
  await transport.raw('DELETE', `/uploads/${uploadId}`, { headers: { 'Tus-Resumable': TUS_VERSION } })
}
