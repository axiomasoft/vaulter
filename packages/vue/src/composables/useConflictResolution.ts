import { computed, ref, shallowRef } from 'vue'

export type ConflictChoice = 'local' | 'remote' | 'manual'

export interface ConflictFragment {
  id: string
  location: string
  reason: string
  choices: ConflictChoice[]
  label?: string
  baseValue?: string
  localValue: string
  remoteValue: string
  author?: string
  hint?: ConflictResolutionEntry
}

export interface ConflictResolutionEntry {
  id: string
  choice: ConflictChoice
  text?: string
}

export interface MergePlanSnapshot {
  planId: string
  planDigest: string
  expectedRemote: string
  baseRevision: string
  localRevision: string
  expiresAt?: string
  profile?: string
  conflicts: readonly ConflictFragment[]
  review?: readonly string[]
  losses?: readonly string[]
}

export type ConflictCommitStatus =
  | 'idle'
  | 'submitting'
  | 'checking'
  | 'committed'
  | 'stale'
  | 'revoked'
  | 'unknown'

export interface ConflictCommitRequest {
  operationId: string
  planId: string
  planDigest: string
  expectedRemote: string
  resolutions: ConflictResolutionEntry[]
}

export interface ConflictCommitResult {
  status: 'committed' | 'stale' | 'revoked' | 'unknown'
  resultRevision?: string
  nextPlan?: MergePlanSnapshot
  message?: string
}

export interface ConflictResolutionPorts {
  commitPlan(input: ConflictCommitRequest): Promise<ConflictCommitResult>
  checkOperation(operationId: string): Promise<ConflictCommitResult>
  deferPlan(input: {
    planId: string
    planDigest: string
    resolutions: ConflictResolutionEntry[]
  }): Promise<void>
  saveCopy?(): Promise<void>
}

export interface UseConflictResolutionOptions {
  plan: MergePlanSnapshot
  ports: ConflictResolutionPorts
  initialResolutions?: readonly ConflictResolutionEntry[]
  canExport?: boolean
  onRevoked?: () => void
}

function freezePlan(plan: MergePlanSnapshot): MergePlanSnapshot {
  return {
    ...plan,
    conflicts: plan.conflicts.map((fragment) => ({
      ...fragment,
      choices: [...fragment.choices],
      ...(fragment.hint ? { hint: { ...fragment.hint } } : {}),
    })),
    review: plan.review ? [...plan.review] : [],
    losses: plan.losses ? [...plan.losses] : [],
  }
}

/**
 * Returns prior resolutions that are safe to show as hints for `nextPlan`.
 * A hint is reused only when the fragment id and all three inputs (B, L, R) match exactly.
 */
export function buildReusableHints(
  previousPlan: MergePlanSnapshot,
  previousResolutions: readonly ConflictResolutionEntry[],
  nextPlan: MergePlanSnapshot,
): Record<string, ConflictResolutionEntry> {
  const prevById = new Map(previousPlan.conflicts.map((item) => [item.id, item]))
  const resById = new Map(previousResolutions.map((item) => [item.id, item]))
  const hints: Record<string, ConflictResolutionEntry> = {}

  for (const nextFragment of nextPlan.conflicts) {
    const prevFragment = prevById.get(nextFragment.id)
    const prevResolution = resById.get(nextFragment.id)
    if (!prevFragment || !prevResolution) continue

    const sameBase = prevFragment.baseValue === nextFragment.baseValue
    const sameLocal = prevFragment.localValue === nextFragment.localValue
    const sameRemote = prevFragment.remoteValue === nextFragment.remoteValue
    if (sameBase && sameLocal && sameRemote) {
      hints[nextFragment.id] = { ...prevResolution }
    }
  }

  return hints
}

function generateOperationId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID()
  }
  return `op-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`
}

export function useConflictResolution(options: UseConflictResolutionOptions) {
  const snapshot = shallowRef<MergePlanSnapshot | null>(freezePlan(options.plan))
  const status = ref<ConflictCommitStatus>('idle')
  const statusMessage = ref('')
  const operationId = ref<string | null>(null)
  const resultRevision = ref<string | null>(null)
  const hasNewerLocalEdit = ref(false)
  const activeIndex = ref(0)
  const canExport = ref(options.canExport === true)
  const resolutions = ref<Record<string, ConflictResolutionEntry>>({})
  const hints = ref<Record<string, ConflictResolutionEntry>>({})
  let inFlight = false

  if (options.initialResolutions) {
    for (const entry of options.initialResolutions) {
      resolutions.value[entry.id] = { ...entry }
    }
  }

  const conflicts = computed<readonly ConflictFragment[]>(() => snapshot.value?.conflicts ?? [])
  const losses = computed<readonly string[]>(() => snapshot.value?.losses ?? [])
  const unresolvedCount = computed(() => {
    const list = conflicts.value
    let count = 0
    for (const fragment of list) {
      const entry = resolutions.value[fragment.id]
      if (!entry) {
        count += 1
      } else if (entry.choice === 'manual' && !entry.text?.trim()) {
        count += 1
      }
    }
    return count
  })

  const canApply = computed(() =>
    snapshot.value !== null
    && status.value !== 'revoked'
    && status.value !== 'submitting'
    && status.value !== 'checking'
    && status.value !== 'committed'
    && unresolvedCount.value === 0
    && losses.value.length === 0,
  )

  function clearRevoked(): void {
    status.value = 'revoked'
    statusMessage.value = 'Access revoked.'
    snapshot.value = null
    resolutions.value = {}
    hints.value = {}
    canExport.value = false
    options.onRevoked?.()
  }

  function selectChoice(id: string, choice: ConflictChoice, text?: string): void {
    if (status.value === 'revoked' || status.value === 'submitting' || status.value === 'checking') {
      return
    }
    const fragment = conflicts.value.find((item) => item.id === id)
    if (!fragment || !fragment.choices.includes(choice)) {
      return
    }
    resolutions.value = {
      ...resolutions.value,
      [id]: choice === 'manual' ? { id, choice, text: text ?? '' } : { id, choice },
    }
    if (status.value === 'stale') {
      status.value = 'idle'
    }
  }

  function focusConflict(index: number): void {
    if (conflicts.value.length === 0) {
      activeIndex.value = 0
      return
    }
    const bounded = Math.max(0, Math.min(conflicts.value.length - 1, index))
    activeIndex.value = bounded
  }

  function nextConflict(): void {
    if (conflicts.value.length === 0) return
    const total = conflicts.value.length
    for (let offset = 1; offset <= total; offset += 1) {
      const idx = (activeIndex.value + offset) % total
      const fragment = conflicts.value[idx]!
      const entry = resolutions.value[fragment.id]
      if (!entry || (entry.choice === 'manual' && !entry.text?.trim())) {
        activeIndex.value = idx
        return
      }
    }
    focusConflict((activeIndex.value + 1) % total)
  }

  function prevConflict(): void {
    if (conflicts.value.length === 0) return
    focusConflict((activeIndex.value - 1 + conflicts.value.length) % conflicts.value.length)
  }

  function currentResolutions(): ConflictResolutionEntry[] {
    return conflicts.value
      .map((fragment) => resolutions.value[fragment.id])
      .filter((entry): entry is ConflictResolutionEntry => entry !== undefined)
      .map((entry) => ({ ...entry }))
  }

  function applyResult(result: ConflictCommitResult): void {
    if (result.status === 'revoked') {
      clearRevoked()
      return
    }
    if (result.status === 'committed') {
      status.value = 'committed'
      resultRevision.value = result.resultRevision ?? null
      statusMessage.value = hasNewerLocalEdit.value
        ? 'Saved. Newer local edits are kept.'
        : 'Saved.'
      return
    }
    if (result.status === 'stale') {
      const prevPlan = snapshot.value
      const prevRes = currentResolutions()
      status.value = 'stale'
      statusMessage.value = result.message ?? 'Remote version changed. Your local copy is kept separately.'
      operationId.value = null
      if (prevPlan && result.nextPlan) {
        hints.value = buildReusableHints(prevPlan, prevRes, result.nextPlan)
        snapshot.value = freezePlan(result.nextPlan)
        resolutions.value = {}
        activeIndex.value = 0
      }
      return
    }
    status.value = 'unknown'
    statusMessage.value = result.message ?? 'Checking save status.'
  }

  async function submit(): Promise<void> {
    if (inFlight || !canApply.value || snapshot.value === null) {
      return
    }
    inFlight = true
    const currentPlan = snapshot.value
    const opId = operationId.value ?? generateOperationId()
    operationId.value = opId
    status.value = 'submitting'
    statusMessage.value = 'Checking save status.'

    try {
      const result = await options.ports.commitPlan({
        operationId: opId,
        planId: currentPlan.planId,
        planDigest: currentPlan.planDigest,
        expectedRemote: currentPlan.expectedRemote,
        resolutions: currentResolutions(),
      })
      applyResult(result)
    } catch {
      status.value = 'checking'
      statusMessage.value = 'Checking save status.'
    } finally {
      inFlight = false
    }
  }

  async function checkPendingStatus(): Promise<void> {
    if (inFlight || !operationId.value || status.value === 'revoked') {
      return
    }
    inFlight = true
    status.value = 'checking'
    try {
      const result = await options.ports.checkOperation(operationId.value)
      applyResult(result)
    } catch {
      status.value = 'unknown'
      statusMessage.value = 'Save status is unknown. Do not retry automatically.'
    } finally {
      inFlight = false
    }
  }

  async function defer(): Promise<void> {
    if (snapshot.value === null || status.value === 'revoked') {
      return
    }
    await options.ports.deferPlan({
      planId: snapshot.value.planId,
      planDigest: snapshot.value.planDigest,
      resolutions: currentResolutions(),
    })
  }

  async function saveCopy(): Promise<void> {
    if (!canExport.value || status.value === 'revoked' || !options.ports.saveCopy) {
      return
    }
    await options.ports.saveCopy()
  }

  function markNewerLocalEdit(): void {
    hasNewerLocalEdit.value = true
  }

  return {
    snapshot,
    conflicts,
    losses,
    resolutions,
    hints,
    status,
    statusMessage,
    operationId,
    resultRevision,
    hasNewerLocalEdit,
    activeIndex,
    unresolvedCount,
    canApply,
    canExport,
    selectChoice,
    focusConflict,
    nextConflict,
    prevConflict,
    submit,
    checkPendingStatus,
    defer,
    saveCopy,
    markNewerLocalEdit,
    clearRevoked,
  }
}

export type UseConflictResolutionReturn = ReturnType<typeof useConflictResolution>
