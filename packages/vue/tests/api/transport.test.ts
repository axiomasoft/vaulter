import { afterEach, describe, expect, it, vi } from 'vitest'
import { createVaulterClient } from '../../src/api/client'
import { createTransport } from '../../src/api/transport'
import { call, jsonResponse, problemResponse } from '../support/http'

describe('request options and replay', () => {
  afterEach(() => vi.useRealTimers())

  it('uses a fresh receipt per mutation and forwards explicit keys and signals', async () => {
    const fetch = vi.fn<typeof globalThis.fetch>(async () => jsonResponse({ data: {} }))
    const client = createVaulterClient({ fetch })
    const { signal } = new AbortController()
    await client.folders.create('d', { name: 'a' })
    await client.folders.create('d', { name: 'a' })
    await client.nodes.copy('n', null, undefined, { idempotencyKey: 'copy-1', signal })
    await client.comments.add('n', { body: 'hello' })
    await client.grants.revoke('n', 'g', { etag: '"tag"' })
    await client.documents.create('d', { name: 'doc', type: 'richtext' })
    const keys = fetch.mock.calls.map((_, i) => call(fetch, i).headers['Idempotency-Key'])
    expect(keys.every(Boolean)).toBe(true)
    expect(new Set(keys).size).toBe(6)
    expect(keys[2]).toBe('copy-1')
    expect(fetch.mock.calls[2][1]?.signal).toBe(signal)
    expect(call(fetch, 4).headers['If-Match']).toBe('"tag"')
  })

  it('keeps the same body and key across network failures and exposes it for manual retry', async () => {
    vi.useFakeTimers()
    const fetch = vi.fn<typeof globalThis.fetch>().mockRejectedValue(new TypeError('offline'))
    const client = createVaulterClient({ fetch })
    const result = client.shares.create('n').catch(error => error)
    await vi.runAllTimersAsync()
    const error = await result
    expect(error.idempotencyKey).toBeTruthy()
    expect(fetch).toHaveBeenCalledTimes(3)
    fetch.mockResolvedValueOnce(jsonResponse({ data: { token: 'original' } }))
    await client.shares.create('n', undefined, { idempotencyKey: error.idempotencyKey })
    for (let i = 0; i < 4; i++) {
      expect(call(fetch, i).headers['Idempotency-Key']).toBe(error.idempotencyKey)
      expect(call(fetch, i).body).toBe('{}')
    }
  })

  it('replays a lost JSON body with the same receipt and reads the final ETag', async () => {
    vi.useFakeTimers()
    const interrupted = jsonResponse({})
    vi.spyOn(interrupted, 'json').mockRejectedValue(new TypeError('connection reset'))
    const fetch = vi.fn<typeof globalThis.fetch>()
      .mockResolvedValueOnce(interrupted)
      .mockResolvedValueOnce(jsonResponse({ data: {} }, 200, { ETag: '"restored"' }))
    const result = createVaulterClient({ fetch }).documents.restoreRevision('n', 'r', { etag: '"original"' })
    await vi.runAllTimersAsync()
    expect(await result).toMatchObject({ etag: '"restored"' })
    expect(call(fetch, 0).headers['Idempotency-Key']).toBeTruthy()
    expect(call(fetch, 1).headers).toEqual(call(fetch, 0).headers)
  })

  it('waits for Retry-After and stops on after_refetch', async () => {
    vi.useFakeTimers()
    const fetch = vi.fn<typeof globalThis.fetch>()
      .mockResolvedValueOnce(jsonResponse({ code: 'busy', retryable: 'with_backoff' }, 429, { 'Retry-After': '2' }))
      .mockResolvedValueOnce(problemResponse({ code: 'stale_write', retryable: 'after_refetch' }, 412))
    const result = createTransport({ fetch }).raw('POST', '/nodes/n/copy').catch(error => error)
    await vi.advanceTimersByTimeAsync(1999)
    expect(fetch).toHaveBeenCalledOnce()
    await vi.advanceTimersByTimeAsync(1)
    expect(await result).toMatchObject({ code: 'stale_write' })
    expect(fetch).toHaveBeenCalledTimes(2)
    expect(call(fetch, 1).headers).toEqual(call(fetch).headers)
  })

  it('does not replay unprotected writes, invalid JSON or generic server errors', async () => {
    const fetch = vi.fn<typeof globalThis.fetch>()
      .mockRejectedValueOnce(new TypeError('offline'))
      .mockResolvedValueOnce(new Response('{'))
      .mockResolvedValueOnce(new Response(null, { status: 503 }))
    const transport = createTransport({ fetch })
    await expect(transport.raw('PUT', '/documents/n/content')).rejects.toThrow('offline')
    await expect(transport.json('GET', '/nodes/n')).rejects.toThrow(SyntaxError)
    await expect(transport.raw('GET', '/nodes/n')).rejects.toMatchObject({ status: 503 })
    expect(fetch).toHaveBeenCalledTimes(3)
    for (const [, init] of fetch.mock.calls) expect(init?.headers).not.toHaveProperty('Idempotency-Key')
  })

  it('combines timeout and caller cancellation, excluding transfers', async () => {
    const fetch = vi.fn<typeof globalThis.fetch>((_, init) => new Promise((_resolve, reject) => {
      const signal = init!.signal!
      signal.addEventListener('abort', () => reject(signal.reason))
    }))
    const controller = new AbortController()
    const client = createVaulterClient({ fetch, timeoutMs: 30 })
    const pending = client.documents.content('n', { signal: controller.signal })
    controller.abort()
    await expect(pending).rejects.toMatchObject({ name: 'AbortError' })
    await expect(client.nodes.get('n', { signal: new AbortController().signal })).rejects.toMatchObject({ name: 'TimeoutError' })
    await expect(client.folders.create('d', { name: 'folder' })).rejects.toMatchObject({
      name: 'TimeoutError', idempotencyKey: expect.any(String),
    })
    expect(fetch).toHaveBeenCalledTimes(3)
    fetch.mockImplementation(async () => jsonResponse({ data: {} }))
    await client.files.upload('d', new Blob())
    await client.files.download('n')
    await client.documents.export('n', 'html')
    await client.uploads.show('u')
    for (const [, init] of fetch.mock.calls.slice(3)) expect(init?.signal).toBeUndefined()
  })

  it('cancels a pending backoff before another attempt', async () => {
    vi.useFakeTimers()
    const fetch = vi.fn<typeof globalThis.fetch>().mockRejectedValue(new TypeError('offline'))
    const controller = new AbortController()
    const pending = createTransport({ fetch }).raw('GET', '/nodes/n', { signal: controller.signal })
    await vi.advanceTimersByTimeAsync(100)
    controller.abort()
    await expect(pending).rejects.toMatchObject({ name: 'AbortError' })
    expect(fetch).toHaveBeenCalledOnce()
    expect(vi.getTimerCount()).toBe(0)
  })
})
