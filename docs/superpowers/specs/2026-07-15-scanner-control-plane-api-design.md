# Scanner Control-Plane API (Phase 8) — Design

> **Status:** approved via brainstorming, 2026-07-15.
> **Sub-project A of two.** Sub-project B (sitemap-driven multi-page scanning) is specced
> separately; see §9. This spec deliberately makes the finding contract page-aware so B
> can land behind it without breaking the API consumer.

## 1. Purpose & Scope

Let an external ecommerce SaaS ("the control plane") drive the scanner over a versioned
HTTP API instead of artisan commands and hand-seeded rows: sync its stores, trigger scans,
read findings, and receive a signed webhook when a scan completes.

The scanner's existing design already assumes a control plane exists — `manifest_source`
defaults to `control_plane` and §7 of the master design says "control-plane provides each
store's `composer.lock`/`package-lock.json`". Today that seam is a directory on disk. This
phase makes the relationship real for stores, scans, and findings.

**In scope:** store upsert/disable, on-demand scan trigger, scan+finding reads, outbound
webhook, token auth, and a `page_url` field on findings.

**Out of scope:** an admin UI (the control plane builds its own against this API); any change
to what the checks do; multi-page scanning (sub-project B); manifest upload over the API
(the filesystem seam is unchanged).

## 2. Key Decisions (from brainstorming)

| Decision | Choice | Why |
|---|---|---|
| Topology | Separate service, SaaS calls an API | The scanner fetches untrusted stores and parses hostile HTML; that stays out of the process serving customers. Independent deploy/scale. |
| Placement | Same facility as the control plane, private link | The sensitive link is scanner↔control-plane (it carries every store's vulnerabilities). The scanner↔store link is public by necessity. |
| Vantage point | Public internet, as a customer sees it | **Correctness constraint, not preference.** See §3.1. |
| Inbound auth | Laravel Sanctum bearer tokens | Hashed at rest, revocable without a deploy, per-consumer. Defence in depth behind the private network. |
| Outbound auth | HMAC-signed webhooks (timestamp + body) | Lets the control plane verify origin and reject replays. |
| Store identity | `external_id` — the SaaS's id, the only id the API speaks | Makes sync a true idempotent upsert; survives retries and scanner restore-from-backup. |
| Deletion | Soft (disable) only | Findings history is the product. Nothing is destroyed over the API. |
| Webhook payload | Thin: ids, status, counts. No finding text. | It is a notification, not a data channel. Keeps vulnerability text out of webhook logs and retry buffers. |
| Email | Unchanged (Phase 7 always-send) | The webhook is additive. Per-store "webhook instead of email" is speculation until proven. |
| Fingerprint | **Not touched** | See §5.2. |

## 3. Architecture

### 3.1 Network posture and the vantage-point constraint

```
[ Admin control plane ]───private link───[ Scanner API ]
      facility X                              │
                                              │ public internet
                                              ▼
                            [ Store hosts — facility Y/Z/anywhere ]
```

The scanner MUST reach each store over the public internet, through whatever CDN, WAF, or
load balancer fronts it — the same path a customer's browser takes. **It must never be
"optimised" to hit store origins directly, bypass DNS, or take an internal shortcut**, even
when the stores are reachable internally.

Rationale: HSTS, CSP, X-Frame-Options and TLS termination are commonly configured at the
edge, not the origin. Scanning the origin reports missing headers on stores that serve them
correctly (false positives), and misses edge misconfigurations (false negatives). This is
not theoretical: on 2026-07-15 the same host scanned as `192.168.0.16` reported completely
broken TLS, and as `testing.jrox.com` reported a valid certificate and a clean pass. Same
machine, same minute, opposite conclusions — the vantage point *was* the result.

**Operational note:** all scans egress from one address. Store-side WAFs may throttle or
block it, producing phantom `host_unreachable` findings. A stable, allowlistable egress IP
is required, and is also what lets a store operator distinguish this scanner from an
attacker performing the same `/.env` probing.

### 3.2 Components

- `routes/api.php` — `/api/v1`, `auth:sanctum`. Not registered on any public-facing host.
- `App\Http\Controllers\Api\V1\StoreController` — upsert, disable.
- `App\Http\Controllers\Api\V1\ScanController` — trigger, list, show.
- `App\Http\Requests\UpsertStoreRequest` — validation.
- `App\Http\Resources\{StoreResource,ScanResource,FindingResource}` — the wire contract.
- `App\Scanner\Reporting\SendScanWebhook` — queued listener on the existing `ScanCompleted`
  event, alongside `SendScanReport`.

The scanner is the source of truth for scans and findings. The control plane is the source
of truth for stores. Neither writes the other's. There is no API to create a store without an
`external_id`, no hard delete, and no findings-mutation endpoint.

## 4. API Surface

All paths under `/api/v1`, all requiring a Sanctum bearer token.

| Method | Path | Success | Purpose |
|---|---|---|---|
| `PUT` | `/stores/{external_id}` | `200` | Idempotent upsert of a store and its settings. |
| `DELETE` | `/stores/{external_id}` | `204` | Disable the store (`settings.enabled = false`). History retained. |
| `POST` | `/stores/{external_id}/scans` | `202` | Queue an on-demand scan. Returns the scan id. |
| `GET` | `/stores/{external_id}/scans` | `200` | Scan history (paginated, newest first). |
| `GET` | `/scans/{id}` | `200` | One scan: status, counts, findings. |

`PUT` (not `POST`) for upsert: it is the honest verb for "make this store look like this",
and a SaaS retry after a timeout must not create a duplicate.

**Upsert body:** `name`, `primary_url`, `owner_email`, and an optional `settings` object
(`enabled`, `frequency`, `recipients[]`, `checkout_path`, `manifest_source`). Absent
`settings` keys leave existing values untouched; the store's `external_id` comes from the path.
An upsert for a store with no `store_scan_settings` row creates one with the model defaults;
`DELETE` on such a store likewise creates the row with `enabled = false` rather than 404ing,
so disabling is idempotent regardless of how the store was first created.

**Trigger:** dispatches the existing `ScanStoreJob` with trigger `on_demand` and returns
`202 Accepted` with `{ "scan_id": N, "status": "queued" }`. The control plane correlates the
later webhook by `scan_id`.

**Finding resource** carries `check_key`, `severity`, `title`, `detail`, `page_url`,
`first_seen_at`, `resolved_at`.

## 5. Data Model

Both changes are additive; no existing column changes type or meaning.

### 5.1 New columns

- `stores.external_id` — `string`, unique, **nullable**. Nullable because stores already
  present (seeded/manual) have no external id and must not break. Unique so upsert can key
  on it.
- `findings.page_url` — `string`, **nullable**. The page a finding is about.
  `FindingData` gains `?string $pageUrl = null`; `ScanRunner::persist` writes
  `$f->pageUrl ?? $target->url`. `ExposedPathsCheck` sets the probed URL; `PaymentPageCheck`
  sets the checkout URL. **Null is meaningful**: `tls_config` is host-level, and reporting
  `null` is more honest than attributing a certificate to a page.

### 5.2 The fingerprint is deliberately unchanged

`fingerprint = sha1(check_key|store_url|identity)` is what every "new since last scan" and
`external_script_drift` comparison depends on. Changing the formula makes every existing
finding on every store re-read as brand new — the precise false-alarm storm fixed on
2026-07-15 (see `PaymentPageCheck::INVENTORY_EVIDENCE_KEYS`).

Therefore `page_url` is a **reported field only** in this phase. Sub-project B must fold the
page into the fingerprint (otherwise "missing CSP" on `/product/a` and `/product/b` collide)
and must carry its own one-time re-baseline migration story. That work does not belong here.

## 6. Webhook

`SendScanWebhook` — queued listener on `ScanCompleted`, which already fires on both the
success and the `ScanStoreJob::failed` paths.

**Payload (thin, no finding text):**

```json
{
  "scan_id": 123,
  "store_external_id": "str_abc",
  "status": "completed",
  "finished_at": "2026-07-15T11:35:00Z",
  "summary_counts": {"high": 3, "medium": 1, "low": 2},
  "worst_severity": "high",
  "new_findings": 2
}
```

`new_findings` and `summary_counts` MUST be derived from the existing
`ReportBuilder` (`newFindings`, `Scan::summary_counts`) rather than recomputed. The webhook
and the email describe the same scan; if they disagree about what is "new", the control
plane and the store owner receive contradictory alerts about the same event.

**Signature:** `X-Scanner-Signature: t=<unix_ts>,v1=<hex hmac_sha256("<t>.<raw_body>", secret)>`.

**Config:** `SCANNER_WEBHOOK_URL`, `SCANNER_WEBHOOK_SECRET`. If the URL is unset the listener
no-ops — the same "clean skip, never a false claim" pattern as `ManifestProvider` returning
null.

**Guarantees:** delivery is best-effort and retried with backoff by the queue. `scan_id` is
the consumer's idempotency key; retries mean the endpoint will occasionally see a duplicate.
**A webhook failure must never fail the scan** — the scan and its findings are already
durable; a delivery failure is logged and nothing else.

## 7. Error Handling

| Case | Response |
|---|---|
| Missing/invalid token | `401` |
| Unknown `external_id` | `404` |
| Malformed body (bad URL, unknown frequency) | `422` with field errors |
| Trigger a scan on a disabled store | `409` |
| Webhook endpoint down/500s | Retry with backoff; log; scan unaffected |

Consistent with the scanner's standing rule: never a silent gap, never a false "clean".

## 8. Testing Strategy

- **Auth is the priority.** Every endpoint returns `401` without a token — and that guard is
  **mutation-tested** (remove it, prove the test fails). An auth test that passes for the
  wrong reason is worse than none.
- Upsert idempotency: `PUT` twice → one store, second call updates.
- Disable: `DELETE` sets `enabled=false` and retains findings.
- Trigger: returns `202` + scan id, queues `ScanStoreJob` (`Queue::fake`); `409` when disabled.
- Reads: finding resources always carry `page_url`; `tls_config` findings carry `null`.
- Webhook: signature verifies against a known secret (`Http::fake`); a 500 from the endpoint
  leaves the scan `completed`; unset URL → no request attempted.
- `Http::preventStrayRequests()` in these tests — `Http::fake()` MERGES stubs rather than
  replacing them, and a re-fake of the same URL silently serves the first stub. That has
  produced a test passing for the wrong reason in this repo before.

## 9. Sub-project B — Sitemap-driven multi-page scanning (specced separately)

Agreed direction, recorded so this phase's contract anticipates it:

- Source: the store's own `sitemap.xml` (sitemaps.org), including sitemap-index.
- Policy: **bounded classified sample per scan** — classify URLs by page type, scan one
  representative per type plus a rotating sample of N product pages, so per-store cost stays
  near-constant at the master design's ≥10,000 store target. Scanning every `<loc>` makes
  per-store cost unbounded and store-controlled.
- Known limitation to design around: **sitemaps conventionally omit cart/checkout/account**
  (they are SEO artifacts for pages you want indexed). So a sitemap is unlikely to solve
  checkout discovery, and `checkout_path` config probably survives B.
- B owns: the `StoreTarget`→page-set model change, the `Check` contract, page-scoped
  fingerprints + re-baseline migration, and report volume.

## 10. Deferred (documented, not built this phase)

Admin UI (the control plane builds its own); manifest upload over the API (filesystem seam
unchanged); per-store "webhook instead of email"; API rate limiting (single trusted consumer
on a private link); hard delete/purge; multiple control-plane tenants; scan cancellation.

## 11. References

- Master design — `docs/superpowers/specs/2026-07-11-ecommerce-security-scanner-design.md`
- Phase 7 reporting (`ScanCompleted`, `SendScanReport`) — `2026-07-13-scanner-reporting-design.md`
- Phase 5 PCI payment page (drift baseline, fingerprints) — `2026-07-13-scanner-pci-payment-page-design.md`
- Sanctum — https://laravel.com/docs/sanctum
- Sitemaps protocol (sub-project B) — https://www.sitemaps.org/protocol.html
