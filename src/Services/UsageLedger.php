<?php

declare(strict_types=1);

namespace Spora\Plugins\Usage\Services;

use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager as Capsule;
use Spora\Metering\LlmUsage;
use Spora\Metering\MeteringContext;
use Spora\Metering\MeteringSubject;
use Spora\Metering\SpeechSubject;
use Spora\Metering\ToolUsage;
use Spora\Models\Principal;
use Spora\Plugins\Usage\Models\UsageBucket;
use Spora\Plugins\Usage\Models\UsageCredit;
use Spora\Plugins\Usage\Models\UsageLedger as LedgerRow;
use Spora\Plugins\Usage\ValueObjects\CreditAmount;
use Spora\Plugins\Usage\ValueObjects\SpeechSettlement;

/**
 * The writer of the metering record.
 *
 * One metered event produces one ledger row, one bucket row per owner scope
 * and one debit per scope that has a credit pool. They move together in a
 * single transaction: a ledger row without its buckets would understate the
 * spend, and a bucket without its ledger row would be spend nobody can
 * explain.
 */
final class UsageLedger
{
    private const DEBIT_ATTEMPTS = 5;

    /**
     * The type of a principal whose row has gone.
     *
     * The task's principal is a foreign key, so the row is there — but a
     * deleted principal must not be guessed at, and a wrong type would file
     * a group's spend under a user.
     */
    private const PRINCIPAL_TYPE_UNKNOWN = 'unknown';

    /** @var array<int, string> */
    private array $principalTypes = [];

    public function __construct(
        private readonly WindowCalculator $windowCalculator = new WindowCalculator(),
    ) {}

    /**
     * @param  OwnerScope[]  $scopes  The scopes the event is charged to.
     * @param  bool  $billed  Whether the credits were charged to the scopes.
     *                        A principal who ran this with their own
     *                        configuration is recorded but not charged.
     */
    public function record(
        MeteringContext $context,
        MeteringSubject $subject,
        LlmUsage|ToolUsage $usage,
        float $credits,
        bool $priced,
        bool $billed,
        array $scopes,
    ): void {
        Capsule::connection()->transaction(function () use ($context, $subject, $usage, $credits, $priced, $billed, $scopes): void {
            $occurredAt = new DateTimeImmutable();

            $this->writeLedgerRow($context, $subject, $usage, $credits, $priced, $billed, $occurredAt);

            foreach ($scopes as $scope) {
                $this->addToBucket($scope, $usage, $credits, $occurredAt);
                $this->debitCredits($scope, $credits);
            }
        });
    }

    /** Persist a speech event while the caller holds the owner's settlement lock. */
    public function recordSpeech(
        MeteringContext $context,
        SpeechSubject $subject,
        SpeechSettlement $settlement,
    ): void {
        $occurredAt = new DateTimeImmutable();
        LedgerRow::create([
            'principal_id' => $context->principalId,
            'principal_type' => $this->principalType($context->principalId),
            'user_id' => $context->isSystemRun ? null : $context->triggerUserId,
            'kind' => 'speech', 'provider' => $subject->provider, 'model' => $subject->model,
            'input_tokens' => 0, 'output_tokens' => 0, 'cached_tokens' => 0,
            'cache_creation_tokens' => 0, 'credits' => CreditAmount::round($settlement->credits),
            'priced' => $settlement->priced, 'billed' => $settlement->billed, 'task_id' => $context->taskId,
            'agent_id' => $context->agentId, 'occurred_at' => $occurredAt, 'source' => 'live',
            'audio_duration_ms' => $settlement->durationMs === null ? null : (int) round($settlement->durationMs),
            'speech_idempotency_key' => $settlement->idempotencyKey,
        ]);
        foreach ($settlement->scopes as $scope) {
            $this->addToBucket($scope, null, $settlement->credits, $occurredAt);
            $this->debitCredits($scope, $settlement->credits, requireSufficientBalance: true);
        }
    }

    private function writeLedgerRow(
        MeteringContext $context,
        MeteringSubject $subject,
        LlmUsage|ToolUsage $usage,
        float $credits,
        bool $priced,
        bool $billed,
        DateTimeImmutable $occurredAt,
    ): void {
        $isLlm = $usage instanceof LlmUsage;
        $cached = match (true) {
            $usage instanceof ToolUsage => 0,
            $usage->usage->provider === 'anthropic' => $usage->usage->cacheReadTokens,
            default => $usage->cachedTokens(),
        };

        LedgerRow::create([
            'principal_id'  => $context->principalId,
            'principal_type' => $this->principalType($context->principalId),
            'user_id'       => $context->isSystemRun ? null : $context->triggerUserId,
            'kind'          => $subject->kind(),
            'provider'      => $isLlm ? $usage->provider : null,
            'model'         => $isLlm ? $usage->model : null,
            'tool_name'     => $isLlm ? null : $usage->toolName,
            'tool_class'    => $isLlm ? null : $usage->toolClass,
            'operation'     => $isLlm ? null : $usage->operation,
            'input_tokens'  => $isLlm ? $usage->inputTokens() : 0,
            'output_tokens' => $isLlm ? $usage->outputTokens() : 0,
            'cached_tokens' => $cached,
            'cache_creation_tokens' => $isLlm ? $usage->usage->cacheCreationTokens : 0,
            'tool_succeeded' => $isLlm ? null : $usage->succeeded,
            'credits'       => CreditAmount::round($credits),
            'priced'        => $priced,
            'billed'        => $billed,
            'task_id'       => $context->taskId,
            'agent_id'      => $context->agentId,
            'occurred_at'   => $occurredAt,
            'source'        => 'live',
        ]);
    }

    /**
     * Add one event to the owner's bucket for the slot it falls into.
     *
     * The row is **created without reading it first**, and the counters are
     * then incremented in one statement.
     *
     * A read-then-insert loses a race. `lockForUpdate()` locks only the rows
     * that exist, so two tasks writing the first event of a slot both read
     * nothing and both insert — and the loser of that race takes the whole
     * transaction down with it, ledger row and debit included. The meter
     * catches the failure and only logs it, so the usage silently vanishes.
     * The gap locks InnoDB takes on the missing row deadlock the pair as
     * well.
     *
     * The row is created by an **upsert** rather than an insert that
     * ignores the duplicate, and the difference is a lock. A duplicate-key
     * insert leaves a *shared* lock on the index record it found, and the
     * increment that follows needs the *exclusive* lock on the same record:
     * two writers of one slot each hold what the other waits for, and
     * InnoDB rolls one of them back — taking the ledger row and the debit
     * down with it, the failure this method exists to prevent. An upsert
     * takes the exclusive lock at once, so the second writer waits for the
     * first to commit and then adds to the row it made.
     *
     * The upsert writes the counters as zero because the increment below
     * adds the event's own counts; on the row that already existed, the
     * upsert leaves the counters alone and moves `updated_at` alone as
     * well.
     *
     * The statement writes the timestamps itself: a write through the
     * query builder stamps nothing, and a bucket row whose `created_at` is
     * empty says nothing about when the slot was first metered.
     */
    private function addToBucket(
        OwnerScope $scope,
        LlmUsage|ToolUsage|null $usage,
        float $credits,
        DateTimeImmutable $occurredAt,
    ): void {
        $bucketStart = $this->windowCalculator->bucketStart($occurredAt)->format('Y-m-d H:i:s');
        $isLlm = $usage instanceof LlmUsage;
        $now = date('Y-m-d H:i:s');

        UsageBucket::query()->upsert(
            [[
                'owner_type'    => $scope->type,
                'owner_id'      => $scope->id,
                'bucket_start'  => $bucketStart,
                'credits'       => 0,
                'total_tokens'  => 0,
                'output_tokens' => 0,
                'llm_calls'     => 0,
                'tool_calls'    => 0,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]],
            ['owner_type', 'owner_id', 'bucket_start'],
            ['updated_at' => $now],
        );

        UsageBucket::query()
            ->where('owner_type', $scope->type)
            ->where('owner_id', $scope->id)
            ->where('bucket_start', $bucketStart)
            ->incrementEach([
                'credits'       => CreditAmount::format($credits),
                'total_tokens'  => $isLlm ? $usage->totalTokens() : 0,
                'output_tokens' => $isLlm ? $usage->outputTokens() : 0,
                'llm_calls'     => $isLlm ? 1 : 0,
                'tool_calls'    => $usage instanceof ToolUsage ? 1 : 0,
            ]);
    }

    /**
     * Debit the credit pool of one scope.
     *
     * The write is a compare-and-set on the balance that was read: two
     * concurrent debits that both read the same balance cannot both write
     * their own difference, so one of them loses the race and reads the
     * balance the winner left behind.
     */
    private function debitCredits(OwnerScope $scope, float $credits, bool $requireSufficientBalance = false): void
    {
        if ($credits <= 0.0) {
            return;
        }

        for ($attempt = 0; $attempt < self::DEBIT_ATTEMPTS; $attempt++) {
            $target = $this->debitTarget($scope, $credits, $requireSufficientBalance);

            if ($target === null) {
                return;
            }

            $applied = UsageCredit::query()
                ->where('owner_type', $scope->type)
                ->where('owner_id', $scope->id)
                ->where('balance', $target['observed'])
                ->update(['balance' => CreditAmount::format($target['next'])]);

            if ($applied > 0) {
                return;
            }
        }
    }

    /**
     * The balance to write, or null when there is nothing to debit.
     *
     * @return array{observed: mixed, next: float}|null
     */
    private function debitTarget(OwnerScope $scope, float $credits, bool $requireSufficientBalance): ?array
    {
        $row = UsageCredit::query()
            ->where('owner_type', $scope->type)
            ->where('owner_id', $scope->id)
            ->lockForUpdate()
            ->first();

        if ($row === null) {
            return null;
        }

        $observed = $row->getRawOriginal('balance');
        $balance = CreditAmount::round((float) $observed);
        if ($requireSufficientBalance && $balance < CreditAmount::round($credits)) {
            throw new InsufficientCreditsException('Speech charge exceeds the current credit balance.');
        }
        $next = CreditAmount::round((float) $observed - $credits);

        // A debit that rounds away to nothing is not worth a write: the
        // balance would not change, and a write that changes nothing is
        // indistinguishable from a lost race.
        if ($next === (float) $observed) {
            return null;
        }

        return ['observed' => $observed, 'next' => $next];
    }

    /**
     * The kind of principal an event was charged to.
     *
     * The metering context carries the principal's id alone, so the type is
     * resolved here and cached: a principal's type never changes, and one
     * lookup per metered event would be one query per provider call.
     */
    private function principalType(int $principalId): string
    {
        if (!isset($this->principalTypes[$principalId])) {
            $principal = Principal::query()->find($principalId);

            $this->principalTypes[$principalId] = $principal->type ?? self::PRINCIPAL_TYPE_UNKNOWN;
        }

        return $this->principalTypes[$principalId];
    }
}
