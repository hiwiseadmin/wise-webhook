<?php
declare(strict_types=1);

namespace wise\webhook\server;

use think\facade\Cache;
use think\facade\Event;
use think\queue\Job;
use wise\support\backoff\BackoffStrategy;
use wise\support\circuit\CircuitBreaker;
use wise\webhook\server\contract\SignerInterface;
use wise\webhook\server\event\WebhookFailed;
use wise\webhook\server\event\WebhookSending;
use wise\webhook\server\event\WebhookSent;
use wise\webhook\server\exception\ServiceUnavailableException;
use wise\webhook\server\exception\WebhookSendException;
use wise\webhook\server\model\WebhookSendModel;
use wise\webhook\server\signer\DefaultSigner;
use wise\webhook\server\signer\StandardSigner;
use wise\webhook\support\StandardSignature;

/**
 * Webhook 发送队列任务
 *
 * 支持两种执行模式：
 * - 同步：调用 send() 方法，可执行闭包回调
 * - 异步：通过 think-queue 调用 fire() 方法，仅触发事件
 *
 * 功能：
 * - curl 发送 HTTP 请求
 * - 签名计算（通过 SignerInterface）
 * - 重试与可配置退避策略
 * - 数据库记录
 * - 事件触发
 */
class CallWebhookJob
{
    /** @var array 任务数据 */
    private array $data;

    /** @var WebhookSendModel|null 数据库记录 */
    private ?WebhookSendModel $model = null;

    /** @var int 已发送次数（含本次），队列模式下由 data['_attempt'] 追踪 */
    private int $attemptCount = 0;

    /** @var string|null 最近一次计算的签名值（用于落库） */
    private ?string $signature = null;

    /**
     * @param array $data WebhookCall::toArray() 的输出（队列模式下可不传）
     */
    public function __construct(array $data = [])
    {
        $this->data = $data;
        $this->attemptCount = $data['_attempt'] ?? 0;
    }

    /**
     * 队列执行入口（think-queue 约定）
     *
     * @param Job   $job  队列任务对象
     * @param array $data 任务数据
     */
    public function fire(Job $job, array $data): void
    {
        $this->data = $data;
        $this->attemptCount = $data['_attempt'] ?? 0;
        $this->attemptCount++;
        $this->signature = null;

        $requestSent = false;
        try {
            $this->triggerSendingEvent();
            $result = $this->sendRequest();
            $requestSent = true;

            $this->persistSuccess($result);

            $this->fireSentEvent($result);

            $job->delete();

        } catch (ServiceUnavailableException $e) {
            $wrapped = new WebhookSendException(
                $e->getMessage(), $e->getHttpCode(), $this->data['url'] ?? '', $this->data['method'] ?? 'POST', $this->attemptCount, $e
            );
            $this->persistFailure($wrapped);
            $this->handleRetry($job, $data, $wrapped);
        } catch (WebhookSendException $e) {
            $this->persistFailure($e);
            $this->handleRetry($job, $data, $e);
        } catch (\Throwable $e) {
            $wrapped = new WebhookSendException(
                $e->getMessage(),
                0,
                $this->data['url'] ?? '',
                $this->data['method'] ?? 'POST',
                $this->attemptCount,
                $e
            );
            $this->persistFailure($wrapped);
            if ($requestSent) {
                $this->fireFailedEvent($wrapped, false);
                $job->delete();
                return;
            }
            $this->handleRetry($job, $data, $wrapped);
        }
    }

    /**
     * 同步发送入口
     *
     * @return array{success: bool, response: string, code: int, duration_ms: int}
     *
     * @throws WebhookSendException
     * @throws ServiceUnavailableException
     */
    public function send(): array
    {
        $this->attemptCount++;
        $this->signature = null;

        try {
            if ($this->data['has_callbacks'] ?? false) {
                $callback = $this->data['_on_sending'] ?? null;
                if (is_callable($callback)) {
                    call_user_func($callback, $this->data['url'], $this->data['payload']);
                }
            }

            $this->triggerSendingEvent();

            $result = $this->sendRequest();
            $this->persistSuccess($result);
            $this->fireSentEvent($result);

            if ($this->data['has_callbacks'] ?? false) {
                $callback = $this->data['_on_sent'] ?? null;
                if (is_callable($callback)) {
                    call_user_func(
                        $callback,
                        $this->data['url'],
                        $result['response'],
                        $result['duration_ms']
                    );
                }
            }

            return $result;

        } catch (WebhookSendException $e) {
            $this->handleSyncFailure($e);
            throw $e;
        } catch (ServiceUnavailableException $e) {
            $wrapped = new WebhookSendException(
                $e->getMessage(),
                $e->getHttpCode(),
                $this->data['url'] ?? '',
                $this->data['method'] ?? 'POST',
                $this->attemptCount,
                $e
            );
            $this->handleSyncFailure($wrapped);
            throw $e;
        } catch (\Throwable $e) {
            $wrapped = new WebhookSendException(
                $e->getMessage(),
                0,
                $this->data['url'] ?? '',
                $this->data['method'] ?? 'POST',
                $this->attemptCount,
                $e
            );
            $this->handleSyncFailure($wrapped);
            throw $e;
        }
    }

    /**
     * 同步发送失败后的统一处理（落库、回调、失败事件）
     */
    private function handleSyncFailure(WebhookSendException $e): void
    {
        $this->persistFailure($e);

        if ($this->data['has_callbacks'] ?? false) {
            $callback = $this->data['_on_failed'] ?? null;
            if (is_callable($callback)) {
                call_user_func(
                    $callback,
                    $this->data['url'],
                    $e->getMessage(),
                    $this->attemptCount
                );
            }
        }

        $this->fireFailedEvent($e, false);
    }

    /**
     * 触发发送前事件，并将监听器对 payload / headers / meta 的修改写回本次发送数据
     */
    private function triggerSendingEvent(): void
    {
        $this->data['_timestamp'] = time();
        $event = new WebhookSending(
            $this->data['url'] ?? '',
            $this->data['payload'] ?? [],
            $this->data['headers'] ?? [],
            $this->data['meta'] ?? [],
            $this->attemptCount,
            $this->webhookId()
        );
        Event::trigger($event);
        $this->data['payload'] = $event->payload;
        $this->data['headers'] = $event->headers;
        $this->data['meta']    = $event->meta;
    }

    /**
     * 获取稳定 Webhook ID（旧队列载荷可能没有，返回空串）
     */
    private function webhookId(): string
    {
        return (string) ($this->data['_webhook_id'] ?? '');
    }

    /**
     * 发送 HTTP 请求（核心）
     *
     * @return array{success: bool, response: string, code: int, duration_ms: int}
     *
     * @throws WebhookSendException
     */
    private function sendRequest(): array
    {
        $this->signature = null;
        $url     = $this->data['url'] ?? '';
        $method  = $this->data['method'] ?? 'POST';
        $payload = $this->data['payload'] ?? [];
        $headers = $this->data['headers'] ?? [];
        $timeout = $this->data['timeout'] ?? 15;
        $connectTimeout = $this->data['connect_timeout'] ?? 5;
        $verifySsl = $this->data['verify_ssl'] ?? true;

        if (empty($url)) {
            throw new WebhookSendException('Webhook URL 未设置', 0, $url, $method, $this->attemptCount);
        }

        $parsed = parse_url($url);
        $host = $this->normalizeHost((string) ($parsed['host'] ?? ''));
        if ($host === '') {
            throw new WebhookSendException('Webhook URL 缺少主机名', 0, $url, $method, $this->attemptCount);
        }
        $resolveEntries = $this->assertOutboundUrlAllowed($url);

        $breaker = $this->getHostBreaker($host);
        if (!$breaker->isAvailable()) {
            throw new ServiceUnavailableException(host: $host);
        }

        $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $signer = $this->makeSigner();
        if ($signer instanceof StandardSigner) {
            $secrets = StandardSignature::collectSecrets(
                $this->data['secret'] ?? '',
                $this->secretsFromConfig()
            );
            $standardHeaders = $signer->headersFor($jsonBody, $secrets);
            foreach ($standardHeaders as $name => $value) {
                $headers[$name] = $value;
            }
            $this->signature = $standardHeaders[StandardSignature::HEADER_SIGNATURE] ?? '';
        } else {
            $secret = $this->data['secret'] ?? $this->secretFromConfig();
            if ($secret !== null && $secret !== '') {
                $signature = $signer->calculateSignature($jsonBody, $secret);
                $headerName = $signer->signatureHeaderName();
                if ($headerName !== '' && $signature !== '') {
                    $headers[$headerName] = $signature;
                    $this->signature = $signature;
                }
            }
        }

        $hasContentType = false;
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) === 'content-type') {
                $hasContentType = true;
                break;
            }
        }
        if (!$hasContentType) {
            $headers['Content-Type'] = 'application/json; charset=utf-8';
        }

        $curlHeaders = [];
        foreach ($headers as $key => $value) {
            $curlHeaders[] = "{$key}: {$value}";
        }

        $ch = curl_init();

        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_HTTPHEADER     => $curlHeaders,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
            CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
        ]);

        if (!empty($resolveEntries)) {
            curl_setopt($ch, CURLOPT_RESOLVE, $resolveEntries);
        }

        $method = strtoupper($method);

        switch ($method) {
            case 'POST':
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
                break;
            case 'PUT':
            case 'PATCH':
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
                break;
            case 'GET':
                if (!empty($payload)) {
                    $separator = (strpos($url, '?') === false) ? '?' : '&';
                    $url .= $separator . http_build_query($payload);
                    curl_setopt($ch, CURLOPT_URL, $url);
                }
                break;
            default:
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
                if ($jsonBody !== '[]') {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
                }
                break;
        }

        $startTime    = microtime(true);
        $currentUrl   = $url;
        $redirects    = 0;
        $response     = false;
        $httpCode     = 0;
        $error        = '';

        do {
            $response = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error    = curl_error($ch);

            if ($response === false || !empty($error)) {
                break;
            }

            if (!in_array($httpCode, [301, 302, 303, 307, 308], true)) {
                break;
            }

            $location = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            if ($location === '' || ++$redirects > 5) {
                break;
            }
            if (!preg_match('#^https?://#i', $location)) {
                $location = $this->resolveRelativeUrl($currentUrl, $location);
            }
            $resolveEntries = $this->assertOutboundUrlAllowed($location);
            $currentUrl     = $location;
            curl_setopt($ch, CURLOPT_URL, $location);
            if (!empty($resolveEntries)) {
                curl_setopt($ch, CURLOPT_RESOLVE, $resolveEntries);
            }
        } while (true);

        $durationMs = (int) ((microtime(true) - $startTime) * 1000);
        curl_close($ch);

        if ($response === false || !empty($error)) {
            $breaker->reportFailure();
            throw new WebhookSendException(
                "curl 请求失败: {$error}",
                0,
                $url,
                $method,
                $this->attemptCount
            );
        }

        $responseStr = is_string($response) ? $response : '';

        $success = $httpCode >= 200 && $httpCode < 300;

        if (!$success) {
            if ($httpCode >= 500) {
                $breaker->reportFailure();
            }
            throw new WebhookSendException(
                "HTTP {$httpCode}: {$responseStr}",
                $httpCode,
                $url,
                $method,
                $this->attemptCount
            );
        }

        $breaker->reportSuccess();
        return [
            'success'     => true,
            'response'    => $responseStr,
            'code'        => $httpCode,
            'duration_ms' => $durationMs,
        ];
    }

    /**
     * 校验出站 URL 是否允许（SSRF 防护）
     *
     * 规则：
     *   1. 协议仅允许 http/https
     *   2. 解析主机所有 IP（含 A 记录、AAAA 记录与 IPv4/IPv6 字面量），任一命中内网/保留地址即拒绝
     *   3. 无法解析的主机直接拒绝（fail-closed），避免校验与 curl 连接之间的 DNS 重绑定窗口
     *   4. 返回用于 CURLOPT_RESOLVE 的 "host:port:ip" 固定条目，防止 DNS 重绑定
     *
     * @param string $url 待发送 URL
     * @return string[] CURLOPT_RESOLVE 条目（IP 字面量无需固定条目，返回空数组）
     * @throws WebhookSendException URL 不合法、无法解析或命中内网地址时
     */
    private function assertOutboundUrlAllowed(string $url): array
    {
        $parsed = parse_url($url);
        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new WebhookSendException('仅允许 http/https 协议的 Webhook: ' . $url, 0, $url);
        }
        $host = $this->normalizeHost((string) ($parsed['host'] ?? ''));
        if ($host === '') {
            throw new WebhookSendException('Webhook URL 缺少主机名: ' . $url, 0, $url);
        }

        $isLiteral = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $ips = $this->resolveHostIps($host);
        if ($ips === []) {
            throw new WebhookSendException('无法解析 Webhook 目标主机: ' . $host, 0, $url);
        }
        foreach ($ips as $ip) {
            if ($this->isBlockedIp($ip)) {
                throw new WebhookSendException('不允许向内部地址发送 Webhook: ' . $host, 0, $url);
            }
        }

        if ($isLiteral) {
            return [];
        }

        $port = (int) ($parsed['port'] ?? ($scheme === 'https' ? 443 : 80));
        $entries = [];
        foreach ($ips as $ip) {
            $resolveIp = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
            $entries[] = "{$host}:{$port}:{$resolveIp}";
        }
        return $entries;
    }

    /**
     * 规范化主机名：去掉 IPv6 方括号并统一小写
     */
    private function normalizeHost(string $host): string
    {
        $host = trim($host);
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }
        return strtolower($host);
    }

    /**
     * 解析主机名的全部 IP（IPv4 A + IPv6 AAAA + IP 字面量）
     *
     * @return string[]
     */
    private function resolveHostIps(string $host): array
    {
        $host = $this->normalizeHost($host);
        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        $resolved = @gethostbynamel($host);
        if (is_array($resolved)) {
            foreach ($resolved as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    $ips[] = $ip;
                }
            }
        }

        $records = @dns_get_record($host, DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $rec) {
                if (!empty($rec['ipv6']) && filter_var($rec['ipv6'], FILTER_VALIDATE_IP)) {
                    $ips[] = $rec['ipv6'];
                }
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * 判断 IP 是否为内网 / 保留地址（SSRF 防护），兼容 IPv4/IPv6
     */
    private function isBlockedIp(string $ip): bool
    {
        $blockedCidrs = [
            '127.0.0.0/8',
            '10.0.0.0/8',
            '172.16.0.0/12',
            '192.168.0.0/16',
            '169.254.0.0/16',
            '0.0.0.0/8',
            '100.64.0.0/10',
            '192.0.0.0/24',
            '192.0.2.0/24',
            '198.18.0.0/15',
            '198.51.100.0/24',
            '203.0.113.0/24',
            '224.0.0.0/4',
            '240.0.0.0/4',
            '255.255.255.255/32',
            '::1/128',
            '::/128',
            'fc00::/7',
            'fe80::/10',
            'ff00::/8',
            '::ffff:0:0/96',
        ];

        foreach ($blockedCidrs as $cidr) {
            if ($this->ipInCidr($ip, $cidr)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 判断 IP 是否在 CIDR 网段内（IPv4 / IPv6 通用）
     *
     * @param string $ip   IP 地址
     * @param string $cidr CIDR 表示法，如 192.168.0.0/16 或 ::1/128
     */
    private function ipInCidr(string $ip, string $cidr): bool
    {
        if (strpos($cidr, '/') === false) {
            return false;
        }
        [$subnet, $bits] = explode('/', $cidr);
        $bits = (int) $bits;

        $packedIp  = @inet_pton($ip);
        $packedNet = @inet_pton($subnet);
        if ($packedIp === false || $packedNet === false) {
            return false;
        }
        if (strlen($packedIp) !== strlen($packedNet)) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);
        $remain    = $bits % 8;
        if ($fullBytes > 0 && substr($packedIp, 0, $fullBytes) !== substr($packedNet, 0, $fullBytes)) {
            return false;
        }
        if ($remain > 0) {
            $mask = (0xFF << (8 - $remain)) & 0xFF;
            if ((ord($packedIp[$fullBytes]) & $mask) !== (ord($packedNet[$fullBytes]) & $mask)) {
                return false;
            }
        }
        return true;
    }

    /**
     * 将相对地址按当前 URL 解析为绝对地址
     */
    private function resolveRelativeUrl(string $base, string $relative): string
    {
        $parts = parse_url($base);
        if ($parts === false || empty($parts['host'])) {
            return $relative;
        }
        $scheme = $parts['scheme'] ?? 'http';
        $host   = $parts['host'];
        $port   = isset($parts['port']) ? ':' . $parts['port'] : '';
        $dir    = preg_replace('#/[^/]*$#', '/', $parts['path'] ?? '') ?: '/';

        if ($relative === '') {
            return $relative;
        }
        if ($relative[0] === '/') {
            return $scheme . '://' . $host . $port . $relative;
        }
        if ($relative[0] === '?') {
            return $scheme . '://' . $host . $port . ($parts['path'] ?? '/') . $relative;
        }

        $segments = [];
        foreach (explode('/', $dir . $relative) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($segments);
            } else {
                $segments[] = $seg;
            }
        }
        return $scheme . '://' . $host . $port . '/' . implode('/', $segments);
    }

    /**
     * 创建签名器实例
     *
     * @return SignerInterface
     */
    private function makeSigner(): SignerInterface
    {
        $signerClass = $this->data['signer_class'] ?? StandardSigner::class;
        if ($signerClass === StandardSigner::class) {
            return new StandardSigner(
                $this->webhookId(),
                (int) ($this->data['_timestamp'] ?? time()),
                $this->secretsFromConfig()
            );
        }
        if ($signerClass === DefaultSigner::class) {
            $headerName = (string) config('wise-webhook.server.signature_header', 'X-Signature');
            if ($headerName === '') {
                $headerName = 'X-Signature';
            }
            return new DefaultSigner($headerName);
        }
        return new $signerClass();
    }

    /**
     * 持久化发送成功记录
     *
     * @param array $result
     */
    private function persistSuccess(array $result): void
    {
        try {
            $model = $this->getOrCreateModel();
            $model->markSuccess($result['code'], $result['response'], $result['duration_ms']);
        } catch (\Throwable $e) {
            error_log(sprintf('Webhook persistSuccess failed: %s', $e->getMessage()));
        }
    }

    /**
     * 持久化发送失败记录
     *
     * @param WebhookSendException $e
     */
    private function persistFailure(WebhookSendException $e): void
    {
        try {
            $model = $this->getOrCreateModel();
            $model->markFailed($e->getMessage(), $this->attemptCount);
        } catch (\Throwable $ignore) {
            error_log(sprintf('Webhook persistFailure failed: %s', $ignore->getMessage()));
        }
    }

    /**
     * 获取或创建数据库记录
     *
     * @return WebhookSendModel
     */
    private function getOrCreateModel(): WebhookSendModel
    {
        if ($this->model !== null) {
            return $this->model;
        }

        $modelId = $this->data['_model_id'] ?? null;
        if ($modelId !== null) {
            $model = WebhookSendModel::find($modelId);
            if ($model instanceof WebhookSendModel) {
                $this->model = $model;
                return $this->model;
            }
            $exists = WebhookSendModel::where('url', $this->data['url'] ?? '')
                ->where('status', 'sending')
                ->order('id', 'desc')
                ->find();
            if ($exists instanceof WebhookSendModel) {
                $this->data['_model_id'] = $exists->id;
                $this->model = $exists;
                return $this->model;
            }
        }

        $model = new WebhookSendModel();
        $model->save([
            'url'          => $this->data['url'] ?? '',
            'method'       => $this->data['method'] ?? 'POST',
            'payload'      => $this->data['payload'] ?? [],
            'webhook_id'   => $this->webhookId() !== '' ? $this->webhookId() : null,
            'headers'      => $this->data['headers'] ?? [],
            'signature'    => $this->signature,
            'status'       => 'sending',
            'attempt'      => $this->attemptCount,
            'max_attempts' => $this->data['max_retries'] ?? 3,
            'meta'         => $this->data['meta'] ?? [],
        ]);

        $this->data['_model_id'] = $model->id;

        $this->model = $model;
        return $this->model;
    }

    /**
     * 处理队列任务的重试
     *
     * @param Job                  $job  队列任务
     * @param array                $data 任务数据
     * @param WebhookSendException $e    异常
     */
    private function handleRetry(Job $job, array $data, WebhookSendException $e): void
    {
        $maxRetries  = $data['max_retries'] ?? 3;
        $willRetry   = $this->attemptCount < $maxRetries;

        $this->fireFailedEvent($e, $willRetry);

        if (!$willRetry) {
            $job->delete();
            return;
        }

        $backoffData = $data['backoff'] ?? ['method' => 'linear', 'base_delay_ms' => 1000];
        $delayMs = $this->calculateBackoffDelay($backoffData, $this->attemptCount);

        $delaySeconds = max(1, (int) ceil($delayMs / 1000));

        $retryData = $this->data;
        if (!isset($retryData['_model_id']) && $this->model !== null) {
            $retryData['_model_id'] = $this->model->id;
        }
        $retryData['_attempt'] = $this->attemptCount;

        $queue = app()->make('queue');
        $queueName = $retryData['queue_name'] ?? null;

        if ($queueName !== null) {
            $queue->later($delaySeconds, self::class, $retryData, $queueName);
        } else {
            $queue->later($delaySeconds, self::class, $retryData);
        }

        $job->delete();
    }

    /**
     * 计算退避延迟
     *
     * @param array $backoffData 退避配置
     * @param int   $attempt     当前重试次数
     * @return int 延迟毫秒数
     */
    private function calculateBackoffDelay(array $backoffData, int $attempt): int
    {
        $strategy = BackoffStrategy::fromArray($backoffData);
        $base     = $strategy->delayForAttempt($attempt);
        if ($base <= 0) {
            return 0;
        }

        $ratio = max(0.0, min(0.5, (float) ($backoffData['jitter_ratio'] ?? 0.2)));
        if ($ratio <= 0.0) {
            return $base;
        }

        $min   = (int) floor($base * (1 - $ratio));
        $max   = (int) ceil($base * (1 + $ratio));
        $delay = $this->randomInt($min, $max);
        $cap   = $backoffData['max_delay_ms'] ?? null;

        return $cap !== null ? min($delay, (int) $cap) : $delay;
    }

    /**
     * 可覆写的随机源，便于测试确定性断言
     */
    protected function randomInt(int $min, int $max): int
    {
        return random_int($min, $max);
    }

    /**
     * 触发发送成功事件
     *
     * @param array $result
     */
    private function fireSentEvent(array $result): void
    {
        Event::trigger(new WebhookSent(
            $this->data['url'] ?? '',
            $this->data['payload'] ?? [],
            $result['response'],
            $result['code'],
            $result['duration_ms'],
            $this->data['meta'] ?? [],
            $this->attemptCount,
            $this->webhookId()
        ));
    }

    /**
     * 触发发送失败事件
     *
     * @param WebhookSendException $e        异常
     * @param bool                  $willRetry 是否还会重试
     */
    private function fireFailedEvent(WebhookSendException $e, bool $willRetry): void
    {
        Event::trigger(new WebhookFailed(
            $this->data['url'] ?? '',
            $this->data['payload'] ?? [],
            $e->getMessage(),
            $e->getResponseCode(),
            $this->attemptCount,
            $this->data['max_retries'] ?? 3,
            $willRetry,
            $this->data['meta'] ?? [],
            $this->webhookId()
        ));
    }

    /**
     * 按目标 host 创建/获取断路器实例（key_prefix=wise_webhook:cb）
     */
    private function getHostBreaker(string $host): CircuitBreaker
    {
        $cfg = config('wise-webhook.circuit', []);

        return new CircuitBreaker(
            $host,
            Cache::store($cfg['store'] ?? null),
            [
                'failure_threshold' => $cfg['failure_threshold'] ?? 5,
                'timeout'           => $cfg['timeout'] ?? 120,
                'key_prefix'        => $cfg['key_prefix'] ?? 'wise_webhook:cb',
            ]
        );
    }

    /**
     * 从 config 重读签名密钥（异步投递时 secret 不进队列序列化）。
     *
     * 优先本包 wise-webhook.server.secret；其次兼容 wise-agent 的
     * closure.webhook.secret（仅当本包未配置时作为后备）。
     */
    private function secretFromConfig(): ?string
    {
        foreach (['wise-webhook.server.secret', 'wise-agent.closure.webhook.secret'] as $key) {
            try {
                $secret = config($key, '');
                if (is_string($secret) && $secret !== '') {
                    return $secret;
                }
            } catch (\Throwable) {
            }
        }

        return null;
    }

    /**
     * 从 config 收集全部签名密钥（当前 + 轮换中的旧密钥）
     *
     * 密钥不进队列载荷，每次尝试从配置重读；wise-agent 仅作为本包未配置时的后备。
     *
     * @return string[]
     */
    private function secretsFromConfig(): array
    {
        $values = [];
        foreach (['wise-webhook.server.secret', 'wise-webhook.server.previous_secrets', 'wise-agent.closure.webhook.secret'] as $key) {
            try {
                $values[] = config($key, '');
            } catch (\Throwable) {
            }
        }

        return StandardSignature::collectSecrets(...$values);
    }
}
