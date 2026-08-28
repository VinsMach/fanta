<?php

namespace App\Advisor;

final class AuctionConflictException extends \RuntimeException
{
    /**
     * @param  array{state: array<string, mixed>, revision: int, updated_at: ?string, user: ?string}  $snapshot
     */
    public function __construct(
        public readonly array $snapshot,
        string $message = 'Lo stato dell\'asta è cambiato.',
    ) {
        parent::__construct($message);
    }
}
