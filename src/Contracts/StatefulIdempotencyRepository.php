<?php

namespace Webrek\Idempotency\Contracts;

use Webrek\Idempotency\InProgressRequest;
use Webrek\Idempotency\StoredResponse;

/** Optional extension for repositories that persist execution ownership. */
interface StatefulIdempotencyRepository extends IdempotencyRepository
{
    public function pending(string $key): ?InProgressRequest;

    /** Claim an absent key; return its owner token, or null if already occupied. */
    public function claim(string $key, string $fingerprint): ?string;

    /** Complete only if this operation still owns the pending record. */
    public function complete(string $key, string $owner, StoredResponse $response, int $ttl): bool;

    /** Cancel only the supplied owner. Never use this to interrupt a live worker. */
    public function cancel(string $key, string $owner): bool;
}
