<?php
declare(strict_types=1);

namespace wise\webhook\server\event;

/**
 * Webhook 发送前事件
 *
 * 在 HTTP 请求发出前触发，可用于日志记录或修改 payload / headers；
 * 监听器对事件对象上 payload / headers 的修改会用于本次发送与签名计算。
 */
class WebhookSending
{
    /** @var string 目标 URL */
    public string $url;

    /** @var array 请求体 */
    public array $payload;

    /** @var array 请求头 */
    public array $headers;

    /** @var array 元数据 */
    public array $meta;

    /** @var int 当前重试次数 */
    public int $attempt;

    /** @var string 稳定 Webhook ID */
    public string $webhookId;

    /**
     * @param string $url       目标 URL
     * @param array  $payload   请求体
     * @param array  $headers   请求头
     * @param array  $meta      元数据
     * @param int    $attempt   重试次数
     * @param string $webhookId 稳定 Webhook ID
     */
    public function __construct(
        string $url,
        array $payload,
        array $headers = [],
        array $meta = [],
        int $attempt = 0,
        string $webhookId = ''
    ) {
        $this->url     = $url;
        $this->payload = $payload;
        $this->headers = $headers;
        $this->meta    = $meta;
        $this->attempt = $attempt;
        $this->webhookId = $webhookId;
    }
}
