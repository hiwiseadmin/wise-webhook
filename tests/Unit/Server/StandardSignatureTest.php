<?php
declare(strict_types=1);

namespace wise\webhook\tests\Unit\Server;

use wise\webhook\server\signer\StandardSigner;
use wise\webhook\support\StandardSignature;
use wise\webhook\tests\TestCase;

class StandardSignatureTest extends TestCase
{
    private const SECRET = 'whsec_YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFh';
    private const ID     = 'msg_2KWPBgLlAfxdpx2AI54pPJ85f4W';
    private const TS     = 1674087231;
    private const BODY   = '{"type":"contact.created","data":{"id":"1f81eb52"}}';
    private const VECTOR = 'v1,JXcl1k2ZEdpavzXYT3B6/pN1hRjFMumM7kugsRxIAsk=';

    public function testKnownAnswerVector(): void
    {
        $signer = new StandardSigner(self::ID, self::TS, [self::SECRET]);

        $this->assertSame(self::VECTOR, $signer->calculateSignature(self::BODY, self::SECRET));
        $this->assertSame(self::ID, $signer->webhookId());
        $this->assertSame(self::TS, $signer->timestamp());
    }

    public function testHeadersForUsesStandardHeaders(): void
    {
        $signer  = new StandardSigner(self::ID, self::TS, [self::SECRET]);
        $headers = $signer->headersFor(self::BODY);

        $this->assertSame(self::ID, $headers[StandardSignature::HEADER_ID]);
        $this->assertSame((string) self::TS, $headers[StandardSignature::HEADER_TIMESTAMP]);
        $this->assertSame(self::VECTOR, $headers[StandardSignature::HEADER_SIGNATURE]);
        $this->assertSame(StandardSignature::HEADER_SIGNATURE, $signer->signatureHeaderName());
    }

    public function testRotationSignsWithAllSecrets(): void
    {
        $old = self::SECRET;
        $new = 'whsec_' . base64_encode(str_repeat('b', 32));
        $signer = new StandardSigner(self::ID, self::TS, [$new, $old]);
        $header = $signer->headersFor(self::BODY)[StandardSignature::HEADER_SIGNATURE];
        $parts  = explode(' ', $header);

        $this->assertCount(2, $parts);
        $this->assertContains(StandardSignature::sign($new, self::ID, self::TS, self::BODY), $parts);
        $this->assertContains(StandardSignature::sign($old, self::ID, self::TS, self::BODY), $parts);
    }

    public function testInvalidWhsecSecretIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        StandardSignature::sign('whsec_not-base64!', self::ID, self::TS, self::BODY);
    }
}
