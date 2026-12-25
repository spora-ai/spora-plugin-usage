<?php

declare(strict_types=1);

namespace Spora\Plugins\Usage;

use Closure;
use Illuminate\Database\Capsule\Manager as Capsule;
use Psr\Log\LoggerInterface;
use Spora\Metering\LlmSubject;
use Spora\Metering\LlmUsage;
use Spora\Metering\MeteringContext;
use Spora\Metering\MeteringSubject;
use Spora\Metering\SpeechSubject;
use Spora\Metering\ToolSubject;
use Spora\Metering\ToolUsage;
use Spora\Metering\UsageDecision;
use Spora\Metering\UsageMeterInterface;
use Spora\Plugins\Usage\Services\ConfigurationScope;
use Spora\Plugins\Usage\Services\CreditService;
use Spora\Plugins\Usage\Services\InsufficientCreditsException;
use Spora\Plugins\Usage\Services\PriceBook;
use Spora\Plugins\Usage\Services\SpeechOperationIdMissingException;
use Spora\Plugins\Usage\Services\UsageAttribution;
use Spora\Plugins\Usage\Services\UsageLedger;
use Spora\Plugins\Usage\Services\UsageLimitService;
use Spora\Plugins\Usage\Services\UsageReservations;
use Spora\Plugins\Usage\ValueObjects\CreditAmount;
use Spora\Plugins\Usage\ValueObjects\LlmPrice;
use Spora\Plugins\Usage\ValueObjects\SpeechPrice;
use Spora\Plugins\Usage\ValueObjects\SpeechSettlement;
use Spora\Plugins\Usage\ValueObjects\ToolPrice;
use Throwable;
use WeakMap;

final class UsageMeter implements UsageMeterInterface
{
    public const RESERVES_POLICY_SPEECH = true;

    /** @var WeakMap<MeteringContext, array{LlmPrice|ToolPrice|null,?bool}> */
    private WeakMap $prices;

    /** @var WeakMap<MeteringContext, array{price: ?SpeechPrice}> */
    private WeakMap $speechPrices;

    private ?Closure $policy = null;

    public function __construct(
        private readonly UsageAttribution $attribution,
        private readonly UsageLimitService $limits,
        private readonly CreditService $credits,
        private readonly PriceBook $priceBook,
        private readonly UsageLedger $ledger,
        private readonly ConfigurationScope $scope,
        private readonly ?LoggerInterface $logger = null,
        private readonly UsageReservations $reservations = new UsageReservations(),
    ) {
        $this->prices = new WeakMap();
        $this->speechPrices = new WeakMap();
    }

    /**
     * An application may add stricter checks under the same owner locks.
     * With a policy installed a failed preflight must never authorize work.
     *
     * @param Closure(MeteringContext,MeteringSubject,array<string,int|float|null>):?UsageDecision $policy
     */
    public function setAdmissionPolicy(Closure $policy): void
    {
        $this->policy = $policy;
    }

    public function evaluate(MeteringContext $context, MeteringSubject $subject): ?UsageDecision
    {
        try {
            return Capsule::connection()->transaction(function () use ($context, $subject): ?UsageDecision {
                $this->reservations->lock($context);
                [$price, $billed] = $this->pricing($context, $subject);
                $quote = $this->quote($subject, $price, $billed);
                $decision = $this->checkOwners($context, $subject, $quote);
                if (!$decision?->isHard() && $this->policy !== null) {
                    $decision = ($this->policy)($context, $subject, $quote) ?? $decision;
                }
                if (!$decision?->isHard()) {
                    $this->reservations->hold($context, $subject, $quote);
                    $this->prices[$context] = [$price, $billed];
                }

                return $decision;
            }, 3);
        } catch (Throwable $e) {
            $this->logFailure('evaluate', $context, $subject->kind(), $e);

            return $this->policy === null ? null : new UsageDecision('Usage check unavailable.', scope: 'usage:unavailable');
        }
    }

    /** Speech is priced by duration and never consumes token or tool-call limits. */
    public function evaluateSpeech(MeteringContext $context, SpeechSubject $subject): ?UsageDecision
    {
        unset($this->speechPrices[$context]);
        try {
            [$decision, $price] = Capsule::connection()->transaction(function () use ($context, $subject): array {
                $this->reservations->lock($context);
                $price = $this->read($context, $subject, 'pricing', fn() => $this->priceBook->priceForSpeech(
                    $subject->provider,
                    $subject->model,
                ));
                $paid = $subject->installationPaid;
                $priced = $price !== null;
                $duration = $this->speechDuration($subject);
                $credits = match (true) {
                    $paid === false || ($paid === true && $price?->minutePrice === 0.0) => 0.0,
                    $price === null || $paid === null || $duration === null => null,
                    default => $price->creditsFor($duration),
                };
                $quote = ['credits' => $credits, 'total_tokens' => 0, 'output_tokens' => 0,
                    'llm_calls' => 0, 'tool_calls' => 0, 'speech_priced' => (int) $priced];
                $decision = $this->checkOwners($context, $subject, $quote);
                if (!$decision?->isHard() && $this->policy !== null) {
                    $decision = ($this->policy)($context, $subject, $quote) ?? $decision;
                }
                if (!$decision?->isHard() && ($this->policy !== null || ($credits !== null && $credits > 0))) {
                    $this->reservations->hold($context, $subject, $quote);
                }
                return [$decision, $price];
            }, 3);
            if (!$decision?->isHard()) {
                // Null and zero prices are part of the admission decision too.
                $this->speechPrices[$context] = ['price' => $price];
            }
            return $decision;
        } catch (Throwable $e) {
            $this->logFailure('evaluate_speech', $context, 'speech', $e);
            return $this->policy === null ? null : new UsageDecision('Usage check unavailable.', scope: 'usage:unavailable');
        }
    }

    /** Commit transcript persistence and the final duration charge atomically. */
    public function settleSpeech(MeteringContext $context, SpeechSubject $subject, Closure $persistTranscript): ?UsageDecision
    {
        try {
            return Capsule::connection()->transaction(
                fn(): ?UsageDecision => $this->settleSpeechInTransaction($context, $subject, $persistTranscript),
                3,
            );
        } catch (Throwable $e) {
            $insufficientCredits = $e instanceof InsufficientCreditsException;
            if (!$insufficientCredits) {
                $this->logFailure('settle_speech', $context, 'speech', $e);
            }

            // A failed transaction can restore a provisional hold on rollback.
            // Remove it separately so it cannot block later calls until TTL.
            try {
                Capsule::connection()->transaction(function () use ($context): void {
                    $this->reservations->deleteHold($context);
                }, 3);
            } catch (Throwable $cleanupError) {
                $this->logFailure('cancel_speech_hold', $context, 'speech', $cleanupError);
            }

            return $insufficientCredits
                ? new UsageDecision('Insufficient available credits.', scope: 'credits:balance')
                : new UsageDecision('Speech settlement failed.', scope: 'speech:settlement');
        } finally {
            $this->forgetReservation($context);
        }
    }

    private function settleSpeechInTransaction(
        MeteringContext $context,
        SpeechSubject $subject,
        Closure $persistTranscript,
    ): ?UsageDecision {
        $this->reservations->lock($context);
        $this->reservations->deleteHold($context);
        $key = $this->speechIdempotencyKey($context, $subject);
        if (Capsule::table('usage_ledger')->where('speech_idempotency_key', $key)->exists()) {
            $persistTranscript();

            return null;
        }

        return $this->settleNewSpeechOperation($context, $subject, $persistTranscript, $key);
    }

    private function settleNewSpeechOperation(
        MeteringContext $context,
        SpeechSubject $subject,
        Closure $persistTranscript,
        string $key,
    ): ?UsageDecision {
        // A preflight makes the admitted price authoritative for this request,
        // including an explicitly free or currently unpriced model. Direct
        // settlement without a preflight retains the historical live lookup.
        $price = $this->speechPrices->offsetExists($context)
            ? $this->speechPrices[$context]['price']
            : $this->priceBook->priceForSpeech($subject->provider, $subject->model);
        $duration = $this->speechDuration($subject);
        $installationPaid = $subject->installationPaid;
        $paid = $installationPaid === true;
        if ($paid && $price !== null && $price->minutePrice > 0.0 && $duration === null) {
            return new UsageDecision('Speech usage cannot be priced safely.', scope: 'speech:unpriced');
        }

        $quoteCredits = match (true) {
            $installationPaid === false => 0.0,
            $installationPaid === true && $price?->minutePrice === 0.0 => 0.0,
            $price === null || $installationPaid === null || $duration === null => null,
            default => $price->creditsFor($duration),
        };
        $decision = $this->checkFinalSpeechAdmission($context, $subject, $quoteCredits, $price !== null);
        if ($decision?->isHard()) {
            return $decision;
        }

        $this->ledger->recordSpeech($context, $subject, new SpeechSettlement(
            $duration,
            $quoteCredits ?? 0.0,
            $price !== null,
            $paid,
            $this->attribution->scopesFor($context),
            $key,
        ));

        $persistTranscript();
        return null;
    }

    private function checkFinalSpeechAdmission(
        MeteringContext $context,
        SpeechSubject $subject,
        ?float $credits,
        bool $priced,
    ): ?UsageDecision {
        $quote = ['credits' => $credits, 'total_tokens' => 0, 'output_tokens' => 0,
            'llm_calls' => 0, 'tool_calls' => 0, 'speech_priced' => (int) $priced];
        $decision = $this->checkOwners($context, $subject, $quote);
        if (!$decision?->isHard() && $this->policy !== null) {
            $decision = ($this->policy)($context, $subject, $quote) ?? $decision;
        }

        return $decision;
    }

    private function speechIdempotencyKey(MeteringContext $context, SpeechSubject $subject): string
    {
        // Earlier development versions of Core did not expose an operation ID.
        $operationId = get_object_vars($subject)['operationId'] ?? null;
        if (!is_string($operationId) || $operationId === '') {
            throw new SpeechOperationIdMissingException('Speech settlement requires a Core speech operation ID.');
        }

        return hash('sha256', serialize([
            $context->principalId,
            $operationId,
            $subject->mediaId,
            $subject->provider,
            $subject->model,
            $subject->language,
            $subject->installationPaid,
        ]));
    }

    private function speechDuration(SpeechSubject $subject): ?float
    {
        $duration = $subject->durationMs;
        return $duration !== null && is_finite($duration) && $duration > 0.0 ? $duration : null;
    }

    /** @param array<string,int|float|null> $quote */
    private function checkOwners(MeteringContext $context, MeteringSubject $subject, array $quote): ?UsageDecision
    {
        $worst = null;
        foreach ($this->attribution->scopesFor($context) as $scope) {
            $pending = $this->read($context, $subject, 'pending', fn() => $this->reservations->pending($scope)) ?? [];
            $balance = $this->read($context, $subject, 'balance', fn() => $this->credits->balance($scope));
            $cost = $quote['credits'];
            if ($balance !== null && $cost !== 0.0) {
                $available = CreditAmount::round($balance - ($pending['credits'] ?? 0));
                if ($available <= 0 || ($cost !== null && $available < $cost)) {
                    return new UsageDecision('Insufficient available credits.', scope: 'credits:balance');
                }
            }

            $decision = $this->limits->evaluate($scope, $context, $quote, $pending, failOnError: $this->policy !== null);
            if ($decision?->isHard()) {
                return $decision;
            }
            $worst ??= $decision;
        }

        return $worst;
    }

    /**
     * Keep independent limits enforceable when one input is unavailable.
     * An application policy requires every read to succeed.
     *
     * @template T
     * @param Closure(): T $read
     * @return T|null
     */
    private function read(MeteringContext $context, MeteringSubject $subject, string $operation, Closure $read): mixed
    {
        try {
            return $read();
        } catch (Throwable $e) {
            if ($this->policy !== null) {
                throw $e;
            }

            $this->logFailure($operation, $context, $subject->kind(), $e);
            return null;
        }
    }

    /** @return array{LlmPrice|ToolPrice|null,?bool} */
    private function pricing(MeteringContext $context, MeteringSubject $subject): array
    {
        $price = $this->read($context, $subject, 'pricing', fn() => match (true) {
            $subject instanceof LlmSubject => $this->priceBook->priceForLlm($subject->provider, $subject->model),
            $subject instanceof ToolSubject => $this->priceBook->priceForTool($subject->toolClass, $subject->operation),
            default => null,
        });

        $billed = $price === null ? false : $this->scope->installationPayer(
            $context,
            $subject,
            failOnError: $this->policy !== null,
        );

        return [$price, $billed];
    }

    /** @return array<string,int|float|null> */
    private function quote(MeteringSubject $subject, LlmPrice|ToolPrice|null $price, ?bool $billed): array
    {
        $llm = $subject instanceof LlmSubject;
        $bounds = get_object_vars($subject);
        $input = $llm ? max(0, $bounds['contextWindow'] ?? 0) : 0;
        $output = $llm && ($bounds['maxTokens'] ?? 0) > 0 ? max(16, $bounds['maxTokens']) : 0;
        $credits = match (true) {
            $price === null || $billed === null => null,
            !$billed => 0.0,
            $price instanceof ToolPrice => CreditAmount::round($price->callPrice),
            max($price->inputPrice, $price->cachedPrice, $price->outputPrice) === 0.0 => 0.0,
            $input === 0 || $output === 0 => null,
            default => CreditAmount::round($input * max($price->inputPrice, $price->cachedPrice) + $output * $price->outputPrice),
        };

        return [
            // Older cores supply no bounds. Still check exhausted caps for LLM calls.
            'credits' => $credits,
            'total_tokens' => $llm && (!$input || !$output) ? null : $input + $output,
            'output_tokens' => $llm && !$output ? null : $output,
            'llm_calls' => (int) $llm, 'tool_calls' => (int) !$llm,
        ];
    }

    public function cancelReservation(MeteringContext $context): void
    {
        $this->reservations->deleteHold($context);
        $this->forgetReservation($context);
    }

    private function forgetReservation(MeteringContext $context): void
    {
        // A savepoint can still roll back. In that case keep the ID and quote
        // for retries until the call context leaves both WeakMaps.
        if (Capsule::connection()->transactionLevel() > 0) {
            return;
        }

        $this->reservations->forget($context);
        unset($this->prices[$context]);
        unset($this->speechPrices[$context]);
    }

    public function recordLlmUsage(MeteringContext $context, LlmUsage $usage): void
    {
        // A standalone record (e.g. after a failed preflight) still has
        // provenance on newer Core versions. Older versions omit the field.
        $extra = array_intersect_key(get_object_vars($usage), ['llmConfigId' => true]);
        $this->record($context, new LlmSubject($usage->provider, $usage->model, ...$extra), $usage);
    }

    public function recordToolUsage(MeteringContext $context, ToolUsage $usage): void
    {
        $extra = array_intersect_key(get_object_vars($usage), ['credentialSource' => true]);
        $this->record($context, new ToolSubject($usage->toolName, $usage->toolClass, $usage->operation, ...$extra), $usage);
    }

    private function record(MeteringContext $context, MeteringSubject $subject, LlmUsage|ToolUsage $usage): void
    {
        try {
            [$price, $billed] = $this->prices[$context] ?? $this->pricing($context, $subject);
            $credits = match (true) {
                !$billed => 0.0,
                $price instanceof LlmPrice && $usage instanceof LlmUsage => $price->creditsFor($usage),
                $price instanceof ToolPrice && $usage instanceof ToolUsage => $price->creditsFor($usage),
                default => 0.0,
            };

            Capsule::connection()->transaction(function () use ($context, $subject, $usage, $credits, $price, $billed): void {
                $this->reservations->lock($context);
                $this->ledger->record($context, $subject, $usage, $credits, $price !== null, $billed === true, $this->attribution->scopesFor($context));
                $this->reservations->deleteHold($context);
            }, 3);
            $this->forgetReservation($context);
        } catch (Throwable $e) {
            $this->logFailure('record', $context, $subject->kind(), $e);
        }
    }

    private function logFailure(string $operation, MeteringContext $context, string $kind, Throwable $e): void
    {
        try {
            $this->logger?->error('Usage meter failed', [
                'operation' => $operation,
                'kind' => $kind,
                'task_id' => $context->taskId,
                'principal_id' => $context->principalId,
                'exception' => $e::class,
            ]);
        } catch (Throwable) {
            // Core treats a thrown meter exception as permission to proceed.
        }
    }
}
