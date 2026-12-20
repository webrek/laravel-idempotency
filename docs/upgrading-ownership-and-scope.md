# Ownership and scope upgrade

## Deployment and key migration

Storage keys now include a format version, request origin (scheme, host and port),
optional trusted tenant scope, and the existing authenticated user class/ID.
Unscoped old cache entries are not silently reused because they can belong to a
different origin or tenant. Coordinate the deployment: drain in-flight requests
and the relevant replay window, or migrate records only when the application can
unambiguously assign their origin and tenant. Running old and new versions
against the same logical operation without that plan may execute it again.

Configure trusted hosts/proxies so origin is stable. If tenants share an origin
and are selected by server-side context, configure `idempotency.scope_resolver`
with a callable accepting the request and returning an opaque string/integer
tenant ID. The resolver runs on each request, including persistent workers.
Authenticate, authorize and resolve the tenant before idempotency middleware.
Do not use an unvalidated header as authorization context. Separate store/prefix
deployments remain supported; changing a captured singleton prefix between
requests is not a tenant resolver.

## Execution state

The default CacheRepository implements the new optional
`StatefulIdempotencyRepository` contract. A request creates a pending record with
an owner token before executing application code. The marker has no automatic
expiry. A retry cannot execute solely because the request lock expired. Completion
and cancellation compare the owner under a short state mutex; stale owners cannot
overwrite or cancel a replacement owner's record. No backend-independent
exactly-once guarantee is made.

An ordinary non-cacheable response or escaping exception cancels that request's
own pending record so the documented retry behavior remains. The application is
responsible for rollback/deduplication of partial effects. A failed completed
response write, including a cache `put()` that returns `false`, reports
`IdempotencyStorageFailed` and leaves unresolved ownership blocked. It does not
turn a successful action into an HTTP 500. Cached completed responses still expire
according to the configured response TTL.

`IdempotencyRepository` itself is unchanged for custom integrations. Repositories
that only implement that interface retain lock-only behavior and its lease
limitation. Implement the stateful extension to adopt ownership. Do not wrap a
stateful repository in an old-interface decorator and assume ownership remains
enabled: expose and delegate the new interface too.

## Recovery after a worker crash

There is deliberately no public reset endpoint and no automatic age-based retry.
A slow worker and a dead worker cannot be distinguished from the lock's age alone.

1. Identify the original operation and stop or positively establish the death of
   its worker. Reconcile whether its business effect committed.
2. Obtain the key with `EnsureIdempotency::storageKeyFor($request, $key)` using the
   same validated origin, principal and tenant context. Inspect `pending($key)`
   through trusted operational tooling. Do not expose owner tokens to clients.
3. If the effect committed, complete the current owner with the authoritative
   response. If it definitely did not commit and cannot resume, use
   `cancel($key, $owner)` and allow a retry. A mismatched owner returns false.

`forget()` remains an administrative reset for backward compatibility. It clears
response and ownership and therefore requires the same reconciliation; it must
not be used to interrupt a live request. No compensating application rollback is
performed by the package.

Use a shared persistent store with reliable atomic locks, configure bounded cache
operation timeouts, and keep ownership records from being evicted. Cache loss,
coordinator lease failure, manual resets and effects outside a transaction remain
outside the guarantee. For irreversible effects, use a durable operation ID/unique
constraint or the downstream service's established idempotency facility in the
same business transaction.
