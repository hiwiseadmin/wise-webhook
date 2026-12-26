<?php
declare(strict_types=1);

namespace wise\webhook;

use wise\support\contracts\EnvSeedProvider;

use wise\support\traits\RegistersMigrations;
use wise\support\traits\ServiceTrait;

/**
 * 注册配置、迁移与 WebhookManager 容器绑定。
 */
class WebhookServiceProvider extends \think\Service implements EnvSeedProvider
{

    use RegistersMigrations;
    use ServiceTrait;

    /**
     * 声明需要播种到 .env 的入站 Webhook 签名密钥
     */
    public static function envSeeds(): array
    {
        return [
            'WEBHOOK_SIGNING_SECRET' => [
                'type'    => 'external',
                'default' => '',
                'comment' => 'Webhook 签名密钥（whsec_<base64>，由用户生成）',
            ],
            'WEBHOOK_SIGNING_SECRETS_PREVIOUS' => [
                'type'    => 'external',
                'default' => '',
                'comment' => '轮换中的旧 Webhook 签名密钥，多个用英文逗号分隔',
            ],
        ];
    }

    public function register(): void
    {
        $this->mergeConfig('wise-webhook');

        $this->app->bind(WebhookManager::class, WebhookManager::class);
    }

    /**
     * 启动服务（每个请求执行）
     */
    public function boot(): void
    {
        $this->registerMigrations();
    }
}
