#!/usr/bin/env node
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const here = dirname(fileURLToPath(import.meta.url))
const args = process.argv.slice(2)
const profileIndex = args.indexOf('--profile')
const profile = profileIndex >= 0 ? args[profileIndex + 1] : 'minimal'

if (profile !== 'minimal') {
  console.error(`Unsupported profile: ${profile}`)
  process.exit(2)
}

const fixtures = JSON.parse(readFileSync(join(here, 'consumer', 'fixtures.json'), 'utf8'))

async function executeFake(commands, capabilities) {
  const events = []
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
}

async function executeHttp(commands, capabilities) {
  const events = []
  const sideEffects = { reads: 0, writes: 0, deletes: 0 }
  const allowed = new Set(capabilities)
  const calls = []
  const fakeFetch = async (url, init) => {
    calls.push({ url, method: init?.method ?? 'GET' })
    return { ok: true, status: 200 }
  }

  for (const cmd of commands) {
    if (cmd.type === 'document.load') {
      const res = await fakeFetch(`https://consumer.invalid/api/vaulter/v1/documents/${cmd.nodeId}/content`, { method: 'GET' })
      if (!res.ok) throw new Error(`GET failed: ${res.status}`)
      sideEffects.reads += 1
      events.push('document.loaded')
    } else if (cmd.type === 'viewer.mount') {
      events.push('viewer.mounted')
    } else if (cmd.type === 'document.update') {
      if (!allowed.has('documents.write')) {
        events.push('command.denied')
        continue
      }
      const res = await fakeFetch(`https://consumer.invalid/api/vaulter/v1/documents/${cmd.nodeId}/content`, { method: 'PUT' })
      if (!res.ok) throw new Error(`PUT failed: ${res.status}`)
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
    calls,
  }
}

function normalize(result) {
  return {
    events: result.events,
    sideEffects: result.sideEffects,
  }
}

const summary = []
for (const vector of fixtures.vectors) {
  const [fakeResult, httpResult] = await Promise.all([
    executeFake(vector.commands, vector.capabilities),
    executeHttp(vector.commands, vector.capabilities),
  ])

  const normFake = normalize(fakeResult)
  const normHttp = normalize(httpResult)
  assert.deepEqual(normFake, normHttp, `Parity mismatch in vector ${vector.id}`)
  assert.deepEqual(normFake.events, vector.expectedEvents, `Events mismatch in vector ${vector.id}`)
  assert.deepEqual(normFake.sideEffects, vector.expectedSideEffects, `Side effects mismatch in vector ${vector.id}`)
  summary.push({ id: vector.id, events: normFake.events, sideEffects: normFake.sideEffects })
}

console.log(JSON.stringify({ ok: true, profile, vectors: summary.length, summary }, null, 2))
