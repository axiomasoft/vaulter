import { existsSync, readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import { mergeDocuments, type MergeResult, type MergeSnapshot } from '../src/merge/threeWay'

interface ContractCase {
  id: string
  base: MergeSnapshot | null
  local: MergeSnapshot
  remote: MergeSnapshot
  expected: MergeResult
}

const candidatePaths = [
  process.env.MG03_CONTRACT_PATH,
  resolve(__dirname, '../../../plan/office-next/examples/contracts/MG03.json'),
  '/home/vostrikov/projects/packages/vaulter/plan/office-next/examples/contracts/MG03.json',
].filter((p): p is string => Boolean(p))
const contractPath = candidatePaths.find(p => existsSync(p)) ?? candidatePaths[candidatePaths.length - 1]!
const cases: ContractCase[] = JSON.parse(readFileSync(contractPath, 'utf8'))

describe('mergeDocuments (MG03 40 contract cases)', () => {
  it('loads all 40 cases', () => {
    expect(cases).toHaveLength(40)
  })

  for (const testCase of cases) {
    it(`${testCase.id}: returns expected decision ${testCase.expected.decision}`, () => {
      const baseBefore = JSON.stringify(testCase.base)
      const localBefore = JSON.stringify(testCase.local)
      const remoteBefore = JSON.stringify(testCase.remote)

      const actual = mergeDocuments(testCase.base, testCase.local, testCase.remote)
      const repeated = mergeDocuments(testCase.base, testCase.local, testCase.remote)

      // Pure function: inputs are never mutated and output is deterministic.
      expect(JSON.stringify(testCase.base)).toBe(baseBefore)
      expect(JSON.stringify(testCase.local)).toBe(localBefore)
      expect(JSON.stringify(testCase.remote)).toBe(remoteBefore)
      expect(repeated).toEqual(actual)

      expect(actual.decision).toBe(testCase.expected.decision)
      if (testCase.expected.reason !== undefined) {
        expect(actual.reason).toBe(testCase.expected.reason)
      }
      if (testCase.expected.artifact !== undefined) {
        expect(actual.artifact).toBe(testCase.expected.artifact)
      }
      if (testCase.expected.candidate !== undefined) {
        expect(actual.candidate).toEqual(testCase.expected.candidate)
      } else {
        expect(actual.candidate).toBeUndefined()
      }
      if (testCase.expected.anchors !== undefined) {
        expect(actual.anchors).toEqual(testCase.expected.anchors)
      }
      if (testCase.expected.detached !== undefined) {
        expect(actual.detached).toEqual(testCase.expected.detached)
      }
      if (testCase.expected.suggestions !== undefined) {
        expect(actual.suggestions).toEqual(testCase.expected.suggestions)
      }
      expect(actual.conflicts.map(c => c.code)).toEqual(testCase.expected.conflicts.map(c => c.code))
      expect(actual.losses).toEqual(testCase.expected.losses)
    })
  }
})
