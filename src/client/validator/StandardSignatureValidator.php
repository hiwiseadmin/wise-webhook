<?php
declare(strict_types=1);

namespace wise\webhook\client\validator;

use think\Request;
use wise\webhook\client\contract\SignatureValidatorInterface;
use wise\webhook\support\StandardSignature;

/**
 * Standard Webhooks 验签器（默认）
 *
 * 校验 Webhook-Id / Webhook-Timestamp / Webhook-Signature：
 * - ID 必须为 1~64 字符且不含 `.`；
 * - 时间戳必须在 tolerance_seconds 容差内；
 * - 签名头为空格分隔的 `v1,<base64>` 列表，支持密钥轮换；
 * - 任一签名与任一可信密钥匹配即通过，使用 hash_equals 防时序攻击。
 */
class StandardSignatureValidator implements SignatureValidatorInterface
{
    public function isValid(Request $request, array $config): bool
    {
        $webhookId = $this->header($request, StandardSignature::HEADER_ID);
        $timestamp = $this->header($request, StandardSignature::HEADER_TIMESTAMP);
        $signature = $this->header($request, StandardSignature::HEADER_SIGNATURE);

        if ($webhookId === '' || strlen($webhookId) > 64 || str_contains($webhookId, '.')) {
            return false;
        }
        if ($timestamp === '' || !ctype_digit($timestamp)) {
            return false;
        }
        if ($signature === '') {
            return false;
        }

        $ts        = (int) $timestamp;
        $tolerance = (int) ($config['tolerance_seconds'] ?? 300);
        if (abs(time() - $ts) > $tolerance) {
            return false;
        }

        $secrets = StandardSignature::collectSecrets(
            $config['signing_secret'] ?? '',
            $config['signing_secrets'] ?? []
        );
        if ($secrets === []) {
            return false;
        }

        $expected = [];
        $body     = $this->rawBody($request);
        $content  = $webhookId . '.' . $timestamp . '.' . $body;
        foreach ($secrets as $secret) {
            try {
                $expected[] = hash_hmac('sha256', $content, StandardSignature::normalizeSecret($secret), true);
            } catch (\InvalidArgumentException) {
            }
        }
        if ($expected === []) {
            return false;
        }

        foreach (preg_split('/\s+/', trim($signature)) ?: [] as $part) {
            if (!str_starts_with($part, StandardSignature::SCHEME . ',')) {
                continue;
            }
            $decoded = base64_decode(substr($part, 3), true);
            if ($decoded === false) {
                continue;
            }
            foreach ($expected as $mac) {
                if (hash_equals($mac, $decoded)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 获取请求头（大小写不敏感）
     */
    private function header(Request $request, string $name): string
    {
        $headers = $request->header();
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) === strtolower($name)) {
                $value = is_array($value) ? reset($value) : $value;
                return (string) $value;
            }
        }

        return '';
    }

    /**
     * 取原始请求体：Swoole 常驻下 php://input 不可复用，只认 Request::getContent()
     */
    private function rawBody(Request $request): string
    {
        return (string) $request->getContent();
    }
}
