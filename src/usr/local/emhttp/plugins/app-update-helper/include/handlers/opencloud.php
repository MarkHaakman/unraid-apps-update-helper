<?php

/**
 * OpenCloud (opencloudeu/opencloud and opencloudeu/opencloud-rolling).
 *
 * - Its storage keeps file and space metadata in user.* extended attributes, so backups keep those (and numeric
 *   owners), and skip the exclusions, which could match a user's own folders.
 * - A new version can need new keys in opencloud.yaml. Before updating, `opencloud init --diff` of the new image
 *   compares a freshly generated config with the current one and writes the difference as opencloud.config.patch,
 *   which is applied when `patch --dry-run` succeeds. It is a full diff, so it also removes or changes lines the
 *   generator doesn't produce: fine for a config that is entirely generated (the user's choice), and every change
 *   raises an alert. A failed dry-run stops the update. Never `init --force-overwrite`: that regenerates every secret.
 */
class AuhOpenCloudHandler extends AuhContainerHandler
{
    private const CONFIG_FILE = 'opencloud.yaml';
    private const PATCH_FILE  = 'opencloud.config.patch';

    /** Copy of opencloud.yaml from before the patch, put back if the update fails. */
    private string $configCopy = '';
    private string $configFile = '';
    private string $notice     = '';
    /** The container's image reference and the image ID it ran before beforeUpdate() pulled the tag. */
    private string $image      = '';
    private string $oldImageId = '';

    public static function matches(array $info): bool
    {
        return preg_match('#(^|/)opencloudeu/opencloud(-rolling)?(:[^/:@]+)?(@sha256:[0-9a-f]+)?$#', auhContainerImage($info)) === 1;
    }

    public function label(): string
    {
        return 'OpenCloud';
    }

    public function tarOptions(): string
    {
        return '--xattrs ' . escapeshellarg('--xattrs-include=user.*') . ' --numeric-owner';
    }

    public function useExclusions(): bool
    {
        return false;
    }

    public function beforeUpdate(string $name, string $logFile): void
    {
        $info             = auhInspectContainer($name);
        $this->image      = $info === null ? '' : auhContainerImage($info);
        $this->oldImageId = $info !== null && is_string($info['Image'] ?? null) ? $info['Image'] : '';
        try {
            $this->checkConfig($name, $logFile);
        } catch (Throwable $e) {
            $this->undo($logFile);
            throw $e;
        }
    }

    /**
     * Pulls the new image and brings opencloud.yaml up to date for it. Throws to skip the update.
     */
    private function checkConfig(string $name, string $logFile): void
    {
        $info = auhInspectContainer($name);
        if ($info === null) {
            throw new AuhJobFailed("Container {$name} not found.");
        }
        $configDir = auhContainerEnv($info, 'OC_CONFIG_DIR')     ?? '/etc/opencloud';
        $dataDir   = auhContainerEnv($info, 'OC_BASE_DATA_PATH') ?? '/var/lib/opencloud';
        $configSrc = auhMountSource($info, $configDir);
        $dataSrc   = auhMountSource($info, $dataDir);
        if ($configSrc === '' || ! is_file("{$configSrc}/" . self::CONFIG_FILE)) {
            throw new AuhJobFailed("Cannot check OpenCloud's config: no " . self::CONFIG_FILE . " in a folder mapped to {$configDir}.");
        }
        $this->configFile = "{$configSrc}/" . self::CONFIG_FILE;
        $patchFile        = "{$configSrc}/" . self::PATCH_FILE;

        $image = auhContainerImage($info);
        auhLog($logFile, "Pulling {$image} to check OpenCloud's config against it...");
        $imageId = auhPullImage($image, $logFile);
        if ($imageId === '') {
            throw new AuhJobFailed("Could not pull {$image}.");
        }

        // Run as the container's user, with its config and data folders at the same places.
        $user = is_array($info['Config'] ?? null) && is_string($info['Config']['User'] ?? null) ? $info['Config']['User'] : '';
        $run  = 'docker run --rm --network none'
            . ($user !== '' ? ' --user ' . escapeshellarg($user) : '')
            . ' -e ' . escapeshellarg("HOME={$dataDir}")
            . ' -e ' . escapeshellarg("OC_CONFIG_DIR={$configDir}")
            . ' -e ' . escapeshellarg("OC_BASE_DATA_PATH={$dataDir}")
            . ' -v ' . escapeshellarg("{$configSrc}:{$configDir}")
            . ($dataSrc !== '' ? ' -v ' . escapeshellarg("{$dataSrc}:{$dataDir}") : '');

        // A patch left by an earlier check would be mistaken for this one's.
        if (is_file($patchFile) && ! unlink($patchFile)) {
            throw new AuhJobFailed("Cannot remove the old {$patchFile}.");
        }
        // Generate the config the way it was first made: with or without --insecure.
        $current  = (string)file_get_contents($this->configFile);
        $insecure = preg_match('/^\s*insecure:\s*true\s*$/mi', $current) === 1 ? 'true' : 'false';
        auhLog($logFile, "Checking OpenCloud's config with init --diff --insecure {$insecure}...");
        if ($this->run("{$run} " . escapeshellarg($imageId) . " init --diff --insecure {$insecure}", $logFile) !== 0) {
            throw new AuhJobFailed('opencloud init --diff failed; the update was skipped.');
        }
        if ( ! is_file($patchFile)) {
            auhLog($logFile, 'OpenCloud\'s config is up to date.');
            return;
        }

        $patch   = (string)file_get_contents($patchFile);
        $changes = $this->changedLines($patch);
        foreach ($changes as $line) {
            file_put_contents($logFile, '    ' . $this->redact($line) . "\n", FILE_APPEND);
        }
        $added   = count(array_filter($changes, fn (string $l): bool => str_starts_with($l, '+')));
        $removed = count($changes) - $added;

        $stat = stat($this->configFile);
        if ($stat === false) {
            throw new AuhJobFailed("Cannot read {$this->configFile}.");
        }
        $copy = "{$this->configFile}.auh-" . date('Ymd_His');
        if ( ! copy($this->configFile, $copy) || ! chmod($copy, $stat['mode'] & 07777) || ! chown($copy, $stat['uid']) || ! chgrp($copy, $stat['gid'])) {
            throw new AuhJobFailed("Cannot copy {$this->configFile} to {$copy}.");
        }
        $this->configCopy = $copy;

        auhLog($logFile, "Patching " . self::CONFIG_FILE . " (+{$added} / -{$removed} lines, previous version kept as {$copy})...");
        $script = 'cd "$1" && patch --dry-run ' . self::CONFIG_FILE . ' < ' . self::PATCH_FILE . ' && patch ' . self::CONFIG_FILE . ' < ' . self::PATCH_FILE;
        if ($this->run("{$run} --entrypoint /bin/sh " . escapeshellarg($imageId) . ' -c ' . escapeshellarg($script) . ' sh ' . escapeshellarg($configDir), $logFile) !== 0) {
            throw new AuhJobFailed("The new OpenCloud version needs config changes, but {$patchFile} does not apply to {$this->configFile}, so the update was skipped. "
                . 'Apply it by hand (keep the file -rw------- and its owner), then update again. '
                . 'Never use opencloud init --force-overwrite: it regenerates every secret.');
        }
        @unlink($patchFile);

        // OpenCloud refuses a config others can read; patch should keep mode and owner, but make sure.
        clearstatcache(true, $this->configFile);
        $after = stat($this->configFile);
        if ($after === false || ($after['mode'] & 07777) !== ($stat['mode'] & 07777) || $after['uid'] !== $stat['uid'] || $after['gid'] !== $stat['gid']) {
            auhLog($logFile, 'Restoring the mode and owner of ' . self::CONFIG_FILE . '.');
            chmod($this->configFile, $stat['mode'] & 07777);
            chown($this->configFile, $stat['uid']);
            chgrp($this->configFile, $stat['gid']);
        }
        $this->notice = "The update changed {$this->configFile} (+{$added} / -{$removed} lines, see the job log). "
            . "The previous config is kept as {$copy}. Check that OpenCloud works.";
    }

    public function notice(): string
    {
        return $this->notice;
    }

    public function updateNote(): string
    {
        return 'Before the update, the new version checks opencloud.yaml. Changes it needs are applied automatically '
            . '(the previous file is kept next to it) and raise an alert. If they cannot be applied, the update is skipped.';
    }

    public function updateFailed(string $name, string $logFile): void
    {
        // update_container can fail after recreating the container on the new image: that version needs the
        // patched config, so only roll back while the container still runs the old image.
        $info      = auhInspectContainer($name);
        $currentId = $info !== null && is_string($info['Image'] ?? null) ? $info['Image'] : '';
        if ($currentId !== '' && $currentId === $this->oldImageId) {
            $this->undo($logFile);
        } elseif ($this->configCopy !== '') {
            auhLog($logFile, 'The container no longer runs the previous image, so the patched ' . self::CONFIG_FILE . ' stays.');
            $this->notice = "{$this->configFile} was patched for the new OpenCloud version and stays that way, because the container no longer runs "
                . "the previous image. The previous config is kept as {$this->configCopy}.";
        }
    }

    /**
     * Puts the previous opencloud.yaml back and points the image tag at the image the container still runs, so
     * Unraid keeps offering the update and nothing recreates the container on the new image with the old config.
     */
    private function undo(string $logFile): void
    {
        if ($this->configCopy !== '') {
            if (rename($this->configCopy, $this->configFile)) {
                auhLog($logFile, 'Put the previous ' . self::CONFIG_FILE . ' back.');
                $this->notice = '';
            } else {
                auhLog($logFile, "ERROR: could not put the previous config back; it is still at {$this->configCopy}.");
                $this->notice = "The previous {$this->configFile} could not be put back; it is still at {$this->configCopy}.";
            }
            $this->configCopy = '';
        }
        if ($this->image !== '' && $this->oldImageId !== '' && auhImageId($this->image) !== $this->oldImageId) {
            auhLog($logFile, "Pointing {$this->image} back at the image the container runs...");
            auhTagImage($this->oldImageId, $this->image, $logFile);
        }
    }

    /**
     * Runs a command and logs its output with secrets masked (init --diff prints the whole patch).
     */
    private function run(string $command, string $logFile): int
    {
        $output   = [];
        $exitCode = 0;
        exec("{$command} 2>&1", $output, $exitCode);
        foreach ($output as $line) {
            $clean = trim($this->redact($line));
            if ($clean !== '' && ! preg_match('/^(---|\+\+\+|@@|[+ -])/', $line)) {
                file_put_contents($logFile, "    {$clean}\n", FILE_APPEND);
            }
        }
        return $exitCode;
    }

    /**
     * The added and removed lines of a unified diff.
     *
     * @return list<string>
     */
    private function changedLines(string $patch): array
    {
        $lines = [];
        foreach (explode("\n", $patch) as $line) {
            if (preg_match('/^[+-]/', $line) === 1 && preg_match('/^(\+\+\+|---)( |$)/', $line) !== 1) {
                $lines[] = $line;
            }
        }
        return $lines;
    }

    /**
     * Masks the value of YAML keys that look like secrets.
     */
    private function redact(string $line): string
    {
        return (string)preg_replace('/^([+\- ]?\s*[\w.-]*(?:secret|password|passwd|key|token|jwt)[\w.-]*\s*:\s*)\S.*$/i', '$1***', $line);
    }
}
