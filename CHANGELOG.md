# 更新日志（zpte-language-server）

版本口径：`Server.php` 的 `SERVER_VERSION` 为 LSP 服务器版本（语义化，
能力包升 MINOR）；`data/zpte.json` 的 `version` 为语言数据版本（独立
计数，随语法面收录递增）——两者并行，节标题明确标注所属。

## 0.7.0 — 2026-12-16

引擎 v1.22.0 语法面对齐（LSP 服务器与语言数据同步定版）：

- **data/zpte.json**
  - 新增 `props` 指令（组件 props 契约：九类型白名单 / `required` 修饰 / 保留字，
    `plugin: component`）；
  - `component` / `embed` 条目补齐 `with=[…]` 表达式传参、`cache` / `cache-key` /
    `cache-tags` 组件级输出缓存、`defer` 四模式（append / script / event / esi）与
    骨架 block 覆盖说明；新增结构化 `attributes`（name / with / cache / cache-key /
    cache-tags / defer 的用法与中英说明，`defer` 含四模式取值），`embed` 以
    `aliasOf: component` 复用属性表；
  - 补齐 component / slot / embed 三个块指令缺失的闭合标签条目（`/component`、
    `/slot`、`/embed`）——此前闭合标签不在指令词汇表内，合法的组件块被当成未闭合：
    误报「补闭合」quickfix、无折叠 / 大纲、闭合标签不着色；
  - 修正 component 嵌套深度口径：64 层上限为运行期拦截（原文误作编译期）。
- **scripts/check-data.mjs**
  - 忽略引擎编译期内部指令（`__zpte_` 前缀，用户不书写）——此前因
    `__zpte_comp_block` / `__zpte_comp_parent` / `props` 缺失退出 1，现退出 0；
    数据侧出现该前缀即判漂移；
  - 新增结构校验：块指令 ⇔ 闭合标签收录一致（插件块闭合标签按内核通用配对视为
    引擎隐含项）；组件属性清单、defer 模式、props 类型与保留字对照
    `plugins/component.php` 源码；`embed` 属性数据须与 `component` 一致；属性与
    取值须有中英描述；
  - 新增 `aliasOf` 与自带 `attributes` 冲突校验：同义指令不得同时声明两者，
    避免自带属性表被静默忽略（冲突即退出 1 并指出指令名）；
  - 引擎源码结构变化（定位不到白名单 / 通用块级配对）时明确退出 2 并指出文件；
  - 摘要口径修正：区分引擎显式指令数与数据侧隐含闭合标签数
    （`引擎 56 / 数据 56 + 隐含闭合 3（总计 59）`），不再将两者总数直接并列。
- **completion**：component / embed 标签内属性名补全（已写属性不重复、按片段插入）；
  `defer="` 引号内与裸值处补四模式；`props` 声明的类型位补九类型与 `required`。
- **definition / documentLink / references / inlayHint**：component 与 embed 同权——
  `name="…"` 属性路径跳转、可点击链接、引用查找（按解析文件归并）、自动补 .htm
  行内提示；name 属性提取统一为引号感知顶层扫描（其他属性值里的 `name=…`
  文本不误判）。
- **codeAction**：`with` 缺 `=` quickfix 扩展至 component / embed，并改为引号感知
  （属性值里的 with 文本不误报；`with.htm` 等词形不算传参）。
- **semanticTokens**：component / embed 参数内的 `with` 着 keyword；关键字匹配加
  标识符守卫（`data-with` 等属性名不误着色）。
- **EngineBridge**：诊断入口优先 `Zpte::validateDetailed()`，旧引擎回退
  `Zandy_Template::validateDetailed()`；加载日志记录实际入口类名。
- **e2e**：新增 6 组用例（props；component / embed 的跳转 / 链接 / 提示 / 引用 /
  结构识别；属性 / defer / props 类型补全；with quickfix 与着色；引擎桩验证诊断
  入口优先与回退；README / CHANGELOG 口径机械校验）。
- **文档**：README 清理重复的 pull 诊断行与过期的「不提供 pull 诊断」限制，能力表
  同步本次对齐，补充「插件指令无诊断」等已知限制，修正中文版 signatureHelp 行
  未转义的管道（表格错列）；本文件合并重复的 0.6.1 段落。
- 删除根目录误提交的空文件 `true"`。

## 0.6.1 — 2026-12-11

- completion / 数据：ICU `offset:N` 子句补全与正则适配（引擎 v1.20 offset:N 配套，
  引擎 bb6046d）：
  - completion：ICU selector 位置补全清单新增 `offset:N`（insertText `offset:`，
    置顶）；正则允许 offset 前缀形态——`offset:1 ` 已写后类别补全照常
    （原正则不认 offset 致补全为空）；
  - semanticTokens：offset 词元按 keyword 着色（既有细分自然覆盖）；
- 循环元数据变量名对齐 `$_zpte_loop`（引擎 v1.20.1 移除旧名 `$_zte_loop`，
  含 tree-sitter corpus 同步）。

## 0.6.0 — 2026-12-07

引擎 v1.19.0 能力包（语言数据 0.4.1 → 0.4.2 配套）：

- completion：`{|` 函数输出补全（高频 PHP callable 子集 16 项；链段
  衔接过滤器补全，单 `|` 不出噪音）；ICU 两级补全（`{$expr, ` →
  plural/select 操作关键字；操作段后 → 分支类别 =0/one/two/few/many/
  other，other 兜底置顶）——六场景实测全对（含 `{$obj->m(1,2)|js}`
  的逗号 expression 无 ICU 误判）；
- StructureScanner：`{|` 形态进入 output 识别；ICU 块引号感知深度
  平衡扫描（scanIcuBalancedEnd，语义对齐引擎 scanIcuBodyEnd——嵌套
  分支不再提前截断）；ICU 输出带 `icu` 标记（细分的单一真源）；
- semanticTokens：ICU 块专属细分（表达式 output；操作关键字与分支
  类别 keyword；分支体 output 且字符串 string——引号感知深度配对，
  嵌套分支不重复着色）；`{|` 函数输出形态首段函数名着 filter；
- textDocument/definition：`component name="x.htm"` 属性值跳转到组件
  模板（光标落属性值内才触发；闭合标签不误跳；template/include 首
  参数跳转回归无损）；
- 实测：补全六场景、ICU 细分 8 token（含引号内逗号表达式段）、跳转
  五场景全对。

## 语言数据 0.4.0 — 2026-12-06

- 收录引擎 v1.19.0 语法面：新指令 component / slot / embed / debug-bar
  （插件标注）；新过滤器 map / filter / reduce / sort / column /
  plural / constant；for-else 悬停文案修正（v1.18「循环结束标记」旧
  语义 → v1.19 空态分支，与 loop-else / foreach-else 统一）；
- `check-data.mjs` 与引擎一致（指令 55 / 过滤器 39 / is 测试 11），
  e2e 93 用例全绿。

## 0.5.0 — 2026-12-05

- 新增 `textDocument/references`：block 名（继承链内）/ 宏名（全局）/
  include 路径引用查找（tplDir 全量扫描，literal 保护区跳过）。
- codeAction quickfix 扩展：
  - `with` 缺 "=" → 补 "="（主动探测：裸 with 后跟 [/{/结尾触发；
    路径字符串里的 with 不误报）；
  - 交错嵌套（ZTE103 家族）→ 相邻闭合交换（家族校验通过才提供）。
- 新增 `scripts/format.php`：模板格式化 CLI——与 textDocument/formatting
  同一实现（FormattingProvider），支持 `--check`（格式漂移 → exit 1，CI 门禁）
  与 stdin→stdout。
- references 增强：`includeDeclaration=false` 排除光标所在出现点（保守口径）。
- documentLink 惰性解析：tplDir 文件数 > 300 时初始响应只带 `data.rawPath`，
  目标经 `documentLink/resolve` 按需补齐（大目录打开提速）；小目录急切口径
  不变；resolve 幂等（已有 target 原样返回）。
- semanticTokens 新增 `declaration` 修饰符（图例 tokenModifiers）：块/宏定义
  （开标签带 name 属性）的指令名携带该位，主题可对定义/引用差分着色。
- completion 增强：`name="` 值上下文补全——block 补本文档 + extends 链祖先
  块名（覆盖点提示，虚拟文档从内存文本解析第一父级）；macro/call 补
  tplDir 全部宏定义名（属性形态 `name=`，对齐引擎宏语法）。
- 诊断码契约随引擎正名：`code` 输出 ZPTE1xx（引擎 `legacy_code` 字段
  保留 ZTE1xx 过渡）；LS 全链路断言已迁移。
- pull 诊断（LSP 3.17）：`textDocument/diagnostic` 返回 full 报告；
  **opt-in**（`initializationOptions.zpte.pullDiagnostics: true`，默认关）——
  client 12 随能力声明自动注册 pull，与 push 双开在同文档可能重复展示。
- semanticTokens/range：行区间子集（spans 按行相交过滤后编码）。
- 修复：documentLink/inlay/rename 路径参数偏移差一（name 后前导空白被吞）；
  RenameProvider 符号链接路径规范化（macOS /var → /private/var）；
  交错嵌套家族比较斜线口径。

## 0.4.0 — 2026-12-05

- 新增 8 个 LSP 能力（全部零引擎行为变化，纯 server 侧）：
  - `textDocument/documentLink`：include/include_once/template/extends 路径
    可点击（tplDir + 自动补 .htm + 越界防护，与 definition 同一解析实现）；
  - `textDocument/documentHighlight`：块指令同族高亮（开/闭/分支标记）；
  - `textDocument/codeAction`（quickfix）：未闭合块末尾补闭合、
    多余闭合标签删除（独占一行连行删）；
  - `textDocument/formatting`：保守的块结构缩进（指令行按深度重排，
    非指令行/literal/保护区不动），LSP 与 CLI 共用语义；
  - `textDocument/rename` + `prepareRename`：block 名沿继承链改名
    （祖先 + 同链后代），宏名全 tplDir 改名；
  - `workspace/symbol`：tplDir 模板 / block / 宏大纲（query 过滤，上限 500）；
  - `textDocument/signatureHelp`：过滤器签名（前缀命中）+ 指令签名（syntax）；
  - `textDocument/inlayHint`：include 路径自动补 .htm 的解析结果提示。
- e2e：新增 8 组用例（74 项断言全过）。

本项目的版本号独立于 php-template-engine 与 zpte-vscode 演进。

## 0.3.1 — 2026-12-04

- semanticTokens：图例新增标准 `keyword`；`loop` / `foreach` / `custom-loop`
  参数内的 `as`、`template` 参数内的 `with` 输出 keyword token（整词匹配，
  跳过引号字符串）。客户端开启语义着色时，`as`/`with` 与 TextMate 版一致。
- serverInfo.version → 0.3.1。

## 0.3.0 — 2026-12-03

- data/zpte.json：trans 指令条目更新——args 补 locale/two/few/many，
  desc 升级为 CLDR 基数类别六档语义（对齐引擎 ICU 完整复数），
  sample 换 locale 形态
- 说明：结构诊断走 EngineBridge 直连真引擎 validateDetailed——
  引擎 v1.17 的诊断变化（融合/修复）自动对齐，LS 侧无需同步；
  StructureScanner 仅服务文档大纲符号，非诊断路径

## 0.2.0 — 2026-12-01

两个增强，为 VSCode 扩展 LSP client 迁移铺路（业界对齐：引擎 v1.14.0 起
定界符任意可配置；语义着色成为全 IDE 共享能力）。

### 新增

- **定界符 configuration 贯通**：initialize 的 `initializationOptions.zpte.delimiters`
  （logicLeft/logicRight/varLeft/varRight，全部可选，缺省引擎默认值）。
  编译期校验：空串 / 含 NUL 或换行的值拒绝并回退默认（对齐引擎常量守卫
  语义）。贯通点：
  - LanguageData::getContext（补全/悬停的光标上下文判定）改用配置定界符；
  - StructureScanner 重写为定界符感知的完整文档扫描（对齐 zpte-vscode
    scanner.js：分离/同位/包含三种形态消歧、输出形态守卫），折叠与大纲
    同源；扫描时动态读取配置，initialize 覆盖后即时生效；
  - DefinitionProvider 标签定位改用配置定界符（preg 场景外均为字符串查找，
    无需转义；定界符含正则元字符亦安全）；
  - **边界**：诊断不受影响——引擎 `validateDetailed()` 始终用自身
    `ZANDY_TEMPLATE_DELIMITER_*` 常量，诊断结果反映引擎真实配置。
- **textDocument/semanticTokens/full**：capabilities 声明 `semanticTokensProvider`
  （legend + full:true，range 省略）。图例与 zpte-vscode TOKEN_TYPES 严格
  一致：`directive / directiveClose / output / filter / string / comment-literal`，
  tokenModifiers 为空。产出语义（与 client 侧 TextMate 叠加，未被覆盖区域
  保留 TextMate 配色）：
  - 模板注释整体 → comment-literal；
  - 指令名（含闭合 /if）→ directive / directiveClose，参数区引号字符串 → string；
  - 输出体按引号感知的顶层 `|` 分段：值段 → output、过滤器名 → filter、
    段内字符串 → string；
  - literal 保护区内容不产 token（透传；literal 开/闭标签本身正常着色）；
  - delta 编码：候选区间先收集后按偏移排序，按行拆分（多行 token 拆成每行
    一条，UTF-16 列），（行,列）排序编码，同线重叠条目丢弃（增量非负）。

### 测试

- e2e 由 48 断言扩展到 61 断言：semanticTokensProvider 能力断言；默认组合
  语义 token（总数 + 全部行/列/长度/类型精确匹配 + literal 透传 + delta
  解码回绝对偏移）；独立第二 server 实例跑自定义定界符 `[% %]` + `{$ $}`
  （补全 / 悬停 / semanticTokens 全链路断言 + 定界符配置生效日志）；既有
  48 断言全部保持通过（回归）。
- 本机 PHP 8.6 与 docker php:5.6-cli 双端 e2e 全过；check-data.mjs 全绿。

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
