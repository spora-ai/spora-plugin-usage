<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Psr\Log\LoggerInterface;
use Spora\Metering\LlmSubject;
use Spora\Metering\MeteringSubject;
use Spora\Metering\ToolSubject;
use Spora\Plugins\Usage\Services\ConfigurationScope;
use Spora\Plugins\Usage\Tests\Unit\Metering\Support\UsageFixtures;

function scopeLlmSubject(?int $configId = null): LlmSubject
{
    $args = ['provider' => 'openai_compatible', 'model' => 'gpt-4o'];
    if (property_exists(LlmSubject::class, 'llmConfigId')) {
        $args['llmConfigId'] = $configId;
    }

    return (new ReflectionClass(LlmSubject::class))->newInstanceArgs($args);
}

function scopeToolSubject(?string $source = 'installation'): ToolSubject
{
    $args = ['toolName' => 'calculator', 'toolClass' => 'Spora\\Tools\\CalculatorTool', 'operation' => null];
    if (property_exists(ToolSubject::class, 'credentialSource')) {
        $args['credentialSource'] = $source;
    }

    return (new ReflectionClass(ToolSubject::class))->newInstanceArgs($args);
}

/**
 * A subject of a kind the plugin does not know.
 *
 * The meter only ever builds a model or a tool subject, so this is the
 * branch that says what happens to something else: it is billed, because
 * nothing says otherwise.
 */
function unknownSubject(): MeteringSubject
{
    return new class implements MeteringSubject {
        public function kind(): string
        {
            return 'something-else';
        }
    };
}

it('calls a model on the installation when the model configuration is global', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);
    $agentId = createAgentWithPrincipal($userId);

    $config = UsageFixtures::seedLlmConfiguration('The installation default', isGlobal: true);

    $scope = new ConfigurationScope();

    expect($scope->isInstallationScoped(
        UsageFixtures::context($principalId, agentId: $agentId),
        scopeLlmSubject($config),
    ))->toBeTrue();
});

it('does not call a model on the installation when the principal has a model of their own', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);
    $agentId = createAgentWithPrincipal($userId);

    $own = UsageFixtures::seedLlmConfiguration('The principal own key', isGlobal: false, principalId: $principalId);
    UsageFixtures::preferLlmConfiguration($principalId, $own);

    $scope = new ConfigurationScope();

    expect($scope->isInstallationScoped(
        UsageFixtures::context($principalId, agentId: $agentId),
        scopeLlmSubject($own),
    ))->toBeFalse();
});

it('does not call a model on the installation when the agent is gone', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);

    $scope = new ConfigurationScope();

    expect($scope->isInstallationScoped(
        UsageFixtures::context($principalId, agentId: 999_999),
        new LlmSubject('openai_compatible', 'gpt-4o'),
    ))->toBeFalse();
});

it('does not call a model on the installation when the agent has no configuration', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);
    $agentId = createAgentWithPrincipal($userId);

    $scope = new ConfigurationScope();

    expect($scope->isInstallationScoped(
        UsageFixtures::context($principalId, agentId: $agentId),
        new LlmSubject('openai_compatible', 'gpt-4o'),
    ))->toBeFalse();
});

it('calls a tool on the installation when the principal has no configuration of their own', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);

    $scope = new ConfigurationScope();

    expect($scope->isInstallationScoped(
        UsageFixtures::context($principalId),
        scopeToolSubject(),
    ))->toBeTrue();
});

it('does not infer private credentials from a tool settings row on older cores', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);

    UsageFixtures::seedToolConfiguration($principalId, 'Spora\\Tools\\CalculatorTool');

    $scope = new ConfigurationScope();

    expect($scope->isInstallationScoped(
        UsageFixtures::context($principalId),
        scopeToolSubject(),
    ))->toBeTrue();
});

it('uses the credential source of the call when available', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);
    UsageFixtures::seedToolConfiguration($principalId, 'Spora\\Tools\\CalculatorTool');
    $scope = new ConfigurationScope();
    $context = UsageFixtures::context($principalId);

    expect($scope->isInstallationScoped($context, scopeToolSubject('installation')))->toBeTrue()
        ->and($scope->isInstallationScoped($context, scopeToolSubject('principal')))->toBeFalse()
        ->and($scope->isInstallationScoped($context, scopeToolSubject(null)))->toBeTrue();
})->skip(!property_exists(ToolSubject::class, 'credentialSource'), 'Core does not expose credential provenance.');

it('calls a subject it does not recognise on the installation', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);

    $scope = new ConfigurationScope();

    expect($scope->isInstallationScoped(
        UsageFixtures::context($principalId),
        unknownSubject(),
    ))->toBeTrue();
});

it('does not bill a call whose scope cannot be resolved, and says so', function (): void {
    $userId = UsageFixtures::createUser();
    $principalId = createUserPrincipal($userId);

    $agentId = createAgentWithPrincipal($userId);
    $config = UsageFixtures::seedLlmConfiguration('Global', isGlobal: true);
    Capsule::schema()->drop('llm_driver_configurations');

    $logger = Mockery::mock(LoggerInterface::class);
    $logger->shouldReceive('warning')->once();

    $scope = new ConfigurationScope($logger);

    expect($scope->isInstallationScoped(
        UsageFixtures::context($principalId, agentId: $agentId),
        scopeLlmSubject($config),
    ))->toBeFalse();
});
