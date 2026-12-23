import { validateModuleManifest, type ModuleManifest } from './manifest'

export type ComposeErrorCode =
  | 'invalid_manifest'
  | 'duplicate_module'
  | 'unsupported_major'
  | 'duplicate_handler'
  | 'missing_dependency'
  | 'dependency_cycle'
  | 'missing_loader'

export class ComposeError extends Error {
  readonly code: ComposeErrorCode
  readonly moduleId?: string
  readonly handler?: string
  readonly path?: string[]

  constructor(
    code: ComposeErrorCode,
    message: string,
    details: { moduleId?: string; handler?: string; path?: string[] } = {},
  ) {
    super(message)
    this.name = 'ComposeError'
    this.code = code
    this.moduleId = details.moduleId
    this.handler = details.handler
    this.path = details.path
  }
}

export type ModuleLoader<T = unknown> = () => Promise<T>

export interface ResolvedModuleGraph {
  order: string[]
  manifestsById: Map<string, ModuleManifest>
  handlers: Map<string, string>
}

export function resolveModuleGraph(
  manifests: readonly ModuleManifest[],
  supportedMajor: number,
): ResolvedModuleGraph {
  const manifestsById = new Map<string, ModuleManifest>()
  const handlers = new Map<string, string>()

  for (const manifest of manifests) {
    const validation = validateModuleManifest(manifest)
    if (!validation.valid) {
      const first = validation.errors[0]
      throw new ComposeError(
        'invalid_manifest',
        `Invalid manifest${manifest?.id ? ` for "${manifest.id}"` : ''}: ${first?.message ?? 'unknown error'}`,
        { moduleId: manifest?.id },
      )
    }
    if (manifestsById.has(manifest.id)) {
      throw new ComposeError('duplicate_module', `Duplicate module id "${manifest.id}"`, {
        moduleId: manifest.id,
      })
    }
    if (manifest.hostProtocolMajor !== supportedMajor) {
      throw new ComposeError(
        'unsupported_major',
        `Module "${manifest.id}" requires hostProtocolMajor ${manifest.hostProtocolMajor}, supported is ${supportedMajor}`,
        { moduleId: manifest.id },
      )
    }
    for (const handler of manifest.handlers) {
      const owner = handlers.get(handler)
      if (owner) {
        throw new ComposeError(
          'duplicate_handler',
          `Handler "${handler}" is already registered by "${owner}", cannot override with "${manifest.id}"`,
          { moduleId: manifest.id, handler },
        )
      }
      handlers.set(handler, manifest.id)
    }
    manifestsById.set(manifest.id, manifest)
  }

  for (const manifest of manifests) {
    for (const dep of manifest.dependencies) {
      if (!dep.optional && !manifestsById.has(dep.id)) {
        throw new ComposeError(
          'missing_dependency',
          `Module "${manifest.id}" requires missing dependency "${dep.id}"`,
          { moduleId: manifest.id, path: [manifest.id, dep.id] },
        )
      }
    }
  }

  // Topological sort with DFS cycle path detection
  const state = new Map<string, 'visiting' | 'visited'>()
  const stack: string[] = []
  const order: string[] = []

  const visit = (id: string): void => {
    const current = state.get(id)
    if (current === 'visited') {
      return
    }
    if (current === 'visiting') {
      const cycleStart = stack.indexOf(id)
      const cyclePath = [...stack.slice(cycleStart), id]
      throw new ComposeError(
        'dependency_cycle',
        `Dependency cycle detected: ${cyclePath.join(' -> ')}`,
        { moduleId: id, path: cyclePath },
      )
    }
    state.set(id, 'visiting')
    stack.push(id)

    const manifest = manifestsById.get(id)!
    for (const dep of manifest.dependencies) {
      if (!manifestsById.has(dep.id)) {
        // Absent optional dependency: skip without importing.
        continue
      }
      visit(dep.id)
    }

    stack.pop()
    state.set(id, 'visited')
    order.push(id)
  }

  for (const manifest of manifests) {
    visit(manifest.id)
  }

  return { order, manifestsById, handlers }
}

export interface ComposeHostModulesOptions<T = unknown> {
  manifests: readonly ModuleManifest[]
  loaders: Readonly<Record<string, ModuleLoader<T>>>
  supportedMajor: number
  enabledModules?: readonly string[]
}

export interface ComposedHostModules<T = unknown> {
  order: readonly string[]
  handlers: ReadonlyMap<string, string>
  hasModule(id: string): boolean
  isEnabled(id: string): boolean
  load(id: string): Promise<T | undefined>
  loadAllEnabled(): Promise<Map<string, T>>
}

export function composeHostModules<T = unknown>(
  options: ComposeHostModulesOptions<T>,
): ComposedHostModules<T> {
  const graph = resolveModuleGraph(options.manifests, options.supportedMajor)
  const enabledSet = options.enabledModules
    ? new Set(options.enabledModules)
    : new Set(graph.order)

  const loaded = new Map<string, T>()

  const isEnabled = (id: string): boolean => graph.manifestsById.has(id) && enabledSet.has(id)

  const load = async (id: string): Promise<T | undefined> => {
    if (!isEnabled(id)) {
      return undefined
    }
    if (loaded.has(id)) {
      return loaded.get(id)
    }
    const loader = options.loaders[id]
    if (!loader) {
      throw new ComposeError('missing_loader', `No loader supplied by host for module "${id}"`, {
        moduleId: id,
      })
    }
    const mod = await loader()
    loaded.set(id, mod)
    return mod
  }

  const loadAllEnabled = async (): Promise<Map<string, T>> => {
    const result = new Map<string, T>()
    for (const id of graph.order) {
      if (!isEnabled(id)) {
        continue
      }
      const mod = await load(id)
      if (mod !== undefined) {
        result.set(id, mod)
      }
    }
    return result
  }

  return {
    order: graph.order,
    handlers: graph.handlers,
    hasModule: (id: string) => graph.manifestsById.has(id),
    isEnabled,
    load,
    loadAllEnabled,
  }
}

export function computeEffectiveCapabilities(
  sessionCapabilities: readonly string[],
  resourceAbilities: readonly string[],
  moduleCapabilities?: readonly string[],
): string[] {
  const sessionSet = new Set(sessionCapabilities)
  const resourceSet = new Set(resourceAbilities)
  const moduleSet = moduleCapabilities ? new Set(moduleCapabilities) : null

  const effective: string[] = []
  for (const ability of resourceSet) {
    if (!sessionSet.has(ability)) {
      continue
    }
    if (moduleSet && !moduleSet.has(ability)) {
      continue
    }
    effective.push(ability)
  }
  return effective.sort()
}

export interface ContextDisposable {
  dispose(): void | Promise<void>
}

export interface HostContextGuard {
  readonly instanceId: string
  readonly epoch: number
  register(disposable: ContextDisposable): () => void
  isCurrent(instanceId: string, epoch: number): boolean
  switchContext(nextEpoch: number): Promise<void>
  dispose(): Promise<void>
}

export function createContextGuard(instanceId: string, initialEpoch = 1): HostContextGuard {
  let currentEpoch = initialEpoch
  const disposables = new Set<ContextDisposable>()

  const disposeAll = async (): Promise<void> => {
    const snapshot = [...disposables]
    disposables.clear()
    for (const item of snapshot) {
      await item.dispose()
    }
  }

  return {
    get instanceId(): string {
      return instanceId
    },
    get epoch(): number {
      return currentEpoch
    },
    register(disposable: ContextDisposable): () => void {
      disposables.add(disposable)
      return () => {
        disposables.delete(disposable)
      }
    },
    isCurrent(candidateInstanceId: string, candidateEpoch: number): boolean {
      return candidateInstanceId === instanceId && candidateEpoch === currentEpoch
    },
    async switchContext(nextEpoch: number): Promise<void> {
      await disposeAll()
      currentEpoch = nextEpoch
    },
    async dispose(): Promise<void> {
      await disposeAll()
    },
  }
}
