<?php
declare(strict_types=1);

namespace wise\webhook\server\signer;

use wise\webhook\server\contract\SignerInterface;
use wise\webhook\support\StandardSignature;

/**
 * Standard Webhooks 签名器（默认）
 *
 * 生成三个标准头：Webhook-Id / Webhook-Timestamp / Webhook-Signature。
 * 支持同时用多个密钥签名，签名值以空格分隔，用于零停机密钥轮换。
 */
class StandardSigner implements SignerInterface
{
    /** @var string[] */
    private array $secrets;

    public function __construct(
        private string $webhookId = '',
        private int $timestamp = 0,
        array $secrets = []
    ) {
        $this->webhookId = $webhookId !== ''
            ? $webhookId
            : 'msg_' . bin2hex(random_bytes(13));
        $this->timestamp = $timestamp > 0 ? $timestamp : time();
        $this->secrets   = $secrets;
    }

    public function calculateSignature(string $payload, string $secret): string
    {
        return StandardSignature::sign($secret, $this->webhookId, $this->timestamp, $payload);
    }

    public function signatureHeaderName(): string
    {
        return StandardSignature::HEADER_SIGNATURE;
    }

    /**
     * 生成本次投递需要的全部标准头
     *
     * @param string[] $secrets 为空时使用构造时传入的密钥列表
     * @return array<string, string>
     */
    public function headersFor(string $payload, array $secrets = []): array
    {
        $secrets = $secrets !== [] ? $secrets : $this->secrets;

        return [
            StandardSignature::HEADER_ID        => $this->webhookId,
            StandardSignature::HEADER_TIMESTAMP => (string) $this->timestamp,
            StandardSignature::HEADER_SIGNATURE => StandardSignature::headerValue(
                $this->webhookId,
                $this->timestamp,
                $payload,
                $secrets
            ),
        ];
    }

    public function webhookId(): string
    {
        return $this->webhookId;
    }

    public function timestamp(): int
    {
        return $this->timestamp;
    }
}
