<?php

interface SmsProviderInterface
{
    /**
     * Sends a single SMS message.
     *
     * @param string $number Target phone number
     * @param string $message Message body
     * @param string $senderId Registered sender name/ID
     * @param string|null $apiKey Custom provider API key
     * @return array Response payload from provider
     */
    public function sendSingle(string $number, string $message, string $senderId, ?string $apiKey = null): array;

    /**
     * Sends the same SMS message to multiple recipients in bulk.
     *
     * @param array $numbers Array of target phone numbers
     * @param string $message Message body
     * @param string $senderId Registered sender name/ID
     * @param string|null $apiKey Custom provider API key
     * @return array Normalized list of results containing 'message_id', 'status', and 'recipient'
     */
    public function sendBulk(array $numbers, string $message, string $senderId, ?string $apiKey = null): array;

    /**
     * Retrieves status of a single message ID from provider API.
     *
     * @param string $messageId Provider's message ID/reference ID
     * @param string|null $apiKey Custom provider API key
     * @return array Parsed status response containing 'status'
     */
    public function checkStatus(string $messageId, ?string $apiKey = null): array;

    /**
     * Queries provider account status and balance.
     *
     * @param string|null $apiKey Custom provider API key
     * @return array Account data containing status and credits/balance
     */
    public function checkAccount(?string $apiKey = null): array;

    /**
     * Maps raw provider status string to one of: queued|sending|sent|failed.
     *
     * @param string $rawStatus Raw status string from provider
     * @return string Normalized status
     */
    public function normalizeStatus(string $rawStatus): string;
}

/**
 * Base exception for provider timeouts and throttling. The reachability flag
 * tells upstream callers whether replaying a send could duplicate an SMS.
 */
class SmsProviderTimeoutException extends \RuntimeException
{
    public string $provider;
    public string $curlError;
    public string $senderId;
    public string $recipient;
    public ?int $retryAfterSeconds;
    public bool $requestMayHaveReachedProvider;

    public function __construct(
        string $message,
        string $provider   = 'unknown',
        string $curlError  = '',
        string $senderId   = '',
        string $recipient  = '',
        ?int $retryAfterSeconds = null,
        bool $requestMayHaveReachedProvider = false
    ) {
        parent::__construct($message);
        $this->provider   = $provider;
        $this->curlError  = $curlError;
        $this->senderId   = $senderId;
        $this->recipient  = $recipient;
        $this->retryAfterSeconds = $retryAfterSeconds;
        $this->requestMayHaveReachedProvider = $requestMayHaveReachedProvider;
    }
}

/**
 * The provider answered the send request with an error and issued no message
 * ID, so nothing was sent. Unlike a timeout this is not ambiguous: callers
 * mark the message Failed and refund the charge.
 */
class SmsProviderRejectedException extends \RuntimeException
{
    public string $provider;
    public int $providerHttpStatus;

    public function __construct(string $message, string $provider, int $providerHttpStatus)
    {
        parent::__construct($message);
        $this->provider = $provider;
        $this->providerHttpStatus = $providerHttpStatus;
    }
}

class SemaphoreTimeoutException extends SmsProviderTimeoutException
{
    public function __construct(
        string $message,
        string $curlError  = '',
        string $senderId   = '',
        string $recipient  = '',
        ?int $retryAfterSeconds = null,
        bool $requestMayHaveReachedProvider = false
    ) {
        parent::__construct($message, 'semaphore', $curlError, $senderId, $recipient, $retryAfterSeconds, $requestMayHaveReachedProvider);
    }
}

class SemaphoreRateLimitException extends SmsProviderTimeoutException
{
    public function __construct(
        string $message,
        string $curlError = '',
        string $senderId = '',
        string $recipient = '',
        ?int $retryAfterSeconds = null
    ) {
        parent::__construct($message, 'semaphore', $curlError, $senderId, $recipient, $retryAfterSeconds);
    }
}

class UniSmsTimeoutException extends SmsProviderTimeoutException
{
    public function __construct(
        string $message,
        string $curlError  = '',
        string $senderId   = '',
        string $recipient  = '',
        bool $requestMayHaveReachedProvider = false
    ) {
        parent::__construct($message, 'unisms', $curlError, $senderId, $recipient, null, $requestMayHaveReachedProvider);
    }
}

