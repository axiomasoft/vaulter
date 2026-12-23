export const HOST_PROTOCOL_VERSION = 1 as const

export const COMMAND_KINDS = [
  'document.replaceSnapshot',
  'document.createSnapshot',
] as const

export type HostCommandKind = (typeof COMMAND_KINDS)[number]

export type HostCommandStatus = 'committed' | 'pending' | 'conflict' | 'rejected' | 'unknown'

export type HostDurability = 'local' | 'synced'

export type HostWriteMode = 'snapshot' | 'journal' | 'external' | 'readonly'

export type HostResultDomain = 'snapshot' | 'journal' | 'external'

export interface HostErrorInfo {
  code: string
  retryable: boolean
  traceId?: string
}

export interface HostLimits {
  maxReadBytes: number
  maxPayloadBytes: number
}

export interface HostCapabilities {
  documents: boolean
  drafts: boolean
  events: boolean
  jobs: boolean
  rooms?: boolean
  ai?: boolean
}

export interface HostSessionDescription {
  workspaceId: string
  epoch: number
  capabilities: HostCapabilities
  limits: HostLimits
  locale: string
  online: boolean
}

export interface ResourceOpenRequest {
  workspaceId: string
  resourceId: string
  revision?: string
}

export interface ResourceOpenResult {
  workspaceId: string
  resourceId: string
  kind: string
  revision: string
  etag?: string
  writeMode: HostWriteMode
  abilities: string[]
  handle: string
  length: number
  content?: unknown
}

export interface BytesReadRequest {
  handle: string
  offset: number
  length: number
}

export interface BytesReadResult {
  bytes: Uint8Array
  actualLength: number
  eof: boolean
}

export interface DraftCheckpointRequest {
  workspaceId: string
  resourceId: string
  localVersion: number
  payloadRef: string
}

export interface DraftCheckpointResult {
  durableVersion: number
}

export interface DocumentReplaceSnapshotPayload {
  payloadRef?: string
  schemaVersion?: number
  content?: unknown
}

export interface DocumentCreateSnapshotPayload {
  payloadRef?: string
  schemaVersion?: number
  content?: unknown
}

export interface HostCommandPayloadMap {
  'document.replaceSnapshot': DocumentReplaceSnapshotPayload
  'document.createSnapshot': DocumentCreateSnapshotPayload
}

export interface HostCommandEnvelope<K extends HostCommandKind = HostCommandKind> {
  v: typeof HOST_PROTOCOL_VERSION
  workspaceId: string
  epoch: number
  resourceId: string
  operationId: string
  baseRevision: string | null
  kind: K
  payload: HostCommandPayloadMap[K]
}

export interface HostCommandReceipt {
  v: typeof HOST_PROTOCOL_VERSION
  workspaceId: string
  resourceId: string
  operationId: string
  status: HostCommandStatus
  revision?: string
  etag?: string
  durability?: HostDurability
  domain?: HostResultDomain
  content?: unknown
  error?: HostErrorInfo
}

export interface HostEvent {
  type: 'document.updated' | 'document.conflict' | 'session.changed'
  workspaceId: string
  epoch: number
  resourceId?: string
  revision?: string
  operationId?: string
}

export interface HostEventFilter {
  resourceId?: string
  types?: HostEvent['type'][]
}

export interface HostSubscription {
  dispose(): void
}

export interface HostJobRequest {
  type: string
  inputVersion: number
  params: Record<string, unknown>
}

export interface HostJobReceipt {
  jobId: string
  status: 'queued' | 'running' | 'completed' | 'failed' | 'cancelled'
  error?: HostErrorInfo
}

export interface HostSessionPort {
  describe(workspaceId: string): Promise<HostSessionDescription>
}

export interface HostResourcesPort {
  open(request: ResourceOpenRequest): Promise<ResourceOpenResult>
}

export interface HostBytesPort {
  read(request: BytesReadRequest): Promise<BytesReadResult>
  close(handle: string): Promise<void>
}

export interface HostDraftsPort {
  checkpoint(request: DraftCheckpointRequest): Promise<DraftCheckpointResult>
}

export interface HostCommandsPort {
  execute<K extends HostCommandKind>(command: HostCommandEnvelope<K>): Promise<HostCommandReceipt>
  status(workspaceId: string, operationId: string): Promise<HostCommandReceipt>
}

export interface HostEventsPort {
  subscribe(
    workspaceId: string,
    epoch: number,
    filter: HostEventFilter,
    listener: (event: HostEvent) => void,
  ): HostSubscription
}

export interface HostJobsPort {
  start(request: HostJobRequest): Promise<HostJobReceipt>
  cancel(jobId: string): Promise<HostJobReceipt>
}

export interface HostRoomsPort {
  open(workspaceId: string, resourceId: string): Promise<{ roomId: string }>
}

export interface HostAiPort {
  propose(workspaceId: string, resourceId: string, prompt: string): Promise<{ proposalId: string }>
}

export interface HostAdapter {
  session: HostSessionPort
  resources: HostResourcesPort
  bytes?: HostBytesPort
  drafts?: HostDraftsPort
  commands: HostCommandsPort
  events?: HostEventsPort
  jobs?: HostJobsPort
  rooms?: HostRoomsPort
  ai?: HostAiPort
}

export interface HostValidationResult {
  valid: boolean
  code?: string
}

const COMMAND_KIND_SET: ReadonlySet<string> = new Set<string>(COMMAND_KINDS)

const COMMAND_STATUS_SET: ReadonlySet<string> = new Set<string>([
  'committed',
  'pending',
  'conflict',
  'rejected',
  'unknown',
])

const DURABILITY_SET: ReadonlySet<string> = new Set<string>(['local', 'synced'])

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function isNonEmptyString(value: unknown): value is string {
  return typeof value === 'string' && value.length > 0
}

export function isHostCommandKind(value: unknown): value is HostCommandKind {
  return typeof value === 'string' && COMMAND_KIND_SET.has(value)
}

export function validateHostCommand(value: unknown): HostValidationResult {
  if (!isRecord(value)) {
    return { valid: false, code: 'invalid_envelope' }
  }
  if (value.v !== HOST_PROTOCOL_VERSION) {
    return { valid: false, code: 'unsupported_version' }
  }
  if (!isNonEmptyString(value.workspaceId)) {
    return { valid: false, code: 'invalid_workspace' }
  }
  if (typeof value.epoch !== 'number' || !Number.isInteger(value.epoch) || value.epoch < 0) {
    return { valid: false, code: 'invalid_epoch' }
  }
  if (!isNonEmptyString(value.resourceId)) {
    return { valid: false, code: 'invalid_resource' }
  }
  if (!isNonEmptyString(value.operationId)) {
    return { valid: false, code: 'invalid_operation_id' }
  }
  if (!isHostCommandKind(value.kind)) {
    return { valid: false, code: 'unknown_command_kind' }
  }
  if (value.kind === 'document.replaceSnapshot') {
    if (!isNonEmptyString(value.baseRevision)) {
      return { valid: false, code: 'base_revision_required' }
    }
  } else if (value.baseRevision !== null && !isNonEmptyString(value.baseRevision)) {
    return { valid: false, code: 'invalid_base_revision' }
  }
  if (!isRecord(value.payload)) {
    return { valid: false, code: 'invalid_payload' }
  }
  return { valid: true }
}

export function validateHostResult(value: unknown): HostValidationResult {
  if (!isRecord(value)) {
    return { valid: false, code: 'invalid_receipt' }
  }
  if (value.v !== HOST_PROTOCOL_VERSION) {
    return { valid: false, code: 'unsupported_version' }
  }
  if (!isNonEmptyString(value.workspaceId)) {
    return { valid: false, code: 'invalid_workspace' }
  }
  if (!isNonEmptyString(value.resourceId)) {
    return { valid: false, code: 'invalid_resource' }
  }
  if (!isNonEmptyString(value.operationId)) {
    return { valid: false, code: 'invalid_operation_id' }
  }
  if (typeof value.status !== 'string' || !COMMAND_STATUS_SET.has(value.status)) {
    return { valid: false, code: 'invalid_status' }
  }
  if (value.durability !== undefined && (typeof value.durability !== 'string' || !DURABILITY_SET.has(value.durability))) {
    return { valid: false, code: 'invalid_durability' }
  }
  return { valid: true }
}

export function assertScopeMatch(expectedWorkspaceId: string, actualWorkspaceId: string): boolean {
  return expectedWorkspaceId === actualWorkspaceId
}

export interface MemoryDocumentRecord {
  workspaceId: string
  resourceId: string
  revision: string
  etag: string
  abilities: string[]
  content: unknown
}

export interface MemoryHostOptions {
  workspaceId: string
  epoch?: number
  locale?: string
  online?: boolean
  documents?: MemoryDocumentRecord[]
}

export interface MemoryHostController {
  host: HostAdapter
  writeAttempts: () => number
  advanceRevision: (resourceId: string, nextRevision: string, nextEtag: string, content: unknown) => void
}

function stablePayloadFingerprint(payload: unknown): string {
  return JSON.stringify(payload ?? null)
}

export function createMemoryHost(options: MemoryHostOptions): MemoryHostController {
  const epoch = options.epoch ?? 1
  const docs = new Map<string, MemoryDocumentRecord>()
  const receipts = new Map<string, { fingerprint: string; receipt: HostCommandReceipt }>()
  const listeners = new Set<{ filter: HostEventFilter; listener: (event: HostEvent) => void }>()
  let writeCount = 0
  let revisionCounter = 100

  for (const doc of options.documents ?? []) {
    if (doc.workspaceId !== options.workspaceId) throw new Error('workspace_mismatch')
    docs.set(doc.resourceId, structuredClone(doc))
  }

  function emit(event: HostEvent): void {
    for (const entry of listeners) {
      if (entry.filter.resourceId && entry.filter.resourceId !== event.resourceId) {
        continue
      }
      if (entry.filter.types && !entry.filter.types.includes(event.type)) {
        continue
      }
      entry.listener(event)
    }
  }

  const host: HostAdapter = {
    session: {
      async describe(workspaceId: string): Promise<HostSessionDescription> {
        if (!assertScopeMatch(options.workspaceId, workspaceId)) {
          throw new Error('workspace_mismatch')
        }
        return {
          workspaceId: options.workspaceId,
          epoch,
          capabilities: {
            documents: true,
            drafts: false,
            events: true,
            jobs: false,
          },
          limits: {
            maxReadBytes: 1024 * 1024,
            maxPayloadBytes: 5 * 1024 * 1024,
          },
          locale: options.locale ?? 'en',
          online: options.online ?? true,
        }
      },
    },
    resources: {
      async open(request: ResourceOpenRequest): Promise<ResourceOpenResult> {
        if (!assertScopeMatch(options.workspaceId, request.workspaceId)) {
          throw new Error('workspace_mismatch')
        }
        const doc = docs.get(request.resourceId)
        if (!doc) {
          throw new Error('not_found')
        }
        if (!doc.abilities.includes('read')) throw new Error('access_revoked')
        if (request.revision !== undefined && request.revision !== doc.revision) {
          throw new Error('revision_unavailable')
        }
        const isHistory = request.revision !== undefined
        return {
          workspaceId: doc.workspaceId,
          resourceId: doc.resourceId,
          kind: 'document',
          revision: doc.revision,
          etag: doc.etag,
          writeMode: isHistory || !doc.abilities.includes('write') ? 'readonly' : 'snapshot',
          abilities: isHistory ? ['read'] : [...doc.abilities],
          handle: `mem_${doc.resourceId}`,
          length: new TextEncoder().encode(JSON.stringify(doc.content ?? null)).byteLength,
          content: structuredClone(doc.content),
        }
      },
    },
    commands: {
      async execute<K extends HostCommandKind>(command: HostCommandEnvelope<K>): Promise<HostCommandReceipt> {
        const check = validateHostCommand(command)
        if (!check.valid) {
          return {
            v: HOST_PROTOCOL_VERSION,
            workspaceId: command.workspaceId,
            resourceId: command.resourceId,
            operationId: command.operationId,
            status: 'rejected',
            error: { code: check.code ?? 'invalid_command', retryable: false },
          }
        }
        if (!assertScopeMatch(options.workspaceId, command.workspaceId)) {
          return {
            v: HOST_PROTOCOL_VERSION,
            workspaceId: command.workspaceId,
            resourceId: command.resourceId,
            operationId: command.operationId,
            status: 'rejected',
            error: { code: 'workspace_mismatch', retryable: false },
          }
        }
        const target = docs.get(command.resourceId)
        const denied = command.epoch !== epoch ? 'session.epoch_changed'
          : target && !target.abilities.includes('write') ? 'access_revoked' : null
        if (denied) {
          return {
            v: HOST_PROTOCOL_VERSION, workspaceId: command.workspaceId, resourceId: command.resourceId,
            operationId: command.operationId, status: 'rejected', error: { code: denied, retryable: false },
          }
        }
        const fingerprint = stablePayloadFingerprint({
          kind: command.kind,
          resourceId: command.resourceId,
          baseRevision: command.baseRevision,
          payload: command.payload,
        })
        const previous = receipts.get(command.operationId)
        if (previous) {
          if (previous.fingerprint !== fingerprint) {
            return {
              v: HOST_PROTOCOL_VERSION,
              workspaceId: command.workspaceId,
              resourceId: command.resourceId,
              operationId: command.operationId,
              status: 'rejected',
              error: { code: 'idempotency_payload_mismatch', retryable: false },
            }
          }
          return structuredClone(previous.receipt)
        }

        if (command.kind === 'document.createSnapshot') {
          if (target) {
            return {
              v: HOST_PROTOCOL_VERSION, workspaceId: command.workspaceId, resourceId: command.resourceId,
              operationId: command.operationId, status: 'conflict', error: { code: 'already_exists', retryable: false },
            }
          }
          writeCount += 1
          revisionCounter += 1
          const nextRev = `rev_${revisionCounter}`
          const nextEtag = `"etag-${revisionCounter}"`
          docs.set(command.resourceId, {
            workspaceId: command.workspaceId,
            resourceId: command.resourceId,
            revision: nextRev,
            etag: nextEtag,
            abilities: ['read', 'write'],
            content: structuredClone(command.payload.content ?? null),
          })
          const receipt: HostCommandReceipt = {
            v: HOST_PROTOCOL_VERSION,
            workspaceId: command.workspaceId,
            resourceId: command.resourceId,
            operationId: command.operationId,
            status: 'committed',
            revision: nextRev,
            etag: nextEtag,
            durability: 'local',
            domain: 'snapshot',
            content: structuredClone(command.payload.content ?? null),
          }
          receipts.set(command.operationId, { fingerprint, receipt: structuredClone(receipt) })
          emit({
            type: 'document.updated',
            workspaceId: command.workspaceId,
            epoch,
            resourceId: command.resourceId,
            revision: nextRev,
            operationId: command.operationId,
          })
          return receipt
        }

        const doc = docs.get(command.resourceId)
        if (!doc) {
          return {
            v: HOST_PROTOCOL_VERSION,
            workspaceId: command.workspaceId,
            resourceId: command.resourceId,
            operationId: command.operationId,
            status: 'rejected',
            error: { code: 'not_found', retryable: false },
          }
        }
        writeCount += 1
        if (command.baseRevision !== doc.revision && command.baseRevision !== doc.etag) {
          const conflictReceipt: HostCommandReceipt = {
            v: HOST_PROTOCOL_VERSION,
            workspaceId: command.workspaceId,
            resourceId: command.resourceId,
            operationId: command.operationId,
            status: 'conflict',
            revision: doc.revision,
            etag: doc.etag,
            domain: 'snapshot',
            error: { code: 'stale_write', retryable: false },
          }
          receipts.set(command.operationId, { fingerprint, receipt: conflictReceipt })
          emit({
            type: 'document.conflict',
            workspaceId: command.workspaceId,
            epoch,
            resourceId: command.resourceId,
            revision: doc.revision,
            operationId: command.operationId,
          })
          return conflictReceipt
        }

        revisionCounter += 1
        const nextRev = `rev_${revisionCounter}`
        const nextEtag = `"etag-${revisionCounter}"`
        doc.revision = nextRev
        doc.etag = nextEtag
        doc.content = structuredClone(command.payload.content ?? doc.content)
        const receipt: HostCommandReceipt = {
          v: HOST_PROTOCOL_VERSION,
          workspaceId: command.workspaceId,
          resourceId: command.resourceId,
          operationId: command.operationId,
          status: 'committed',
          revision: nextRev,
          etag: nextEtag,
          durability: 'local',
          domain: 'snapshot',
          content: structuredClone(doc.content),
        }
        receipts.set(command.operationId, { fingerprint, receipt: structuredClone(receipt) })
        emit({
          type: 'document.updated',
          workspaceId: command.workspaceId,
          epoch,
          resourceId: command.resourceId,
          revision: nextRev,
          operationId: command.operationId,
        })
        return receipt
      },
      async status(workspaceId: string, operationId: string): Promise<HostCommandReceipt> {
        if (!assertScopeMatch(options.workspaceId, workspaceId)) {
          return {
            v: HOST_PROTOCOL_VERSION,
            workspaceId,
            resourceId: '',
            operationId,
            status: 'rejected',
            error: { code: 'workspace_mismatch', retryable: false },
          }
        }
        const previous = receipts.get(operationId)
        if (!previous) {
          return {
            v: HOST_PROTOCOL_VERSION,
            workspaceId,
            resourceId: '',
            operationId,
            status: 'unknown',
          }
        }
        return structuredClone(previous.receipt)
      },
    },
    events: {
      subscribe(
        workspaceId: string,
        eventEpoch: number,
        filter: HostEventFilter,
        listener: (event: HostEvent) => void,
      ): HostSubscription {
        if (!assertScopeMatch(options.workspaceId, workspaceId)) {
          throw new Error('workspace_mismatch')
        }
        if (eventEpoch !== epoch) throw new Error('session.epoch_changed')
        const entry = { filter, listener }
        listeners.add(entry)
        return {
          dispose() {
            listeners.delete(entry)
          },
        }
      },
    },
  }

  return {
    host,
    writeAttempts: () => writeCount,
    advanceRevision(resourceId: string, nextRevision: string, nextEtag: string, content: unknown): void {
      const doc = docs.get(resourceId)
      if (!doc) {
        return
      }
      doc.revision = nextRevision
      doc.etag = nextEtag
      doc.content = structuredClone(content)
    },
  }
}

export * from './manifest'
export * from './compose'
