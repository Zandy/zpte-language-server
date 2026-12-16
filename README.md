English | [中文](#zpte-language-server中文版)

# zpte-language-server

A unified Language Server for the ZPTE template language (implemented in PHP, zero Composer dependencies).

One backend shared by all IDEs: structural diagnostics, directive/filter/is-test/component-attribute completion, hover documentation, include/extends/component go-to-definition, block outline, and code folding are all provided by the same process (stdIO JSON-RPC 2.0). Diagnostics directly reuse the engine's `Zpte::validateDetailed()` (the same structural scanner as production compilation; engines older than v1.21.0 fall back to the legacy class name `Zandy_Template::validateDetailed()`), and the language inventory comes from the single data source `data/zpte.json` (drift is checked against the engine repo by `scripts/check-data.mjs`).

## Runtime requirements

- PHP 5.6+ (the same compatibility constraint as the php-template-engine engine; PHP 7/8 also fine)
- The engine repo php-template-engine (by default auto-located at this repo's sibling path `../php-template-engine/Template.php`; if not found, diagnostics are silently disabled and the other capabilities are unaffected)

## Launching

```bash
php bin/zpte-lsp
```

The LSP client starts it as a subprocess and communicates over stdIO (`Content-Length` frame headers + JSON body). **stdout carries protocol frames only**; all service logs go to STDERR.

### Initialization options (initializationOptions)

```json
{
  "initializationOptions": {
    "zpte": {
      "tplDir": "/path/to/your/template/dir",
      "enginePath": "/optional/path/to/php-template-engine/Template.php",
      "delimiters": {
        "logicLeft": "<!--{",
        "logicRight": "}-->",
        "varLeft": "{",
        "varRight": "}"
      }
    }
  }
}
```

| Option | Description |
| --- | --- |
| `zpte.tplDir` | Template root directory. `include` / `template` / `extends` jumps and the `name="…"` attribute of `component` / `embed` resolve as “tplDir + relative path + auto-append .htm” |
| `zpte.enginePath` | Path to the engine `Template.php`. Default attempts in order: sibling `../php-template-engine/Template.php` → environment variable `ZPTE_ENGINE_PATH` |
| `zpte.delimiters` | Delimiter combination (all optional; defaults to the engine defaults `<!--{ }-->` / `{ }`). Empty strings / values containing NUL or newlines are rejected and fall back to defaults (aligned with the engine's constant guard semantics). Affects the LSP's own structural scanning / completion / hover / semantic coloring; **diagnostics always go through the engine's own constants** |

## Protocol capability list

| LSP capability | Implemented | Description |
| --- | --- | --- |
| `textDocument/didOpen/didChange/didClose` | ✓ | Document state fully managed in memory (not read from disk); didChange supports full-text replacement and incremental edits (`change: 2`) |
| `textDocument/publishDiagnostics` (push) | ✓ | On didOpen/didChange runs `Zpte::validateDetailed()` on the full text; diagnostics carry ZPTE1xx codes (ZPTE100–ZPTE107 / ZPTE110), 0-based line numbers, and messages concatenated with fix suggestions; cleared on didClose |
| `textDocument/completion` | ✓ | Trigger characters `{ \| space / -`: after `<!--{` directive names (including closing tags, open items first), after `is [not]` test types, after `\|` filters (built-ins first); partial input replaced via textEdit; context determined by the configured delimiters; `name="` value-context completion (ancestor block names along the block inheritance chain / tplDir macro names in macro-call, 0.5.0); inside `component` / `embed` tags the attribute names `name` / `with` / `cache` / `cache-key` / `cache-tags` / `defer` (already-written attributes excluded, inserted as snippets) and the four `defer` modes `append` / `script` / `event` / `esi` after `defer="`; inside `props` the type whitelist and the `required` modifier after `name:` / `\|` |
| `textDocument/hover` | ✓ | Directive names / `\|filter` / is test types / the `is` keyword → bilingual Chinese-English documentation (syntax/args/sample/equivalent PHP); context determined by the configured delimiters |
| `textDocument/definition` | ✓ | `template` / `include` / `include_once` / `extends` paths → Location of the target file (tplDir-relative resolution + auto-append .htm; absolute paths and `..` escapes rejected); tags located by the configured delimiters; `component` / `embed` jump to the template named by their `name="…"` attribute (cursor inside the attribute value) |
| `textDocument/foldingRange` | ✓ | Stack-based block pairing (aligned with the engine's close-latest-open idea): region for block start/end lines + comment for multi-line template comments; scanned with the configured delimiters |
| `textDocument/documentSymbol` | ✓ | Hierarchical outline: the root is the template file (File), block directives mapped semantically to SymbolKind (if→Boolean, loop→Array, switch→Enum, macro→Function…), branch markers (else/case/loop-else…) attached as child symbols; scanned with the configured delimiters |
| `textDocument/documentLink` | ✓ | include/include_once/template/extends paths and the `name="…"` attribute of component/embed clickable (tplDir + auto-append .htm + escape protection) |
| `textDocument/references` | ✓ | Find references of block names (within the inheritance chain) / macro names (global) / template paths (include/include_once/template/extends and the `name="…"` attribute of component/embed, merged by resolved file) |
| `textDocument/diagnostic` (pull) | opt-in | LSP 3.17 pull diagnostics (full report): enabled via `initializationOptions.zpte.pullDiagnostics: true` — off by default (prevents duplicate display alongside push) |
| `textDocument/documentHighlight` | ✓ | Same-family highlighting of block directives (open tag / close tag / branch marker name spans) |
| `textDocument/codeAction` (quickfix) | ✓ | Unclosed block → append the closing tag at the end; extra closing tag → delete (line-merging delete when it sits on its own line); bare `with` (missing `=`) in template / component / embed → insert `=` (text inside quoted attribute values never matches); literal protected zones skipped |
| `textDocument/formatting` | ✓ | Conservative block-structure indentation: directive lines re-indented by block depth; non-directive lines / literal / php / protected zones untouched |
| `textDocument/rename` + `prepareRename` | ✓ | Rename block names along the inheritance chain (ancestors + same-chain descendants); macro names / call renamed across the whole tplDir |
| `workspace/symbol` | ✓ | tplDir template / block / macro outline (query matched as a case-insensitive substring, capped at 500) |
| `textDocument/signatureHelp` | ✓ | Filter signatures (`\|name:default-args`, prefix match on incomplete input) + directive signatures (syntax) |
| `textDocument/inlayHint` | ✓ | Inline hints of the resolution result for auto-appending .htm on template paths (include/include_once/template/extends and the component/embed `name="…"` attribute) |
| `textDocument/semanticTokens/full` | ✓ | Delimiter-aware semantic coloring (layered over the client-side TextMate). Legend `directive / directiveClose / output / filter / string / comment-literal / keyword` (the `as` keyword; the `with` of template / component / embed parameter passing), modifier `declaration` (0.5.0: block/macro definition names); range variant over line spans (0.5.0); literal protected-zone content passes through without tokens; delta encoding (spans split per line, mutually non-overlapping) |

Supported languages: `zpte`, `html`.

### Delimiter configuration boundary (alignment notes)

- `zpte.delimiters` only affects server-side scanning (completion context / hover / definition tag
  location / folding / outline / semanticTokens);
- Diagnostics (publishDiagnostics) are not affected by it — the engine's `validateDetailed()` uses
  its own `ZANDY_TEMPLATE_DELIMITER_*` constants (pre-definable before requiring the engine), so
  diagnostic results always reflect the engine's real configuration. The client's delimiters
  configuration should stay consistent with the engine constants, otherwise you get the divergence
  of “coloring/completion per configuration, diagnostics per engine”;
- With the default combination semanticTokens are still produced (the server is unaware whether the
  client has its own TextMate grammar; layered rendering is decided by the client — VSCode merges
  the two layers automatically).

## IDE integration guide

### VSCode (LSP client extension example)

VSCode itself does not launch arbitrary LSPs; it needs a thin client extension. After declaring
the dependency in `package.json`, in `extension.js`:

```js
const { LanguageClient, TransportKind } = require('vscode-languageclient');

const serverOptions = {
  command: 'php',
  args: ['/path/to/zpte-language-server/bin/zpte-lsp'],
  transport: TransportKind.stdio,
};
const clientOptions = {
  documentSelector: [{ language: 'zpte' }, { language: 'html' }],
  initializationOptions: {
    zpte: {
      tplDir: '/path/to/your/template/dir',
    },
  },
};
client = new LanguageClient('zpteLsp', 'ZPTE Language Server', serverOptions, clientOptions);
client.start();
```

Use it together with the zpte-vscode extension's syntax highlighting for the full experience:
coloring/snippets come from TextMate, while diagnostics/completion/hover/definition/outline/folding
are uniformly provided by this service.

### JetBrains (built-in LSP support in 2023.2+)

Since 2023.2 the IntelliJ Platform ships a built-in LSP client (based on the LSP API); third-party
language plugins can mount this service by declaring the `com.intellij.platform.lsp` extension point:

- Entry point: Settings → Languages & Frameworks → Language Server (the LSP server configuration
  of the corresponding plugin);
- Rough plugin-side declaration:

```xml
<extensions defaultExtensionNs="com.intellij.platform">
  <lang.server
    id="zpte"
    languageIds="zpte"
    serverCommand="php;/path/to/zpte-language-server/bin/zpte-lsp"
    initializationOptions='{"zpte":{"tplDir":"/path/to/template"}}'/>
</extensions>
```

- Older JetBrains IDE versions without LSP support cannot use it directly; upgrade to 2023.2+.

### Other LSP clients (Neovim / Helix / Sublime, etc.)

Any editor that supports stdIO LSP works:

```lua
-- Neovim (nvim-lspconfig style)
vim.lsp.start({
  name = 'zpte-lsp',
  cmd = { 'php', '/path/to/zpte-language-server/bin/zpte-lsp' },
  init_options = { zpte = { tplDir = vim.fn.getcwd() } },
  filetypes = { 'zpte', 'html' },
})
```

## Project structure

```
bin/zpte-lsp              entry point (#!/usr/bin/env php, registers a minimal autoloader)
src/Server.php            protocol layer: frame parsing / JSON-RPC dispatch / requests always replied, notifications never
src/Handlers.php          capability orchestration: initialize config, lifecycle, diagnostics push scheduling
src/TextStore.php         in-memory document state + conversion between LSP positions (UTF-16 columns) and byte offsets
src/LanguageData.php      data view of data/zpte.json + Markdown documentation construction + cursor context detection
src/CompletionProvider.php  directive / filter / is-test / component-attribute / props-type completion
src/HoverProvider.php       hover documentation
src/DefinitionProvider.php  include/extends/template/component/embed path resolution and jumps
src/StructureScanner.php    document scanning (delimiter-aware) + stack-based block pairing → folding ranges / outline symbols
src/SemanticTokensProvider.php  semantic tokens (delimiter-aware coloring, delta encoding)
src/EngineBridge.php        engine loading and validateDetailed() diagnostic mapping (Zpte first, legacy class-name fallback; fault-tolerant degradation)
data/zpte.json            single data source of the language inventory (evolved independently from the zpte-vscode copy)
scripts/check-data.mjs    data drift detection (against the engine repo's Template.php and plugins/, incl. component attributes and the props contract)
scripts/e2e.php           end-to-end protocol test (real subprocess + frame codec)
```

## Verification

```bash
# syntax check
for f in bin/zpte-lsp src/*.php; do php -l "$f"; done

# data drift detection
node scripts/check-data.mjs

# end-to-end protocol test (local PHP)
php scripts/e2e.php

# PHP 5.6 compatibility (docker)
docker run --rm -v "$(pwd)/..":/work -w /work/zpte-language-server \
  docker.m.daocloud.io/library/php:5.6-cli php scripts/e2e.php
```

## Known limitations

- Diagnostics are pushed on didOpen/didChange (push mode); the LSP 3.17 pull interface
  `textDocument/diagnostic` is opt-in (`initializationOptions.zpte.pullDiagnostics: true`,
  off by default — with both modes enabled the same document may be displayed twice);
- Diagnostics come from the engine's `validateDetailed()`, which defines structural errors for
  core directives only: plugin directives (component / embed / slot / props / cache / macro …)
  produce no diagnostics here (the engine validator does not treat their unclosed / stray tags as
  structural errors either), and semantic rules enforced by the engine at compile time — e.g.
  `cache` on a non-static component body — are not checked by the server; outline, folding,
  semantic coloring and the unclosed-block quickfix of this server still apply to plugin blocks;
- Delimiters are configured once at initialize; runtime changes
  (`workspace/didChangeConfiguration`) are not supported yet (restart the service to take effect);
- semanticTokens layer over the client-side TextMate: areas not covered by semantic tokens (HTML
  tags, CSS, directive-body expressions, etc.) keep their TextMate colors; if the client has no
  TextMate grammar, uncovered areas get no coloring;
- Structural scanning only pairs by open/close tag families — sufficient for outline and folding;
  interception of structural **errors** always defers to the engine's `validateDetailed()`;
- definition / documentLink / references only resolve `tplDir`-relative paths (the engine's
  `template` supports more styles such as parent-template-relative; the most common form is
  used here); a `component` / `embed` `name="…"` value containing a PHP expression is not
  resolved.

---

[English](#zpte-language-server) | 中文

# zpte-language-server（中文版）

ZPTE 模板语言的统一 Language Server（PHP 实现，零 Composer 依赖）。

一个后端，全部 IDE 共享：结构诊断、指令/过滤器/is 测试/组件属性补全、悬停文档、
include/extends/component 跳转、块大纲与代码折叠都由同一个进程（stdIO JSON-RPC 2.0）
提供。诊断直接复用引擎 `Zpte::validateDetailed()`（与生产编译同一套结构扫描器；
v1.21.0 之前的旧引擎回退旧类名 `Zandy_Template::validateDetailed()`），语言清单来自
`data/zpte.json` 唯一数据源（漂移由 `scripts/check-data.mjs` 对照引擎仓库检测）。

## 运行环境

- PHP 5.6+（与 php-template-engine 引擎同款兼容约束，PHP 7/8 亦可）
- 引擎仓库 php-template-engine（默认按本仓库同级目录 `../php-template-engine/Template.php`
  自动定位；找不到时诊断静默停用，其余能力不受影响）

## 启动方式

```bash
php bin/zpte-lsp
```

LSP client 以子进程方式启动它，通过 stdIO（`Content-Length` 帧头 + JSON body）
通信。**stdout 只走协议帧**，服务日志全部输出到 STDERR。

### 初始化参数（initializationOptions）

```json
{
  "initializationOptions": {
    "zpte": {
      "tplDir": "/path/to/your/template/dir",
      "enginePath": "/optional/path/to/php-template-engine/Template.php",
      "delimiters": {
        "logicLeft": "<!--{",
        "logicRight": "}-->",
        "varLeft": "{",
        "varRight": "}"
      }
    }
  }
}
```

| 选项 | 说明 |
| --- | --- |
| `zpte.tplDir` | 模板根目录。`include` / `template` / `extends` 跳转与 `component` / `embed` 的 `name="…"` 属性按「tplDir + 相对路径 + 自动补 .htm」解析 |
| `zpte.enginePath` | 引擎 `Template.php` 路径。缺省依次尝试：同级 `../php-template-engine/Template.php` → 环境变量 `ZPTE_ENGINE_PATH` |
| `zpte.delimiters` | 定界符组合（全部可选，缺省用引擎默认值 `<!--{ }-->` / `{ }`）。空串 / 含 NUL 或换行的值拒绝并回退默认（对齐引擎常量守卫语义）。影响 LSP 自身的结构扫描 / 补全 / 悬停 / 语义着色；**诊断始终走引擎自身常量** |

## 协议能力清单

| LSP 能力 | 实现 | 说明 |
| --- | --- | --- |
| `textDocument/didOpen/didChange/didClose` | ✓ | 文档状态全内存管理（非读盘）；didChange 支持整文替换与增量修改（`change: 2`） |
| `textDocument/publishDiagnostics`（push） | ✓ | didOpen/didChange 时对全文跑 `Zpte::validateDetailed()`；诊断含 ZPTE1xx 规范码（ZPTE100–ZPTE107 / ZPTE110）、0 基行号、message 拼接修复建议；didClose 清空 |
| `textDocument/completion` | ✓ | 触发字符 `{ \| 空格 / -`：`<!--{` 后指令名（含闭合标签，开启项优先）、`is [not]` 后测试类型、`\|` 后过滤器（内置优先）；部分输入经 textEdit 覆盖替换；按配置定界符判定上下文 ；`name="` 值上下文补全（block 继承链祖先块名 / macro-call tplDir 宏名，0.5.0）；`component` / `embed` 标签内补属性名 `name` / `with` / `cache` / `cache-key` / `cache-tags` / `defer`（已写属性不重复，按片段插入），`defer="` 后补四模式 `append` / `script` / `event` / `esi`；`props` 声明的 `name:` / `\|` 之后补类型白名单与 `required` 修饰 |
| `textDocument/hover` | ✓ | 指令名 / `\|过滤器` / is 测试类型 / `is` 关键字 → 中英双语文档（syntax/args/sample/等价 PHP）；按配置定界符判定上下文 |
| `textDocument/definition` | ✓ | `template` / `include` / `include_once` / `extends` 路径 → 目标文件 Location（tplDir 相对解析 + 自动补 .htm，拒绝绝对路径与 `..` 越界）；按配置定界符定位标签；`component` / `embed` 跳到 `name="…"` 属性所指模板（光标落在属性值内） |
| `textDocument/foldingRange` | ✓ | 栈式块配对（对齐引擎后开先闭思想）：块起止行 region + 跨行模板注释 comment；按配置定界符扫描 |
| `textDocument/documentSymbol` | ✓ | 层级大纲：根为模板文件（File），块指令按语义映射 SymbolKind（if→Boolean、loop→Array、switch→Enum、macro→Function…），分支标记（else/case/loop-else…）挂为子符号；按配置定界符扫描 |
| `textDocument/documentLink` | ✓ | include/include_once/template/extends 路径与 component/embed 的 `name="…"` 属性可点击（tplDir + 自动补 .htm + 越界防护） |
| `textDocument/references` | ✓ | block 名（继承链内）/ 宏名（全局）/ 模板路径（include/include_once/template/extends 与 component/embed 的 `name="…"` 属性，按解析文件归并）引用查找 |
| `textDocument/diagnostic`（pull） | opt-in | LSP 3.17 拉取诊断（full 报告）：`initializationOptions.zpte.pullDiagnostics: true` 开启——默认关（防与 push 重复展示） |
| `textDocument/documentHighlight` | ✓ | 块指令同族高亮（开标签 / 闭标签 / 分支标记名字跨度） |
| `textDocument/codeAction`（quickfix） | ✓ | 未闭合块 → 末尾补闭合；多余闭合标签 → 删除（独占一行连行删）；template / component / embed 的裸 `with`（缺 `=`）→ 补 `=`（引号属性值内的文本不参与匹配）；literal 保护区跳过 |
| `textDocument/formatting` | ✓ | 保守块结构缩进：指令行按块深度重排，非指令行 / literal / php / 保护区不动 |
| `textDocument/rename` + `prepareRename` | ✓ | block 名沿继承链（祖先 + 同链后代）改名；宏名 / call 全 tplDir 改名 |
| `workspace/symbol` | ✓ | tplDir 模板 / block / 宏大纲（query 不区分大小写包含匹配，上限 500） |
| `textDocument/signatureHelp` | ✓ | 过滤器签名（`\|name:默认参数`，输入未完成按前缀命中）+ 指令签名（syntax） |
| `textDocument/inlayHint` | ✓ | 模板路径（include/include_once/template/extends 与 component/embed 的 `name="…"` 属性）自动补 .htm 的解析结果行内提示 |
| `textDocument/semanticTokens/full` | ✓ | 定界符感知语义着色（与 client 侧 TextMate 叠加）。图例 `directive / directiveClose / output / filter / string / comment-literal / keyword`（`as` 关键字；template / component / embed 传参的 `with`），修饰符 `declaration`（0.5.0：块/宏定义名）；range 行区间子集（0.5.0）；literal 保护区内容透传不产 token；delta 编码（区间按行拆分、互不重叠） |

支持语言：`zpte`、`html`。

### 定界符配置边界（对齐注意事项）

- `zpte.delimiters` 只影响 server 侧扫描（补全上下文 / 悬停 / definition 标签定位 /
  折叠 / 大纲 / semanticTokens）；
- 诊断（publishDiagnostics）不受其影响——引擎 `validateDetailed()` 使用自身
  `ZANDY_TEMPLATE_DELIMITER_*` 常量（可在 require 引擎前预定义），诊断结果
  始终反映引擎真实配置。client 的 delimiters 配置应与引擎常量保持一致，
  否则会出现「着色/补全按配置、诊断按引擎」的偏差；
- 默认组合下 semanticTokens 依然产出（server 不感知 client 是否另有 TextMate
  grammar；叠加渲染由 client 决定，VSCode 会自动合并两层着色）。

## IDE 接入指引

### VSCode（LSP client 扩展示例）

VSCode 本体不直接启动任意 LSP，需要一个薄薄的 client 扩展。`package.json`
里声明依赖后，在 `extension.js` 中：

```js
const { LanguageClient, TransportKind } = require('vscode-languageclient');

const serverOptions = {
  command: 'php',
  args: ['/path/to/zpte-language-server/bin/zpte-lsp'],
  transport: TransportKind.stdio,
};
const clientOptions = {
  documentSelector: [{ language: 'zpte' }, { language: 'html' }],
  initializationOptions: {
    zpte: {
      tplDir: '/path/to/your/template/dir',
    },
  },
};
client = new LanguageClient('zpteLsp', 'ZPTE Language Server', serverOptions, clientOptions);
client.start();
```

配合 zpte-vscode 扩展的语法高亮使用即可获得完整体验：着色/片段走 TextMate，
诊断/补全/悬停/跳转/大纲/折叠统一由本服务提供。

### JetBrains（2023.2+ 内置 LSP 支持）

IntelliJ Platform 自 2023.2 起内置 LSP client（基于 LSP API），第三方语言插件
声明 `com.intellij.platform.lsp` 扩展点即可挂载本服务：

- 入口：Settings → Languages & Frameworks → Language Server（对应插件的
  LSP server 配置）；
- 插件侧大致声明：

```xml
<extensions defaultExtensionNs="com.intellij.platform">
  <lang.server
    id="zpte"
    languageIds="zpte"
    serverCommand="php;/path/to/zpte-language-server/bin/zpte-lsp"
    initializationOptions='{"zpte":{"tplDir":"/path/to/template"}}'/>
</extensions>
```

- 未带 LSP 支持的旧版本 JetBrains IDE 无法直接使用，需升级到 2023.2+。

### 其他 LSP client（Neovim / Helix / Sublime 等）

任意支持 stdIO LSP 的编辑器均可：

```lua
-- Neovim（nvim-lspconfig 风格）
vim.lsp.start({
  name = 'zpte-lsp',
  cmd = { 'php', '/path/to/zpte-language-server/bin/zpte-lsp' },
  init_options = { zpte = { tplDir = vim.fn.getcwd() } },
  filetypes = { 'zpte', 'html' },
})
```

## 项目结构

```
bin/zpte-lsp              入口（#!/usr/bin/env php，注册极简自动加载）
src/Server.php            协议层：帧解析 / JSON-RPC 分发 / 请求必回包、通知不回包
src/Handlers.php          能力编排：initialize 配置、生命周期、诊断推送调度
src/TextStore.php         文档内存状态 + LSP 位置（UTF-16 列）与字节偏移互转
src/LanguageData.php      data/zpte.json 数据视图 + Markdown 文档构造 + 光标上下文判定
src/CompletionProvider.php  指令 / 过滤器 / is 测试 / 组件属性 / props 类型补全
src/HoverProvider.php       悬停文档
src/DefinitionProvider.php  include/extends/template/component/embed 路径解析与跳转
src/StructureScanner.php    文档扫描（定界符感知）+ 栈式块配对 → 折叠区间 / 大纲符号
src/SemanticTokensProvider.php  语义 token（定界符感知着色，delta 编码）
src/EngineBridge.php        引擎加载与 validateDetailed() 诊断映射（Zpte 优先、旧类名回退；容错降级）
data/zpte.json            语言清单唯一数据源（自 zpte-vscode 副本独立演进）
scripts/check-data.mjs    数据漂移检测（对照引擎仓库 Template.php 与 plugins/，含组件属性与 props 契约）
scripts/e2e.php           端到端协议测试（真实子进程 + 帧编解码）
```

## 验证

```bash
# 语法检查
for f in bin/zpte-lsp src/*.php; do php -l "$f"; done

# 数据漂移检测
node scripts/check-data.mjs

# 端到端协议测试（本机 PHP）
php scripts/e2e.php

# PHP 5.6 兼容性（docker）
docker run --rm -v "$(pwd)/..":/work -w /work/zpte-language-server \
  docker.m.daocloud.io/library/php:5.6-cli php scripts/e2e.php
```

## 已知限制

- 诊断在 didOpen/didChange 时推送（push 模式）；LSP 3.17 拉取接口
  `textDocument/diagnostic` 为 opt-in（`initializationOptions.zpte.pullDiagnostics: true`，
  默认关——与 push 双开时同一文档可能重复展示）；
- 诊断来自引擎 `validateDetailed()`，它只为内置指令定义结构错误：插件指令
  （component / embed / slot / props / cache / macro …）不产生诊断（引擎校验器同样
  不把其未闭合 / 多余闭合当作结构错误），引擎在编译期才强制的语义规则（如 `cache`
  要求纯静态组件体）服务端也不检查；本服务的大纲、折叠、语义着色与未闭合块
  quickfix 对插件块照常生效；
- 定界符在 initialize 时一次性配置，运行中修改（`workspace/didChangeConfiguration`）
  暂不支持（重启服务生效）；
- semanticTokens 与 client 侧 TextMate 叠加：未被语义 token 覆盖的区域（HTML
  标签、CSS、指令体表达式等）保留 TextMate 配色；若 client 无 TextMate
  grammar，未被覆盖区域将无着色；
- 结构扫描只按开/闭标签家族配对，用于大纲与折叠够用；结构**错误**的拦截
  一律以引擎 `validateDetailed()` 为准；
- definition / documentLink / references 只解析 `tplDir` 相对路径（引擎的 `template`
  支持父模板相对等更多样式，此处取最常用形态）；component / embed 的
  `name="…"` 值含 PHP 表达式时不解析。
