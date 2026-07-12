# Scanner Reporting (Phase 7) — Design

**Date:** 2026-07-13
**Status:** Approved (design phase complete)
**Owner:** Ryan
**Parent design:** `2026-07-11-ecommerce-security-scanner-design.md` §9 (this refines that phase)

## 1. Purpose & Scope

Close the scanner loop: after **every** scan, email the store owner a professional
report — a branded "All clear ✓" when clean, or a prioritized findings summary with
plain-English remediation and a coverage-gap footer. Reporting is downstream of a
completed scan and never affects the scan itself.

**In scope**
- A `ScanCompleted` event + queued, idempotent `SendScanReport` listener.
- A pure `ReportBuilder` that computes the new / still-open / resolved diff (by
  fingerprint, vs the store's previous completed scan), groups findings by severity,
  flags advisory-cache staleness, and attaches the Tier-4 coverage-gap list.
- A Markdown `ScanReportMail` sent to `owner_email` + `StoreScanSetting.recipients`.
- Per-check remediation one-liners (static map + generic fallback).
- Always-send: clean, findings, and fatally-failed scans all notify.
- One migration: `scans.reported_at` (idempotency stamp).

**Out of scope (deferred, §7)**
- Admin/control-plane HTML view of full technical detail (no UI yet).
- Persisted issue timeline (`resolved_at` / `first_seen_at` carry) — a later retention plan.
- Transactional provider config (SES/Postmark) — ops; the mail driver stays env-configured.
- Rich per-finding prose (impact paragraphs + step-by-step) — v1 uses one-liners.

## 2. Key Decisions (from brainstorming)

| Question | Decision |
|---|---|
| Event trigger point | **Fire `ScanCompleted` from `ScanRunner::run()`** — the single completion point shared by scheduled, on-demand (`--queue`), and the synchronous `scanner:scan` command. No drift, truest to "always-send, one path." Also fire it from `ScanStoreJob::failed()` so a fatally-failed scan still notifies. |
| Diff persistence | **Compute for the email only.** Build new / still-open / resolved at report time by comparing the current scan's finding fingerprints to the store's previous completed scan. No schema change for the diff; the per-scan finding-row model is unchanged. Persisted timelines are a later retention plan (YAGNI). |
| Email content richness | **Lean + per-check remediation one-liner.** Findings grouped by severity with a short remediation line from a static `check_key` map (generic fallback for unmapped checks). Meets "plain-English impact + remediation" without heavy per-finding prose. |

## 3. Architecture

Reuses existing seams: `ScanRunner`, `App\Models\{Scan,Finding,Store,StoreScanSetting}`,
`App\Scanner\Severity`, `App\Scanner\Scheduling\ScanStoreJob`.

New components (all under `App\Scanner\Reporting\`):

1. **`ScanCompleted` event** — carries the completed `Scan`. Dispatched at the end of
   `ScanRunner::run()` (for `completed` / `completed_with_errors`) and from
   `ScanStoreJob::failed()` (for `failed`).

2. **`SendScanReport` listener (`implements ShouldQueue`)** — on the `mail` queue.
   - **Idempotent:** returns early if `scan.reported_at` is already set. On success it
     stamps `reported_at = now()`. A retried/duplicate listener never double-sends.
   - Resolves recipients = `store.owner_email` + `store.settings.recipients`, merged,
     de-duplicated, filtered to non-empty valid strings. **No recipients → log a
     warning, stamp `reported_at`, and skip** (cannot email nobody; not a crash).
   - Builds `ReportData` via `ReportBuilder`, sends `ScanReportMail`.

3. **`ReportBuilder::build(Scan $scan): ReportData`** — pure, no mail/side-effects.
   - Loads this scan's findings; loads the store's **previous completed scan**
     (`status IN (completed, completed_with_errors)`, `id < this`, latest) and its
     finding fingerprints.
   - Diff: `new` = fingerprints here not in previous; `resolved` = in previous not here;
     `stillOpen` = in both.
   - Groups this scan's findings by `Severity` in rank order (Critical→High→Medium→Low
     →Info→Error last).
   - Staleness: `true` if `max(advisory_cache.synced_at)` is null or older than
     `config('scanner.advisory_staleness_days', 3)` days.
   - Attaches the static Tier-4 coverage-gap list (OWASP categories not assessed by
     passive scanning, from parent design §6 Tier 4).

4. **`ReportData`** — readonly DTO: `store`, `scan`, `status`, `summaryCounts`,
   `groupedFindings` (severity → Finding[]), `newFindings` / `resolvedFindings`
   (lightweight {title, severity} items), `advisoryStale` (bool), `coverageGaps`
   (string[]). Remediation is looked up per finding in the view via `Remediation`.

5. **`Remediation`** — `static for(string $checkKey): string`. A map keyed by the
   existing check keys (`security_headers`, `cookie_flags`, `exposed_paths`,
   `tls_config`, `composer_audit`, `npm_audit`) → one-line guidance, with a generic
   fallback ("Review this finding's evidence and apply the recommended fix.") for any
   unmapped key.

6. **`ScanReportMail` (Markdown Mailable)** — built from `ReportData`.
   - Subject: `All clear ✓ — {store}` (clean `completed`, no non-error findings) /
     `{WorstSeverity} findings — {store}` / `Scan could not complete — {store}` (`failed`).
   - View: `resources/views/mail/scan-report.blade.php` — header + summary counts,
     new/resolved callouts, findings grouped by severity each with a `Remediation`
     line, advisory-staleness note (when stale), and the Tier-4 coverage-gap footer.

## 4. Data Flow

```
ScanRunner::run(target, scan)                 (existing)
  └── scan->update(status, counts)
  └── event(new ScanCompleted($scan))         ← NEW (completed / completed_with_errors)

ScanStoreJob::failed(e)                        (existing, Phase 6)
  └── writes failed scan + error finding
  └── event(new ScanCompleted($scan))         ← NEW (failed)

ScanCompleted ──> SendScanReport (queued, 'mail')
  ├── reported_at set? → return               (idempotent)
  ├── recipients = owner_email + settings.recipients (dedup); none → log + stamp + return
  ├── data = ReportBuilder::build(scan)        (diff vs previous completed scan)
  ├── Mail::to(recipients)->send(new ScanReportMail(data))
  └── scan->update(reported_at = now())
```

## 5. Error Handling

- **Idempotency by `reported_at`:** stamped only *after* a successful send (or a
  no-recipients skip). If the send throws mid-flight, `reported_at` stays null so a
  bounded listener retry can still deliver; once stamped, any retry/duplicate is a no-op.
- **A report failure never touches the scan** — reporting runs in a downstream queued
  listener; an exception there is logged and retried (bounded `$tries`), never
  affecting the scan record or other stores.
- **Always a real audience or an explicit skip:** empty recipients are logged, not
  silently dropped mid-flow.
- **Untrusted content:** finding titles/detail and store fields are rendered through
  Blade escaping (Markdown mail), never raw.

## 6. Testing Strategy

`Mail::fake()` / `Event::fake()` — no real mail, deterministic:
- **`ReportBuilder`:** new/still-open/resolved diff across two scans by fingerprint;
  severity grouping + order; staleness true when cache empty/old, false when fresh;
  clean vs findings vs failed shapes.
- **`Remediation`:** each mapped check → its line; unmapped key → generic fallback.
- **`SendScanReport`:** sends to owner+recipients (deduped); idempotent (second
  dispatch: no second send, `reported_at` set); no-recipients → no send, logged,
  stamped; failed scan → error-variant mail.
- **`ScanReportMail`:** renders clean / findings / failed; correct subject per variant;
  assert content (counts, a finding title, a remediation line, coverage footer).
- **Event wiring:** `ScanRunner::run` dispatches `ScanCompleted` (`Event::fake`);
  existing `ScanRunner` tests stay green.
- **End-to-end:** a scan with a seeded finding + a store with `owner_email` →
  `Mail::fake` → assert the owner is sent `ScanReportMail`.

## 7. Deferred (documented, not built this phase)

- Admin/control-plane HTML detail view (no UI yet).
- Persisted issue timeline (`resolved_at` / `first_seen_at` carry) — retention plan.
- Transactional provider (SES/Postmark) selection — ops; mail driver stays env-configured.
- Rich per-finding prose (impact + step-by-step remediation).
- Phase 5 (eCommerce/PCI checks) — deferred to the end of the build per the user's sequencing.

## 8. References

- Parent design §9 (Reporting), §6 Tier 4 (coverage gap), §10 (Error Handling).
- Laravel Events/Listeners, Queued Listeners, Markdown Mailables, `Mail::fake`/`Event::fake`.
