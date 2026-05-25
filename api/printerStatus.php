<?php

/** @var array $config */

require_once '../lib/boot.php';

header('Content-Type: application/json');

$printerName = trim($config['print']['cups_printer_name'] ?? '');

if ($printerName === '') {
    echo json_encode(['enabled' => false]);
    exit;
}

$escapedName = escapeshellarg($printerName);

$statusOutput = (string) shell_exec('lpstat -p ' . $escapedName . ' 2>/dev/null');
$paused = str_contains($statusOutput, 'disabled') || str_contains($statusOutput, 'paused');

$jobOutput = (string) shell_exec('lpstat -o ' . $escapedName . ' 2>/dev/null');
$jobCount = $jobOutput !== '' ? count(array_filter(explode("\n", trim($jobOutput)))) : 0;

echo json_encode([
    'enabled' => true,
    'paused' => $paused,
    'jobCount' => $jobCount,
    'printerName' => $printerName,
]);
