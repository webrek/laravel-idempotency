<?php

namespace Webrek\Idempotency\Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use Webrek\Idempotency\Repositories\CacheRepository;
use Webrek\Idempotency\StoredResponse;
use Webrek\Idempotency\Tests\TestCase;

class SharedOwnershipTest extends TestCase
{
    public function test_an_independent_worker_cannot_claim_a_slow_operation_after_its_lock_expires(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Independent worker regression requires pcntl.');
        }
        $directory = sys_get_temp_dir() . '/idempotency-owner-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700, true);
        config(['cache.stores.shared-owner' => ['driver' => 'file', 'path' => $directory]]);
        $repository = new CacheRepository($this->app['cache'], 'shared-owner', 'fixture:');
        $lock = $repository->lock('slow', 1);
        $this->assertTrue($lock->get());
        $owner = $repository->claim('slow', 'fp');

        try {
            $pid = pcntl_fork();
            if ($pid === -1) {
                $this->fail('Unable to start the independent worker.');
            }
            if ($pid === 0) {
                sleep(2);
                $secondLock = $repository->lock('slow', 1);
                $acquired = $secondLock->get();
                $secondOwner = $repository->claim('slow', 'fp');
                file_put_contents($directory . '/result.json', json_encode([$acquired, $secondOwner]));
                if ($acquired) {
                    $secondLock->release();
                }
                exit(0);
            }
            pcntl_waitpid($pid, $status);
            $this->assertSame(0, pcntl_wexitstatus($status));
            $this->assertSame([true, null], json_decode(file_get_contents($directory . '/result.json'), true));
            $this->assertTrue($repository->complete('slow', $owner, new StoredResponse(201, 'done', [], 'fp'), 60));
            $this->assertSame('done', $repository->get('slow')->body);
        } finally {
            $lock->release();
            (new Filesystem)->deleteDirectory($directory);
        }
    }
}
