<?php

/** @var array $config */

require_once '../lib/boot.php';

use Photobooth\Service\LoggerService;

header('Content-Type: application/json');

$logger = LoggerService::getInstance()->getLogger('main');

$printerName = trim($config['print']['cups_printer_name'] ?? '');

if ($printerName === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'No printer configured.']);
    exit;
}

$escapedName = escapeshellarg($printerName);

shell_exec('cancel -a ' . $escapedName . ' 2>/dev/null');
shell_exec('cupsenable ' . $escapedName . ' 2>/dev/null');

$statusOutput = (string) shell_exec('lpstat -p ' . $escapedName . ' 2>/dev/null');
$stillPaused = str_contains($statusOutput, 'disabled') || str_contains($statusOutput, 'paused');

$logger->info('Printer resume requested', [
    'printer' => $printerName,
    'stillPaused' => $stillPaused,
]);

echo json_encode([
    'success' => !$stillPaused,
    'paused' => $stillPaused,
]);
