<?php

// Version table for the Docker tab: every container's installed and newest version, in start order, plus whether the
// nightly run would update it (auto, only when automatic backup & update is enabled).

require_once __DIR__ . '/include/versions.php';

header('Content-Type: application/json');

$config      = auhLoadConfig();
$autoEnabled = ($config['auto_enabled'] ?? 'no') === 'yes';

$results = [];
foreach (auhVersionRows() as $row) {
    $results[] = $row + ['auto' => $autoEnabled && $row['update_type'] !== '' ? auhAutoUpdateStatus($row, $config) : null];
}

echo json_encode($results);
