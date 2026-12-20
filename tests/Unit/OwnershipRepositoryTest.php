<?php

namespace Webrek\Idempotency\Tests\Unit;

use Webrek\Idempotency\Repositories\CacheRepository;
use Webrek\Idempotency\StoredResponse;
use Webrek\Idempotency\Tests\TestCase;

class OwnershipRepositoryTest extends TestCase
{
    private function repository(): CacheRepository
    {
        return new CacheRepository($this->app['cache'], 'array', 'owner-test:');
    }

    public function test_unresolved_owner_does_not_expire_automatically(): void
    {
        $repository = $this->repository();
        $owner = $repository->claim('key', 'fingerprint');
        $this->assertNotNull($owner);
        $this->travel(2)->days();
        $this->assertSame($owner, $repository->pending('key')->owner);
        $this->assertNull($repository->claim('key', 'fingerprint'));
    }

    public function test_stale_owner_cannot_cancel_or_complete_a_new_execution(): void
    {
        $repository = $this->repository();
        $old = $repository->claim('key', 'fp');
        $this->assertTrue($repository->cancel('key', $old));
        $current = $repository->claim('key', 'fp');
        $this->assertNotSame($old, $current);

        $this->assertFalse($repository->cancel('key', $old));
        $this->assertFalse($repository->complete('key', $old, new StoredResponse(201, 'old', [], 'fp'), 60));
        $this->assertSame($current, $repository->pending('key')->owner);
        $this->assertNull($repository->get('key'));

        $this->assertTrue($repository->complete('key', $current, new StoredResponse(201, 'current', [], 'fp'), 60));
        $this->assertNull($repository->pending('key'));
        $this->assertSame('current', $repository->get('key')->body);
        $this->assertFalse($repository->cancel('key', $current));
    }

    public function test_response_ttl_allows_a_new_operation_only_after_completion_expires(): void
    {
        $repository = $this->repository();
        $owner = $repository->claim('key', 'fp');
        $repository->complete('key', $owner, new StoredResponse(201, 'done', [], 'fp'), 1);
        $this->assertNull($repository->claim('key', 'fp'));
        $this->travel(2)->seconds();
        $this->assertNotNull($repository->claim('key', 'fp'));
    }
}
