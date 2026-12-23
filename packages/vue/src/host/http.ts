import type { VaulterClient } from '../api/client'
import { isStrongEtag } from '../api/transport'
import type { DocumentBody } from '../api/types'
import { isStaleError } from '../composables/conflict'
import {
  HOST_PROTOCOL_VERSION,
  assertScopeMatch,
  validateHostCommand,
  type HostAdapter,
  type HostCommandEnvelope,
  type HostCommandKind,
  type HostCommandReceipt,
  type HostSessionDescription,
  type ResourceOpenRequest,
  type ResourceOpenResult,
} from '@vaulter/host'

export interface HttpHostAdapterOptions {
  client: VaulterClient
  workspaceId: string
  epoch?: number
  locale?: string
  online?: boolean
}

function stableFingerprint(command: HostCommandEnvelope): string {
  return JSON.stringify({
    kind: command.kind,
    resourceId: command.resourceId,
    baseRevision: command.baseRevision,
    payload: command.payload ?? null,
  })
}

function extractHttpStatus(error: unknown): number | undefined {
  if (typeof error === 'object' && error !== null && 'status' in error) {
    const status = (error as { status: unknown }).status
    return typeof status === 'number' ? status : undefined
  }
  return undefined
}

function extractErrorCode(error: unknown): string {
  if (typeof error === 'object' && error !== null && 'code' in error) {
    const code = (error as { code: unknown }).code
    if (typeof code === 'string' && code.length > 0) {
      return code
    }
  }
  return 'http_error'
}

function extractTraceId(error: unknown): string | undefined {
  if (typeof error === 'object' && error !== null && 'traceId' in error) {
    const traceId = (error as { traceId: unknown }).traceId
    if (typeof traceId === 'string' && traceId.length > 0) {
      return traceId
    }
  }
  return undefined
}

/**
 * Create a HostAdapter backed by an existing VaulterClient.
 * Uses exact strong ETags for If-Match and returns `conflict` on 409/412 instead of auto-retrying.
 */
export function createHttpHostAdapter(options: HttpHostAdapterOptions): HostAdapter {
  const { client, workspaceId } = options
  const epoch = options.epoch ?? 1
  const receipts = new Map<string, { fingerprint: string; receipt: HostCommandReceipt }>()

  return {
    session: {
      async describe(requestedWorkspaceId: string): Promise<HostSessionDescription> {
        if (!assertScopeMatch(workspaceId, requestedWorkspaceId)) {
          throw new Error('workspace_mismatch')
        }
        return {
          workspaceId,
          epoch,
          capabilities: {
            documents: true,
            drafts: false,
            events: false,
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
        if (!assertScopeMatch(workspaceId, request.workspaceId)) {
          throw new Error('workspace_mismatch')
        }
        const loaded = await client.documents.content(request.resourceId)
        const revision = loaded.etag ?? ''
        const isHistory = request.revision !== undefined && request.revision !== revision
        return {
          workspaceId,
          resourceId: request.resourceId,
          kind: 'document',
          revision: isHistory ? request.revision! : revision,
          etag: loaded.etag ?? undefined,
          writeMode: isHistory ? 'readonly' : 'snapshot',
          abilities: isHistory ? ['read'] : ['read', 'write'],
          handle: `http_${request.resourceId}`,
          length: JSON.stringify(loaded.content ?? null).length,
          content: loaded.content,
        }
      },
    },

    commands: {
      async execute<K extends HostCommandKind>(command: HostCommandEnvelope<K>): Promise<HostCommandReceipt> {
        const validation = validateHostCommand(command)
        if (!validation.valid) {
          return {
            v: HOST_PROTOCOL_VERSION,
            workspaceId: command.workspaceId,
            resourceId: command.resourceId,
            operationId: command.operationId,
            status: 'rejected',
            error: { code: validation.code ?? 'invalid_command', retryable: false },
          }
        }

        if (!assertScopeMatch(workspaceId, command.workspaceId)) {
          return {
            v: HOST_PROTOCOL_VERSION,
            workspaceId: command.workspaceId,
            resourceId: command.resourceId,
            operationId: command.operationId,
            status: 'rejected',
            error: { code: 'workspace_mismatch', retryable: false },
          }
        }

        const fingerprint = stableFingerprint(command)
        const existing = receipts.get(command.operationId)
        if (existing) {
          if (existing.fingerprint !== fingerprint) {
            return {
              v: HOST_PROTOCOL_VERSION,
              workspaceId: command.workspaceId,
              resourceId: command.resourceId,
              operationId: command.operationId,
              status: 'rejected',
              error: { code: 'idempotency_payload_mismatch', retryable: false },
            }
          }
          return existing.receipt
        }

        if (command.kind !== 'document.replaceSnapshot') {
          return {
            v: HOST_PROTOCOL_VERSION,
            workspaceId: command.workspaceId,
            resourceId: command.resourceId,
            operationId: command.operationId,
            status: 'rejected',
            error: { code: 'unsupported_command', retryable: false },
          }
        }

        const etag = command.baseRevision
        if (etag === null || !isStrongEtag(etag)) {
          return {
            v: HOST_PROTOCOL_VERSION,
            workspaceId: command.workspaceId,
            resourceId: command.resourceId,
            operationId: command.operationId,
            status: 'rejected',
            error: { code: 'strong_etag_required', retryable: false },
          }
        }

        try {
          const saved = await client.documents.update(
            command.resourceId,
            command.payload.content as DocumentBody,
            { etag },
          )
          const receipt: HostCommandReceipt = {
            v: HOST_PROTOCOL_VERSION,
            workspaceId: command.workspaceId,
            resourceId: command.resourceId,
            operationId: command.operationId,
            status: 'committed',
            revision: saved.etag ?? etag,
            etag: saved.etag ?? etag,
            durability: 'local',
            domain: 'snapshot',
            content: saved.content,
          }
          receipts.set(command.operationId, { fingerprint, receipt })
          return receipt
        } catch (error) {
          const status = extractHttpStatus(error)
          if (isStaleError(error) || status === 409 || status === 412) {
            const conflictReceipt: HostCommandReceipt = {
              v: HOST_PROTOCOL_VERSION,
              workspaceId: command.workspaceId,
              resourceId: command.resourceId,
              operationId: command.operationId,
              status: 'conflict',
              domain: 'snapshot',
              error: {
                code: 'stale_write',
                retryable: false,
                traceId: extractTraceId(error),
              },
            }
            receipts.set(command.operationId, { fingerprint, receipt: conflictReceipt })
            return conflictReceipt
          }

          return {
            v: HOST_PROTOCOL_VERSION,
            workspaceId: command.workspaceId,
            resourceId: command.resourceId,
            operationId: command.operationId,
            status: 'rejected',
            error: {
              code: extractErrorCode(error),
              retryable: status === 429 || status === 503,
              traceId: extractTraceId(error),
            },
          }
        }
      },

      async status(requestedWorkspaceId: string, operationId: string): Promise<HostCommandReceipt> {
        if (!assertScopeMatch(workspaceId, requestedWorkspaceId)) {
          return {
            v: HOST_PROTOCOL_VERSION,
            workspaceId: requestedWorkspaceId,
            resourceId: '',
            operationId,
            status: 'rejected',
            error: { code: 'workspace_mismatch', retryable: false },
          }
        }
        const existing = receipts.get(operationId)
        if (!existing) {
          return {
            v: HOST_PROTOCOL_VERSION,
            workspaceId: requestedWorkspaceId,
            resourceId: '',
            operationId,
            status: 'unknown',
          }
        }
        return existing.receipt
      },
    },
  }
}
