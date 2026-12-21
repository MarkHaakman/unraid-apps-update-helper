<?php

// Job endpoint for the Docker tab page.
//   POST action=enqueue container=<name> mode=update|backup_update|backup|restore [archive=<file>] (+ csrf_token)
//   GET  action=backups container=<name>                  -> backups of the container
//   GET  action=status [job=<id> offset=<bytes>]   -> job list and log tail

require_once __DIR__ . '/include/common.php';

header('Content-Type: application/json');

/**
 * @param array<string, mixed> $data
 */
function auhRespond(array $data, int $httpCode = 200): never
{
    http_response_code($httpCode);
    echo json_encode($data);
    exit;
}

function auhParam(string $key): string
{
    $value = $_REQUEST[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

$action = auhParam('action');

if ($action === 'enqueue') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        auhRespond(['error' => 'POST required'], 405);
    }

    $container = auhParam('container');
    $mode      = auhParam('mode');

    if ( ! in_array($mode, AUH_MODES, true)) {
        auhRespond(['error' => 'Invalid mode'], 400);
    }
    if ( ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/', $container) || auhInspectContainer($container) === null) {
        auhRespond(['error' => 'Unknown container'], 400);
    }
    // A backup only needs the container's mounts; updating and restoring go through its template
    if ($mode !== 'backup' && ! auhHasUserTemplate($container)) {
        auhRespond(['error' => 'Not managed by Unraid Docker templates'], 400);
    }
    if (in_array($mode, ['backup', 'backup_update'], true) && ! auhBackupDestinationValid(auhLoadConfig())) {
        auhRespond(['error' => 'Backup destination is not configured, missing or not writable'], 400);
    }

    $archive = '';
    if ($mode === 'restore') {
        $archive = auhParam('archive');
        if (auhResolveArchive(auhLoadConfig(), $container, $archive) === null) {
            auhRespond(['error' => 'Unknown backup archive'], 400);
        }
    }

    $job = auhEnqueueJob($container, $mode, $archive);
    auhStartWorker();
    auhRespond(['job' => $job]);
}

if ($action === 'backups') {
    $container = auhParam('container');
    if ( ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/', $container)) {
        auhRespond(['error' => 'Unknown container'], 400);
    }
    auhRespond(['backups' => auhListBackups(auhLoadConfig(), $container)]);
}

if ($action === 'status') {
    $jobs = auhReadJobs();

    // Safety net: restart the worker if jobs are waiting but nothing is processing them, or if a nightly run died
    // with containers stopped (a new worker starts those first).
    $waiting = is_file(AUH_NIGHTLY_STOPPED);
    foreach ($jobs as $job) {
        $waiting = $waiting || $job['status'] === AUH_STATUS_QUEUED;
    }
    if ($waiting && ! auhWorkerRunning()) {
        auhStartWorker();
    }

    $response = ['jobs' => $jobs];

    $jobId = auhParam('job');
    if ($jobId !== '') {
        $offset  = max(0, (int)auhParam('offset'));
        $logFile = auhJobLogPath($jobId);
        $content = '';
        if (is_file($logFile)) {
            $size = filesize($logFile);
            if ($size !== false && $size < $offset) {
                $offset = 0;
            }
            $read = file_get_contents($logFile, false, null, $offset);
            if (is_string($read)) {
                $content = $read;
            }
        }
        $response['log'] = ['job' => $jobId, 'content' => $content, 'offset' => $offset + strlen($content)];
    }

    auhRespond($response);
}

auhRespond(['error' => 'Unknown action'], 400);
