# Member A records for a managed failover service

The original handover is authority over one existing Aliyun RecordId. It does not authorize creating records. To publish inherited members, install the member A ledger migration and explicitly configure the service once on the worker. Use the same configuration on processes that promote accepted instances. The migration alone does not enable DNS writes.

`MACHINE_FAILOVER_MEMBER_A_SETS` is a JSON object keyed by **numeric service ID**, not by display name. Each value must exactly match these fields of the current managed binding pin: `set_id`, `set_revision`, `credential_id`, `credential_revision`, `hostname`, `ttl`, `id` (original provider RecordId, a string), and `member_id` (the anchor panel member ID). Example with fictitious identifiers:

```json
{"6":{"set_id":4,"set_revision":1,"credential_id":3,"credential_revision":2,"hostname":"edge.example.test","ttl":600,"id":"100","member_id":17}}
```

Default: no scopes. Do not copy fixture IDs or infer them from display names. The service auto switch, current admin, source identity, service revision and existing binding must still pass their checks. Changing the set or credential is not an implicit reauthorization. No global switch is enabled.

On the next service check an already accepted, enabled inherited member is eligible; new ones become eligible after acceptance. The worker verifies the distinct installation and provider resource, bootstrap receipt, three ordered reports and a reachable IPv4 probe. It adds one default A or updates that member's previously returned RecordId. There is no AAAA, delete, remark change, or adoption by IP. Other members' IDs, contents, remarks and TTL must survive provider readback. The original grant can still update only its original record. Provider confirmation is not proof that all recursive resolvers have expired their caches.

If a create reply is lost, the intent remains pending. Do not clear the ledger or blindly retry: a matching address alone cannot prove ownership. A lost update can be recovered by reading the known ID. A missing, extra or changed record stops publication; no unrelated record is repaired or deleted. Removing a service scope stops new child DNS writes; retain the ledger and existing records. Do not roll back to the single-record-only worker while sibling records remain.
