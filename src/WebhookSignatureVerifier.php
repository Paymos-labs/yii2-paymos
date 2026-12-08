<?php

declare(strict_types=1);

namespace Paymos\Yii2;

use Paymos\Yii2\Dto\PaymentEvent;
use Paymos\Yii2\Exception\WebhookVerificationException;

/**
 * Canonical raw-body HMAC-SHA256 verifier for Paymos `X-Webhook-Signature` headers.
 *
 * Wire format:
 *   X-Webhook-Signature: t=<unix-seconds>,v1=<hex-hmac>[,v1=<hex-hmac-prev>]
 *   Signed message:      "{t}.{raw_body}"
 *   MAC:                 lowercase hex HMAC-SHA256
 *
 * Enforces:
 *   - Strict integer `t` (exactly one `t=` token, ASCII digits only)
 *   - Both past replay AND future clock-skew protection (`|now - t| <= toleranceSeconds`)
 *   - Multiple `v1=` tokens AND dual-secret rotation (`webhookSecret` + `previousWebhookSecret`)
 *   - Constant-time comparison via `hash_equals`
 *   - Raw-body verification strictly BEFORE `json_decode(..., JSON_THROW_ON_ERROR)`
 *   - Fail-closed behavior on empty secrets or malformed headers
 */
final class WebhookSignatureVerifier
{
    public const DEFAULT_TOLERANCE_SECONDS = 300;
    public const SIGNATURE_HEADER = 'X-Webhook-Signature';

    private string $webhookSecret;
    private ?string $previousWebhookSecret;
    private int $toleranceSeconds;

    public function __construct(
        #[\SensitiveParameter] string $webhookSecret,
        #[\SensitiveParameter] ?string $previousWebhookSecret = null,
        int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS
    ) {
        $primary = trim($webhookSecret);
        if ($primary === '' || preg_match('/[\x00-\x1F\x7F]/', $primary) === 1) {
            throw new \InvalidArgumentException('Paymos webhookSecret must be a non-empty string without control characters.');
        }

        $previous = null;
        if ($previousWebhookSecret !== null && trim($previousWebhookSecret) !== '') {
            $candidate = trim($previousWebhookSecret);
            if (preg_match('/[\x00-\x1F\x7F]/', $candidate) === 1) {
                throw new \InvalidArgumentException('Paymos previousWebhookSecret contains invalid control characters.');
            }
            $previous = $candidate;
        }

        if ($toleranceSeconds < 0) {
            throw new \InvalidArgumentException('Webhook toleranceSeconds must be a non-negative integer.');
        }

        $this->webhookSecret = $primary;
        $this->previousWebhookSecret = $previous;
        $this->toleranceSeconds = $toleranceSeconds;
    }

    /**
     * Return true when the raw body and X-Webhook-Signature header pass cryptographic
     * verification and replay/skew validation; false otherwise (never throws).
     */
    public function verify(string $rawBody, string $signatureHeader, ?int $now = null): bool
    {
        try {
            $this->assertValid($rawBody, $signatureHeader, $now);

            return true;
        } catch (WebhookVerificationException) {
            return false;
        }
    }

    /**
     * Assert cryptographic and timestamp validity on exact raw body bytes.
     *
     * @return int Verified Unix timestamp `t` extracted from the header.
     * @throws WebhookVerificationException
     */
    public function assertValid(string $rawBody, string $signatureHeader, ?int $now = null): int
    {
        $parsed = $this->parseHeader($signatureHeader);
        if ($parsed === null) {
            throw WebhookVerificationException::malformedHeader();
        }

        $timestamp = $parsed['timestamp'];
        $signatures = $parsed['signatures'];
        $currentTime = $now ?? time();

        if (abs($currentTime - $timestamp) > $this->toleranceSeconds) {
            throw WebhookVerificationException::timestampSkew();
        }

        $signedPayload = $timestamp . '.' . $rawBody;
        $expectedSecrets = [$this->webhookSecret];
        if ($this->previousWebhookSecret !== null) {
            $expectedSecrets[] = $this->previousWebhookSecret;
        }

        $expectedDigests = [];
        foreach ($expectedSecrets as $secret) {
            $expectedDigests[] = hash_hmac('sha256', $signedPayload, $secret);
        }

        foreach ($signatures as $candidate) {
            if (preg_match('/\A[0-9a-fA-F]{64}\z/', $candidate) !== 1) {
                continue;
            }
            $normalizedCandidate = strtolower($candidate);
            foreach ($expectedDigests as $expected) {
                if (hash_equals($expected, $normalizedCandidate)) {
                    return $timestamp;
                }
            }
        }

        throw WebhookVerificationException::signatureMismatch();
    }

    /**
     * Verify exact raw body bytes FIRST, then decode JSON with `JSON_THROW_ON_ERROR`
     * and validate the Paymos webhook envelope structure.
     *
     * @throws WebhookVerificationException
     * @throws \JsonException
     * @throws \RuntimeException When decoded JSON does not match Paymos envelope schema.
     */
    public function verifyAndDecode(string $rawBody, string $signatureHeader, ?int $now = null): PaymentEvent
    {
        $signatureTimestamp = $this->assertValid($rawBody, $signatureHeader, $now);

        $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new \RuntimeException('Webhook payload must be a JSON object.');
        }

        self::assertEnvelope($decoded);

        /** @var array<string, mixed> $data */
        $data = $decoded['data'];

        return new PaymentEvent(
            eventId: trim($decoded['event_id']),
            eventType: trim($decoded['event_type']),
            version: $decoded['version'],
            occurredAt: $decoded['occurred_at'],
            data: $data,
            payload: $decoded,
            signatureTimestamp: $signatureTimestamp
        );
    }

    /**
     * Redact webhook signing secrets from var_dump / print_r / exception traces.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'webhookSecret' => '[REDACTED]',
            'previousWebhookSecret' => $this->previousWebhookSecret !== null ? '[REDACTED]' : null,
            'toleranceSeconds' => $this->toleranceSeconds,
        ];
    }

    /**
     * Compute a canonical `X-Webhook-Signature` header (`t=<unix>,v1=<hex>`) for the given raw body.
     */
    public static function computeSignatureHeader(
        string $rawBody,
        int $timestamp,
        #[\SensitiveParameter] string $secret
    ): string {
        if ($timestamp < 0) {
            throw new \InvalidArgumentException('Timestamp must be non-negative.');
        }
        if (trim($secret) === '') {
            throw new \InvalidArgumentException('Secret must be non-empty.');
        }

        $digest = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);

        return "t={$timestamp},v1={$digest}";
    }

    /**
     * @return array{timestamp: int, signatures: list<string>}|null
     */
    private function parseHeader(string $header): ?array
    {
        if ($header === '' || preg_match('/[\x00-\x1F\x7F]/', $header) === 1) {
            return null;
        }

        $timestamp = null;
        $timestampCount = 0;
        $signatures = [];

        foreach (explode(',', $header) as $rawPart) {
            $part = trim($rawPart);
            if ($part === '' || !str_contains($part, '=')) {
                return null;
            }

            [$key, $value] = explode('=', $part, 2);
            $key = trim($key);
            $value = trim($value);

            if ($key === 't') {
                if ($value === '' || preg_match('/\A[0-9]+\z/', $value) !== 1) {
                    return null;
                }
                $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                if ($parsed === false) {
                    return null;
                }
                $timestamp = $parsed;
                $timestampCount++;
                continue;
            }

            if ($key === 'v1') {
                if ($value === '') {
                    return null;
                }
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $timestampCount !== 1 || $signatures === []) {
            return null;
        }

        return [
            'timestamp' => $timestamp,
            'signatures' => $signatures,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function assertEnvelope(array $payload): void
    {
        if (!isset($payload['event_id']) || !is_string($payload['event_id']) || trim($payload['event_id']) === '') {
            throw new \RuntimeException('Webhook event_id must be a non-empty string.');
        }
        if (!isset($payload['event_type']) || !is_string($payload['event_type']) || trim($payload['event_type']) === '') {
            throw new \RuntimeException('Webhook event_type must be a non-empty string.');
        }
        if (!isset($payload['version']) || !is_int($payload['version']) || $payload['version'] < 1) {
            throw new \RuntimeException('Webhook version must be a positive integer.');
        }
        if (!isset($payload['occurred_at']) || !is_int($payload['occurred_at']) || $payload['occurred_at'] < 0) {
            throw new \RuntimeException('Webhook occurred_at must be a non-negative Unix timestamp.');
        }
        if (
            !isset($payload['data'])
            || !is_array($payload['data'])
            || ($payload['data'] !== [] && array_is_list($payload['data']))
        ) {
            throw new \RuntimeException('Webhook data must be a JSON object.');
        }
    }
}
