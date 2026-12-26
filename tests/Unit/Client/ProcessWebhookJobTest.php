<?php
declare(strict_types=1);

namespace wise\webhook\tests\Unit\Client;

use Mockery;
use think\queue\Job;
use wise\webhook\client\model\WebhookReceiveModel;
use wise\webhook\client\ProcessWebhookJob;
use wise\webhook\tests\TestCase;

/**
 * ProcessWebhookJob 单元测试
 *
 * 覆盖无 DB 依赖的分支：空 webhook_call_id 直接丢弃、请求重建。
 * 完整处理/失败重试路径依赖数据库与队列，不在单元测试覆盖范围内。
 */
class ProcessWebhookJobTest extends TestCase
{
    public function testFireWithNullCallIdDeletesJob(): void
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('delete')->once();

        $processJob = new ProcessWebhookJob([]);
        $processJob->fire($job, ['webhook_call_id' => null, 'endpoint_name' => 'unknown']);

        $this->expectNotToPerformAssertions();
    }

    public function testCreateRequestReturnsRequest(): void
    {
        $model = new WebhookReceiveModel();
        $model->setAttr('endpoint_name', 'stripe');
        $model->setAttr('id', 7);
        $model->setAttr('raw_payload', '<xml><event>paid</event></xml>');

        $processJob = new ProcessWebhookJob([]);
        $request = $this->invokeInaccessible($processJob, 'createRequest', [$model]);

        $this->assertInstanceOf(\think\Request::class, $request);
        $this->assertSame('stripe', $request->param('_webhook_endpoint'));
        $this->assertSame(7, $request->param('_webhook_model_id'));
        $this->assertSame('<xml><event>paid</event></xml>', $request->getContent());
    }

    public function testFireWithInlinePayloadProcessesWithoutDatabase(): void
    {
        InlineTestProcessor::$seen = [];
        $events = [];
        app()->instance('event', new class($events) {
            public $events;
            public function __construct(array &$events)
            {
                $this->events = &$events;
            }
            public function trigger($event, $params = null, $once = false)
            {
                $this->events[] = $event;
            }
        });

        $job = Mockery::mock(Job::class);
        $job->shouldReceive('delete')->once();

        $processJob = new ProcessWebhookJob([]);
        $processJob->fire($job, [
            'webhook_call_id' => null,
            'endpoint_name'   => 'stripe',
            'processor_class' => InlineTestProcessor::class,
            'inline'          => [
                'payload'    => ['event' => 'paid'],
                'headers'    => ['x-test' => ['1']],
                'signature'  => 'sig',
                'webhook_id' => 'msg_inline_phase1',
                'source_ip'  => '127.0.0.1',
                'meta'       => [],
            ],
        ]);

        $this->assertSame([
            'endpoint_name'  => 'stripe',
            'payload'        => ['event' => 'paid'],
            'signature'      => 'sig',
            'webhook_id'     => 'msg_inline_phase1',
            'route_endpoint' => 'stripe',
        ], InlineTestProcessor::$seen);
        $this->assertCount(1, $events);
        $this->assertInstanceOf(\wise\webhook\client\event\WebhookProcessed::class, $events[0]);
    }
}

class InlineTestProcessor implements \wise\webhook\client\contract\WebhookProcessorInterface
{
    /** @var array */
    public static array $seen = [];

    public function handle(WebhookReceiveModel $webhookCall, \think\Request $request): void
    {
        self::$seen = [
            'endpoint_name'  => $webhookCall->endpoint_name,
            'payload'        => $webhookCall->payload,
            'signature'      => $webhookCall->signature,
            'webhook_id'     => $webhookCall->webhook_id,
            'route_endpoint' => $request->param('_webhook_endpoint'),
        ];
    }
}
