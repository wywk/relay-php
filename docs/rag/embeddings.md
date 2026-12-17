# Embeddings（向量化）

> 适用版本：v1.8.0+ · 离线示例：`examples/embeddings.php`

## 一、为什么单独做一层

DeepSeek 官方 API **没有 embeddings 接口**（只有 chat 模型，请求 `/embeddings` 返回 404）。做 RAG / 语义缓存时，向量化必须换一家：

| 用途 | 推荐厂商 | 模型 | base_uri |
|---|---|---|---|
| 生成答案 | DeepSeek | `deepseek-chat` | `https://api.deepseek.com/v1` |
| 向量化 | 硅基流动 | `BAAI/bge-m3` | `https://api.siliconflow.cn/v1` |
| 向量化 | 智谱 AI | `embedding-3` | `https://open.bigmodel.cn/api/paas/v4` |
| 向量化 | 阿里百炼 | `text-embedding-v3` | `https://dashscope.aliyuncs.com/compatible-mode/v1` |
| 向量化 | 自托管 | Ollama / vLLM | 任意兼容 `/v1` |

它们都兼容 OpenAI 的 `/embeddings` 格式，所以 relay 用**一个通用实现**覆盖全部——只换 `base_uri` / `model` / `api_key`。

## 二、快速使用

```php
use Relay\RelayFactory;

$embedder = RelayFactory::embedder([
    'name'     => 'siliconflow',
    'api_key'  => getenv('SILICONFLOW_API_KEY'),
    'base_uri' => 'https://api.siliconflow.cn/v1',
    'model'    => 'BAAI/bge-m3',
]);

$result = $embedder->embed(['怎么退款', '如何退货']);

$result->vectors;       // list<list<float>>，与输入一一对应
$result->count();       // 2
$result->first();       // 第一条向量
$result->model;         // 实际模型名
$result->usage;         // prompt_tokens / total_tokens
```

一条也可以直接传单元素数组，`first()` 取单个向量。空数组直接返回空结果，**不发 HTTP 请求**。

## 三、配置参数

| 键 | 类型 | 必填 | 说明 |
|---|---|---|---|
| `name` | string | 是 | provider 标识，出现在异常消息里 |
| `api_key` | string | 是 | Bearer token |
| `base_uri` | string | 是 | 不含 `/embeddings`，Factory 自动拼接 |
| `model` | string | 是 | 模型名 |
| `dimensions` | int | 否 | 输出维度，仅部分模型支持（text-embedding-3、bge-m3） |
| `client` | ClientInterface | 否 | 自定义 Guzzle client；省略则 Factory 按 `timeout` 自建 |
| `timeout` | float | 否 | 超时秒数，默认 30 |

## 四、契约与自定义实现

```php
use Relay\Contracts\EmbeddingProvider;
use Relay\DTO\EmbeddingResponse;

interface EmbeddingProvider
{
    public function name(): string;
    /** @param list<string> $texts */
    public function embed(array $texts): EmbeddingResponse;
}
```

任何后端实现这两个方法即可接入。若上游返回顺序被打乱，`EmbeddingResponse::fromOpenAIArray()` 会按 `index` 重排，保证向量与输入一一对应：

```php
$response = EmbeddingResponse::fromOpenAIArray($decodedJson, 'my-provider');
```

错误路径复用现有异常体系（401→`AuthenticationException`、429→`RateLimitException`、5xx→`ServerException` 等），与 chat provider 行为一致。

## 五、和检索缓存 / 语义缓存的关系

```
用户 query
   │
   ├─ ① 精确归一化缓存（v1.7）：QueryNormalizer → CachedRetriever  ← 已实现
   │      命中即返回，零向量、零检索
   │
   ├─ ② 语义相似缓存（后续）：embed(query) → 向量库找相似 query → 命中返回答案
   │      本层提供 embed() 能力
   │
   └─ ③ 未命中 → 检索 → DeepSeek 生成答案 → 回填
```

本版只提供 ② 所需的**向量化能力**；语义相似缓存本身（向量库、相似度阈值）留待后续版本。采样建议：先用 ①，命中率不够再上 ②。

## 六、完整 RAG 闭环示例

```php
use Relay\RelayFactory;
use Relay\Prompt;

// 生成走 DeepSeek
$relay = RelayFactory::fromArray([
    'providers' => [
        ['name' => 'deepseek', 'api_key' => getenv('DEEPSEEK_API_KEY'),
         'base_uri' => 'https://api.deepseek.com/v1'],
    ],
]);

// 向量化走硅基流动
$embedder = RelayFactory::embedder([
    'name' => 'siliconflow', 'api_key' => getenv('SILICONFLOW_API_KEY'),
    'base_uri' => 'https://api.siliconflow.cn/v1', 'model' => 'BAAI/bge-m3',
]);

$query = '怎么退款';
$queryVector = $embedder->embed([$query])->first();
// → 用 $queryVector 去你的向量库检索 top-k 片段
$chunks = ['签收后 7 天内可无理由退款'];

$request = Prompt::chat(
    'deepseek-chat',
    "参考资料：\n".implode("\n", $chunks)."\n\n问题：{$query}",
    '只根据资料回答，资料不足就说不知道。'
);
echo $relay->chat(['deepseek'], $request)->content;
```

## 七、可靠性包装：`ReliableEmbedder`（v2.8.0）

`embedder()` 本身只做一次 HTTP 调用；入库 / 语义缓存遇到一次 429、超时或 5xx 就会整体失败。`ReliableEmbedder` 给它加上和 chat 网关同一套韧性：

```php
use Relay\RelayFactory;

$embedder = RelayFactory::embedder([
    'type' => 'reliable',
    'providers' => [                        // 必填：EmbeddingProvider 实例或 embedder() 配置数组
        ['name' => 'primary', 'api_key' => getenv('SILICONFLOW_API_KEY'),
         'base_uri' => 'https://api.siliconflow.cn/v1', 'model' => 'BAAI/bge-m3'],
        ['name' => 'backup',  'api_key' => getenv('DASHSCOPE_API_KEY'),
         'base_uri' => 'https://dashscope.aliyuncs.com/compatible-mode/v1', 'model' => 'text-embedding-v3'],
    ],
    'max_retries'        => 2,              // 每个 provider 最多尝试 max_retries + 1 次
    'retry_delay_ms'     => 300,
    'retry_strategy'     => 'linear',       // linear | exponential | 配置数组 | RetryStrategy | callable(attempt, error): int
    'max_retry_after_ms' => 0,              // 429 Retry-After 上限，0 = 不限
    'failure_threshold'  => 0,              // 0 关闭熔断；>0 启用（每个 provider 独立三态熔断器）
    'reset_timeout_ms'   => 30000,
    'circuit_store'      => 'redis',        // 可选：CacheStore 实例或 CacheStoreFactory 规格，跨进程共享熔断状态
    'on_retry'           => function (string $provider, int $attempt, \Throwable $e, int $delayMs): void {},
    'on_fallback'        => function (string $from, ?string $to, \Throwable $e): void {},
    'logger'             => $psr3Logger,
]);
```

手动构造：`new ReliableEmbedder([$primary, $backup], $options)`。返回的内层 `EmbeddingResponse` 原样保留（含实际生效的 `provider` / `model` / `usage`），`name()` 为 `reliable:<name1>,<name2>`。

行为要点：

- **重试与降级**：按 provider 顺序尝试；每个 provider 失败后按 `RetryStrategy` 等待并重试，预算耗尽后切下一个；`on_retry` / `on_fallback` 钩子异常被吞掉，不影响主流程。
- **429 优先**：`RateLimitException` 带 `retryAfterMs` 时永远使用服务端时间（受 `max_retry_after_ms` 钳制），否则才走策略。
- **不重试的错误**：`AuthenticationException`（401/403）与 `InvalidRequestException`（其他 400）重试不会变好，**同一 provider 直接放弃**、降级到下一个。
- **熔断**：`failure_threshold > 0` 时每个 provider 一个 `CircuitBreaker`（键 `relay:embedder.breaker.<provider>`，可经 `circuit_store` 跨进程持久化）；打开后跳过该 provider 直接降级；冷却后放行单个探测请求，成功即关闭、失败重新打开。
- **失败语义**：全部失败时抛出**最后一个原始异常**（保留 `ProviderException` 子类）；全部被熔断抛 `RelayException('All embedding providers are currently circuit-broken.')`。
- **输入校验**：空 `texts` 直接返回空响应、不发请求；非字符串元素抛 `RelayException`；构造时校验 providers 非空、名称唯一、`circuit_store` 类型与 `retry_strategy` 合法性。
- `knowledgeBase()` / `semanticRetriever()` / `'semantic_cache'` 的 `embedder` 配置直接支持 `['type' => 'reliable', ...]`，无需额外接线。

离线示例：[`examples/reliable-embedder.php`](../../examples/reliable-embedder.php)。

## 八、缓存包装：`CachedEmbedder`（v2.12.0）

`CachedEmbedder` 是 `EmbeddingProvider` 的装饰器，把 `text -> vector` 缓存在任意 `CacheStore` 中；相同文本再次出现时直接返回缓存向量，不调用上游 embedding 接口（也不产生 usage）。

```php
use Relay\Providers\CachedEmbedder;
use Relay\Retrieval\ArrayCache;

$embedder = new CachedEmbedder($innerEmbedder, $store, [
    'prefix'    => 'relay:embedding:',
    'ttl'       => null,        // 秒；null = 不过期
    'namespace' => null,        // 默认取内层 cacheNamespace()，否则 name()
    'logger'    => $logger,     // 可选：缓存读写异常记 psr-3 warning（relay.embedding_cache.error）
]);

// 工厂配置：
// 'embedder' => ['type' => 'openai', ..., 'cache' => ['store' => 'redis', 'ttl' => null, 'prefix' => 'relay:embedding:']]
// 'embedder' => ['type' => 'reliable', 'cache' => ['store' => 'redis'], 'providers' => [...]]
```

行为要点：

- **键**：`prefix + namespace + ':' + sha1(text)`，值为 `['vector' => [...], 'model' => ..., 'ts' => ...]`。
- **命名空间隔离**：内置 `OpenAICompatibleEmbedder` / `OllamaEmbedder` 实现 `cacheNamespace()`（包含 name、model、dimensions / 端点形态），换模型或改维度不会误复用；自定义 embedder 可实现同名方法，否则退回 `name()`——同 provider 名换模型时请显式传 `namespace`。
- **批内去重 + 部分命中**：`embed()` 先折叠重复文本；只有未命中的文本会发给内层（一次批量调用），返回顺序与重复项与输入严格一致。全部命中时 `usage = null`；部分命中时 `usage` 只统计真实发出的调用。
- **fail-open**：缓存读/写抛异常时当 miss / 忽略写入，不影响 embedding 结果；坏条目 / 空向量视为 miss；`texts` 为空直接委托内层空调用。
- **与 `ReliableEmbedder` 的顺序**：**包在每个叶 provider 上，不要包在 `ReliableEmbedder` 外面**——主备模型向量空间不同，共用命名空间会混入不兼容向量。`RelayFactory::embedder()` 在 `type => reliable` 时会自动把顶层 `cache` 分别包到每个叶 provider。
- **与增量入库配合**：`KnowledgeBase` 跳过未变 chunk；metadata 只变的 chunk 重写 payload 时由 `CachedEmbedder` 复用文本向量，不产生额外 provider 调用。
- 继承 `EmbeddingProvider` 契约，可直接用于 `KnowledgeBase`、`semanticRetriever`、`semantic_cache`。

离线示例：[`examples/incremental-ingest.php`](../../examples/incremental-ingest.php)。
