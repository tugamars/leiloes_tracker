<?php

namespace App\Collector;

use RuntimeException;

final class SourceFailure extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly ?int $status = null,
        public readonly int $retryAfter = 0,
    ) {
        parent::__construct($reason);
    }

    public function unconfirmed(): bool
    {
        return $this->status === 404 || $this->reason === 'envelope';
    }
}
