import { afterEach, describe, expect, it, vi } from 'vitest'
import { createVaulterClient } from '../../src/api/client'
import { VaulterApiError } from '../../src/api/errors'
import { API_VERSION, call, emptyResponse, fetchSequence, jsonResponse } from '../support/http'

const session = (overrides: Record<string, unknown> = {}) => ({
  data: {
    upload_id: 'u1',
    drive_id: '7',
    protocol: 'tus',
    status: 'initiated',
    received_bytes: 0,
    total_size_bytes: 10,
    chunk_size: 4,
    mime_type: null,
    node_id: null,
    target_parent_id: null,
    target_name: null,
    expires_at: '2027-01-01T00:00:00Z',
    ...overrides,
  },
})

const createdNode = { data: { id: '99', name: 'big.bin' } }

describe('resumable uploads — tus', () => {
  it('creates the session, resumes from the server offset and PATCHes until the node is created', async () => {
    const fetchMock = fetchSequence(
      () => jsonResponse(session(), 201),
      () => emptyResponse(200, { 'Upload-Offset': '4' }),
      () => emptyResponse(204, { 'Upload-Offset': '8' }),
      () => jsonResponse(createdNode, 201, { 'Upload-Offset': '10' }),
    )
    const client = createVaulterClient({ fetch: fetchMock })
    const progress = vi.fn()

    const node = await client.uploads
      .start('7', new Blob(['0123456789']), { parentId: '20', name: 'big.bin', onProgress: progress })
      .start()

    expect(node.id).toBe('99')
    const create = call(fetchMock, 0)
    expect(create.url).toBe('/api/vaulter/v1/drives/7/uploads')
    expect(JSON.parse(create.body as string)).toMatchObject({
      protocol: 'tus', parent_id: '20', name: 'big.bin', total_size_bytes: 10,
    })

    expect(call(fetchMock, 1).method).toBe('HEAD')
    expect(call(fetchMock, 1).url).toBe('/api/vaulter/v1/uploads/u1')
    const first = call(fetchMock, 2)
    expect(first.method).toBe('PATCH')
    expect(first.headers['Upload-Offset']).toBe('4')
    expect(first.headers['Tus-Resumable']).toBe('1.0.0')
    expect(first.headers['Content-Type']).toBe('application/offset+octet-stream')
    expect(call(fetchMock, 3).headers['Upload-Offset']).toBe('8')
    expect(progress).toHaveBeenLastCalledWith(10, 10)
  })

  it('resumes a 409 from the Upload-Offset header instead of failing the upload', async () => {
    const fetchMock = fetchSequence(
      () => jsonResponse(session(), 201),
      () => emptyResponse(200, { 'Upload-Offset': '0' }),
      () => new Response(JSON.stringify({ code: 'upload_offset_mismatch', title: 'Conflict' }), {
        status: 409,
        headers: { 'Content-Type': 'application/problem+json', ...API_VERSION, 'Upload-Offset': '4' },
      }),
      () => emptyResponse(204, { 'Upload-Offset': '8' }),
      () => jsonResponse(createdNode, 201, { 'Upload-Offset': '10' }),
    )
    const client = createVaulterClient({ fetch: fetchMock })

    const node = await client.uploads.start('7', new Blob(['0123456789'])).start()

    expect(node.id).toBe('99')
    expect(call(fetchMock, 3).headers['Upload-Offset']).toBe('4')
  })

  it.each([null, '', 'bad', '-1', '1.5'])('keeps the conflict when Upload-Offset is absent or invalid (%j)', async (offset) => {
    const headers: Record<string, string> = { 'Content-Type': 'application/problem+json', ...API_VERSION }
    if (offset !== null) headers['Upload-Offset'] = offset
    const conflict = new Response(JSON.stringify({ code: 'upload_conflict', title: 'Concurrent request' }), {
      status: 409,
      headers,
    })
    const fetchMock = fetchSequence(
      () => jsonResponse(session(), 201),
      () => emptyResponse(200, { 'Upload-Offset': '4' }),
      () => conflict,
    )
    const client = createVaulterClient({ fetch: fetchMock })
    const progress = vi.fn()

    const error = await client.uploads.start('7', new Blob(['0123456789']), { onProgress: progress }).start()
      .catch((caught: unknown) => caught)

    expect(error).toBeInstanceOf(VaulterApiError)
    expect(error).toMatchObject({ status: 409, code: 'upload_conflict', response: conflict })
    expect(fetchMock).toHaveBeenCalledTimes(3)
    expect(progress).toHaveBeenCalledExactlyOnceWith(4, 10)
  })

  it('resumes from an explicit zero Upload-Offset instead of treating it as absent', async () => {
    const fetchMock = fetchSequence(
      () => jsonResponse(session(), 201),
      () => emptyResponse(200, { 'Upload-Offset': '4' }),
      () => new Response(JSON.stringify({ code: 'upload_offset_mismatch', title: 'Conflict' }), {
        status: 409,
        headers: { 'Content-Type': 'application/problem+json', ...API_VERSION, 'Upload-Offset': '0' },
      }),
      () => jsonResponse(createdNode, 201, { 'Upload-Offset': '10' }),
    )
    const client = createVaulterClient({ fetch: fetchMock })

    expect((await client.uploads.start('7', new Blob(['0123456789'])).start()).id).toBe('99')
    expect(call(fetchMock, 3).headers['Upload-Offset']).toBe('0')
  })

  it('sends If-Match when replacing the content of an existing file', async () => {
    const fetchMock = fetchSequence(
      () => jsonResponse(session({ total_size_bytes: 0, node_id: '5' }), 201),
      () => emptyResponse(200, { 'Upload-Offset': '0' }),
      () => jsonResponse(createdNode, 201, { 'Upload-Offset': '0' }),
    )
    const client = createVaulterClient({ fetch: fetchMock })

    await client.uploads.start('7', new Blob([]), { replace: { nodeId: '5', etag: '"5.3.ab"' } }).start()

    const create = call(fetchMock, 0)
    expect(create.headers['If-Match']).toBe('"5.3.ab"')
    expect(JSON.parse(create.body as string).node_id).toBe('5')
  })

  it('aborts the session on the server and stops the loop', async () => {
    let patchSignal: AbortSignal | null | undefined
    let release!: () => void
    const gate = new Promise<void>((resolve) => { release = resolve })
    const fetchMock = vi.fn<typeof fetch>()
      .mockImplementationOnce(() => Promise.resolve(jsonResponse(session(), 201)))
      .mockImplementationOnce(() => Promise.resolve(emptyResponse(200, { 'Upload-Offset': '0' })))
      .mockImplementationOnce(async (_, init) => {
        patchSignal = init?.signal
        await gate
        return emptyResponse(204, { 'Upload-Offset': '4' })
      })
      .mockImplementationOnce(async (_, init) => {
        expect(patchSignal?.aborted).toBe(true)
        expect(init?.signal?.aborted).toBeFalsy()
        return emptyResponse(204)
      })
    const client = createVaulterClient({ fetch: fetchMock })
    const upload = client.uploads.start('7', new Blob(['0123456789']))

    const running = upload.start().catch((error: unknown) => error)
    await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(3))
    const aborting = upload.abort()
    release()
    await aborting

    expect((await running as Error).message).toMatch(/aborted/)
    const abort = call(fetchMock, 3)
    expect(abort.method).toBe('DELETE')
    expect(abort.url).toBe('/api/vaulter/v1/uploads/u1')
  })
})

describe('resumable uploads — s3-multipart', () => {
  it('uploads numbered parts and completes the session', async () => {
    const fetchMock = fetchSequence(
      () => jsonResponse(session({ protocol: 's3-multipart' }), 201),
      () => jsonResponse({ part_no: 1, size: 4, etag: 'e1' }, 201),
      () => jsonResponse({ part_no: 2, size: 4, etag: 'e2' }, 201),
      () => jsonResponse({ part_no: 3, size: 2, etag: 'e3' }, 201),
      () => jsonResponse(createdNode, 201),
    )
    const client = createVaulterClient({ fetch: fetchMock })

    const node = await client.uploads.start('7', new Blob(['0123456789']), { protocol: 's3' }).start()

    expect(node.id).toBe('99')
    expect(JSON.parse(call(fetchMock, 0).body as string).protocol).toBe('s3-multipart')
    expect([1, 2, 3].map((i) => call(fetchMock, i).url)).toEqual([
      '/api/vaulter/v1/uploads/u1/parts?part_no=1',
      '/api/vaulter/v1/uploads/u1/parts?part_no=2',
      '/api/vaulter/v1/uploads/u1/parts?part_no=3',
    ])
    expect(call(fetchMock, 1).headers['Content-Type']).toBe('application/octet-stream')
    expect(call(fetchMock, 4).url).toBe('/api/vaulter/v1/uploads/u1/complete')
  })
})

describe('resumable uploads — abort during the create request', () => {
  it('deletes the tus session that was created after abort() was called, and never uploads', async () => {
    let release!: () => void
    const gate = new Promise<void>((resolve) => { release = resolve })
    const fetchMock = vi.fn<typeof fetch>()
      .mockImplementationOnce(async () => {
        await gate
        return jsonResponse(session(), 201)
      })
      .mockImplementationOnce(() => Promise.resolve(emptyResponse(204)))
    const client = createVaulterClient({ fetch: fetchMock })
    const upload = client.uploads.start('7', new Blob(['0123456789']))

    const running = upload.start().catch((error: unknown) => error)
    await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1))
    await upload.abort()
    release()

    expect((await running as Error).message).toMatch(/aborted/)
    expect(fetchMock).toHaveBeenCalledTimes(2)
    const abort = call(fetchMock, 1)
    expect(abort.method).toBe('DELETE')
    expect(abort.url).toBe('/api/vaulter/v1/uploads/u1')
  })

  it('refuses an empty file over S3 multipart before creating a session the server cannot complete', async () => {
    const fetchMock = fetchSequence()
    const client = createVaulterClient({ fetch: fetchMock })

    await expect(client.uploads.start('7', new Blob([]), { protocol: 's3' }).start()).rejects.toThrow(/empty file/)
    expect(fetchMock).not.toHaveBeenCalled()
  })
})

describe('resumable upload recovery', () => {
  const file = new Blob(['0123456789'])
  const head = (offset: number) => () => emptyResponse(200, { 'Upload-Offset': String(offset) })
  const created = () => jsonResponse(createdNode, 201)

  afterEach(() => { vi.useRealTimers() })

  it.each([0, 429, 502])('backs off and probes the server after a failed PATCH (%i)', async (status) => {
    vi.useFakeTimers()
    const fetchMock = fetchSequence(
      () => jsonResponse(session(), 201), head(4),
      () => {
        if (!status) throw new TypeError('connection lost')
        return emptyResponse(status)
      },
      head(8), created,
    )
    const upload = createVaulterClient({ fetch: fetchMock }).uploads.start('7', file)
    const result = upload.start()
    await vi.advanceTimersByTimeAsync(249)
    expect(fetchMock).toHaveBeenCalledTimes(3)
    await vi.advanceTimersByTimeAsync(1)
    expect((await result).id).toBe('99')
    expect(call(fetchMock, 3).method).toBe('HEAD')
    expect(call(fetchMock, 4).headers['Upload-Offset']).toBe('8')
  })

  it('bounds stalls, then reuses the same session on restart', async () => {
    vi.useFakeTimers()
    const fetchMock = fetchSequence(
      () => jsonResponse(session(), 201),
      ...Array.from({ length: 5 }, () => [head(4), () => emptyResponse(503)]).flat(),
      head(8), created,
    )
    const upload = createVaulterClient({ fetch: fetchMock }).uploads.start('7', file)
    expect(upload.uploadId).toBeNull()
    const result = upload.start()
    expect(upload.start()).toBe(result)
    const failure = expect(result).rejects.toMatchObject({ status: 503 })
    await vi.runAllTimersAsync()
    await failure
    expect(upload.uploadId).toBe('u1')
    expect((await upload.start()).id).toBe('99')
    expect(call(fetchMock, 11).method).toBe('HEAD')
    expect(call(fetchMock, 12).headers['Upload-Offset']).toBe('8')
  })

  it('resumes by id using HEAD even when the session reports a different byte count', async () => {
    const fetchMock = fetchSequence(() => jsonResponse(session()), head(8), created)
    const upload = createVaulterClient({ fetch: fetchMock }).uploads.resume('u1', file)
    expect(upload.uploadId).toBe('u1')
    await upload.start()
    expect(call(fetchMock)).toMatchObject({ method: 'GET', url: '/api/vaulter/v1/uploads/u1' })
    expect(call(fetchMock, 2).headers['Upload-Offset']).toBe('8')
  })

  it('retries the same missing S3 part and skips confirmed parts on either side', async () => {
    vi.useFakeTimers()
    const fetchMock = fetchSequence(
      () => jsonResponse(session({
        protocol: 's3-multipart', received_bytes: 6,
        parts: [{ part_no: 1, size: 4, etag: 'a' }, { part_no: 3, size: 2, etag: 'c' }],
      })),
      () => emptyResponse(502),
      () => jsonResponse({ part_no: 2, size: 4, etag: 'b' }, 201),
      created,
    )
    const result = createVaulterClient({ fetch: fetchMock }).uploads.resume('u1', file).start()
    await vi.runAllTimersAsync()
    expect((await result).id).toBe('99')
    expect(call(fetchMock, 1).url).toMatch(/parts\?part_no=2$/)
    expect(call(fetchMock, 2)).toMatchObject({ url: call(fetchMock, 1).url })
    expect(call(fetchMock, 2).body).toBe(call(fetchMock, 1).body)
    expect(call(fetchMock, 3).url).toMatch(/\/complete$/)
  })

  it('keeps acknowledged S3 parts across starts when the server omits the part list', async () => {
    const fetchMock = fetchSequence(
      () => jsonResponse(session({ protocol: 's3-multipart' }), 201),
      () => jsonResponse({ part_no: 1, size: 4, etag: 'a' }, 201),
      () => emptyResponse(403),
      () => jsonResponse({ part_no: 2, size: 4, etag: 'b' }, 201),
      () => jsonResponse({ part_no: 3, size: 2, etag: 'c' }, 201),
      created,
    )
    const upload = createVaulterClient({ fetch: fetchMock }).uploads.start('7', file, { protocol: 's3' })
    await expect(upload.start()).rejects.toMatchObject({ status: 403 })
    expect((await upload.start()).id).toBe('99')
    expect(call(fetchMock, 3).url).toMatch(/parts\?part_no=2$/)
  })

  it('cancels a pending retry before deleting the session', async () => {
    vi.useFakeTimers()
    const fetchMock = fetchSequence(
      () => jsonResponse(session(), 201), head(0), () => emptyResponse(429), () => emptyResponse(),
    )
    const upload = createVaulterClient({ fetch: fetchMock }).uploads.start('7', file)
    const result = upload.start()
    await vi.advanceTimersByTimeAsync(0)
    await upload.abort()
    await expect(result).rejects.toThrow(/aborted/)
    expect(call(fetchMock, 3).method).toBe('DELETE')
    expect(vi.getTimerCount()).toBe(0)
  })
})
