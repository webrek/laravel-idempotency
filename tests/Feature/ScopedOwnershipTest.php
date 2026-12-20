<?php

namespace Webrek\Idempotency\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Cache\ArrayStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Webrek\Idempotency\Contracts\IdempotencyRepository;
use Webrek\Idempotency\Events\IdempotencyStorageFailed;
use Webrek\Idempotency\Exceptions\ConcurrentRequestException;
use Webrek\Idempotency\Http\Middleware\EnsureIdempotency;
use Webrek\Idempotency\Repositories\CacheRepository;
use Webrek\Idempotency\Tests\Support\Counter;
use Webrek\Idempotency\Tests\TestCase;

class ScopedOwnershipTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->middleware('idempotency')->post('/orders', fn (Request $request) => response()->json([
            'id' => Counter::next(), 'host' => $request->getHost(),
        ], 201));
    }

    public function test_same_user_and_key_are_separate_for_distinct_origins(): void
    {
        $this->actingAs(new GenericUser(['id' => 42]));
        $this->postJson('https://a.example.test/orders', ['item' => 'A'], ['Idempotency-Key' => 'same'])
            ->assertCreated()->assertJson(['id' => 1, 'host' => 'a.example.test']);
        $this->postJson('https://b.example.test/orders', ['item' => 'A'], ['Idempotency-Key' => 'same'])
            ->assertCreated()->assertJson(['id' => 2, 'host' => 'b.example.test']);
        $this->postJson('https://a.example.test/orders', ['item' => 'A'], ['Idempotency-Key' => 'same'])
            ->assertCreated()->assertJson(['id' => 1])->assertHeader('Idempotency-Replayed', 'true');
    }

    public function test_trusted_tenant_scope_is_resolved_for_each_request(): void
    {
        $tenant = 'a';
        config(['idempotency.scope_resolver' => function () use (&$tenant) {
            return $tenant;
        }]);
        $this->postJson('/orders', [], ['Idempotency-Key' => 'same'])->assertJson(['id' => 1]);
        $tenant = 'b';
        $this->postJson('/orders', [], ['Idempotency-Key' => 'same'])->assertJson(['id' => 2]);
        $tenant = 'a';
        $this->postJson('/orders', [], ['Idempotency-Key' => 'same'])
            ->assertJson(['id' => 1])->assertHeader('Idempotency-Replayed', 'true');
    }

    public function test_expired_request_lock_does_not_allow_a_running_action_to_execute_again(): void
    {
        config(['idempotency.lock_timeout' => 1]);
        $request = Request::create('http://localhost/orders', 'POST', ['item' => 'A']);
        $request->headers->set('Idempotency-Key', 'slow');
        $middleware = $this->app->make(EnsureIdempotency::class);
        $executions = 0;

        $response = $middleware->handle($request, function () use ($request, &$executions) {
            $executions++;
            $this->travel(2)->seconds();
            try {
                $this->app->make(EnsureIdempotency::class)->handle(clone $request, function () use (&$executions) {
                    $executions++;

                    return response()->json(['duplicate' => true]);
                });
                $this->fail('The duplicate must remain blocked after the request lock expires.');
            } catch (ConcurrentRequestException $e) {
                $this->assertSame(409, $e->getStatusCode());
            }

            return response()->json(['created' => true], 201);
        });

        $this->assertSame(1, $executions);
        $this->assertSame(201, $response->getStatusCode());
        $replay = $middleware->handle(clone $request, fn () => $this->fail('A completed operation must replay.'));
        $this->assertSame('true', $replay->headers->get('Idempotency-Replayed'));
    }

    public function test_false_response_write_is_reported_and_ownership_blocks_a_retry(): void
    {
        config(['cache.stores.failed-response' => ['driver' => 'failed-response']]);
        $this->app['cache']->extend('failed-response', fn () => $this->app['cache']->repository(new class extends ArrayStore
        {
            public function put($key, $value, $seconds)
            {
                return is_array($value) && array_key_exists('status', $value)
                    ? false : parent::put($key, $value, $seconds);
            }
        }));
        $this->app->instance(IdempotencyRepository::class, new CacheRepository($this->app['cache'], 'failed-response', 'fixture:'));
        Exceptions::fake([RuntimeException::class]);
        Event::fake([IdempotencyStorageFailed::class]);

        $this->postJson('/orders', [], ['Idempotency-Key' => 'failed'])
            ->assertCreated()->assertJson(['id' => 1]);
        Event::assertDispatched(IdempotencyStorageFailed::class, fn (IdempotencyStorageFailed $event): bool => $event->operation === 'put');
        $this->postJson('/orders', [], ['Idempotency-Key' => 'failed'])->assertStatus(409);
        $this->assertSame(1, Counter::$count);
    }
}
