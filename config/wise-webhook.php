<?php
declare(strict_types=1);

return [
    // ========== Server 侧：发送 Webhook ==========
    'server' => [
        // 默认发送模式：sync（同步）| queue（队列）
        'dispatch' => [
            'default_mode' => 'sync',
        ],

        // 默认签名器（Standard Webhooks 对称签名，默认协议）
        'signer' => \wise\webhook\server\signer\StandardSigner::class,

        // 全局签名密钥（异步 / 队列模式从这里重读，因为 secret 不进队列序列化）
        // 推荐 whsec_<base64(24~64 随机字节)>；留空 = 不签名。
        'secret' => env('WEBHOOK_SIGNING_SECRET', ''),

        // 轮换中的旧密钥（仍用于验签，发送时会一并签名以实现零停机轮换）
        'previous_secrets' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('WEBHOOK_SIGNING_SECRETS_PREVIOUS', ''))
        ))),

        // 默认队列名称
        'queue' => 'webhooks',

        // 默认重试配置（max_attempts 为最大尝试次数，含首次发送）
        'retry' => [
            'max_attempts'     => 3,
            'backoff_method'   => 'linear',   // linear | exponential | fixed | custom
            'backoff_base_ms'  => 1000,        // 基础延迟（毫秒）
            'backoff_max_ms'   => 60000,       // 最大延迟（仅 exponential）
            'jitter_ratio'     => 0.2,         // 退避抖动比例（0~0.5）
        ],

        // 默认 HTTP 配置
        'http' => [
            'timeout'          => 15,
            'connect_timeout'  => 5,
            'method'           => 'POST',
            'verify_ssl'       => true,
        ],

        // 默认请求头（自动添加）
        'headers' => [
            'Content-Type' => 'application/json; charset=utf-8',
            'User-Agent'   => 'WiseAdmin-Webhook/1.0',
        ],

        // Standard Webhooks 固定使用 Webhook-Signature 头，签名器不接受自定义头名；
        // 仅当显式选择自定义 SignerInterface 实现时才可能需要此键。

        // 全局闭包回调（可被单次调用的 onSending/onSent/onFailed 覆盖）
        'callbacks' => [
            'on_sending' => null,  // ?callable fn(string $url, array $payload): void
            'on_sent'    => null,  // ?callable fn(string $url, string $response, int $durationMs): void
            'on_failed'  => null,  // ?callable fn(string $url, string $error, int $attempt): void
        ],
    ],

    // ========== Client 侧：接收 Webhook ==========
    'client' => [
        // 多端点配置
        'endpoints' => [
            // 示例（默认 Standard Webhooks）：
            // 'orders' => [
            //     'signing_secret'  => env('WEBHOOK_SIGNING_SECRET'),
            //     'signing_secrets' => [],  // 轮换期间同时信任的旧密钥
            //     'processor_class' => \App\webhook\HandleOrderWebhook::class,
            // ],
        ],

        // 默认值
        'defaults' => [
            'signature_validator'   => \wise\webhook\client\validator\StandardSignatureValidator::class,
            'processor_class'       => \wise\webhook\client\handler\LogOnlyProcessor::class,
            'signature_header'      => 'Webhook-Signature',
            'store_webhook_calls'   => true,
            'queue'                 => 'webhooks',
            'jitter_ratio'          => 0.2,      // 处理失败重试的退避抖动比例（0~0.5）
            'tolerance_seconds'     => 300,  // 时间戳容差（防重放攻击）
        ],
    ],

    // ================================================================
    // 目标 host 级断路器（Circuit Breaker，per-host 独立熔断）
    // ================================================================
    'circuit' => [
        'failure_threshold' => 5,
        'timeout'           => 120,
        'key_prefix'        => 'wise_webhook:cb',
        // 熔断状态所用缓存驱动；null = 框架默认驱动（cache.default）。
        // 多机部署建议显式设为 'redis'；单机默认 file 即可，避免因缺少 Redis 连接
        // 让熔断器自身成为故障点。
        'store'             => null,
    ],
];
