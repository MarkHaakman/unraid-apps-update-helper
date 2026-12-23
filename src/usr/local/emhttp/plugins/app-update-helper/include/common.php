<?php

// Shared helpers for the page files, api.php, jobs.php and scripts/worker.php.

const AUH_PLUGIN       = 'app-update-helper';
const AUH_PLUGIN_DIR   = '/usr/local/emhttp/plugins/app-update-helper';
const AUH_CONFIG_FILE  = '/boot/config/plugins/app-update-helper/app-update-helper.cfg';
const AUH_STATE_DIR    = '/tmp/app-update-helper';
const AUH_JOBS_FILE    = AUH_STATE_DIR . '/jobs.json';
const AUH_JOBS_LOCK    = AUH_STATE_DIR . '/jobs.lock';
const AUH_WORKER_LOCK  = AUH_STATE_DIR . '/worker.lock';
const AUH_NIGHTLY_LOCK = AUH_STATE_DIR . '/nightly.lock';
// Containers a nightly run stopped, until it started them again; left behind when its worker died
const AUH_NIGHTLY_STOPPED = AUH_STATE_DIR . '/nightly-stopped.json';
const AUH_LOG_DIR         = AUH_STATE_DIR . '/logs';
const AUH_TEMPLATES_DIR   = '/boot/config/plugins/dockerMan/templates-user';
const AUH_USER_PREFS      = '/boot/config/plugins/dockerMan/userprefs.cfg';
const AUH_AUTOSTART_FILE  = '/var/lib/docker/unraid-autostart';
const AUH_MAX_FINISHED    = 20;
const AUH_MODES           = ['update', 'backup_update', 'backup', 'restore'];
// The nightly run is one job for all containers (container ''), queued by scripts/nightly.php, never by jobs.php.
const AUH_MODE_NIGHTLY   = 'nightly';
const AUH_STATUS_QUEUED  = 'queued';
const AUH_STATUS_RUNNING = 'running';
const AUH_STATUS_DONE    = 'done';
const AUH_STATUS_FAILED  = 'failed';

/**
 * Plugin settings: default.cfg merged with the user's saved config on the flash drive.
 *
 * @return array<string, string>
 */
function auhLoadConfig(): array
{
    $config = [];
    foreach ([AUH_PLUGIN_DIR . '/default.cfg', AUH_CONFIG_FILE] as $file) {
        if ( ! is_file($file)) {
            continue;
        }
        $values = parse_ini_file($file);
        if ( ! is_array($values)) {
            continue;
        }
        foreach ($values as $key => $value) {
            if (is_scalar($value)) {
                $config[(string)$key] = (string)$value;
            }
        }
    }
    return $config;
}

/**
 * Splits a comma-separated config value into trimmed, non-empty entries.
 *
 * @return list<string>
 */
function auhConfigList(string $value): array
{
    return array_values(array_filter(array_map('trim', explode(',', $value)), fn (string $v): bool => $v !== ''));
}

/**
 * The application version from an image's labels or, failing that, from its environment variables (a
 * VERSION/APP_VERSION/IMAGE_VERSION variable or one ending in BUILD_VERSION, like APP_BUILD_VERSION; other *_VERSION
 * variables usually hold the version of a dependency).
 *
 * @param array<mixed> $labels
 * @param array<mixed> $env    "KEY=value" entries, as in an image config's Env
 */
function extractVersionFromLabels(array $labels, array $env = []): string
{
    $fromEnv = null;
    foreach ($env as $entry) {
        if (is_string($entry) && preg_match('/^(?:VERSION|APP_VERSION|IMAGE_VERSION|\w*BUILD_VERSION)=(.+)$/', $entry, $matches)) {
            $fromEnv = $matches[1];
            break;
        }
    }

    $version = $labels['org.opencontainers.image.version']
        ?? $labels['build_version']
        ?? $labels['org.label-schema.version']
        ?? $labels['version']
        ?? $fromEnv
        ?? "Unknown";

    if ( ! is_string($version)) {
        $version = "Unknown";
    }

    if (preg_match('/version:- v?([0-9a-zA-Z.-]+)/', $version, $matches)) {
        return $matches[1];
    }
    return ltrim($version, 'v');
}

/**
 * Whether a version found in an image says something about the application. Not a branch or channel name ("main",
 * "latest", "Unknown"), a commit ("sha-1a2b3c4"), or an Ubuntu release ("24.04"): images built on Ubuntu inherit its
 * version label when they don't set their own.
 */
function auhIsAppVersion(string $version): bool
{
    return preg_match('/\d/', $version) === 1 && preg_match('/^(?:sha-.*|(?:1[4-9]|[2-9]\d)\.(?:04|10))$/', $version) !== 1;
}

/**
 * Whether the configured backup destination is usable.
 *
 * @param array<string, string> $config
 */
function auhBackupDestinationValid(array $config): bool
{
    $destination = $config['backup_destination'] ?? '';
    return $destination !== '' && is_dir($destination) && is_writable($destination);
}

/**
 * @param array<string, string> $config
 */
function auhBackupDir(array $config, string $container): string
{
    return rtrim($config['backup_destination'] ?? '', '/') . '/' . $container;
}

/**
 * Backups of a container, newest first (none without a valid backup destination). Each has the archive file name, its
 * size and the image metadata from the sidecar file (empty if there is none).
 *
 * @param array<string, string> $config
 * @return list<array{archive: string, size: int, mtime: int, image: string, digest: string, version: string}>
 */
function auhListBackups(array $config, string $container): array
{
    $backups = [];
    if ( ! auhBackupDestinationValid($config)) {
        return $backups;
    }
    foreach (glob(auhBackupDir($config, $container) . '/*.tar*') ?: [] as $path) {
        if (str_ends_with($path, '.json') || ! is_file($path)) {
            continue;
        }
        $meta      = auhReadBackupMeta($path);
        $size      = filesize($path);
        $backups[] = [
            'archive' => basename($path),
            'size'    => $size === false ? 0 : $size,
            'mtime'   => filemtime($path) ?: 0,
            'image'   => $meta['image']   ?? '',
            'digest'  => $meta['digest']  ?? '',
            'version' => $meta['version'] ?? '',
        ];
    }
    usort($backups, fn (array $a, array $b): int => $b['mtime'] <=> $a['mtime'] ?: strcmp($b['archive'], $a['archive']));
    return $backups;
}

/**
 * Image metadata stored next to a backup archive by the worker.
 *
 * @return array<string, string>
 */
function auhReadBackupMeta(string $archivePath): array
{
    $raw     = is_file("{$archivePath}.json") ? file_get_contents("{$archivePath}.json") : false;
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    $meta    = [];
    if (is_array($decoded)) {
        foreach ($decoded as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $meta[$key] = $value;
            }
        }
    }
    return $meta;
}

/**
 * Full path of a backup archive of the container, or null if the name is not
 * a plain file name of an existing archive in the container's backup folder
 * (or no valid backup destination is configured).
 *
 * @param array<string, string> $config
 */
function auhResolveArchive(array $config, string $container, string $archive): ?string
{
    if ( ! auhBackupDestinationValid($config) || $archive === '' || $archive !== basename($archive) || ! str_contains($archive, '.tar') || str_ends_with($archive, '.json')) {
        return null;
    }
    $path = auhBackupDir($config, $container) . '/' . $archive;
    return is_file($path) ? $path : null;
}

/**
 * The webGUI CSRF token, needed for POST requests (validated by Unraid's local_prepend.php).
 */
function auhCsrfToken(): string
{
    $file = '/var/local/emhttp/var.ini';
    if ( ! is_file($file)) {
        return '';
    }
    $var = parse_ini_file($file);
    return is_array($var) && is_string($var['csrf_token'] ?? null) ? $var['csrf_token'] : '';
}

/**
 * Containers can only be updated through Unraid's update_container script when
 * they were created from a Docker Manager user template.
 */
function auhHasUserTemplate(string $name): bool
{
    return $name !== '' && is_file(AUH_TEMPLATES_DIR . "/my-{$name}.xml");
}

/**
 * Container names in the order of Unraid's Docker tab, which is also the start order: the order the user arranged
 * them in (dockerMan's userprefs.cfg), or else the autostart file. Containers missing from both aren't listed.
 *
 * @return array<string, int> container name => position
 */
function auhContainerOrder(): array
{
    $names = [];
    if (is_file(AUH_USER_PREFS)) {
        $prefs = parse_ini_file(AUH_USER_PREFS);
        foreach (is_array($prefs) ? $prefs : [] as $name) {
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }
    }
    if ($names === [] && is_file(AUH_AUTOSTART_FILE)) {
        // One container per line, optionally followed by its start delay
        foreach (file(AUH_AUTOSTART_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $names[] = explode(' ', trim($line))[0];
        }
    }
    return array_flip(array_unique($names));
}

/**
 * The wait after starting each container, in seconds, as set in Unraid's Docker tab (the autostart file holds it
 * after the name). Containers without a wait aren't listed.
 *
 * @return array<string, int> container name => seconds
 */
function auhStartWaits(): array
{
    $waits = [];
    if ( ! is_file(AUH_AUTOSTART_FILE)) {
        return $waits;
    }
    foreach (file(AUH_AUTOSTART_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $parts = preg_split('/\s+/', trim($line)) ?: [];
        if (isset($parts[0], $parts[1]) && ctype_digit($parts[1]) && (int)$parts[1] > 0) {
            $waits[$parts[0]] = (int)$parts[1];
        }
    }
    return $waits;
}

function auhEnsureStateDir(): void
{
    if ( ! is_dir(AUH_LOG_DIR)) {
        mkdir(AUH_LOG_DIR, 0755, true);
    }
}

function auhJobLogPath(string $jobId): string
{
    return AUH_LOG_DIR . '/' . basename($jobId) . '.log';
}

/**
 * @return Job|null
 */
function auhNormalizeJob(mixed $raw): ?array
{
    if ( ! is_array($raw) || ! is_string($raw['id'] ?? null) || ! is_string($raw['container'] ?? null)) {
        return null;
    }
    return [
        'id'        => $raw['id'],
        'container' => $raw['container'],
        'mode'      => is_string($raw['mode'] ?? null) ? $raw['mode'] : 'update',
        'archive'   => is_string($raw['archive'] ?? null) ? $raw['archive'] : '',
        'status'    => is_string($raw['status'] ?? null) ? $raw['status'] : AUH_STATUS_FAILED,
        'created'   => is_int($raw['created'] ?? null) ? $raw['created'] : 0,
        'started'   => is_int($raw['started'] ?? null) ? $raw['started'] : 0,
        'finished'  => is_int($raw['finished'] ?? null) ? $raw['finished'] : 0,
        'message'   => is_string($raw['message'] ?? null) ? $raw['message'] : '',
    ];
}

/**
 * @return list<Job>
 */
function auhReadJobsFile(): array
{
    $raw     = is_file(AUH_JOBS_FILE) ? file_get_contents(AUH_JOBS_FILE) : false;
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    $jobs    = [];
    if (is_array($decoded)) {
        foreach ($decoded as $entry) {
            $job = auhNormalizeJob($entry);
            if ($job !== null) {
                $jobs[] = $job;
            }
        }
    }
    return $jobs;
}

/**
 * Runs $fn with exclusive access to the job list and persists whatever it leaves in $jobs.
 *
 * @template T
 * @param callable(list<Job> &$jobs): T $fn
 * @return T
 */
function auhWithJobs(callable $fn): mixed
{
    auhEnsureStateDir();
    $lock = fopen(AUH_JOBS_LOCK, 'c');
    if ($lock === false) {
        throw new RuntimeException('Cannot open ' . AUH_JOBS_LOCK);
    }
    flock($lock, LOCK_EX);
    try {
        $jobs   = auhReadJobsFile();
        $result = $fn($jobs);

        // Keep every active job but only the most recent finished ones.
        $finished = array_filter($jobs, fn (array $j): bool => in_array($j['status'], [AUH_STATUS_DONE, AUH_STATUS_FAILED], true));
        $drop     = array_slice(array_keys($finished), 0, max(0, count($finished) - AUH_MAX_FINISHED));
        foreach ($drop as $index) {
            @unlink(auhJobLogPath($jobs[$index]['id']));
            unset($jobs[$index]);
        }

        file_put_contents(AUH_JOBS_FILE, json_encode(array_values($jobs)));
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * @return list<Job>
 */
function auhReadJobs(): array
{
    return auhWithJobs(fn (array &$jobs): array => $jobs);
}

/**
 * @return Job
 */
function auhEnqueueJob(string $container, string $mode, string $archive = ''): array
{
    return auhWithJobs(function (array &$jobs) use ($container, $mode, $archive): array {
        $job = [
            'id'        => date('Ymd-His') . '-' . bin2hex(random_bytes(3)),
            'container' => $container,
            'mode'      => $mode,
            'archive'   => $archive,
            'status'    => AUH_STATUS_QUEUED,
            'created'   => time(),
            'started'   => 0,
            'finished'  => 0,
            'message'   => '',
        ];
        $jobs[] = $job;
        file_put_contents(auhJobLogPath($job['id']), '');
        return $job;
    });
}

/**
 * Marks the oldest queued job as running and returns it.
 *
 * @return Job|null
 */
function auhClaimNextJob(): ?array
{
    return auhWithJobs(function (array &$jobs): ?array {
        foreach ($jobs as $index => $job) {
            if ($job['status'] === AUH_STATUS_QUEUED) {
                $jobs[$index]['status']  = AUH_STATUS_RUNNING;
                $jobs[$index]['started'] = time();
                return $jobs[$index];
            }
        }
        return null;
    });
}

function auhFinishJob(string $jobId, string $status, string $message = ''): void
{
    auhWithJobs(function (array &$jobs) use ($jobId, $status, $message): void {
        foreach ($jobs as $index => $job) {
            if ($job['id'] === $jobId) {
                $jobs[$index]['status']   = $status;
                $jobs[$index]['finished'] = time();
                $jobs[$index]['message']  = $message;
            }
        }
    });
}

/**
 * Jobs left in "running" state without a worker holding the lock were interrupted.
 */
function auhFailInterruptedJobs(): void
{
    auhWithJobs(function (array &$jobs): void {
        foreach ($jobs as $index => $job) {
            if ($job['status'] === AUH_STATUS_RUNNING) {
                $jobs[$index]['status']   = AUH_STATUS_FAILED;
                $jobs[$index]['finished'] = time();
                $jobs[$index]['message']  = 'Interrupted';
            }
        }
    });
}

function auhHasQueuedJobs(): bool
{
    foreach (auhReadJobs() as $job) {
        if ($job['status'] === AUH_STATUS_QUEUED) {
            return true;
        }
    }
    return false;
}

function auhWorkerRunning(): bool
{
    auhEnsureStateDir();
    $lock = fopen(AUH_WORKER_LOCK, 'c');
    if ($lock === false) {
        return false;
    }
    $free = flock($lock, LOCK_EX | LOCK_NB);
    if ($free) {
        flock($lock, LOCK_UN);
    }
    fclose($lock);
    return ! $free;
}

function auhStartWorker(): void
{
    exec('nohup /usr/bin/php -q ' . escapeshellarg(AUH_PLUGIN_DIR . '/scripts/worker.php') . ' > /dev/null 2>&1 &');
}

/**
 * Parsed `docker inspect` output for a single container, or null if it doesn't exist.
 *
 * @return array<mixed>|null
 */
function auhInspectContainer(string $name): ?array
{
    $output  = shell_exec('docker inspect ' . escapeshellarg($name) . ' 2>/dev/null');
    $decoded = is_string($output) ? json_decode($output, true) : null;
    if ( ! is_array($decoded) || ! is_array($decoded[0] ?? null)) {
        return null;
    }
    return $decoded[0];
}
