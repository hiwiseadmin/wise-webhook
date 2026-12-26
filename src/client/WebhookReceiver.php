<?php
declare(strict_types=1);

namespace wise\webhook\client;

use think\facade\Event;
use think\facade\Queue;
use think\Request;
use wise\webhook\client\contract\SignatureValidatorInterface;
use wise\webhook\client\event\WebhookReceived;
use wise\webhook\client\event\WebhookRejected;
use wise\webhook\client\exception\InvalidSignatureException;
use wise\webhook\client\model\WebhookReceiveModel;

/**
 * Webhook 接收编排器
 *
 * 编排从"接收请求"到"推送队列处理"的完整流程：
 * 1. 解析端点名
 * 2. 二次签名验证（双保险）
 * 3. 存储 WebhookReceiveModel
 * 4. 触发 WebhookReceived 事件
 * 5. 推送 ProcessWebhookJob 到队列
 * 6. 返回结果
 */
class WebhookReceiver
{
    /**
     * 接收并处理一个 Webhook 请求
     *
     * @param  Request      $request
     * @param  string|null  $endpointName 端点名
     * @return array{success: bool, id: int|null, message: string}
     */
    public function receive(Request $request, ?string $endpointName = null): array
    {
        $endpointName = $endpointName ?? $request->param('_webhook_endpoint') ?? $this->guessEndpointName($request);

        if ($endpointName === null || $endpointName === '') {
            return ['success' => false, 'id' => null, 'message' => '无法确定端点名'];
        }

        $config = $this->getEndpointConfig($endpointName);

        if ($config === null) {
            Event::trigger(new WebhookRejected($endpointName, $request, '端点未配置'));
            return ['success' => false, 'id' => null, 'message' => "端点 '{$endpointName}' 未配置"];
        }

        if (!$this->validateSignature($request, $config)) {
            Event::trigger(new WebhookRejected($endpointName, $request, '签名验证失败'));

            if ($config['store_webhook_calls'] ?? true) {
                $this->storeRejected($request, $endpointName, '签名验证失败', $config);
            }

            return ['success' => false, 'id' => null, 'message' => '签名验证失败'];
        }

        $storeCalls = $config['store_webhook_calls'] ?? true;
        $signature  = $this->extractSignature($request, $config);
        $webhookId  = $this->extractWebhookId($request);
        $dedupKey   = $webhookId !== ''
            ? hash('sha256', 'msg_id:' . $webhookId)
            : ($signature !== '' ? hash('sha256', $signature) : null);

        if ($storeCalls && $dedupKey !== null) {
            $duplicate = WebhookReceiveModel::where('endpoint_name', $endpointName)
                ->where('dedup_key', $dedupKey)
                ->order('id', 'desc')
                ->find();
            if (!$duplicate instanceof WebhookReceiveModel) {
                $duplicate = WebhookReceiveModel::where('endpoint_name', $endpointName)
                    ->where('signature', $signature)
                    ->order('id', 'desc')
                    ->find();
            }

            if ($duplicate instanceof WebhookReceiveModel) {
                return [
                    'success' => true,
                    'id'      => (int) $duplicate->id,
                    'message' => 'Duplicated webhook ignored',
                ];
            }
        }

        $model = null;
        if ($storeCalls) {
            try {
                $model = $this->store($request, $endpointName, $config, $signature, $dedupKey, $webhookId);
            } catch (\Throwable $e) {
                if ($this->isDuplicateKeyException($e) && $dedupKey !== null) {
                    $existing = WebhookReceiveModel::where('endpoint_name', $endpointName)
                        ->where('dedup_key', $dedupKey)
                        ->order('id', 'desc')
                        ->find();
                    return [
                        'success' => true,
                        'id'      => $existing instanceof WebhookReceiveModel ? (int) $existing->id : null,
                        'message' => 'Duplicated webhook ignored',
                    ];
                }
                throw $e;
            }
        }

        if ($model !== null) {
            Event::trigger(new WebhookReceived($model, $request, $endpointName));
        }

        $this->dispatchJob($endpointName, $model, $request, $config, $signature, $webhookId);

        return [
            'success' => true,
            'id'      => $model ? $model->id : null,
            'message' => 'Webhook received and queued',
        ];
    }

    /**
     * 仅验证签名，不存储不处理
     *
     * @param  Request $request
     * @param  string  $endpointName
     * @return bool
     */
    public function validateOnly(Request $request, string $endpointName): bool
    {
        $config = $this->getEndpointConfig($endpointName);

        if ($config === null) {
            return false;
        }

        return $this->validateSignature($request, $config);
    }

    /**
     * 二次验证签名
     *
     * @param  Request $request
     * @param  array   $config
     * @return bool
     */
    private function validateSignature(Request $request, array $config): bool
    {
        $validator = $this->makeValidator($config);
        return $validator->isValid($request, $config);
    }

    /**
     * 存储 Webhook 记录
     *
     * @param  Request     $request
     * @param  string      $endpointName
     * @param  array       $config
     * @param  string      $signature
     * @param  string|null $dedupKey
     * @param  string      $webhookId
     * @return WebhookReceiveModel
     */
    private function store(
        Request $request,
        string $endpointName,
        array $config,
        string $signature,
        ?string $dedupKey,
        string $webhookId
    ): WebhookReceiveModel {
        $model = new WebhookReceiveModel();
        $model->save([
            'endpoint_name' => $endpointName,
            'payload'       => $this->payloadOf($request),
            'raw_payload'   => $this->rawPayloadOf($request),
            'webhook_id'    => $webhookId !== '' ? $webhookId : null,
            'headers'       => $this->extractHeaders($request),
            'signature'     => $signature !== '' ? $signature : null,
            'dedup_key'     => $dedupKey,
            'source_ip'     => $request->ip(),
            'status'        => 'pending',
            'attempt'       => 0,
            'max_attempts'  => 3,
            'meta'          => [
                'user_agent' => $request->header('User-Agent', ''),
                'content_type' => $request->header('Content-Type', ''),
            ],
        ]);

        return $model;
    }

    /**
     * 存储被拒记录
     *
     * @param  Request $request
     * @param  string  $endpointName
     * @param  string  $reason
     * @param  array   $config
     */
    private function storeRejected(Request $request, string $endpointName, string $reason, array $config): void
    {
        $signature = $this->extractSignature($request, $config);
        $webhookId = $this->extractWebhookId($request);
        $model = new WebhookReceiveModel();
        $model->save([
            'endpoint_name' => $endpointName,
            'payload'       => $this->payloadOf($request),
            'raw_payload'   => $this->rawPayloadOf($request),
            'webhook_id'    => $webhookId !== '' ? $webhookId : null,
            'headers'       => $this->extractHeaders($request),
            'signature'     => $signature !== '' ? $signature : null,
            'dedup_key'     => null,
            'source_ip'     => $request->ip(),
            'status'        => 'rejected',
            'error_message' => $reason,
            'attempt'       => 0,
            'max_attempts'  => 0,
            'meta'          => [
                'user_agent'   => $request->header('User-Agent', ''),
                'content_type' => $request->header('Content-Type', ''),
            ],
        ]);
    }

    /**
     * 推送处理任务到队列
     *
     * 开启落库时按模型 ID 处理；关闭落库时仍以 inline 载荷推入队列执行 Processor，
     * 保证 Webhook 事件不会因关闭落库而静默丢失。
     *
     * @param  string                    $endpointName
     * @param  WebhookReceiveModel|null  $model
     * @param  Request                   $request
     * @param  array                     $config
     * @param  string                    $signature
     * @param  string                    $webhookId
     * @return int|null
     */
    private function dispatchJob(
        string $endpointName,
        ?WebhookReceiveModel $model,
        Request $request,
        array $config,
        string $signature,
        string $webhookId
    ): ?int {
        $queueName = $config['queue'] ?? 'webhooks';

        $data = [
            'webhook_call_id'  => $model ? $model->id : null,
            'endpoint_name'    => $endpointName,
            'processor_class'  => $config['processor_class']
                ?? \wise\webhook\client\handler\LogOnlyProcessor::class,
            'max_attempts'     => 3,
            '_attempt'         => 0,
            'queue_name'       => $queueName,
        ];

        if ($model === null) {
            $data['inline'] = [
                'payload'     => $this->payloadOf($request),
                'raw_payload' => $this->rawPayloadOf($request),
                'webhook_id'  => $webhookId,
                'headers'     => $this->extractHeaders($request),
                'signature'   => $signature,
                'source_ip'   => $request->ip(),
                'meta'        => [
                    'user_agent'   => $request->header('User-Agent', ''),
                    'content_type' => $request->header('Content-Type', ''),
                ],
            ];
        }

        Queue::push(ProcessWebhookJob::class, $data, $queueName);

        return $model ? $model->id : null;
    }

    /**
     * 从请求中提取 Headers
     *
     * @param  Request $request
     * @return array
     */
    private function extractHeaders(Request $request): array
    {
        $headers = $request->header();
        $exclude = ['cookie', 'set-cookie', 'authorization'];
        $result = [];
        foreach ($headers as $key => $value) {
            if (!in_array(strtolower($key), $exclude, true)) {
                $result[$key] = $value;
            }
        }
        return $result;
    }

    /**
     * 从请求头中提取稳定 Webhook ID（缺失/非法时返回空串，退化为签名去重）
     */
    private function extractWebhookId(Request $request): string
    {
        $value = $request->header('Webhook-Id');
        $value = is_array($value) ? (string) reset($value) : (string) $value;
        $value = trim($value);
        if ($value === '' || strlen($value) > 64 || str_contains($value, '.')) {
            return '';
        }

        return $value;
    }

    /**
     * 从请求头中提取签名
     *
     * @param  Request    $request
     * @param  array|null $config  端点合并后的配置（用于读取端点覆盖的 signature_header）
     * @return string
     */
    private function extractSignature(Request $request, ?array $config = null): string
    {
        $signatureHeader = $config['signature_header']
            ?? config('wise-webhook.client.defaults.signature_header', 'X-Signature');
        $value = $request->header($signatureHeader);
        return is_array($value) ? (string) reset($value) : (string) $value;
    }

    /**
     * 提取请求体（优先原始 body，其次解析后的 post/get）
     *
     * JSON 请求体会解码为数组落库；非 JSON body 解析不到结构化字段时回退 post/get。
     *
     * @param  Request $request
     * @return array
     */
    private function payloadOf(Request $request): array
    {
        $raw = (string) $request->getContent();
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return $request->post() ?: ($request->get() ?: []);
    }

    /**
     * 获取原始请求体（用于完整保存非 JSON/XML/text 等事件体）
     */
    private function rawPayloadOf(Request $request): ?string
    {
        $raw = (string) $request->getContent();
        return $raw === '' ? null : $raw;
    }

    /**
     * 猜测端点名
     *
     * @param  Request $request
     * @return string|null
     */
    private function guessEndpointName(Request $request): ?string
    {
        $route = $request->route();
        $endpoint = $route['endpoint'] ?? $route['endpointName'] ?? null;
        if ($endpoint !== null) {
            return $endpoint;
        }

        return $request->param('_endpoint');
    }

    /**
     * 获取端点配置（合并默认值）
     *
     * @param  string $endpointName
     * @return array|null
     */
    private function getEndpointConfig(string $endpointName): ?array
    {
        $endpoints = config('wise-webhook.client.endpoints', []);
        $config    = $endpoints[$endpointName] ?? null;

        if ($config === null) {
            return null;
        }

        $defaults = config('wise-webhook.client.defaults', []);

        return array_merge($defaults, $config);
    }

    /**
     * 判断异常是否为数据库唯一键冲突（如并发提交相同签名）
     */
    private function isDuplicateKeyException(\Throwable $e): bool
    {
        if ($e instanceof \PDOException && (string) $e->getCode() === '23000') {
            return true;
        }

        return stripos($e->getMessage(), 'Duplicate entry') !== false;
    }

    /**
     * 创建签名验证器实例
     *
     * @param  array $config
     * @return SignatureValidatorInterface
     */
    private function makeValidator(array $config): SignatureValidatorInterface
    {
        $validatorClass = $config['signature_validator']
            ?? \wise\webhook\client\validator\DefaultSignatureValidator::class;

        return new $validatorClass();
    }
}
