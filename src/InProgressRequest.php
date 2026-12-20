<?php

namespace Webrek\Idempotency;

final class InProgressRequest
{
    public function __construct(
        public readonly string $owner,
        public readonly string $fingerprint,
        public readonly int $startedAt,
    ) {}

    /** @return array{owner: string, fingerprint: string, started_at: int} */
    public function toArray(): array
    {
        return ['owner' => $this->owner, 'fingerprint' => $this->fingerprint, 'started_at' => $this->startedAt];
    }
}
