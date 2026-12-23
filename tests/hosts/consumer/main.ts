import fixtures from './fixtures.json'
import { createFakeAdapter, type HostCommand } from './fake'
import { createHttpAdapter } from './http'

export async function runConsumerParity() {
  const fake = createFakeAdapter()
  const http = createHttpAdapter({
    baseUrl: 'https://consumer.invalid/api/vaulter/v1',
    fetchImpl: async () => new Response(JSON.stringify({ ok: true }), { status: 200 }),
  })

  const results = []
  for (const vector of fixtures.vectors) {
    const [fakeResult, httpResult] = await Promise.all([
      fake.execute(vector.commands as HostCommand[], vector.capabilities),
      http.execute(vector.commands as HostCommand[], vector.capabilities),
    ])
    results.push({ id: vector.id, fakeResult, httpResult })
  }
  return results
}
