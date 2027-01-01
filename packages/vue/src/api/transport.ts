import { VaulterApiError } from './errors'

export function isStrongEtag(value: unknown): value is string {
  return typeof value === 'string' && /^"[\x21\x23-\x7e\x80-\xff]*"$/.test(value)
}

export interface VaulterClientOptions {
  /** Base URL of the Vaulter REST API, version segment included (default: `/api/vaulter/v1`). */
  baseUrl?: string
  /** Extra request headers, or a getter (e.g. for a rotating bearer token). */
  headers?: Record<string, string> | (() => Record<string, string>)
  /** CSRF token sent as `X-CSRF-TOKEN`. */
  csrfToken?: string
  /** Optional total deadline in milliseconds, including retries. Excludes uploads and downloads. */
  timeoutMs?: number
  /** Custom fetch implementation (defaults to the global `fetch`). */
  fetch?: typeof fetch
}

export interface RequestOptions {
  signal?: AbortSignal
  /** Reuse the original key when repeating the same mutation after a lost response. */
  idempotencyKey?: string
}

export interface RequestInitLike extends RequestOptions {
  /** A JSON body, serialised by the transport. */
  json?: unknown
  /** A raw body sent as-is (FormData, a Blob chunk): no JSON, no Content-Type default. */
  body?: BodyInit | null
  query?: object
  headers?: Record<string, string>
  /** The opaque ETag of the representation being changed; sent as `If-Match`. */
  etag?: string
  accept?: string
  /**
   * `manual` leaves a 3xx (or the browser's opaque redirect) for the caller.
   * File downloads use it so a `direct_signed` 302 is not followed into a cross-origin URL.
   */
  redirect?: RequestRedirect
}

/** The one place that talks to `fetch`: headers, version guard, problem+json parsing. */
export interface Transport {
  /** A request that returns the raw `Response` (2xx only). */
  raw(method: string, path: string, init?: RequestInitLike): Promise<Response>
  /** A JSON request; `undefined` for an empty (204) body. */
  json<T>(method: string, path: string, init?: RequestInitLike): Promise<T>
  /** Read the JSON body inside the retry loop and keep response headers such as ETag. */
  jsonWithHeaders<T>(method: string, path: string, init?: RequestInitLike): Promise<{ body: T, headers: Headers }>
  /** The base-prefixed URL of a path — for `<a href>` / `<img src>`. */
  url(path: string): string
}

const SUPPORTED_MAJOR = 1

/** A redirect the caller asked not to follow: a real 3xx, or the browser's filtered `opaqueredirect` (status 0). */
function isUntakenRedirect(response: Response): boolean {
  return response.type === 'opaqueredirect' || (response.status >= 300 && response.status < 400)
}

export function toQueryString(query?: object): string {
  if (!query) {
    return ''
  }

  const params = new URLSearchParams()
  for (const [key, value] of Object.entries(query)) {
    if (value !== undefined && value !== null) {
      params.append(key, String(value))
    }
  }

  const serialized = params.toString()

  return serialized ? `?${serialized}` : ''
}

// Operations with an IdempotencyKey parameter in vaulter-v1.yaml.
const receiptRoutes: Record<string, RegExp[]> = {
  POST: [
    /^\/nodes\/[^/]+\/(grants|shares|comments|move|copy|trash|restore|inheritance\/(restrict|restore))$/,
    /^\/nodes\/[^/]+\/(shares\/[^/]+\/rotate|comments\/[^/]+\/resolve)$/,
    /^\/drives\/[^/]+\/(archive|unarchive|folders|uploads|documents)$/,
    /^\/documents\/[^/]+\/revisions(\/[^/]+\/(copy|restore))?$/,
    /^\/files\/[^/]+\/revisions\/[^/]+\/restore$/,
    /^\/webhook-endpoints(\/[^/]+\/(deactivate|rotate-secret|deliveries\/[^/]+\/redeliver))?$/,
  ],
  PATCH: [
    /^\/nodes\/[^/]+(\/properties|\/shares\/[^/]+)?$/,
    /^\/webhook-endpoints\/[^/]+$/,
  ],
  DELETE: [
    /^\/nodes\/[^/]+(\/(grants|shares|comments)\/[^/]+)?$/,
    /^\/drives\/[^/]+(\/trash)?$/,
    /^\/files\/[^/]+\/revisions\/[^/]+$/,
    /^\/webhook-endpoints\/[^/]+$/,
  ],
}

function newKey(): string {
  // randomUUID is unavailable on non-secure origins.
  if (crypto.randomUUID) return crypto.randomUUID()
  return Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('')
}

export function retryDelay(ms: number, signal?: AbortSignal): Promise<void> {
  return new Promise((resolve, reject) => {
    signal?.throwIfAborted()
    const timer = setTimeout(() => {
      signal?.removeEventListener('abort', abort)
      resolve()
    }, ms)
    function abort() {
      clearTimeout(timer)
      reject(signal?.reason)
    }
    signal?.addEventListener('abort', abort, { once: true })
  })
}

export function createTransport(options: VaulterClientOptions = {}): Transport {
  const baseUrl = (options.baseUrl ?? '/api/vaulter/v1').replace(/\/+$/, '')
  const fetchImpl = options.fetch ?? globalThis.fetch.bind(globalThis)

  // The first response that names an API version decides, for this and every later call.
  let versionChecked = false
  let versionMismatch: string | null = null

  function defaultHeaders(): Record<string, string> {
    const provided = typeof options.headers === 'function' ? options.headers() : options.headers ?? {}
    const headers: Record<string, string> = { ...provided }

    if (options.csrfToken) {
      headers['X-CSRF-TOKEN'] = options.csrfToken
    }

    return headers
  }

  function checkVersion(response: Response): void {
    if (versionChecked) {
      return
    }

    const header = response.headers.get('X-Vaulter-Api-Version')
    if (header === null) {
      // A proxy error page or a non-Vaulter reply says nothing about the API version.
      return
    }

    versionChecked = true
    if (Number.parseInt(header, 10) !== SUPPORTED_MAJOR) {
      versionMismatch = header
      throw VaulterApiError.apiVersionMismatch(header, response)
    }
  }

  async function request<T>(
    method: string,
    path: string,
    init: RequestInitLike,
    read: (response: Response) => Promise<T>,
  ): Promise<T> {
    if (versionMismatch !== null) {
      throw VaulterApiError.apiVersionMismatch(versionMismatch)
    }
    if (init.etag !== undefined && !isStrongEtag(init.etag)) {
      throw new TypeError('If-Match requires a strong ETag in quotes.')
    }

    method = method.toUpperCase()
    const route = path.split('?')[0]
    const receipt = receiptRoutes[method]?.some(pattern => pattern.test(route)) ?? false
    const transfer = /(^|\/)uploads(\/|$)|\/download$|\/export\//.test(route)
      || init.body instanceof FormData || init.body instanceof Blob
    const hasJson = init.json !== undefined
    const headers: Record<string, string> = {
      Accept: init.accept ?? 'application/json',
      ...(hasJson ? { 'Content-Type': 'application/json' } : {}),
      ...(init.etag !== undefined ? { 'If-Match': init.etag } : {}),
      ...defaultHeaders(),
      ...init.headers,
    }
    const keyHeader = Object.keys(headers).find(name => name.toLowerCase() === 'idempotency-key')
    const key = init.idempotencyKey ?? (keyHeader ? headers[keyHeader] : undefined)
      ?? (receipt ? newKey() : undefined)
    if (key !== undefined) headers[keyHeader ?? 'Idempotency-Key'] = key

    let signal = init.signal
    if (!transfer && options.timeoutMs !== undefined) {
      const timeout = AbortSignal.timeout(options.timeoutMs)
      if (key) {
        // A timeout can also lose a committed result, including while waiting for a retry.
        timeout.addEventListener('abort', () => Object.assign(timeout.reason, { idempotencyKey: key }), { once: true })
      }
      signal = signal ? AbortSignal.any([signal, timeout]) : timeout
    }

    const url = `${baseUrl}${path}${toQueryString(init.query)}`
    const config: RequestInit = {
      method,
      credentials: 'same-origin',
      headers,
      body: hasJson ? JSON.stringify(init.json) : init.body ?? undefined,
      signal,
      redirect: init.redirect,
    }

    // Only replay safe reads or mutations protected by a server receipt.
    const replayable = method === 'GET' || method === 'HEAD' || (receipt && !!key?.trim())
    for (let attempt = 0; ; attempt++) {
      try {
        signal?.throwIfAborted()
        const response = await fetchImpl(url, config)
        checkVersion(response)
        if (!response.ok && !(init.redirect === 'manual' && isUntakenRedirect(response))) {
          throw await VaulterApiError.fromResponse(response)
        }
        return await read(response)
      } catch (error) {
        signal?.throwIfAborted()
        const problem = error instanceof VaulterApiError
        const retry = problem ? error.retryable === 'with_backoff' : error instanceof TypeError
        const seconds = problem ? error.retryAfterSeconds : null
        const delay = seconds === null ? 250 * 2 ** attempt : seconds * 1000
        if (!replayable || !retry || attempt >= 2 || delay > 2_147_483_647) {
          if (key && error instanceof TypeError) {
            // A custom fetch can reuse or freeze its rejection. Keep the key local to this call.
            throw Object.assign(new TypeError(error.message, { cause: error }), { idempotencyKey: key })
          }
          if (key && problem) {
            Object.assign(error, { idempotencyKey: key })
          }
          throw error
        }
        await retryDelay(delay, signal)
      }
    }
  }

  function raw(method: string, path: string, init: RequestInitLike = {}): Promise<Response> {
    return request(method, path, init, async response => response)
  }

  function jsonWithHeaders<T>(method: string, path: string, init: RequestInitLike = {}) {
    return request(method, path, init, async response => ({
      body: response.status === 204 ? undefined as T : await response.json() as T,
      headers: response.headers,
    }))
  }

  async function json<T>(method: string, path: string, init?: RequestInitLike): Promise<T> {
    return (await jsonWithHeaders<T>(method, path, init)).body
  }

  return { raw, json, jsonWithHeaders, url: (path) => `${baseUrl}${path}` }
}
