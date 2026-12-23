export interface HostCommand {
  type: 'document.load' | 'viewer.mount' | 'document.update'
  nodeId?: string
  viewerKey?: string
  body?: Record<string, unknown>
  ifMatch?: string
}

export interface HostExecutionResult {
  transport: 'fake' | 'http'
  traceId: string
  timestamp: string
  capabilities: string[]
  events: string[]
  sideEffects: { reads: number; writes: number; deletes: number }
}

export interface HostAdapter {
  readonly transport: 'fake' | 'http'
  execute(commands: HostCommand[], capabilities: string[]): Promise<HostExecutionResult>
}

export function createFakeAdapter(): HostAdapter {
  return {
    transport: 'fake',
    async execute(commands, capabilities) {
      const events: string[] = []
      const sideEffects = { reads: 0, writes: 0, deletes: 0 }
      const allowed = new Set(capabilities)

      for (const cmd of commands) {
        if (cmd.type === 'document.load') {
          sideEffects.reads += 1
          events.push('document.loaded')
        } else if (cmd.type === 'viewer.mount') {
          events.push('viewer.mounted')
        } else if (cmd.type === 'document.update') {
          if (!allowed.has('documents.write')) {
            events.push('command.denied')
          } else {
            sideEffects.writes += 1
            events.push('document.saved')
          }
        }
      }

      return {
        transport: 'fake',
        traceId: `fake-${Date.now()}`,
        timestamp: new Date().toISOString(),
        capabilities: [...capabilities],
        events,
        sideEffects,
      }
    },
  }
}
