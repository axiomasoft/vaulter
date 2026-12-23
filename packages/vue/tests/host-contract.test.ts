import { describe, expect, it, vi } from 'vitest'
import vector from '../../../contracts/host/v1/vectors/document.json'
import {
  createMemoryHost,
  validateHostCommand,
  validateHostResult,
  type HostAdapter,
  type HostCommandEnvelope,
} from '@vaulter/host'
import { createHttpHostAdapter } from '../src/host/http'
import { VaulterApiError } from '../src/api/errors'
import type { VaulterClient } from '../src/api/client'
import type { DocumentBody, DocumentContent } from '../src/api/types'

function createMockHttpClient(initialEtag: string, initialContent: DocumentBody) {
  let currentEtag = initialEtag
  let currentContent = initialContent
  let updateCalls = 0
  let seq = 1

  const update = vi.fn(async (_id: string, content: DocumentBody, options: { etag: string }): Promise<DocumentContent> => {
    updateCalls += 1
    if (options.etag !== currentEtag) {
      throw new VaulterApiError({
        status: 412,
        code: 'document_state_mismatch',
        detail: 'ETag mismatch',
      })
    }
    seq += 1
    currentEtag = `"etag-${seq}"`
    currentContent = content
    return {
      content: currentContent,
      etag: currentEtag,
    } as DocumentContent
  })

  const content = vi.fn(async (): Promise<DocumentContent> => {
    return {
      content: currentContent,
      etag: currentEtag,
    } as DocumentContent
  })

  const client = {
    documents: {
      content,
      update,
    },
  } as unknown as VaulterClient

  return {
    client,
    writeAttempts: () => updateCalls,
  }
}

async function runVector(host: HostAdapter, writeAttempts: () => number) {
  const results = []
  for (const step of vector.steps) {
    const cmd = step.command as HostCommandEnvelope
    if (step.name !== 'wrong_workspace_rejected') {
      expect(validateHostCommand(cmd).valid).toBe(true)
    }
    const receipt = await host.commands.execute(cmd)
    expect(validateHostResult(receipt).valid).toBe(true)
    results.push({
      name: step.name,
      status: receipt.status,
      errorCode: receipt.error?.code,
      writeAttempts: writeAttempts(),
    })
  }
  return results
}

describe('host contract v1 vectors', () => {
  it('produces identical status, stale code, and write attempt counts on memory and HTTP adapters', async () => {
    const memory = createMemoryHost({
      workspaceId: vector.workspaceId,
      epoch: vector.epoch,
      documents: [
        {
          workspaceId: vector.workspaceId,
          resourceId: vector.resourceId,
          revision: vector.initial.revision,
          etag: vector.initial.etag,
          abilities: vector.initial.abilities,
          content: vector.initial.content,
        },
      ],
    })

    const mockHttp = createMockHttpClient(vector.initial.etag, vector.initial.content as DocumentBody)
    const httpHost = createHttpHostAdapter({
      client: mockHttp.client,
      workspaceId: vector.workspaceId,
      epoch: vector.epoch,
    })

    const memoryResults = await runVector(memory.host, memory.writeAttempts)
    const httpResults = await runVector(httpHost, mockHttp.writeAttempts)

    expect(memoryResults).toEqual(httpResults)
    for (let i = 0; i < vector.steps.length; i++) {
      const expected = vector.steps[i]!.expect
      expect(memoryResults[i]!.status).toBe(expected.status)
      expect(memoryResults[i]!.writeAttempts).toBe(expected.writeAttempts)
      if ('errorCode' in expected) {
        expect(memoryResults[i]!.errorCode).toBe(expected.errorCode)
      }
    }
  })

  it('rejects unknown command kind and mismatched payload under same operationId', async () => {
    const memory = createMemoryHost({ workspaceId: 'w_demo', epoch: 1 })
    const bad = {
      v: 1,
      workspaceId: 'w_demo',
      epoch: 1,
      resourceId: 'r_1',
      operationId: 'op_bad',
      baseRevision: '"etag-1"',
      kind: 'document.deleteEverything',
      payload: {},
    }
    expect(validateHostCommand(bad)).toEqual({ valid: false, code: 'unknown_command_kind' })

    const first = await memory.host.commands.execute({
      v: 1,
      workspaceId: 'w_demo',
      epoch: 1,
      resourceId: 'r_1',
      operationId: 'op_idem',
      baseRevision: null,
      kind: 'document.createSnapshot',
      payload: { content: { type: 'doc' } },
    })
    expect(first.status).toBe('committed')

    const second = await memory.host.commands.execute({
      v: 1,
      workspaceId: 'w_demo',
      epoch: 1,
      resourceId: 'r_1',
      operationId: 'op_idem',
      baseRevision: null,
      kind: 'document.createSnapshot',
      payload: { content: { type: 'different' } },
    })
    expect(second.status).toBe('rejected')
    expect(second.error?.code).toBe('idempotency_payload_mismatch')
  })
})
