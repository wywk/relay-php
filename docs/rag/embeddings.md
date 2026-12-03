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
