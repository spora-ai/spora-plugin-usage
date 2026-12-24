<?php

declare(strict_types=1);

namespace Spora\Plugins\Usage\ValueObjects;

/** Price per minute for one speech provider/model pair. */
final readonly class SpeechPrice
{
    public function __construct(public float $minutePrice) {}

    /** Charge proportional to duration, without rounding each partial minute up. */
    public function creditsFor(float $durationMs): float
    {
        return CreditAmount::round(max(0.0, $durationMs) / 60_000 * $this->minutePrice);
    }
}
