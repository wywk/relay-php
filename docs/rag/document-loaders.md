# 文档加载器（Document Loaders）

加载器位于 RAG 管道最前端，把**文件 / 目录**转成语义完整的 `Document`
列表，再交给 `KnowledgeBase::ingest()` 切片入库：

```
文件/目录 ──loader──> list<Document> ──splitter──> chunks ──embed──> 向量库
```

Text / Markdown / HTML / Directory 四种加载器**零第三方依赖**（纯 PHP 字符串处理）；loader 负责**按结构切**
（标题层级 / HTML 块），splitter 只兜底处理超长段。PDF / DOCX 由 v2.6.0 的可选依赖桥接提供。

## 一、加载器一览

| 类型 | 类 | 输入 | 行为 |
| --- | --- | --- | --- |
| `text` | `TextLoader` | 文件路径 | 整个文件一个 Document，metadata 带 `source` |
| `markdown` | `MarkdownLoader` | 文件路径 | 按 ATX 标题（#..######）切分，front matter 并入 metadata |
| `html` | `HtmlLoader` | 文件路径 | 剥 script/style/注释/标签，实体解码，`<title>` 进 metadata |
| `directory` | `DirectoryLoader` | 目录路径 | 递归遍历，按扩展名分发到上面三种；未知扩展名跳过 |
| `pdf` | `PdfLoader` | 文件路径 | 可选依赖桥接：按页拆 Document（`page` / `page_count`），自动选 smalot 或 pdftotext CLI |
| `docx` | `DocxLoader` | 文件路径 | 可选依赖桥接：桥接 phpoffice/phpword，整篇输出纯文本 |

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

## 六、PDF / Word（v2.6.0 可选依赖桥接）

PHP 没有内置可靠的 PDF/DOCX 文本提取，本包也不把解析库写成硬依赖。`PdfLoader` / `DocxLoader` 做**驱动桥接**，按可用性自动选择：

```bash
# PDF：二选一（都装也可，优先级 smalot → pdftotext）
composer require smalot/pdfparser      # 纯 PHP
apt install poppler-utils              # 提供 pdftotext CLI

# DOCX
composer require phpoffice/phpword
```

```php
use Relay\Retrieval\PdfLoader;
use Relay\Retrieval\DocxLoader;

// 配置化最省事：工厂自动选可用驱动
$pdfDocs  = RelayFactory::documentLoader(['type' => 'pdf', 'metadata' => ['category' => 'manual']])
    ->load('/path/to/handbook.pdf');
$docxDocs = RelayFactory::documentLoader(['type' => 'docx'])
    ->load('/path/to/policy.docx');

// 直接构造 / 指定驱动
$pdf = new PdfLoader(['category' => 'manual'], [
    'driver' => 'pdftotext',     // auto | smalot | pdftotext
    'split_pages' => true,       // 默认 true：每页一个 Document
    'pdftotext_bin' => 'pdftotext',
    'timeout' => 30.0,
]);
$docx = new DocxLoader([], ['driver' => 'auto']);
```

**PdfLoader 行为**

- **驱动链**：自定义 `extractor`（`fn(string $path): string|list<string>`）→ `smalot/pdfparser`（`Smalot\PdfParser\Parser::parseFile()->getPages()`）→ `pdftotext` CLI（`proc_open` 参数数组，不经过 shell；带超时与 stderr 错误信息）。
- 三者都不可用时抛 `RelayException`，提示安装方式；`split_pages => true`（默认）时空白页跳过，每页 Document 带 `source`、`page`（1-based）、`page_count`；`split_pages => false` 合并成单个 Document。
- **扫描件 / 图片型 PDF** 没有文本层 → 返回 `[]`（不做 OCR；需要先用 OCR 工具转成文本）。
- 加密或损坏的 PDF 由驱动抛错，统一包装为 `RelayException`。

**DocxLoader 行为**

- **驱动链**：自定义 `extractor`（`fn(string $path): string`）→ `phpoffice/phpword`（`IOFactory::load()`），段落正常换行、表格行展平为 `单元格 | 单元格`，整篇输出为一个 Document（metadata 带 `source`）。
- 未安装 PHPWord 时抛 `RelayException` 并提示 `composer require phpoffice/phpword`；空文档返回 `[]`。
- 边界：页眉页脚、文本框、嵌入图片不做完整还原；需要按标题结构切分时，可自行用 extractor 产出 Markdown 后交给 `MarkdownLoader` / `RecursiveTextSplitter`。

**DirectoryLoader 与 PDF/DOCX**：默认扩展名映射**保持不变**（避免没装依赖时整目录扫描失败）；需要扫描目录中的 PDF/DOCX 时显式配置：

```php
$loader = new DirectoryLoader([
    'md' => 'markdown', 'txt' => 'text', 'pdf' => 'pdf', 'docx' => 'docx',
]);
```

> 自定义解析器只需实现 `DocumentLoader` 的 `load(string $source): list<Document>`，或直接给 loader 传 `extractor`。

## 七、相关文档

- [知识库问答](./knowledge-base.md) — 入库后的检索与生成
- [Milvus 部署](./milvus-deployment.md) — 向量库部署
- [离线示例](../../examples/document-loaders.php) — 无需 API key 直接跑
