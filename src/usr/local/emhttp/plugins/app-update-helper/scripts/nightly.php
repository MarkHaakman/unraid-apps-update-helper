<?php

// Started by cron every night at 03:00 (the .cron file the plugin installs). When automatic backup & update is
// enabled, it waits a random time, so the run starts between 03:00 and 06:00 and scheduled tasks of the apps
// themselves get their turn too, and then queues the nightly job for the worker.
// `php nightly.php --now` skips the wait.

require_once __DIR__ . '/../include/common.php';

const AUH_NIGHTLY_WINDOW = 3 * 3600;

/**
 * Reads the settings file each time, so a change made during the wait counts.
 *
 * @phpstan-impure
 */
function auhAutoEnabled(): bool
{
    return (auhLoadConfig()['auto_enabled'] ?? 'no') === 'yes';
}

if ( ! auhAutoEnabled()) {
    exit(0);
}

// One run per night, even if cron or a user starts this script twice.
auhEnsureStateDir();
$lock = fopen(AUH_NIGHTLY_LOCK, 'c');
if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

$arguments = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
if ( ! in_array('--now', $arguments, true)) {
    sleep(random_int(0, AUH_NIGHTLY_WINDOW - 1));
}

// The settings may have changed while waiting.
if ( ! auhAutoEnabled()) {
    exit(0);
}

auhEnqueueJob('', AUH_MODE_NIGHTLY);
auhStartWorker();
