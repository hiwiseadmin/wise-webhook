# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [1.0.4] - 2026-12-26

### 新增
- 默认签名协议切换为 Standard Webhooks（`Webhook-Id` / `Webhook-Timestamp` / `Webhook-Signature` 三头，`v1,<base64>` 签名），支持 `whsec_<base64>` 密钥与多密钥零停机轮换（当前与旧密钥同时签名/验签）。
- 每次投递生成稳定的 `webhook-id`（`msg_...`），所有重试共用，接收侧据此幂等；发送/接收表新增 `webhook_id` 审计列与索引。
- 发送与接收重试退避加入可配置 jitter（±0~50%，默认 20%），三个发送事件新增 `webhookId` 属性。
- 接收表新增 `raw_payload` 列，XML / text/plain 等非 JSON 原始事件体完整保留并还原给 Processor。

### 修复
- 修复 SSRF 防护被 IPv6 字面量主机（如 `http://[::1]:...`）绕过的问题，域名解析失败改为 fail-closed；保留地址补充 TEST-NET、基准测试、`240.0.0.0/4` 等网段。
- 接收侧按端点配置的 `signature_header` 提取签名，修复自定义签名头端点的落库签名与幂等去重失效；Stripe 签名头支持多个 `v1` 值，任一匹配即通过。
- `store_webhook_calls=false` 时仍以 inline 载荷入队执行 Processor，不再静默丢弃事件。
- 队列重试保留自定义队列名与发送记录 `_model_id`，避免重试回退默认队列或重复新建记录。
- 同步发送遇到断路器 OPEN 时补齐失败落库、回调与 `WebhookFailed` 事件；`WebhookFailed::$responseCode` 改为传递真实 HTTP 响应码（网络错误为 null）。
- 幂等去重新增 `dedup_key` 唯一索引迁移，收敛并发重放窗口；`WebhookSending` 事件监听器对 payload / headers 的修改在队列模式下同样生效。
- 队列/同步路径中的未预期异常纳入失败落库、事件与退避重试，消息已成功发出时不再重复投递。

### 变更
- `maxRetries()` / `retry.max_attempts` 语义统一为最大尝试次数（含首次发送）；移除未实现的 `client.defaults.timeout` 配置项，队列模式密钥读取优先本包 `server.secret`。
- Swoole / 常驻 worker 下建议 HTTP 请求路径使用 queue 模式。

## [1.0.3] - 2026-11-25

### Added
- Initial release

[1.0.0]: https://github.com/hiwiseadmin/wise-webhook/releases/tag/v1.0.0


[1.0.3]: https://github.com/hiwiseadmin/wise-webhook/releases/tag/v1.0.3

[Unreleased]: https://github.com/hiwiseadmin/wise-webhook/compare/v1.0.4...HEAD
[1.0.4]: https://github.com/hiwiseadmin/wise-webhook/releases/tag/v1.0.4
