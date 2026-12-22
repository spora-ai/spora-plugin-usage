<?php

declare(strict_types=1);

namespace Spora\Plugins\Usage\Settings;

use Spora\Settings\PluginSettingsProviderInterface;
use Spora\Settings\SettingDefinition;

/**
 * The operator settings the plugin needs.
 *
 * The key is given bare: the host rewrites `retention_days` into
 * `SPORA_USAGE_RETENTION_DAYS` and owns the namespace, so the plugin states
 * one key and the host decides what it is called.
 */
final class UsageSettingsProvider implements PluginSettingsProviderInterface
{
    public function slug(): string
    {
        return 'usage';
    }

    /**
     * @return list<SettingDefinition>
     */
    public function settings(): array
    {
        return [
            new SettingDefinition(
                key: 'retention_days',
                label: 'Retention (days)',
                type: SettingDefinition::TYPE_NUMBER,
                default: 90,
                group: 'plugin:usage',
                section: 'plugins',
                description: 'Days to keep detailed ledger rows when the retention script runs. The current month '
                    . 'with a two-day time-zone buffer and aggregate buckets are always kept.',
                min: 1,
            ),
        ];
    }
}
