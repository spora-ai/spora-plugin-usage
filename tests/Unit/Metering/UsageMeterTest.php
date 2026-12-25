<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Events\Dispatcher;
use Psr\Log\LoggerInterface;
use Spora\Drivers\ValueObjects\Usage;
use Spora\Metering\LlmSubject;
use Spora\Metering\LlmUsage;
use Spora\Metering\SpeechSubject;
use Spora\Metering\ToolSubject;
use Spora\Metering\ToolUsage;
use Spora\Metering\UsageDecision;
use Spora\Plugins\Usage\Services\ConfigurationScope;
use Spora\Plugins\Usage\Services\CreditService;
use Spora\Plugins\Usage\Services\PriceBook;
use Spora\Plugins\Usage\Services\UsageAttribution;
use Spora\Plugins\Usage\Services\UsageLedger;
use Spora\Plugins\Usage\Services\UsageLimitService;
use Spora\Plugins\Usage\Services\WindowCalculator;
use Spora\Plugins\Usage\Tests\Unit\Metering\Support\UsageFixtures;
use Spora\Plugins\Usage\UsageMeter;

function usageMeter(?LoggerInterface $logger = null): UsageMeter
{
    return new UsageMeter(
        new UsageAttribution(),
        new UsageLimitService(new WindowCalculator()),
        new CreditService(),
        new PriceBook(),
        new UsageLedger(),
        new ConfigurationScope(),
        $logger,
    );
}

it('reserves free and unknown speech quotes when an admission policy is installed', function (): void {
    $principalId = createUserPrincipal(UsageFixtures::createUser());
    Capsule::table('usage_prices')->insert([
        'kind' => 'speech', 'provider' => 'openai', 'key' => 'free', 'operation' => '', 'minute_price' => 0.0,
    ]);
    $meter = usageMeter();
    $meter->setAdmissionPolicy(static fn() => null);

    foreach ([
        new SpeechSubject('openai', 'free', 'free-media', 30000, true),
        new SpeechSubject('openai', 'unpriced', 'unknown-media', 30000, true),
    ] as $subject) {
        $context = UsageFixtures::context($principalId);
        expect($meter->evaluateSpeech($context, $subject))->toBeNull()
            ->and(Capsule::table('usage_reservations')->where('kind', 'speech')->count())->toBe(1);
        $meter->cancelReservation($context);
    }

    expect(Capsule::table('usage_reservations')->count())->toBe(0)
        ->and(UsageMeter::RESERVES_POLICY_SPEECH)->toBeTrue();
})->skip(!class_exists(SpeechSubject::class), 'Core does not expose speech metering.');

it('does not reserve free or unknown speech quotes without an admission policy', function (): void {
    $principalId = createUserPrincipal(UsageFixtures::createUser());
    Capsule::table('usage_prices')->insert([
        'kind' => 'speech', 'provider' => 'openai', 'key' => 'free', 'operation' => '', 'minute_price' => 0.0,
    ]);
    $meter = usageMeter();

    foreach ([
        new SpeechSubject('openai', 'free', 'free-media', 30000, true),
        new SpeechSubject('openai', 'unpriced', 'unknown-media', 30000, true),
    ] as $subject) {
        expect($meter->evaluateSpeech(UsageFixtures::context($principalId), $subject))->toBeNull()
            ->and(Capsule::table('usage_reservations')->count())->toBe(0);
    }
})->skip(!class_exists(SpeechSubject::class), 'Core does not expose speech metering.');

it('settles speech by exact duration once and persists transcript atomically', function (): void {
    $principalId = createUserPrincipal(UsageFixtures::createUser());
    UsageFixtures::seedPool('principal', $principalId, 10.0);
    Capsule::table('usage_prices')->insert([
        'kind' => 'speech', 'provider' => 'openai', 'key' => 'transcribe', 'operation' => '',
        'minute_price' => 6.0,
    ]);
    $context = UsageFixtures::context($principalId);
    $subject = new SpeechSubject('openai', 'transcribe', 'media-1', 30000.0, true, 'en');
    $transcripts = 0;
    $meter = usageMeter();
    $meter->evaluateSpeech($context, new SpeechSubject('openai', 'transcribe', 'media-1', null, true, 'en'));
    expect($meter->settleSpeech($context, $subject, static function () use (&$transcripts): void {
        $transcripts++;
    }))->toBeNull()
        ->and($transcripts)->toBe(1)
        ->and((float) Capsule::table('usage_ledger')->value('credits'))->toBe(3.0)
        ->and((int) Capsule::table('usage_ledger')->value('audio_duration_ms'))->toBe(30000)
        ->and(Capsule::table('usage_reservations')->count())->toBe(0);
})->skip(!class_exists(SpeechSubject::class), 'Core does not expose speech metering.');

it('uses the admitted speech price if an admin removes it while transcription runs', function (): void {
    $principalId = createUserPrincipal(UsageFixtures::createUser());
    UsageFixtures::seedPool('principal', $principalId, 10.0);
    Capsule::table('usage_prices')->insert([
        'kind' => 'speech', 'provider' => 'openai', 'key' => 'transcribe', 'operation' => '', 'minute_price' => 2.0,
    ]);
    $context = UsageFixtures::context($principalId);
    $meter = usageMeter();
    $subject = new SpeechSubject('openai', 'transcribe', 'removed-price-media', 30000.0, true);

    expect($meter->evaluateSpeech($context, $subject))->toBeNull();
    Capsule::table('usage_prices')->where('kind', 'speech')->delete();

    expect($meter->settleSpeech($context, new SpeechSubject('openai', 'transcribe', 'removed-price-media', 60000.0, true), static function (): void {}))->toBeNull()
        ->and((float) Capsule::table('usage_ledger')->where('kind', 'speech')->value('credits'))->toBe(2.0)
        ->and(Capsule::table('usage_ledger')->where('kind', 'speech')->value('priced'))->toBe(1);
})->skip(!class_exists(SpeechSubject::class), 'Core does not expose speech metering.');

it('keeps an unpriced speech admission unpriced if an admin adds a rate while transcription runs', function (): void {
    $principalId = createUserPrincipal(UsageFixtures::createUser());
    UsageFixtures::seedPool('principal', $principalId, 10.0);
    $context = UsageFixtures::context($principalId);
    $meter = usageMeter();
    $subject = new SpeechSubject('openai', 'transcribe', 'added-price-media', 30000.0, true);

    expect($meter->evaluateSpeech($context, $subject))->toBeNull();
    Capsule::table('usage_prices')->insert([
        'kind' => 'speech', 'provider' => 'openai', 'key' => 'transcribe', 'operation' => '', 'minute_price' => 2.0,
    ]);

    expect($meter->settleSpeech($context, new SpeechSubject('openai', 'transcribe', 'added-price-media', 60000.0, true), static function (): void {}))->toBeNull()
        ->and((float) Capsule::table('usage_ledger')->where('kind', 'speech')->value('credits'))->toBe(0.0)
        ->and(Capsule::table('usage_ledger')->where('kind', 'speech')->value('priced'))->toBe(0);
})->skip(!class_exists(SpeechSubject::class), 'Core does not expose speech metering.');

it('keeps a zero priced speech admission free if its rate changes while transcription runs', function (): void {
    $principalId = createUserPrincipal(UsageFixtures::createUser());
    UsageFixtures::seedPool('principal', $principalId, 10.0);
    Capsule::table('usage_prices')->insert([
        'kind' => 'speech', 'provider' => 'openai', 'key' => 'transcribe', 'operation' => '', 'minute_price' => 0.0,
    ]);
    $context = UsageFixtures::context($principalId);
    $meter = usageMeter();
    $subject = new SpeechSubject('openai', 'transcribe', 'zero-price-media', 30000.0, true);

    expect($meter->evaluateSpeech($context, $subject))->toBeNull();
    Capsule::table('usage_prices')->where('kind', 'speech')->update(['minute_price' => 2.0]);

    expect($meter->settleSpeech($context, new SpeechSubject('openai', 'transcribe', 'zero-price-media', 60000.0, true), static function (): void {}))->toBeNull()
        ->and((float) Capsule::table('usage_ledger')->where('kind', 'speech')->value('credits'))->toBe(0.0)
        ->and(Capsule::table('usage_ledger')->where('kind', 'speech')->value('priced'))->toBe(1);
})->skip(!class_exists(SpeechSubject::class), 'Core does not expose speech metering.');

it('runs duplicate speech persistence without charging a second time', function (): void {
    $principalId = createUserPrincipal(UsageFixtures::createUser());
    UsageFixtures::seedPool('principal', $principalId, 10.0);
    Capsule::table('usage_prices')->insert([
        'kind' => 'speech', 'provider' => 'openai', 'key' => 'transcribe', 'operation' => '', 'minute_price' => 2.0,
    ]);
    $context = UsageFixtures::context($principalId);
    $operationId = 'speech-request-1';
    $subject = new SpeechSubject('openai', 'transcribe', 'same-media', 60000.0, true, null, $operationId);
    $meter = usageMeter();
    $calls = 0;
    $meter->settleSpeech($context, $subject, static function () use (&$calls): void {
        $calls++;
    });
    Capsule::table('usage_prices')->where('kind', 'speech')->update(['minute_price' => 9.0]);
    $meter->settleSpeech($context, new SpeechSubject('openai', 'transcribe', 'same-media', null, true, null, $operationId), static function () use (&$calls): void {
        $calls++;
    });
    expect($calls)->toBe(2)
        ->and(Capsule::table('usage_ledger')->where('kind', 'speech')->count())->toBe(1)
        ->and((float) Capsule::table('usage_credits')->where('owner_type', 'principal')->where('owner_id', $principalId)->value('balance'))->toBe(8.0);
})->skip(!class_exists(SpeechSubject::class), 'Core does not expose speech metering.');

it('charges separate speech operations for the same media independently', function (): void {
    $principalId = createUserPrincipal(UsageFixtures::createUser());
    UsageFixtures::seedPool('principal', $principalId, 10.0);
    Capsule::table('usage_prices')->insert([
        'kind' => 'speech', 'provider' => 'openai', 'key' => 'transcribe', 'operation' => '', 'minute_price' => 2.0,
    ]);
    $meter = usageMeter();
    foreach (['speech-request-1', 'speech-request-2'] as $operationId) {
        $meter->settleSpeech(
            UsageFixtures::context($principalId),
            new SpeechSubject('openai', 'transcribe', 'same-media', 60000.0, true, null, $operationId),
            static function (): void {},
        );
    }

    expect(Capsule::table('usage_ledger')->where('kind', 'speech')->count())->toBe(2)
        ->and((float) Capsule::table('usage_credits')->where('owner_type', 'principal')->where('owner_id', $principalId)->value('balance'))->toBe(6.0);
})->skip(!class_exists(SpeechSubject::class), 'Core does not expose speech metering.');

it('rejects speech settlement when the operation ID is empty', function (): void {
    $principalId = createUserPrincipal(UsageFixtures::createUser());
    UsageFixtures::seedPool('principal', $principalId, 10.0);
    Capsule::table('usage_prices')->insert([
        'kind' => 'speech', 'provider' => 'openai', 'key' => 'transcribe', 'operation' => '', 'minute_price' => 2.0,
    ]);
    $context = UsageFixtures::context($principalId);
    $meter = usageMeter();
    $subject = new SpeechSubject('openai', 'transcribe', 'same-media', 60000.0, true, operationId: '');
    expect($meter->evaluateSpeech($context, $subject))->toBeNull()
        ->and(Capsule::table('usage_reservations')->count())->toBe(1);

    $persisted = false;
    $decision = $meter->settleSpeech($context, $subject, static function () use (&$persisted): void {
        $persisted = true;
    });
    expect($decision?->scope)->toBe('speech:settlement')
        ->and($persisted)->toBeFalse()
        ->and(Capsule::table('usage_ledger')->count())->toBe(0)
        ->and(Capsule::table('usage_reservations')->count())->toBe(0);
})->skip(!class_exists(SpeechSubject::class), 'Core does not expose speech metering.');

it('rechecks speech policy against the final duration and removes its hold on denial', function (): void {
    $principalId = createUserPrincipal(UsageFixtures::createUser());
    UsageFixtures::seedPool('principal', $principalId, 20.0);
    Capsule::table('usage_prices')->insert([
        'kind' => 'speech', 'provider' => 'openai', 'key' => 'transcribe', 'operation' => '', 'minute_price' => 6.0,
    ]);
    $meter = usageMeter();
    $meter->setAdmissionPolicy(static function ($context, $subject, array $quote): ?UsageDecision {
        return ($quote['credits'] ?? 0) > 4 ? new UsageDecision('Speech cap exceeded.', scope: 'speech:credits') : null;
    });
    $context = UsageFixtures::context($principalId);
    expect($meter->evaluateSpeech($context, new SpeechSubject('openai', 'transcribe', 'media-policy', 30000, true)))->toBeNull()
        ->and(Capsule::table('usage_reservations')->where('kind', 'speech')->count())->toBe(1);
    $persisted = false;
    $decision = $meter->settleSpeech(
        $context,
        new SpeechSubject('openai', 'transcribe', 'media-policy', 60000, true),
        static function () use (&$persisted): void {
            $persisted = true;
        },
    );
    expect($decision?->scope)->toBe('speech:credits')
        ->and($persisted)->toBeFalse()
        ->and(Capsule::table('usage_reservations')->count())->toBe(0)
        ->and(Capsule::table('usage_ledger')->where('kind', 'speech')->count())->toBe(0);
})->skip(!class_exists(SpeechSubject::class), 'Core does not expose speech metering.');

it('does not require price or duration for speech using principal credentials under policy', function (): void {
    $principalId = createUserPrincipal(UsageFixtures::createUser());
    $meter = usageMeter();
    $meter->setAdmissionPolicy(static fn() => null);
    $subject = new SpeechSubject('openai', 'unpriced', 'own-media', null, false);
    $persisted = false;
    expect($meter->settleSpeech(
        UsageFixtures::context($principalId),
        $subject,
        static function () use (&$persisted): void {
            $persisted = true;
        },
    ))->toBeNull()
        ->and($persisted)->toBeTrue()
        ->and(Capsule::table('usage_ledger')->where('kind', 'speech')->value('billed'))->toBe(0);
})->skip(!class_exists(SpeechSubject::class), 'Core does not expose speech metering.');

it('passes unknown speech prices to the admission policy as unknown', function (): void {
    $principalId = createUserPrincipal(UsageFixtures::createUser());
    $meter = usageMeter();
    $observedCredits = null;
    $meter->setAdmissionPolicy(static function ($context, $subject, array $quote) use (&$observedCredits): ?UsageDecision {
        $observedCredits = $quote['credits'];

        return null;
    });

    expect($meter->settleSpeech(
        UsageFixtures::context($principalId),
        new SpeechSubject('openai', 'not-priced', 'unknown-price-media', 60000.0, true),
        static function (): void {},
    ))->toBeNull()
        ->and($observedCredits)->toBeNull()
        ->and((float) Capsule::table('usage_ledger')->where('kind', 'speech')->value('credits'))->toBe(0.0);
})->skip(!class_exists(SpeechSubject::class), 'Core does not expose speech metering.');

it('enforces exhausted speech balances when price lookup fails', function (bool $strict): void {
    $principalId = createUserPrincipal(UsageFixtures::createUser());
    UsageFixtures::seedPool('principal', $principalId, 0.0);
    Capsule::schema()->drop('usage_prices');
    $meter = usageMeter();
    if ($strict) {
        $meter->setAdmissionPolicy(static fn() => null);
    }

    $decision = $meter->evaluateSpeech(
        UsageFixtures::context($principalId),
        new SpeechSubject('openai', 'transcribe', 'unpriced-media', 60000.0, true),
    );

    expect($decision?->scope)->toBe($strict ? 'usage:unavailable' : 'credits:balance')
        ->and(Capsule::table('usage_reservations')->count())->toBe(0);
})->with([false, true])->skip(!class_exists(SpeechSubject::class), 'Core does not expose speech metering.');

it('rolls back speech persistence if the balance falls below the charge before debit', function (): void {
    $principalId = createUserPrincipal(UsageFixtures::createUser());
    UsageFixtures::seedPool('principal', $principalId, 10.0);
    Capsule::table('usage_prices')->insert([
        'kind' => 'speech', 'provider' => 'openai', 'key' => 'transcribe', 'operation' => '', 'minute_price' => 2.0,
    ]);
    $meter = usageMeter();
    $meter->setAdmissionPolicy(static function () use ($principalId): ?UsageDecision {
        Capsule::table('usage_credits')->where('owner_type', 'principal')->where('owner_id', $principalId)->update(['balance' => 0]);

        return null;
    });
    $persisted = false;

    $decision = $meter->settleSpeech(
        UsageFixtures::context($principalId),
        new SpeechSubject('openai', 'transcribe', 'balance-race-media', 60000.0, true),
        static function () use (&$persisted): void {
            $persisted = true;
        },
    );

    expect($decision?->scope)->toBe('credits:balance')
        ->and($persisted)->toBeFalse()
        ->and(Capsule::table('usage_ledger')->where('kind', 'speech')->count())->toBe(0)
        ->and(Capsule::table('usage_buckets')->count())->toBe(0)
        ->and(Capsule::table('usage_reservations')->count())->toBe(0);
})->skip(!class_exists(SpeechSubject::class), 'Core does not expose speech metering.');

it('blocks a run whose credit pool is exhausted', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);
    UsageFixtures::seedPool('principal', $principalId, 0.0);

    $decision = usageMeter()->evaluate(
        UsageFixtures::context($principalId),
        new LlmSubject('openai_compatible', 'gpt-4o-mini'),
    );

    expect($decision)->not->toBeNull()
        ->and($decision?->scope)->toBe('credits:balance')
        ->and($decision?->mode)->toBe(UsageDecision::MODE_HARD)
        ->and($decision?->isHard())->toBeTrue();
});

it('honours exhausted token limits without model bounds but allows tools', function (string $unit): void {
    $id = createUserPrincipal(UsageFixtures::createUser());
    UsageFixtures::seedLimit('principal', $id, 'day', 1, $unit, 0);
    $meter = usageMeter();
    expect($meter->evaluate(UsageFixtures::context($id), new LlmSubject('example', 'unknown'))?->scope)
        ->toBe('day:' . $unit)
        ->and($meter->evaluate(UsageFixtures::context($id), new ToolSubject('example', 'ExampleTool', null)))->toBeNull();
})->with(['total_tokens', 'output_tokens']);

it('does not block an owner that has no credit pool at all', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);

    $decision = usageMeter()->evaluate(
        UsageFixtures::context($principalId),
        new LlmSubject('openai_compatible', 'gpt-4o-mini'),
    );

    expect($decision)->toBeNull();
});

it('blocks an owner whose pool is overdrawn', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);
    UsageFixtures::seedPool('principal', $principalId, -0.5);

    $decision = usageMeter()->evaluate(
        UsageFixtures::context($principalId),
        new LlmSubject('openai_compatible', 'gpt-4o-mini'),
    );

    expect($decision)->not->toBeNull()
        ->and($decision?->scope)->toBe('credits:balance');
});

it('prefers a hard breach over a soft one', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);
    UsageFixtures::seedBucket(
        'principal',
        $principalId,
        UsageFixtures::bucketStart(new DateTimeImmutable()),
        ['credits' => 100],
    );
    UsageFixtures::seedLimit('principal', $principalId, 'day', 1, 'credits', 100, 'soft');
    UsageFixtures::seedPool('user', $userId, 0.0);

    $decision = usageMeter()->evaluate(
        UsageFixtures::context($principalId, $userId),
        new LlmSubject('openai_compatible', 'gpt-4o-mini'),
    );

    expect($decision)->not->toBeNull()
        ->and($decision?->mode)->toBe(UsageDecision::MODE_HARD)
        ->and($decision?->scope)->toBe('credits:balance');
});

it('keeps the first of two breaches of the same weight', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);
    UsageFixtures::seedBucket(
        'principal',
        $principalId,
        UsageFixtures::bucketStart(new DateTimeImmutable()),
        ['credits' => 100],
    );
    UsageFixtures::seedLimit('principal', $principalId, 'day', 1, 'credits', 100);
    UsageFixtures::seedPool('user', $userId, 0.0);

    $decision = usageMeter()->evaluate(
        UsageFixtures::context($principalId, $userId),
        new LlmSubject('openai_compatible', 'gpt-4o-mini'),
    );

    expect($decision)->not->toBeNull()
        ->and($decision?->scope)->toBe('day:credits');
});

it('lets a run through when the database cannot be read', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);
    UsageFixtures::seedPool('principal', $principalId, 0.0);

    Capsule::schema()->drop('usage_credits');

    $decision = usageMeter()->evaluate(
        UsageFixtures::context($principalId),
        new LlmSubject('openai_compatible', 'gpt-4o-mini'),
    );

    expect($decision)->toBeNull();
});

it('records the usage of a provider request', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);
    $agentId = createAgentWithPrincipal($userId);
    UsageFixtures::seedLlmConfiguration('The installation default', isGlobal: true);
    Capsule::table('usage_prices')->insert([
        'kind'         => 'model',
        'provider'     => 'openai_compatible',
        'key'          => 'gpt-4o-mini',
        'operation'    => '',
        'input_price'  => 0.001,
        'output_price' => 0.002,
        'cached_price' => 0.0005,
        'call_price'   => 0,
    ]);

    usageMeter()->recordLlmUsage(
        UsageFixtures::context($principalId, agentId: $agentId),
        new LlmUsage(
            new Usage(inputTokens: 1000, outputTokens: 500),
            'openai_compatible',
            'gpt-4o-mini',
        ),
    );

    expect(UsageFixtures::floatValue(Capsule::table('usage_ledger')->value('credits')))->toBe(2.0)
        ->and(UsageFixtures::intValue(Capsule::table('usage_ledger')->value('input_tokens')))->toBe(1000)
        ->and(UsageFixtures::intValue(Capsule::table('usage_ledger')->value('output_tokens')))->toBe(500)
        ->and(Capsule::table('usage_buckets')->count())->toBe(1);
});

it('records an unpriced provider request as free', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);

    usageMeter()->recordLlmUsage(
        UsageFixtures::context($principalId),
        new LlmUsage(
            new Usage(inputTokens: 1000, outputTokens: 500),
            'openai_compatible',
            'never-priced',
        ),
    );

    expect(UsageFixtures::floatValue(Capsule::table('usage_ledger')->value('credits')))->toBe(0.0)
        ->and(UsageFixtures::intValue(Capsule::table('usage_ledger')->value('priced')))->toBe(0);
});

it('records the price of a tool call', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);
    Capsule::table('usage_prices')->insert([
        'kind'         => 'tool',
        'provider'     => '',
        'key'          => 'Spora\\Tools\\CalculatorTool',
        'operation'    => '',
        'input_price'  => 0,
        'output_price' => 0,
        'cached_price' => 0,
        'call_price'   => 0.5,
    ]);

    usageMeter()->recordToolUsage(
        UsageFixtures::context($principalId),
        new ToolUsage('calculator', 'Spora\\Tools\\CalculatorTool', null, true),
    );

    expect(UsageFixtures::floatValue(Capsule::table('usage_ledger')->value('credits')))->toBe(0.5)
        ->and(UsageFixtures::intValue(Capsule::table('usage_ledger')->value('priced')))->toBe(1)
        ->and(Capsule::table('usage_ledger')->value('kind'))->toBe('tool')
        ->and(Capsule::table('usage_buckets')->value('tool_calls'))->toBe(1);
});

it('does not bill a provider request the principal ran with their own key', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);
    $agentId = createAgentWithPrincipal($userId);

    $own = UsageFixtures::seedLlmConfiguration('The principal own key', isGlobal: false, principalId: $principalId);
    UsageFixtures::preferLlmConfiguration($principalId, $own);
    UsageFixtures::seedPool('principal', $principalId, 10.0);

    Capsule::table('usage_prices')->insert([
        'kind'         => 'model',
        'provider'     => 'openai_compatible',
        'key'          => 'gpt-4o-mini',
        'operation'    => '',
        'input_price'  => 0.001,
        'output_price' => 0.002,
        'cached_price' => 0.0005,
        'call_price'   => 0,
    ]);

    usageMeter()->recordLlmUsage(
        UsageFixtures::context($principalId, agentId: $agentId),
        new LlmUsage(
            new Usage(inputTokens: 1000, outputTokens: 500),
            'openai_compatible',
            'gpt-4o-mini',
        ),
    );

    expect(UsageFixtures::floatValue(Capsule::table('usage_ledger')->value('credits')))->toBe(0.0)
        // The price book has a row for it — the principal paid for it
        // themselves.
        ->and(UsageFixtures::intValue(Capsule::table('usage_ledger')->value('priced')))->toBe(1)
        ->and(UsageFixtures::intValue(Capsule::table('usage_ledger')->value('billed')))->toBe(0)
        // The tokens are a fact about the run, whatever the price.
        ->and(UsageFixtures::intValue(Capsule::table('usage_ledger')->value('input_tokens')))->toBe(1000)
        // A token limit counts the call; a credit limit does not.
        ->and(UsageFixtures::intValue(Capsule::table('usage_buckets')->value('total_tokens')))->toBe(1500)
        ->and(UsageFixtures::floatValue(Capsule::table('usage_buckets')->value('credits')))->toBe(0.0)
        // The pool is untouched.
        ->and(UsageFixtures::floatValue(Capsule::table('usage_credits')->value('balance')))->toBe(10.0);
});

it('does not exempt unrelated tool settings from billing', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);

    UsageFixtures::seedToolConfiguration($principalId, 'Spora\\Tools\\CalculatorTool');
    UsageFixtures::seedPool('principal', $principalId, 10.0);

    Capsule::table('usage_prices')->insert([
        'kind'         => 'tool',
        'provider'     => '',
        'key'          => 'Spora\\Tools\\CalculatorTool',
        'operation'    => '',
        'input_price'  => 0,
        'output_price' => 0,
        'cached_price' => 0,
        'call_price'   => 0.5,
    ]);

    usageMeter()->recordToolUsage(
        UsageFixtures::context($principalId),
        new ToolUsage('calculator', 'Spora\\Tools\\CalculatorTool', null, true),
    );

    expect(UsageFixtures::floatValue(Capsule::table('usage_ledger')->value('credits')))->toBe(0.5)
        ->and(UsageFixtures::intValue(Capsule::table('usage_ledger')->value('priced')))->toBe(1)
        ->and(UsageFixtures::intValue(Capsule::table('usage_ledger')->value('billed')))->toBe(1)
        // The call still counts as a call.
        ->and(UsageFixtures::intValue(Capsule::table('usage_buckets')->value('tool_calls')))->toBe(1)
        ->and(UsageFixtures::floatValue(Capsule::table('usage_credits')->value('balance')))->toBe(9.5);
});

it('records but does not bill a call whose agent is gone', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);

    Capsule::table('usage_prices')->insert([
        'kind'         => 'model',
        'provider'     => 'openai_compatible',
        'key'          => 'gpt-4o-mini',
        'operation'    => '',
        'input_price'  => 0.001,
        'output_price' => 0.002,
        'cached_price' => 0.0005,
        'call_price'   => 0,
    ]);

    usageMeter()->recordLlmUsage(
        UsageFixtures::context($principalId, agentId: 999_999),
        new LlmUsage(
            new Usage(inputTokens: 1000, outputTokens: 500),
            'openai_compatible',
            'gpt-4o-mini',
        ),
    );

    // Who paid cannot be told, so the principal is not charged for it.
    expect(UsageFixtures::floatValue(Capsule::table('usage_ledger')->value('credits')))->toBe(0.0)
        ->and(UsageFixtures::intValue(Capsule::table('usage_ledger')->value('priced')))->toBe(1)
        ->and(UsageFixtures::intValue(Capsule::table('usage_ledger')->value('billed')))->toBe(0)
        ->and(UsageFixtures::intValue(Capsule::table('usage_ledger')->value('input_tokens')))->toBe(1000);
});

it('preserves the reported payer when recording without a preflight snapshot', function (): void {
    $id = createUserPrincipal(UsageFixtures::createUser());
    $config = UsageFixtures::seedLlmConfiguration('Global', isGlobal: true);
    Capsule::table('usage_prices')->insert(['kind' => 'tool', 'key' => 'Example', 'call_price' => 3]);
    Capsule::table('usage_prices')->insert(['kind' => 'model', 'key' => 'Model', 'input_price' => 0.001]);
    $context = UsageFixtures::context($id, agentId: 999_999);
    $meter = usageMeter();
    $tool = ['example', 'Example', null, true];
    $model = [new Usage(inputTokens: 1000), 'example', 'Model'];
    if (property_exists(ToolUsage::class, 'credentialSource')) {
        $tool[] = 'principal';
    }
    if (property_exists(LlmUsage::class, 'llmConfigId')) {
        $model[] = $config;
    }
    $meter->recordToolUsage($context, new ToolUsage(...$tool));
    $meter->recordLlmUsage($context, new LlmUsage(...$model));
    expect((float) Capsule::table('usage_ledger')->where('kind', 'tool')->sole()->credits)->toBe(0.0)
        ->and((float) Capsule::table('usage_ledger')->where('kind', 'llm')->sole()->credits)->toBe(1.0);
})->skip(!property_exists(ToolUsage::class, 'credentialSource'), 'Core does not expose credential provenance.');

it('reserves the price of an in-flight call and settles the original price once', function (): void {
    $id = createUserPrincipal(UsageFixtures::createUser());
    UsageFixtures::seedPool('principal', $id, 1);
    Capsule::table('usage_prices')->insert(['kind' => 'tool', 'key' => 'Example', 'call_price' => 0.8]);
    $first = usageMeter();
    $context = UsageFixtures::context($id);
    $subject = new ToolSubject('example', 'Example', null);

    expect($first->evaluate($context, $subject))->toBeNull()
        ->and(usageMeter()->evaluate(UsageFixtures::context($id), $subject)?->isHard())->toBeTrue();
    Capsule::table('usage_prices')->update(['call_price' => 2]);
    $first->recordToolUsage($context, new ToolUsage('example', 'Example', null, false));
    expect(Capsule::table('usage_reservations')->count())->toBe(0)
        ->and((float) Capsule::table('usage_credits')->value('balance'))->toBe(0.2)
        ->and((float) Capsule::table('usage_ledger')->value('credits'))->toBe(0.8);
});

it('allows explicitly free tools on an empty pool and counts calls against independent limits', function (): void {
    $id = createUserPrincipal(UsageFixtures::createUser());
    UsageFixtures::seedPool('principal', $id, 0);
    UsageFixtures::seedLimit('principal', $id, 'day', 1, 'tool_calls', 1);
    Capsule::table('usage_prices')->insert(['kind' => 'tool', 'key' => 'Example', 'call_price' => 0]);
    $subject = new ToolSubject('example', 'Example', null);
    expect(usageMeter()->evaluate(UsageFixtures::context($id), $subject))->toBeNull()
        ->and(usageMeter()->evaluate(UsageFixtures::context($id), $subject)?->scope)->toBe('day:tool_calls');
    Capsule::table('usage_reservations')->update(['expires_at' => time() - 1]);
    expect(usageMeter()->evaluate(UsageFixtures::context($id), $subject))->toBeNull();
});

it('fails closed on a preflight error when the application requires a policy', function (): void {
    $meter = usageMeter();
    $meter->setAdmissionPolicy(static fn() => null);
    $id = createUserPrincipal(UsageFixtures::createUser());
    Capsule::schema()->drop('usage_credits');
    expect($meter->evaluate(UsageFixtures::context($id), new ToolSubject('example', 'Example', null))?->scope)
        ->toBe('usage:unavailable');
});

it('cancels a reservation without spending credits or recording a provider response', function (): void {
    $id = createUserPrincipal(UsageFixtures::createUser());
    $meter = usageMeter();
    $context = UsageFixtures::context($id);
    expect($meter->evaluate($context, new LlmSubject('example', 'model')))->toBeNull()
        ->and(Capsule::table('usage_reservations')->count())->toBe(1);
    $meter->cancelReservation($context);
    expect(Capsule::table('usage_reservations')->count())->toBe(0)
        ->and(Capsule::table('usage_ledger')->count())->toBe(0);
});

it('enforces independent hard limits when prices cannot be read', function (string $unit, bool $individual): void {
    $userId = UsageFixtures::createUser();
    $id = createUserPrincipal($userId);
    UsageFixtures::seedLimit($individual ? 'user' : 'principal', $individual ? $userId : $id, 'day', 1, $unit, 0);
    Capsule::schema()->drop('usage_prices');
    $subject = $unit === 'tool_calls' ? new ToolSubject('example', 'Example', null) : new LlmSubject('example', 'm');
    $decision = usageMeter()->evaluate(UsageFixtures::context($id, triggerUserId: $userId), $subject);

    expect($decision?->isHard())->toBeTrue()
        ->and($decision?->scope)->toBe('day:' . $unit);
})->with([
    ['llm_calls', false],
    ['tool_calls', false],
    ['total_tokens', false],
    ['llm_calls', true],
    ['tool_calls', true],
]);

it('fails closed on a pricing outage when an admission policy is installed', function (): void {
    $id = createUserPrincipal(UsageFixtures::createUser());
    $meter = usageMeter();
    $meter->setAdmissionPolicy(static fn() => null);
    Capsule::schema()->drop('usage_prices');

    expect($meter->evaluate(UsageFixtures::context($id), new LlmSubject('example', 'm'))?->scope)
        ->toBe('usage:unavailable');
});

it('handles an unreadable payer during admission and settlement', function (bool $strict): void {
    $userId = UsageFixtures::createUser();
    $id = createUserPrincipal($userId);
    $agentId = createAgentWithPrincipal($userId);
    UsageFixtures::seedLlmConfiguration('Installation', isGlobal: true);
    Capsule::table('usage_prices')->insert([
        'kind' => 'model', 'provider' => 'example', 'key' => 'm', 'operation' => '',
        'input_price' => 0.001, 'output_price' => 0.002, 'cached_price' => 0, 'call_price' => 0,
    ]);
    Capsule::connection()->statement('ALTER TABLE agents RENAME TO unavailable_agents');

    $meter = usageMeter();
    $called = false;
    if ($strict) {
        $meter->setAdmissionPolicy(static function () use (&$called) {
            $called = true;

            return null;
        });
    }
    $context = UsageFixtures::context($id, agentId: $agentId);
    $decision = $meter->evaluate($context, new LlmSubject('example', 'm'));

    if ($strict) {
        expect($decision?->scope)->toBe('usage:unavailable')
            ->and($called)->toBeFalse()
            ->and(Capsule::table('usage_reservations')->count())->toBe(0);

        return;
    }

    expect($decision)->toBeNull();
    $meter->recordLlmUsage($context, new LlmUsage(new Usage(inputTokens: 1000, outputTokens: 500), 'example', 'm'));

    expect(Capsule::table('usage_reservations')->count())->toBe(0)
        ->and(Capsule::table('usage_ledger')->count())->toBe(1)
        ->and((int) Capsule::table('usage_ledger')->value('priced'))->toBe(1)
        ->and((int) Capsule::table('usage_ledger')->value('billed'))->toBe(0)
        ->and(UsageFixtures::floatValue(Capsule::table('usage_ledger')->value('credits')))->toBe(0.0);
})->with([true, false]);

it('keeps hard limits in force even if logging a pricing outage fails', function (): void {
    $id = createUserPrincipal(UsageFixtures::createUser());
    UsageFixtures::seedLimit('principal', $id, 'day', 1, 'llm_calls', 0);
    Capsule::schema()->drop('usage_prices');
    $logger = Mockery::mock(LoggerInterface::class);
    $logger->shouldReceive('error')->once()->andThrow(new RuntimeException('Log unavailable'));

    expect(usageMeter($logger)->evaluate(UsageFixtures::context($id), new LlmSubject('example', 'm'))?->scope)
        ->toBe('day:llm_calls');
});

it('allows unpriced calls during an outage without a policy or limits', function (): void {
    $id = createUserPrincipal(UsageFixtures::createUser());
    Capsule::schema()->drop('usage_prices');

    expect(usageMeter()->evaluate(UsageFixtures::context($id), new LlmSubject('example', 'm')))->toBeNull();
});

it('reserves call capacity during a pricing outage', function (): void {
    $id = createUserPrincipal(UsageFixtures::createUser());
    UsageFixtures::seedLimit('principal', $id, 'day', 1, 'tool_calls', 1);
    Capsule::schema()->drop('usage_prices');
    $subject = new ToolSubject('example', 'Example', null);

    expect(usageMeter()->evaluate(UsageFixtures::context($id), $subject))->toBeNull()
        ->and(usageMeter()->evaluate(UsageFixtures::context($id), $subject)?->scope)->toBe('day:tool_calls');
});

it('still enforces readable limits when another spend window cannot be evaluated', function (bool $individual): void {
    $userId = UsageFixtures::createUser();
    $id = createUserPrincipal($userId);
    UsageFixtures::seedLimit('principal', $id, 'invalid', 1, 'credits', 100);
    UsageFixtures::seedLimit($individual ? 'user' : 'principal', $individual ? $userId : $id, 'day', 1, 'llm_calls', 0);

    $decision = usageMeter()->evaluate(UsageFixtures::context($id, $userId), new LlmSubject('example', 'm'));
    expect($decision?->scope)->toBe('day:llm_calls')
        ->and(Capsule::table('usage_reservations')->count())->toBe(0);
})->with([false, true]);

it('denies an unreadable spend window with an application policy', function (): void {
    $id = createUserPrincipal(UsageFixtures::createUser());
    UsageFixtures::seedLimit('principal', $id, 'invalid', 1, 'credits', 100);
    $meter = usageMeter();
    $meter->setAdmissionPolicy(static fn() => null);

    expect($meter->evaluate(UsageFixtures::context($id), new LlmSubject('example', 'm'))?->scope)
        ->toBe('usage:unavailable');
});

it('retains independent limits during partial owner read failures', function (string $failure): void {
    $userId = UsageFixtures::createUser();
    $id = createUserPrincipal($userId);
    UsageFixtures::seedLimit('user', $userId, 'day', 1, 'llm_calls', 0);
    UsageFixtures::seedPool('user', $userId, 0);
    if ($failure === 'pending') {
        Capsule::connection()->statement('ALTER TABLE usage_reservations RENAME COLUMN tool_class TO unavailable');
    } else {
        Capsule::schema()->drop($failure);
    }

    $decision = usageMeter()->evaluate(UsageFixtures::context($id, $userId), new LlmSubject('example', 'm'));
    expect($decision?->scope)->toBe($failure === 'usage_credits' ? 'day:llm_calls' : 'credits:balance');
})->with(['usage_credits', 'usage_limits', 'pending']);

it('settles an unpriced call during a pricing outage', function (): void {
    $id = createUserPrincipal(UsageFixtures::createUser());
    UsageFixtures::seedLimit('principal', $id, 'day', 1, 'tool_calls', 1);
    Capsule::schema()->drop('usage_prices');
    $meter = usageMeter();
    $context = UsageFixtures::context($id);
    expect($meter->evaluate($context, new ToolSubject('example', 'Example', null)))->toBeNull();
    $meter->recordToolUsage($context, new ToolUsage('example', 'Example', null, false));

    expect(Capsule::table('usage_reservations')->count())->toBe(0)
        ->and(Capsule::table('usage_ledger')->count())->toBe(1)
        ->and((int) Capsule::table('usage_ledger')->value('priced'))->toBe(0)
        ->and((int) Capsule::table('usage_buckets')->value('tool_calls'))->toBe(1)
        ->and(usageMeter()->evaluate(UsageFixtures::context($id), new ToolSubject('example', 'Example', null))?->scope)
        ->toBe('day:tool_calls');
});

it('can cancel a reservation after settlement rolls back following its deletion', function (): void {
    $id = createUserPrincipal(UsageFixtures::createUser());
    $context = UsageFixtures::context($id);
    $meter = usageMeter();

    expect($meter->evaluate($context, new ToolSubject('example', 'Example', null)))->toBeNull()
        ->and(Capsule::table('usage_reservations')->count())->toBe(1);

    $connection = Capsule::connection();
    // Close the fixture transaction so settlement commits the isolated SQLite database.
    $connection->commit();
    $originalDispatcher = $connection->getEventDispatcher();
    $dispatcher = new Dispatcher();
    $deleted = false;
    $dispatcher->listen(TransactionCommitting::class, function (TransactionCommitting $event) use (&$deleted): void {
        $deleted = $event->connection->table('usage_reservations')->count() === 0;
        $event->connection->getPdo()->rollBack();
        throw new RuntimeException('Simulated settlement commit failure');
    });
    $connection->setEventDispatcher($dispatcher);
    try {
        $meter->recordToolUsage($context, new ToolUsage('example', 'Example', null, false));
    } finally {
        if ($originalDispatcher !== null) {
            $connection->setEventDispatcher($originalDispatcher);
        } else {
            $connection->unsetEventDispatcher();
        }
    }

    expect($deleted)->toBeTrue()
        ->and(Capsule::table('usage_reservations')->count())->toBe(1)
        ->and(Capsule::table('usage_ledger')->count())->toBe(0);

    $meter->cancelReservation($context);
    expect(Capsule::table('usage_reservations')->count())->toBe(0);
});

it('can cancel a hold restored by an outer transaction rollback', function (): void {
    $context = UsageFixtures::context(createUserPrincipal(UsageFixtures::createUser()));
    $meter = usageMeter();
    $meter->evaluate($context, new ToolSubject('example', 'Example', null));
    $connection = Capsule::connection();
    $connection->beginTransaction();
    $meter->recordToolUsage($context, new ToolUsage('example', 'Example', null, false));
    expect(Capsule::table('usage_reservations')->count())->toBe(0);
    $connection->rollBack();
    expect(Capsule::table('usage_reservations')->count())->toBe(1);

    $meter->cancelReservation($context);
    expect(Capsule::table('usage_reservations')->count())->toBe(0);
});
