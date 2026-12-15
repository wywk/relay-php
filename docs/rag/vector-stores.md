# 向量库与切分器（Qdrant / PgVector / RecursiveTextSplitter）

> v2.5.0 新增 · 零新增依赖（Qdrant 走内建 HTTP 传输，PgVector 用 ext-pdo_pgsql）
> 相关：[knowledge-base.md](./knowledge-base.md)、[milvus-deployment.md](./milvus-deployment.md)、[configuration.md](../configuration.md)

## 1. RecursiveTextSplitter（递归字符切分）

`CharacterTextSplitter` 固定窗口切分，容易把段落/列表从中间切开。`RecursiveTextSplitter` 按分隔符优先级**只在必要时降级**：

```
段落空行 "\n\n" → 换行 "\n" → 中文句末（。！？；）→ 英文句末（". " 等）→ 空格 → 硬切字符
```

```php
use Relay\Retrieval\RecursiveTextSplitter;

$splitter = new RecursiveTextSplitter(
    800,    // chunk_size（默认 800）
    100,    // chunk_overlap（默认 100，必须 < chunk_size）
    null,   // separators：可选，自定义分隔符优先级；null 用内置列表
    null    // length_function：可选 fn(string $text): int（如按 token 估算）
);
```

- 与 `CharacterTextSplitter` 一样继承原文档 `metadata`，补 `source` / `chunk_index`，UTF-8 安全，坏字节回退按字节硬切。
- **overlap** 是上一块末尾字符重复到下一块开头；当下一块本身已占满 `chunk_size` 时会跳过这次重叠而不是超长。
- 最终切片会 `trim()`，空白切片被丢弃。
- 配置化：

```php
'splitter' => [
    'type' => 'recursive',          // 或 'recursive_character'
    'chunk_size' => 800,
    'chunk_overlap' => 100,
    // 'separators' => ["\n\n", "\n", '。', ' '],
],
```

## 2. QdrantVectorStore（REST，零新增依赖）

实现 `Relay\Contracts\VectorStore`，直接复用 Relay 的 `Transport`（默认内建 cURL，可注入 Guzzle / PSR-18 / 自定义传输），因此不需要 Qdrant 的 PHP SDK，也不需要 `ext-curl` 之外的扩展（`php-curl` 本来就是默认传输的运行要求）。

```php
use Relay\Retrieval\QdrantVectorStore;

$store = new QdrantVectorStore([
    'base_uri'       => 'http://127.0.0.1:6333',
    'collection'     => 'relay_chunks',
    'api_key'        => 'optional-qdrant-api-key', // 为空则不带 api-key 头
    'vector_size'    => 1024,                      // 可选；首条向量也能推断
    'distance'       => 'Cosine',                  // 默认 Cosine
    'auto_create'    => true,                      // 可选：collection 不存在时自动创建
    'timeout'        => 30.0,
    'headers'        => ['X-Tenant' => '...'],      // 额外请求头
    'client'         => $transport,                 // 可选：测试桩或自定义 Transport
]);
```

或者走 `RelayFactory::knowledgeBase()` / `semanticRetriever()` 配置：

```php
'vector_store' => [
    'type' => 'qdrant',
    'base_uri' => 'http://127.0.0.1:6333',
    'collection' => 'faq',
    'api_key' => getenv('QDRANT_API_KEY') ?: '',
    'vector_size' => 1024,
],
```

行为细节：

- **集合懒创建**：首次 `upsert` / `search` / `delete` 时 `GET /collections/{name}`；404 且开启 `create_collection`（默认）时 `PUT /collections/{name}`（`vectors: {size, distance}`）。`vector_size` 未配置时用首个 `upsert` 向量维度创建；`search`/`delete` 在未知维度下会提示先配置 `vector_size` 或先 upsert。
- **自定义 id 映射**：Qdrant 的 point id 只接受 UUID 或无符号整数，而 Relay 切片 id 是 sha1。`QdrantVectorStore` 把任意字符串 id 确定性映射为 UUID（`pointId()` 公开静态方法可复用），并在 payload 中保存 `__relay_id`；`search()` 返回原始 id 并从 payload 移除该保留字段。**注意**：业务 payload 里名为 `__relay_id` 的键会被覆盖。
- **距离与分数**：默认 Cosine，Qdrant 直接返回相似度，满足 `VectorStore`「1.0 = 完全相同、按相似度降序」的契约；请求带 `score_threshold`，结果再按 `minScore` 过滤并排序截断。
- **写入/删除**：`upsert` → `POST /collections/{c}/points?wait=true`；`delete` → `POST /collections/{c}/points/delete?wait=true`（`{"points":[...]}`）；`clear` → 同端点用空 filter（`"filter":{}`）删掉全部点，**不删除 collection**。
- **错误**：传输层非 2xx 抛 `TransportException`，这里包装成 `ProviderException`（带 `[qdrant]` 前缀与 HTTP 状态）；响应非 JSON 也抛 `ProviderException`。
- 维度不匹配在发请求前直接抛 `RelayException`，不会写入脏数据。

## 3. PgVectorStore（PostgreSQL + pgvector）

```php
$pdo = new PDO('pgsql:host=127.0.0.1;dbname=app', 'user', 'pass', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$store = new \Relay\Retrieval\PgVectorStore($pdo, [
    'table' => 'relay_vectors',   // 默认 relay_vectors；仅允许字母数字下划线
    'dimensions' => 1024,         // 向量维度；用于建表与校验
    'auto_create' => true,        // 默认 true
]);
```

配置化（`KnowledgeBase` / `semanticRetriever` 通用）：

```php
'vector_store' => [
    'type' => 'pgvector',          // 也接受 'pgsql' / 'postgres'
    'pdo' => $pdo,                  // 或提供 'dsn' => 'pgsql:host=...;dbname=...' (+ username/password)
    'table' => 'faq_chunks',
    'dimensions' => 1024,
],
```

前置准备：

```sql
CREATE EXTENSION IF NOT EXISTS vector;
```

（扩展不会由库自动创建——托管数据库常无权限；请先在库上执行一次。）

表结构与行为：

```sql
CREATE TABLE IF NOT EXISTS relay_vectors (
    id TEXT PRIMARY KEY,
    embedding vector(1024) NOT NULL,
    payload JSONB NOT NULL DEFAULT '{}'::jsonb
);
```

- 首次 `upsert` 时懒建表；表名已校验为简单标识符，避免 SQL 注入。
- `upsert` 使用 `INSERT ... ON CONFLICT (id) DO UPDATE`，payload 以 JSONB 原样保存。
- `search` 使用 pgvector 余弦距离 `<=>`：`score = 1 - (embedding <=> query)`，SQL 中过滤 `>= minScore` 并按距离升序取 `LIMIT topK`，结果映射回 `['id','score','payload']` 且按相似度降序。
- `delete` 按 id 删除；`clear` 执行 `DELETE FROM "<table>"`（只清该表，不碰别的表）。
- 维度不匹配在发 SQL 前抛 `RelayException`。
- 需要 `ext-pdo_pgsql` 与 PostgreSQL 上的 pgvector 扩展；本项目没有把它加进 `composer.json` 硬依赖。

## 4. 什么时候选哪个

| 场景 | 推荐 |
| --- | --- |
| 单进程 / 离线 / 小数据量 | `InMemoryVectorStore` |
| 已有 Milvus 集群 | `MilvusVectorStore` |
| 想快速自托管、REST 简单、不想额外扩展 | `QdrantVectorStore` |
| 已有 PostgreSQL，想少维护一个组件、需要事务一致性 | `PgVectorStore` |

离线示例：[`examples/rag-production.php`](../../examples/rag-production.php)（递归切分 + 知识库检索，无需任何外部服务）。

## 相关文档

- [知识库问答](./knowledge-base.md) — ingest → search → answer 全链路
- [Configuration reference](../configuration.md) — `vector_store` / `splitter` 配置键
- [Milvus 部署](./milvus-deployment.md) — Milvus 方案
