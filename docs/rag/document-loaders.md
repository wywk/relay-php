# 文档加载器（Document Loaders）

加载器位于 RAG 管道最前端，把**文件 / 目录**转成语义完整的 `Document`
列表，再交给 `KnowledgeBase::ingest()` 切片入库：

```
文件/目录 ──loader──> list<Document> ──splitter──> chunks ──embed──> 向量库
```

全部零第三方依赖（纯 PHP 字符串处理）；loader 负责**按结构切**
（标题层级 / HTML 块），splitter 只兜底处理超长段。

## 一、四种加载器

| 类型 | 类 | 输入 | 行为 |
| --- | --- | --- | --- |
| `text` | `TextLoader` | 文件路径 | 整个文件一个 Document，metadata 带 `source` |
| `markdown` | `MarkdownLoader` | 文件路径 | 按 ATX 标题（#..######）切分，front matter 并入 metadata |
| `html` | `HtmlLoader` | 文件路径 | 剥 script/style/注释/标签，实体解码，`<title>` 进 metadata |
| `directory` | `DirectoryLoader` | 目录路径 | 递归遍历，按扩展名分发到上面三种；未知扩展名跳过 |

MarkdownLoader 的分段元数据（检索结果可直接引用）：

- `source`：文件路径
- `title`：标题文本（front matter 里的同名键优先）
- `heading_path`：祖先链，如 `用户手册 > 快速开始 > 环境要求`
- `level`：标题级别（1-6）
- `section_index`：文件内分段序号

## 二、快速上手

```php
use Relay\RelayFactory;
use Relay\Retrieval\DirectoryLoader;
use Relay\Retrieval\MarkdownLoader;

$kb = RelayFactory::knowledgeBase([/* embedder + vector_store，见 knowledge-base.md */]);

// 单个 Markdown 文件（按标题切分）
$kb->ingest((new MarkdownLoader())->load('/docs/faq.md'));

// 整个文档目录一把梭（md/html/txt，递归）
$kb->ingest((new DirectoryLoader())->load('/path/to/docs'));
```

配置化构建（框架无关）：

```php
$loader = RelayFactory::documentLoader([
    'type'       => 'directory',            // text | markdown | html | directory
    'metadata'   => ['kb' => 'product'],    // 并入每个 Document 的 metadata
    'recursive'  => true,                   // directory 专用，默认 true
    'extensions' => ['md' => 'markdown', 'html' => 'html', 'txt' => 'text'],
]);

$kb->ingest($loader->load('/path/to/docs'));
```

`metadata` 合并顺序：调用方 metadata < front matter < 分段元数据
（`source` / `heading_path` 等结构性键不会被覆盖）。

## 三、Markdown 细节

**front matter**：文件开头 `--- ... ---` 块中的扁平 `key: value` 行会解析进
metadata（嵌套结构不支持，静默忽略）：

```markdown
---
title: 退货政策
category: 售后
---

# 正文标题
```

**标题切分**：每个 ATX 标题开新分段；正文前的无标题文本单独成段（无
`title` / `level`）；围栏代码块（``` / ~~~）里的 `#` 不会被当成标题；
空分段（标题无正文）直接跳过，不产生空 chunk。

**祖先链**：`heading_path` 由打开中的标题栈拼出，越级回退自动裁剪——
`## A` 下出现新的 `## B` 时，B 的 path 不含 A 的子级。

## 四、HTML 细节

- 完整移除 `<script>` `<style>` `<noscript>` `<template>` 及其内容
- 块级标签（p/div/h1-6/li/tr 等）转换行，段落边界保留
- HTML 实体解码（`&amp;` → `&`），空白行折叠
- 不做"按 `<h2>` 切分"——真实世界的 HTML 标记太乱，结构化源请用
  MarkdownLoader，HTML 正文交给 splitter 兜底

## 五、DirectoryLoader 细节

- 默认扩展名映射：`md`/`markdown` → markdown，`html`/`htm` → html，
  `txt`/`text` → text；其他扩展名（图片、附件）静默跳过
- `recursive => false` 只扫顶层
- 输出按 `source` + `section_index` 排序，入库顺序确定
- 自定义扩展名映射时未列出的扩展名会被跳过（不是 fallback 到默认表）

## 六、PDF / Word 怎么办

PHP 没有可靠的零依赖 PDF/DOCX 文本提取。推荐做法：

1. 安装 `smalot/pdfparser`（PDF）或 `phpoffice/phpword`（DOCX）提取文本；
2. 用 `TextLoader` 思路自己实现 `DocumentLoader` 契约（一个方法），
   提取出的纯文本交给 `KnowledgeBase` 正常入库；
3. 或者预先离线转成 Markdown/文本文件，交给本包的加载器。

> 契约很小：`load(string $source): list<Document>`。

## 七、相关文档

- [知识库问答](./knowledge-base.md) — 入库后的检索与生成
- [Milvus 部署](./milvus-deployment.md) — 向量库部署
- [离线示例](../../examples/document-loaders.php) — 无需 API key 直接跑
