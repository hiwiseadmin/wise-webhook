<?php
declare(strict_types=1);

namespace wise\webhook\support;

/**
 * Standard Webhooks 对称签名工具
 *
 * 规范：https://github.com/standard-webhooks/standard-webhooks
 * 签名内容：webhook_id.timestamp.raw_body
 * 签名值：base64(HMAC-SHA256(key=secret, msg=签名内容))
 */
final class StandardSignature
{
    public const HEADER_ID        = 'Webhook-Id';
    public const HEADER_TIMESTAMP = 'Webhook-Timestamp';
    public const HEADER_SIGNATURE = 'Webhook-Signature';

    public const SCHEME = 'v1';

    /**
     * 规范化密钥：whsec_<base64> 解码为原始字节；普通字符串按原始字节使用
     *
     * @throws \InvalidArgumentException whsec_ 格式非法或长度不符合规范（24~64 字节）时拒绝
     */
    public static function normalizeSecret(string $secret): string
    {
        $secret = trim($secret);
        if (!str_starts_with($secret, 'whsec_')) {
            return $secret;
        }

        $decoded = base64_decode(substr($secret, 6), true);
        if ($decoded === false || strlen($decoded) < 24 || strlen($decoded) > 64) {
            throw new \InvalidArgumentException('Invalid whsec_ signing secret');
        }

        return $decoded;
    }

    /**
     * 从字符串/数组（可嵌套）中收集非空密钥并去重
     *
     * @param  mixed $values
     * @return string[]
     */
    public static function collectSecrets(...$values): array
    {
        $secrets = [];
        $walk = function ($value) use (&$walk, &$secrets): void {
            if (is_array($value)) {
                foreach ($value as $item) {
                    $walk($item);
                }
                return;
            }
            if (!is_string($value)) {
                return;
            }
            $value = trim($value);
            if ($value !== '' && !in_array($value, $secrets, true)) {
                $secrets[] = $value;
            }
        };

        foreach ($values as $value) {
            $walk($value);
        }

        return $secrets;
    }

    /**
     * 生成单个 `v1,<base64>` 签名值
     */
    public static function sign(string $secret, string $webhookId, int $timestamp, string $body): string
    {
        if ($webhookId === '' || strlen($webhookId) > 64 || str_contains($webhookId, '.')) {
            throw new \InvalidArgumentException('Invalid webhook id');
        }

        $signedContent = $webhookId . '.' . $timestamp . '.' . $body;
        return self::SCHEME . ',' . base64_encode(hash_hmac(
            'sha256',
            $signedContent,
            self::normalizeSecret($secret),
            true
        ));
    }

    /**
     * 生成 Webhook-Signature 头（空格分隔的多个 v1 签名，支持密钥轮换）
     *
     * @param string[] $secrets
     */
    public static function headerValue(string $webhookId, int $timestamp, string $body, array $secrets): string
    {
        $signatures = [];
        foreach ($secrets as $secret) {
            try {
                $signatures[] = self::sign($secret, $webhookId, $timestamp, $body);
            } catch (\InvalidArgumentException) {
            }
        }

        return implode(' ', $signatures);
    }
}
