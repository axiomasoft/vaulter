import { describe, expect, it, vi } from 'vitest'
import {
  buildReusableHints,
  useConflictResolution,
  type ConflictCommitRequest,
  type ConflictCommitResult,
  type ConflictResolutionPorts,
  type MergePlanSnapshot,
} from '../src/composables/useConflictResolution'

function makePlan(overrides: Partial<MergePlanSnapshot> = {}): MergePlanSnapshot {
  return {
    planId: 'mp-1',
    planDigest: 'digest-1',
    expectedRemote: 'r12',
    baseRevision: 'r10',
    localRevision: 'l11',
    profile: 'rich-text@2',
    conflicts: [
      {
        id: 'c1',
        location: 'block:term',
        reason: 'overlap',
        choices: ['local', 'remote', 'manual'],
        label: 'Срок',
        baseValue: '30 дней',
        localValue: '45 дней',
        remoteValue: '60 дней',
      },
      {
        id: 'c2',
        location: 'block:price',
        reason: 'overlap',
        choices: ['local', 'remote'],
        label: 'Цена',
        baseValue: '100 000',
        localValue: '150 000',
        remoteValue: '120 000',
      },
    ],
    losses: [],
    ...overrides,
  }
}

function makePorts(overrides: Partial<ConflictResolutionPorts> = {}): ConflictResolutionPorts {
  return {
    commitPlan: vi.fn(async () => ({ status: 'committed', resultRevision: 'r13' } satisfies ConflictCommitResult)),
    checkOperation: vi.fn(async () => ({ status: 'committed', resultRevision: 'r13' } satisfies ConflictCommitResult)),
    deferPlan: vi.fn(async () => undefined),
    saveCopy: vi.fn(async () => undefined),
    ...overrides,
  }
}

describe('useConflictResolution (MG09)', () => {
  it('blocks apply until every conflict is resolved and no losses remain', () => {
    const resolver = useConflictResolution({
      plan: makePlan({ losses: ['formatting_dropped'] }),
      ports: makePorts(),
    })

    expect(resolver.unresolvedCount.value).toBe(2)
    expect(resolver.canApply.value).toBe(false)

    resolver.selectChoice('c1', 'manual', '50 дней')
    expect(resolver.unresolvedCount.value).toBe(1)
    expect(resolver.canApply.value).toBe(false)

    resolver.selectChoice('c2', 'local')
    expect(resolver.unresolvedCount.value).toBe(0)
    // Still blocked because of losses.
    expect(resolver.canApply.value).toBe(false)
  })

  it('prevents duplicate commit on double click and keeps one operationId', async () => {
    let resolveCommit!: (value: ConflictCommitResult) => void
    const commitPlan = vi.fn(
      (_input: ConflictCommitRequest) =>
        new Promise<ConflictCommitResult>((resolve) => {
          resolveCommit = resolve
        }),
    )
    const resolver = useConflictResolution({
      plan: makePlan({ conflicts: [makePlan().conflicts[0]!] }),
      ports: makePorts({ commitPlan }),
    })

    resolver.selectChoice('c1', 'manual', '50 дней')
    const first = resolver.submit()
    const second = resolver.submit()

    expect(commitPlan).toHaveBeenCalledTimes(1)
    const firstOpId = commitPlan.mock.calls[0]![0].operationId
    expect(firstOpId).toBeTruthy()

    resolveCommit({ status: 'committed', resultRevision: 'r13' })
    await Promise.all([first, second])

    expect(resolver.status.value).toBe('committed')
    expect(resolver.resultRevision.value).toBe('r13')
  })

  it('handles 412 stale_remote and only reuses hints when B, L, R match identically', async () => {
    const prevPlan = makePlan()
    const nextPlan = makePlan({
      planId: 'mp-2',
      planDigest: 'digest-2',
      expectedRemote: 'r14',
      conflicts: [
        { ...prevPlan.conflicts[0]!, remoteValue: '90 дней' }, // R changed -> no hint
        { ...prevPlan.conflicts[1]! }, // B, L, R unchanged -> hint reused
      ],
    })

    const hints = buildReusableHints(
      prevPlan,
      [
        { id: 'c1', choice: 'manual', text: '50 дней' },
        { id: 'c2', choice: 'local' },
      ],
      nextPlan,
    )
    expect(hints.c1).toBeUndefined()
    expect(hints.c2).toEqual({ id: 'c2', choice: 'local' })

    const resolver = useConflictResolution({
      plan: prevPlan,
      ports: makePorts({
        commitPlan: vi.fn(async () => ({
          status: 'stale' as const,
          nextPlan,
          message: 'Remote changed',
        })),
      }),
    })
    resolver.selectChoice('c1', 'manual', '50 дней')
    resolver.selectChoice('c2', 'local')
    await resolver.submit()

    expect(resolver.status.value).toBe('stale')
    expect(resolver.hints.value.c1).toBeUndefined()
    expect(resolver.hints.value.c2).toEqual({ id: 'c2', choice: 'local' })
    // User must re-confirm after stale_remote.
    expect(resolver.canApply.value).toBe(false)
  })

  it('reconciles lost response via checkPendingStatus without a second commit', async () => {
    const commitPlan = vi.fn(async () => {
      throw new Error('network lost')
    })
    const checkOperation = vi.fn(async () => ({
      status: 'committed' as const,
      resultRevision: 'r15',
    }))
    const resolver = useConflictResolution({
      plan: makePlan({ conflicts: [makePlan().conflicts[0]!] }),
      ports: makePorts({ commitPlan, checkOperation }),
    })

    resolver.selectChoice('c1', 'local')
    await resolver.submit()
    expect(resolver.status.value).toBe('checking')

    resolver.markNewerLocalEdit()
    await resolver.checkPendingStatus()

    expect(commitPlan).toHaveBeenCalledTimes(1)
    expect(checkOperation).toHaveBeenCalledTimes(1)
    expect(resolver.status.value).toBe('committed')
    expect(resolver.hasNewerLocalEdit.value).toBe(true)
  })

  it('clears both versions and resolutions on access revocation', async () => {
    const onRevoked = vi.fn()
    const resolver = useConflictResolution({
      plan: makePlan({ conflicts: [makePlan().conflicts[0]!] }),
      ports: makePorts({
        commitPlan: vi.fn(async () => ({ status: 'revoked' as const })),
      }),
      canExport: true,
      onRevoked,
    })

    resolver.selectChoice('c1', 'remote')
    await resolver.submit()

    expect(resolver.status.value).toBe('revoked')
    expect(resolver.snapshot.value).toBeNull()
    expect(resolver.conflicts.value).toHaveLength(0)
    expect(resolver.canExport.value).toBe(false)
    expect(onRevoked).toHaveBeenCalledTimes(1)
  })
})
