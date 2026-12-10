<?php

require_once __DIR__ . '/SmsProviderInterface.php';
require_once __DIR__ . '/../TextNormalizer.php';

class UniSmsProvider implements SmsProviderInterface
{
    private $defaultApiKey;
    private $defaultSenderId;
    private $endpoint;
    private $timeoutSeconds;

    // Retry configuration for safe connection failures and idempotent operations.
    // Ambiguous SMS POSTs are never replayed automatically.
    private const MAX_ATTEMPTS    = 3;
    private const BASE_DELAY_MS   = 500;  // 500 ms after attempt 1
    private const MAX_DELAY_MS    = 3000; // cap at 3 s

    /**
     * Keep the send request fast: full connectivity probes run only from the
     * scheduled health-check endpoint, never inline with a customer SMS send.
     */
    private static function logDeferredDiagnostic(string $provider, string $error, string $context): void
    {
        error_log(json_encode([
            'event' => 'sms_connectivity_probe_deferred',
            'provider' => $provider,
            'context' => $context,
            'request_id' => class_exists('NolaPerformance') ? NolaPerformance::currentRequestId() : null,
            'error' => substr($error, 0, 300),
            'probe' => 'scheduled_health_check',
        ]));
    }

    public function __construct(array $config = [])
    {
        $this->defaultApiKey    = $config['UNISMS_API_KEY']        ?? '';
        $this->defaultSenderId  = $config['UNISMS_SENDER_ID']      ?? '';
        $this->endpoint         = $config['UNISMS_ENDPOINT']        ?? 'https://unismsapi.com/api';
        $this->timeoutSeconds   = (int)($config['UNISMS_TIMEOUT_SECONDS'] ?? 15);
    }

    private function getApiKey(?string $apiKey): string
    {
        $resolved = !empty($apiKey) ? $apiKey : $this->defaultApiKey;
        if (trim((string)$resolved) === '') {
            throw new \Exception('UniSMS API key is not configured');
        }
        return $resolved;
    }

    private function currentRequestId(): ?string
    {
        if (class_exists('NolaPerformance') && method_exists('NolaPerformance', 'currentRequestId')) {
            return NolaPerformance::currentRequestId();
        }
        $requestId = $_SERVER['HTTP_X_REQUEST_ID'] ?? null;
        return is_string($requestId) && $requestId !== '' ? $requestId : null;
    }

    public static function containsLink(string $text): bool
    {
        return (bool)preg_match('/\b(?:https?:\/\/|www\.)\S+\b/i', $text)
            || (bool)preg_match('/\b[a-zA-Z0-9-]+\.(?:com|org|net|io|me|ph|co|app|link|xyz)\b/i', $text);
    }

    public static function linksAllowedByConfig(array $config): bool
    {
        if (array_key_exists('allow_links', $config)) {
            return filter_var($config['allow_links'], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) !== false;
        }

        foreach (['links_prohibited', 'prohibit_links', 'urls_prohibited'] as $field) {
            if (array_key_exists($field, $config)) {
                return filter_var($config[$field], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) !== true;
            }
        }

        return true;
    }

    private function formatNumber(string $number): string
    {
        $digits = preg_replace('/\D/', '', $number);
        if (str_starts_with($digits, '09') && strlen($digits) === 11) {
            return '+63' . substr($digits, 1);
        }
        if (str_starts_with($digits, '639') && strlen($digits) === 12) {
            return '+' . $digits;
        }
        if (str_starts_with($digits, '9') && strlen($digits) === 10) {
            return '+63' . $digits;
        }
        return '+' . $digits;
    }

    /**
     * Compute retry delay with exponential backoff + jitter.
     * attempt 1 → ~500 ms, attempt 2 → ~1 000 ms, capped at MAX_DELAY_MS.
     */
    private function retryDelayMs(int $attempt): int
    {
        $base  = self::BASE_DELAY_MS * (2 ** ($attempt - 1));          // 500, 1000, 2000 …
        $jitter = random_int(0, (int)($base * 0.3));                    // ±30 % jitter
        return min($base + $jitter, self::MAX_DELAY_MS);
    }

    /**
     * Execute a cURL request to the UniSMS API. Safe connection failures and
     * idempotent reads may retry; ambiguous SMS POST outcomes do not.
     *
     * @param  string      $path    API path, e.g. 'sms' or 'account'
     * @param  string      $method  'GET' or 'POST'
     * @param  mixed       $payload JSON-serialisable body for POST requests
     * @param  string      $apiKey  UniSMS API key
     * @return array{code:int, body:array, raw:string}
     * @throws \Exception  Only when all retry attempts are exhausted (connection-level error)
     */
    private function executeRequest(
        string $path,
        string $method,
        $payload,
        string $apiKey,
        int    $maxAttempts = self::MAX_ATTEMPTS,
        ?int   $timeoutOverride = null,
        bool   $sleepOnRateLimit = true
    ): array {
        $url = rtrim($this->endpoint, '/') . '/' . ltrim($path, '/');

        $headers = [
            "Content-Type: application/json",
            "Accept: application/json",
        ];

        $lastCurlError = '';
        $lastHttpCode  = 0;
        $lastResponse  = false;
        $lastErrNo     = 0;
        $lastUploadBytes = 0.0;
        $effectiveTimeout = $timeoutOverride !== null ? max(1, $timeoutOverride) : min(7, max(1, $this->timeoutSeconds));

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $startTime = microtime(true);
            $ch = curl_init($url);

            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(5, $effectiveTimeout));
            curl_setopt($ch, CURLOPT_TIMEOUT, $effectiveTimeout);
            curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
            curl_setopt($ch, CURLOPT_TCP_NODELAY, 1); // Disable Nagle's algorithm for instant packet dispatch
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_USERPWD, $apiKey . ":");
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
            // Capture response headers so we can read Retry-After on 429
            $responseHeaders = [];
            curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $header) use (&$responseHeaders) {
                $parts = explode(':', $header, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($header);
            });

            if ($method === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
            } else {
                curl_setopt($ch, CURLOPT_HTTPGET, true);
            }

            $lastResponse  = curl_exec($ch);
            $lastHttpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $lastUploadBytes = (float)curl_getinfo($ch, CURLINFO_SIZE_UPLOAD);
            $lastCurlError = curl_error($ch);
            $lastErrNo     = curl_errno($ch);
            curl_close($ch);

            $latencyMs = round((microtime(true) - $startTime) * 1000, 1);
            $operation = $method === 'POST' && trim($path, '/') === 'sms'
                ? 'message_send'
                : (str_starts_with(trim($path, '/'), 'sms/') ? 'message_status' : 'api_request');

            // --- Success ---
            if ($lastResponse !== false && $lastHttpCode >= 200 && $lastHttpCode < 300) {
                error_log(json_encode([
                    'event' => 'sms_provider_attempt',
                    'provider' => 'unisms',
                    'operation' => $operation,
                    'request_id' => $this->currentRequestId(),
                    'attempt_number' => $attempt,
                    'max_attempts' => $maxAttempts,
                    'latency_ms' => $latencyMs,
                    'http_code' => $lastHttpCode,
                    'curl_errno' => $lastErrNo,
                    'outcome' => 'accepted',
                ]));
                if ($attempt > 1) {
                    error_log(json_encode([
                        'event'          => 'sms_retry_attempt',
                        'provider'       => 'unisms',
                        'operation'      => $operation,
                        'request_id'     => $this->currentRequestId(),
                        'attempt_number' => $attempt,
                        'max_attempts'   => $maxAttempts,
                        'latency_ms'     => $latencyMs,
                        'http_code'      => $lastHttpCode,
                        'outcome'        => 'success_on_retry'
                    ]));
                }
                break;
            }

            $isConnectionError = ($lastResponse === false);
            $isServerError     = ($lastHttpCode >= 500 && $lastHttpCode < 600);
            $isHttpTimeout     = ($lastHttpCode === 408);
            $isRateLimit       = ($lastHttpCode === 429);
            $isTransient       = $isConnectionError || $isServerError || $isHttpTimeout || $isRateLimit;
            // Never replay a send POST after bytes may have reached UniSMS.
            // The provider may have accepted the SMS even if its response was
            // lost or it returned a transient server error.
            $ambiguousSendOutcome = $operation === 'message_send' && (
                $isServerError || $isHttpTimeout || ($isConnectionError && $lastUploadBytes > 0)
            );
            $isHardSocketError = $isConnectionError && $latencyMs < 1000 && in_array($lastErrNo, [6, 7, 35], true);
            $attemptOutcome = $isRateLimit
                ? 'rate_limited'
                : ($ambiguousSendOutcome
                    ? 'ambiguous_no_retry'
                    : ($isHardSocketError && $attempt >= 2
                    ? 'fail_fast_aborted'
                    : (($isTransient && $attempt < $maxAttempts) ? 'retrying' : 'final_failure')));
            error_log(json_encode([
                'event' => 'sms_provider_attempt',
                'provider' => 'unisms',
                'operation' => $operation,
                'request_id' => $this->currentRequestId(),
                'attempt_number' => $attempt,
                'max_attempts' => $maxAttempts,
                'latency_ms' => $latencyMs,
                'http_code' => $lastHttpCode > 0 ? $lastHttpCode : null,
                'curl_errno' => $lastErrNo,
                'uploaded_bytes' => (int)$lastUploadBytes,
                'curl_error' => $lastCurlError !== '' ? substr($lastCurlError, 0, 200) : null,
                'outcome' => $attemptOutcome,
            ]));

            if ($ambiguousSendOutcome) {
                break;
            }

            // Fail-Fast check for hard socket errors
            if ($isHardSocketError && $attempt >= 2) {
                error_log(json_encode([
                    'event'          => 'sms_retry_attempt',
                    'provider'       => 'unisms',
                    'operation'      => $operation,
                    'request_id'     => $this->currentRequestId(),
                    'attempt_number' => $attempt,
                    'max_attempts'   => $maxAttempts,
                    'latency_ms'     => $latencyMs,
                    'curl_errno'     => $lastErrNo,
                    'curl_error'     => $lastCurlError,
                    'outcome'        => 'fail_fast_aborted'
                ]));
                break;
            }

            if ($isTransient && $attempt < $maxAttempts) {
                if ($isRateLimit) {
                    if (!$sleepOnRateLimit) {
                        break;
                    }
                    // Respect UniSMS's Retry-After header; default to 10 s if not provided
                    $retryAfterSec = (int)($responseHeaders['retry-after'] ?? 10);
                    $retryAfterSec = max(1, min($retryAfterSec, 60)); // clamp 1–60 s
                    error_log(sprintf(
                        '[UniSmsProvider] Attempt %d/%d — HTTP 429 Rate Limited. Waiting %d s (Retry-After)…',
                        $attempt, $maxAttempts, $retryAfterSec
                    ));
                    sleep($retryAfterSec);
                } else {
                    $delayMs = $this->retryDelayMs($attempt);
                    error_log(sprintf(
                        '[UniSmsProvider] Attempt %d/%d failed — %s. Retrying in %d ms…',
                        $attempt,
                        $maxAttempts,
                        $isConnectionError
                            ? 'cURL error: ' . $lastCurlError
                            : 'HTTP ' . $lastHttpCode,
                        $delayMs
                    ));
                    usleep($delayMs * 1000);
                }
                continue;
            }

            // Non-transient error (other 4xx) or last attempt — fall through
            break;
        }

        if ($lastResponse === false) {
            // Record the failure, but leave full network probes to the scheduled check.
            self::logDeferredDiagnostic('unisms', 'cURL error: ' . $lastCurlError, 'send');

            $isTimeout = (
                stripos($lastCurlError, 'timed out') !== false ||
                stripos($lastCurlError, 'Connection timed') !== false ||
                stripos($lastCurlError, 'Operation timed') !== false ||
                in_array($lastErrNo, [28, 408], true)
            );

            if ($isTimeout) {
                $recipient = is_array($payload) ? ($payload['recipient'] ?? ($payload['recipients'][0] ?? '')) : '';
                $senderId  = is_array($payload) ? ($payload['sender_id'] ?? '') : '';
                throw new UniSmsTimeoutException(
                    "UniSMS cURL error: " . $lastCurlError,
                    $lastCurlError,
                    (string)$senderId,
                    (string)$recipient,
                    $lastUploadBytes > 0
                );
            }

            throw new \Exception("UniSMS cURL error: " . $lastCurlError);
        }

        if ($lastHttpCode === 408) {
            $recipient = is_array($payload) ? ($payload['recipient'] ?? ($payload['recipients'][0] ?? '')) : '';
            $senderId  = is_array($payload) ? ($payload['sender_id'] ?? '') : '';
            throw new UniSmsTimeoutException(
                'UniSMS send timed out (HTTP 408)',
                'HTTP 408',
                (string)$senderId,
                (string)$recipient,
                true
            );
        }

        $decoded = json_decode($lastResponse, true);
        return [
            'code' => $lastHttpCode,
            'body' => is_array($decoded) ? $decoded : [],
            'raw'  => (string)$lastResponse,
        ];
    }

    private function messageBody(array $body): array
    {
        if (isset($body['message']) && is_array($body['message'])) {
            return $body['message'];
        }
        return $body;
    }

    public function sendSingle(string $number, string $message, string $senderId, ?string $apiKey = null): array
    {
        $resolvedKey  = $this->getApiKey($apiKey);
        $formattedNum = $this->formatNumber($number);

        // Fail-safe emoji sanitization: UniSMS API rejects non-GSM-7/emoji characters with HTTP 422/500
        $message = TextNormalizer::sanitizeGsm7($message);

        $payload = [
            'recipient' => $formattedNum,
            'content'   => $message,
            'sender_id' => !empty($senderId) ? $senderId : $this->defaultSenderId,
        ];

        // A rate-limited send is a definitive rejection. Do not sleep inside
        // the interactive request; return the 429 so the UI can report it.
        $res = $this->executeRequest('sms', 'POST', $payload, $resolvedKey, self::MAX_ATTEMPTS, null, false);

        if ($res['code'] < 200 || $res['code'] >= 300) {
            $msg = $res['body']['message'] ?? $res['body']['error'] ?? 'UniSMS HTTP ' . $res['code'];
            if (is_array($msg)) {
                $msg = json_encode($msg);
            }
            if ($msg === 'UniSMS HTTP ' . $res['code'] && trim((string)$res['raw']) !== '') {
                $msg .= ': ' . substr((string)$res['raw'], 0, 300);
            }
            throw new \Exception("UniSMS send failed (HTTP {$res['code']}): " . $msg);
        }

        $body  = $this->messageBody($res['body']);
        $refId = $body['reference_id'] ?? $body['id'] ?? null;
        if (!$refId) {
            throw new UniSmsTimeoutException(
                'UniSMS accepted the request but returned no provider reference ID; provider outcome is unconfirmed.',
                'HTTP ' . $res['code'] . ' response missing reference_id',
                (string)($payload['sender_id'] ?? ''),
                $number,
                true
            );
        }

        return [
            'message_id'             => (string)$refId,
            'provider_reference_id'  => (string)$refId,
            'provider_message_id'    => (string)$refId,
            'status'                 => $this->normalizeStatus($body['status'] ?? 'pending'),
            'recipient'              => $number,
            'provider_response'      => $body,
        ];
    }

    public function sendBulk(array $numbers, string $message, string $senderId, ?string $apiKey = null): array
    {
        // To preserve direct 1-to-1 Firestore document mapping, we send individual messages.
        // This ensures every recipient has their own unique reference_id and we can monitor statuses correctly.
        $results = [];
        foreach ($numbers as $number) {
            try {
                $res       = $this->sendSingle($number, $message, $senderId, $apiKey);
                $results[] = $res;
            } catch (SmsProviderTimeoutException $e) {
                throw $e;
            } catch (\Exception $e) {
                $providerHttpStatus = null;
                if (preg_match('/HTTP\s+(\d{3})/i', $e->getMessage(), $m)) {
                    $providerHttpStatus = (int)$m[1];
                }
                // Return failed status for this number so it logs correctly
                $results[] = [
                    'message_id'            => 'failed_' . bin2hex(random_bytes(4)),
                    'provider_reference_id' => null,
                    'provider_message_id'   => null,
                    'provider_http_status'  => $providerHttpStatus,
                    'status'                => 'failed',
                    'recipient'             => $number,
                    'error'                 => $e->getMessage(),
                    'provider_response'     => [
                        'status' => 'failed',
                        'error'  => $e->getMessage(),
                    ],
                ];
            }
        }
        return $results;
    }

    public function checkStatus(string $messageId, ?string $apiKey = null): array
    {
        $resolvedKey = $this->getApiKey($apiKey);
        try {
            $res = $this->executeRequest('sms/' . urlencode($messageId), 'GET', null, $resolvedKey);
            if ($res['code'] === 404) {
                return ['status' => 'not_found'];
            }
            if ($res['code'] < 200 || $res['code'] >= 300) {
                return ['status' => 'error'];
            }

            $body      = $this->messageBody($res['body']);
            $statusStr = '';
            if (isset($body[0]['status'])) {
                $statusStr = $body[0]['status'];
            } elseif (isset($body['status'])) {
                $statusStr = $body['status'];
            }

            if ($statusStr) {
                return ['status' => $this->normalizeStatus($statusStr)];
            }
        } catch (\Exception $e) {
            return ['status' => 'error'];
        }

        return ['status' => 'sending'];
    }

    public function checkAccount(?string $apiKey = null): array
    {
        $resolvedKey = $this->getApiKey($apiKey);
        try {
            $res = $this->executeRequest('account', 'GET', null, $resolvedKey, 1, 4, false);
            if ($res['code'] === 429) {
                return ['status' => 'error', 'credits' => 0, 'error' => 'HTTP 429 Rate Limited'];
            }
            if ($res['code'] < 200 || $res['code'] >= 300) {
                return ['status' => 'inactive', 'credits' => 0];
            }

            $body    = $res['body'];
            $status  = $body['status']      ?? 'active';
            $credits = $body['sms_credits'] ?? 0;

            return [
                'status'     => $status,
                'credits'    => (int)$credits,
                'email'      => $body['email']      ?? null,
                'sid_tokens' => isset($body['sid_tokens']) ? (int)$body['sid_tokens'] : null,
            ];
        } catch (\Exception $e) {
            return ['status' => 'inactive', 'credits' => 0];
        }
    }

    public function normalizeStatus(string $rawStatus): string
    {
        $l = strtolower(trim($rawStatus));
        if (in_array($l, ['pending', 'queued'])) {
            return 'queued';
        }
        if (in_array($l, ['retrying', 'sending'])) {
            return 'sending';
        }
        if (in_array($l, ['sent', 'success', 'delivered'])) {
            return 'sent';
        }
        if (in_array($l, ['failed', 'expired', 'rejected', 'undelivered'])) {
            return 'failed';
        }
        return $l;
    }
}
