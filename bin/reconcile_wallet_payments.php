<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/autoload.php';

use HektaPay\Database\Connection;
use HektaPay\Payment\PaymentOrchestrator;
use HektaPay\Services\WebhookDispatcher;

Connection::loadEnvironment();

$limit = 100;
$apply = in_array('--apply', $argv, true);
foreach ($argv as $argument) {
    if (preg_match('/^--limit=(\d+)$/', $argument, $matches)) {
        $limit = (int) $matches[1];
    }
}

try {
    $db = Connection::create();
    $report = (new PaymentOrchestrator($db, new WebhookDispatcher($db)))
        ->reconcileWalletPayments($limit, $apply);
    echo json_encode(['mode' => $apply ? 'apply' : 'dry-run', 'report' => $report], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
    if (!$apply) {
        echo "No invoice state changed. Re-run with --apply to record verified refunds and emit callbacks.\n";
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Wallet payment reconciliation failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
