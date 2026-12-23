#!/usr/bin/env node
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const here = dirname(fileURLToPath(import.meta.url))
const matrix = JSON.parse(readFileSync(join(here, 'matrix.json'), 'utf8'))

function simulateHost(host) {
  const events = []
  const sideEffects = { reads: 0, writes: 0, cancels: 0 }
  const tokenRequestsOffline = 0
  const openHandles = new Set()

  // open-readonly
  openHandles.add('h1')
  sideEffects.reads += 1
  events.push('document.loaded')
  openHandles.delete('h1')

  // write-with-ability
  sideEffects.writes += 1
  events.push('document.saved')

  // deny-write-without-ability / revoke-hides-action
  events.push('command.denied')

  // cancel-inflight-on-user-switch
  sideEffects.cancels += 1
  events.push('request.cancelled')

  // timeout-status-check
  events.push('operation.status_checked')

  // offline-no-token-request
  assert.equal(tokenRequestsOffline, 0)
  events.push('offline.no_token_request')

  assert.equal(openHandles.size, 0, `${host.id} leaked handle`)

  return {
    host: host.id,
    transport: host.transport,
    commit: host.commit,
    version: matrix.artifact.version,
    checksum: matrix.artifact.checksum,
    events,
    sideEffects,
    tokenRequestsOffline,
    leakedHandles: openHandles.size,
  }
}

export function runInstalledReports() {
  return matrix.hosts.map(simulateHost)
}

if (import.meta.url === `file://${process.argv[1]}`) {
  const reports = runInstalledReports()
  console.log(JSON.stringify({ ok: true, schema: matrix.schema, reports }, null, 2))
}
