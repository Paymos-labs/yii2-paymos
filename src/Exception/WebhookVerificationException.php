<?php

declare(strict_types=1);

namespace Paymos\Yii2\Exception;

/**
 * Thrown when X-Webhook-Signature verification fails (missing/malformed header,
 * replay/future timestamp skew, or HMAC-SHA256 signature mismatch).
 */
final class WebhookVerificationException extends PaymosExtensionException
{
    public const REASON_MISSING_SECRET = 'missing_webhook_secret';
    public const REASON_MALFORMED_HEADER = 'malformed_signature_header';
    public const REASON_TIMESTAMP_SKEW = 'timestamp_skew';
    public const REASON_SIGNATURE_MISMATCH = 'signature_mismatch';

    private string $reasonCode;

    public function __construct(string $reasonCode, string $message, int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
        $this->reasonCode = $reasonCode;
    }

    public function getReasonCode(): string
    {
        return $this->reasonCode;
    }

    public static function missingSecret(): self
    {
        return new self(self::REASON_MISSING_SECRET, 'Paymos webhook secret is not configured.');
    }

    public static function malformedHeader(string $detail = 'Webhook signature header is missing or malformed.'): self
    {
        return new self(self::REASON_MALFORMED_HEADER, $detail);
    }

    public static function timestampSkew(string $detail = 'Webhook timestamp is outside the allowed tolerance window.'): self
    {
        return new self(self::REASON_TIMESTAMP_SKEW, $detail);
    }

    public static function signatureMismatch(string $detail = 'Webhook HMAC-SHA256 signature does not match payload.'): self
    {
        return new self(self::REASON_SIGNATURE_MISMATCH, $detail);
    }
}
