<?php

/**
 * Durable, coalescing queue for non-critical GHL balance-field updates.
 *
 * One document per location keeps repeated SMS deductions from producing a
 * backlog of identical GHL contact updates. A generation counter ensures a
 * balance change made while a worker is syncing schedules one more pass.
 */
final class GhlBalanceSyncQueue
{
    private const COLLECTION = 'ghl_balance_sync_queue';
    private const MAX_ATTEMPTS = 8;

    public static function enqueue($db, string $locationId): void
    {
        $locationId = trim($locationId);
        if ($locationId === '') {
            return;
        }

        $docId = 'loc_' . hash('sha256', $locationId);
        $docRef = $db->collection(self::COLLECTION)->document($docId);
        $nowTs = new \Google\Cloud\Core\Timestamp(new \DateTimeImmutable());

        // A single atomic increment coalesces changes without adding a second
        // Firestore transaction to the SMS request. If a worker is active, its
        // generation check schedules one more pass when it finishes.
        $docRef->set([
            'location_id' => $locationId,
            'status' => 'pending',
            'generation' => \Google\Cloud\Firestore\FieldValue::increment(1),
            'attempts' => 0,
            'next_attempt_at' => $nowTs,
            'updated_at' => $nowTs,
            'last_error' => null,
        ], ['merge' => true]);
    }

    public static function dueDocuments($db, int $limit = 30): array
    {
        $docs = [];
        $nowTs = new \Google\Cloud\Core\Timestamp(new \DateTimeImmutable());
        $queries = [
            $db->collection(self::COLLECTION)
                ->where('status', '=', 'pending')
                ->where('next_attempt_at', '<=', $nowTs)
                ->orderBy('next_attempt_at', 'asc')
                ->limit($limit),
            $db->collection(self::COLLECTION)
                ->where('status', '=', 'processing')
                ->where('lease_expires_at', '<=', $nowTs)
                ->orderBy('lease_expires_at', 'asc')
                ->limit($limit),
        ];

        foreach ($queries as $query) {
            foreach ($query->documents() as $snapshot) {
                if ($snapshot->exists()) {
                    $docs[$snapshot->id()] = $snapshot;
                }
            }
        }

        return array_values($docs);
    }

    public static function claim($db, $docRef, string $workerId): ?array
    {
        return $db->runTransaction(function ($transaction) use ($docRef, $workerId) {
            $snapshot = $transaction->snapshot($docRef);
            if (!$snapshot->exists()) {
                return null;
            }

            $data = $snapshot->data();
            $now = new \DateTimeImmutable();
            $status = (string)($data['status'] ?? '');
            $nextAttempt = self::timestampSeconds($data['next_attempt_at'] ?? null);
            $leaseUntil = self::timestampSeconds($data['lease_expires_at'] ?? null);
            $leaseActive = $leaseUntil > $now->getTimestamp() && !empty($data['worker_id']);
            if ($leaseActive) {
                return null;
            }
            $isDue = ($status === 'pending' && ($nextAttempt === 0 || $nextAttempt <= $now->getTimestamp()))
                || ($status === 'processing' && $leaseUntil > 0 && $leaseUntil <= $now->getTimestamp());
            if (!$isDue) {
                return null;
            }

            $generation = (int)($data['generation'] ?? 0);
            $attempts = (int)($data['attempts'] ?? 0) + 1;
            $leaseTs = new \Google\Cloud\Core\Timestamp($now->modify('+50 seconds'));
            $nowTs = new \Google\Cloud\Core\Timestamp($now);

            $transaction->set($docRef, [
                'status' => 'processing',
                'attempts' => $attempts,
                'claimed_generation' => $generation,
                'worker_id' => $workerId,
                'lease_expires_at' => $leaseTs,
                'updated_at' => $nowTs,
            ], ['merge' => true]);

            $data['attempts'] = $attempts;
            $data['claimed_generation'] = $generation;
            $data['worker_id'] = $workerId;
            return $data;
        });
    }

    public static function complete($db, $docRef, array $claim, string $outcome): void
    {
        self::finish($db, $docRef, $claim, $outcome, null, true);
    }

    public static function fail($db, $docRef, array $claim, string $error): void
    {
        self::finish($db, $docRef, $claim, 'retry', $error, false);
    }

    private static function finish($db, $docRef, array $claim, string $outcome, ?string $error, bool $success): void
    {
        $db->runTransaction(function ($transaction) use ($docRef, $claim, $outcome, $error, $success) {
            $snapshot = $transaction->snapshot($docRef);
            if (!$snapshot->exists()) {
                return;
            }

            $current = $snapshot->data();
            if (($current['worker_id'] ?? null) !== ($claim['worker_id'] ?? null)) {
                return;
            }

            $now = new \DateTimeImmutable();
            $nowTs = new \Google\Cloud\Core\Timestamp($now);
            $generationChanged = (int)($current['generation'] ?? 0) !== (int)($claim['claimed_generation'] ?? -1);
            $attempts = (int)($claim['attempts'] ?? 0);

            if ($generationChanged) {
                $transaction->set($docRef, [
                    'status' => 'pending',
                    'attempts' => 0,
                    'next_attempt_at' => $nowTs,
                    'last_error' => null,
                    'worker_id' => null,
                    'lease_expires_at' => null,
                    'claimed_generation' => null,
                    'updated_at' => $nowTs,
                ], ['merge' => true]);
                return;
            }

            if ($success) {
                $transaction->set($docRef, [
                    'status' => $outcome,
                    'completed_at' => $nowTs,
                    'last_error' => null,
                    'worker_id' => null,
                    'lease_expires_at' => null,
                    'claimed_generation' => null,
                    'updated_at' => $nowTs,
                ], ['merge' => true]);
                return;
            }

            $terminal = $attempts >= self::MAX_ATTEMPTS;
            $backoffMinutes = [1 => 1, 2 => 5, 3 => 15, 4 => 30, 5 => 60, 6 => 180, 7 => 360];
            $delay = $backoffMinutes[$attempts] ?? 360;
            $nextAttempt = $now->modify('+' . $delay . ' minutes');
            $transaction->set($docRef, [
                'status' => $terminal ? 'failed' : 'pending',
                'next_attempt_at' => new \Google\Cloud\Core\Timestamp($nextAttempt),
                'last_error' => substr((string)$error, 0, 500),
                'worker_id' => null,
                'lease_expires_at' => null,
                'claimed_generation' => null,
                'updated_at' => $nowTs,
            ], ['merge' => true]);
        });
    }

    public static function timestampSeconds($value): int
    {
        if ($value instanceof \Google\Cloud\Core\Timestamp) {
            return $value->get()->getTimestamp();
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }
        if (is_numeric($value)) {
            return (int)$value;
        }
        if (is_string($value) && trim($value) !== '') {
            $parsed = strtotime($value);
            return $parsed === false ? 0 : $parsed;
        }
        return 0;
    }
}
