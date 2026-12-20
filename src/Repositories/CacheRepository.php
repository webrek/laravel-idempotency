<?php

namespace Webrek\Idempotency\Repositories;

use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as Cache;
use RuntimeException;
use Webrek\Idempotency\Contracts\StatefulIdempotencyRepository;
use Webrek\Idempotency\InProgressRequest;
use Webrek\Idempotency\StoredResponse;

class CacheRepository implements StatefulIdempotencyRepository
{
    public function __construct(
        protected Factory $cache,
        protected ?string $store,
        protected string $prefix,
    ) {}

    public function get(string $key): ?StoredResponse
    {
        $raw = $this->store()->get($this->prefix . $key);

        return is_array($raw) ? StoredResponse::fromArray($raw) : null;
    }

    public function put(string $key, StoredResponse $response, int $ttl): void
    {
        if ($this->store()->put($this->prefix . $key, $response->toArray(), $ttl) === false) {
            throw new RuntimeException('The idempotency response could not be persisted.');
        }
    }

    public function forget(string $key): void
    {
        // Administrative reset: reconcile/stop the original operation first.
        $this->withStateLock($key, function () use ($key): void {
            $this->store()->forget($this->prefix . $key);
            $this->store()->forget($this->pendingKey($key));
        });
    }

    public function pending(string $key): ?InProgressRequest
    {
        $raw = $this->store()->get($this->pendingKey($key));
        if ($raw === null) {
            return null;
        }
        if (! is_array($raw) || ! is_string($raw['owner'] ?? null)
            || ! is_string($raw['fingerprint'] ?? null) || ! is_int($raw['started_at'] ?? null)) {
            throw new RuntimeException('The idempotency ownership record is invalid.');
        }

        return new InProgressRequest($raw['owner'], $raw['fingerprint'], $raw['started_at']);
    }

    public function claim(string $key, string $fingerprint): ?string
    {
        return $this->withStateLock($key, function () use ($key, $fingerprint): ?string {
            if ($this->get($key) !== null || $this->pending($key) !== null) {
                return null;
            }

            $pending = new InProgressRequest(bin2hex(random_bytes(16)), $fingerprint, time());
            // No automatic expiry: an expired request lock cannot tell a slow
            // live worker from a dead worker. Recovery requires reconciliation.
            if ($this->store()->forever($this->pendingKey($key), $pending->toArray()) === false) {
                throw new RuntimeException('The idempotency ownership record could not be persisted.');
            }

            return $pending->owner;
        });
    }

    public function complete(string $key, string $owner, StoredResponse $response, int $ttl): bool
    {
        return $this->withStateLock($key, function () use ($key, $owner, $response, $ttl): bool {
            if (! $this->owns($key, $owner)) {
                return false;
            }
            $this->put($key, $response, $ttl);
            $this->removePending($key);

            return true;
        });
    }

    public function cancel(string $key, string $owner): bool
    {
        return $this->withStateLock($key, function () use ($key, $owner): bool {
            if (! $this->owns($key, $owner)) {
                return false;
            }
            $this->removePending($key);

            return true;
        });
    }

    protected function owns(string $key, string $owner): bool
    {
        $pending = $this->pending($key);

        return $pending !== null && hash_equals($pending->owner, $owner);
    }

    protected function pendingKey(string $key): string
    {
        return $this->prefix . $key . ':pending';
    }

    protected function removePending(string $key): void
    {
        if ($this->store()->forget($this->pendingKey($key)) === false) {
            throw new RuntimeException('The idempotency ownership record could not be removed.');
        }
    }

    protected function withStateLock(string $key, callable $callback): mixed
    {
        // Only short cache operations run under this lock, never application code.
        return $this->lock($key . ':state', 30)->block(5, $callback);
    }

    public function lock(string $key, int $seconds): Lock
    {
        $store = $this->store()->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException(sprintf(
                'The [%s] cache store does not support the atomic locks idempotency requires.',
                $this->store ?? 'default',
            ));
        }

        return $store->lock($this->prefix . $key . ':lock', $seconds);
    }

    protected function store(): Cache
    {
        return $this->cache->store($this->store);
    }
}
