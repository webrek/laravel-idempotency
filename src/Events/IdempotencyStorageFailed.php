<?php

namespace Webrek\Idempotency\Events;

use Illuminate\Http\Request;
use Throwable;

/**
 * Fired when the store could not be written after the request already ran:
 * either persisting the response ("put") or releasing the key's lock
 * ("release") threw. The fresh response is still returned to the client, the
 * exception is reported. Stateful repositories retain unresolved ownership
 * after a failed completion, so retries remain blocked pending reconciliation.
 * Legacy repositories may instead execute the retry again.
 */
class IdempotencyStorageFailed
{
    /**
     * @param  'put'|'release'|'cancel'  $operation
     */
    public function __construct(
        public readonly string $operation,
        public readonly string $key,
        public readonly Request $request,
        public readonly Throwable $exception,
    ) {}
}
