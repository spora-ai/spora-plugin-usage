<?php

declare(strict_types=1);

namespace Spora\Plugins\Usage\ValueObjects;

use Spora\Metering\LlmUsage;

/**
 * What one model costs.
 *
 * The three rates are per token. A model has no per-call rate: the price
 * book carries a `call_price` column for tools, and the API contract marks
 * it as tools-only.
 */
final readonly class LlmPrice
{
    public function __construct(
        public float $inputPrice,
        public float $outputPrice,
        public float $cachedPrice,
    ) {}

    /**
     * What one provider request costs.
     *
     * Anthropic reports cache reads and writes outside the input count.
     * Other providers include cache tokens in input. Cache writes use the
     * ordinary input rate until a separate write price is configured.
     */
    public function creditsFor(LlmUsage $usage): float
    {
        $anthropic = $usage->usage->provider === 'anthropic';
        $cached = $anthropic ? $usage->usage->cacheReadTokens : min($usage->cachedTokens(), $usage->inputTokens());
        $input = $anthropic
            ? $usage->inputTokens() + $usage->usage->cacheCreationTokens
            : max(0, $usage->inputTokens() - $cached);

        return CreditAmount::round(
            $input * $this->inputPrice
            + $cached * $this->cachedPrice
            + $usage->outputTokens() * $this->outputPrice,
        );
    }
}
