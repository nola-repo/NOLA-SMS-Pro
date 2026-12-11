<?php

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/../cors.php';
require_once __DIR__ . '/../performance_logger.php';
header('Content-Type: application/json');

NolaPerformance::start('webhook/send_sms');
NolaPerformance::begin('pre_provider');

$config = require __DIR__ . '/config.php';
require __DIR__ . '/firestore_client.php';
require __DIR__ . '/../auth_helpers.php';
require __DIR__ . '/../install_helpers.php';
require __DIR__ . '/../services/CreditManager.php';
require_once __DIR__ . '/../services/SenderResolver.php';
require_once __DIR__ . '/../services/MessageSyncService.php';
require __DIR__ . '/../services/GhlClient.php';
require_once __DIR__ . '/../services/GhlSyncService.php';
require_once __DIR__ . '/../services/FirestoreId.php';
require_once __DIR__ . '/../services/PhoneNormalizer.php';
require_once __DIR__ . '/../services/ProviderResultService.php';
require_once __DIR__ . '/../services/TextNormalizer.php';
require_once __DIR__ . '/../services/providers/UniSmsProvider.php';


$SEMAPHORE_API_KEY = $config['SEMAPHORE_API_KEY'];
$SEMAPHORE_URL = $config['SEMAPHORE_URL'];
$SENDER_IDS = $config['SENDER_IDS'];
// MASTER_APPROVED_SENDERS is now loaded dynamically from Firestore (see below after $db init)

// --- Maintenance Mode Check ---
$db_maintenance = get_firestore();
$globalConfigRef = $db_maintenance->collection('admin_config')->document('global');
$globalConfigSnap = $globalConfigRef->snapshot();
if ($globalConfigSnap->exists() && !empty($globalConfigSnap->data()['maintenance_mode'])) {
    Logger::error('Request blocked: system maintenance mode active', ['endpoint' => 'send_sms']);
    Logger::response(503, ['status' => 'error', 'message' => 'System is currently in maintenance mode.']);
    http_response_code(503);
    echo json_encode(['status' => 'error', 'message' => 'System is currently in maintenance mode.']);
    exit;
}
// ------------------------------

validate_api_request();

function log_sms($label, $data)
{
    error_log("[" . date('Y-m-d H:i:s') . "] $label: " . json_encode($data));
}

function log_payload_hash($raw, $payload)
{
    $debug = [
        "timestamp" => date('Y-m-d H:i:s'),
        "method" => $_SERVER['REQUEST_METHOD'] ?? null,
        "uri_hash" => hash('sha256', (string) ($_SERVER['REQUEST_URI'] ?? '')),
        "body_sha256" => is_string($raw) && $raw !== '' ? hash('sha256', $raw) : null,
        "payload_keys" => is_array($payload) ? array_values(array_map('strval', array_keys($payload))) : [],
        "has_numbers" => is_array($payload) && (isset($payload['number']) || isset($payload['numbers'])),
        "has_message" => is_array($payload) && isset($payload['message']),
    ];

    if (getenv('SMS_PAYLOAD_DEBUG') === '1') {
        error_log("[SMS_PAYLOAD_META] " . json_encode($debug));
    }
}
/* |-------------------------------------------------------------------------- | CLEAN PH NUMBERS |-------------------------------------------------------------------------- */
function clean_numbers($numberString): array
{
    return PhoneNormalizer::philippineMobiles($numberString);
}

function normalize_payload_section($value): array
{
    if (is_array($value)) {
        return $value;
    }
    if (is_string($value) && trim($value) !== '') {
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : [];
    }
    return [];
}

function first_non_empty_payload_value(array ...$sections)
{
    $keys = array_pop($sections);
    foreach ($keys as $key) {
        foreach ($sections as $section) {
            if (!is_array($section)) continue;
            $value = $section[$key] ?? null;
            if ($value !== null && (is_scalar($value) || (is_object($value) && method_exists($value, '__toString'))) && trim((string)$value) !== '') {
                return $value;
            }
        }
    }
    return null;
}

function nested_payload_value(array $payload, array $path)
{
    $current = $payload;
    foreach ($path as $segment) {
        if (!is_array($current) || !array_key_exists($segment, $current)) {
            return null;
        }
        $current = $current[$segment];
    }
    return $current;
}
function sanitize_firestore_doc_id(string $value): string
{
    return FirestoreId::sanitize($value);
}

function build_local_sms_log_id(string $locationId, string $provider, string $providerMessageId, string $recipient, ?string $batchId = null): string
{
    return FirestoreId::smsLogId($locationId, $provider, $providerMessageId, $recipient, $batchId);
}

function record_workflow_sms_block($db, string $locationId, array $numbers, string $message, string $reason, array $context = []): ?string
{
    if (!$db || trim($locationId) === '') {
        return null;
    }

    $recipient = $numbers[0] ?? PhoneNormalizer::philippineMobile((string)($context['raw_number'] ?? '')) ?? '';
    $messageId = 'wf_block_' . substr(hash('sha256', json_encode([
        $locationId,
        $recipient,
        $message,
        $reason,
        microtime(true),
        bin2hex(random_bytes(4)),
    ])), 0, 32);
    $conversationId = $recipient !== '' ? ($locationId . '_conv_' . $recipient) : ($locationId . '_workflow_blocked');
    $now = new \Google\Cloud\Core\Timestamp(new \DateTime());

    try {
        MessageSyncService::recordMessageEvent($db, [
            'origin' => 'send_sms_blocked',
            'conversation_id' => $conversationId,
            'conversation_type' => 'direct',
            'conversation_members' => $recipient !== '' ? [$recipient] : [],
            'location_id' => $locationId,
            'number' => $recipient,
            'message' => $message !== '' ? $message : ('Workflow SMS blocked: ' . $reason),
            'direction' => 'outbound',
            'sender_id' => $context['sender'] ?? null,
            'sender_name' => $context['sender'] ?? null,
            'status' => 'Failed',
            'created_at' => $now,
            'date_created' => $now,
            'timestamp' => $now,
            'source' => 'send_sms',
            'provider' => 'nola_internal',
            'provider_status' => 'blocked',
            'provider_error' => $reason,
            'ghl_contact_id' => $context['contact_id'] ?? null,
            'message_id' => $messageId,
            'idempotency_key' => $context['idempotency_key'] ?? null,
        ]);

        $extra = array_filter([
            'workflow_blocked' => true,
            'workflow_block_reason' => $reason,
            'workflow_block_context' => $context,
            'updated_at' => $now,
        ], static fn($v) => $v !== null);
        $db->collection('messages')->document($messageId)->set($extra, ['merge' => true]);
        $db->collection('sms_logs')->document($messageId)->set($extra, ['merge' => true]);
        return $messageId;
    } catch (\Throwable $e) {
        error_log('[send_sms] Failed to record blocked workflow SMS: ' . $e->getMessage());
        return null;
    }
}

function request_header_value(string $name): ?string
{
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (!empty($_SERVER[$serverKey])) {
        return trim((string)$_SERVER[$serverKey]);
    }
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $key => $value) {
            if (strcasecmp((string)$key, $name) === 0) {
                return trim((string)$value);
            }
        }
    }
    return null;
}

function canonical_json($value): string
{
    if (is_array($value)) {
        $isList = array_keys($value) === range(0, count($value) - 1);
        if (!$isList) {
            ksort($value);
        }
        foreach ($value as $k => $v) {
            $value[$k] = is_array($v) ? json_decode(canonical_json($v), true) : $v;
        }
    }
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function compact_gateway_error(?string $error): ?string
{
    return ProviderResultService::compactGatewayError($error);
}

function first_gateway_error(array $gatewayErrors): ?string
{
    return ProviderResultService::firstGatewayError($gatewayErrors);
}

function provider_display_name(string $provider): string
{
    $provider = strtolower(trim($provider));
    if ($provider === 'unisms') {
        return 'UniSMS';
    }
    if ($provider === 'semaphore') {
        return 'Semaphore';
    }
    return $provider !== '' ? ucfirst($provider) : 'SMS provider';
}

function gateway_failure_message(array $gatewayErrors, string $provider): string
{
    return ProviderResultService::failureMessage($gatewayErrors, $provider);
}

function public_gateway_failure_status(?int $providerHttpStatus): int
{
    return ProviderResultService::publicFailureStatus($providerHttpStatus);
}

function nola_has_link_policy_config(array $config): bool
{
    foreach (['allow_links', 'links_prohibited', 'prohibit_links', 'urls_prohibited'] as $field) {
        if (array_key_exists($field, $config)) {
            return true;
        }
    }
    return false;
}

function nola_sender_links_allowed(array $intData, string $sender): bool
{
    $candidates = [$intData];
    $senderLower = strtolower(trim($sender));

    foreach (['sender_link_policy', 'sender_policies', 'senders', 'sender_ids'] as $field) {
        if (!isset($intData[$field]) || !is_array($intData[$field])) {
            continue;
        }

        $policyMap = $intData[$field];
        if ($senderLower !== '') {
            foreach ($policyMap as $key => $value) {
                if (is_array($value) && strtolower(trim((string)$key)) === $senderLower) {
                    $candidates[] = $value;
                    continue;
                }

                if (is_array($value)) {
                    $candidateSender = strtolower(trim((string)($value['sender_id'] ?? $value['sender_name'] ?? $value['requested_id'] ?? '')));
                    if ($candidateSender !== '' && $candidateSender === $senderLower) {
                        $candidates[] = $value;
                    }
                }
            }
        }
    }

    foreach ($candidates as $candidate) {
        if (is_array($candidate) && nola_has_link_policy_config($candidate)) {
            return UniSmsProvider::linksAllowedByConfig($candidate);
        }
    }

    return true;
}

/* |-------------------------------------------------------------------------- | CREDIT CALCULATION |-------------------------------------------------------------------------- */
/** @deprecated Use CreditManager::calculateRequiredCredits() */
function calculate_credits($message, $num_recipients)
{
    return CreditManager::calculateRequiredCredits($message, $num_recipients);
}

/* |-------------------------------------------------------------------------- | DEBUG VIEW |-------------------------------------------------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    http_response_code(405);
    echo json_encode([
        "status" => "error",
        "message" => "SMS endpoint requires POST"
    ]);
    exit;
}

/* |-------------------------------------------------------------------------- | RECEIVE PAYLOAD |-------------------------------------------------------------------------- */
$raw = file_get_contents('php://input');
$payload = json_decode($raw, true);
if (!is_array($payload)) {
    $payload = $_POST;
}

// GHL Marketplace AppInstall / AppUninstall often hit the Default webhook URL (this script).
if (install_is_marketplace_lifecycle_payload($payload)) {
    try {
        $dbMarketplace = get_firestore();
        $marketplaceResult = install_handle_marketplace_webhook($dbMarketplace, $payload, $config);
        http_response_code((int)$marketplaceResult['status']);
        echo json_encode($marketplaceResult['body']);
    } catch (Throwable $e) {
        error_log('[send_sms] marketplace lifecycle handler failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Marketplace webhook processing failed']);
    }
    exit;
}

log_payload_hash($raw, $payload);

/* |-------------------------------------------------------------------------- | EXTRACT MESSAGE + SENDER |-------------------------------------------------------------------------- */
$customData = normalize_payload_section($payload['customData'] ?? []);
$data = normalize_payload_section($payload['data'] ?? []);
$contactData = normalize_payload_section($payload['contact'] ?? $data['contact'] ?? $customData['contact'] ?? []);
$locationData = normalize_payload_section($payload['location'] ?? $data['location'] ?? $customData['location'] ?? []);
$workflowData = normalize_payload_section($payload['workflow'] ?? $data['workflow'] ?? $customData['workflow'] ?? []);

$batch_id = $customData['batch_id'] ?? $data['batch_id'] ?? $payload['batch_id'] ?? $_POST['batch_id'] ?? null;
$recipient_key = $customData['recipient_key'] ?? $data['recipient_key'] ?? $payload['recipient_key'] ?? $_POST['recipient_key'] ?? null;

// GHL Contact ID � passed by GHL Workflows as {{contact.id}} in customData.
// Used by the GHL sync block below to post the message back to GHL Conversations.
$contactId = $customData['contactId'] ?? $customData['contact_id']
    ?? $data['contactId'] ?? $data['contact_id']
    ?? $contactData['id'] ?? $contactData['contactId'] ?? $workflowData['contactId']
    ?? $payload['contactId'] ?? $payload['contact_id'] ?? null;

$message = first_non_empty_payload_value($customData, $payload, $data, [
    'message',
    'Message',
    'text',
    'body',
    'sms_message',
    'messageText',
    'message_text'
]) ?? '';

if ($message) {
    // Strip HTML markup when the message originates from GHL's old Custom Action (HTTP Request),
    // whose message field is a rich-text editor that wraps content in tags like:
    //   <p style="margin:0px; padding-left: 0px!important;">hello</p>
    // We detect REAL HTML tags (a-z tag name + optional attributes) so that plain-text
    // angle-bracket strings like "hi <3" are NOT affected.
    if (preg_match('/<[a-zA-Z][^>]*>/', $message)) {
        // Replace block-level closing tags with a newline before stripping, so that
        // multi-paragraph messages don't collapse into a single run-on line.
        $message = preg_replace('/<\/(p|div|br|li|tr|h[1-6])>/i', "\n", $message);
        $message = strip_tags($message);
    }

    // Decode any remaining HTML entities (e.g. &amp; &quot; &#39;) to their UTF-8 characters.
    $message = html_entity_decode($message, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $message = TextNormalizer::normalize($message);

    // Sanitize smart unicode punctuation to GSM-7 equivalents to prevent UCS-2 segment limits
    $message = str_replace(
        ['�', '�', '�', '�', '�', '�', '�', '`', '�'],
        ["'", "'", '"', '"', '-', '-', '...', "'", "'"],
        $message
    );

    // Collapse runs of spaces/tabs but preserve intentional newlines (multi-line SMS)
    $message = preg_replace('/[^\S\n]+/', ' ', $message);
    $message = trim($message);
}
log_sms("MESSAGE_CLEANED", $message);

// Extract Numbers � GHL Marketplace may send as 'number' or 'phone' depending on field reference
$numberRaw = first_non_empty_payload_value($customData, $payload, $data, $contactData, [
    'number',
    'phone',
    'Phone',
    'phone_number',
    'phoneNumber',
    'mobile',
    'mobile_phone',
    'recipient',
    'to'
]);
$validNumbers = clean_numbers($numberRaw);
$num_recipients = count($validNumbers);

if ($num_recipients === 0) {
    Logger::error('No valid PH numbers in request', ['raw_number' => is_string($numberRaw) ? substr($numberRaw, 0, 40) : gettype($numberRaw)]);
    Logger::response(400, ['status' => 'error', 'message' => 'No valid Philippine mobile numbers provided.']);
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "No valid Philippine mobile numbers provided."]);
    exit;
}

// Calculate Credits
$required_credits = CreditManager::calculateRequiredCredits($message, $num_recipients);

// -- Multi-Tenancy: Get and Validate locationId ----------------------------------
// GHL does NOT interpolate {{variables}} in custom HTTP headers for Marketplace actions �
// only in the request body. So we check the header first, then fall back to the body.
$locId = get_ghl_location_id();
if (!$locId) {
    // Fallback: read location_id from common GHL payload fields
    $locId = $customData['location_id'] ?? $customData['locationId'] 
        ?? $payload['location_id'] ?? $payload['locationId']
        ?? $data['location_id'] ?? $data['locationId']
        ?? $locationData['id'] ?? $locationData['locationId'] ?? $locationData['location_id']
        ?? $workflowData['locationId'] ?? $workflowData['location_id']
        ?? nested_payload_value($payload, ['location', 'id'])
        ?? nested_payload_value($payload, ['workflow', 'locationId'])
        ?? null;
    
    // Clean and Sanitise
    if ($locId) {
        $locId = trim((string)$locId);
        if (strpos($locId, '{{') !== false) {
            $locId = null;
        }
    }
}
if (!$locId) {
    Logger::error('Missing location_id', ['endpoint' => 'send_sms', 'hint' => 'Pass X-GHL-Location-ID header or location_id in body']);
    Logger::response(400, ['error' => 'Missing location_id.']);
    http_response_code(400);
    echo json_encode(['error' => 'Missing location_id. Pass it via X-GHL-Location-ID header or as location_id in the request body.']);
    exit;
}

$db = get_firestore();
$jwtCtx = auth_get_optional_jwt_context($db);
auth_assert_ghl_api_location_allowed($db, $jwtCtx, (string) $locId);
$ghlTokenRegistryId = auth_resolve_ghl_token_registry_id($db, $jwtCtx, (string) $locId);

// Idempotency guard: prevents duplicate sends and duplicate credit deductions.
// The frontend may pass Idempotency-Key. GHL executions may pass an execution id.
// If neither exists, generate a unique request key so repeated workflow runs send independently.
$providedIdempotencyKey = request_header_value('Idempotency-Key')
    ?: ($payload['idempotency_key'] ?? $customData['idempotency_key'] ?? null);
$requestedSenderForIdempotency = $customData['sendername'] ?? $payload['sendername'] ?? $data['sendername'] ??
    $customData['sender_name'] ?? $payload['sender_name'] ?? $data['sender_name'] ?? null;
$workflowExecutionIdForIdempotency = first_non_empty_payload_value($customData, $payload, $data, $workflowData, [
    'workflow_execution_id',
    'workflowExecutionId',
    'execution_id',
    'executionId',
    'workflow_run_id',
    'workflowRunId',
    'run_id',
    'runId',
    'trigger_event_id',
    'triggerEventId',
    'event_id',
    'eventId',
]);
$idempotencyMaterial = [
    'location_id' => (string)$locId,
    'numbers' => array_values($validNumbers),
    'message' => $message,
    'sender' => $requestedSenderForIdempotency,
    'batch_id' => $batch_id,
    'recipient_key' => $recipient_key,
];

if ($workflowExecutionIdForIdempotency !== null) {
    $idempotencyMaterial['workflow_execution_id'] = (string)$workflowExecutionIdForIdempotency;
}

// Without an explicit idempotency key or a workflow execution id, identical
// workflow bodies must still be treated as separate sends. The old auto key used
// only location + recipient + message, which collapsed repeated workflow runs.
$idempotencyScope = 'unique_request';
if ($providedIdempotencyKey) {
    $idempotencyScope = 'explicit_key';
} elseif ($workflowExecutionIdForIdempotency !== null) {
    $idempotencyScope = 'workflow_execution';
} else {
    $idempotencyMaterial['request_nonce'] = bin2hex(random_bytes(12));
}

$idempotencyKey = $providedIdempotencyKey
    ? sanitize_firestore_doc_id((string)$providedIdempotencyKey)
    : ('auto_' . hash('sha256', canonical_json($idempotencyMaterial)));
$requestHash = hash('sha256', canonical_json($idempotencyMaterial));
$idempotencyRef = $db->collection('idempotency_keys')->document($idempotencyKey);
$idempotencyCreated = false;
try {
    $existingIdem = $idempotencyRef->snapshot();
    if ($existingIdem->exists()) {
        $idemData = $existingIdem->data();
        $sameRequest = ($idemData['request_hash'] ?? '') === $requestHash;
        if ($sameRequest && ($idemData['status'] ?? '') === 'completed') {
            Logger::info('Idempotency replayed completed SMS request', [
                'location_id' => $locId,
                'scope' => $idempotencyScope,
                'message_ids' => $idemData['message_ids'] ?? [],
            ]);
            $responseBody = $idemData['response_body'] ?? null;
            http_response_code((int)($idemData['http_status'] ?? 200));
            echo json_encode(is_array($responseBody) ? $responseBody : [
                'status' => 'success',
                'message' => 'Duplicate request replayed',
                'output' => [
                    'success' => true,
                    'message_ids' => $idemData['message_ids'] ?? [],
                    'location_id' => $locId,
                ],
            ]);
            exit;
        }
        if ($sameRequest && ($idemData['status'] ?? '') === 'processing') {
            Logger::error('Duplicate SMS request already processing', [
                'location_id' => $locId,
                'scope' => $idempotencyScope,
            ]);
            http_response_code(409);
            echo json_encode([
                'status' => 'error',
                'error' => 'duplicate_request',
                'message' => 'This SMS request is already being processed.',
                'idempotency_key' => $idempotencyKey,
            ]);
            exit;
        }
        if ($sameRequest && ($idemData['status'] ?? '') === 'failed') {
            $idempotencyRef->set([
                'status' => 'processing',
                'updated_at' => new \Google\Cloud\Core\Timestamp(new \DateTime()),
            ], ['merge' => true]);
            $idempotencyCreated = true;
        }
        if (!$sameRequest) {
            http_response_code(409);
            echo json_encode([
                'status' => 'error',
                'error' => 'idempotency_key_conflict',
                'message' => 'Idempotency-Key was already used for a different SMS request.',
            ]);
            exit;
        }
    }

    if (!$idempotencyCreated) {
        $idempotencyRef->create([
            'idempotency_key' => $idempotencyKey,
            'request_hash' => $requestHash,
            'location_id' => (string)$locId,
            'scope' => $idempotencyScope,
            'workflow_execution_id' => $workflowExecutionIdForIdempotency !== null ? (string)$workflowExecutionIdForIdempotency : null,
            'status' => 'processing',
            'created_at' => new \Google\Cloud\Core\Timestamp(new \DateTime()),
            'expires_at' => new \Google\Cloud\Core\Timestamp((new \DateTime())->modify('+24 hours')),
        ]);
        $idempotencyCreated = true;
    }
} catch (\Google\Cloud\Core\Exception\ConflictException $e) {
    http_response_code(409);
    echo json_encode([
        'status' => 'error',
        'error' => 'duplicate_request',
        'message' => 'This SMS request is already being processed.',
        'idempotency_key' => $idempotencyKey,
    ]);
    exit;
} catch (\Throwable $e) {
    Logger::error('Idempotency guard failed closed', [
        'location_id' => $locId,
        'idempotency_key' => $idempotencyKey,
        'error' => $e->getMessage(),
    ]);
    http_response_code(503);
    echo json_encode([
        'status' => 'error',
        'error' => 'idempotency_unavailable',
        'message' => 'SMS duplicate protection is temporarily unavailable. Please retry shortly.',
    ]);
    exit;
}

$markIdempotencyFailed = function (string $error, string $message, int $httpStatus = 400) use (&$idempotencyRef, &$idempotencyKey) {
    if (!isset($idempotencyRef)) {
        return;
    }
    try {
        $idempotencyRef->set([
            'status' => 'failed',
            'http_status' => $httpStatus,
            'error' => $error,
            'response_body' => [
                'status' => 'error',
                'error' => $error,
                'message' => $message,
                'idempotency_key' => $idempotencyKey ?? null,
            ],
            'updated_at' => new \Google\Cloud\Core\Timestamp(new \DateTime()),
        ], ['merge' => true]);
    } catch (\Throwable $e) {
        error_log('[send_sms] Failed to mark idempotency failure: ' . $e->getMessage());
    }
};

// -- System Notification Detection --------------------------------------------
// Identifies webhooks originating from the central NOLA admin location or system workflows
// that are authorized to send free system notifications (welcome, onboarding, low-balance, top-up, OTPs, etc.).
$centralLocationId    = trim((string)(getenv('NOLA_ALERT_GHL_LOCATION_ID') ?: 'kXqTpfqXBuKBMjXKLZxG'));
if ($centralLocationId === '') {
    try {
        $sysConfig = $db->collection('admin_config')->document('system_alerts')->snapshot();
        if ($sysConfig->exists()) {
            $centralLocationId = trim((string)($sysConfig->data()['central_location_id'] ?? ''));
        }
    } catch (\Throwable $ignored) {}
}

$triggeringLocationId = trim((string)($payload['location']['id'] ?? $payload['location_id'] ?? ''));
$systemAlertTypeRaw   = $customData['nola_sms_alert_type']
    ?? $customData['alert_type']
    ?? $payload['nola_sms_alert_type']
    ?? $payload['alert_type']
    ?? $data['nola_sms_alert_type']
    ?? $data['alert_type']
    ?? null;
$systemAlertType = strtolower(trim((string)($systemAlertTypeRaw ?? '')));
$knownSystemAlertTypes = [
    'welcome',
    'welcome_alert',
    'low_balance',
    'top_up_success',
    'sender_id_pending',
    'sender_id_approved',
    'sender_id_rejected',
    'sender_id_alert',
    'sender_id_reminder',
    'sender_id_activation',
    'onboarding_reminder',
    'support_ticket',
    'support_ticket_submission',
    'support_ticket_submitted',
    'delivery_failure',
    'delivery_status',
    'forgot_password_otp',
    'system_alert',
    'payment_failed',
    'subscription_past_due',
    'account_paused',
];

$reqSystemFlag = $customData['is_system_notification'] ?? $payload['is_system_notification'] ?? $data['is_system_notification'] ?? null;
$flagIsTrue    = ($reqSystemFlag === true || $reqSystemFlag === 'true' || $reqSystemFlag === 1 || $reqSystemFlag === '1' || $reqSystemFlag === 'yes');
$isKnownSystemAlert = $systemAlertType !== '' && in_array($systemAlertType, $knownSystemAlertTypes, true);

$isSystemNotification = false;
// NOTE: Do NOT classify messages as system notifications based solely on the location ID matching
// the central NOLA CRM location. That caused every regular automation/campaign sent from the NOLA CRM
// subaccount to bypass its approved sender ID ("NOLA") and fall back to the system default "NOLASMSPro".
// A message is only a system notification when the payload explicitly declares it.
if ($flagIsTrue || $isKnownSystemAlert) {
    $isSystemNotification = true;
}

error_log('[send_sms] System notification check: isSystemNotification=' . ($isSystemNotification ? 'true' : 'false')
    . ' triggeringLoc=' . $triggeringLocationId
    . ' centralLoc=' . ($centralLocationId ?: '(not set)')
    . ' locId=' . $locId
    . ' alertType=' . ($systemAlertType ?: '(none)'));

// -- Dynamic MASTER_APPROVED_SENDERS from Firestore --------------------------
// Replaces the old static config whitelist. Admin-approved senders are auto-added
// to this Firestore doc by admin_sender_requests.php when a request is approved.
$masterSendersSnap = $db->collection('admin_config')->document('master_senders')->snapshot();
$MASTER_APPROVED_SENDERS = $masterSendersSnap->exists()
    ? ($masterSendersSnap->data()['approved_senders'] ?? ['NOLASMSPro'])
    : ['NOLASMSPro'];

$intDocId = 'ghl_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', (string)$locId);
$intRef = $db->collection('integrations')->document($intDocId);
$intSnap = $intRef->snapshot();
$intData = $intSnap->exists() ? $intSnap->data() : [];

// -- Check Agency Toggle & Rate Limits -------------------------------------
$tokenRef = $db->collection('ghl_tokens')->document($locId);
$tokenSnap = $tokenRef->snapshot();
$tokenData = $tokenSnap->exists() ? $tokenSnap->data() : [];

$toggleEnabled = isset($tokenData['toggle_enabled']) ? (bool)$tokenData['toggle_enabled'] : true;
$rateLimit = isset($tokenData['rate_limit']) ? (int)$tokenData['rate_limit'] : 0;
$rateLimitEnabled = isset($tokenData['rate_limit_enabled'])
    ? (bool)$tokenData['rate_limit_enabled']
    : (($tokenData['rate_limit_source'] ?? '') === 'agency_configured');
$attemptCount = isset($tokenData['attempt_count']) ? (int)$tokenData['attempt_count'] : 0;
$lastReset = $tokenData['last_reset_date'] ?? '';

// Check Subscription / Payment Status (Non-system messages only)
if (!$isSystemNotification) {
    $subscriptionStatus = strtolower(trim((string)($tokenData['subscription_status'] ?? $intData['subscription_status'] ?? 'active')));
    if (in_array($subscriptionStatus, ['past_due', 'unpaid', 'expired', 'canceled'], true)) {
        Logger::error('SMS sending blocked: subscription past due / unpaid', ['location_id' => $locId, 'status' => $subscriptionStatus]);
        $blockedMessageId = record_workflow_sms_block($db, (string)$locId, $validNumbers, $message, 'subscription_past_due', [
            'contact_id' => $contactId,
            'idempotency_key' => $idempotencyKey ?? null,
            'subscription_status' => $subscriptionStatus,
        ]);
        $markIdempotencyFailed('subscription_past_due', 'SMS sending is paused due to an unpaid or past-due subscription. Please update billing.', 402);
        http_response_code(402);
        echo json_encode([
            'status' => 'error',
            'error' => 'subscription_past_due',
            'message' => 'SMS sending is paused due to an unpaid or past-due subscription. Please update your billing details to resume.',
            'message_id' => $blockedMessageId ?? null,
        ]);
        exit;
    }
}

if (!$toggleEnabled && !$isSystemNotification) {
    Logger::error('SMS toggle disabled for location', ['location_id' => $locId]);
    Logger::response(403, ['status' => 'error', 'message' => 'SMS sending is currently disabled.']);
    $blockedMessageId = record_workflow_sms_block($db, (string)$locId, $validNumbers, $message, 'sms_disabled', [
        'contact_id' => $contactId,
        'idempotency_key' => $idempotencyKey ?? null,
    ]);
    $markIdempotencyFailed('sms_disabled', 'SMS sending is currently disabled for this account. Please contact your agency.', 403);
    http_response_code(403);
    echo json_encode([
        'status' => 'error',
        'message' => 'SMS sending is currently disabled for this account. Please contact your agency.',
        'message_id' => $blockedMessageId ?? null
    ]);
    exit;
}

$installGate = install_location_sms_gate($db, (string)$locId);
if (empty($installGate['allowed']) && !$isSystemNotification) {
    $blockedMessageId = record_workflow_sms_block($db, (string)$locId, $validNumbers, $message, (string)($installGate['code'] ?? 'install_blocked'), [
        'install_reason' => $installGate['reason'] ?? null,
        'contact_id' => $contactId,
        'idempotency_key' => $idempotencyKey ?? null,
    ]);
    $markIdempotencyFailed((string)($installGate['code'] ?? 'install_blocked'), (string)($installGate['reason'] ?? 'NOLA SMS Pro is not installed for this sub-account.'), 403);
    http_response_code(403);
    echo json_encode([
        'status' => 'error',
        'error' => (string)($installGate['code'] ?? 'install_blocked'),
        'message' => (string)($installGate['reason'] ?? 'NOLA SMS Pro is not installed for this sub-account.'),
        'message_id' => $blockedMessageId ?? null,
    ]);
    exit;
}

$today = date('Y-m-d');
// Daily Reset Logic applied to ghl_tokens
if ($lastReset !== $today) {
    $attemptCount = 0;
    $tokenRef->set([
        'attempt_count' => 0,
        'last_reset_date' => $today
    ], ['merge' => true]);
}

// Block if limit reached
if ($rateLimitEnabled && $rateLimit > 0 && $attemptCount >= $rateLimit && !$isSystemNotification) {
    Logger::error('Rate limit reached', ['location_id' => $locId, 'rate_limit' => $rateLimit, 'attempt_count' => $attemptCount]);
    Logger::response(403, ['status' => 'error', 'error' => 'rate_limit_reached']);
    $blockedMessageId = record_workflow_sms_block($db, (string)$locId, $validNumbers, $message, 'rate_limit_reached', [
        'rate_limit' => $rateLimit,
        'attempt_count' => $attemptCount,
        'contact_id' => $contactId,
        'idempotency_key' => $idempotencyKey ?? null,
    ]);
    $markIdempotencyFailed('rate_limit_reached', "Agency subaccount credit limit exceeded ($rateLimit).", 403);
    http_response_code(403);
    echo json_encode([
        "status" => "error", 
        "error"  => "rate_limit_reached",
        "message" => "Agency subaccount credit limit exceeded ($rateLimit).",
        "message_id" => $blockedMessageId ?? null
    ]);
    exit;
}

// Atomically reserve an attempt
if ($rateLimitEnabled && $rateLimit > 0 && !$isSystemNotification) {
    $tokenRef->set([
        'attempt_count' => \Google\Cloud\Firestore\FieldValue::increment(1)
    ], ['merge' => true]);
}

$approvedSenderId = $intData['approved_sender_id'] ?? null;
$providerPreference = $intData['provider_preference'] ?? 'system';
$unismsApiKey = $intData['unisms_api_key'] ?? null;
$unismsSenderId = $intData['unisms_sender_id'] ?? null;
// Support legacy semaphore_api_key but prefer the new nola_pro_api_key.
$customApiKey = $intData['nola_pro_api_key'] ?? ($intData['semaphore_api_key'] ?? null);
if (in_array($providerPreference, ['unisms', 'unisms_custom'], true) && !empty($unismsApiKey)) {
    $customApiKey = $unismsApiKey;
}
$freeUsageCount = $intData['free_usage_count'] ?? 0;
$freeCreditsTotal = $intData['free_credits_total'] ?? 10;

// Extract the sendername the frontend/user selected
$requestedSender = $customData['sendername'] ?? $payload['sendername'] ?? $data['sendername'] ??
    $customData['sender_name'] ?? $payload['sender_name'] ?? $data['sender_name'] ?? null;

// -- Sender & Gateway Resolution (single authoritative block) -----------------
//
// PATH A � Subaccount has its own (external) API key:
//   ? Route through their key. They own their sender registrations.
//   ? Skip NOLA credit deduction ($usingCustomSender = true).
//
// PATH B � Using the NOLA master billing gateway:
//   ? NOLA credits apply. Sender MUST be in MASTER_APPROVED_SENDERS.
//   ? If the subaccount's approved sender is not on the master account,
//     fall back to the default (NOLASMSPro) to guarantee delivery.

NolaPerformance::begin('sender_resolution');
$senderResolution = SenderResolver::resolve(
    $db,
    (string)$locId,
    $config,
    $intData,
    $requestedSender ? (string)$requestedSender : null,
    $isSystemNotification,
    'send_sms'
);

$usingCustomSender = (bool)$senderResolution['using_custom_key'];
$activeApiKey      = $senderResolution['active_api_key'];
$sender            = $senderResolution['sender'];
$providerPreference = $senderResolution['provider_preference'];
$approvedProvider  = $senderResolution['approved_provider'];
$apiKeySource      = $senderResolution['api_key_source'];
$billingAgencyId   = '';
$billingMasterLock = false;
$billingReferenceId = null;
NolaPerformance::end('sender_resolution');

if ($providerValidation = ProviderResultService::providerMessageValidation($providerPreference, $message)) {
    $validationMessage = $providerValidation['message'];
    record_workflow_sms_block($db, (string)$locId, $validNumbers, $message, (string)$providerValidation['error'], [
        'provider' => $providerValidation['provider'] ?? $providerPreference,
        'sender' => $sender,
        'characters' => $providerValidation['characters'] ?? null,
        'idempotency_key' => $idempotencyKey ?? null,
    ]);
    Logger::error('UniSMS message content below provider minimum', [
        'location_id' => $locId,
        'chars' => $providerValidation['characters'],
        'provider' => $providerValidation['provider'],
    ]);
    Logger::response(422, ['status' => 'error', 'message' => $validationMessage]);
    $markIdempotencyFailed($providerValidation['error'], $validationMessage, 422);
    http_response_code(422);
    echo json_encode([
        'status' => 'error',
    ] + $providerValidation);
    exit;
}

if (SenderResolver::normalizeProvider($providerPreference) === 'unisms'
    && UniSmsProvider::containsLink($message)
    && !nola_sender_links_allowed($intData, $sender)
) {
    $validationMessage = 'The selected Sender ID does not permit links or URLs.';
    $blockedMessageId = record_workflow_sms_block($db, (string)$locId, $validNumbers, $message, 'unisms_links_prohibited', [
        'provider' => 'unisms',
        'sender' => $sender,
        'idempotency_key' => $idempotencyKey ?? null,
    ]);
    Logger::error('UniSMS link policy blocked before provider dispatch', [
        'location_id' => $locId,
        'sender' => $sender,
        'provider' => 'unisms',
    ]);
    Logger::response(422, ['status' => 'error', 'message' => $validationMessage]);
    $markIdempotencyFailed('unisms_links_prohibited', $validationMessage, 422);
    http_response_code(422);
    echo json_encode([
        'status' => 'error',
        'error' => 'unisms_links_prohibited',
        'message' => $validationMessage,
        'message_id' => $blockedMessageId ?? null,
    ]);
    exit;
}

// -- SMS Emoji Sanitization (All Providers: Semaphore & UniSMS) ----------------
// Philippine SMS Gateways do not support Emojis:
// - Semaphore: Silently truncates the message at the first emoji on delivery.
// - UniSMS: Rejects the API request with "Emojis or non-standard characters not allowed".
//
// Strip all characters outside GSM-7 (emojis, etc.) and recalculate credits
// so that messages deliver 100% complete and billing remains accurate across all providers.
if ($message !== '') {
    // GSM-7 basic charset (all printable characters Semaphore accepts natively)
    $gsm7Basic     = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";
    $gsm7Extension = "^{}\\\\[]~|€";
    $gsm7All       = $gsm7Basic . $gsm7Extension;

    $cleaned = '';
    $len     = mb_strlen($message, 'UTF-8');
    for ($i = 0; $i < $len; $i++) {
        $char = mb_substr($message, $i, 1, 'UTF-8');
        // Keep character if it is in GSM-7 or is a standard ASCII control (newline/CR/tab)
        if (mb_strpos($gsm7All, $char, 0, 'UTF-8') !== false
            || $char === "\n" || $char === "\r" || $char === "\t"
        ) {
            $cleaned .= $char;
        }
        // Silently drop emoji / non-GSM-7 characters
    }

    // Collapse any double-spaces that may have appeared where emojis were
    $cleaned = preg_replace('/[^\S\n]+/', ' ', $cleaned);
    $cleaned = trim($cleaned);

    if ($cleaned !== $message) {
        $hadEmojis = true;
        $originalMessage = $message;
        $message = $cleaned;

        // Recalculate credits based on cleaned message (GSM-7 segments are cheaper)
        $required_credits = CreditManager::calculateRequiredCredits($message, $num_recipients);

        Logger::info('Emoji/non-GSM7 characters stripped for Semaphore delivery', [
            'location_id'             => $locId,
            'original_char_count'     => mb_strlen($originalMessage, 'UTF-8'),
            'cleaned_char_count'      => mb_strlen($message, 'UTF-8'),
            'recalculated_credits'    => $required_credits,
            'provider'                => $providerPreference,
        ]);
        error_log("[send_sms] Emoji stripped for Semaphore. Original length=" . mb_strlen($originalMessage, 'UTF-8')
            . ", cleaned length=" . mb_strlen($message, 'UTF-8')
            . ", new required_credits={$required_credits}");
    }
    unset($gsm7Basic, $gsm7Extension, $gsm7All, $cleaned, $len, $i, $char);
}

$sysKey  = trim((string)$SEMAPHORE_API_KEY);
$userKey = trim((string)($customApiKey ?? ''));

if (false && $userKey !== '' && $userKey !== $sysKey) {
    // -- PATH A: External API key ---------------------------------------------
    $usingCustomSender = true;
    $activeApiKey      = $customApiKey;

    // System notifications must always use the central NOLA SMS Pro sender,
    // even when this location has its own API key and approved_sender_id.
    if ($isSystemNotification) {
        $usingCustomSender = false;
        $activeApiKey = $SEMAPHORE_API_KEY;
        $sender = 'NOLASMSPro';
        error_log("[send_sms] Result: System notification override on external API path. Routing via master gateway with sender '{$sender}'.");
    } elseif (strcasecmp((string)$requestedSender, 'NOLASMSPro') === 0) {
        $usingCustomSender = false;
        $activeApiKey = $SEMAPHORE_API_KEY;
        $sender = 'NOLASMSPro';
        error_log("[send_sms] Result: Explicit NOLASMSPro sender request on external API path. Routing via master gateway instead of approved_sender_id.");
    } elseif (!empty($unismsSenderId) && in_array($providerPreference, ['unisms', 'unisms_custom'], true)) {
        $sender = $unismsSenderId;
    } elseif (!empty($approvedSenderId)) {
        $sender = $approvedSenderId;
    } elseif (!empty($requestedSender)) {
        $sender = $requestedSender;
    }
    // else: $sender stays as the system default 'NOLASMSPro'

} elseif (false) {
    // -- PATH B: Master billing gateway --------------------------------------
    error_log("[send_sms] Resolving Sender ID for Loc: {$locId} (requested: '{$requestedSender}')");

    if ($isSystemNotification) {
        // Force the central system sender 'NOLASMSPro' for all system alerts, welcome SMS,
        // and low-balance warnings, ignoring any custom caller overrides.
        $sender = 'NOLASMSPro';
        error_log("[send_sms] Result: System notification override. Forcing sender to '{$sender}'.");
    } elseif (!empty($approvedSenderId) && in_array($approvedSenderId, $MASTER_APPROVED_SENDERS, true)) {
        // Safe only when the sender is available on the master provider account.
        $sender = $approvedSenderId;
        error_log("[send_sms] Result: Using approved_sender_id '{$sender}' from Firestore.");
    } elseif (!empty($requestedSender) && in_array($requestedSender, $MASTER_APPROVED_SENDERS)) {
        // User requested a specifically approved system name
        $sender = $requestedSender;
        error_log("[send_sms] Result: Using requested whitelist sender '{$sender}'.");
    } else {
        // Fallback to system default
        $sender = $SENDER_IDS[0] ?? 'NOLASMSPro';
        error_log("[send_sms] Result: Fallback to '{$sender}' (approvedSenderId was empty, req='{$requestedSender}').");
        if (!empty($approvedSenderId) && !in_array($approvedSenderId, $MASTER_APPROVED_SENDERS, true)) {
            error_log("[send_sms] Notice: approved_sender_id '{$approvedSenderId}' is not in master sender whitelist. Falling back to '{$sender}'.");
        }
        if (!empty($requestedSender) && $requestedSender !== $sender) {
            error_log("[send_sms] Notice: Requested sender '{$requestedSender}' not approved and no subaccount sender exists.");
        }
    }
}

// -- Charging Logic (Quota vs Paid) -------------------------------------------
// Rules per handoff design:
// - Subaccounts using the NOLA master gateway: free trial applies first, then paid.
// - Subaccounts using their OWN API key (PATH A): trial applies before paid credits.
//   (They route their own SMS costs, but paid NOLA platform credits apply after trial.)
// IMPORTANT: credit count uses $required_credits (actual SMS segments), NOT $num_recipients.

// Free trial applies before paid wallet deduction, regardless of provider path.
$usingFreeCredits = ($freeUsageCount + $required_credits <= $freeCreditsTotal);

$creditManager = new CreditManager();
require_once __DIR__ . '/../services/SmsGatewayService.php';
$gateway = new SmsGatewayService();
$account_id = $locId ?: 'default';

// System notifications skip ALL credit logic (trial and paid).
$bypassBilling = $isSystemNotification;

// -- Debug: Log the billing decision path -------------------------------------
Logger::info('SMS billing decision', [
    'location_id'          => $locId,
    'num_recipients'       => $num_recipients,
    'required_credits'     => $required_credits,
    'using_own_api_key'    => $usingCustomSender,
    'using_free_credits'   => $usingFreeCredits,
    'bypass_billing'       => $bypassBilling,
    'is_system_notif'      => $isSystemNotification,
        'sender'               => $sender,
        'selected_provider'    => $providerPreference,
        'approved_provider'    => $approvedProvider,
        'api_key_source'       => $apiKeySource,
]);
error_log("[send_sms] BILLING DECISION for loc={$locId}: " . json_encode([
    'usingOwnApiKey'       => $usingCustomSender,
    'usingFreeCredits'     => $usingFreeCredits,
    'bypassBilling'        => $bypassBilling,
    'isSystemNotification' => $isSystemNotification,
    'freeUsageCount'       => $freeUsageCount,
    'freeCreditsTotal'     => $freeCreditsTotal,
    'required_credits'     => $required_credits,
    'num_recipients'       => $num_recipients,
    'account_id'           => $account_id,
        'customApiKey_present' => !empty($customApiKey),
        'provider_preference'  => $providerPreference,
        'approved_provider'    => $approvedProvider,
        'api_key_source'       => $apiKeySource,
]));

// -- Credit Deduction & Trial --------------------------------------------------
NolaPerformance::begin('credit_billing');
if ($bypassBilling) {
    // Free system notification — no trial counter increment, no wallet deduction.
    $required_credits = 0;
    error_log("[send_sms] System notification bypass for location {$locId}. 0 credits deducted.");

} elseif ($usingFreeCredits) {
    // Free Trial (PATH B only) ? increment counter, no paid credit deduction
    $intRef->set([
        'free_usage_count' => $freeUsageCount + $required_credits,
        'updated_at'       => new \Google\Cloud\Core\Timestamp(new \DateTime()),
    ], ['merge' => true]);

    try {
        $desc = "SMS (Trial) to " . ($num_recipients === 1 ? $validNumbers[0] : "$num_recipients recipient(s)");
        $billingReferenceId = $batch_id ?? ('trial_' . bin2hex(random_bytes(4)));
        $creditManager->record_trial_usage(
            $account_id,
            $required_credits,
            $billingReferenceId,
            $desc
        );
    } catch (\Exception $e) {
        error_log("Trial logging failed: " . $e->getMessage());
    }

} else {
    // Paid deduction � applies to ALL sends (both PATH A and non-trial PATH B).
    // Own-API-key users consume paid NOLA platform credits only after trial is exhausted.

    // Resolve agency_id for logging and lock check.
    // Primary: agency_subaccounts/{locId}.agency_id
    // Fallback: companyId from the location's ghl_tokens doc (set during OAuth install)
    $agencyDoc = $db->collection('agency_subaccounts')->document($locId)->snapshot();
    $billingAgencyId = $agencyDoc->exists() ? ($agencyDoc->data()['agency_id'] ?? '') : '';
    if (!$billingAgencyId) {
        $billingAgencyId = (string)($tokenData['companyId'] ?? $tokenData['company_id'] ?? '');
        if ($billingAgencyId) {
            error_log("[send_sms] agency_id resolved from ghl_tokens.companyId={$billingAgencyId} for loc={$locId}");
        }
    }

    // -- 1. Subaccount balance pre-flight ------------------------------------
    $subBalance = $creditManager->get_balance($account_id);
    if ($subBalance <= 0) {
        Logger::error('Insufficient credits � subaccount balance zero', ['location_id' => $locId, 'balance' => $subBalance]);
        Logger::response(402, ['status' => 'error', 'error' => 'insufficient_credits']);
        $markIdempotencyFailed('insufficient_credits', 'Your account has no credits. Please top up or request credits from your agency.', 402);
        http_response_code(402);
        echo json_encode([
            'status'             => 'error',
            'error'              => 'insufficient_credits',
            'message'            => 'Your account has no credits. Please top up or request credits from your agency.',
            'subaccount_balance' => $subBalance,
        ]);
        exit;
    }

    // -- 2. Optional master balance lock check --------------------------------
    $billingMasterLock = $billingAgencyId !== '' && $creditManager->get_agency_master_lock($billingAgencyId);
    if ($billingMasterLock) {
        $agencyBalance = $creditManager->get_agency_balance($billingAgencyId);
        if ($agencyBalance <= 0) {
            $markIdempotencyFailed('agency_master_lock', 'Sending is temporarily paused by your agency. Please contact your administrator.', 402);
            http_response_code(402);
            echo json_encode([
                'status'         => 'error',
                'error'          => 'agency_master_lock',
                'message'        => 'Sending is temporarily paused by your agency. Please contact your administrator.',
                'agency_balance' => $agencyBalance,
            ]);
            exit;
        }
    }

    // -- 3. Deduct from subaccount wallet (atomic Firestore txn) -------------
    try {
        $desc  = "SMS to " . ($num_recipients === 1 ? $validNumbers[0] : "$num_recipients recipient(s)");
        $refId = $batch_id ?? ('sms_' . bin2hex(random_bytes(4)));
        $billingReferenceId = $refId;

        // Tag own-API-key sends so the transaction log shows the correct provider.
        $activeProvider = in_array($providerPreference, ['unisms', 'unisms_custom'], true)
            ? 'unisms'
            : ($gateway->getProviderName() === 'unisms' ? 'unisms' : 'semaphore');
        $baseProvider = ($activeProvider === 'unisms') ? 'unisms' : 'semaphore';
        $provider = $usingCustomSender ? ($baseProvider . '_custom') : $baseProvider;

        $txMetadata = [
            'message_body'    => $message,
            'chars'           => mb_strlen($message, 'UTF-8'),
            'to_number'       => implode(', ', $validNumbers),
            'subaccount_name' => $intData['location_name'] ?? 'Unknown Subaccount',
            'agency_name'     => 'Unknown Agency'
        ];
        if ($billingAgencyId) {
            $agSnap = $db->collection('ghl_tokens')->document($billingAgencyId)->snapshot();
            if ($agSnap->exists() && !empty($agSnap->data()['agency_name'])) {
                $txMetadata['agency_name'] = $agSnap->data()['agency_name'];
            } elseif ($agSnap->exists() && !empty($agSnap->data()['company_name'])) {
                $txMetadata['agency_name'] = $agSnap->data()['company_name'];
            }
        }

        if ($billingMasterLock) {
            // Master balance lock is ON � deduct from BOTH agency and subaccount wallets.
            // Agency balance must cover the send; if empty, the send is blocked.
            $creditManager->deduct_agency_and_subaccount(
                $account_id,
                $billingAgencyId,
                $required_credits, // Subaccount retail credits
                $required_credits, // Agency wholesale/cost credits
                $refId,
                $desc,
                null,              // provider_cost (dynamic via CreditManager)
                null,              // charged       (dynamic via CreditManager)
                $provider,
                $txMetadata
            );
        } else {
            // No agency master lock � deduct from subaccount wallet only.
            // agency_id is passed for transaction logging/reporting only; no agency balance required.
            $creditManager->deduct_subaccount_only(
                $account_id,
                $billingAgencyId ?: '',
                $required_credits,
                $refId,
                $desc,
                null,
                null,
                $provider,
                $txMetadata
            );
        }
    } catch (\Exception $e) {
        $errData = json_decode($e->getMessage(), true) ?: null;
        if ($errData && ($errData['error'] ?? '') === 'insufficient_credits') {
            $markIdempotencyFailed('insufficient_credits', 'Your account has no credits. Please top up or request credits from your agency.', 402);
            http_response_code(402);
            echo json_encode([
                'status'             => 'error',
                'error'              => 'insufficient_credits',
                'message'            => 'Your account has no credits. Please top up or request credits from your agency.',
                'subaccount_balance' => $errData['subaccount_balance'] ?? null,
            ]);
        } else {
            $markIdempotencyFailed('credit_deduction_failed', 'Credit deduction failed.', 500);
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => 'Credit deduction failed: ' . $e->getMessage()]);
        }
        exit;
    }

}
NolaPerformance::end('credit_billing');

$all_results = [];
$gateway_errors = [];
$total_status = 200;
$provider_http_status = null;
$providerOutcomeAmbiguous = false;
$providerConfirmedRejection = false;
$chosenProvider = 'semaphore';

NolaPerformance::end('pre_provider');
NolaPerformance::begin('provider_send');
try {
    $gatewayResults = $gateway->send(
        $validNumbers,
        $message,
        $sender,
        $activeApiKey ?: null,
        $providerPreference
    );
    $chosenProvider = $gatewayResults['provider'];
    $all_results = $gatewayResults['results'];

    $gatewaySummary = ProviderResultService::summarizeGatewayResults($all_results);
    $gateway_errors = $gatewaySummary['errors'];
    $provider_http_status = $gatewaySummary['provider_http_status'];
    $total_status = $gatewaySummary['http_status'];
    $providerOutcomeAmbiguous = $provider_http_status === 408
        || ($provider_http_status !== null && $provider_http_status >= 500 && $provider_http_status < 600);

    Logger::info('Gateway send completed', [
        'provider'       => $chosenProvider,
        'location_id'    => $locId,
        'sender_name'    => $sender,
        'api_key_source' => $apiKeySource,
        'num_recipients' => $num_recipients,
        'total_status'   => $total_status,
        'failed_count'   => $gatewaySummary['failed_count'],
    ]);
} catch (\Throwable $e) {
    $preferredProvider = strtolower(trim((string)$providerPreference));
    if (str_contains($preferredProvider, 'unisms')) {
        $chosenProvider = 'unisms';
    } elseif (str_contains($preferredProvider, 'semaphore')) {
        $chosenProvider = 'semaphore';
    } else {
        $chosenProvider = $gateway->getProviderName();
    }
    Logger::error('Gateway send threw exception', [
        'provider'    => $chosenProvider,
        'location_id' => $locId,
        'exception'   => $e->getMessage(),
    ]);
    $gatewaySummary = ProviderResultService::summarizeGatewayException($e);
    $gateway_errors = $gatewaySummary['errors'];
    $provider_http_status = $gatewaySummary['provider_http_status'];
    $total_status = $gatewaySummary['http_status'];
    // The provider answered and refused the send: nothing went out, so refund it.
    $providerConfirmedRejection = $e instanceof SmsProviderRejectedException;
    $providerOutcomeAmbiguous = $e instanceof SmsProviderTimeoutException
        && $e->requestMayHaveReachedProvider;
    $providerOutcomeAmbiguous = !$providerConfirmedRejection && (
        $providerOutcomeAmbiguous
        || $provider_http_status === 408
        || ($provider_http_status !== null && $provider_http_status >= 500 && $provider_http_status < 600)
    );
    
    $persistedError = $providerOutcomeAmbiguous
        ? 'Provider outcome unconfirmed; verify provider records before retrying. ' . $e->getMessage()
        : $e->getMessage();

    // Persist a visible message record even when the provider returned no message ID.
    $all_results = array_map(function($num) use ($e) {
        return [
            'message_id' => 'failed_' . bin2hex(random_bytes(4)),
            'status' => 'failed',
            'recipient' => $num,
            'error' => $e->getMessage()
        ];
    }, $validNumbers);
    if ($providerOutcomeAmbiguous) {
        foreach ($all_results as &$failedResult) {
            $failedResult['delivery_outcome'] = 'unknown';
            $failedResult['error'] = $persistedError;
            $failedResult['provider_reference_id'] = null;
            $failedResult['provider_message_id'] = null;
        }
        unset($failedResult);
        $gateway_errors = [$persistedError];
    }
}

if (!$providerConfirmedRejection && ($provider_http_status === 408 || ($provider_http_status !== null && $provider_http_status >= 500 && $provider_http_status < 600))) {
    $providerOutcomeAmbiguous = true;
    foreach ($all_results as &$failedResult) {
        if (is_array($failedResult) && ProviderResultService::isFailedStatus($failedResult['status'] ?? null)) {
            $failedResult['delivery_outcome'] = 'unknown';
            $failedResult['provider_reference_id'] = null;
            $failedResult['provider_message_id'] = null;
            $reason = trim((string)($failedResult['error'] ?? ''));
            if (!str_contains(strtolower($reason), 'outcome unconfirmed')) {
                $failedResult['error'] = 'Provider outcome unconfirmed; verify provider records before retrying. ' . $reason;
            }
        }
    }
    unset($failedResult);
    if (!empty($gateway_errors)) {
        $firstError = (string)($gateway_errors[0] ?? 'Provider response was not confirmed.');
        if (!str_contains(strtolower($firstError), 'outcome unconfirmed')) {
            $gateway_errors[0] = 'Provider outcome unconfirmed; verify provider records before retrying. ' . $firstError;
        }
    }
}

NolaPerformance::end('provider_send');

// Refund only a definitive provider request rejection. HTTP 408, provider 5xx,
// and transport timeouts can have ambiguous acceptance and must be reconciled.
$isExplicit4xxRejection = $providerConfirmedRejection || (
    $provider_http_status !== null
    && $provider_http_status >= 400
    && $provider_http_status < 500
    && $provider_http_status !== 408
);
$rejectedRecipients = 0;
$resolvedProvider = SenderResolver::normalizeProvider($chosenProvider);
if ($resolvedProvider === 'unisms' && !empty($all_results)) {
    foreach ($all_results as $resultRow) {
        if (!is_array($resultRow) || !ProviderResultService::isFailedStatus($resultRow['status'] ?? null)) {
            continue;
        }
        $rowStatus = isset($resultRow['provider_http_status']) && is_numeric($resultRow['provider_http_status'])
            ? (int)$resultRow['provider_http_status']
            : null;
        if ($rowStatus !== null && $rowStatus >= 400 && $rowStatus < 500 && $rowStatus !== 408) {
            $rejectedRecipients++;
        }
    }
    if ($rejectedRecipients === 0 && $num_recipients === 1 && $isExplicit4xxRejection) {
        $rejectedRecipients = 1;
    }
} elseif ($isExplicit4xxRejection) {
        // Semaphore submits a multi-recipient request as one provider request.
        // A definitive 4xx rejection applies to the whole request.
    $rejectedRecipients = $num_recipients;
}

$rejectedRecipients = min($num_recipients, max(0, $rejectedRecipients));
$refundCredits = $rejectedRecipients > 0
    ? CreditManager::calculateRequiredCredits($message, $rejectedRecipients)
    : 0;
$creditsRefunded = false;
$billingRollbackStatus = $bypassBilling ? 'skipped_billing_bypassed' : 'not_needed';
$billingRollbackError = null;

if ($refundCredits > 0 && !$bypassBilling && $billingReferenceId !== null) {
    NolaPerformance::begin('provider_rejection_refund');
    try {
        if ($usingFreeCredits) {
            $refundResult = $creditManager->refundTrialUsageOnProviderRejection(
                (string)$locId,
                $refundCredits,
                (string)$billingReferenceId
            );
        } else {
            $refundResult = $creditManager->refundProviderRequestRejection(
                (string)$account_id,
                $refundCredits,
                (string)$billingReferenceId,
                $billingAgencyId ?: null,
                (bool)($billingMasterLock ?? false)
            );
        }
        $creditsRefunded = (bool)($refundResult['refunded'] ?? false);
        $billingRollbackStatus = $creditsRefunded ? 'refunded' : 'refund_failed';
        $billingRollbackError = $creditsRefunded ? null : (string)($refundResult['reason'] ?? 'Provider rejection refund was not applied.');
        Logger::info('Provider request rejection refund processed', [
            'location_id' => $locId,
            'reference_id' => $billingReferenceId,
            'provider_http_status' => $provider_http_status,
            'rejected_recipients' => $rejectedRecipients,
            'refunded' => $refundResult['refunded'] ?? false,
            'amount' => $refundResult['amount'] ?? 0,
            'reason' => $refundResult['reason'] ?? null,
        ]);
    } catch (\Throwable $refundEx) {
        Logger::error('Provider request rejection refund failed', [
            'location_id' => $locId,
            'provider_http_status' => $provider_http_status,
            'rejected_recipients' => $rejectedRecipients,
            'exception' => $refundEx->getMessage(),
        ]);
    }
    NolaPerformance::end('provider_rejection_refund');
} elseif ($isExplicit4xxRejection && $num_recipients > 1 && $rejectedRecipients === 0) {
    $billingRollbackStatus = 'refund_not_verified';
    Logger::info('Bulk SMS refund skipped because a definitive per-recipient rejection could not be verified', [
        'location_id' => $locId,
        'provider' => $chosenProvider,
        'provider_http_status' => $provider_http_status,
    ]);
}


/* |-------------------------------------------------------------------------- | SAVE FIRESTORE |-------------------------------------------------------------------------- */
NolaPerformance::begin('message_persistence');
$saved_message_ids = [];
$message_results = array_values(array_filter($all_results, function ($msg) {
    return is_array($msg) && !empty($msg['message_id']);
}));

if (!empty($message_results)) {
    $db = get_firestore();
    $now = new \DateTime();
    $ts = new \Google\Cloud\Core\Timestamp($now);

    // A send is "bulk" (uses a shared group conversation) when:
    //   - Multiple numbers are in this single request (GHL Marketplace style), OR
    //   - A batch_id is present � the frontend always sets batch_id for bulk sends,
    //     even though it calls this endpoint one phone at a time.
    $isBulk = count($validNumbers) > 1 || !empty($batch_id);
    $prefix = $locId . '_';

    $conversation_id = $isBulk
        ? ($prefix . 'group_' . ($batch_id ?? 'bulk'))
        : ($prefix . 'conv_' . $validNumbers[0]);

    // Calculate credits per message for logging (0 if this is a free system notification)
    $credits_per_message = $bypassBilling ? 0 : CreditManager::calculateRequiredCredits($message, 1);

    foreach ($message_results as $msg) {
        $recipientRaw = $msg['number'] ?? $msg['recipient'] ?? $msg['to'] ?? null;
        $recipientArr = $recipientRaw ? clean_numbers($recipientRaw) : [];
        $recipient = $recipientArr[0] ?? $validNumbers[0];
        $providerMessageId = (string)$msg['message_id'];
        $isOutcomeUnknown = ($msg['delivery_outcome'] ?? null) === 'unknown';
        $providerReferenceId = $isOutcomeUnknown ? null : ($msg['provider_reference_id'] ?? $msg['provider_message_id'] ?? null);
        $normalizedProviderMessageId = $isOutcomeUnknown ? null : ($msg['provider_message_id'] ?? $msg['provider_reference_id'] ?? null);
        $messageId = build_local_sms_log_id((string)$locId, (string)$chosenProvider, $providerMessageId, (string)$recipient, $batch_id ? (string)$batch_id : null);
        $saved_message_ids[] = $messageId;

        $sender_id = $sender;
        $recipientKey = $recipient_key ?? $recipient;
        $recipientName = $customData['name'] ?? $recipient;

        // -- Resolve initial status from Semaphore response ---------------------
        // Semaphore returns the actual send status in the response (e.g. 'Queued', 'Sent').
        // Use it directly instead of always storing 'Sending', so the frontend
        // sees the real status immediately without waiting for the 5-min cron.
        $rawMsgStatus = strtolower($msg['status'] ?? '');
        $initialStatus = 'Sending';
        if (in_array($rawMsgStatus, ['sent', 'success', 'delivered'])) {
            $initialStatus = 'Sent';
        } elseif (in_array($rawMsgStatus, ['failed', 'expired', 'rejected', 'undelivered'])) {
            $initialStatus = 'Failed';
        }
        // 'queued' and 'pending' intentionally stay as 'Sending' � they will be
        // polled by check_message_status.php and resolved quickly.

        MessageSyncService::recordMessageEvent($db, [
            'origin' => 'send_sms',
            'conversation_id' => $conversation_id,
            'conversation_type' => $isBulk ? 'group' : 'direct',
            'conversation_members' => [$recipient],
            'append_members' => $isBulk,
            'location_id' => $locId,
            'number' => $recipient,
            'message' => $message,
            'direction' => 'outbound',
            'sender_id' => $sender_id,
            'sender_name' => $sender_id,
            'status' => $initialStatus,
            'batch_id' => $batch_id,
            'recipient_key' => $recipientKey,
            'created_at' => $ts,
            'date_created' => $ts,
            'timestamp' => $ts,
            'name' => $recipientName,
            'conversation_name' => !$isBulk ? ($recipientName ?: $recipient) : null,
            'ghl_contact_id' => $contactId,
            'message_id' => $messageId,
            'provider_reference_id' => $providerReferenceId,
            'provider_message_id' => $normalizedProviderMessageId,
            'segments' => $credits_per_message,
            'credits_used' => $credits_per_message,
            'provider' => $chosenProvider,
            'provider_preference' => $providerPreference,
            'api_key_source' => $apiKeySource,
            'sender_source' => $senderResolution['sender_source'] ?? null,
            'using_custom_key' => $usingCustomSender,
            'provider_status' => $msg['status'] ?? null,
            'provider_http_status' => $msg['provider_http_status'] ?? $provider_http_status,
            'provider_response' => $msg['provider_response'] ?? null,
            'provider_error' => $msg['error'] ?? null,
            'delivery_outcome' => $msg['delivery_outcome'] ?? null,
            'retry_status' => $isOutcomeUnknown ? 'outcome_unknown' : null,
            'suppress_provider_reference' => $isOutcomeUnknown,
            'idempotency_key' => $idempotencyKey ?? null,
            'is_system' => $isSystemNotification,
        ]);

        if (false) {
        $saveData = [
            'conversation_id' => $conversation_id,
            'location_id' => $locId,
            'number' => $recipient,
            'message' => $message,
            'direction' => 'outbound',
            'sender_id' => $sender_id,
            'sender_name' => $sender_id,
            'status' => $initialStatus,
            'batch_id' => $batch_id,
            'recipient_key' => $recipientKey,
            'created_at' => $ts,
            'date_created' => $ts,
            'name' => $recipientName,
            'message_id' => $messageId,
            'provider_reference_id' => $msg['provider_reference_id'] ?? $messageId,
            'provider_message_id' => $msg['provider_message_id'] ?? ($msg['provider_reference_id'] ?? $messageId),
            'segments' => $credits_per_message,
            'provider' => $chosenProvider,
            'provider_status' => $msg['status'] ?? null,
            'provider_response' => $msg['provider_response'] ?? null,
            'provider_error' => $msg['error'] ?? null,
            'idempotency_key' => $idempotencyKey ?? null,
            'is_system' => $isSystemNotification
        ];

        $db->collection('messages')
            ->document($messageId)
            ->set($saveData, ['merge' => true]);

        // Legacy/History log (Web UI currently reads outbound history from sms_logs)
        // Also keeps retrieve_status.php working (it polls sms_logs where status is Pending/Queued).
        $logData = [
            'message_id' => $messageId,
            'numbers' => [$recipient],
            'message' => $message,
            'sender_id' => $sender,
            'sender_name' => $sender,
            'status' => $initialStatus,
            'date_created' => $ts,
            'source' => $chosenProvider,
            'provider' => $chosenProvider,
            'batch_id' => $batch_id,
            'recipient_key' => $recipient_key ?? $recipient,
            'credits_used' => $credits_per_message,
            'conversation_id' => $conversation_id,
            'provider_reference_id' => $isOutcomeUnknown ? null : ($msg['provider_reference_id'] ?? $msg['provider_message_id'] ?? null),
            'provider_message_id' => $isOutcomeUnknown ? null : ($msg['provider_message_id'] ?? $msg['provider_reference_id'] ?? null),
            'provider_status' => $msg['status'] ?? null,
            'provider_http_status' => $msg['provider_http_status'] ?? $provider_http_status,
            'provider_error' => $msg['error'] ?? null,
            'delivery_outcome' => $msg['delivery_outcome'] ?? null,
            'retry_status' => $isOutcomeUnknown ? 'outcome_unknown' : null,
            'provider_response' => $msg['provider_response'] ?? null,
            'idempotency_key' => $idempotencyKey ?? null,
            'is_system' => $isSystemNotification
        ];

        if ($locId) {
            $logData['location_id'] = $locId;
        }

        $db->collection('sms_logs')
            ->document($messageId)
            ->set($logData, ['merge' => true]);
        }
    }

    // For bulk sends the frontend calls this endpoint once per recipient (sequential),
    // all sharing the same batch_id. Using arrayUnion in a set+merge means each call
    // atomically appends its recipient to the members list � works whether the doc
    // already exists or is being created for the very first time.
    // For direct (single) sends, we simply set the members array normally.
    if (false && $isBulk) {
        $db->collection('conversations')
            ->document($conversation_id)
            ->set([
                'id'              => $conversation_id,
                'location_id'     => $locId,
                'last_message'    => $message,
                'last_message_at' => $ts,
                'updated_at'      => $ts,
                'type'            => 'group',
                // arrayUnion creates the field if missing, appends if it exists � never duplicates
                'members'         => \Google\Cloud\Firestore\FieldValue::arrayUnion($validNumbers),
            ], ['merge' => true]);
    } elseif (false) {
        $db->collection('conversations')
            ->document($conversation_id)
            ->set([
                'id'              => $conversation_id,
                'location_id'     => $locId,
                'last_message'    => $message,
                'last_message_at' => $ts,
                'updated_at'      => $ts,
                'members'         => $validNumbers,
                'name'            => $recipientName ?: $validNumbers[0],
                'type'            => 'direct',
            ], ['merge' => true]);
    }

    if (false) try {
        require_once __DIR__ . '/../cache_helper.php';
        NolaCache::deleteRegistry("conversations_registry_{$locId}");
    } catch (\Throwable $cacheEx) {
        error_log("[send_sms] Cache invalidation failed: " . $cacheEx->getMessage());
    }

    // -- GHL Bidirectional Sync (Best-Effort) ---------------------------------
    // GHL bidirectional sync: run for every individual-number send (including bulk
    // recipients), since each message should appear in its GHL contact's conversation.
    // Sync is skipped if the message failed to send, to avoid false sync and timeouts.
    $msgSyncResp = ['success' => true, 'skipped' => true, 'reason' => 'not_single_recipient_or_failed'];
    if (count($validNumbers) === 1 && $locId && !empty($messageId) && $initialStatus !== 'Failed') {
        try {
            $ghlSync = new \Nola\Services\GhlSyncService($db, $locId, $ghlTokenRegistryId);
            $syncRes = $ghlSync->syncOutboundMessage($validNumbers[0], $message, $contactId);
            $msgSyncResp = $syncRes;

            $syncUpdate = array_filter([
                'ghl_sync_success' => (bool)($syncRes['success'] ?? false),
                'ghl_sync_skipped' => (bool)($syncRes['skipped'] ?? false),
                'ghl_sync_reason' => $syncRes['reason'] ?? null,
                'ghl_sync_error' => $syncRes['error'] ?? null,
                'ghl_sync_http_status' => $syncRes['ghl_response']['status'] ?? null,
                'ghl_sync_updated_at' => new \Google\Cloud\Core\Timestamp(new \DateTime()),
            ], static fn($v) => $v !== null);
            $db->collection('messages')->document($messageId)->set($syncUpdate, ['merge' => true]);
            $db->collection('sms_logs')->document($messageId)->set($syncUpdate, ['merge' => true]);

            if (!empty($syncRes['ghl_message_id'])) {
                $ghlMessageId = $syncRes['ghl_message_id'];
                
                // Update Firestore messages and sms_logs with GHL Message ID
                $db->collection('messages')->document($messageId)->update([
                    ['path' => 'ghl_message_id', 'value' => $ghlMessageId]
                ]);
                $db->collection('sms_logs')->document($messageId)->update([
                    ['path' => 'ghl_message_id', 'value' => $ghlMessageId]
                ]);
            } else {
                error_log('[GHL Sync] Outbound sync completed without GHL message id: ' . json_encode([
                    'location_id' => $locId,
                    'local_message_id' => $messageId,
                    'sync_result' => $syncRes,
                ]));
            }
        } catch (\Throwable $e) {
            $msgSyncResp = ['success' => false, 'error' => $e->getMessage()];
            try {
                $syncUpdate = [
                    'ghl_sync_success' => false,
                    'ghl_sync_error' => $e->getMessage(),
                    'ghl_sync_updated_at' => new \Google\Cloud\Core\Timestamp(new \DateTime()),
                ];
                $db->collection('messages')->document($messageId)->set($syncUpdate, ['merge' => true]);
                $db->collection('sms_logs')->document($messageId)->set($syncUpdate, ['merge' => true]);
            } catch (\Throwable $writeEx) {
                error_log('[GHL Sync] Failed to persist sync error: ' . $writeEx->getMessage());
            }
            error_log('[GHL Sync] Failed (non-fatal): ' . $e->getMessage());
        }
        // -- Apply Tags to GHL Contact --------------------------------------------
        // If the frontend passed tags (via the "Apply Tags" button in the Composer),
        // post them to the GHL Contacts API. Requires a resolved GHL contact ID.
        // This is non-fatal � a tagging failure will never block SMS delivery.
        $tagsToApply = $customData['tagsToApply'] ?? [];
        if (!empty($tagsToApply) && is_array($tagsToApply) && $contactId) {
            try {
                $ghlClient = new GhlClient($db, $locId, $ghlTokenRegistryId);
                $tagsResp  = $ghlClient->request(
                    'POST',
                    "/contacts/{$contactId}/tags",
                    json_encode(['tags' => $tagsToApply]),
                    '2021-07-28'
                );
                error_log("[GHL Sync] Applied " . count($tagsToApply) . " tags to contact {$contactId}: " . json_encode($tagsToApply));
            } catch (\Throwable $e) {
                error_log('[GHL Sync] Failed to apply tags (non-fatal): ' . $e->getMessage());
            }
        }
    }

// -- End GHL Sync ----------------------------------------------------------
}

// GHL-friendly log structure
$gatewayAccepted = ProviderResultService::accepted(
    $message_results ?? [],
    $saved_message_ids ?? [],
    (int)$total_status,
    $gateway_errors
);

if (!$gatewayAccepted && !$bypassBilling) {
    if ($creditsRefunded) {
        $billingRollbackStatus = 'refunded';
    } elseif ($isExplicit4xxRejection && $billingRollbackStatus === 'not_needed') {
        $billingRollbackStatus = 'refund_not_applied';
    } elseif (!$isExplicit4xxRejection && $billingReferenceId !== null) {
        $billingRollbackStatus = 'reconciliation_required';
        $billingRollbackError = 'Provider outcome was not a confirmed request rejection; automatic refund was withheld.';
    }
}

if (!$gatewayAccepted) {
    http_response_code($total_status >= 400 ? $total_status : 500);
}

$ghlStatus = $gatewayAccepted ? "success" : "error";
$recipientSummary = implode(', ', $validNumbers);
if (count($validNumbers) > 3) {
    $recipientSummary = count($validNumbers) . " recipients";
}
$summary = ($gatewayAccepted ? "Sent to " : "Failed to send to ") . $recipientSummary;
$failureReason = $gatewayAccepted ? null : gateway_failure_message($gateway_errors, $chosenProvider);
$responseMessage = $gatewayAccepted ? $sender : $failureReason;

// GHL Legacy/Success response structure
$reportedCredits = $bypassBilling ? 0 : $required_credits;
if (!$gatewayAccepted && $creditsRefunded) {
    $reportedCredits = 0;
}
$executionLog = $gatewayAccepted
    ? "Workflow SMS sent via $sender to {$recipientSummary}. Credits: {$reportedCredits}."
    : "Workflow SMS failed via $sender to {$recipientSummary}. Reason: {$failureReason}. Credits charged: {$reportedCredits}.";

Logger::response(
    $gatewayAccepted ? 200 : ($total_status >= 400 ? $total_status : 500),
    [
        'success'        => $gatewayAccepted,
        'status'         => $ghlStatus,
        'location_id'    => $locId,
        'num_recipients' => $num_recipients,
        'credits_used'   => $reportedCredits,
        'provider'       => $chosenProvider,
        'sender'         => $sender,
        'bypass_billing' => $bypassBilling,
        'is_system_notif'=> $isSystemNotification,
    ]
);

$responsePayload = [
    "status"               => $ghlStatus,
    "message"              => $responseMessage,
    "execution_log"        => $executionLog,
    "action_executed_from" => "Nola Web",
    "event_details"        => [
        "Status"       => $gatewayAccepted ? "Success" : "Failed",
        "Recipient(s)" => implode(', ', $validNumbers),
        "SMS Message"  => $message,
        "Credits Used" => $reportedCredits,
        "Sender ID"    => $sender,
        "Location ID"  => $locId,
        "Timestamp"    => date('Y-m-d H:i:s')
    ],
    "output" => [
        "success"      => $gatewayAccepted,
        "summary"      => $summary,
        "credits"      => $reportedCredits,
        "credits_attempted" => $bypassBilling ? 0 : $required_credits,
        "error"        => $failureReason,
        "location_id"  => $locId,
        "message_ids"  => $saved_message_ids ?? []
    ]
];

if (isset($idempotencyRef)) {
    try {
        $idempotencyRef->set([
            'status' => $gatewayAccepted ? 'completed' : 'failed',
            'http_status' => $gatewayAccepted ? 200 : ($total_status >= 400 ? $total_status : 500),
            'message_ids' => $saved_message_ids ?? [],
            'response_body' => $responsePayload,
            'provider' => $chosenProvider,
            'provider_http_status' => $provider_http_status,
            'scope' => $idempotencyScope ?? null,
            'workflow_execution_id' => $workflowExecutionIdForIdempotency !== null ? (string)$workflowExecutionIdForIdempotency : null,
            'updated_at' => new \Google\Cloud\Core\Timestamp(new \DateTime()),
        ], ['merge' => true]);
    } catch (\Throwable $e) {
        error_log('[send_sms] Failed to update idempotency record: ' . $e->getMessage());
    }
}

echo json_encode($responsePayload);
