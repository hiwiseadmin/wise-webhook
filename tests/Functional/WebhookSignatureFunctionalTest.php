<?php
declare(strict_types=1);

namespace wise\webhook\tests\Functional;

use wise\webhook\client\middleware\VerifyWebhookSignature;
use wise\webhook\client\validator\DefaultSignatureValidator;
use wise\webhook\client\WebhookClient;
use wise\webhook\tests\TestCase;

/**
 * 无 DB / 无队列的端到端签名链路：中间件验签 → 注入端点 → Receiver 二次验签
 */
class WebhookSignatureFunctionalTest extends TestCase
{
    public function testValidSignaturePassesMiddlewareAndReceiver(): void
    {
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

        $secret  = 'functional-secret';
        $payload = '{"event":"order.paid","order_id":123}';
        $sig     = hash_hmac('sha256', $payload, $secret);

        $this->setWebhookConfig([
            'client' => [
                'endpoints' => [
                    'stripe' => [
                        'signing_secret'      => $secret,
                        'signature_header'    => 'X-Signature',
                        'store_webhook_calls' => false,
                    ],
                ],
                'defaults' => [
                    'signature_validator' => DefaultSignatureValidator::class,
                    'signature_header'    => 'X-Signature',
                    'store_webhook_calls' => false,
                ],
            ],
        ]);

        $request   = $this->makeRequest(
            'https://example.com/webhooks/stripe',
            'POST',
            [],
            ['X-Signature' => $sig],
            $payload
        );
        $middleware = new VerifyWebhookSignature();
        $passed     = false;

        $result = $middleware->handle($request, function ($req) use (&$passed) {
            $passed = true;
            return $req;
        }, 'stripe');

        $this->assertTrue($passed);
        $this->assertSame($request, $result);
        $this->assertSame('stripe', $request->param('_webhook_endpoint'));
        $this->assertTrue(WebhookClient::receiver()->validateOnly($request, 'stripe'));
        $this->assertCount(1, $events);
        $this->assertInstanceOf(\wise\webhook\client\event\WebhookAccepted::class, $events[0]);
    }
}
