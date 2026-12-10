<?php

require_once __DIR__ . '/../cache_helper.php';
require_once __DIR__ . '/FirestoreId.php';
require_once __DIR__ . '/PhoneNormalizer.php';
require_once __DIR__ . '/ProviderResultService.php';
require_once __DIR__ . '/ReferenceId.php';
require_once __DIR__ . '/ActivityErrorClassifier.php';

class MessageSyncService
{
    public static function recordMessageEvent($db, array $event): array
    {
        $locationId = trim((string)($event['location_id'] ?? ''));
        if ($locationId === '') {
            throw new \InvalidArgumentException('MessageSyncService requires location_id');
        }

        $direction = strtolower(trim((string)($event['direction'] ?? 'outbound')));
        $isOutbound = $direction === 'outbound';
        $messageId = self::resolveMessageId($event);
        $messageReferenceId = ReferenceId::keepOrGenerate($event['message_reference_id'] ?? null, 'SMS');
        $now = self::timestamp($event['timestamp'] ?? null);

        $conversationId = (string)($event['conversation_id'] ?? self::conversationId($locationId, $event));
        $recipient = self::cleanPhone((string)($event['number'] ?? $event['to'] ?? $event['from'] ?? ''));
        $members = $event['conversation_members'] ?? ($recipient !== '' ? [$recipient] : []);
        $messageText = (string)($event['message'] ?? '');
        $status = self::normalizeStatus($event['status'] ?? null, $direction);
        $activityMeta = self::activityMeta($event, $status);
        if (!empty($event['suppress_provider_reference'])) {
            $providerReferenceId = null;
            $providerMessageId = null;
        } else {
            $providerReferenceId = self::firstNonEmpty([
                $event['provider_reference_id'] ?? null,
                $event['provider_message_id'] ?? null,
                // Outbound message_id is usually a local document ID or a
                // GHL ID, not a provider reference. Only inbound events may
                // use it as a provider-side identifier fallback.
                !$isOutbound ? ($event['message_id'] ?? null) : null,
            ]);
            $providerMessageId = self::firstNonEmpty([
                $event['provider_message_id'] ?? null,
                $providerReferenceId,
            ]);
        }

        $messageData = array_filter([
            'origin' => $event['origin'] ?? null,
            'conversation_id' => $conversationId,
            'location_id' => $locationId,
            'message_id' => $messageId,
            'message_reference_id' => $messageReferenceId,
            'number' => $isOutbound ? ($recipient ?: null) : null,
            'from' => !$isOutbound ? ($recipient ?: ($event['from'] ?? null)) : null,
            'message' => $messageText,
            'direction' => $direction,
            'sender_id' => $event['sender_id'] ?? null,
            'sender_name' => $event['sender_name'] ?? ($event['sender_id'] ?? null),
            'status' => $status,
            'batch_id' => $event['batch_id'] ?? null,
            'recipient_key' => $event['recipient_key'] ?? null,
            'created_at' => $event['created_at'] ?? $now,
            'date_created' => $event['date_created'] ?? $now,
            'date_received' => !$isOutbound ? ($event['date_received'] ?? $now) : null,
            'name' => $event['name'] ?? null,
            'segments' => $event['segments'] ?? null,
            'source' => $event['source'] ?? null,
            'provider' => $event['provider'] ?? null,
            'provider_preference' => $event['provider_preference'] ?? null,
            'api_key_source' => $event['api_key_source'] ?? null,
            'sender_source' => $event['sender_source'] ?? null,
            'using_custom_key' => $event['using_custom_key'] ?? null,
            'provider_reference_id' => $providerReferenceId,
            'provider_message_id' => $providerMessageId,
            'provider_status' => $event['provider_status'] ?? null,
            'provider_http_status' => $event['provider_http_status'] ?? null,
            'provider_response' => $event['provider_response'] ?? null,
            'provider_error' => $event['provider_error'] ?? null,
            'delivery_outcome' => $event['delivery_outcome'] ?? null,
            'status_group' => $activityMeta['status_group'] ?? null,
            'error_category' => $activityMeta['error_category'] ?? null,
            'severity' => $activityMeta['severity'] ?? null,
            'is_platform_error' => $activityMeta['is_platform_error'] ?? null,
            'is_retryable' => $activityMeta['is_retryable'] ?? null,
            'failure_summary' => $activityMeta['failure_summary'] ?? null,
            'retry_count' => $event['retry_count'] ?? null,
            'retry_doc_id' => $event['retry_doc_id'] ?? null,
            'retry_status' => $event['retry_status'] ?? null,
            'retry_max_attempts' => $event['retry_max_attempts'] ?? null,
            'last_retry_at' => $event['last_retry_at'] ?? null,
            'next_retry_at' => $event['next_retry_at'] ?? null,
            'finalized_at' => $event['finalized_at'] ?? null,
            'ghl_message_id' => $event['ghl_message_id'] ?? null,
            'ghl_conversation_id' => $event['ghl_conversation_id'] ?? null,
            'ghl_contact_id' => $event['ghl_contact_id'] ?? null,
            'idempotency_key' => $event['idempotency_key'] ?? null,
            'is_system' => $event['is_system'] ?? null,
        ], static fn($v) => $v !== null);

        $db->collection('messages')->document($messageId)->set($messageData, ['merge' => true]);

        if ($isOutbound) {
            $logData = array_filter([
                'origin' => $event['origin'] ?? null,
                'message_id' => $messageId,
                'message_reference_id' => $messageReferenceId,
                'location_id' => $locationId,
                'numbers' => $event['numbers'] ?? ($recipient !== '' ? [$recipient] : []),
                'message' => $messageText,
                'sender_id' => $event['sender_id'] ?? null,
                'sender_name' => $event['sender_name'] ?? ($event['sender_id'] ?? null),
                'status' => $status,
                'date_created' => $event['date_created'] ?? $now,
                'source' => $event['log_source'] ?? ($event['provider'] ?? ($event['source'] ?? null)),
                'provider' => $event['provider'] ?? null,
                'provider_preference' => $event['provider_preference'] ?? null,
                'api_key_source' => $event['api_key_source'] ?? null,
                'sender_source' => $event['sender_source'] ?? null,
                'using_custom_key' => $event['using_custom_key'] ?? null,
                'batch_id' => $event['batch_id'] ?? null,
                'recipient_key' => $event['recipient_key'] ?? null,
                'credits_used' => $event['credits_used'] ?? ($event['segments'] ?? null),
                'conversation_id' => $conversationId,
                'provider_reference_id' => $providerReferenceId,
                'provider_message_id' => $providerMessageId,
                'provider_status' => $event['provider_status'] ?? null,
                'provider_http_status' => $event['provider_http_status'] ?? null,
                'provider_error' => $event['provider_error'] ?? null,
                'delivery_outcome' => $event['delivery_outcome'] ?? null,
                'provider_response' => $event['provider_response'] ?? null,
                'status_group' => $activityMeta['status_group'] ?? null,
                'error_category' => $activityMeta['error_category'] ?? null,
                'severity' => $activityMeta['severity'] ?? null,
                'is_platform_error' => $activityMeta['is_platform_error'] ?? null,
                'is_retryable' => $activityMeta['is_retryable'] ?? null,
                'failure_summary' => $activityMeta['failure_summary'] ?? null,
                'retry_count' => $event['retry_count'] ?? null,
                'retry_doc_id' => $event['retry_doc_id'] ?? null,
                'retry_status' => $event['retry_status'] ?? null,
                'retry_max_attempts' => $event['retry_max_attempts'] ?? null,
                'last_retry_at' => $event['last_retry_at'] ?? null,
                'next_retry_at' => $event['next_retry_at'] ?? null,
                'finalized_at' => $event['finalized_at'] ?? null,
                'ghl_message_id' => $event['ghl_message_id'] ?? null,
                'ghl_contact_id' => $event['ghl_contact_id'] ?? null,
                'idempotency_key' => $event['idempotency_key'] ?? null,
                'is_system' => $event['is_system'] ?? null,
            ], static fn($v) => $v !== null);

            $db->collection('sms_logs')->document($messageId)->set($logData, ['merge' => true]);
        } elseif (!empty($event['write_inbound_compat'])) {
            $db->collection('inbound_messages')->document($messageId)->set([
                'message_id' => $messageId,
                'message_reference_id' => $messageReferenceId,
                'conversation_id' => $conversationId,
                'location_id' => $locationId,
                'from' => $recipient ?: ($event['from'] ?? null),
                'message' => $messageText,
                'direction' => 'inbound',
                'status' => $status,
                'date_received' => $event['date_received'] ?? $now,
                'provider' => $event['provider'] ?? null,
                'provider_reference_id' => $providerReferenceId,
                'provider_message_id' => $providerMessageId,
                'provider_status' => $event['provider_status'] ?? null,
                'provider_response' => $event['provider_response'] ?? null,
            ], ['merge' => true]);
        }

        $conversationData = [
            'id' => $conversationId,
            'location_id' => $locationId,
            'last_message' => $messageText,
            'last_message_at' => $event['last_message_at'] ?? $now,
            'updated_at' => $event['updated_at'] ?? $now,
            'type' => $event['conversation_type'] ?? (!empty($event['batch_id']) ? 'group' : 'direct'),
        ];

        if (!empty($event['conversation_name'])) {
            $conversationData['name'] = $event['conversation_name'];
        } elseif (!empty($event['name'])) {
            $conversationData['name'] = $event['name'];
        }

        foreach (['ghl_contact_id', 'ghl_conversation_id'] as $ghlField) {
            if (!empty($event[$ghlField])) {
                $conversationData[$ghlField] = $event[$ghlField];
            }
        }

        if (!empty($event['append_members'])) {
            $conversationData['members'] = \Google\Cloud\Firestore\FieldValue::arrayUnion(array_values(array_filter($members)));
        } else {
            $conversationData['members'] = array_values(array_filter($members));
        }

        $db->collection('conversations')->document($conversationId)->set($conversationData, ['merge' => true]);

        try {
            NolaCache::deleteRegistry("conversations_registry_{$locationId}");
        } catch (\Throwable $e) {
            error_log('[MessageSyncService] cache invalidation failed: ' . $e->getMessage());
        }

        error_log('[MessageSyncService] recordMessageEvent ' . json_encode([
            'origin' => $event['origin'] ?? null,
            'location_id' => $locationId,
            'conversation_id' => $conversationId,
            'message_id' => $messageId,
            'direction' => $direction,
            'status' => $status,
            'provider' => $event['provider'] ?? null,
            'provider_message_id' => $providerMessageId,
            'ghl_message_id' => $event['ghl_message_id'] ?? null,
        ]));

        return [
            'message_id' => $messageId,
            'conversation_id' => $conversationId,
            'status' => $status,
        ];
    }

    public static function normalizeStatus($status, string $direction = 'outbound'): string
    {
        $raw = strtolower(trim((string)($status ?? '')));
        if ($direction === 'inbound') {
            return 'Received';
        }
        if (in_array($raw, ['sent', 'success', 'delivered'])) {
            return 'Sent';
        }
        if (ProviderResultService::isFailedStatus($raw)) {
            return 'Failed';
        }
        return 'Sending';
    }

    private static function activityMeta(array $event, string $normalizedStatus): array
    {
        if (isset($event['status_group']) || isset($event['error_category']) || isset($event['severity'])) {
            return array_filter([
                'status_group' => $event['status_group'] ?? null,
                'error_category' => $event['error_category'] ?? null,
                'severity' => $event['severity'] ?? null,
                'is_platform_error' => $event['is_platform_error'] ?? null,
                'is_retryable' => $event['is_retryable'] ?? null,
                'failure_summary' => $event['failure_summary'] ?? null,
            ], static fn($value) => $value !== null);
        }

        return ActivityErrorClassifier::fromStatus(
            $normalizedStatus,
            isset($event['provider']) ? (string)$event['provider'] : null,
            isset($event['provider_error']) ? (string)$event['provider_error'] : null,
            $event['provider_response'] ?? null
        );
    }

    private static function resolveMessageId(array $event): string
    {
        $id = self::firstNonEmpty([
            $event['message_id'] ?? null,
            $event['provider_message_id'] ?? null,
            $event['provider_reference_id'] ?? null,
            $event['ghl_message_id'] ?? null,
        ]);
        if ($id !== null) {
            return self::docId((string)$id);
        }

        return 'evt_' . hash('sha256', json_encode([
            $event['origin'] ?? null,
            $event['location_id'] ?? null,
            $event['conversation_id'] ?? null,
            $event['direction'] ?? null,
            $event['number'] ?? $event['from'] ?? null,
            $event['message'] ?? null,
            $event['timestamp'] ?? null,
        ]));
    }

    private static function conversationId(string $locationId, array $event): string
    {
        if (!empty($event['batch_id'])) {
            return $locationId . '_group_' . self::docId((string)$event['batch_id']);
        }
        $number = self::cleanPhone((string)($event['number'] ?? $event['to'] ?? $event['from'] ?? ''));
        return $locationId . '_conv_' . ($number !== '' ? $number : substr(self::resolveMessageId($event), 0, 24));
    }

    private static function timestamp($value): \Google\Cloud\Core\Timestamp
    {
        if ($value instanceof \Google\Cloud\Core\Timestamp) {
            return $value;
        }
        if ($value instanceof \DateTimeInterface) {
            return new \Google\Cloud\Core\Timestamp($value);
        }
        return new \Google\Cloud\Core\Timestamp(new \DateTimeImmutable());
    }

    private static function cleanPhone(string $number): string
    {
        return PhoneNormalizer::philippineMobile($number) ?? preg_replace('/\D/', '', $number);
    }

    private static function docId(string $value): string
    {
        return FirestoreId::sanitize($value);
    }

    private static function firstNonEmpty(array $values): ?string
    {
        foreach ($values as $value) {
            if ($value !== null && trim((string)$value) !== '') {
                return (string)$value;
            }
        }
        return null;
    }
}
