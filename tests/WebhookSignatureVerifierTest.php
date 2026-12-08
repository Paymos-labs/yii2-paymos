<?php

declare(strict_types=1);

namespace Paymos\Yii2\Tests;

use Paymos\Yii2\Exception\WebhookVerificationException;
use Paymos\Yii2\WebhookSignatureVerifier;
use PHPUnit\Framework\TestCase;

final class WebhookSignatureVerifierTest extends TestCase
{
    public function testDualSecretRotationAndMultipleV1Tokens(): void
    {
        $rawBody = '{"event_id":"evt_rot_1","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_rot_1"}}';
        $ts = 1700000000;

        $sigCurrent = hash_hmac('sha256', "{$ts}.{$rawBody}", 'whsec_current');
        $sigPrevious = hash_hmac('sha256', "{$ts}.{$rawBody}", 'whsec_previous');
        $sigWrong = str_repeat('a', 64);

        $verifier = new WebhookSignatureVerifier('whsec_current', 'whsec_previous', 300);

        // Signed with current secret
        $this->assertTrue($verifier->verify($rawBody, "t={$ts},v1={$sigCurrent}", $ts));
        // Signed with previous secret during merchant config rotation
        $this->assertTrue($verifier->verify($rawBody, "t={$ts},v1={$sigPrevious}", $ts));
        // Multiple v1= tokens (wrong + valid previous)
        $this->assertTrue($verifier->verify($rawBody, "t={$ts},v1={$sigWrong},v1={$sigPrevious}", $ts));
        // Uppercase hex accepted safely
        $this->assertTrue($verifier->verify($rawBody, "t={$ts},v1=" . strtoupper($sigCurrent), $ts));
        // Wrong secret rejected
        $this->assertFalse($verifier->verify($rawBody, "t={$ts},v1={$sigWrong}", $ts));
    }

    public function testReplayAndFutureClockSkewBounds(): void
    {
        $rawBody = '{"event_id":"evt_skew","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_1"}}';
        $ts = 1700000000;
        $header = WebhookSignatureVerifier::computeSignatureHeader($rawBody, $ts, 'whsec_secret');
        $verifier = new WebhookSignatureVerifier('whsec_secret', null, 300);

        // Exact boundaries (+300s and -300s) pass
        $this->assertTrue($verifier->verify($rawBody, $header, $ts + 300));
        $this->assertTrue($verifier->verify($rawBody, $header, $ts - 300));

        // 301s in the past (replay) fails with timestamp_skew
        try {
            $verifier->assertValid($rawBody, $header, $ts + 301);
            $this->fail('Expected timestamp skew rejection for past replay');
        } catch (WebhookVerificationException $e) {
            $this->assertSame(WebhookVerificationException::REASON_TIMESTAMP_SKEW, $e->getReasonCode());
        }

        // 301s in the future (future clock skew) fails with timestamp_skew
        try {
            $verifier->assertValid($rawBody, $header, $ts - 301);
            $this->fail('Expected timestamp skew rejection for future skew');
        } catch (WebhookVerificationException $e) {
            $this->assertSame(WebhookVerificationException::REASON_TIMESTAMP_SKEW, $e->getReasonCode());
        }
    }

    public function testRawBodyTamperingRejectedBeforeJsonDecode(): void
    {
        $original = '{"event_id":"evt_raw","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_1"}}';
        $reformatted = '{ "event_id": "evt_raw", "event_type": "invoice.paid", "version": 1, "occurred_at": 1700000000, "data": { "invoice_id": "inv_1" } }';
        $header = WebhookSignatureVerifier::computeSignatureHeader($original, 1700000000, 'whsec_secret');

        $verifier = new WebhookSignatureVerifier('whsec_secret', null, 300);
        $this->assertTrue($verifier->verify($original, $header, 1700000000));
        $this->assertFalse($verifier->verify($reformatted, $header, 1700000000));

        // Even broken JSON with wrong signature throws WebhookVerificationException BEFORE JsonException
        $this->expectException(WebhookVerificationException::class);
        $verifier->verifyAndDecode('{not-json', $header, 1700000000);
    }

    public function testMalformedHeadersAndEmptySecretFailClosed(): void
    {
        $threwEmpty = false;
        try {
            new WebhookSignatureVerifier('   ');
        } catch (\InvalidArgumentException) {
            $threwEmpty = true;
        }
        $this->assertTrue($threwEmpty);

        $verifier = new WebhookSignatureVerifier('whsec_secret', null, 300);
        $raw = '{}';
        $validSig = hash_hmac('sha256', "1700000000.{$raw}", 'whsec_secret');

        $malformed = [
            '',
            'garbage',
            "v1={$validSig}",
            't=1700000000',
            "t=-10,v1={$validSig}",
            "t=1700000000.5,v1={$validSig}",
            "t=abc,v1={$validSig}",
            "t=1700000000,t=1700000000,v1={$validSig}",
            "t=1700000000,v1=not-hex-64-chars",
            "t=1700000000,v1={$validSig}\r\nX-Inject: 1",
        ];

        foreach ($malformed as $hdr) {
            $this->assertFalse($verifier->verify($raw, $hdr, 1700000000), "Malformed header must fail closed: {$hdr}");
        }
    }

    public function testH4DebugInfoRedactsWebhookSecrets(): void
    {
        $verifier = new WebhookSignatureVerifier('whsec_primary_topsecret', 'whsec_previous_topsecret', 300);
        $printed = print_r($verifier, true);
        ob_start();
        var_dump($verifier);
        $dumped = (string) ob_get_clean();

        foreach ([$printed, $dumped] as $out) {
            $this->assertFalse(str_contains($out, 'whsec_'), 'Verifier debug dump must never leak whsec_');
            $this->assertStringContainsString('[REDACTED]', $out);
        }
    }
}
