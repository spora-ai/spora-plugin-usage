<?php

declare(strict_types=1);

namespace Spora\Plugins\Usage\Services;

use Psr\Log\LoggerInterface;
use Spora\Metering\LlmSubject;
use Spora\Metering\MeteringContext;
use Spora\Metering\MeteringSubject;
use Spora\Metering\SpeechSubject;
use Spora\Metering\ToolSubject;
use Spora\Models\Agent;
use Spora\Models\LLMDriverConfiguration;
use Spora\Services\LLMConfigPreferences;
use Throwable;

/**
 * Determine who paid using the configuration selected for the actual call.
 * Older cores do not provide credential provenance. Tool settings alone
 * cannot establish that a principal's credentials were used, so those calls
 * are treated as installation-scoped.
 */
final class ConfigurationScope
{
    private ?LLMConfigPreferences $preferences = null;

    public function __construct(
        private readonly ?LoggerInterface $logger = null,
    ) {}

    /**
     * Whether the installation paid for the event.
     *
     * A scope that cannot be resolved is **not** billed. The event is
     * still recorded — the tokens and the call count are facts — but
     * charging a principal for a call whose payer is unknown is the worse
     * mistake: the price book is the operator's, and the operator can see
     * in the report what was not billed.
     */
    public function isInstallationScoped(MeteringContext $context, MeteringSubject $subject): bool
    {
        return $this->installationPayer($context, $subject) === true;
    }

    /** Null denotes missing or conflicting evidence about who paid. */
    public function installationPayer(MeteringContext $context, MeteringSubject $subject, bool $failOnError = false): ?bool
    {
        try {
            return match (true) {
                $subject instanceof LlmSubject => $this->llmIsInstallationScoped($context, $subject),
                $subject instanceof ToolSubject => $this->toolIsInstallationScoped($subject),
                $subject instanceof SpeechSubject => $subject->installationPaid,
                default => true,
            };
        } catch (Throwable $e) {
            if ($failOnError) {
                throw $e;
            }
            $this->logger?->warning(
                'The configuration scope could not be resolved — the event is recorded but not billed',
                [
                    'kind'      => $subject->kind(),
                    'agent_id'  => $context->agentId,
                    'exception' => $e::class,
                    'message'   => $e->getMessage(),
                ],
            );

            return null;
        }
    }

    /**
     * Whether the model that served the call was the installation's.
     *
     * Prefer the configuration ID captured for the call. Older cores
     * expose only the agent, so resolve its effective configuration as a
     * compatibility fallback.
     */
    private function llmIsInstallationScoped(MeteringContext $context, LlmSubject $subject): ?bool
    {
        $fields = get_object_vars($subject);
        if (isset($fields['llmConfigId'])) {
            $id = $fields['llmConfigId'];
            if (!is_int($id)) {
                return null;
            }

            $config = LLMDriverConfiguration::query()->find($id);
            return $config === null ? null : (bool) $config->is_global;
        }

        return $this->agentUsesGlobalConfig($context);
    }

    private function agentUsesGlobalConfig(MeteringContext $context): ?bool
    {
        $agent = Agent::query()->find($context->agentId);

        if ($agent === null) {
            $this->logger?->warning(
                'The agent of a metered call is gone — the event is recorded but not billed',
                ['agent_id' => $context->agentId],
            );

            return null;
        }

        $config = $this->preferences()->getEffectiveConfigForAgent($agent);

        if ($config === null) {
            $this->logger?->warning(
                'The agent of a metered call has no configuration — the event is recorded but not billed',
                ['agent_id' => $context->agentId],
            );

            return null;
        }

        return (bool) $config->is_global;
    }

    private function toolIsInstallationScoped(ToolSubject $subject): ?bool
    {
        return match (get_object_vars($subject)['credentialSource'] ?? null) {
            'principal' => false,
            'installation', null => true,
            default => null,
        };
    }

    /**
     * The resolver, built once.
     *
     * It is constructed here rather than injected: it is core's service,
     * not the plugin's, and the container has no binding for it.
     */
    private function preferences(): LLMConfigPreferences
    {
        return $this->preferences ??= new LLMConfigPreferences();
    }
}
