<?php
declare(strict_types=1);

namespace wise\webhook\client;

use think\facade\Event;
use think\queue\Job;
use wise\webhook\client\contract\WebhookProcessorInterface;
use wise\webhook\client\event\WebhookProcessed;
use wise\webhook\client\model\WebhookReceiveModel;
use wise\support\backoff\BackoffStrategy;

/**
 * Webhook 处理队列任务
 *
 * 从队列加载 Webhook 记录，委托给用户定义的 Processor 执行业务逻辑。
 * 支持失败重试和退避策略。
 *
 * 注意：由于无法在队列中还原整个 Request 对象，
 * 此处传递请求的关键信息（headers/payload 已在模型中存储）。
 */
class ProcessWebhookJob
{
    /**
     * 队列执行入口（think-queue 约定）
     *
     * @param  Job   $job  队列任务对象
     * @param  array $data 任务数据
     */
    public function fire(Job $job, array $data): void
    {
        $webhookCallId  = $data['webhook_call_id'] ?? null;
        $endpointName   = $data['endpoint_name'] ?? 'unknown';
        $processorClass = $data['processor_class'] ?? \wise\webhook\client\handler\LogOnlyProcessor::class;
        $maxAttempts    = $data['max_attempts'] ?? 3;
        $attempt        = ($data['_attempt'] ?? 0) + 1;

        try {
            $model = $this->loadModel($webhookCallId);
            $persisted = $model !== null;

            if ($model === null && isset($data['inline']) && is_array($data['inline'])) {
                $model = $this->makeTransientModel($endpointName, $data['inline']);
            }

            if ($model === null) {
                $job->delete();
                return;
            }

            if ($persisted) {
                $model->markProcessing();
            }

            $processor = new $processorClass();

            $request = $this->createRequest($model);
            $processor->handle($model, $request);
            $result = null;

            if ($persisted) {
                $model->markProcessed();
            }

            Event::trigger(new WebhookProcessed($model, $endpointName, $result));

            $job->delete();

        } catch (\Throwable $e) {
            $this->handleFailure($job, $data, $webhookCallId, $endpointName, $attempt, $maxAttempts, $e);
        }
    }

    /**
     * 加载 Webhook 接收记录
     *
     * @param  int|null $id
     * @return WebhookReceiveModel|null
     */
    private function loadModel(?int $id): ?WebhookReceiveModel
    {
        if ($id === null) {
            return null;
        }

        $model = WebhookReceiveModel::find($id);

        return $model instanceof WebhookReceiveModel ? $model : null;
    }

    /**
     * 构造不落库的临时接收模型（store_webhook_calls=false 时使用）
     *
     * @param  string $endpointName
     * @param  array  $inline
     * @return WebhookReceiveModel
     */
    private function makeTransientModel(string $endpointName, array $inline): WebhookReceiveModel
    {
        $model = new WebhookReceiveModel();
        $model->data([
            'endpoint_name' => $endpointName,
            'payload'       => $inline['payload'] ?? [],
            'raw_payload'   => $inline['raw_payload'] ?? null,
            'webhook_id'    => $inline['webhook_id'] ?? null,
            'headers'       => $inline['headers'] ?? [],
            'signature'     => $inline['signature'] ?? '',
            'source_ip'     => $inline['source_ip'] ?? '',
            'status'        => 'processing',
            'meta'          => $inline['meta'] ?? [],
        ]);

        return $model;
    }

    /**
     * 从模型重建 Request
     *
     * @param  WebhookReceiveModel $model
     * @return \think\Request
     */
    private function createRequest(WebhookReceiveModel $model): \think\Request
    {
        $request = new \think\Request();

        $request->withHeader((array) ($model->headers ?? []));
        $request->withPost((array) ($model->payload ?? []));
        $rawPayload = (string) ($model->raw_payload ?? '');
        $request->withInput($rawPayload !== '' ? $rawPayload : (string) json_encode($model->payload ?? [], JSON_UNESCAPED_UNICODE));
        $request->setRoute([
            '_webhook_endpoint' => $model->endpoint_name,
            '_webhook_model_id' => $model->id,
        ]);

        return $request;
    }

    /**
     * 处理失败情况
     *
     * @param  Job        $job
     * @param  array      $data
     * @param  int|null   $webhookCallId
     * @param  string     $endpointName
     * @param  int        $attempt
     * @param  int        $maxAttempts
     * @param  \Throwable $exception
     */
    private function handleFailure(
        Job $job,
        array $data,
        ?int $webhookCallId,
        string $endpointName,
        int $attempt,
        int $maxAttempts,
        \Throwable $exception
    ): void {
        if ($webhookCallId !== null) {
            $model = WebhookReceiveModel::find($webhookCallId);
            if ($model instanceof WebhookReceiveModel) {
                $model->markFailed($exception->getMessage());
                $model->incrementAttempt();
            }
        }

        if ($attempt >= $maxAttempts) {
            $job->delete();
            return;
        }

        $strategy = BackoffStrategy::exponential(5000, 3600000);
        $delayMs = $strategy->delayForAttempt($attempt);
        $ratio   = max(0.0, min(0.5, (float) config('wise-webhook.client.defaults.jitter_ratio', 0.2)));
        $delayMs = $this->applyJitter($delayMs, $ratio, 3600000);
        $delaySeconds = max(1, (int) ceil($delayMs / 1000));

        $data['_attempt'] = $attempt;

        $queue = app()->make('queue');
        $queueName = $data['queue_name'] ?? 'webhooks';
        $queue->later($delaySeconds, self::class, $data, $queueName);

        $job->delete();
    }

    private function applyJitter(int $baseMs, float $ratio, int $capMs): int
    {
        if ($baseMs <= 0 || $ratio <= 0.0) {
            return min($baseMs, $capMs);
        }

        $min = (int) floor($baseMs * (1 - $ratio));
        $max = (int) ceil($baseMs * (1 + $ratio));

        return min($this->randomInt($min, $max), $capMs);
    }

    /**
     * 可覆写的随机源，便于测试确定性断言
     */
    protected function randomInt(int $min, int $max): int
    {
        return random_int($min, $max);
    }
}
