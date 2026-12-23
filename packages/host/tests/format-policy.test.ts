import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import {
  DEFAULT_OOXML_BUDGET,
  FormatPolicyError,
  buildLossReport,
  createBudgetTracker,
  createTestReader,
  evaluateEntryByChannel,
  mapLegacyLossCode,
  mergeBudgets,
  normalizeArchivePath,
  validateContainerEntries,
  type FormatBudget,
  type FormatChannel,
} from '../src/format-policy'

describe('format-policy', () => {
  it('picks minimum of host and format budgets', () => {
    const host: FormatBudget = { ...DEFAULT_OOXML_BUDGET }
    const format: Partial<FormatBudget> = {
      inputBytes: 1024,
      expandedBytes: 999 * 1024 * 1024,
      parts: 10,
    }
    const merged = mergeBudgets(host, format)
    expect(merged.inputBytes).toBe(1024)
    expect(merged.parts).toBe(10)
    expect(merged.expandedBytes).toBe(host.expandedBytes)
  })

  it('allows exact limit and refuses on first byte over budget', () => {
    const budget: FormatBudget = {
      ...DEFAULT_OOXML_BUDGET,
      inputBytes: 10,
      partBytes: 10,
      expandedBytes: 10,
      parts: 1,
    }
    const ok = validateContainerEntries(
      [{ name: 'word/document.xml', declaredBytes: 10, actualBytes: 10 }],
      budget,
    )
    expect(ok.ok).toBe(true)

    const over = validateContainerEntries(
      [{ name: 'word/document.xml', declaredBytes: 11, actualBytes: 11 }],
      budget,
    )
    expect(over.ok).toBe(false)
    if (!over.ok) {
      expect(over.code).toBe('part_bytes_exceeded')
    }
  })

  it('shares counters with nested child trackers', () => {
    const budget: FormatBudget = { ...DEFAULT_OOXML_BUDGET, inputBytes: 10 }
    const parent = createBudgetTracker(budget)
    const child = parent.createChildTracker()
    parent.addInputBytes(6)
    expect(() => child.addInputBytes(5)).toThrow(FormatPolicyError)
    expect(parent.snapshot().inputBytes).toBe(6)
  })

  it('normalizes archive paths and rejects traversal and duplicates', () => {
    expect(normalizeArchivePath('Word\\./Document.xml')).toBe('word/document.xml')
    expect(() => normalizeArchivePath('../evil.xml')).toThrow(FormatPolicyError)
    expect(() => normalizeArchivePath('/abs/path.xml')).toThrow(FormatPolicyError)

    const dup = validateContainerEntries(
      [
        { name: 'word/document.xml', declaredBytes: 1, actualBytes: 1 },
        { name: 'WORD\\./document.xml', declaredBytes: 1, actualBytes: 1 },
      ],
      DEFAULT_OOXML_BUDGET,
    )
    expect(dup.ok).toBe(false)
    if (!dup.ok) {
      expect(dup.code).toBe('duplicate_entry')
    }
  })

  it('rejects nested containers, size mismatch, external loads, active content, and XXE', () => {
    const cases = [
      { entry: { name: 'a.zip', declaredBytes: 1, actualBytes: 1, isNestedContainer: true }, expected: 'nested_container_forbidden' },
      { entry: { name: 'a.xml', declaredBytes: 1, actualBytes: 2 }, expected: 'size_mismatch' },
      { entry: { name: 'a.xml', declaredBytes: 1, actualBytes: 1, hasExternalLoad: true }, expected: 'external_load_forbidden' },
      { entry: { name: 'a.bin', declaredBytes: 1, actualBytes: 1, hasActiveContent: true }, expected: 'active_content_forbidden' },
      { entry: { name: 'a.xml', declaredBytes: 1, actualBytes: 1, hasXmlExternalEntity: true }, expected: 'xml_external_entity_forbidden' },
      { entry: { name: 'a.xml', declaredBytes: 1, actualBytes: 1, corrupted: true }, expected: 'corrupted_entry' },
    ]
    for (const c of cases) {
      const res = validateContainerEntries([c.entry], DEFAULT_OOXML_BUDGET)
      expect(res.ok).toBe(false)
      if (!res.ok) {
        expect(res.code).toBe(c.expected)
      }
    }
  })

  it('streams chunks with budget enforcement and abort propagation', () => {
    const budget: FormatBudget = { ...DEFAULT_OOXML_BUDGET, inputBytes: 5 }
    const reader = createTestReader([new Uint8Array(3), new Uint8Array(3)], budget)
    expect(reader.readNext()?.byteLength).toBe(3)
    expect(() => reader.readNext()).toThrow(FormatPolicyError)

    const controller = new AbortController()
    controller.abort()
    const abortedReader = createTestReader([new Uint8Array(1)], budget, { signal: controller.signal })
    expect(() => abortedReader.readNext()).toThrow(FormatPolicyError)
  })

  it('maps legacy DOCX/XLSX codes and enforces blocking/warning/info actions', () => {
    expect(mapLegacyLossCode('SHEET_STATE_UNSUPPORTED')).toEqual({ severity: 'blocking', action: 'block' })
    expect(mapLegacyLossCode('WORKER_TIMEOUT')).toEqual({ severity: 'blocking', action: 'block' })
    expect(mapLegacyLossCode('WORKER_INCOMPLETE_REPORT')).toEqual({ severity: 'blocking', action: 'block' })
    expect(mapLegacyLossCode('DOCX_UNKNOWN_REQUIRED_PART')).toEqual({ severity: 'blocking', action: 'block' })

    const blocked = buildLossReport('rev_13', 'editable', [
      { code: 'SHEET_STATE_UNSUPPORTED', severity: 'blocking', location: 'sheet[1].state', action: 'block' },
    ])
    expect(blocked.v).toBe(1)
    expect(blocked.allowed).toEqual(['view', 'downloadOriginal'])

    const warned = buildLossReport('rev_14', 'editable', [
      { code: 'XLSX_PIVOT_CACHE_STATIC', severity: 'warning', location: 'sheet[0].pivot[0]', action: 'copyWithConsent' },
    ])
    expect(warned.allowed).toEqual(['view', 'downloadOriginal', 'copy'])

    const info = buildLossReport('rev_15', 'editable', [
      { code: 'XLSX_CHART_STYLE_FALLBACK', severity: 'info', location: 'chart[0]', action: 'info' },
    ])
    expect(info.allowed).toEqual(['view', 'downloadOriginal', 'copy', 'replace', 'publish'])
  })

  it('returns identical refusal code across drive, desktop, ai, and indexer channels', () => {
    const channels: FormatChannel[] = ['drive', 'desktop', 'ai', 'indexer']
    const badInput = [{ name: '../escape.xml', declaredBytes: 1, actualBytes: 1 }]
    const results = channels.map((ch) => evaluateEntryByChannel(ch, badInput, DEFAULT_OOXML_BUDGET))
    for (const r of results) {
      expect(r.ok).toBe(false)
      expect(r.code).toBe('path_traversal')
      expect(r.metrics.reasonCode).toBe('path_traversal')
    }
  })

  it('keeps corpus limits.json aligned with DEFAULT_OOXML_BUDGET and schemas valid JSON', () => {
    const limitsSchema = JSON.parse(
      readFileSync(resolve(process.cwd(), 'contracts/formats/v1/limits.schema.json'), 'utf8'),
    )
    const lossSchema = JSON.parse(
      readFileSync(resolve(process.cwd(), 'contracts/formats/v1/loss.schema.json'), 'utf8'),
    )
    const corpusLimits = JSON.parse(
      readFileSync(resolve(process.cwd(), 'tests/office-corpus/limits.json'), 'utf8'),
    )
    expect(limitsSchema.$id).toContain('limits.schema.json')
    expect(lossSchema.$id).toContain('loss.schema.json')
    expect(corpusLimits.inputBytes).toBe(DEFAULT_OOXML_BUDGET.inputBytes)
    expect(corpusLimits.parts).toBe(DEFAULT_OOXML_BUDGET.parts)
    expect(corpusLimits.partBytes).toBe(DEFAULT_OOXML_BUDGET.partBytes)
    expect(corpusLimits.expandedBytes).toBe(DEFAULT_OOXML_BUDGET.expandedBytes)
    expect(corpusLimits.nesting).toBe(DEFAULT_OOXML_BUDGET.nesting)
  })
})
