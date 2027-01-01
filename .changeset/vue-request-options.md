---
"@vaulter/vue": minor
---

Export `createTransport` and support per-request cancellation and idempotency keys.
Reads and mutations covered by OpenAPI receipts retry network failures and
`with_backoff` responses up to twice. Reuse a network error's `idempotencyKey`
when retrying the same mutation manually. Cross-origin hosts must allow the
`Idempotency-Key` request header. Set `timeoutMs` to bound requests including
backoff, excluding uploads and downloads. Document requests are cancelled when
the node changes or the composable is disposed.
