#!/usr/bin/env php
<?php

declare(strict_types=1);

use Spora\Core\Config;
use Spora\Core\Database;
use Spora\Core\Kernel;
use Spora\Plugins\Usage\Services\UsageRetention;
use Spora\Settings\SettingsRegistry;
use Spora\Settings\SettingsRepository;

if (PHP_SAPI !== 'cli' || !isset($argv[1]) || !is_dir($argv[1] . '/vendor')
    || count($argv) > 3 || (isset($argv[2]) && $argv[2] !== '--execute')) {
    fwrite(STDERR, "Usage: php retention.php /path/to/spora-host [--execute]\n");
    exit(2);
}

define('BASE_PATH', realpath($argv[1]));
require BASE_PATH . '/vendor/autoload.php';

try {
    $container = (new Kernel())->getContainer();
    // Open the configured database without running schema migrations.
    $container->get(Database::class)->bootDatabaseConnectionOnly();
    $config = $container->get(Config::class);
    $config->applySettingsOverlay($container->get(SettingsRepository::class), $container->get(SettingsRegistry::class));
    $days = $config->getInt('SPORA_USAGE_RETENTION_DAYS', 90) ?? 90;
    $execute = isset($argv[2]);
    $result = (new UsageRetention())->clean($days, new DateTimeImmutable(), $execute);
    fwrite(STDOUT, sprintf(
        "%s: ledger=%d reservations=%d cutoff=%s retention_days=%d\n",
        $execute ? 'Deleted' : 'Would delete',
        $result['ledger'],
        $result['reservations'],
        $result['cutoff'],
        $days,
    ));
} catch (Throwable $e) {
    fwrite(STDERR, 'Retention failed: ' . $e->getMessage() . "\n");
    exit(1);
}
