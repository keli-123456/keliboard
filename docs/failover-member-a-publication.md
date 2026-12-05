# Member A records for a managed failover service

The original handover is authority over one existing default A record in Aliyun or Cloudflare. It does not authorize creating records. To publish inherited members, install the member A ledger migration and explicitly configure the service once on the worker. Use the same configuration on processes that promote accepted instances. The migration alone does not enable DNS writes.

`MACHINE_FAILOVER_MEMBER_A_SETS` is a JSON object keyed by **numeric service ID**, not by display name. Each value must exactly match these fields of the current managed binding pin: `set_id`, `set_revision`, `credential_id`, `credential_revision`, `hostname`, `ttl`, `id` (original provider RecordId, a string), and `member_id` (the anchor panel member ID). Example with fictitious identifiers:

```json
{"6":{"set_id":4,"set_revision":1,"credential_id":3,"credential_revision":2,"hostname":"edge.example.test","ttl":600,"id":"100","member_id":17}}
```

For Cloudflare also include `"provider":"cloudflare"` and `zone` (the exact Zone ID from the pin); `id` is the primary DNS **record ID**, not the Zone ID. Both are 32-character hexadecimal strings. Use DNS-only records on the default line and the TTL saved in the record set (60 to 86400 seconds for Cloudflare in this panel). A missing provider pin is interpreted as the historical Aliyun format, never as Cloudflare.

Default: no scopes. Do not copy fixture IDs or infer them from display names. The service auto switch, current admin, source identity, service revision and existing binding must still pass their checks. Changing the set or credential is not an implicit reauthorization. No global switch is enabled.

On the next service check an already accepted, enabled inherited member is eligible; new ones become eligible after acceptance. The worker verifies the distinct installation and provider resource, bootstrap receipt, three ordered reports and a reachable IPv4 probe. It adds one default A or updates that member's previously returned record ID. Cloudflare creates use a per-member ownership comment. An update checks the recorded ID and comment before patching only the content and TTL; it does not overwrite the primary record's original comment or enable proxying.

IPv6 is separate: when IPv6 sync is enabled, the worker requires a matching member A and a verified public IPv6 reported by that same installation before publishing its AAAA. Without that evidence it cannot create an AAAA in place of a missing one; A does not require IPv6. No record is adopted by IP. Other members' IDs, contents, remarks and TTL must survive publication readback. The original grant can still update only its original record. Provider confirmation is not proof that all recursive resolvers have expired their caches.

If a create reply is lost, the intent remains pending. Do not clear the ledger or blindly retry: a matching address alone cannot prove ownership. A lost update can be recovered by reading the known ID. A missing, extra or changed record stops publication; no unrelated record is repaired or deleted. Removing a service scope stops new child DNS writes; retain the ledger and existing records. Do not roll back to the single-record-only worker while sibling records remain.
