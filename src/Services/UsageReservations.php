<?php

declare(strict_types=1);

namespace Spora\Plugins\Usage\Services;

use Illuminate\Database\Capsule\Manager as Capsule;
use Spora\Metering\MeteringContext;
use Spora\Metering\MeteringSubject;
use Spora\Metering\ToolSubject;
use WeakMap;

/** One context instance spans preflight and recording, including nested tool calls. */
final class UsageReservations
{
    /** @var WeakMap<MeteringContext, string> */
    private WeakMap $pending;

    public function __construct()
    {
        $this->pending = new WeakMap();
    }

    public function lock(MeteringContext $context): void
    {
        // Acquire every owner lock before the first consistent read on InnoDB.
        if (Capsule::connection()->getDriverName() === 'sqlite') {
            Capsule::table('usage_reservations')->where('id', '')->delete();
        }
        Capsule::table('principals')->where('id', $context->principalId)->lockForUpdate()->first(['id']);
        if (!$context->isSystemRun && $context->triggerUserId !== null) {
            Capsule::table('users')->where('id', $context->triggerUserId)->lockForUpdate()->first(['id']);
        }
    }

    /** @return array{credits:float,total_tokens:int,output_tokens:int,llm_calls:int,tool_calls:int} */
    public function pending(OwnerScope $owner): array
    {
        $row = Capsule::table('usage_reservations')
            ->where($owner->isUser() ? 'user_id' : 'principal_id', $owner->id)
            ->where('expires_at', '>', time())
            ->selectRaw("SUM(credits) AS credits, SUM(total_tokens) AS tokens, SUM(output_tokens) AS outputs,
                SUM(CASE WHEN kind = 'llm' OR (kind IS NULL AND tool_class IS NULL) THEN 1 ELSE 0 END) AS llms,
                SUM(CASE WHEN kind = 'tool' OR (kind IS NULL AND tool_class IS NOT NULL) THEN 1 ELSE 0 END) AS tools")->first();

        return [
            'credits' => (float) ($row->credits ?? 0),
            'total_tokens' => (int) ($row->tokens ?? 0),
            'output_tokens' => (int) ($row->outputs ?? 0),
            'llm_calls' => (int) ($row->llms ?? 0),
            'tool_calls' => (int) ($row->tools ?? 0),
        ];
    }

    /** @param array<string, int|float|null> $quote */
    public function hold(MeteringContext $context, MeteringSubject $subject, array $quote): void
    {
        $id = bin2hex(random_bytes(16));
        Capsule::table('usage_reservations')->insert([
            'id' => $id,
            'principal_id' => $context->principalId,
            'user_id' => $context->isSystemRun ? null : $context->triggerUserId,
            'tool_class' => $subject instanceof ToolSubject ? $subject->toolClass : null,
            'kind' => $subject->kind(),
            'credits' => $quote['credits'] ?? 0,
            'total_tokens' => $quote['total_tokens'] ?? 0,
            'output_tokens' => $quote['output_tokens'] ?? 0,
            'expires_at' => time() + 900,
        ]);
        $this->pending[$context] = $id;
    }

    /** Keep the ID available if the settlement rolls back and has to retry. */
    public function deleteHold(MeteringContext $context): void
    {
        if (isset($this->pending[$context])) {
            Capsule::table('usage_reservations')->where('id', $this->pending[$context])->delete();
        }
    }

    public function forget(MeteringContext $context): void
    {
        unset($this->pending[$context]);
    }
}
