# Ollama：零 key 的本地闭环

> 适用版本：v1.24.0+ · 示例：`examples/ollama-local-rag.php`

Ollama 在本机跑模型，提供 OpenAI 兼容的 `/v1` 接口，**不需要 API key、不联网、不花钱**。relay 从 v1.24.0 起把本地闭环打通：生成、向量化、RAG 全部可以留在本地。

## 一、快速开始

```bash
# 1. 安装并启动 Ollama（见 https://ollama.com）
ollama serve

# 2. 拉两个模型：一个生成，一个向量化
ollama pull qwen2.5
ollama pull bge-m3
```

```php
use Relay\AI;
use Relay\RelayFactory;

// 一行接入本地模型，无需 key
$ai = AI::ollama();                       // 默认 qwen2.5 @ 127.0.0.1:11434
echo $ai->ask('用三句话介绍 PHP');

// 换模型 / 换地址
$ai = AI::ollama('llama3.1', ['base_uri' => 'http://localhost:11434/v1']);

// 低层网关同样支持
$relay = RelayFactory::ollama(['timeout' => 120]); // 本地推理较慢，调大超时
```

`type => 'ollama'` 的 provider 与普通 provider 唯一的区别是：**允许省略 `api_key`**。relay 会发一个固定的占位 key（`ollama`），Ollama 会忽略它。其他 hosted provider 仍强制要求非空 key。

```php
RelayFactory::fromArray([
    'providers' => [
        ['name' => 'ollama', 'type' => 'ollama', 'base_uri' => 'http://127.0.0.1:11434/v1'],
    ],
]);
```

## 二、本地向量化（bge-m3）

Ollama 有两个 embedding 端点，relay 都能解析：

| base_uri 结尾 | 使用端点 | 响应格式 |
|---|---|---|
| `/v1` | `POST /v1/embeddings` | `{"data": [{"embedding": [...]}]}` |
| 其他（根地址） | `POST /api/embed` | `{"embeddings": [[...]]}` |

```php
$embedder = RelayFactory::embedder([
    'type' => 'ollama',
    'name' => 'ollama',
    'base_uri' => 'http://127.0.0.1:11434',   // 不带 /v1 → 走原生 /api/embed
    'model' => 'bge-m3',
]);

$vectors = $embedder->embed(['怎么退款', '如何退货'])->vectors;
```

带 `/v1` 时会改走 OpenAI 兼容端点；两种响应都按 `index` 重排，向量与输入一一对应。空数组直接返回空结果，不发 HTTP 请求。

## 三、全本地 RAG

把生成和向量化都指向 Ollama，加上 BM25 混合检索，就是一条完全离线、零依赖的问答链路：

```php
$kb = RelayFactory::knowledgeBase([
    'embedder' => [
        'type' => 'ollama', 'name' => 'ollama',
        'base_uri' => 'http://127.0.0.1:11434', 'model' => 'bge-m3',
    ],
    'splitter' => ['type' => 'character', 'chunk_size' => 500, 'chunk_overlap' => 50],
]);
$kb->ingestText('退货需在签收后 7 天内申请，运费由卖家承担。', ['title' => '退货政策']);

$ai = AI::ollama()->withKnowledgeBase($kb);
$result = $ai->answerWithContext('退货期限是多久？');
echo $result['answer'];
```

配合 `AI::make()` 的 `rag` 配置还能叠加 rerank 与检索缓存，见 `docs/rag/hybrid-search.md`。

## 四、注意事项

- **超时**：本地首次推理（尤其拉模型后）可能很慢，建议 `timeout => 120` 或更大。
- **模型维度**：bge-m3 输出 1024 维；若用 Milvus 等向量库，collection 的 `dimension` 必须匹配。
- **并发**：Ollama 默认串行处理请求，高并发场景需自行调 `OLLAMA_NUM_PARALLEL`。
- **无 key 仅限 Ollama**：其他 provider 省略 `api_key` 仍会抛 `RelayException`。
