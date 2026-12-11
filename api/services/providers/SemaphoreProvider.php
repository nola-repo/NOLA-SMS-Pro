<?php

require_once __DIR__ . '/SmsProviderInterface.php';
require_once __DIR__ . '/../TextNormalizer.php';

class SemaphoreProvider implements SmsProviderInterface
{
    private $defaultApiKey;
    private $apiUrl;
    private array $config = [];

    // Retry configuration (shared by all methods)
    private const MAX_ATTEMPTS  = 4;    // Used for safe/idempotent provider operations; ambiguous sends stop after one attempt
    private const BASE_DELAY_MS = 800;  // 800ms base → attempt delays ~800ms, ~1600ms, ~3000ms(capped)
    private const MAX_DELAY_MS  = 3000; // cap at 3 s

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
        $this->config = $config;
        $this->defaultApiKey = $config['SEMAPHORE_API_KEY'] ?? '';
        $this->apiUrl        = $config['SEMAPHORE_URL'] ?? 'https://api.semaphore.co/api/v4/messages';
    }

    private function getApiKey(?string $apiKey): string
    {
        return !empty($apiKey) ? $apiKey : $this->defaultApiKey;
    }

    private function currentRequestId(): ?string
    {
        if (class_exists('NolaPerformance') && method_exists('NolaPerformance', 'currentRequestId')) {
            return NolaPerformance::currentRequestId();
        }
        $requestId = $_SERVER['HTTP_X_REQUEST_ID'] ?? null;
        return is_string($requestId) && $requestId !== '' ? $requestId : null;
    }

    private function configuredInt(string $name, int $default, int $min, int $max): int
    {
        $raw = $this->config[$name] ?? getenv($name);
        $value = is_numeric($raw) ? (int)$raw : $default;
        return max($min, min($max, $value));
    }

    private function retryAfterSeconds(array $responseHeaders): ?int
    {
        $value = trim((string)($responseHeaders['retry-after'] ?? ''));
        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            return min(86400, (int)$value);
        }

        $retryAt = strtotime($value);
        if ($retryAt === false) {
            return null;
        }

        return min(86400, max(0, $retryAt - time()));
    }

    private function pacingIntervalMs(string $apiKey): int
    {
        // Semaphore documents /messages at 120 requests per minute. Keep a
        // minimum 600 ms between requests per key to leave burst headroom.
        $globalKey = trim((string)($this->config['SEMAPHORE_GLOBAL_API_KEY'] ?? getenv('SEMAPHORE_GLOBAL_API_KEY') ?: ''));
        $isSharedGlobalKey = $globalKey !== '' && hash_equals($globalKey, $apiKey);

        return $isSharedGlobalKey
            ? $this->configuredInt('SEMAPHORE_GLOBAL_MIN_INTERVAL_MS', 1200, 600, 10000)
            : $this->configuredInt('SEMAPHORE_MIN_INTERVAL_MS', 600, 600, 10000);
    }

    private function maxPacingWaitMs(): int
    {
        return $this->configuredInt('SEMAPHORE_MAX_PACING_WAIT_MS', 10000, 0, 30000);
    }

    /**
     * Reserve a per-API-key send slot. Firestore serializes Cloud Run instances;
     * local file locking is only a development/fallback path.
     *
     * @return mixed File pointer handle, string 'firestore_locked', or null
     */
    private function acquirePacingLock(string $apiKey)
    {
        $lockStartedAt = microtime(true);
        $minIntervalMs = $this->pacingIntervalMs($apiKey);
        if ($minIntervalMs <= 0) {
            return null;
        }

        // 1. Try Firestore distributed lock first
        try {
            require_once __DIR__ . '/../../webhook/firestore_client.php';
            $db = get_firestore();
            if ($db) {
                $hash = md5($apiKey);
                $docRef = $db->collection('system_locks')->document('semaphore_pacing_' . $hash);

                $waitMs = 0;
                $reservedAtMs = 0.0;
                $transactionStartedAt = microtime(true);
                $db->runTransaction(function ($transaction) use ($docRef, $minIntervalMs, &$waitMs, &$reservedAtMs) {
                    $snapshot = $transaction->snapshot($docRef);
                    $nowMs = microtime(true) * 1000;
                    $lastTimeMs = 0;

                    if ($snapshot->exists()) {
                        $lastTimeMs = (float)($snapshot->data()['last_microtime'] ?? 0);
                    }

                    $reservedAtMs = max($nowMs, $lastTimeMs + $minIntervalMs);
                    $waitMs = max(0, (int)ceil($reservedAtMs - $nowMs));

                    $transaction->set($docRef, [
                        'last_microtime' => $reservedAtMs,
                        'min_interval_ms' => $minIntervalMs,
                        'updated_at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                    ]);
                });

                $maxWaitMs = $this->maxPacingWaitMs();
                if ($waitMs > $maxWaitMs) {
                    error_log('[SemaphoreProvider] Pacing wait capped ' . json_encode([
                        'key_hash' => $hash,
                        'requested_wait_ms' => $waitMs,
                        'max_wait_ms' => $maxWaitMs,
                    ]));
                    $waitMs = $maxWaitMs;
                }
                if ($waitMs > 0) {
                    usleep($waitMs * 1000);
                }

                error_log(json_encode([
                    'event' => 'sms_pacing_lock',
                    'provider' => 'semaphore',
                    'request_id' => $this->currentRequestId(),
                    'lock_type' => 'firestore',
                    'key_hash' => $hash,
                    'transaction_ms' => round((microtime(true) - $transactionStartedAt) * 1000, 1),
                    'wait_ms' => $waitMs,
                    'total_ms' => round((microtime(true) - $lockStartedAt) * 1000, 1),
                ]));
                return 'firestore_locked';
            }
        } catch (\Throwable $e) {
            error_log('[SemaphoreProvider] Firestore pacing lock failed, falling back to local file lock. ' . json_encode([
                'request_id' => $this->currentRequestId(),
                'error' => substr($e->getMessage(), 0, 300),
            ]));
        }

        // 2. Fallback to Local File Lock
        try {
            $hash = md5($apiKey);
            $lockPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nola_semaphore_pacing_' . $hash . '.lock';
            $fp = @fopen($lockPath, 'c+');
            if ($fp && @flock($fp, LOCK_EX)) {
                $lastMicroTime = (float)@stream_get_contents($fp);
                $now = microtime(true);
                $elapsedMs = ($now - $lastMicroTime) * 1000;

                if ($elapsedMs < $minIntervalMs && $lastMicroTime > 0) {
                    $sleepUs = (int)(($minIntervalMs - $elapsedMs) * 1000);
                    $maxSleepUs = $this->maxPacingWaitMs() * 1000;
                    if ($sleepUs > 0) {
                        $sleepUs = min($sleepUs, $maxSleepUs);
                        usleep($sleepUs);
                    }
                }
                
                ftruncate($fp, 0);
                rewind($fp);
                fwrite($fp, (string)microtime(true));
                fflush($fp);
                return $fp;
            }
        } catch (\Throwable $e) {
            // Fallback gracefully to direct execution if OS temp lock fails
        }
        return null;
    }

    private function releasePacingLock($fp): void
    {
        if ($fp === 'firestore_locked') {
            return;
        }
        if ($fp) {
            try {
                @flock($fp, LOCK_UN);
                @fclose($fp);
            } catch (\Throwable $e) {
                // Ignore lock release cleanup errors
            }
        }
    }

    /**
     * Compute retry delay with exponential backoff + jitter.
     * attempt 1 → ~500 ms, attempt 2 → ~1 000 ms, capped at MAX_DELAY_MS.
     */
    private function retryDelayMs(int $attempt): int
    {
        $base   = self::BASE_DELAY_MS * (2 ** ($attempt - 1));
        $jitter = random_int(0, (int)($base * 0.3));
        return min($base + $jitter, self::MAX_DELAY_MS);
    }

    /**
     * Execute a raw cURL call with automatic retry on transient failures.
     *
     * Empirical Latency Rationale (from connectivity_incidents & logs):
     * - p50: ~80 ms | p95: ~655 ms | p99: ~4,200 ms
     * - Attempt 1 connectTimeout = 10s, totalTimeout = 12s
     * - Attempt 2+ adaptive totalTimeout = 18s
     *
     * @param  string $url
     * @param  string $method   'GET' or 'POST'
     * @param  mixed  $payload  JSON body for POST (null for GET)
     * @param  array  $headers  HTTP headers
     * @param  int    $connectTimeout  cURL connect timeout in seconds
     * @param  int    $totalTimeout    cURL total timeout in seconds
     * @param  int    $maxAttempts    cURL max retry attempts
     * @return array{response:string|false, httpCode:int, curlError:string, curlErrNo:int, uploadedBytes:float, retryAfterSeconds:?int}
     */
    private function curlWithRetry(
        string $url,
        string $method,
        $payload,
        array  $headers = [],
        int    $connectTimeout = 10,
        int    $totalTimeout   = 12,
        int    $maxAttempts    = 3,
        string $operation = 'api_request'
    ): array {
        $lastResponse  = false;
        $lastHttpCode  = 0;
        $lastCurlError = '';
        $lastErrNo     = 0;
        $lastUploadBytes = 0.0;
        $lastRetryAfterSeconds = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $startTime = microtime(true);
            $ch = curl_init($url);
            
            // Adaptive total timeout: Attempt 1 uses $totalTimeout (12s), Attempt 2+ extends to 18s
            $attemptTotalTimeout = ($attempt === 1) ? $totalTimeout : min($totalTimeout + 6, 20);

            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $connectTimeout);
            curl_setopt($ch, CURLOPT_TIMEOUT, $attemptTotalTimeout);
            curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
            curl_setopt($ch, CURLOPT_TCP_NODELAY, 1); // Disable Nagle's algorithm for instant packet dispatch
            curl_setopt($ch, CURLOPT_ENCODING, '');
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 3);


            // Determine content type and body encoding
            $isJson = false;
            foreach ($headers as $h) {
                if (stripos($h, 'application/json') !== false) {
                    $isJson = true;
                    break;
                }
            }

            if (empty($headers) && $method === 'POST') {
                $headers = ["Content-Type: application/x-www-form-urlencoded"];
            }
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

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
                if (is_array($payload)) {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $isJson ? json_encode($payload) : http_build_query($payload));
                } else {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
                }
            }

            $lastResponse  = curl_exec($ch);
            $lastHttpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $lastUploadBytes = (float)curl_getinfo($ch, CURLINFO_SIZE_UPLOAD);
            $lastCurlError = curl_error($ch);
            $lastErrNo     = curl_errno($ch);
            curl_close($ch);

            $latencyMs = round((microtime(true) - $startTime) * 1000, 1);
            $lastRetryAfterSeconds = $this->retryAfterSeconds($responseHeaders);

            // Success
            if ($lastResponse !== false && $lastHttpCode >= 200 && $lastHttpCode < 300) {
                error_log(json_encode([
                    'event' => 'sms_provider_attempt',
                    'provider' => 'semaphore',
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
                        'provider'       => 'semaphore',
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
            // A send POST that reached the provider may have been accepted even
            // when its response is 408/5xx or the response connection times out.
            // Retrying such requests inline can duplicate real SMS sends.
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
                'provider' => 'semaphore',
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

            // A 429 is an explicit instruction to slow down. Do not amplify it
            // with sub-second inline retries; callers can defer or surface it.
            if ($isRateLimit) {
                error_log(json_encode([
                    'event'                => 'sms_rate_limit_deferred',
                    'provider'             => 'semaphore',
                    'operation'            => $operation,
                    'request_id'           => $this->currentRequestId(),
                    'attempt_number'       => $attempt,
                    'max_attempts'         => $maxAttempts,
                    'latency_ms'           => $latencyMs,
                    'http_code'            => $lastHttpCode,
                    'retry_after_seconds'  => $lastRetryAfterSeconds,
                    'outcome'              => 'deferred_to_caller',
                ]));
                break;
            }

            // Fail-Fast check: Hard socket errors (DNS fail, connection refused <1s) should stop early
            if ($isHardSocketError && $attempt >= 2) {
                error_log(json_encode([
                    'event'          => 'sms_retry_attempt',
                    'provider'       => 'semaphore',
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
                $delayMs = $isRateLimit ? random_int(400, 800) : $this->retryDelayMs($attempt);

                // Structured JSON logging for every retry event
                error_log(json_encode([
                    'event'          => 'sms_retry_attempt',
                    'provider'       => 'semaphore',
                    'operation'      => $operation,
                    'request_id'     => $this->currentRequestId(),
                    'attempt_number' => $attempt,
                    'max_attempts'   => $maxAttempts,
                    'latency_ms'     => $latencyMs,
                    'http_code'      => $lastHttpCode,
                    'curl_errno'     => $lastErrNo,
                    'curl_error'     => $lastCurlError,
                    'delay_ms'       => $delayMs,
                    'outcome'        => 'retrying'
                ]));

                usleep($delayMs * 1000);
                continue;
            }

            // Non-transient (other 4xx) or last attempt — stop retrying
            break;
        }

        return [
            'response'   => $lastResponse,
            'httpCode'   => $lastHttpCode,
            'curlError'  => $lastCurlError,
            'curlErrNo'  => $lastErrNo,
            'uploadedBytes' => $lastUploadBytes,
            'retryAfterSeconds' => $lastRetryAfterSeconds,
        ];
    }

    /**
     * Readable, bounded reason from a non-2xx Semaphore body, with the API key redacted.
     */
    private function providerErrorDetail($decoded, $rawResponse, string $apiKey): string
    {
        $detail = '';
        if (is_array($decoded)) {
            $parts = [];
            array_walk_recursive($decoded, function ($value, $key) use (&$parts) {
                if (is_scalar($value) && trim((string)$value) !== '') {
                    $parts[] = (is_string($key) ? $key . ': ' : '') . trim((string)$value);
                }
            });
            $detail = implode('; ', $parts);
        }
        if ($detail === '' && is_string($rawResponse)) {
            $detail = trim((string)preg_replace('/\s+/', ' ', strip_tags($rawResponse)));
        }
        if ($apiKey !== '') {
            $detail = str_replace($apiKey, '[redacted]', $detail);
        }
        return substr($detail, 0, 300);
    }

    private function containsMessageId($decoded): bool
    {
        if (!is_array($decoded)) {
            return false;
        }
        $found = false;
        array_walk_recursive($decoded, function ($value, $key) use (&$found) {
            if ($key === 'message_id' && $value !== null && $value !== '') {
                $found = true;
            }
        });
        return $found;
    }

    public function sendSingle(string $number, string $message, string $senderId, ?string $apiKey = null): array
    {
        return $this->sendBulk([$number], $message, $senderId, $apiKey);
    }

    public function sendBulk(array $numbers, string $message, string $senderId, ?string $apiKey = null): array
    {
        $message = TextNormalizer::sanitizeGsm7($message);
        $resolvedKey = $this->getApiKey($apiKey);
        $payload = [
            'apikey'     => $resolvedKey,
            'number'     => implode(',', $numbers),
            'message'    => $message,
            'sendername' => $senderId,
        ];

        // Distributed per-key pacing keeps concurrent Cloud Run instances under the provider limit.
        $lockFp = $this->acquirePacingLock($resolvedKey);

        try {
            // Adaptive timeouts: connectTimeout = 5s, totalTimeout = 7s (Attempt 2+ up to 12s)
            $result = $this->curlWithRetry(
                $this->apiUrl,
                'POST',
                $payload,
                ["Content-Type: application/x-www-form-urlencoded"],
                5,
                7,
                3,
                'message_send'
            );
        } finally {
            $this->releasePacingLock($lockFp);
        }

        if ($result['response'] === false) {
            // Record the failure, but leave full network probes to the scheduled check.
            self::logDeferredDiagnostic('semaphore', 'cURL error: ' . $result['curlError'], 'send');

            $curlErr = $result['curlError'];
            $isTimeout = (
                stripos($curlErr, 'timed out') !== false ||
                stripos($curlErr, 'Connection timed') !== false ||
                stripos($curlErr, 'Operation timed') !== false ||
                in_array($result['curlErrNo'] ?? 0, [28, 408], true) // CURLE_OPERATION_TIMEDOUT
            );

            if ($isTimeout) {
                // Retryable — caller should queue this for background retry
                throw new SemaphoreTimeoutException(
                    "Semaphore cURL error: " . $curlErr,
                    $curlErr,
                    $senderId,
                    $numbers[0] ?? '',
                    null,
                    (float)($result['uploadedBytes'] ?? 0) > 0
                );
            }

            // Non-timeout (hard socket error, DNS fail, etc.) — not retryable
            throw new \Exception("Semaphore cURL error: " . $curlErr);
        }

        $httpCode = $result['httpCode'];
        $decoded  = json_decode($result['response'], true);

        $errorDetail = '';
        if ($httpCode < 200 || $httpCode >= 300) {
            // Semaphore error bodies are often field arrays (e.g. {"sendername":["..."]})
            // or HTML, which the message/error lookups below cannot read. Keep the
            // provider's own reason so a 500 is diagnosable instead of generic.
            $errorDetail = $this->providerErrorDetail($decoded, $result['response'], $resolvedKey);
            error_log(json_encode([
                'event'        => 'semaphore_error_response',
                'operation'    => 'message_send',
                'request_id'   => $this->currentRequestId(),
                'http_code'    => $httpCode,
                'key_hash'     => md5($resolvedKey),
                'sender_id'    => $senderId,
                'error_detail' => $errorDetail !== '' ? $errorDetail : null,
            ]));
        }

        if ($httpCode === 429) {
            $msg = $decoded['message'] ?? $decoded['error'] ?? 'rate limited';
            throw new SemaphoreRateLimitException(
                'Semaphore rate limited (HTTP 429: ' . $msg . ')',
                'HTTP 429',
                $senderId,
                $numbers[0] ?? '',
                $result['retryAfterSeconds'] ?? null
            );
        }

        if ($httpCode === 408) {
            $msg = $decoded['message'] ?? $decoded['error'] ?? 'Semaphore HTTP ' . $httpCode;
            throw new SemaphoreTimeoutException(
                'Semaphore request timed out (HTTP 408: ' . $msg . ')',
                $msg,
                $senderId,
                $numbers[0] ?? '',
                $result['retryAfterSeconds'] ?? null,
                true
            );
        }

        if ($httpCode === 500 && !$this->containsMessageId($decoded)) {
            // Semaphore answered with an error and issued no message ID. In
            // production this has come back in ~80ms for every send on a
            // failing account, so treat it as a refusal: mark Failed and
            // refund. 502/503/504 can come from a proxy after the origin
            // accepted the request, so those stay ambiguous below.
            throw new SmsProviderRejectedException(
                'Semaphore request rejected (HTTP 500): ' . ($errorDetail !== '' ? $errorDetail : 'no error detail returned'),
                'semaphore',
                500
            );
        }

        if ($httpCode >= 500 && $httpCode < 600) {
            $msg = $errorDetail !== '' ? $errorDetail : 'provider server error';
            throw new SemaphoreTimeoutException(
                'Semaphore returned HTTP ' . $httpCode . ' (provider server error): ' . $msg,
                $msg,
                $senderId,
                $numbers[0] ?? '',
                $result['retryAfterSeconds'] ?? null,
                true
            );
        }

        if ($httpCode >= 200 && $httpCode < 300 && !is_array($decoded)) {
            throw new SemaphoreTimeoutException(
                'Semaphore accepted the request but returned an unreadable response; provider outcome is unconfirmed.',
                'HTTP ' . $httpCode . ' response was not valid JSON',
                $senderId,
                $numbers[0] ?? '',
                null,
                true
            );
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            $msg = $errorDetail !== '' ? $errorDetail : 'Semaphore HTTP ' . $httpCode;
            throw new \Exception("Semaphore request rejected (HTTP {$httpCode}): " . $msg);
        }

        // Return standardized list
        $results = [];
        $isList  = array_keys($decoded) === range(0, count($decoded) - 1);
        if ($isList) {
            foreach ($decoded as $row) {
                if (is_array($row) && isset($row['message_id'])) {
                    $results[] = [
                        'message_id'            => (string)$row['message_id'],
                        'provider_reference_id' => (string)$row['message_id'],
                        'provider_message_id'   => (string)$row['message_id'],
                        'status'                => $this->normalizeStatus($row['status'] ?? 'queued'),
                        'recipient'             => $row['number'] ?? '',
                        'provider_response'     => $row,
                    ];
                }
            }
        } elseif (isset($decoded['message_id'])) {
            $results[] = [
                'message_id'            => (string)$decoded['message_id'],
                'provider_reference_id' => (string)$decoded['message_id'],
                'provider_message_id'   => (string)$decoded['message_id'],
                'status'                => $this->normalizeStatus($decoded['status'] ?? 'queued'),
                'recipient'             => $decoded['number'] ?? '',
                'provider_response'     => $decoded,
            ];
        }

        if (empty($results)) {
            throw new SemaphoreTimeoutException(
                'Semaphore accepted the request but returned no provider message ID; provider outcome is unconfirmed.',
                'HTTP ' . $httpCode . ' response missing message_id',
                $senderId,
                $numbers[0] ?? '',
                null,
                true
            );
        }

        return $results;
    }

    public function checkStatus(string $messageId, ?string $apiKey = null): array
    {
        $resolvedKey = $this->getApiKey($apiKey);
        $url = "https://api.semaphore.co/api/v4/messages/" . urlencode($messageId) . "?apikey=" . urlencode($resolvedKey);

        $result   = $this->curlWithRetry($url, 'GET', null, [], 8, 10, 3, 'message_status');
        $httpCode = $result['httpCode'];
        $response = $result['response'];

        if ($httpCode === 404) {
            return ['status' => 'not_found'];
        }

        if ($response === false || $httpCode < 200 || $httpCode >= 300) {
            return ['status' => 'error'];
        }

        $decoded   = json_decode($response, true);
        $statusStr = '';
        if (is_array($decoded)) {
            if (isset($decoded[0]['status'])) {
                $statusStr = $decoded[0]['status'];
            } elseif (isset($decoded['status'])) {
                $statusStr = $decoded['status'];
            }
        }

        if ($statusStr) {
            return ['status' => $this->normalizeStatus($statusStr)];
        }

        return ['status' => 'sending'];
    }

    /**
     * Check this Semaphore account's live credit balance.
     *
     * Design contract (v2 — 2026-08-12):
     *  - Uses monitoring-appropriate timeouts (5 s connect / 10 s total) rather
     *    than the aggressive 2 s / 4 s budget that was silently timing out on
     *    cold-start requests (p99 latency observed at ~4.2 s in logs).
     *  - Allows one retry (maxAttempts=2) before giving up, so a single TCP
     *    hiccup does not propagate as a false "inactive / 0 credits" result.
     *  - Distinguishes between a genuine API failure and a transient timeout
     *    by returning `timeout_failure: true` in the latter case.
     *    Callers (SemaphoreBalanceFetcher::fetchBalance) use this flag to
     *    decide whether to use the Redis / Firestore last-known-good fallback
     *    vs accepting the result as truth.
     *
     * @param string|null $apiKey  Override key (uses default if null).
     * @return array{
     *   status: 'active'|'inactive'|'error',
     *   credits: int,
     *   error?: string|null,
     *   timeout_failure?: bool
     * }
     */
    public function checkAccount(?string $apiKey = null): array
    {
        $resolvedKey = $this->getApiKey($apiKey);

        if ($resolvedKey === '') {
            return ['status' => 'inactive', 'credits' => 0, 'error' => 'Missing API key'];
        }

        $url = "https://api.semaphore.co/api/v4/account?apikey=" . urlencode($resolvedKey);

        // Monitoring-grade timeouts: 5 s connect / 10 s total / 2 attempts.
        // Rationale: p99 Semaphore API latency is ~4.2 s (connectivity_incidents
        // data). The previous 2 s / 4 s / 1-attempt budget meant cold-start
        // requests reliably timed out and were silently returned as 0 credits.
        $result   = $this->curlWithRetry($url, 'GET', null, [], 5, 10, 2, 'account_balance');
        $httpCode = $result['httpCode'];
        $response = $result['response'];

        // ── Rate-limited ─────────────────────────────────────────────────────
        if ($httpCode === 429) {
            return [
                'status'          => 'error',
                'credits'         => 0,
                'error'           => 'HTTP 429 Rate Limited',
                'timeout_failure' => false,
                'retry_after_seconds' => $result['retryAfterSeconds'] ?? null,
            ];
        }

        // ── Transport failure or non-2xx (timeout, DNS, 5xx, …) ─────────────
        // `timeout_failure: true` tells the caller this is a transient error,
        // NOT a confirmed "inactive" state — so it should prefer its fallback
        // value over showing 0 credits to the admin.
        if ($response === false || $httpCode < 200 || $httpCode >= 300) {
            $curlErr = $result['curlError'] ?? '';
            error_log('[SemaphoreProvider] checkAccount transport failure'
                . ' http=' . $httpCode
                . ' curl_err=' . $curlErr
                . ' key_hash=' . md5($resolvedKey));
            return [
                'status'          => 'inactive',
                'credits'         => 0,
                'error'           => $curlErr ?: ('HTTP ' . $httpCode),
                'timeout_failure' => true,
            ];
        }

        // ── Successful response ───────────────────────────────────────────────
        $decoded = json_decode($response, true);
        if (is_array($decoded) && isset($decoded['credit_balance'])) {
            return [
                'status'          => 'active',
                'credits'         => (int) $decoded['credit_balance'],
                'timeout_failure' => false,
            ];
        }

        // Unexpected payload shape — treat as inactive but NOT a timeout
        error_log('[SemaphoreProvider] checkAccount unexpected payload: ' . substr((string)$response, 0, 200));
        return [
            'status'          => 'inactive',
            'credits'         => 0,
            'error'           => 'Unexpected API response format',
            'timeout_failure' => false,
        ];
    }

    public function normalizeStatus(string $rawStatus): string
    {
        $l = strtolower(trim($rawStatus));
        if (in_array($l, ['queued', 'pending'])) {
            return 'queued';
        }
        if ($l === 'sending') {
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
