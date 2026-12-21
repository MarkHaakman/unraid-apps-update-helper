<?php

// App-specific handling for backups and updates. Every container gets a handler: the first one in
// auhHandlerFor() whose matches() accepts it, or the default one, which changes nothing.
// Used by scripts/worker.php, whose helpers (auhLog, auhPullImage, AuhJobFailed, ...) the handlers call, and by
// api.php for updateNote() only, so a handler may call worker helpers in its other methods only.

class AuhContainerHandler
{
    /**
     * Whether this handler is meant for the container.
     *
     * @param array<mixed> $info docker inspect output
     */
    public static function matches(array $info): bool
    {
        return true;
    }

    /**
     * Name shown in the job log when a handler other than the default one is used.
     */
    public function label(): string
    {
        return '';
    }

    /**
     * Extra tar options, used both when creating and when extracting a backup.
     */
    public function tarOptions(): string
    {
        return '';
    }

    /**
     * Whether the configured backup exclusions apply.
     */
    public function useExclusions(): bool
    {
        return true;
    }

    /**
     * Runs before the container is updated (after its backup, if any). Throws AuhJobFailed to skip the update.
     */
    public function beforeUpdate(string $name, string $logFile): void
    {
    }

    /**
     * Runs when the update itself failed after beforeUpdate() succeeded, to undo what beforeUpdate() changed.
     */
    public function updateFailed(string $name, string $logFile): void
    {
    }

    /**
     * Something the user must know about a successful job, such as a changed config file, or ''. Sent as an Unraid
     * alert, because updates may run unattended.
     */
    public function notice(): string
    {
        return '';
    }

    /**
     * What an update of this container does beyond the usual, for the confirmation dialog, or ''. A container with
     * a note is always asked about, even for a patch or build update.
     */
    public function updateNote(): string
    {
        return '';
    }
}

// After the base class: a class can only extend one that is already defined.
require_once __DIR__ . '/handlers/opencloud.php';

/**
 * @param array<mixed> $info docker inspect output
 */
function auhHandlerFor(array $info): AuhContainerHandler
{
    foreach ([AuhOpenCloudHandler::class] as $class) {
        if ($class::matches($info)) {
            return new $class();
        }
    }
    return new AuhContainerHandler();
}

/**
 * The container's image reference (repo[:tag]) from docker inspect output, or ''.
 *
 * @param array<mixed> $info
 */
function auhContainerImage(array $info): string
{
    return is_array($info['Config'] ?? null) && is_string($info['Config']['Image'] ?? null) ? $info['Config']['Image'] : '';
}

/**
 * The value of an environment variable of the container, or null when it isn't set.
 *
 * @param array<mixed> $info
 */
function auhContainerEnv(array $info, string $key): ?string
{
    $env = is_array($info['Config'] ?? null) && is_array($info['Config']['Env'] ?? null) ? $info['Config']['Env'] : [];
    foreach ($env as $entry) {
        if (is_string($entry) && str_starts_with($entry, "{$key}=")) {
            return substr($entry, strlen($key) + 1);
        }
    }
    return null;
}

/**
 * Host path of the bind mount at $destination inside the container, or ''.
 *
 * @param array<mixed> $info
 */
function auhMountSource(array $info, string $destination): string
{
    $mounts = is_array($info['Mounts'] ?? null) ? $info['Mounts'] : [];
    foreach ($mounts as $mount) {
        if ( ! is_array($mount) || ($mount['Type'] ?? null) !== 'bind' || ! is_string($mount['Source'] ?? null) || ! is_string($mount['Destination'] ?? null)) {
            continue;
        }
        if (rtrim($mount['Destination'], '/') === rtrim($destination, '/')) {
            return rtrim($mount['Source'], '/');
        }
    }
    return '';
}
