# Built-in subscription policy: first-stage cutover

This is a local release candidate, not an instruction to change production.
The application still selects the legacy owner unless the release explicitly selects the new one.
Node evidence, its thresholds, credential receipts and historical events are not migrated or replayed.

## Confirmed targets for local acceptance (not a production change)

| Item | Last read-only observation | Previously requested | Import behavior |
|---|---|---|---|
| Per-account refresh limit | Disabled; stored values 10 per 86400 seconds | Enable 30 per 300 seconds, HTTP 429 only | Import unchanged first. The approved delta is limited to `enable_rate_limit=true`, `rate_limit_requests=30`, `rate_limit_window=300`; no credential resets or account bans |
| Subscription AI | Policy says enabled, shadow; effective gate closed because the plugin registration was absent | Keep effectively disabled, retain the shadow mode setting | Preserve the closed gate without changing the saved AI policy. A later confirmed AI policy save is required to enable shadow processing |
| Rule ownership | No registration row, but an enabled cached subscription entry | Durable panel-owned configuration | Neither the cache nor schema defaults are silently promoted to policy |

## Staging and verification

1. Apply only the additive policy-table migration in an approved environment. It seeds nothing.
2. With the old configuration owner still selected, inspect `risk-center:import-subscription --source=database` and/or `--source=enabled-cache`. No confirm argument means no import. Compare the selected source to a trusted backup. A digest identifies a snapshot, not its authenticity.
3. Before any production cutover, pause policy editing and account for automatic denylist writes. Repeat the preview, review differences, and use the exact digest via `--confirm` only after approval. Repeated import cannot overwrite stored rules. If the source drifts after import, stop; do not activate a stale snapshot.
4. Select `RISK_CENTER_BUILTIN_SUBSCRIPTION=true` consistently for Web and the scheduler, refresh their dedicated configuration through the normal release process, and drain old schedulers. Do not start a second scheduler. A missing policy in built-in mode is an error, not permission to load defaults.
5. The native admin API is `risk/subscription-control/policy` (GET, POST with current revision and changed rules). Old admin configuration URLs are adapters to the same storage. Redis is still used for transient request counters, lock names and telemetry, not as the authoritative rule configuration.
6. To revert execution ownership, first reconcile any policy and denylist changes made since cutover with a verified legacy source. Do not revert to an empty plugin registry, clear counters, roll back tables containing policy, or replay events. Verify the intended owner and effective AI gate before resuming.

The old shipped plugin manifest is retained for compatibility. Its field definitions must match the built-in release schema; the parity test rejects drift.

## Read-only checkpoint, 2026-12-10 (Asia/Shanghai)

- Local, synthetic HTTP acceptance: requests 1–30 passed, request 31 returned 429, and another account was unaffected. Aging one sample beyond 300 seconds released exactly one place. UUID, subscription token and ban status stayed unchanged. Stored AI mode remained shadow; effective AI stayed off and the fixture had no AI action.
- Production at 14:13:55: no plugin registry rows; 12 entries in the existing enabled-list cache, exactly one subscription entry with 83 fields. Account refresh limiting was off (stored 10 per 86400 seconds). Subscription AI policy revision 2 stored enabled/shadow; the registration-dependent gate was closed. The built-in policy table did not yet exist.
- The 2026-11-20 audit receipt independently confirms that the 30/300 policy was once applied; it does not attest to the other fields.

### Backup #31 compared with the current cache

The 2026-11-21 backup passed the recorded SHA-256 and HMAC checks. An isolated read-only process streamed the dump without restoring SQL or writing plaintext to disk. The backup registry contained 12 rows, exactly one for `subscription_control`. The current registry was empty, so the current side of this comparison is the enabled-list cache, not a database row. The subscription entry was enabled in both sources. Both had the same 83 field names: 65 values matched and 18 differed. The source fingerprints were unchanged across the comparison.

| Differing fields | Backup to current cache |
|---|---|
| 3 account refresh settings: `enable_rate_limit`, `rate_limit_requests`, `rate_limit_window` | On, 30 per 300 seconds to off, stored 10 per 86400 seconds. The confirmed target is 30 per 300 seconds, HTTP 429 only. |
| 5 other switches | `enable_client_ua_whitelist`, `enable_ip_limit`, `enable_leak_guard`, `enable_leak_guard_strict_mode`: on to off. `enable_node_source_ip_managed_routes`: off to on. |
| 8 stored action selections | `client_ua_unknown_action`, `multi_region_online_action`, `multi_region_pull_action`, `multi_ua_action`, `leak_guard_action`, `leak_guard_escalate_action`, `source_batch_action`, `ip_limit_action`. Stored labels alone do not prove an action was executed. |
| 2 source-IP settings | `node_source_ip_provider_policy` differed. The `source_ip_deny_cidrs` list had 2173 distinct entries in the backup and 176 in the cache: 80 shared, 2093 backup-only and 96 cache-only. Counts describe list entries, not users. |

**Comparison complete; production cutover not approved.** The two snapshots do not establish when, why or by whom the other values changed. Proposed baseline: preserve current values for the other 15 differing fields; do not restore the full backup or merge the lists. Preserve the effective AI gate separately. Before import, obtain a decision on those 15 fields and recheck the selected source fingerprint. No production import, cache change or policy change was part of this comparison.

## Local ownership rehearsal, 2026-12-10

The operator confirmed the enabled-cache baseline: keep the other 15 differences at their current values. Exactly three fields change (enable account refresh limiting, 30 requests, rolling 300 seconds). No backup merge or change to other rules. This decision is not authorization to release.

The rehearsal used SQLite in memory, an array cache, the candidate Web controller, and the real console schedule registration. The 83-field fixture has synthetic values; it is not a copy of the live policy. Independent link-use quotas and external lookups/notices were disabled in the fixture, not in production. Other rules remain independently applicable: the 429-only guarantee applies to hitting the account refresh limit.

- Exact typed equality held between the imported policy after the edit and the input with only the approved three keys replaced. The source cache did not change.
- A stale legacy hook registered before cutover did not count requests twice. Requests 1-30 passed; 31 returned 429. Aging one timestamp freed exactly one place. Another account had its own window. User token, UUID and ban flag did not change. The saved AI shadow setting was unchanged; effective AI stayed off.
- The real kernel registered each of the three enabled subscription callbacks exactly once before cutover, under built-in ownership, and after return to legacy ownership. The same names and overlap/one-server protections remained. This checks schedule construction, not a live multi-host scheduler.
- Historical event and node credential receipt queries returned the same IDs, contents and counts before/after cutover and after return to legacy ownership. No replay. With a reconciled legacy cache and fresh legacy Web hooks, the exhausted account still returned 429 and the second account's counter incremented only once.
- Local result: 11 focused tests / 125 assertions; 315 related tests / 2214 assertions (includes the focused tests). Local bootstrap checked that both the adapter and the built-in policy came from this release tree, not the shared vendor checkout.

### Release, rollback and retirement gates

1. **Before serving traffic:** inventory Web, scheduler and any risk jobs in long-lived workers. Verify a recoverable, access-controlled snapshot of the current rule source; do not upgrade from a stale or missing cache. Freeze policy writers (including automatic list updates) and drain old risk execution before changing owners. Preview again and check the agreed field set, AI gate and source digest. Run only the additive policy-table migration. Import the verified cache under legacy ownership. Stage the three-key edit via the revision-checked native policy API in a non-serving built-in process; compare the resulting policy to the source with exactly those changes. Recheck the source immediately before activation. Stop on any drift. No bulk plugin enable/disable, cache flush or historical replay.
2. **Activate one owner:** verify the same effective owner/revision on all relevant processes, then resume one scheduler and Web. Retain the old adapter for rollback. Read back the scheduled risk jobs, stored/effective AI settings and historical event/receipt IDs; watch real traffic for double counts, unexpected rotations and errors. No synthetic traffic against live accounts is required.
3. **Rollback:** stop new risk execution, preserve both revisions and all counters/ledgers; reconcile intervening rule/list changes into a verified legacy source. Check in a non-serving legacy process that it can load the expected rules and that AI remains effectively off. An empty registry with no verified cache is not a rollback source; conversely adding an enabled registration row could unexpectedly enable AI. If either check fails, stop before switching. Return all consumers to one legacy owner, then read back the active window, jobs and historical IDs. Do not drop the new table.
4. **Physical plugin removal is separate:** migrate the admin status, rule-save and enable/disable flows off plugin discovery/configuration onto the native policy API. Confirm no release/update jobs, queued jobs or other consumers still require the old namespace or manifest. Pass a plugin-absent cold-start test for Web, admin and scheduler, observe normal production operation and verify a separately recoverable rollback release. Never run an uninstall/data purge to retire the adapter. Obtain separate approval for removal.

### Admin migration and plugin-absent cold boot (local)

The risk center reads and writes the native policy endpoint. Edits carry the displayed revision and only changed fields. A subscription enable/disable request carries only the revision and the enabled flag, never AI settings. Legacy ownership or an unavailable policy disables policy writes without hiding independently available evidence. The generic plugin list no longer offers the subscription adapter as a second management entry.

Run `php tests/Smoke/BuiltinSubscriptionColdBoot.php web` and `php tests/Smoke/BuiltinSubscriptionColdBoot.php scheduler` as separate processes. Each builds a temporary application tree with no subscription plugin files, no registration rows, an empty plugin cache, and in-memory SQLite. The real HTTP kernel served the native admin routes with a synthetic administrator; policy edit, disable/enable, original event ID and credential receipt ID were verified. The real console kernel booted and registered each expected risk callback once without running scheduled jobs. No legacy class was requested, and AI remained effectively disabled. On the UI side, a fresh local Chromium page with a synthetic native API read history and toggled protection both ways without requesting a plugin endpoint.

The local admin and cold-start gates above are met. This does not authorize cutover or plugin removal: keep the compatibility files for the first release, reconcile the verified live source at cutover and observe the actual Web, scheduler and existing queued work before separately retiring them.
