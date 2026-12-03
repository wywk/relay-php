# 各框架接入总览（一页速查）

> 核心原则：**框架只决定「怎么拿到 `$ai`」；拿到之后所有框架的调用方式完全一样。**
> 适用 v1.10.0+ · PHP 7.4+（8.1+ 推荐）。

## 1. 一页速查表

| 框架 | `composer require` 之后要做什么 | 拿 AI 门面 | 配置文件 |
| --- | --- | --- | --- |
| **Laravel 7–11** | 什么都不用做（自动发现） | `app(AI::class)` 或 `AIFacade::ask()` | `config/relay.php` |
| **Hyperf 2.2 / 3.x** | 什么都不用做（ConfigProvider 自动发现） | 构造函数注入 `AI::class` | `config/autoload/relay.php` |
| **ThinkPHP 6 / 8** | 建一个单例 helper（见 §5） | `relay_ai()` | 你自己的配置文件 |
| **Symfony 5.4 / 6 / 7** | 注册 Bundle（见 §6） | 构造函数注入 `Relay\AI $ai` | `config/packages/relay.yaml` |
| **原生 PHP / 其他** | `require 'vendor/autoload.php'` | `AI::preset(...)` | 任意数组配置 |

Published 配置的统一模板在 [`../config/relay.php`](../config/relay.php)，每个键都有注释。

---

## 2. 统一调用方式（所有框架通用）

```php
use Relay\AI;

$ai->ask('用三句话介绍 PHP');                     // 直接拿字符串
$ai->ask('用三句话介绍 PHP', '你是一个简洁的老师');   // 带 system
$ai->ask('...', null, 'deepseek-reasoner');        // 单次覆盖模型

foreach ($ai->askStream('写一句口号') as $chunk) {  // 流式：只有文本块
    echo $chunk;
}

$data = $ai->askJson('编一个开发者', $jsonSchema);  // 结构化：校验过的数组
$results = $ai->askBatch(['问题一', '问题二']);     // 并发：保留输入 key

echo $ai->askWithContext('怎么退货');               // RAG：检索 + 生成，一行出答案
$rag = $ai->answerWithContext('怎么退货');          // 或者连命中来源一起拿

$ai->relay();                                     // 逃逸到底层 Relay 网关
```

RAG 知识库的配置与接入见 [`rag/knowledge-base.md`](./rag/knowledge-base.md)。

**预设速查**（名字大小写不敏感，括号内是别名）：

| 预设名 | 默认模型 | base_uri |
| --- | --- | --- |
| `deepseek` | `deepseek-chat` | `https://api.deepseek.com/v1` |
| `qwen` (`dashscope`) | `qwen-plus` | `https://dashscope.aliyuncs.com/compatible-mode/v1` |
| `kimi` (`moonshot`) | `moonshot-v1-8k` | `https://api.moonshot.cn/v1` |
| `zhipu` (`glm`) | `glm-4` | `https://open.bigmodel.cn/api/paas/v4` |
| `siliconflow` | `Qwen/Qwen2.5-7B-Instruct` | `https://api.siliconflow.cn/v1` |
| `openai` | `gpt-4o-mini` | `https://api.openai.com/v1` |
| `claude` (`anthropic`) | `claude-3-5-sonnet-latest` | `https://api.anthropic.com/v1` |
| `ollama` | `qwen2.5` | `http://127.0.0.1:11434/v1` |

预设的 model 只是**默认值**。要换模型，传第三个参数给 `ask()`，或在配置里写 `'model' => '...'`。
内置预设之外，用 `AI::make()` 传完整的 provider 配置即可。

---

## 3. Laravel 7–11

ServiceProvider 由 composer 自动发现，**无需手动注册**。

```bash
php artisan vendor:publish --tag=relay-config
```

```php
// config/relay.php
'providers' => [
    ['name' => 'deepseek', 'api_key' => env('DEEPSEEK_API_KEY'), 'base_uri' => 'https://api.deepseek.com/v1'],
],
'model' => 'deepseek-chat',   // AI 门面的默认模型
'failure_threshold' => 3,
```

```php
use Relay\AI;
use Relay\Integrations\Laravel\AIFacade;

$ai = app(AI::class);             // 或 app('relay.ai')
echo $ai->ask('你好');

echo AIFacade::ask('你好');        // 门面写法
```

底层网关仍可用 `app(Relay::class)` / `RelayFacade::chat($chain, $request)`。
检索缓存自动装配，见 [`rag/framework-integration.md`](./rag/framework-integration.md#1-laravel7x11自动发现)。

---

## 4. Hyperf 2.2 / 3.x

`ConfigProvider` 通过 `extra.hyperf.config` 自动发现：容器绑定是现成的，不用自己写工厂类。

```bash
php bin/hyperf.php vendor:publish --id=relay
# Hyperf 2.x 若不支持 --id：php bin/hyperf.php vendor:publish relay
```

```php
// config/autoload/relay.php
return [
    'providers' => [
        ['name' => 'deepseek', 'api_key' => env('DEEPSEEK_API_KEY'), 'base_uri' => 'https://api.deepseek.com/v1'],
        ['name' => 'qwen', 'api_key' => env('DASHSCOPE_API_KEY'), 'base_uri' => 'https://dashscope.aliyuncs.com/compatible-mode/v1'],
    ],
    'chain' => ['deepseek', 'qwen'],
    'model' => 'deepseek-chat',
    'failure_threshold' => 3,
];
```

```php
use Relay\AI;
use Relay\Relay;

class ChatService
{
    public function __construct(
        private AI $ai,          // 直接注入，无需 new
        private Relay $relay,    // 需要底层控制时注入
    ) {}

    public function answer(string $question): string
    {
        return $this->ai->ask($question, '只根据给定资料回答，不足就说不知道。');
    }
}
```

> **多 worker 警告**：Swoole 每个 worker 内存独立。检索缓存绝不能用 `'store' => 'array'`，
> 要用 `'store' => 'hyperf'`（走 `config/cache.php` 的 Redis）或 `'store' => ['type' => 'redis', ...]`。
> 详见 [`rag/cache-integrations.md`](./rag/cache-integrations.md)。

---

## 5. ThinkPHP 6 / 8

TP 没有自动发现，建一个单例 helper 即可（放在 `app/common.php` 或你的服务类里）：

```php
use Relay\AI;
use Relay\Integrations\ThinkPHP\ThinkLogAdapter;
use think\facade\Log;

function relay_ai(): AI
{
    static $ai;
    if ($ai === null) {
        $ai = AI::make([
            'providers' => [
                ['name' => 'deepseek', 'api_key' => env('DEEPSEEK_API_KEY', ''), 'base_uri' => 'https://api.deepseek.com/v1'],
            ],
            'model' => 'deepseek-chat',
            'logger' => new ThinkLogAdapter(Log::getLogger()),  // 结构化日志进 TP 日志系统
        ]);
    }

    return $ai;
}
```

然后业务代码里直接 `relay_ai()->ask('你好')`。
TP 6.x 跑 PHP 7.4、TP 8.x 跑 PHP 8.0+，都开箱可用。

---

## 6. Symfony 5.4 / 6 / 7

```php
// config/bundles.php
return [
    Relay\Integrations\Symfony\RelayBundle::class => ['all' => true],
];
```

```yaml
# config/packages/relay.yaml
relay:
    providers:
        - { name: deepseek, api_key: '%env(DEEPSEEK_API_KEY)%', base_uri: 'https://api.deepseek.com/v1' }
        - { name: qwen, api_key: '%env(DASHSCOPE_API_KEY)%', base_uri: 'https://dashscope.aliyuncs.com/compatible-mode/v1' }
    chain: [deepseek, qwen]
    model: deepseek-chat
    failure_threshold: 3
```

Bundle 已注册 `Relay\AI`（别名 `relay.ai`）和底层 `Relay\Relay`（别名 `relay`），构造函数直接注入：

```php
use Relay\AI;

class ChatController
{
    public function __construct(private AI $ai) {}

    public function __invoke(): string
    {
        return $this->ai->ask('你好');
    }
}
```

---

## 7. 原生 PHP / 其他框架（webman、Slim、Yii、Octane…）

```php
require 'vendor/autoload.php';

use Relay\AI;

// 单 provider：最短路径
$ai = AI::preset('deepseek', getenv('DEEPSEEK_API_KEY'));
echo $ai->ask('你好');

// 多 provider 降级链
$ai = AI::chain([
    'deepseek' => getenv('DEEPSEEK_API_KEY'),
    'qwen' => getenv('DASHSCOPE_API_KEY'),
]);
echo $ai->ask('用三句话介绍 PHP');

// 完全自定义
$ai = AI::make($config);   // 同 RelayFactory::fromArray()，多一个可选的 'model'
```

---

## 8. 从 AI 门面回到底层网关

`AI` 从不封装掉底层能力。任何复杂场景都能一行回退：

```php
$relay = $ai->relay();
$chain = $ai->chainNames();

$response = $relay->chat($chain, $ai->request('Hi', '你是助手'));
$stream   = $relay->stream($chain, $ai->request('Hi'));
$json     = $relay->chatJson($chain, $ai->request('Hi'), $schema);
$batch    = $relay->batch($chain, [$ai->request('A'), $ai->request('B')]);
```

底层还支持中间件、熔断器、事件钩子、上下文裁剪、工具调用、检索缓存与语义缓存，
索引见 [README](../README.md#documentation)。

---

## 9. 常见坑

| 现象 | 原因 / 处理 |
| --- | --- |
| `AI has no default model` | 没配 `model` 也没传第三个参数；在配置里写 `'model' => 'deepseek-chat'` |
| `Unknown AI preset` | 预设名拼错；用 `AI::presets()` 查看可用名字 |
| `Relay config error: "providers" must be a non-empty array` | 没发布配置或 `api_key` 为空；检查环境变量是否注入 |
| Hyperf 里缓存命中率约 1/N | 多 worker 各用进程内 array；换 `'store' => 'hyperf'` 或 Redis |
| DeepSeek 报没有 embeddings 接口 | DeepSeek 不提供向量化；生成继续 DeepSeek，向量化用智谱 / 硅基流动 / Ollama，见 [`rag/embeddings.md`](./rag/embeddings.md) |
| 改了配置但没生效 | 容器是单例；重启 worker / FPM 重新加载配置 |

更细的端到端 RAG 接线（含检索缓存、语义缓存）见 [`rag/framework-integration.md`](./rag/framework-integration.md)。
