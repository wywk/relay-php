# Relay 快速上手指南

> 从安装到生产配置的完整路径。读完这份，再按需深入各专题文档。

## 目录

1. [安装](#安装)
2. [第一个请求（AI 门面 / 手动构建）](#第一个请求)
3. [降级链：核心概念](#降级链核心概念)
4. [推荐：用 RelayFactory 配置化构建](#推荐用-relayfactory-配置化构建)
5. [流式输出](#流式输出)
6. [结构化输出](#结构化输出)
7. [工具调用（Function calling）](#工具调用function-calling)
8. [Agent 工具循环](#agent-工具循环)
9. [知识库问答（RAG）](#知识库问答rag)
10. [生产级配置](#生产级配置)
11. [框架集成](#框架集成)
12. [常见问题排查](#常见问题排查)

## 安装

```bash
composer require relay-php/relay
```

- PHP 7.4+（推荐 8.1+），运行时依赖只有 `psr/log`（HTTP 走内建 cURL，需要 `ext-curl`）。
- Laravel / Symfony / ThinkPHP 的桥接是 `suggest` 依赖，不装也能用；Guzzle 同样是可选项，见 [HTTP 传输层](./http-transport.md)。

## 第一个请求

### 最快路径：AI 门面（先跑通这个）

```php
require 'vendor/autoload.php';

use Relay\AI;

$ai = AI::preset('deepseek', getenv('DEEPSEEK_API_KEY'));
echo $ai->ask('你好，介绍一下你自己');
```

三行就通了。`AI` 记住默认 provider 链和模型，简单调用不用手写 `ChatRequest` / `Message`。
多 provider 降级只需 `AI::chain(['deepseek' => $k1, 'qwen' => $k2])`。
各框架如何拿到 `$ai` 见 [frameworks.md](./frameworks.md)。

### 完全控制：手动构建网关

需要自己安排 provider / 模型 / 钩子时，回到底层写法：

```php
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

// 第 4 个参数是「用哪个 HTTP 客户端」：省略 = 内建 cURL（零依赖）。
// 也可以传 Guzzle client、PSR-18 client 或任意 Relay\Http\Transport。
$relay = (new Relay(2, 300))
    ->addProvider(new OpenAICompatibleProvider(
        'deepseek',
        getenv('DEEPSEEK_API_KEY'),
        'https://api.deepseek.com/v1',
    ));

$response = $relay->chat(
    ['deepseek'],
    new ChatRequest('deepseek-chat', [Message::user('你好，介绍一下你自己')]),
);

echo $response->content;            // 模型回复文本
echo $response->provider;           // 实际回答的 provider 名
echo $response->usage->totalTokens; // token 用量
```

或者用 `Prompt` 助手少写样板（见 [docs/prompt-helpers.md](./prompt-helpers.md)）：

```php
use Relay\Prompt;

$request = Prompt::chat('deepseek-chat', '你好，介绍一下你自己', '你是一个编程助手', 0.7);
$response = $relay->chat(['deepseek'], $request);
```

## 降级链：核心概念

Relay 的第一个参数永远是**按优先级排列的 provider 名单**。请求先走第一个；失败（含重试耗尽）自动切下一个；全链耗尽才抛异常。可以跨协议混排——OpenAI-compatible 和 Anthropic 在同一条链里：

```php
$relay
    ->addProvider(new OpenAICompatibleProvider('deepseek', $key1, 'https://api.deepseek.com/v1', $http))
    ->addProvider(new AnthropicProvider('claude', $key2, 'https://api.anthropic.com/v1', $http));

// deepseek 挂了就自动用 claude 应答
$response = $relay->chat(['deepseek', 'claude'], $request);
```

重试语义：每个 provider 先内部重试 `maxRetries` 次，仍失败才降级。**流式的特殊规则**：首块输出前可以重试/降级；一旦开始吐内容就锁定 provider，不再切换（避免重复输出）。

## 推荐：用 RelayFactory 配置化构建

生产代码推荐 `RelayFactory::fromArray()`——纯数组配置，框架无关，全部配置键见 [docs/configuration.md](./configuration.md)：

```php
use Relay\RelayFactory;

$relay = RelayFactory::fromArray([
    'providers' => [
        ['name' => 'deepseek', 'api_key' => getenv('DEEPSEEK_API_KEY'), 'base_uri' => 'https://api.deepseek.com/v1'],
        ['name' => 'claude', 'type' => 'anthropic', 'api_key' => getenv('ANTHROPIC_API_KEY'), 'base_uri' => 'https://api.anthropic.com/v1'],
    ],
    'chain' => ['deepseek', 'claude'],
    'max_retries' => 2,
    'retry_strategy' => 'exponential',
    'failure_threshold' => 3,
]);

// 用默认链直接调用，不必每次传 chain
$chain = RelayFactory::defaultChain($config);
$response = $relay->chat($chain, $request);
```

Laravel / Symfony 的桥接就是它的薄壳，配置项完全一致。Provider 协议细节（Anthropic / Gemini 原生 / Azure OpenAI / 自定义请求头）见 [providers.md](./providers.md)。

## 流式输出

```php
use Relay\DTO\StreamDelta;

foreach ($relay->stream(['deepseek', 'claude'], $request) as $delta) {
    if ($delta->content !== null) {
        echo $delta->content;
    }
}
```

`StreamDelta` 还可能携带 `finishReason`、`usage`、`toolCallDeltas`（工具调用片段，用 `ToolCall::accumulate()` 拼装）。完整说明见 README「流式输出」章节。

## 结构化输出

`chatJson()` 用 JSON Schema 约束模型输出，校验失败自动重试/降级：

```php
$data = $relay->chatJson(['deepseek'], $request, [
    'type' => 'object',
    'properties' => [
        'name' => ['type' => 'string'],
        'score' => ['type' => 'number'],
    ],
    'required' => ['name'],
]);

echo $data['name']; // 校验通过的数组，直接用
```

**严格模式（OpenAI `strict: true`）** 要求每个 object schema 都带 `additionalProperties: false`，并且 `properties` 里的所有键都出现在 `required` 中（否则真实网关会返回 400 `Invalid schema for response_format`）。可以用 `StructuredOutput::strictSchema()` 递归补齐，再交给 `chatJson()`：

```php
use Relay\StructuredOutput;

$schema = StructuredOutput::strictSchema($schema, true); // true = required 补全为全部 properties
$data = $relay->chatJson(['deepseek'], $request, $schema);
```

模型常把 JSON 包进 markdown 代码块、加个尾随逗号、或前后带寒暄。开启 `json_repair` 后，`chatJson()` 会**先本地清洗**（不额外调模型）、仍不合法时再把校验错误回灌给模型重问一次，全程计入同一个重试 attempt：

```php
$data = $relay->chatJson(['deepseek'], $request, $schema, null, true); // 单次开启

// 或全局开启（构造函数第 9 参 / 工厂配置 'json_repair' => true）
$relay = new Relay(2, 300, null, 0, 30000, null, null, 0, [
    'repair_prompt' => true,        // 回灌错误重问（默认 true）
    'max_repair_attempts' => 1,     // 最多重问几次
    'trailing_commas' => true,      // 去尾随逗号（默认 true）
    'strip_markdown' => true,       // 剥代码块（默认 true）
    'strip_comments' => false,      // 去 // 和 /* */ 注释（默认 false）
]);
```

## 工具调用（Function calling）

Relay 只传输调用意图，**执行工具永远是你的代码**。完整两轮闭环、流式拼装、多轮循环见 [docs/function-calling.md](./function-calling.md)。最小骨架：

```php
use Relay\DTO\Message;
use Relay\DTO\Tool;

$tool = new Tool('get_weather', '查询天气', ['type' => 'object', 'properties' => [
    'city' => ['type' => 'string'],
], 'required' => ['city']]);

// 第一轮：模型决定调用什么
$first = $relay->chat(['deepseek'], new ChatRequest(
    'deepseek-chat', [Message::user('北京天气怎么样')], null, null, null, null, [$tool], 'auto'
));

// 你的代码执行工具，然后回传结果开始第二轮
$call = $first->toolCalls[0];
$result = $relay->chat(['deepseek'], new ChatRequest(
    'deepseek-chat',
    [
        Message::user('北京天气怎么样'),
        Message::assistantWithToolCalls($first->toolCalls),
        Message::toolResult($call->id, json_encode(['weather' => '晴', 'temp' => '12°C'])),
    ],
    null, null, null, null, [$tool], 'auto'
));

echo $result->content;
```

## Agent 工具循环

上面是手动两轮。想让框架自动跑"模型调工具 → 执行 → 回填 → 再调用"的完整循环，用 `AgentRunner`：

```php
use Relay\AI;
use Relay\DTO\Tool;

$ai = AI::preset('deepseek', getenv('DEEPSEEK_API_KEY'));
$agent = $ai->agent(['max_turns' => 8, 'max_repeats' => 3]);
$agent->register(
    new Tool('get_weather', '查询天气', ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]]),
    fn(array $args): string => "{$args['city']} 晴 28°C"
);

$result = $agent->run('北京天气怎么样？');
echo $result->answer;       // 最终回答
echo $result->stopReason;   // answer | loop | max_turns
```

`max_turns` 限制模型调用轮数；`max_repeats` 检测相同工具调用反复出现（死循环）并停下。
工具 handler 抛异常会自动转成错误结果回填给模型，不中断循环。完整配置与护栏说明见 [docs/agent.md](./agent.md)，离线示例 `examples/agent.php` 无需 API key 即可跑。

## 知识库问答（RAG）

内置了从文档到回答的完整链路：**加载 → 切分 → 向量化 → 入库 → 检索 → 生成**，零第三方依赖（向量库可选内存实现或 Milvus）。

三步搭建：

```php
use Relay\AI;
use Relay\RelayFactory;

// ① 知识库：embedding 模型 + 向量库（省略 vector_store 用内存实现）
$kb = RelayFactory::knowledgeBase([
    'embedder' => [
        'name' => 'siliconflow',
        'api_key' => getenv('SILICONFLOW_API_KEY'),
        'base_uri' => 'https://api.siliconflow.cn/v1',
        'model' => 'BAAI/bge-m3',            // 维度 1024，与 vector_store 的 dimension 一致
    ],
    'index' => 'faq',
    'top_k' => 5,
    'min_score' => 0.3,
]);

// ② 入库：文档加载器按结构切好段，ingest 兜底切长段并批量向量化
$kb->ingest(RelayFactory::documentLoader(['type' => 'directory'])->load('/path/to/docs'));

// ③ 接到 AI 门面，一行出答案
$ai = AI::make([
    'providers' => ['deepseek' => getenv('DEEPSEEK_API_KEY')],
    'model' => 'deepseek-chat',
    'knowledge_base' => $kb,                  // 或传与 ① 相同的配置数组
]);

echo $ai->askWithContext('怎么退货？');        // 检索 → 拼 Prompt → 生成
print_r($ai->answerWithContext('怎么退货？')); // ['answer' => ..., 'sources' => [...]] 带出处
```

要点：

- **加载器**（text / markdown / html / directory）按标题层级切分 Markdown，每段带 `heading_path` 祖先链，回答可以直接引用出处；见 [docs/rag/document-loaders.md](./rag/document-loaders.md)。
- **向量库**：内存实现开箱即用；生产或跨进程共享换 Milvus（自动建 collection），见 [docs/rag/milvus-deployment.md](./rag/milvus-deployment.md)。
- **缓存叠加**：检索结果外面套 `RelayFactory::cachedRetriever()`（精确缓存）或 `semanticRetriever()`（语义缓存），重复提问不再打 embedding 和向量库，见 [docs/rag/retrieval-cache.md](./rag/retrieval-cache.md) 与 [docs/rag/semantic-cache.md](./rag/semantic-cache.md)。

## 生产级配置

上生产时，把这几件事配齐（全部可用数组配置）：

```php
use Relay\RelayFactory;
use Psr\Log\LoggerInterface;

$relay = RelayFactory::fromArray([
    'providers' => [
        ['name' => 'primary', 'api_key' => '...', 'base_uri' => '...'],
        ['name' => 'fallback', 'api_key' => '...', 'base_uri' => '...'],
    ],
    // 重试：指数退避 + jitter，429 时服务端 Retry-After 永远优先
    'max_retries' => 2,
    'retry_strategy' => 'exponential',
    // 熔断：连续 3 次失败跳过 primary，30 秒后试探恢复
    'failure_threshold' => 3,
    'reset_timeout_ms' => 30000,
    // 脱敏：请求离开进程前抹掉手机号/邮箱/身份证
    'middleware' => [
        ['type' => 'redaction', 'preset' => 'common', 'include_system' => false],
    ],
    // 旁路监控：钩子抛异常也不会打断请求
    'on_retry' => function (string $provider, int $attempt, Throwable $e, int $delayMs): void {
        // 上报你的监控
    },
    'logger' => $psr3Logger, // relay.chat.ok / relay.chat.retry / relay.circuit.* 事件
]);
```

各机制深入阅读：

- 异常分类、Retry-After 与重试策略（linear / exponential+jitter / 自定义）：[docs/reliability.md](./reliability.md)
- 上下文窗口裁剪（长对话防 400）：[docs/context-window.md](./context-window.md)
- 中间件管道与 batch 并发：[docs/middleware-and-batch.md](./middleware-and-batch.md)
- Prompt 构造助手：[docs/prompt-helpers.md](./prompt-helpers.md)

## 框架集成

- **Laravel（7.x–11.x）**：ServiceProvider + Facade，`config/relay.php` 数组配置，自动发现开箱即用。
- **Hyperf（2.2 / 3.x）**：`ConfigProvider` 自动发现（composer require 即生效），`Relay` / `AI` 可直接注入；发布 `config/autoload/relay.php` 填 key 即可，见 [docs/frameworks.md](./frameworks.md)。
- **Symfony（5.4 / 6 / 7）**：Bundle + Extension，`config/packages/relay.yaml`。
- **ThinkPHP（6.x / 8.x）**：内置 `think\Log` 适配器，PHP 7.4 环境开箱即用。

四个框架接入方式与代码见 [docs/frameworks.md](./frameworks.md)。

## 常见问题排查

| 现象 | 原因 | 处理 |
| --- | --- | --- |
| `All providers failed` / 链耗尽异常 | 所有 provider 重试+降级后仍失败 | 看 `relay.chat.retry` 日志里的各路错误；确认降级链不是只有一个 provider |
| `All providers in the chain are currently circuit-broken` | 熔断全开 | 等 `reset_timeout_ms` 冷却；阈值过高时调低 `failure_threshold` |
| `SchemaViolationException` | 模型输出不符合 Schema | Schema 过严（enum/required 冲突）；放宽约束或换模型 |
| `Template variables not provided` | `Prompt::template()` 缺变量 | 按错误信息补全变量，这是防呆设计 |
| 429 风暴 | 未使用 exponential+jitter | 配 `'retry_strategy' => 'exponential'`；429 的 Retry-After 已自动生效 |
| 长对话 400（context length） | 历史超窗口 | `MessageWindow::fitTokens()` 裁剪后再发 |
| 流式中途断掉 | 首块后 provider 锁定 | 上游断流属正常；对断流敏感的场景在应用侧做续写或重发 |
| RAG 检索全部落空 / 命中分数恒为 0 | embedding 维度与 `vector_store.dimension` 不一致 | 换 embedding 模型后 drop 旧 collection 让 relay 自动重建；常见维度 bge-m3=1024、`text-embedding-3-small`=1536 |
| Milvus 认证失败 | `token` 多写了 `Bearer ` 前缀 | Milvus 只认裸值 `user:password`，去掉前缀 |
| 回答被无关内容污染 | `min_score` / `threshold` 过低 | 知识库调高 `min_score`（建议 0.3 起）；语义缓存调 `threshold` |

## 明确的边界

Relay 是**客户端框架**：请求稳定送达、重试降级、熔断、流式、结构化输出、多协议适配，外加 RAG 侧的检索缓存、向量化与语义缓存。它不做：

- 中转/代理/计费/配额/审计
- Agent 循环、工具执行、记忆管理（工具执行权始终在你的应用）

这些属于你的应用层。执行工具、决定重试策略的业务后果、成本核算，都是应用侧的事。
