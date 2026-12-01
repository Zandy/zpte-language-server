# 更新日志（zpte-language-server）

本项目的版本号独立于 php-template-engine 与 zpte-vscode 演进。

## 0.1.0 — 2026-12-01

首个版本：ZPTE 模板语言的统一 Language Server（E10，v1.15.0 IDE 工具链的
终局形态——诊断/补全/悬停/跳转单后端，所有 IDE 共享）。

### 新增

- **协议层**（src/Server.php）：stdIO JSON-RPC 2.0，Content-Length 帧解析
  （跨读取分帧累积、多消息同缓冲逐帧提取），请求必回包、通知不回包，
  未知方法回 -32601，优雅退出（exit 通知 / EOF）；日志全部走 STDERR。
- **文档状态**（src/TextStore.php）：didOpen/didChange/didClose 全内存管理，
  支持整文替换与增量修改；LSP 位置（UTF-16 code unit 列）与字节偏移双向
  映射，中文等多字节内容定位正确。
- **结构诊断（push 模式）**：didOpen/didChange 时调用引擎
  `Zandy_Template::validateDetailed()`，映射为 LSP Diagnostic（ZTE100–ZTE107
  错误码、行号 1 基转 0 基、severity error→1、message 拼接修复建议）；
  引擎缺失 / 异常时静默降级为零诊断。didClose 清空诊断。
- **补全**（src/CompletionProvider.php）：`<!--{` 后指令名（含闭合标签，
  开启项优先）、`is [not]` 后测试类型、`|` 后过滤器（内置优先）；触发字符
  `{ | 空格 / -`；带参条目插入片段占位。
- **悬停**（src/HoverProvider.php）：指令 / 过滤器 / is 测试类型 / is 关键字
  总览，中英双语文档（syntax / args / sample / 等价 PHP）。
- **跳转**（src/DefinitionProvider.php）：template / include / include_once /
  extends 路径 → 目标文件 Location；tplDir（initializationOptions）+ 相对
  路径 + 自动补 .htm；拒绝绝对路径与 `..` 越界。
- **折叠与大纲**（src/StructureScanner.php）：栈式块配对（对齐引擎后开先闭
  思想的简化版）产出 foldingRange（region + comment）与层级 documentSymbol
  （块指令语义化 SymbolKind，分支标记挂子符号）。
- **数据源**：data/zpte.json（自 zpte-vscode 副本，注明来源），漂移检测
  scripts/check-data.mjs 直接对照引擎仓库（指令 51 / 过滤器 32 / is 测试 11）。
- **端到端协议测试** scripts/e2e.php：真实子进程 + 帧编解码，覆盖
  initialize 能力声明、两帧一次写入的分帧正确性、诊断内容断言、整文与增量
  didChange、三类补全、四类悬停、definition（含自动补 .htm）、折叠与大纲、
  协议边界（-32601 / cancelRequest）、shutdown → exit 退出码。本机 PHP 8.6
  与 docker php:5.6-cli 全部通过（48 项断言）。
