import { expect, it } from 'vitest'
import { createMemoryHost } from '../src/index'

const doc = {
  workspaceId: 'a', resourceId: 'r', abilities: ['read'], etag: '"1"', revision: '1', content: ['я'],
}
const command = {
  v: 1, kind: 'document.replaceSnapshot', workspaceId: 'a', resourceId: 'r', baseRevision: '1',
  operationId: 'op1', epoch: 1, payload: { content: ['edited'] },
} as const

it('isolates workspaces, stale epochs and read-only content', async () => {
  expect(() => createMemoryHost({ workspaceId: 'b', documents: [doc] })).toThrow('workspace_mismatch')
  const { host, writeAttempts } = createMemoryHost({ workspaceId: 'a', documents: [doc] })
  await expect(host.resources.open({ ...doc, revision: 'old' })).rejects.toThrow('revision_unavailable')
  const opened = await host.resources.open({ workspaceId: 'a', resourceId: 'r' })
  expect(opened.writeMode).toBe('readonly')
  expect(opened.length).toBe(6)
  const snapshot = opened.content as string[]
  snapshot[0] = 'mutated'
  expect((await host.resources.open(doc)).content).toEqual(['я'])
  expect((await host.commands.execute(command)).error?.code).toBe('access_revoked')
  expect((await host.commands.execute({ ...command, epoch: 2 })).error?.code).toBe('session.epoch_changed')
  expect(writeAttempts()).toBe(0)
})
