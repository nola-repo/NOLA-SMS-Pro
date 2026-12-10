<?php

/**
 * Scheduled worker for coalesced central-GHL balance updates.
 *
 * This work is deliberately separated from SMS dispatch: a GHL slowdown must
 * never delay or fail an SMS send.
 */
ini_set('display_errors', '0');
error_reporting(E_ALL);
set_time_limit(55);

require_once __DIR__ . '/../cors.php';
header('Content-Type: application/json');

require_once __DIR__ . '/../webhook/firestore_client.php';
require_once __DIR__ . '/../services/GhlBalanceSyncQueue.php';
require_once __DIR__ . '/../services/CreditManager.php';
require_once __DIR__ . '/../services/NotificationService.php';

$isCli = PHP_SAPI === 'cli';
if (!$isCli) {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed.']);
        exit;
    }

    $cronSecret = (string)(getenv('CRON_SECRET') ?: '');
    $providedSecret = (string)($_SERVER['HTTP_X_CRON_SECRET'] ?? '');
    if ($cronSecret === '' || !hash_equals($cronSecret, $providedSecret)) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Unauthorized.']);
        exit;
    }
}

$db = get_firestore();
$workerId = 'ghl_balance_sync_' . getmypid() . '_' . bin2hex(random_bytes(3));
$startedAt = microtime(true);
$summary = [
    'status' => 'ok',
    'worker_id' => $workerId,
    'claimed' => 0,
    'synced' => 0,
    'skipped' => 0,
    'retried' => 0,
    'failed' => 0,
];

try {
    // Process one location per invocation. GHL requests can take several
    // seconds each, and the scheduler's deadline must leave room for retries.
    foreach (GhlBalanceSyncQueue::dueDocuments($db, 1) as $snapshot) {
        if ((microtime(true) - $startedAt) >= 48) {
            break;
        }

        $docRef = $snapshot->reference();
        $claim = GhlBalanceSyncQueue::claim($db, $docRef, $workerId);
        if ($claim === null) {
            continue;
        }
        $summary['claimed']++;

        $locationId = trim((string)($claim['location_id'] ?? ''));
        if ($locationId === '') {
            GhlBalanceSyncQueue::fail($db, $docRef, $claim, 'Queue record has no location ID.');
            $summary['retried']++;
            continue;
        }

        try {
            $balance = (new CreditManager())->get_balance($locationId);
            $contactId = NotificationService::syncCentralBalanceContact($db, $locationId, $balance, true);
            $outcome = $contactId !== null ? 'completed' : 'skipped';

            // Low-balance alerts also use the central GHL API. Keep them out
            // of the SMS request, and isolate notification failures so they
            // do not cause the balance sync itself to be replayed.
            try {
                NotificationService::checkLowBalance($db, $locationId, $balance);
            } catch (\Throwable $notificationError) {
                error_log('[ghl_balance_sync][LOW_BALANCE_ALERT_FAILED] ' . json_encode([
                    'queue_id' => $docRef->id(),
                    'location_hash' => substr(hash('sha256', $locationId), 0, 16),
                    'error' => substr($notificationError->getMessage(), 0, 300),
                    'worker_id' => $workerId,
                ]));
            }

            GhlBalanceSyncQueue::complete($db, $docRef, $claim, $outcome);
            $summary[$contactId !== null ? 'synced' : 'skipped']++;
            error_log('[ghl_balance_sync][DONE] ' . json_encode([
                'queue_id' => $docRef->id(),
                'generation' => (int)($claim['claimed_generation'] ?? 0),
                'outcome' => $outcome,
                'worker_id' => $workerId,
            ]));
        } catch (\Throwable $e) {
            GhlBalanceSyncQueue::fail($db, $docRef, $claim, $e->getMessage());
            $summary['retried']++;
            error_log('[ghl_balance_sync][RETRY] ' . json_encode([
                'queue_id' => $docRef->id(),
                'generation' => (int)($claim['claimed_generation'] ?? 0),
                'attempt' => (int)($claim['attempts'] ?? 0),
                'error' => substr($e->getMessage(), 0, 300),
                'worker_id' => $workerId,
            ]));
        }
    }
} catch (\Throwable $e) {
    $summary['status'] = 'error';
    $summary['failed']++;
    error_log('[ghl_balance_sync][FATAL] ' . json_encode([
        'worker_id' => $workerId,
        'error' => substr($e->getMessage(), 0, 500),
    ]));
}

$summary['elapsed_ms'] = round((microtime(true) - $startedAt) * 1000, 1);
error_log('[ghl_balance_sync][SUMMARY] ' . json_encode($summary));
echo json_encode($summary);
