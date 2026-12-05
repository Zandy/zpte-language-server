# zpte-language-server

ZPTE 模板语言的统一 Language Server（PHP 实现，零 Composer 依赖）。

一个后端，全部 IDE 共享：结构诊断、指令/过滤器/is 测试补全、悬停文档、
include/extends 跳转、块大纲与代码折叠都由同一个进程（stdIO JSON-RPC 2.0）
提供。诊断直接复用引擎 `Zandy_Template::validateDetailed()`（与生产编译
同一套结构扫描器），语言清单来自 `data/zpte.json` 唯一数据源（漂移由
`scripts/check-data.mjs` 对照引擎仓库检测）。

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
| `zpte.tplDir` | 模板根目录。`include` / `template` / `extends` 跳转按「tplDir + 相对路径 + 自动补 .htm」解析 |
| `zpte.enginePath` | 引擎 `Template.php` 路径。缺省依次尝试：同级 `../php-template-engine/Template.php` → 环境变量 `ZPTE_ENGINE_PATH` |
| `zpte.delimiters` | 定界符组合（全部可选，缺省用引擎默认值 `<!--{ }-->` / `{ }`）。空串 / 含 NUL 或换行的值拒绝并回退默认（对齐引擎常量守卫语义）。影响 LSP 自身的结构扫描 / 补全 / 悬停 / 语义着色；**诊断始终走引擎自身常量** |

## 协议能力清单

| LSP 能力 | 实现 | 说明 |
| --- | --- | --- |
| `textDocument/didOpen/didChange/didClose` | ✓ | 文档状态全内存管理（非读盘）；didChange 支持整文替换与增量修改（`change: 2`） |
| `textDocument/publishDiagnostics`（push） | ✓ | didOpen/didChange 时对全文跑 `Zandy_Template::validateDetailed()`；诊断含 ZPTE100–ZTE107 规范码（legacy_code 保留 ZTE1xx 过渡）、0 基行号、message 拼接修复建议；didClose 清空 |
| `textDocument/completion` | ✓ | 触发字符 `{ \| 空格 / -`：`<!--{` 后指令名（含闭合标签，开启项优先）、`is [not]` 后测试类型、`\|` 后过滤器（内置优先）；部分输入经 textEdit 覆盖替换；按配置定界符判定上下文 ；`name="` 值上下文补全（block 继承链祖先块名 / macro-call tplDir 宏名，0.5.0） |
| `textDocument/hover` | ✓ | 指令名 / `\|过滤器` / is 测试类型 / `is` 关键字 → 中英双语文档（syntax/args/sample/等价 PHP）；按配置定界符判定上下文 |
| `textDocument/definition` | ✓ | `template` / `include` / `include_once` / `extends` 路径 → 目标文件 Location（tplDir 相对解析 + 自动补 .htm，拒绝绝对路径与 `..` 越界）；按配置定界符定位标签 |
| `textDocument/foldingRange` | ✓ | 栈式块配对（对齐引擎后开先闭思想）：块起止行 region + 跨行模板注释 comment；按配置定界符扫描 |
| `textDocument/documentSymbol` | ✓ | 层级大纲：根为模板文件（File），块指令按语义映射 SymbolKind（if→Boolean、loop→Array、switch→Enum、macro→Function…），分支标记（else/case/loop-else…）挂为子符号；按配置定界符扫描 |
| `textDocument/documentLink` | ✓ | include/include_once/template/extends 路径可点击（tplDir + 自动补 .htm + 越界防护） |
| `textDocument/references` | ✓ | block 名（继承链内）/ 宏名（全局）/ include 路径引用查找 |
| `textDocument/diagnostic`（pull） | opt-in | LSP 3.17 拉取诊断（full 报告）：`initializationOptions.zpte.pullDiagnostics: true` 开启——默认关（防与 push 重复展示） |
| `textDocument/documentHighlight` | ✓ | 块指令同族高亮（开标签 / 闭标签 / 分支标记名字跨度） |
| `textDocument/codeAction`（quickfix） | ✓ | 未闭合块 → 末尾补闭合；多余闭合标签 → 删除（独占一行连行删）；literal 保护区跳过 |
| `textDocument/formatting` | ✓ | 保守块结构缩进：指令行按块深度重排，非指令行 / literal / php / 保护区不动 |
| `textDocument/rename` + `prepareRename` | ✓ | block 名沿继承链（祖先 + 同链后代）改名；宏名 / call 全 tplDir 改名 |
| `workspace/symbol` | ✓ | tplDir 模板 / block / 宏大纲（query 不区分大小写包含匹配，上限 500） |
| `textDocument/signatureHelp` | ✓ | 过滤器签名（`|name:默认参数`，输入未完成按前缀命中）+ 指令签名（syntax） |
| `textDocument/diagnostic`（pull） | opt-in | LSP 3.17 拉取诊断（full 报告）：`initializationOptions.zpte.pullDiagnostics: true` 开启——默认关（与 push 双开在同文档可能重复展示） |
| `textDocument/inlayHint` | ✓ | include 路径自动补 .htm 的解析结果行内提示 |
| `textDocument/semanticTokens/full` | ✓ | 定界符感知语义着色（与 client 侧 TextMate 叠加）。图例 `directive / directiveClose / output / filter / string / comment-literal / keyword`（`as`/`with` 关键字），修饰符 `declaration`（0.5.0：块/宏定义名）；range 行区间子集（0.5.0）；literal 保护区内容透传不产 token；delta 编码（区间按行拆分、互不重叠） |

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
src/CompletionProvider.php  指令 / 过滤器 / is 测试补全
src/HoverProvider.php       悬停文档
src/DefinitionProvider.php  include/extends/template 路径解析与跳转
src/StructureScanner.php    文档扫描（定界符感知）+ 栈式块配对 → 折叠区间 / 大纲符号
src/SemanticTokensProvider.php  语义 token（定界符感知着色，delta 编码）
src/EngineBridge.php        引擎加载与 validateDetailed() 诊断映射（容错降级）
data/zpte.json            语言清单唯一数据源（自 zpte-vscode 副本独立演进）
scripts/check-data.mjs    数据漂移检测（对照引擎仓库 Template.php 与 plugins/）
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

- 诊断仅在 didOpen/didChange 时推送（push 模式），不提供 `textDocument/diagnostic`
  拉取式接口；
- 定界符在 initialize 时一次性配置，运行中修改（`workspace/didChangeConfiguration`）
  暂不支持（重启服务生效）；
- semanticTokens 与 client 侧 TextMate 叠加：未被语义 token 覆盖的区域（HTML
  标签、CSS、指令体表达式等）保留 TextMate 配色；若 client 无 TextMate
  grammar，未被覆盖区域将无着色；
- 结构扫描只按开/闭标签家族配对，用于大纲与折叠够用；结构**错误**的拦截
  一律以引擎 `validateDetailed()` 为准；
- definition 只解析 `tplDir` 相对路径（引擎的 `template` 支持父模板相对等
  更多样式，此处取最常用形态）。
