<?php

// Version table for the Docker tab: every container's installed and newest version, in start order, plus whether the
// nightly run would update it and in how many nights (auto, only when automatic backup & update is enabled).

require_once __DIR__ . '/include/versions.php';

header('Content-Type: application/json');

$config      = auhLoadConfig();
$autoEnabled = ($config['auto_enabled'] ?? 'no') === 'yes';
$rows        = auhVersionRows();
$tonight     = auhDaysUntilNextRun();

$results = [];
foreach ($rows as $row) {
    $auto = null;
    if ($autoEnabled && $row['update_type'] !== '') {
        $auto           = auhAutoUpdateStatus($row, $config);
        $auto['nights'] = $auto['reason'] === '' ? auhNightsUntilUpdate($auto['wait'], $config, $tonight) : null;
        if ($auto['reason'] === '' && $auto['nights'] === null) {
            $auto['reason'] = 'no update days set';
        }
    }
    $results[] = $row + ['auto' => $auto];
}

echo json_encode($results);
