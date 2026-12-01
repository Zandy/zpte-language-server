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
      "enginePath": "/optional/path/to/php-template-engine/Template.php"
    }
  }
}
```

| 选项 | 说明 |
| --- | --- |
| `zpte.tplDir` | 模板根目录。`include` / `template` / `extends` 跳转按「tplDir + 相对路径 + 自动补 .htm」解析 |
| `zpte.enginePath` | 引擎 `Template.php` 路径。缺省依次尝试：同级 `../php-template-engine/Template.php` → 环境变量 `ZPTE_ENGINE_PATH` |

## 协议能力清单

| LSP 能力 | 实现 | 说明 |
| --- | --- | --- |
| `textDocument/didOpen/didChange/didClose` | ✓ | 文档状态全内存管理（非读盘）；didChange 支持整文替换与增量修改（`change: 2`） |
| `textDocument/publishDiagnostics`（push） | ✓ | didOpen/didChange 时对全文跑 `Zandy_Template::validateDetailed()`；诊断含 ZTE100–ZTE107 错误码、0 基行号、message 拼接修复建议；didClose 清空 |
| `textDocument/completion` | ✓ | 触发字符 `{ \| 空格 / -`：`<!--{` 后指令名（含闭合标签，开启项优先）、`is [not]` 后测试类型、`\|` 后过滤器（内置优先）；部分输入经 textEdit 覆盖替换 |
| `textDocument/hover` | ✓ | 指令名 / `\|过滤器` / is 测试类型 / `is` 关键字 → 中英双语文档（syntax/args/sample/等价 PHP） |
| `textDocument/definition` | ✓ | `template` / `include` / `include_once` / `extends` 路径 → 目标文件 Location（tplDir 相对解析 + 自动补 .htm，拒绝绝对路径与 `..` 越界） |
| `textDocument/foldingRange` | ✓ | 栈式块配对（对齐引擎后开先闭思想）：块起止行 region + 跨行模板注释 comment |
| `textDocument/documentSymbol` | ✓ | 层级大纲：根为模板文件（File），块指令按语义映射 SymbolKind（if→Boolean、loop→Array、switch→Enum、macro→Function…），分支标记（else/case/loop-else…）挂为子符号 |

支持语言：`zpte`、`html`。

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
src/StructureScanner.php    逻辑标签扫描 + 栈式块配对 → 折叠区间 / 大纲符号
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

- 补全 / 悬停的上下文判定按默认定界符（`<!--{ }-->`、`{ }`）设计，自定义
  定界符组合暂不感知（与 zpte-vscode 补全的取舍一致；结构诊断始终走引擎
  真实配置）；
- 结构扫描只按开/闭标签家族配对，用于大纲与折叠够用；结构**错误**的拦截
  一律以引擎 `validateDetailed()` 为准；
- 诊断仅在 didOpen/didChange 时推送（push 模式），不提供 `textDocument/diagnostic`
  拉取式接口；
- definition 只解析 `tplDir` 相对路径（引擎的 `template` 支持父模板相对等
  更多样式，此处取最常用形态）。
