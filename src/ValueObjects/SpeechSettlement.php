<?php

declare(strict_types=1);

namespace Spora\Plugins\Usage\ValueObjects;

/** Values fixed under the owner's lock for one durable speech settlement. */
final readonly class SpeechSettlement
{
    /** @param list<\Spora\Plugins\Usage\Services\OwnerScope> $scopes */
    public function __construct(
        public ?float $durationMs,
        public float $credits,
        public bool $priced,
        public bool $billed,
        public array $scopes,
        public string $idempotencyKey,
    ) {}
}
