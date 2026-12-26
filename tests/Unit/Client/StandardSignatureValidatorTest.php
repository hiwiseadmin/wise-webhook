<?php
declare(strict_types=1);

namespace wise\webhook\tests\Unit\Client;

use wise\webhook\client\validator\StandardSignatureValidator;
use wise\webhook\support\StandardSignature;
use wise\webhook\tests\TestCase;

class StandardSignatureValidatorTest extends TestCase
{
    private const SECRET = 'whsec_YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFh';

    public function testAcceptsValidSignature(): void
    {
        $body = '{"event":"order.paid"}';
        $id   = 'msg_phase2_valid';
        $ts   = time();
        $request = $this->makeSignedRequest($id, $ts, $body, StandardSignature::sign(self::SECRET, $id, $ts, $body));

        $this->assertTrue($this->validator()->isValid($request, ['signing_secret' => self::SECRET]));
    }

    public function testAcceptsOldSecretDuringRotation(): void
    {
        $body = '{"event":"order.paid"}';
        $id   = 'msg_phase2_rotation';
        $ts   = time();
        $request = $this->makeSignedRequest($id, $ts, $body, StandardSignature::sign(self::oldSecret(), $id, $ts, $body));

        $this->assertTrue($this->validator()->isValid($request, [
            'signing_secret'  => self::SECRET,
            'signing_secrets' => [self::oldSecret()],
        ]));
    }

    public function testAcceptsMultipleV1WhenAnyMatches(): void
    {
        $body = '{"event":"order.paid"}';
        $id   = 'msg_phase2_multiple';
        $ts   = time();
        $valid = StandardSignature::sign(self::SECRET, $id, $ts, $body);
        $header = 'v1,ZmFrZQ== ' . $valid;
        $request = $this->makeSignedRequest($id, $ts, $body, $header);

        $this->assertTrue($this->validator()->isValid($request, ['signing_secret' => self::SECRET]));
    }

    public function testRejectsTamperedBody(): void
    {
        $body = '{"event":"order.paid"}';
        $id   = 'msg_phase2_tamper';
        $ts   = time();
        $request = $this->makeSignedRequest($id, $ts, $body, StandardSignature::sign(self::SECRET, $id, $ts, $body), $body . ' ');

        $this->assertFalse($this->validator()->isValid($request, ['signing_secret' => self::SECRET]));
    }

    public function testRejectsExpiredTimestamp(): void
    {
        $body = '{"event":"order.paid"}';
        $id   = 'msg_phase2_expired';
        $ts   = time() - 3600;
        $request = $this->makeSignedRequest($id, $ts, $body, StandardSignature::sign(self::SECRET, $id, $ts, $body));

        $this->assertFalse($this->validator()->isValid($request, ['signing_secret' => self::SECRET]));
    }

    public function testRejectsMissingHeadersAndUnknownScheme(): void
    {
        $body = '{"event":"order.paid"}';
        $id   = 'msg_phase2_scheme';
        $ts   = time();
        $request = $this->makeSignedRequest($id, $ts, $body, 'v2a,ZmFrZQ==');

        $this->assertFalse($this->validator()->isValid($request, ['signing_secret' => self::SECRET]));

        $empty = $this->makeRequest('https://example.com/webhook', 'POST', [], [], $body);
        $this->assertFalse($this->validator()->isValid($empty, ['signing_secret' => self::SECRET]));
    }

    private function validator(): StandardSignatureValidator
    {
        return new StandardSignatureValidator();
    }

    private static function oldSecret(): string
    {
        return 'whsec_' . base64_encode(str_repeat('b', 32));
    }

    private function makeSignedRequest(
        string $id,
        int $timestamp,
        string $body,
        string $signature,
        ?string $rawBody = null
    ): \think\Request {
        return $this->makeRequest(
            'https://example.com/webhook',
            'POST',
            [],
            [
                StandardSignature::HEADER_ID        => $id,
                StandardSignature::HEADER_TIMESTAMP => (string) $timestamp,
                StandardSignature::HEADER_SIGNATURE => $signature,
            ],
            $rawBody ?? $body
        );
    }
}
