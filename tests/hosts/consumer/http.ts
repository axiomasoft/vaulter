import type { HostAdapter, HostCommand, HostExecutionResult } from './fake'

export interface HttpAdapterOptions {
  baseUrl: string
  fetchImpl: typeof fetch
}

export function createHttpAdapter(options: HttpAdapterOptions): HostAdapter {
  return {
    transport: 'http',
    async execute(commands: HostCommand[], capabilities: string[]): Promise<HostExecutionResult> {
      const events: string[] = []
      const sideEffects = { reads: 0, writes: 0, deletes: 0 }
      const allowed = new Set(capabilities)

      for (const cmd of commands) {
        if (cmd.type === 'document.load') {
          const res = await options.fetchImpl(`${options.baseUrl}/documents/${cmd.nodeId}/content`, {
            method: 'GET',
          })
          if (!res.ok) throw new Error(`HTTP GET failed: ${res.status}`)
          sideEffects.reads += 1
          events.push('document.loaded')
        } else if (cmd.type === 'viewer.mount') {
          events.push('viewer.mounted')
        } else if (cmd.type === 'document.update') {
          if (!allowed.has('documents.write')) {
            events.push('command.denied')
            continue
          }
          const res = await options.fetchImpl(`${options.baseUrl}/documents/${cmd.nodeId}/content`, {
            method: 'PUT',
            headers: {
              'content-type': 'application/json',
              ...(cmd.ifMatch ? { 'if-match': cmd.ifMatch } : {}),
            },
            body: JSON.stringify({ content: cmd.body ?? {} }),
          })
          if (!res.ok) throw new Error(`HTTP PUT failed: ${res.status}`)
          sideEffects.writes += 1
          events.push('document.saved')
        }
      }

      return {
        transport: 'http',
        traceId: `http-${Date.now()}`,
        timestamp: new Date().toISOString(),
        capabilities: [...capabilities],
        events,
        sideEffects,
      }
    },
  }
}
