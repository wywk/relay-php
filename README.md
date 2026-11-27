# Relay

框架无关的生产级 LLM 网关客户端。为 PHP 后台服务设计：国内模型优先，内置重试、降级链和结构化日志。

## 为什么做这个

现有的 PHP AI 库有两个空白：

- **openai-php/client** 只绑定 OpenAI，切模型要重写代码。
- **prism-php** 好用，但只在 Laravel 里跑得起来，且以海外模型为主。

如果你写的是原生 PHP / Symfony / Slim 后台 API，想接 DeepSeek、通义、Kimi 还能自动降级——没有趁手的选择。Relay 填这个坑。

## 安装

```bash
composer require relay-php/relay
```

要求 PHP 8.2+。

## 快速开始

```php
use GuzzleHttp\Client;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

$http = new Client(['timeout' => 30]);

$relay = (new Relay(maxRetries: 2, retryDelayMs: 300))
    ->addProvider(new OpenAICompatibleProvider(
        'deepseek', getenv('DEEPSEEK_API_KEY'), 'https://api.deepseek.com/v1', $http,
    ))
    ->addProvider(new OpenAICompatibleProvider(
        'qwen', getenv('DASHSCOPE_API_KEY'), 'https://dashscope.aliyuncs.com/compatible-mode/v1', $http,
    ));

$response = $relay->chat(
    ['deepseek', 'qwen'], // 按优先级降级
    new ChatRequest('deepseek-chat', [Message::user('你好')]),
);

echo $response->content;
```

## 特性

- **框架无关** — HTTP 层基于 Guzzle，日志遵循 PSR-3，不碰任何框架的服务容器。
- **一家协议，多家模型** — 凡是兼容 OpenAI `/chat/completions` 的厂商都能接：OpenAI、DeepSeek、通义、Moonshot、智谱、本地 Ollama/vLLM。
- **重试 + 降级链** — 每个 provider 失败后线性退避重试，仍失败则自动切下一个。
- **结构化日志** — 每次调用输出 `relay.chat.ok` / `relay.chat.retry`，含耗时、attempt、token 用量，直接对接你的日志系统。
- **Token 统计** — 响应里带 `usage`，方便做成本控制。

## 第一个周末的 MVP 范围

只做上面这些，别贪多：

- [x] OpenAI 兼容 provider
- [x] 重试 + 降级链
- [x] 结构化日志 + usage
- [x] 单元测试（重试、降级、解析）
- [ ] 流式输出（`stream: true` 的 SSE 解析）
- [ ] 结构化输出（JSON Schema 约束）
- [ ] 第二个 provider 适配器（Anthropic 原生协议）
- [ ] Laravel / Symfony 的 service provider 桥接

## 开发

```bash
composer install
composer test
php examples/basic.php   # 需要配置对应环境变量
```

## License

MIT
