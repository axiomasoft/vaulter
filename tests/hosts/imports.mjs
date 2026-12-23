#!/usr/bin/env node
import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const here = dirname(fileURLToPath(import.meta.url))
const root = resolve(here, '..', '..')

const forbidden = ['flexcrm', 'ai', 'collaboration', 'tauri', '@tauri-apps']
const forbiddenGlobals = /\b(window\.|localStorage\.|sessionStorage\.|__TAURI__|ipcRenderer)\b/
const importPattern = /(?:import|export)\s+(?:[^'"]*?\s+from\s+)?['"]([^'"]+)['"]|import\(\s*['"]([^'"]+)['"]\s*\)/g

function walk(dir) {
  if (!existsSync(dir)) return []
  const files = []
  for (const entry of readdirSync(dir)) {
    const full = join(dir, entry)
    const st = statSync(full)
    if (st.isDirectory()) {
      if (entry === 'node_modules' || entry === 'dist') continue
      files.push(...walk(full))
    } else if (/\.(ts|tsx|js|mjs|cjs|vue)$/.test(entry)) {
      files.push(full)
    }
  }
  return files
}

function isForbiddenSpecifier(spec) {
  const lower = spec.toLowerCase()
  return forbidden.some((token) =>
    lower === token ||
    lower.startsWith(`${token}/`) ||
    lower.includes(`/${token}/`) ||
    lower.startsWith(`@vaulter/${token}`)
  )
}

const errors = []
const scanned = []

// 1. Check packages/host/src for forbidden imports and forbidden globals.
for (const file of walk(join(root, 'packages', 'host', 'src'))) {
  const src = readFileSync(file, 'utf8')
  scanned.push(file)
  for (const m of src.matchAll(importPattern)) {
    const spec = m[1] || m[2]
    if (spec && isForbiddenSpecifier(spec)) {
      errors.push(`Forbidden import in host model (${file}): ${spec}`)
    }
  }
  if (forbiddenGlobals.test(src)) {
    errors.push(`Direct browser/IPC global reference in host model (${file})`)
  }
}

// 2. Check standalone consumer for forbidden imports.
for (const file of walk(join(here, 'consumer'))) {
  const src = readFileSync(file, 'utf8')
  scanned.push(file)
  for (const m of src.matchAll(importPattern)) {
    const spec = m[1] || m[2]
    if (spec && isForbiddenSpecifier(spec)) {
      errors.push(`Forbidden import in consumer (${file}): ${spec}`)
    }
  }
}

// 3. Check declared entrypoints in packages/host/package.json and packages/vue/package.json.
for (const pkg of ['host', 'vue']) {
  const pkgPath = join(root, 'packages', pkg, 'package.json')
  const manifest = JSON.parse(readFileSync(pkgPath, 'utf8'))
  const exportsField = manifest.exports ?? {}
  if (typeof exportsField === 'object' && Object.keys(exportsField).length === 0) {
    errors.push(`No exports declared in ${pkgPath}`)
  }
}

if (errors.length > 0) {
  console.error(JSON.stringify({ ok: false, errors }, null, 2))
  process.exit(1)
}

console.log(JSON.stringify({ ok: true, scannedFiles: scanned.length, forbiddenModules: forbidden }, null, 2))
