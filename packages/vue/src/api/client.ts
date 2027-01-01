import { VaulterApiError } from './errors'
import { createTransport, isStrongEtag, type RequestOptions, type Transport, type VaulterClientOptions } from './transport'
import {
  abortedError,
  DEFAULT_CHUNK_SIZE,
  type ResumableUpload,
  type ResumableUploadOptions,
} from './uploads/shared'
import { abortTus, runTus } from './uploads/tus'
import { runS3 } from './uploads/s3'
import type {
  AbilitiesExplained,
  Activity,
  ChangePage,
  CollaborationSession,
  Comment,
  CreateCommentInput,
  CreateDocumentInput,
  CreateGrantInput,
  CreateShareInput,
  CursorPage,
  CursorQuery,
  DocumentBody,
  DocumentContent,
  DocumentExport,
  DocumentRevision,
  DocumentRevisionWithContent,
  Drive,
  DriveId,
  FileRevision,
  Grant,
  GrantList,
  GrantPage,
  IfMatch,
  ListNodesQuery,
  MintedShare,
  Node,
  NodeId,
  NodeWithIncludes,
  PublicNode,
  Share,
  ShareUnlock,
  UpdateShareInput,
  UploadProtocol,
  UploadSession,
} from './types'

export type { RequestOptions, VaulterClientOptions } from './transport'

interface Envelope<T> {
  data: T
}

export interface StartUploadOptions extends ResumableUploadOptions {
  protocol?: UploadProtocol
  parentId?: NodeId | null
  name?: string
  mimeType?: string
  expectedSha256?: string
  /** Replace the content of this existing file node (needs `etag`, the node's current ETag). */
  replace?: { nodeId: NodeId } & IfMatch
}

export interface NodeMoveOptions extends IfMatch {
  onConflict?: 'fail' | 'rename'
}

export interface NodeRestoreOptions extends IfMatch {
  destinationId?: NodeId | null
  onConflict?: 'fail' | 'rename'
}

export interface ShareAccess {
  /** The session token a previous share response returned (`X-Share-Session`). */
  session?: string
  password?: string
}

export interface RestrictInheritanceOptions extends IfMatch {
  mode?: 'empty' | 'copy_current'
}

/**
 * The Vaulter REST API v1 by resource. Methods that change an existing resource take its opaque
 * `etag` as a REQUIRED `{ etag }` option and send it as `If-Match`: a node or a document (`node.etag`,
 * the content ETag), a drive, a share link or a comment (their `etag`), the grants and inheritance of
 * a node (the access tag, `etag` of `grants.listTagged()`). A stale tag answers 412
 * (`node_sequence_mismatch`, `document_state_mismatch` or `stale_write`), a missing one
 * `precondition_required` (428); both reject with a `VaulterApiError`.
 */
export interface VaulterClient {
  drives: {
    get(driveId: DriveId, request?: RequestOptions): Promise<Drive>
    archive(driveId: DriveId, options: IfMatch, request?: RequestOptions): Promise<Drive>
    unarchive(driveId: DriveId, options: IfMatch, request?: RequestOptions): Promise<Drive>
    /** Start deleting a drive (it becomes `deleting`). */
    delete(driveId: DriveId, options: IfMatch, request?: RequestOptions): Promise<Drive>
  }

  nodes: {
    /** The direct children of a folder (or the drive root). Cursor-paged. */
    children(driveId: DriveId, query?: ListNodesQuery, request?: RequestOptions): Promise<CursorPage<Node>>
    search(driveId: DriveId, q: string, query?: CursorQuery, request?: RequestOptions): Promise<CursorPage<Node>>
    starred(driveId: DriveId, query?: CursorQuery, request?: RequestOptions): Promise<CursorPage<Node>>
    /** The cross-drive "shared with me" listing. */
    shared(query?: CursorQuery, request?: RequestOptions): Promise<CursorPage<Node>>
    get(nodeId: NodeId, request?: RequestOptions): Promise<Node>
    /** A node with `include=breadcrumb` (and optionally its first children page). */
    getWithIncludes(nodeId: NodeId, include: Array<'breadcrumb' | 'children'>, request?: RequestOptions): Promise<NodeWithIncludes>
    update(nodeId: NodeId, patch: { name: string }, options: IfMatch, request?: RequestOptions): Promise<Node>
    setProperties(
      nodeId: NodeId,
      patch: { namespace: string, set?: Record<string, unknown>, unset?: string[] },
      options: IfMatch,
      request?: RequestOptions,
    ): Promise<Node>
    move(nodeId: NodeId, destinationId: NodeId | null, options: NodeMoveOptions, request?: RequestOptions): Promise<Node>
    copy(nodeId: NodeId, destinationId?: NodeId | null, options?: { name?: string }, request?: RequestOptions): Promise<Node>
    trash(nodeId: NodeId, options: IfMatch, request?: RequestOptions): Promise<Node>
    restore(nodeId: NodeId, options: NodeRestoreOptions, request?: RequestOptions): Promise<Node>
    /** Purge a trashed node for good. */
    purge(nodeId: NodeId, options: IfMatch, request?: RequestOptions): Promise<void>
    star(nodeId: NodeId, request?: RequestOptions): Promise<Node>
    unstar(nodeId: NodeId, request?: RequestOptions): Promise<Node>
    abilities(nodeId: NodeId, options?: { explain?: string }, request?: RequestOptions): Promise<AbilitiesExplained>
  }

  trash: {
    list(driveId: DriveId, query?: CursorQuery, request?: RequestOptions): Promise<CursorPage<Node>>
    /** Purge the whole trash; resolves to the number of purged nodes. */
    empty(driveId: DriveId, request?: RequestOptions): Promise<number>
  }

  folders: {
    create(driveId: DriveId, input: { name: string, parentId?: NodeId | null }, request?: RequestOptions): Promise<Node>
  }

  files: {
    /** A simple one-request upload (multipart). */
    upload(driveId: DriveId, file: Blob, options?: { parentId?: NodeId | null, name?: string }, request?: RequestOptions): Promise<Node>
    /** The base-prefixed URL the browser hits to stream the current head. */
    downloadUrl(nodeId: NodeId): string
    /**
     * Bytes of the current head. A `direct_signed` 302 is not followed (fetch would fail CORS
     * on the signed URL); that rejects with a 3xx `VaulterApiError` so the caller can open `downloadUrl`.
     */
    download(nodeId: NodeId, request?: RequestOptions): Promise<Blob>
    revisions(nodeId: NodeId, query?: CursorQuery, request?: RequestOptions): Promise<CursorPage<FileRevision>>
    addRevision(nodeId: NodeId, file: Blob, options: IfMatch, request?: RequestOptions): Promise<FileRevision>
    revisionDownloadUrl(nodeId: NodeId, revisionId: string): string
    downloadRevision(nodeId: NodeId, revisionId: string, request?: RequestOptions): Promise<Blob>
    restoreRevision(nodeId: NodeId, revisionId: string, options: IfMatch, request?: RequestOptions): Promise<FileRevision>
    setRevisionRetention(nodeId: NodeId, revisionId: string, keepForever: boolean, request?: RequestOptions): Promise<FileRevision>
    deleteRevision(nodeId: NodeId, revisionId: string, request?: RequestOptions): Promise<void>
  }

  uploads: {
    /** Open a resumable session and return the runner (`start()` / `abort()`). */
    start(driveId: DriveId, file: Blob, options?: StartUploadOptions, request?: RequestOptions): ResumableUpload
    /** Resume with the original file and the same chunk size if overridden. */
    resume(uploadId: string, file: Blob, options?: ResumableUploadOptions, request?: RequestOptions): ResumableUpload
    /** Poll a session for its status and recorded progress. */
    show(uploadId: string, request?: RequestOptions): Promise<UploadSession>
  }

  documents: {
    create(driveId: DriveId, input: CreateDocumentInput, request?: RequestOptions): Promise<Node>
    content(nodeId: NodeId, request?: RequestOptions): Promise<DocumentContent>
    update(nodeId: NodeId, content: DocumentBody, options: IfMatch, request?: RequestOptions): Promise<DocumentContent>
    export(nodeId: NodeId, format: string, options?: { revision?: string }, request?: RequestOptions): Promise<DocumentExport>
    revisions(nodeId: NodeId, query?: CursorQuery, request?: RequestOptions): Promise<CursorPage<DocumentRevision>>
    revision(nodeId: NodeId, revisionId: string, request?: RequestOptions): Promise<DocumentRevisionWithContent>
    snapshot(nodeId: NodeId, options?: { label?: string | null, keepForever?: boolean }, request?: RequestOptions): Promise<DocumentRevision>
    copyRevision(
      nodeId: NodeId,
      revisionId: string,
      options?: { destinationId?: NodeId | null, name?: string | null, onConflict?: 'fail' | 'rename' },
      request?: RequestOptions,
    ): Promise<Node>
    setRevisionRetention(nodeId: NodeId, revisionId: string, keepForever: boolean, request?: RequestOptions): Promise<DocumentRevision>
    restoreRevision(nodeId: NodeId, revisionId: string, options: IfMatch, request?: RequestOptions): Promise<DocumentContent>
    /** Mint a realtime session; the backend answers a different `schemaVersion` with a read-only one. */
    collaborationSession(nodeId: NodeId, options?: { schemaVersion?: number }, request?: RequestOptions): Promise<CollaborationSession>
  }

  grants: {
    /** One page of grants with the access tag: pass `meta.next_cursor` back until it is null (an empty page may still have one). */
    page(nodeId: NodeId, query?: CursorQuery, request?: RequestOptions): Promise<GrantPage>
    /** Every grant: reads all pages, and rejects rather than return a partial set. */
    list(nodeId: NodeId, request?: RequestOptions): Promise<Grant[]>
    /**
     * The complete grant set with the node's access tag, the `etag` a revoke or an inheritance change sends. All pages are
     * read; a tag that changes between pages, an error or a repeated cursor rejects and nothing partial is returned.
     */
    listTagged(nodeId: NodeId, request?: RequestOptions): Promise<GrantList>
    create(nodeId: NodeId, input: CreateGrantInput, request?: RequestOptions): Promise<Grant>
    /** Needs the access tag of the node (`grants.listTagged().etag`). */
    revoke(nodeId: NodeId, grantId: string, options: IfMatch, request?: RequestOptions): Promise<void>
  }

  access: {
    /** Needs the access tag of the node; the answer is the node with its own ETag. */
    restrictInheritance(nodeId: NodeId, options: RestrictInheritanceOptions, request?: RequestOptions): Promise<Node>
    restoreInheritance(nodeId: NodeId, options: IfMatch, request?: RequestOptions): Promise<Node>
  }

  shares: {
    /** One page of share links: pass `meta.next_cursor` back until it is null (an empty page may still have one). */
    page(nodeId: NodeId, query?: CursorQuery, request?: RequestOptions): Promise<CursorPage<Share>>
    /** Every share link: reads all pages, and rejects rather than return a partial set. */
    list(nodeId: NodeId, request?: RequestOptions): Promise<Share[]>
    /** Mint a share link — the response carries the raw token EXACTLY ONCE. */
    create(nodeId: NodeId, input?: CreateShareInput, request?: RequestOptions): Promise<MintedShare>
    update(nodeId: NodeId, shareId: string, input: UpdateShareInput, options: IfMatch, request?: RequestOptions): Promise<Share>
    /** Replace the token: the old one stops working at once; the new raw token comes ONCE. */
    rotate(nodeId: NodeId, shareId: string, options: IfMatch, request?: RequestOptions): Promise<MintedShare>
    revoke(nodeId: NodeId, shareId: string, options: IfMatch, request?: RequestOptions): Promise<void>
  }

  publicShares: {
    /** The shared node. `session` is set when the response sends `X-Share-Session`. */
    get(token: string, access?: ShareAccess, request?: RequestOptions): Promise<PublicNode>
    /** One page of a shared folder. `session` is set when the response sends `X-Share-Session`. */
    nodes(token: string, query?: CursorQuery, access?: ShareAccess, request?: RequestOptions): Promise<CursorPage<PublicNode>>
    /** URL only: an anchor can send neither the share session nor the password. */
    downloadUrl(token: string, nodeId?: NodeId): string
    /**
     * Trade the password of a protected link for a download path an anchor can open: the password goes in the body,
     * the path carries a grant for that one file that expires after a few minutes.
     */
    unlock(token: string, password: string, nodeId?: NodeId, request?: RequestOptions): Promise<ShareUnlock>
  }

  comments: {
    list(nodeId: NodeId, query?: CursorQuery, request?: RequestOptions): Promise<CursorPage<Comment>>
    add(nodeId: NodeId, input: CreateCommentInput, request?: RequestOptions): Promise<Comment>
    resolve(nodeId: NodeId, commentId: string, options: IfMatch, request?: RequestOptions): Promise<Comment>
    remove(nodeId: NodeId, commentId: string, options: IfMatch, request?: RequestOptions): Promise<Comment | void>
  }

  activity: {
    forDrive(driveId: DriveId, query?: CursorQuery, request?: RequestOptions): Promise<CursorPage<Activity>>
    forNode(nodeId: NodeId, query?: CursorQuery, request?: RequestOptions): Promise<CursorPage<Activity>>
  }

  changes: {
    /** The cursor to start following the drive from "now". */
    start(driveId: DriveId, request?: RequestOptions): Promise<string>
    list(driveId: DriveId, query: { cursor: string, limit?: number }, request?: RequestOptions): Promise<ChangePage>
  }
}

/**
 * The file name of a `Content-Disposition` header: the RFC 6266 `filename*` when present,
 * else the plain `filename`. Null when the header names none.
 */
export function filenameFromDisposition(header: string | null): string | null {
  if (!header) return null
  const extended = /filename\*\s*=\s*[^']*'[^']*'([^;]+)/i.exec(header)
  if (extended) {
    try {
      return decodeURIComponent(extended[1].trim())
    } catch {
      // fall through to the plain filename
    }
  }
  const plain = /filename\s*=\s*(?:"((?:[^"\\]|\\.)*)"|([^;]+))/i.exec(header)
  return plain ? (plain[1] ?? plain[2]).trim().replace(/\\(.)/g, '$1') : null
}

/** A cursor-pagination query: `?cursor=…&per_page=…`. */
function cursorQuery(query?: CursorQuery): Record<string, string | number> {
  const params: Record<string, string | number> = {}
  if (query?.cursor != null) {
    params.cursor = query.cursor
  }
  if (query?.perPage != null) {
    params.per_page = query.perPage
  }
  return params
}

/**
 * Read every page of a cursor list. Ends only on a null `next_cursor` (an empty page with a cursor continues), rejects a
 * cursor seen before instead of looping, and lets any error out without a partial result.
 */
async function exhaust<P extends { meta: { next_cursor: string | null } }>(fetchPage: (cursor: string | null) => Promise<P>): Promise<P[]> {
  const pages: P[] = []
  const seen = new Set<string>()
  let cursor: string | null = null
  do {
    const next: P = await fetchPage(cursor)
    pages.push(next)
    cursor = next.meta.next_cursor
    if (cursor !== null) {
      if (seen.has(cursor)) {
        throw new Error('The server repeated a pagination cursor; the list is incomplete.')
      }
      seen.add(cursor)
    }
  } while (cursor !== null)

  return pages
}

function shareHeaders(access?: ShareAccess): Record<string, string> {
  return {
    ...(access?.session ? { 'X-Share-Session': access.session } : {}),
    ...(access?.password ? { 'X-Share-Password': access.password } : {}),
  }
}

/** Copy `X-Share-Session` onto the same JSON object when the response sent one. */
function attachShareSession<T extends { session?: string }>(body: T, headers: Headers): T {
  const session = headers.get('X-Share-Session')
  if (session !== null && session !== '') {
    body.session = session
  }

  return body
}

export function createVaulterClient(options: VaulterClientOptions = {}): VaulterClient {
  const transport = createTransport(options)

  const data = async <T>(method: string, path: string, init?: Parameters<Transport['json']>[2]): Promise<T> =>
    (await transport.json<Envelope<T>>(method, path, init)).data
  const page = <T>(path: string, query?: object, request?: RequestOptions): Promise<CursorPage<T>> =>
    transport.json<CursorPage<T>>('GET', path, { ...request, query })
  // `redirect: 'manual'` so a direct_signed 302 is not followed into a cross-origin URL (CORS).
  // The bytes are not available that way; callers open `downloadUrl` instead.
  const blob = async (path: string, request?: RequestOptions): Promise<Blob> => {
    const response = await transport.raw('GET', path, { ...request, accept: '*/*', redirect: 'manual' })
    if (response.type === 'opaqueredirect' || (response.status >= 300 && response.status < 400)) {
      const status = response.status >= 300 && response.status < 400 ? response.status : 302
      throw new VaulterApiError({
        status,
        code: `http_${status}`,
        title: 'Download redirected',
        detail: 'Open the download URL instead of fetching a signed redirect.',
        response,
      })
    }

    return response.blob()
  }
  const send = async (method: string, path: string, init?: Parameters<Transport['json']>[2]): Promise<void> => {
    await transport.json<void>(method, path, init)
  }

  /** The content endpoints carry the validator in the ETag header, not in the body. */
  async function documentContent(method: string, path: string, init?: Parameters<Transport['json']>[2]): Promise<DocumentContent> {
    type Payload = Envelope<Omit<DocumentContent, 'etag'> & { etag?: string }>
    const { body, headers } = await transport.jsonWithHeaders<Payload>(method, path, init)
    const etag = [body.data.etag, headers.get('X-Vaulter-ETag'), headers.get('ETag')]
      .find(isStrongEtag) ?? null
    return { ...body.data, etag }
  }

  function startUpload(driveId: DriveId, file: Blob, opts: StartUploadOptions = {}, request?: RequestOptions): ResumableUpload {
    const protocol = opts.protocol ?? 'tus'
    return uploadRunner(async () => {
      // The server completes a multipart session only from bytes it assembled, so an empty file
      // cannot go through it; fail before creating a session nobody can finish.
      if (protocol === 's3' && file.size === 0) {
        throw new Error('[Vaulter] An empty file cannot be uploaded through S3 multipart; use files.upload() or tus.')
      }

      return (await transport.json<Envelope<UploadSession>>('POST', `/drives/${driveId}/uploads`, {
        ...request,
        json: {
          protocol: protocol === 's3' ? 's3-multipart' : 'tus',
          parent_id: opts.parentId,
          node_id: opts.replace?.nodeId,
          name: opts.name,
          total_size_bytes: file.size,
          expected_sha256: opts.expectedSha256,
          mime_type: opts.mimeType,
        },
        etag: opts.replace?.etag,
      })).data
    }, file, opts, request)
  }

  function uploadRunner(
    source: string | (() => Promise<UploadSession>),
    file: Blob,
    opts: ResumableUploadOptions,
    request?: RequestOptions,
  ): ResumableUpload {
    const controller = new AbortController()
    const signal = request?.signal ? AbortSignal.any([controller.signal, request.signal]) : controller.signal
    const parts = new Map<number, number>()
    let session: UploadSession | undefined
    let running: Promise<Node> | undefined

    async function transfer(): Promise<Node> {
      signal.throwIfAborted()
      if (!session) {
        session = typeof source === 'function'
          ? await source()
          : await data<UploadSession>('GET', `/uploads/${source}`, { ...request, signal })
        // A pending create must finish so abort can delete the newly allocated session.
        if (controller.signal.aborted && session.protocol === 'tus') {
          await abortTus(transport, session.upload_id)
        }
        signal.throwIfAborted()
        for (const part of session.parts ?? []) parts.set(part.part_no, part.size)
      }

      if (session.protocol === 'direct' || (session.total_size_bytes != null && session.total_size_bytes !== file.size)) {
        throw new Error('[Vaulter] Incompatible upload session or file size.')
      }
      const chunkSize = opts.chunkSize ?? (session.chunk_size > 0 ? session.chunk_size : DEFAULT_CHUNK_SIZE)
      if (!Number.isSafeInteger(chunkSize) || chunkSize <= 0) throw new Error('[Vaulter] Invalid chunk size.')
      const run = { signal, total: file.size, chunkSize, onProgress: opts.onProgress }
      return session.protocol === 's3-multipart'
        ? runS3(transport, session.upload_id, file, run, parts)
        : runTus(transport, session.upload_id, file, run)
    }

    function start(): Promise<Node> {
      // Share concurrent starts and the completed result. Only failed transfers need restarting.
      running ??= transfer().catch((error) => {
        running = undefined
        throw error
      })
      return running
    }

    async function abort(): Promise<void> {
      if (controller.signal.aborted) return
      controller.abort(abortedError())
      if (session?.protocol === 'tus') await abortTus(transport, session.upload_id)
    }

    return {
      get uploadId() { return session?.upload_id ?? (typeof source === 'string' ? source : null) },
      start,
      abort,
    }
  }

  const grantsPage = (nodeId: NodeId, query?: CursorQuery, request?: RequestOptions): Promise<GrantPage> =>
    transport.json<GrantPage>('GET', `/nodes/${nodeId}/grants`, { ...request, query: cursorQuery(query) })
  const sharesPage = (nodeId: NodeId, query?: CursorQuery, request?: RequestOptions): Promise<CursorPage<Share>> =>
    transport.json<CursorPage<Share>>('GET', `/nodes/${nodeId}/shares`, { ...request, query: cursorQuery(query) })
  async function listGrantsTagged(nodeId: NodeId, request?: RequestOptions): Promise<GrantList> {
    const pages = await exhaust((cursor) => grantsPage(nodeId, { cursor }, request))
    const etag = pages[0].etag
    if (pages.some((read) => read.etag !== etag)) {
      // The set changed between two pages: the rows and the tag would not belong together.
      throw new Error(`The grants of node ${nodeId} changed while they were read; reload them.`)
    }

    return { etag, data: pages.flatMap((read) => read.data) }
  }

  return {
    drives: {
      get: (driveId, request) => data('GET', `/drives/${driveId}`, request),
      archive: (driveId, { etag }, request) => data('POST', `/drives/${driveId}/archive`, { ...request, etag }),
      unarchive: (driveId, { etag }, request) => data('POST', `/drives/${driveId}/unarchive`, { ...request, etag }),
      delete: (driveId, { etag }, request) => data('DELETE', `/drives/${driveId}`, { ...request, etag }),
    },

    nodes: {
      children: (driveId, query, request) =>
        page(`/drives/${driveId}/nodes`, {
          ...(query?.parent != null ? { parent: query.parent } : {}),
          ...cursorQuery(query),
        }, request),
      search: (driveId, q, query, request) => page(`/drives/${driveId}/search`, { q, ...cursorQuery(query) }, request),
      starred: (driveId, query, request) => page(`/drives/${driveId}/starred`, cursorQuery(query), request),
      shared: (query, request) => page('/shared', cursorQuery(query), request),
      get: (nodeId, request) => data('GET', `/nodes/${nodeId}`, request),
      getWithIncludes: (nodeId, include, request) =>
        data('GET', `/nodes/${nodeId}`, { ...request, query: { include: include.join(',') } }),
      update: (nodeId, patch, { etag }, request) => data('PATCH', `/nodes/${nodeId}`, { ...request, json: patch, etag }),
      setProperties: (nodeId, patch, { etag }, request) =>
        data('PATCH', `/nodes/${nodeId}/properties`, { ...request, json: patch, etag }),
      move: (nodeId, destinationId, { etag, onConflict }, request) =>
        data('POST', `/nodes/${nodeId}/move`, {
          ...request,
          json: { destination_id: destinationId, on_conflict: onConflict },
          etag,
        }),
      copy: (nodeId, destinationId, copyOptions, request) =>
        data('POST', `/nodes/${nodeId}/copy`, {
          ...request,
          json: { destination_id: destinationId ?? null, name: copyOptions?.name },
        }),
      trash: (nodeId, { etag }, request) => data('POST', `/nodes/${nodeId}/trash`, { ...request, etag }),
      restore: (nodeId, { etag, destinationId, onConflict }, request) =>
        data('POST', `/nodes/${nodeId}/restore`, {
          ...request,
          json: { destination_id: destinationId, on_conflict: onConflict },
          etag,
        }),
      purge: (nodeId, { etag }, request) => send('DELETE', `/nodes/${nodeId}`, { ...request, etag }),
      star: (nodeId, request) => data('PUT', `/nodes/${nodeId}/star`, request),
      unstar: (nodeId, request) => data('DELETE', `/nodes/${nodeId}/star`, request),
      abilities: (nodeId, abilityOptions, request) =>
        data('GET', `/nodes/${nodeId}/abilities`, { ...request, query: { explain: abilityOptions?.explain } }),
    },

    trash: {
      list: (driveId, query, request) => page(`/drives/${driveId}/trash`, cursorQuery(query), request),
      empty: async (driveId, request) =>
        (await data<{ purged_count: number }>('DELETE', `/drives/${driveId}/trash`, request)).purged_count,
    },

    folders: {
      create: (driveId, input, request) =>
        data('POST', `/drives/${driveId}/folders`, {
          ...request,
          json: { name: input.name, parent_id: input.parentId ?? null },
        }),
    },

    files: {
      upload: (driveId, file, uploadOptions, request) => {
        const form = new FormData()
        form.append('file', file, uploadOptions?.name)
        if (uploadOptions?.parentId != null) {
          form.append('parent_id', uploadOptions.parentId)
        }
        if (uploadOptions?.name != null) {
          form.append('name', uploadOptions.name)
        }
        // FormData drives its own multipart Content-Type/boundary — never set it.
        return data('POST', `/drives/${driveId}/files`, { ...request, body: form })
      },
      downloadUrl: (nodeId) => transport.url(`/files/${nodeId}/download`),
      download: (nodeId, request) => blob(`/files/${nodeId}/download`, request),
      revisions: (nodeId, query, request) => page(`/files/${nodeId}/revisions`, cursorQuery(query), request),
      addRevision: (nodeId, file, { etag }, request) => {
        const form = new FormData()
        form.append('file', file)
        return data('POST', `/files/${nodeId}/revisions`, { ...request, body: form, etag })
      },
      revisionDownloadUrl: (nodeId, revisionId) =>
        transport.url(`/files/${nodeId}/revisions/${revisionId}/download`),
      downloadRevision: (nodeId, revisionId, request) => blob(`/files/${nodeId}/revisions/${revisionId}/download`, request),
      restoreRevision: (nodeId, revisionId, { etag }, request) =>
        data('POST', `/files/${nodeId}/revisions/${revisionId}/restore`, { ...request, etag }),
      setRevisionRetention: (nodeId, revisionId, keepForever, request) =>
        data('PATCH', `/files/${nodeId}/revisions/${revisionId}`, { ...request, json: { keep_forever: keepForever } }),
      deleteRevision: (nodeId, revisionId, request) => send('DELETE', `/files/${nodeId}/revisions/${revisionId}`, request),
    },

    uploads: {
      start: startUpload,
      resume: (id, file, opts, request) => uploadRunner(id, file, opts ?? {}, request),
      show: (uploadId, request) => data('GET', `/uploads/${uploadId}`, request),
    },

    documents: {
      create: (driveId, input, request) =>
        data('POST', `/drives/${driveId}/documents`, {
          ...request,
          json: {
            name: input.name,
            parent_id: input.parentId ?? null,
            type: input.type,
            content: input.content,
          },
        }),
      content: (nodeId, request) => documentContent('GET', `/documents/${nodeId}/content`, request),
      update: (nodeId, content, { etag }, request) =>
        documentContent('PUT', `/documents/${nodeId}/content`, { ...request, json: { content }, etag }),
      export: async (nodeId, format, exportOptions, request) => {
        const response = await transport.raw('GET', `/documents/${nodeId}/export/${format}`, {
          ...request,
          query: { revision: exportOptions?.revision },
          accept: '*/*',
        })

        return {
          blob: await response.blob(),
          filename: filenameFromDisposition(response.headers.get('Content-Disposition')) ?? `export-${nodeId}`,
          mimeType: response.headers.get('Content-Type') ?? 'application/octet-stream',
        }
      },
      revisions: (nodeId, query, request) => page(`/documents/${nodeId}/revisions`, cursorQuery(query), request),
      revision: (nodeId, revisionId, request) => data('GET', `/documents/${nodeId}/revisions/${revisionId}`, request),
      snapshot: (nodeId, snapshotOptions, request) =>
        data('POST', `/documents/${nodeId}/revisions`, {
          ...request,
          json: { label: snapshotOptions?.label, keep_forever: snapshotOptions?.keepForever },
        }),
      copyRevision: (nodeId, revisionId, copyOptions, request) =>
        data('POST', `/documents/${nodeId}/revisions/${revisionId}/copy`, {
          ...request,
          json: {
            destination_id: copyOptions?.destinationId ?? null,
            name: copyOptions?.name ?? undefined,
            on_conflict: copyOptions?.onConflict ?? undefined,
          },
        }),
      setRevisionRetention: (nodeId, revisionId, keepForever, request) =>
        data('PATCH', `/documents/${nodeId}/revisions/${revisionId}`, { ...request, json: { keep_forever: keepForever } }),
      restoreRevision: (nodeId, revisionId, { etag }, request) =>
        documentContent('POST', `/documents/${nodeId}/revisions/${revisionId}/restore`, { ...request, etag }),
      collaborationSession: (nodeId, sessionOptions, request) =>
        data('POST', `/documents/${nodeId}/collaboration/session`, {
          ...request,
          json: sessionOptions?.schemaVersion === undefined ? {} : { schema_version: sessionOptions.schemaVersion },
        }),
    },

    grants: {
      page: grantsPage,
      list: async (nodeId, request) => (await listGrantsTagged(nodeId, request)).data,
      listTagged: listGrantsTagged,
      create: (nodeId, input, request) =>
        data('POST', `/nodes/${nodeId}/grants`, {
          ...request,
          json: {
            subject: input.subject,
            role: input.role,
            scope: input.scope,
            expires_at: input.expiresAt,
          },
        }),
      revoke: (nodeId, grantId, { etag }, request) => send('DELETE', `/nodes/${nodeId}/grants/${grantId}`, { ...request, etag }),
    },

    access: {
      restrictInheritance: (nodeId, { etag, mode }, request) =>
        data('POST', `/nodes/${nodeId}/inheritance/restrict`, { ...request, json: { mode }, etag }),
      restoreInheritance: (nodeId, { etag }, request) => data('POST', `/nodes/${nodeId}/inheritance/restore`, { ...request, etag }),
    },

    shares: {
      page: sharesPage,
      list: async (nodeId, request) => (await exhaust((cursor) => sharesPage(nodeId, { cursor }, request))).flatMap((read) => read.data),
      create: (nodeId, input, request) =>
        data('POST', `/nodes/${nodeId}/shares`, {
          ...request,
          json: {
            role: input?.role,
            audience: input?.audience,
            scope: input?.scope,
            password: input?.password,
            expires_at: input?.expiresAt,
            max_uses: input?.maxUses,
          },
        }),
      // `undefined` keys are dropped by JSON, so only the fields given reach the server.
      update: (nodeId, shareId, input, { etag }, request) =>
        data('PATCH', `/nodes/${nodeId}/shares/${shareId}`, {
          ...request,
          json: {
            audience: input.audience,
            password: input.password,
            expires_at: input.expiresAt,
            max_uses: input.maxUses,
          },
          etag,
        }),
      rotate: (nodeId, shareId, { etag }, request) => data('POST', `/nodes/${nodeId}/shares/${shareId}/rotate`, { ...request, etag }),
      revoke: (nodeId, shareId, { etag }, request) => send('DELETE', `/nodes/${nodeId}/shares/${shareId}`, { ...request, etag }),
    },

    publicShares: {
      get: async (token, access, request) => {
        const { body, headers } = await transport.jsonWithHeaders<Envelope<PublicNode>>('GET', `/shares/${token}`, {
          ...request,
          headers: shareHeaders(access),
        })

        return attachShareSession(body.data, headers)
      },
      nodes: async (token, query, access, request) => {
        const { body, headers } = await transport.jsonWithHeaders<CursorPage<PublicNode>>('GET', `/shares/${token}/nodes`, {
          ...request,
          query: cursorQuery(query),
          headers: shareHeaders(access),
        })

        return attachShareSession(body, headers)
      },
      downloadUrl: (token, nodeId) =>
        transport.url(`/shares/${token}/download${nodeId !== undefined ? `?node=${encodeURIComponent(nodeId)}` : ''}`),
      unlock: (token, password, nodeId, request) =>
        data('POST', `/shares/${token}/unlock`, { ...request, json: { password, node: nodeId } }),
    },

    comments: {
      list: (nodeId, query, request) => page(`/nodes/${nodeId}/comments`, cursorQuery(query), request),
      add: (nodeId, input, request) =>
        data('POST', `/nodes/${nodeId}/comments`, {
          ...request,
          json: { body: input.body, parent_id: input.parentId, anchor: input.anchor },
        }),
      resolve: (nodeId, commentId, { etag }, request) => data('POST', `/nodes/${nodeId}/comments/${commentId}/resolve`, { ...request, etag }),
      remove: async (nodeId, commentId, { etag }, request) => {
        const result = await transport.json<{ data: Comment } | undefined>('DELETE', `/nodes/${nodeId}/comments/${commentId}`, { ...request, etag })
        return result?.data
      },
    },

    activity: {
      forDrive: (driveId, query, request) => page(`/drives/${driveId}/activity`, cursorQuery(query), request),
      forNode: (nodeId, query, request) => page(`/nodes/${nodeId}/activity`, cursorQuery(query), request),
    },

    changes: {
      start: async (driveId, request) => (await data<{ cursor: string }>('GET', `/drives/${driveId}/changes/start`, request)).cursor,
      list: (driveId, query, request) =>
        transport.json<ChangePage>('GET', `/drives/${driveId}/changes`, {
          ...request,
          query: { cursor: query.cursor, limit: query.limit },
        }),
    },
  }
}
