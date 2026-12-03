# Milvus 部署指南

> 适用版本：relay v1.9.0+ · 相关文档：[语义缓存](./semantic-cache.md) · [向量化](./embeddings.md)
>
> 本文只讲**怎么把 Milvus 跑起来并让 relay 连得上**。缓存逻辑、阈值调优见 [semantic-cache.md](./semantic-cache.md)。

## 零、先明确：relay 走的是 REST API v2，不是 gRPC SDK

这一点决定了部署和验证方式，务必先看：

- Milvus 没有官方 PHP SDK，relay 的 `MilvusVectorStore` 用 **HTTP REST API v2**（库自带的 Guzzle，零新依赖）。
- 因此 relay 只需要 Milvus 的 **`19530` 端口能访问**即可，不需要装 pymilvus / 任何 SDK。
- 网上大多数 Milvus 教程讲 `19530` gRPC + Python SDK，虽然**同一个端口**也提供 REST，但验证方式不同——本文用 `curl` 验证 REST，而不是 Python 连接。
- 鉴权头是 `Authorization: <token>`（**不带 `Bearer`**），这是 Milvus REST 的规定，和 OpenAI 那套不一样。

一句话：**部署 Milvus → 确认 19530 端口的 `/v2/vectordb/*` 能通 → 填进 relay 配置**，就完成了。

## 一、选型：四种部署形态

| 形态 | 适用场景 | 运维成本 | 本文覆盖 |
|---|---|---|---|
| **Milvus Lite** | 本地开发、单机小数据（百万级以内），零 Docker | 极低 | 第二节 |
| **Standalone（Docker Compose）** | 单机开发/测试/中小生产，最常用 | 低 | 第三节（重点） |
| **Distributed（Helm / Operator）** | 生产集群、水平扩展、高可用 | 高 | 第四节（简要） |
| **Zilliz Cloud** | 不想运维，托管服务 | 无 | 第四节（简要） |

> 如果只是想验证 relay 的语义缓存，**Milvus Lite 或 Standalone 足够**；上生产再考虑集群或托管。

## 二、Milvus Lite（最快，零 Docker）

Milvus Lite 是一个 Python 包内的嵌入式版本，数据落到本地文件，适合快速跑通。注意：**relay 是 PHP 库，不能直接嵌 Milvus Lite**，但可以用它起一个本地 Milvus 供调试——不过 Lite 只暴露 Python SDK，不提供 REST 服务，所以**不适合 relay**。

结论：**用 relay 就走 Standalone（第三节）**，Lite 仅作为了解，不做展开。

## 三、Standalone 部署（Docker Compose，推荐）

### 3.1 环境要求

| 项 | 要求 |
|---|---|
| 系统 | Linux / macOS / Windows（WSL2）；amd64 或 arm64 |
| Docker | Docker Engine 20+ 且 Compose V2（`docker compose version` 可运行） |
| 内存 | ≥ 4 GB 可用（含 etcd + MinIO） |
| 磁盘 | 镜像约 4–5 GB，另留数据增长空间 |
| 端口 | 宿主机 `19530`（relay 用）、`9091`（健康检查 / WebUI）空闲 |

### 3.2 下载官方 Compose 文件

```bash
mkdir -p ~/milvus && cd ~/milvus

# 稳定版（2.6.x，把 2.6.9 换成需要的最新补丁版本）
curl -fL https://github.com/milvus-io/milvus/releases/download/v2.6.9/milvus-standalone-docker-compose.yml \
  -o docker-compose.yml

# 国内网络不通时使用镜像加速，或到 releases 页手动下载：
# https://github.com/milvus-io/milvus/releases
```

> 不要用 `latest` 标签的 compose；固定版本号便于复现。3.0-beta 等预发布版不建议用于 relay 验证。

### 3.3 启动

```bash
cd ~/milvus
docker compose pull          # 首次拉取 etcd / minio / milvus 镜像
docker compose up -d
docker compose ps            # 三个容器均为 Up 即正常
```

容器说明：

| 容器 | 作用 |
|---|---|
| `milvus-etcd` | 元数据 / 认证信息存储 |
| `milvus-minio` | 对象存储（存向量数据文件） |
| `milvus-standalone` | Milvus 服务本体，暴露 19530 / 9091 |

### 3.4 验证服务就绪

```bash
# 健康检查：返回 OK 即服务起来
curl -s http://127.0.0.1:9091/healthz; echo

# WebUI（浏览器打开）：http://<服务器IP>:9091/webui
```

### 3.5 验证 REST API v2 连通性（关键）

relay 走的就是这个接口，**这一步通过才算真正可用**：

```bash
# 列出 collections（空 Milvus 返回空 data，code=0 即正常）
curl -s -X POST http://127.0.0.1:19530/v2/vectordb/collections/list \
  -H 'Content-Type: application/json' \
  -d '{}'
```

预期响应（未开启鉴权时）：

```json
{"code": 0, "data": [], "msg": ""}
```

> **关键点**：判断成败看响应体的 `code` 字段，**不是 HTTP 状态码**。Milvus 常在 HTTP 200 里返回 `code != 0` 的业务错误——relay 的 `MilvusVectorStore` 已经按这个规则检查，你手工验证时也要看 `code`。

### 3.6 停止 / 清理

```bash
docker compose down           # 停止，数据保留在 volumes/ 下
docker compose down -v        # 连数据一起删（谨慎，不可恢复）
docker compose logs -f milvus-standalone   # 看日志
```

## 四、其他部署形态

### 4.1 Kubernetes / Helm（生产集群）

需要水平扩展、高可用时用官方 Helm Chart：

```bash
helm repo add milvus https://milvus-io.github.io/milvus-helm/
helm repo update
helm install my-release milvus/milvus --set cluster.enabled=false
```

`cluster.enabled=false` 是 Standalone-on-K8s（单副本），简化版。真正分布式集群见官方 [Helm 文档](https://milvus.io/docs/install-cluster.md)；鉴权、TLS、副本数等都在 `values.yaml` 配。relay 侧只需能把请求打到 Service 的 `19530` 端口。

### 4.2 Zilliz Cloud（托管，免运维）

Milvus 官方云服务，注册后拿到 endpoint 和 API Key，relay 配置里：

```php
'vector_store' => [
    'type' => 'milvus',
    'base_uri' => 'https://<你的endpoint>',   // 注意带 https 与完整 host
    'token' => '<API Key>',                    // Zilliz 给的 key，不带 Bearer
    'collection' => 'relay_semantic_cache',
    'dimension' => 1024,
],
```

其余（自动建表、维度、阈值）和自部署完全一样。

## 五、鉴权配置（可选，生产强烈建议）

### 5.1 默认状态

Milvus 默认**关闭鉴权**——任何能连到 19530 的人都有全部权限。开发和内网验证可以不管，生产必须开。

### 5.2 开启鉴权

用环境变量注入（不改配置文件，升级友好）——在 compose 的 `milvus-standalone.environment` 下加：

```yaml
environment:
  COMMON_SECURITY_AUTHORIZATIONENABLED: "true"
```

或在 `milvus.yaml` 中：

```yaml
common:
  security:
    authorizationEnabled: true
```

（Helm 用 `extraConfigFiles.user.yaml` 注入同样内容；详见 [官方认证文档](https://milvus.io/docs/authenticate.md)。）

改完重启：`docker compose restart milvus-standalone`。

### 5.3 relay 里怎么带 token

Milvus 的 token 格式是 **`用户名:密码`**，默认账号 `root` / 密码 `Milvus`（**上线第一件事就是改掉**）：

```php
'vector_store' => [
    'type' => 'milvus',
    'base_uri' => 'http://127.0.0.1:19530',
    'token' => 'root:Milvus',        // <user>:<password>，不要写 "Bearer root:Milvus"
    'collection' => 'relay_semantic_cache',
    'dimension' => 1024,
],
```

`MilvusVectorStore` 会原样把 `token` 放进 `Authorization` 头——**不要自己加 `Bearer ` 前缀**，那是 OpenAI 的规矩，Milvus 不认。

curl 验证：

```bash
curl -s -X POST http://127.0.0.1:19530/v2/vectordb/collections/list \
  -H 'Content-Type: application/json' \
  -H 'Authorization: root:Milvus' \
  -d '{}'
```

### 5.4 生产安全清单

- 改掉默认 `root:Milvus` 密码
- 为 relay 建业务专用账号，按 collection 授予最小权限（只用读写该 collection）
- 防火墙限制 `19530` 访问来源 IP；对外网不暴露
- 生产建议开 TLS（relay 侧把 `base_uri` 写成 `https://...`）
- 定期备份 etcd（认证信息在其中）与 MinIO 数据

## 六、Collection 与维度

### 6.1 relay 自动建表（默认）

`auto_create` 默认 `true`：首次写入时 `MilvusVectorStore` 自动建 collection 并 load，无需手工操作。它建的 schema 是：

| 字段 | 类型 | 说明 |
|---|---|---|
| `id` | VarChar(512)，主键 | 缓存条目 ID（query 指纹） |
| `vector` | FloatVector(dim) | 向量，维度由配置的 `dimension` 决定 |
| `relay_payload` | VarChar(65535) | 检索结果的 JSON 字符串 |
| — | enableDynamicField=true | 开启动态字段 |

度量类型为 `COSINE`（配置 `metric_type` 可改）。

### 6.2 维度必须匹配 embedding 模型

`dimension` 写错会导致插入报业务错误。常见模型维度：

| 模型 | 维度 |
|---|---|
| `BAAI/bge-m3`（硅基流动） | 1024 |
| 智谱 `embedding-3` | 1024 |
| 阿里 `text-embedding-v3` | 1024（可截断到 64/256/512/768） |
| OpenAI `text-embedding-3-small` | 1536 |
| OpenAI `text-embedding-3-large` | 3072 |

**换 embedding 模型时**：同步改 relay 配置的 `dimension`，并删掉旧 collection 重建（维度不同的数据不能混在一个 collection 里）：

```bash
# 手工删旧表（relay 下次会自动按新维度重建）
curl -s -X POST http://127.0.0.1:19530/v2/vectordb/collections/drop \
  -H 'Content-Type: application/json' \
  -d '{"collectionName":"relay_semantic_cache"}'
```

### 6.3 手工建表（可选）

想用自定义 schema / 索引参数时，可自己建，`auto_create` 会检测已存在并直接使用（但不会改你的 schema）：

```bash
curl -s -X POST http://127.0.0.1:19530/v2/vectordb/collections/create \
  -H 'Content-Type: application/json' \
  -d '{
    "collectionName": "relay_semantic_cache",
    "schema": {
      "autoID": false,
      "enableDynamicField": true,
      "fields": [
        {"fieldName":"id","dataType":"VarChar","isPrimary":true,"maxLength":512},
        {"fieldName":"vector","dataType":"FloatVector","typeParams":[{"key":"dim","value":"1024"}]},
        {"fieldName":"relay_payload","dataType":"VarChar","maxLength":65535}
      ]
    }
  }'
```

## 七、relay 接入配置

完整可复制的配置（全部键 + 知识库 + 语义缓存 + 框架形态）见
[`examples/milvus-config.php`](../../examples/milvus-config.php)，默认只打印配置、不联网；`RUN=1` 时真跑入库与检索。

**知识库（文档问答）**：

```php
use Relay\RelayFactory;

$kb = RelayFactory::knowledgeBase([
    'embedder' => [
        'name' => 'siliconflow',
        'api_key' => getenv('SILICONFLOW_API_KEY'),
        'base_uri' => 'https://api.siliconflow.cn/v1',
        'model' => 'BAAI/bge-m3',
        'dimensions' => 1024,
    ],
    'vector_store' => [
        'type' => 'milvus',
        'base_uri' => 'http://127.0.0.1:19530',
        'token' => '',                        // 未开鉴权留空；开了填 user:password
        'collection' => 'relay_knowledge',
        'dimension' => 1024,                  // 必须与 embedding 模型一致
        'metric_type' => 'COSINE',
        'score_mode' => 'cosine',             // cosine | ip | identity
        'auto_create' => true,                // 自动建表 + load
        'timeout' => 30,
    ],
    'splitter' => ['type' => 'character', 'chunk_size' => 800, 'chunk_overlap' => 100],
    'index' => 'faq',
    'top_k' => 5,
    'min_score' => 0.01,
]);
```

**语义缓存**（完整说明见 [semantic-cache.md](./semantic-cache.md)）：

```php
use Relay\RelayFactory;

$cached = RelayFactory::semanticRetriever([
    'inner' => fn (string $q, array $o) => $knowledgeBase->search($q, $o),
    'embedder' => [
        'name' => 'siliconflow',
        'api_key' => getenv('SILICONFLOW_API_KEY'),
        'base_uri' => 'https://api.siliconflow.cn/v1',
        'model' => 'BAAI/bge-m3',
    ],
    'vector_store' => [
        'type' => 'milvus',
        'base_uri' => 'http://127.0.0.1:19530',
        'token' => '',                        // 未开鉴权留空；开了填 user:password
        'collection' => 'relay_semantic_cache',
        'dimension' => 1024,                  // 与 bge-m3 一致
        'metric_type' => 'COSINE',
        'auto_create' => true,
    ],
    'threshold' => 0.92,
    'ttl' => 300,
]);

$results = $cached->retrieve('申请退货流程', ['top_k' => 5]);
$cached->getStats();          // hits / misses / writes / errors / hit_rate
$cached->invalidate();        // 知识库更新后清空向量缓存
```

## 八、常见问题排查

| 现象 | 原因 | 处理 |
|---|---|---|
| `curl /healthz` 不通 | 容器没起来 / 端口没映射 | `docker compose ps` 看状态；`logs` 看报错 |
| REST 返回 HTTP 200 但 relay 报 `code != 0` | Milvus 业务错误藏在 body | 看 `message` 字段；常见是维度不匹配、collection 未 load |
| relay 报「dimension mismatch」 | `dimension` 与模型/旧表不一致 | 核对模型维度；drop 旧表让 relay 重建 |
| 认证失败 | token 加了 `Bearer` 前缀，或账号密码错 | token 写 `user:password` 裸值；确认已改默认密码 |
| 插入成功但搜不到 | collection 未 load / 数据未 flush | relay 的 `auto_create` 会自动 load；手工建表需手动 load |
| 命中率异常低 | 多 worker 各自不同 collection / 阈值过高 | 共享同一 Milvus；阈值从 0.90 起调，见 [semantic-cache.md](./semantic-cache.md) |
| 容器频繁重启 | 内存不足（< 4 GB） | 加内存；或减轻 MinIO/etcd 资源占用 |
| 国内拉不到镜像 | Docker Hub 网络问题 | 配 registry mirror，或手动从 GitHub releases 下载 compose 与镜像 |

## 九、参考链接

- Milvus 官方文档：<https://milvus.io/docs>
- 认证与鉴权：<https://milvus.io/docs/authenticate.md>
- Docker Compose 部署：<https://milvus.io/docs/install_standalone-docker.md>
- Kubernetes 集群部署：<https://milvus.io/docs/install-cluster.md>
- REST API v2 端点：部署后访问 `http://<host>:19530/v2/vectordb/...`
