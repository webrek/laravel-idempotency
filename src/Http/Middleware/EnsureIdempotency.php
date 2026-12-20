<?php

namespace Webrek\Idempotency\Http\Middleware;

use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;
use Webrek\Idempotency\Contracts\IdempotencyRepository;
use Webrek\Idempotency\Contracts\StatefulIdempotencyRepository;
use Webrek\Idempotency\Events\IdempotencyStorageFailed;
use Webrek\Idempotency\Events\IdempotentReplay;
use Webrek\Idempotency\Exceptions\ConcurrentRequestException;
use Webrek\Idempotency\Exceptions\IdempotencyConflictException;
use Webrek\Idempotency\Exceptions\InvalidIdempotencyKeyException;
use Webrek\Idempotency\Exceptions\MissingIdempotencyKeyException;
use Webrek\Idempotency\StoredResponse;
use Webrek\Idempotency\Support\FlashData;

/**
 * Replays the original response for a repeated Idempotency-Key instead of
 * executing the request twice, and serialises concurrent requests that share
 * a key. Persistent ownership prevents a slow action from being repeated merely
 * because its request lock expired; application effects still need transactional
 * uniqueness when retries after failures or cache loss must be safe.
 */
class EnsureIdempotency
{
    /**
     * How often a waiting request re-checks the store while
     * `wait_for_completion` is in effect.
     */
    protected const POLL_INTERVAL_MICROSECONDS = 100_000;

    public function __construct(
        protected IdempotencyRepository $repository,
        protected Config $config,
        protected Dispatcher $events,
        protected ExceptionHandler $exceptions,
        protected Redirector $redirector,
        protected Translator $translator,
    ) {}

    public function handle(Request $request, Closure $next, string ...$options): Response
    {
        ['ttl' => $routeTtl, 'required' => $required] = $this->parseOptions($options);

        if (! $this->guards($request)) {
            return $next($request);
        }

        try {
            $key = $this->resolveKey($request);
        } catch (InvalidIdempotencyKeyException $e) {
            return $this->reject($e, $request);
        }

        if ($key === null) {
            if ($required || $this->config('require_key', false)) {
                return $this->reject(new MissingIdempotencyKeyException($this->config('header', 'Idempotency-Key')), $request);
            }

            return $next($request);
        }

        $ttl = $this->assertPositiveSetting('idempotency.ttl', $routeTtl ?? (int) $this->config('ttl', 86400));
        $lockTimeout = $this->assertPositiveSetting('idempotency.lock_timeout', (int) $this->config('lock_timeout', 10));

        $cacheKey = $this->cacheKey($request, $key);
        $fingerprint = $this->fingerprint($request);

        if ($stored = $this->repository->get($cacheKey)) {
            return $this->replay($stored, $fingerprint, $request, $key);
        }

        $lock = $this->repository->lock($cacheKey, $lockTimeout);
        $waitDeadline = microtime(true) + max(0, (int) $this->config('wait_for_completion', 0));

        if (! $lock->get()) {
            $outcome = $this->awaitCompletion($cacheKey, $lock);

            if ($outcome instanceof StoredResponse) {
                return $this->replay($outcome, $fingerprint, $request, $key);
            }

            if ($outcome === false) {
                return $this->reject(new ConcurrentRequestException, $request);
            }
        }

        try {
            // Another request may have completed between our first read and
            // acquiring the lock; re-check before doing the work again.
            if ($stored = $this->repository->get($cacheKey)) {
                return $this->replay($stored, $fingerprint, $request, $key);
            }

            $owner = null;
            if ($this->repository instanceof StatefulIdempotencyRepository) {
                try {
                    $claim = $this->claimState($cacheKey, $fingerprint, $waitDeadline);
                } catch (IdempotencyConflictException $e) {
                    return $this->reject($e, $request);
                }
                if ($claim instanceof StoredResponse) {
                    return $this->replay($claim, $fingerprint, $request, $key);
                }
                if ($claim === null) {
                    return $this->reject(new ConcurrentRequestException, $request);
                }
                $owner = $claim;
            }

            try {
                $response = $next($request);
            } catch (Throwable $e) {
                $this->cancelOwnedState($cacheKey, $owner, $request, $key);
                throw $e;
            }

            if ($this->isCacheable($response)) {
                if ($owner === null) {
                    $this->store($cacheKey, $response, $fingerprint, $ttl, $request, $key);
                } else {
                    $this->completeOwnedState($cacheKey, $owner, $response, $fingerprint, $ttl, $request, $key);
                }
            } else {
                $this->cancelOwnedState($cacheKey, $owner, $request, $key);
            }

            return $this->mark($response, replayed: false);
        } finally {
            $this->release($lock, $request, $key);
        }
    }

    protected function claimState(string $cacheKey, string $fingerprint, float $deadline): string|StoredResponse|null
    {
        if (! $this->repository instanceof StatefulIdempotencyRepository) {
            throw new \LogicException('Execution ownership requires a stateful repository.');
        }
        do {
            if ($stored = $this->repository->get($cacheKey)) {
                return $stored;
            }
            $pending = $this->repository->pending($cacheKey);
            if ($pending !== null && ! hash_equals($pending->fingerprint, $fingerprint)) {
                throw new IdempotencyConflictException;
            }
            if ($pending === null && ($owner = $this->repository->claim($cacheKey, $fingerprint)) !== null) {
                return $owner;
            }
            if (microtime(true) >= $deadline) {
                return null;
            }
            usleep(self::POLL_INTERVAL_MICROSECONDS);
        } while (true);
    }

    protected function completeOwnedState(string $cacheKey, string $owner, Response $response, string $fingerprint, int $ttl, Request $request, string $key): void
    {
        try {
            if (! $this->repository instanceof StatefulIdempotencyRepository
                || ! $this->repository->complete($cacheKey, $owner, StoredResponse::capture($response, $fingerprint, $this->persistedHeaders(), $this->flash($request)), $ttl)) {
                throw new RuntimeException('The idempotency operation no longer owns its execution record.');
            }
        } catch (Throwable $e) {
            // Keep the marker on storage failure: a retry must not repeat an
            // already executed effect simply because its response was not saved.
            $this->reportStorageFailure('put', $e, $request, $key);
        }
    }

    protected function cancelOwnedState(string $cacheKey, ?string $owner, Request $request, string $key): void
    {
        if ($owner === null || ! $this->repository instanceof StatefulIdempotencyRepository) {
            return;
        }
        try {
            if (! $this->repository->cancel($cacheKey, $owner)) {
                throw new RuntimeException('The idempotency operation no longer owns its execution record.');
            }
        } catch (Throwable $e) {
            $this->reportStorageFailure('cancel', $e, $request, $key);
        }
    }

    /**
     * The key's lock is held by another request. When `wait_for_completion`
     * allows, poll for up to that many seconds and hand back the stored
     * response as soon as the original completes — a replay never needs the
     * lock, so concurrent waiters do not queue behind each other. Returns true
     * if the lock frees up with nothing stored (the original failed and may be
     * retried by this request), or false on timeout.
     */
    protected function awaitCompletion(string $cacheKey, Lock $lock): StoredResponse|bool
    {
        $wait = (int) $this->config('wait_for_completion', 0);

        if ($wait < 1) {
            return false;
        }

        $deadline = microtime(true) + $wait;

        do {
            usleep(self::POLL_INTERVAL_MICROSECONDS);

            if ($stored = $this->repository->get($cacheKey)) {
                return $stored;
            }

            if ($lock->get()) {
                return true;
            }
        } while (microtime(true) < $deadline);

        return false;
    }

    /**
     * Persist the response for replay. The request has already run by now, so
     * a store failure must not turn a successful execution into a 500 the
     * client would retry: report it and hand back the fresh response instead.
     */
    protected function store(string $cacheKey, Response $response, string $fingerprint, int $ttl, Request $request, string $key): void
    {
        try {
            $this->repository->put(
                $cacheKey,
                StoredResponse::capture($response, $fingerprint, $this->persistedHeaders(), $this->flash($request)),
                $ttl,
            );
        } catch (Throwable $e) {
            $this->reportStorageFailure('put', $e, $request, $key);
        }
    }

    /**
     * Capture the session flash data set while the request just executed, so
     * a later replay can re-flash it. Without this, a replayed redirect is
     * "the next request" from the session's point of view: it ages the
     * original flash away instead of showing it again. Error bags are packed
     * to plain arrays so the value survives stores that refuse to unserialise
     * objects.
     *
     * @return array<string, mixed>
     */
    protected function flash(Request $request): array
    {
        if (! $this->config('replay_flash', true) || ! $request->hasSession()) {
            return [];
        }

        $session = $request->session();

        /** @var list<int|string> $keys */
        $keys = (array) $session->get('_flash.new', []);

        $flash = [];

        foreach ($keys as $flashKey) {
            $flash[(string) $flashKey] = $session->get((string) $flashKey);
        }

        return FlashData::pack($flash);
    }

    /**
     * Release the key's lock. The lock expires on its own, so a failure here
     * is reported rather than allowed to mask the response being returned.
     */
    protected function release(Lock $lock, Request $request, string $key): void
    {
        try {
            $lock->release();
        } catch (Throwable $e) {
            $this->reportStorageFailure('release', $e, $request, $key);
        }
    }

    /**
     * @param  'put'|'release'|'cancel'  $operation
     */
    protected function reportStorageFailure(string $operation, Throwable $e, Request $request, string $key): void
    {
        $this->exceptions->report($e);
        $this->events->dispatch(new IdempotencyStorageFailed($operation, $key, $request, $e));
    }

    /**
     * Parse the loosely-typed middleware options into a TTL override and the
     * "required" flag. Each option is either a positive integer string (a
     * per-route TTL in seconds) or the literal "required"; empty strings are
     * ignored so `idempotency:,required` also works.
     *
     * @param  array<int, string>  $options
     * @return array{ttl: int|null, required: bool}
     */
    protected function parseOptions(array $options): array
    {
        $ttl = null;
        $required = false;

        foreach ($options as $option) {
            if ($option === '') {
                continue;
            }

            if ($option === 'required') {
                $required = true;

                continue;
            }

            if (ctype_digit($option) && (int) $option >= 1) {
                $ttl = (int) $option;

                continue;
            }

            throw new InvalidArgumentException(sprintf(
                'Invalid "idempotency" middleware option "%s"; expected a positive integer TTL or "required".',
                $option,
            ));
        }

        return ['ttl' => $ttl, 'required' => $required];
    }

    protected function assertPositiveSetting(string $name, int $value): int
    {
        if ($value < 1) {
            throw new InvalidArgumentException("{$name} must be a positive number of seconds, got {$value}.");
        }

        return $value;
    }

    protected function guards(Request $request): bool
    {
        $methods = array_map('strtoupper', (array) $this->config('methods', []));

        return in_array($request->getMethod(), $methods, true);
    }

    protected function resolveKey(Request $request): ?string
    {
        $value = $request->headers->get($this->config('header', 'Idempotency-Key'));
        $value = is_string($value) ? trim($value) : '';

        if ($value === '') {
            $value = $this->resolveKeyFromInput($request);
        }

        if ($value === '') {
            return null;
        }

        $max = (int) $this->config('max_key_length', 255);

        if (mb_strlen($value) > $max) {
            throw new InvalidIdempotencyKeyException("The idempotency key may not be longer than {$max} characters.");
        }

        return $value;
    }

    /**
     * Fall back to a hidden form field — rendered by `@idempotencyKey` —
     * when the header is absent or blank, so a classic HTML form submission,
     * which cannot send a custom header, can still opt in.
     */
    protected function resolveKeyFromInput(Request $request): string
    {
        $input = $this->config('input', '_idempotency_key');

        if (! is_string($input)) {
            return '';
        }

        $value = $request->input($input);

        return is_string($value) ? trim($value) : '';
    }

    protected function cacheKey(Request $request, string $key): string
    {
        $resolver = $this->config('scope_resolver');
        if ($resolver !== null && ! is_callable($resolver)) {
            throw new InvalidArgumentException('idempotency.scope_resolver must be callable or null.');
        }
        $scope = $resolver === null ? null : $resolver($request);
        if ($scope !== null && ! is_string($scope) && ! is_int($scope)) {
            throw new InvalidArgumentException('The idempotency scope resolver must return a string, integer or null.');
        }
        $parts = ['format2', $request->getSchemeAndHttpHost(), $scope, 'k:' . hash('sha256', $key)];

        if ($this->config('scope_by_user', true) && ($user = $request->user()) !== null) {
            $parts[] = 'u:' . $user::class . ':' . $user->getAuthIdentifier();
        }

        return hash('sha256', serialize($parts));
    }

    /** Resolve a storage key for trusted operational tooling and custom repositories. */
    public function storageKeyFor(Request $request, string $key): string
    {
        return $this->cacheKey($request, $key);
    }

    protected function fingerprint(Request $request): string
    {
        return hash('sha256', implode('|', [
            $request->getMethod(),
            $request->getRequestUri(),
            $this->fingerprintBody($request),
        ]));
    }

    protected function fingerprintBody(Request $request): string
    {
        $raw = $request->getContent();

        if ($raw !== '') {
            return $raw;
        }

        $body = json_encode($this->normalise($request->request->all()));
        $body = $body === false ? '' : $body;

        foreach ($this->fingerprintFiles($request) as $path => $file) {
            $body .= sprintf(
                '|f:%s:%s:%d:%s',
                $path,
                $file->getClientOriginalName(),
                (int) $file->getSize(),
                $this->fileHash($file),
            );
        }

        return $body;
    }

    /**
     * Flatten every uploaded file into a dot-path-keyed, deterministically
     * ordered list so the fingerprint does not depend on submission order.
     *
     * @return array<string, UploadedFile>
     */
    protected function fingerprintFiles(Request $request): array
    {
        $files = $this->flattenFiles($request->allFiles());

        ksort($files);

        return $files;
    }

    /**
     * @param  array<array-key, mixed>  $files
     * @return array<string, UploadedFile>
     */
    protected function flattenFiles(array $files, string $prefix = ''): array
    {
        $flat = [];

        foreach ($files as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;

            if ($value instanceof UploadedFile) {
                $flat[$path] = $value;

                continue;
            }

            if (is_array($value)) {
                $flat += $this->flattenFiles($value, $path);
            }
        }

        return $flat;
    }

    protected function fileHash(UploadedFile $file): string
    {
        $path = $file->getRealPath();

        if ($path === false || ! is_readable($path)) {
            return 'unreadable';
        }

        $hash = hash_file('sha256', $path);

        return $hash === false ? 'unreadable' : $hash;
    }

    /**
     * Recursively ksort an array so its serialisation does not depend on the
     * order fields were submitted in.
     *
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    protected function normalise(array $input): array
    {
        foreach ($input as $key => $value) {
            if (is_array($value)) {
                $input[$key] = $this->normalise($value);
            }
        }

        ksort($input);

        return $input;
    }

    protected function replay(StoredResponse $stored, string $fingerprint, Request $request, string $key): Response
    {
        if (! hash_equals($stored->fingerprint, $fingerprint)) {
            return $this->reject(new IdempotencyConflictException, $request);
        }

        $this->events->dispatch(new IdempotentReplay($key, $request, $stored));

        if ($this->config('replay_flash', true) && $request->hasSession()) {
            $session = $request->session();

            foreach (FlashData::unpack($stored->flash) as $flashKey => $value) {
                $session->flash($flashKey, $value);
            }
        }

        return $this->mark($stored->toResponse(), replayed: true);
    }

    /**
     * Reject a client-facing error. A browser submitting a classic HTML form
     * cannot make sense of a bare JSON error body, so — when the request
     * carries a session and is not expecting JSON — redirect back with the
     * input re-flashed and a translated message instead of throwing.
     */
    protected function reject(HttpException $e, Request $request): Response
    {
        if (! $this->redirectsBack($request)) {
            throw $e;
        }

        return $this->redirector->back()
            ->withInput($request->except($this->dontFlash()))
            ->withErrors([(string) $this->config('error_key', 'idempotency') => $this->message($e)]);
    }

    protected function redirectsBack(Request $request): bool
    {
        return (bool) $this->config('redirect_back', true) && $request->hasSession() && ! $request->expectsJson();
    }

    /**
     * @return list<string>
     */
    protected function dontFlash(): array
    {
        $fields = ['password', 'password_confirmation', 'current_password'];

        $input = $this->config('input', '_idempotency_key');

        if (is_string($input) && $input !== '') {
            $fields[] = $input;
        }

        return $fields;
    }

    protected function message(HttpException $e): string
    {
        $key = match ($e::class) {
            ConcurrentRequestException::class => 'in_progress',
            IdempotencyConflictException::class => 'conflict',
            MissingIdempotencyKeyException::class => 'missing_key',
            InvalidIdempotencyKeyException::class => 'invalid_key',
            default => null,
        };

        if ($key === null) {
            return $e->getMessage();
        }

        return (string) $this->translator->get("idempotency::messages.{$key}");
    }

    protected function isCacheable(Response $response): bool
    {
        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            return false;
        }

        $maxBodySize = (int) $this->config('max_body_size', 0);

        if ($maxBodySize > 0 && strlen((string) $response->getContent()) > $maxBodySize) {
            return false;
        }

        $codes = $this->config('replay_status_codes');

        if (is_array($codes) && $codes !== []) {
            return in_array($response->getStatusCode(), $codes, true);
        }

        $neverReplay = (array) $this->config('never_replay_status_codes', [408, 425, 429]);

        return $response->getStatusCode() < 500 && ! in_array($response->getStatusCode(), $neverReplay, true);
    }

    /**
     * @return list<string>
     */
    protected function persistedHeaders(): array
    {
        /** @var list<string> $configured */
        $configured = (array) $this->config('persist_headers', []);

        return array_values(array_unique(array_merge($configured, ['Location'])));
    }

    protected function mark(Response $response, bool $replayed): Response
    {
        $response->headers->set($this->config('replay_header', 'Idempotency-Replayed'), $replayed ? 'true' : 'false');

        return $response;
    }

    protected function config(string $key, mixed $default = null): mixed
    {
        return $this->config->get("idempotency.{$key}", $default);
    }
}
