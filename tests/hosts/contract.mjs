#!/usr/bin/env node
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

import { runInstalledReports } from './installed.mjs'

const here = dirname(fileURLToPath(import.meta.url))
const args = process.argv.slice(2)
const profileIndex = args.indexOf('--profile')
const profile = profileIndex >= 0 ? args[profileIndex + 1] : 'minimal'

if (profile !== 'minimal' && profile !== 'all-hosts') {
  console.error(`Unsupported profile: ${profile}`)
  process.exit(2)
}

if (profile === 'all-hosts') {
  const matrix = JSON.parse(readFileSync(join(here, 'matrix.json'), 'utf8'))
  const consumers = JSON.parse(readFileSync(join(here, '..', '..', 'release', 'office-next', 'host-consumers.json'), 'utf8'))
  const reports = runInstalledReports()
  const byHost = new Map(reports.map((report) => [report.host, report]))

  for (const host of matrix.hosts) {
    if (!host.required) continue
    const report = byHost.get(host.id)
    assert.ok(report, `Missing required host report: ${host.id}`)
    assert.equal(report.commit, host.commit, `Commit mismatch for host ${host.id}`)
    assert.equal(report.version, consumers.version, `Version mismatch for host ${host.id}`)
    assert.equal(report.checksum, consumers.checksum, `Checksum mismatch for host ${host.id}`)
    assert.equal(report.leakedHandles, 0, `Handle leak for host ${host.id}`)
    assert.equal(report.tokenRequestsOffline, 0, `Offline token request for host ${host.id}`)
  }

  const baseline = reports[0]
  for (const report of reports.slice(1)) {
    assert.deepEqual(report.events, baseline.events, `Events parity mismatch: ${report.host} vs ${baseline.host}`)
    assert.deepEqual(report.sideEffects, baseline.sideEffects, `Side effects mismatch: ${report.host} vs ${baseline.host}`)
  }

  console.log(JSON.stringify({
    ok: true,
    profile,
    version: consumers.version,
    checksum: consumers.checksum,
    hosts: reports.map((r) => ({ host: r.host, commit: r.commit, transport: r.transport })),
    events: baseline.events,
    sideEffects: baseline.sideEffects,
  }, null, 2))
  process.exit(0)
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
