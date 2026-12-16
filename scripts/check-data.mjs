#!/usr/bin/env node
/**
 * ZPTE 数据漂移检测脚本（zpte-language-server）
 *
 * 作用：从引擎仓库（php-template-engine）提取真实的语言清单，与
 * data/zpte.json（补全 / 悬停的唯一数据源）逐项对比。任何缺失、多余或
 * 来源标注错误都会以非零码退出，供 CI 或提交前钩子拦截漂移。
 *
 * 本脚本改编自 zpte-vscode 仓库 scripts/check-data.mjs，差异仅在路径
 * 解析：数据文件指向本仓库 data/zpte.json，引擎按本仓库同级目录查找。
 *
 * 提取来源：
 *   1. Template.php 的 testTypeNames()            → is 测试类型
 *   2. Template.php 中 registerDirective() 的
 *      $reserved 内置保留清单                      → 内置指令（含闭合标签）
 *   3. Template.php 中 processSingleTestDirective()
 *      的 $funcMap                                 → is 类型的 PHP 映射
 *   4. plugins/<名>.php 的 registerFunction('名')  → 过滤器
 *   5. plugins/<名>.php 的 registerDirective('名') → 插件指令
 *   6. plugins/<名>.php 中以 "\/名" 出现的闭合标签 → 插件指令的闭合形式
 *   7. plugins/<名>.php 中以 "名\\s" 出现的匹配式  → 不经 registerDirective
 *      实现的插件指令（extends / cache / macro / call）
 *   8. plugins/component.php 的 props 类型白名单（$allowedTypes）与保留字
 *      （in_array(strtolower($name), array(…))）  → props 契约数据（types / reserved）
 *   9. plugins/component.php 的 defer 模式白名单、cache 三属性名正则与
 *      name / with 提取函数                       → component / embed 的 attributes 数据
 *
 * 编译期内部指令：插件注册名以 `__zpte_` 开头的是编译器改写产物（消费方
 * block / parent 在组件捕获期由 after 阶段改写为内部指令），用户不书写——
 * 引擎侧提取时忽略，数据侧不得收录（出现该前缀即判漂移）。
 *
 * 插件块闭合标签：内核对每个已注册的插件指令通用支持块形态
 * `<!--{名 …}-->…<!--{/名}-->`（parsePlugins → replaceBlockDirectivesBalanced），
 * 引擎侧无显式注册名；数据按 block:true 收录「/名」闭合条目（服务端扫描器的
 * 指令词汇表），对比时视为引擎隐含项，并校验「块指令 ⇔ 闭合标签」收录一致。
 *
 * 用法：
 *   node scripts/check-data.mjs                 # 默认按 ../php-template-engine 查找引擎
 *   node scripts/check-data.mjs /path/to/engine # 显式指定引擎仓库
 *   ZPTE_ENGINE_DIR=/path/to/engine node scripts/check-data.mjs
 *
 * 退出码：0 = 一致；1 = 数据漂移；2 = 环境/解析错误
 */

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const SERVER_ROOT = path.resolve(HERE, '..');
const DATA_FILE = path.join(SERVER_ROOT, 'data', 'zpte.json');

/** 插件脚手架示例文件：不是语言表面的一部分，检测时排除 */
const EXCLUDED_PLUGIN_FILES = new Set(['skeleton.php']);

/** 编译期内部指令前缀：引擎把消费方 block / parent 改写为该前缀的内部指令，用户不书写 */
const INTERNAL_DIRECTIVE_PREFIX = '__zpte_';

/** 引擎侧被忽略的编译期内部指令（输出摘要用） */
const internalDirectives = [];

/**
 * 是否为编译期内部指令（__zpte_ 前缀）
 * @param {string} name 指令名
 * @returns {boolean}
 */
function isInternalDirective(name) {
  return typeof name === 'string' && name.startsWith(INTERNAL_DIRECTIVE_PREFIX);
}

// 第三方引擎名拦截已移交仓库本地门禁统一承担（tracked 文件全覆盖），脚本不再内置黑名单。数据漂移检测主流程如下：


/** 收集错误信息 */
const errors = [];

/**
 * 记录错误
 * @param {string} message 中文错误说明
 */
function fail(message) {
  errors.push(message);
}

/**
 * 环境错误：立即退出（退出码 2）
 * @param {string} message 中文错误说明
 */
function fatal(message) {
  console.error(`✗ ${message}`);
  process.exit(2);
}

/**
 * 定位引擎仓库
 * @returns {string} 引擎仓库绝对路径
 */
function resolveEngineDir() {
  const candidates = [];
  if (process.argv[2]) {
    candidates.push(process.argv[2]);
  } else if (process.env.ZPTE_ENGINE_DIR) {
    candidates.push(process.env.ZPTE_ENGINE_DIR);
  } else {
    candidates.push(path.resolve(SERVER_ROOT, '..', 'php-template-engine'));
    candidates.push(path.resolve(SERVER_ROOT, 'php-template-engine'));
  }
  for (const candidate of candidates) {
    const dir = path.resolve(candidate);
    if (fs.existsSync(path.join(dir, 'Template.php'))) {
      return dir;
    }
  }
  fatal(
    `找不到引擎仓库（需要包含 Template.php）。已尝试：${candidates
      .map((item) => path.resolve(item))
      .join('、')}\n  请用参数或环境变量 ZPTE_ENGINE_DIR 指定 php-template-engine 目录。`
  );
}

/**
 * 读取 UTF-8 文本
 * @param {string} file 文件路径
 * @returns {string} 文本内容
 */
function readText(file) {
  return fs.readFileSync(file, 'utf8');
}

/**
 * 从 PHP 数组字面量片段中提取单引号字符串元素
 * @param {string} body 数组体（不含 array( 与 )）
 * @returns {string[]} 元素列表
 */
function singleQuotedItems(body) {
  return [...body.matchAll(/'([^']*)'/g)].map((match) => match[1]);
}

/**
 * 抓取 PHP 数组字面量体
 * @param {string} source 源码
 * @param {RegExp} pattern 带一个捕获组的正则
 * @param {string} label 用于报错的定位说明
 * @param {string} fileLabel 源码所在文件（报错定位用，缺省 Template.php）
 * @returns {string} 数组体
 */
function extractArrayBody(source, pattern, label, fileLabel = 'Template.php') {
  const match = pattern.exec(source);
  if (!match) {
    fatal(`无法在 ${fileLabel} 中定位${label}——引擎源码结构可能已变更，请更新本脚本的正则。`);
  }
  return match[1];
}

/**
 * 设置集合差异对比
 * @param {string} label 分组名
 * @param {Set<string>} expected 引擎侧集合
 * @param {Set<string>} actual 数据侧集合
 */
function compareSets(label, expected, actual) {
  const missing = [...expected].filter((name) => !actual.has(name)).sort();
  const extra = [...actual].filter((name) => !expected.has(name)).sort();
  if (missing.length > 0) {
    fail(`${label}缺少 ${missing.length} 项：${missing.join('、')}`);
  }
  if (extra.length > 0) {
    fail(`${label}多出 ${extra.length} 项（引擎已无此名）：${extra.join('、')}`);
  }
}

const engineDir = resolveEngineDir();
const templateFile = path.join(engineDir, 'Template.php');
const pluginsDir = path.join(engineDir, 'plugins');
if (!fs.existsSync(pluginsDir)) {
  fatal(`引擎仓库缺少 plugins 目录：${pluginsDir}`);
}
if (!fs.existsSync(DATA_FILE)) {
  fatal(`服务缺少数据文件：${DATA_FILE}`);
}

const templateSource = readText(templateFile);
const rawData = readText(DATA_FILE);

let data;
try {
  data = JSON.parse(rawData);
} catch (error) {
  fatal(`data/zpte.json 不是合法 JSON：${error.message}`);
}

/* ------------------------------ 引擎侧提取 ------------------------------ */

// is 测试类型
const testTypeBody = extractArrayBody(
  templateSource,
  /function\s+testTypeNames\s*\(\s*\)\s*\{[\s\S]*?return\s+array\s*\(([\s\S]*?)\)\s*;/,
  ' testTypeNames() 的返回数组'
);
const expectedIsTypes = new Set(singleQuotedItems(testTypeBody));

// is 类型的 PHP 映射（null 为严格比较特例）
const funcMapBody = extractArrayBody(
  templateSource,
  /\$funcMap\s*=\s*array\s*\(([\s\S]*?)\)\s*;/,
  ' processSingleTestDirective() 的 $funcMap'
);
const funcMap = new Map();
for (const match of funcMapBody.matchAll(/'([^']+)'\s*=>\s*'([^']+)'/g)) {
  funcMap.set(match[1], match[2]);
}

// 内置指令保留清单（含闭合标签）
const reservedBody = extractArrayBody(
  templateSource,
  /\$reserved\s*=\s*array\s*\(([\s\S]*?)\)\s*;/,
  ' registerDirective() 的 $reserved 内置保留清单'
);
const coreDirectives = singleQuotedItems(reservedBody);

// 插件注册名
const pluginFiles = fs
  .readdirSync(pluginsDir)
  .filter((name) => name.endsWith('.php') && !EXCLUDED_PLUGIN_FILES.has(name))
  .sort();

/** @type {Map<string, Set<string>>} 指令名 → 来源（core 或插件基名） */
const expectedDirectives = new Map();
/** @type {Map<string, Set<string>>} 过滤器名 → 插件基名 */
const expectedFilters = new Map();

/**
 * 记录来源
 * @param {Map<string, Set<string>>} map 目标映射
 * @param {string} name 名称
 * @param {string} source 来源
 */
function addSource(map, name, source) {
  if (!map.has(name)) {
    map.set(name, new Set());
  }
  map.get(name).add(source);
}

for (const name of coreDirectives) {
  addSource(expectedDirectives, name, 'core');
}

for (const file of pluginFiles) {
  const base = file.replace(/\.php$/, '');
  const source = readText(path.join(pluginsDir, file));
  // 插件指令（registerDirective 注册）
  for (const match of source.matchAll(/registerDirective\(\s*'([^']+)'/g)) {
    if (isInternalDirective(match[1])) {
      internalDirectives.push(match[1]); // 编译期内部指令：用户不书写，不入清单
      continue;
    }
    addSource(expectedDirectives, match[1], base);
  }
  // 插件指令的闭合标签（源码中以 "\/名" 出现）
  for (const match of source.matchAll(/\\\\\/([a-z][a-z0-9-]*)/g)) {
    addSource(expectedDirectives, `/${match[1]}`, base);
  }
  // 未经 registerDirective 的插件指令（源码中以 "名\\s" 匹配）
  for (const match of source.matchAll(/"([a-z][a-z0-9-]*)\\\\s/g)) {
    addSource(expectedDirectives, match[1], base);
  }
  // 过滤器（registerFunction 注册）
  for (const match of source.matchAll(/registerFunction\(\s*'([^']+)'/g)) {
    addSource(expectedFilters, match[1], base);
  }
}

// 引擎共享实现中的插件指令（F-02 重构：extends 的首行匹配由插件的
// "extends\\s" 字面量改为 Template.php 的 matchLeadingExtends()，按调用
// 归属把 extends 标注为 template-inheritance 插件指令）
const mleIndex = templateSource.indexOf('function matchLeadingExtends');
if (mleIndex !== -1) {
  const segment = templateSource.slice(mleIndex, mleIndex + 1200);
  if (/\/\^extends\\s/.test(segment)) {
    addSource(expectedDirectives, 'extends', 'template-inheritance');
  }
}

/* ------------------------- 组件插件（props 契约 / 组件属性） ------------------------- */

// plugins/component.php：props 契约白名单与组件功能属性——数据侧结构化字段的对照源
// （引擎无该插件时不做比对：component / embed / props 届时会以「多出」被集合对比拦截）
const componentPluginFile = path.join(pluginsDir, 'component.php');
const hasComponentPlugin = fs.existsSync(componentPluginFile);

/** @type {Set<string>} props 类型白名单 */
let expectedPropTypes = new Set();
/** @type {Set<string>} props 保留字 */
let expectedPropsReserved = new Set();
/** @type {Set<string>} defer 模式白名单 */
let expectedDeferModes = new Set();
/** @type {Set<string>} 引擎识别的组件功能属性名 */
let expectedComponentAttrs = new Set();

if (hasComponentPlugin) {
  const componentSource = readText(componentPluginFile);

  expectedPropTypes = new Set(
    singleQuotedItems(
      extractArrayBody(
        componentSource,
        /\$allowedTypes\s*=\s*array\s*\(([\s\S]*?)\)\s*;/,
        ' props 类型白名单 $allowedTypes',
        'plugins/component.php'
      )
    )
  );

  // 保留字清单在源码中出现多处（props 指令处理器 / 契约解析），取并集；
  // 仅收标识符形态的词表（排除同形的布尔字面量清单 '1' / 'true' / 'yes'…）
  for (const match of componentSource.matchAll(
    /in_array\(\s*strtolower\(\$\w+\)\s*,\s*array\(([^)]*)\)\s*,\s*true\s*\)/g
  )) {
    const words = singleQuotedItems(match[1]);
    if (words.length > 0 && words.every((word) => /^[A-Za-z_][A-Za-z0-9_]*$/.test(word))) {
      for (const word of words) {
        expectedPropsReserved.add(word);
      }
    }
  }
  if (expectedPropsReserved.size === 0) {
    fatal('无法在 plugins/component.php 中定位 props 保留字清单——引擎源码结构可能已变更，请更新本脚本的正则。');
  }

  const deferModeMatch = /in_array\(\s*\$mode\s*,\s*array\(([^)]*)\)\s*,\s*true\s*\)/.exec(componentSource);
  if (!deferModeMatch) {
    fatal('无法在 plugins/component.php 中定位 defer 模式白名单——引擎源码结构可能已变更，请更新本脚本的正则。');
  }
  expectedDeferModes = new Set(singleQuotedItems(deferModeMatch[1]));

  // cache 三属性名：顶层引号感知提取正则 \G(cache-key|cache-tags|cache)\s*= 的首组
  const cacheAttrMatch = /\\G\(([^)]+)\)\\s\*=/.exec(componentSource);
  if (!cacheAttrMatch) {
    fatal('无法在 plugins/component.php 中定位 cache 属性名正则——引擎源码结构可能已变更，请更新本脚本的正则。');
  }
  for (const attr of cacheAttrMatch[1].split('|')) {
    expectedComponentAttrs.add(attr.trim());
  }
  if (/function zpte_component_parse_name\(/.test(componentSource)) {
    expectedComponentAttrs.add('name');
  }
  if (/function zpte_component_extract_with\(/.test(componentSource)) {
    expectedComponentAttrs.add('with');
  }
  if (/function zpte_component_extract_defer_spec\(/.test(componentSource)) {
    expectedComponentAttrs.add('defer');
  }
}

/* ------------------------------ 数据侧校验 ------------------------------ */

const directives = Array.isArray(data.directives) ? data.directives : [];
const filters = Array.isArray(data.filters) ? data.filters : [];
const isTypes = Array.isArray(data.isTypes) ? data.isTypes : [];

if (directives.length === 0) fail('data.directives 为空');
if (filters.length === 0) fail('data.filters 为空');
if (isTypes.length === 0) fail('data.isTypes 为空');

// 必填字段
for (const item of directives) {
  if (!item || typeof item.name !== 'string') {
    fail('directives 中存在缺少 name 的条目');
    continue;
  }
  if (!item.desc || !item.desc.zh || !item.desc.en) {
    fail(`指令 ${item.name} 缺少中英双语描述（desc.zh / desc.en）`);
  }
  if (
    Object.prototype.hasOwnProperty.call(item, 'aliasOf') &&
    Object.prototype.hasOwnProperty.call(item, 'attributes')
  ) {
    fail(`指令 ${item.name} 不得同时声明 aliasOf 与自带 attributes（别名属性表会被静默忽略）`);
  }
  if (typeof item.syntax !== 'string' || item.syntax === '') {
    fail(`指令 ${item.name} 缺少 syntax`);
  }
  if (typeof item.sample !== 'string' || item.sample === '') {
    fail(`指令 ${item.name} 缺少 sample`);
  }
  if (typeof item.block !== 'boolean') {
    fail(`指令 ${item.name} 缺少 block 布尔标记`);
  }
  if (!(item.plugin === null || typeof item.plugin === 'string')) {
    fail(`指令 ${item.name} 的 plugin 字段应为 null 或字符串`);
  }
}

for (const item of filters) {
  if (!item || typeof item.name !== 'string') {
    fail('filters 中存在缺少 name 的条目');
    continue;
  }
  if (!item.desc || !item.desc.zh || !item.desc.en) {
    fail(`过滤器 ${item.name} 缺少中英双语描述（desc.zh / desc.en）`);
  }
  if (typeof item.args !== 'string') {
    fail(`过滤器 ${item.name} 的 args 应为字符串（无参数用空串）`);
  }
  if (typeof item.sample !== 'string' || item.sample === '') {
    fail(`过滤器 ${item.name} 缺少 sample`);
  }
  if (!(item.plugin === null || typeof item.plugin === 'string')) {
    fail(`过滤器 ${item.name} 的 plugin 字段应为 null 或字符串`);
  }
}

for (const item of isTypes) {
  if (!item || typeof item.type !== 'string') {
    fail('isTypes 中存在缺少 type 的条目');
    continue;
  }
  if (!item.desc || !item.desc.zh || !item.desc.en) {
    fail(`is 测试 ${item.type} 缺少中英双语描述（desc.zh / desc.en）`);
  }
  if (typeof item.php !== 'string' || item.php === '') {
    fail(`is 测试 ${item.type} 缺少 php 映射`);
  }
}

// 第三方引擎名禁用：由仓库本地门禁统一拦截（tracked 文件全覆盖），此处不再重复

// 指令集合对比。
// 插件指令的块形态闭合标签（/名）由内核在 parsePlugins 中对每个已注册指令通用配对
// （replaceBlockDirectivesBalanced），引擎侧无显式注册名：数据按 block:true 收录，
// 对比时视为引擎隐含项——其余数据侧多出的名字仍按漂移拦截。
if (
  !/foreach\s*\(\s*\$plugins\['directives'\]\s+as\s+\$\w+\s*=>\s*\$\w+\s*\)[\s\S]{0,600}?replaceBlockDirectivesBalanced\(/.test(
    templateSource
  )
) {
  fatal(
    '无法在 Template.php 中定位 parsePlugins 对插件指令的通用块级配对（replaceBlockDirectivesBalanced）——引擎源码结构可能已变更，请更新本脚本的正则。'
  );
}

/**
 * 是否为引擎隐含的插件块闭合标签：形如「/名」，引擎侧无该显式名，且「名」是
 * 引擎注册的非内置指令（内置保留清单 / 插件源码里已有显式闭合名的照常参与对比）
 * @param {string} name 指令名
 * @returns {boolean}
 */
function isImpliedCloseTag(name) {
  if (typeof name !== 'string' || name[0] !== '/' || expectedDirectives.has(name)) {
    return false;
  }
  const sources = expectedDirectives.get(name.slice(1));
  return Boolean(sources) && !sources.has('core');
}

const dataDirectiveNames = new Set(directives.map((item) => item.name));
const impliedCloseTags = new Set([...dataDirectiveNames].filter(isImpliedCloseTag));
compareSets(
  '指令',
  new Set(expectedDirectives.keys()),
  new Set([...dataDirectiveNames].filter((name) => !impliedCloseTags.has(name)))
);

// 过滤器集合对比
const dataFilterNames = new Set(filters.map((item) => item.name));
compareSets('过滤器', new Set(expectedFilters.keys()), dataFilterNames);

// is 类型集合对比
const dataIsTypeNames = new Set(isTypes.map((item) => item.type));
compareSets('is 测试', expectedIsTypes, dataIsTypeNames);

// 来源标注比对
for (const item of directives) {
  const sources = expectedDirectives.get(item.name);
  if (!sources) continue;
  if (sources.has('core')) {
    if (item.plugin !== null) {
      fail(`指令 ${item.name} 属于内置指令，plugin 应为 null（当前为 ${JSON.stringify(item.plugin)}）`);
    }
  } else if (!sources.has(item.plugin)) {
    fail(
      `指令 ${item.name} 的来源标注错误：插件实际文件为 ${[...sources].join('、')}.php，数据标注为 ${JSON.stringify(
        item.plugin
      )}`
    );
  }
}

for (const item of filters) {
  const sources = expectedFilters.get(item.name);
  if (!sources) continue;
  if (item.plugin === null) {
    if (!sources.has('filters')) {
      fail(`过滤器 ${item.name} 标注为内置（plugin: null），但引擎中仅由 ${[...sources].join('、')}.php 注册`);
    }
  } else if (!sources.has(item.plugin)) {
    fail(
      `过滤器 ${item.name} 的来源标注错误：插件实际文件为 ${[...sources].join('、')}.php，数据标注为 ${JSON.stringify(
        item.plugin
      )}`
    );
  }
}

// is 类型的 PHP 映射比对（null 为 === 特例）
for (const item of isTypes) {
  if (!expectedIsTypes.has(item.type)) continue;
  const expectedPhp = item.type === 'null' ? '$var === null' : maybeFunc(item.type);
  if (expectedPhp === null) {
    fail(`is 测试 ${item.type} 在 Template.php 的 $funcMap 中没有映射，无法核对 php 字段`);
    continue;
  }
  if (item.php !== expectedPhp) {
    fail(`is 测试 ${item.type} 的 php 映射不一致：引擎为 ${expectedPhp}，数据为 ${item.php}`);
  }
}

/**
 * 由 $funcMap 推导 is 类型的 PHP 表达式
 * @param {string} type 测试类型
 * @returns {string|null} 表达式模板
 */
function maybeFunc(type) {
  const fn = funcMap.get(type);
  return fn ? `${fn}($var)` : null;
}

/* ------------------------- 指令结构数据（闭合标签 / 组件属性 / props 契约） ------------------------- */

// 编译期内部指令不得作为用户语法收录
for (const item of directives) {
  if (item && isInternalDirective(item.name)) {
    fail(`指令 ${item.name} 为编译期内部指令（${INTERNAL_DIRECTIVE_PREFIX} 前缀），不得作为用户语法收录`);
  }
}

// 块指令闭合标签收录一致性（服务端扫描器以数据为指令词汇表：块配对 / 折叠 / 大纲 /
// quickfix / 着色都依赖闭合标签在表内）：
//   block:true 的指令须收录闭合标签（when 的闭合写法为 end-when）；
//   闭合标签条目须对应 block:true 的同名开标签，plugin 标注与开标签一致，自身非块。
const directivesByName = new Map(
  directives.filter((item) => item && typeof item.name === 'string').map((item) => [item.name, item])
);
for (const item of directivesByName.values()) {
  if (item.name[0] === '/') {
    const open = directivesByName.get(item.name.slice(1));
    if (!open) {
      fail(`指令 ${item.name} 为闭合标签，但数据中无对应的开标签 ${item.name.slice(1)}`);
    } else if (open.block !== true) {
      fail(`指令 ${item.name} 为闭合标签，但 ${open.name} 未标记 block:true`);
    } else if (item.plugin !== open.plugin) {
      fail(`指令 ${item.name} 的 plugin 标注应与 ${open.name} 一致（当前为 ${JSON.stringify(item.plugin)}）`);
    }
    if (item.block === true) {
      fail(`指令 ${item.name} 为闭合标签，block 应为 false`);
    }
    continue;
  }
  if (item.block === true) {
    const closer = item.name === 'when' ? 'end-when' : '/' + item.name;
    if (!directivesByName.has(closer)) {
      fail(`指令 ${item.name} 为块指令（block:true），但缺少闭合标签 ${closer}`);
    }
  }
}

/**
 * 取指令条目
 * @param {string} name 指令名
 * @returns {object|undefined}
 */
function directiveNamed(name) {
  return directives.find((item) => item && item.name === name);
}

/**
 * 解析指令条目的属性清单（经 aliasOf 解引用；结构非法时记录漂移并返回 null）
 * @param {object} entry 指令条目
 * @returns {object[]|null}
 */
function attributesOf(entry) {
  let target = entry;
  if (entry.aliasOf !== undefined) {
    const aliasTarget = typeof entry.aliasOf === 'string' ? directiveNamed(entry.aliasOf) : undefined;
    if (!aliasTarget || aliasTarget.aliasOf !== undefined) {
      fail(`指令 ${entry.name} 的 aliasOf 应指向数据中一个非别名的指令（当前为 ${JSON.stringify(entry.aliasOf)}）`);
      return null;
    }
    target = aliasTarget;
  }
  if (!Array.isArray(target.attributes) || target.attributes.length === 0) {
    fail(`指令 ${target.name} 缺少 attributes 数据（组件属性补全的唯一数据源）`);
    return null;
  }
  return target.attributes;
}

/**
 * 校验属性条目结构（name / args / 中英描述 / 可选取值）
 * @param {string} owner 所属指令名
 * @param {object[]} attributes 属性清单
 * @returns {Set<string>} 属性名集合
 */
function validateAttributes(owner, attributes) {
  const names = new Set();
  for (const attr of attributes) {
    if (!attr || typeof attr.name !== 'string' || !/^[a-z][a-z0-9-]*$/.test(attr.name)) {
      fail(`指令 ${owner} 的 attributes 中存在非法属性名（应为小写字母开头的 kebab 词）：${JSON.stringify(attr)}`);
      continue;
    }
    if (names.has(attr.name)) {
      fail(`指令 ${owner} 的 attributes 重复声明属性 ${attr.name}`);
    }
    names.add(attr.name);
    if (typeof attr.args !== 'string') {
      fail(`指令 ${owner} 的组件属性 ${attr.name} 缺少 args（无取值用空串）`);
    }
    if (!attr.desc || !attr.desc.zh || !attr.desc.en) {
      fail(`指令 ${owner} 的组件属性 ${attr.name} 缺少中英双语描述（desc.zh / desc.en）`);
    }
    if (attr.values === undefined) {
      continue;
    }
    if (!Array.isArray(attr.values) || attr.values.length === 0) {
      fail(`指令 ${owner} 的组件属性 ${attr.name} 的 values 应为非空数组`);
      continue;
    }
    const values = new Set();
    for (const option of attr.values) {
      if (!option || typeof option.value !== 'string' || option.value === '') {
        fail(`指令 ${owner} 的组件属性 ${attr.name} 的 values 中存在缺少 value 的条目`);
        continue;
      }
      if (values.has(option.value)) {
        fail(`指令 ${owner} 的组件属性 ${attr.name} 的取值重复：${option.value}`);
      }
      values.add(option.value);
      if (!option.desc || !option.desc.zh || !option.desc.en) {
        fail(`指令 ${owner} 的组件属性 ${attr.name} 的取值 ${option.value} 缺少中英双语描述（desc.zh / desc.en）`);
      }
    }
  }
  return names;
}

/**
 * 校验字符串清单字段（非空数组的非空字符串，重复即漂移）
 * @param {unknown} value 字段值
 * @param {string} owner 所属指令名
 * @param {string} field 字段名
 * @returns {Set<string>|null}
 */
function stringList(value, owner, field) {
  if (!Array.isArray(value) || value.length === 0) {
    fail(`指令 ${owner} 缺少 ${field} 数据（应为非空字符串数组）`);
    return null;
  }
  const out = new Set();
  for (const item of value) {
    if (typeof item !== 'string' || item === '') {
      fail(`指令 ${owner} 的 ${field} 中存在非法条目：${JSON.stringify(item)}`);
      continue;
    }
    if (out.has(item)) {
      fail(`指令 ${owner} 的 ${field} 重复：${item}`);
    }
    out.add(item);
  }
  return out;
}

const componentEntry = directiveNamed('component');
const embedEntry = directiveNamed('embed');
const propsEntry = directiveNamed('props');

/** 摘要计数（输出用） */
let dataComponentAttrCount = 0;
let dataDeferModeCount = 0;
let dataPropTypeCount = 0;

if (componentEntry) {
  const attributes = attributesOf(componentEntry);
  if (attributes !== null) {
    const attrNames = validateAttributes('component', attributes);
    dataComponentAttrCount = attrNames.size;
    if (hasComponentPlugin) {
      compareSets('指令 component 的组件属性', expectedComponentAttrs, attrNames);
      const deferAttr = attributes.find((attr) => attr && attr.name === 'defer');
      if (deferAttr && Array.isArray(deferAttr.values)) {
        const deferModes = new Set(
          deferAttr.values.filter((option) => option && typeof option.value === 'string').map((option) => option.value)
        );
        dataDeferModeCount = deferModes.size;
        compareSets('指令 component 的 defer 模式', expectedDeferModes, deferModes);
      } else if (deferAttr) {
        fail('指令 component 的组件属性 defer 缺少 values（defer 取值补全的数据源，应列出引擎白名单各模式）');
      }
    }
  }
}

if (embedEntry) {
  // 同义指令：经 aliasOf 引用 component 的属性清单，或自带与 component 完全一致的清单
  const embedAttributes = attributesOf(embedEntry);
  if (embedAttributes !== null) {
    validateAttributes('embed', embedAttributes);
    const componentAttributes = componentEntry ? attributesOf(componentEntry) : null;
    if (
      componentAttributes !== null &&
      JSON.stringify(embedAttributes) !== JSON.stringify(componentAttributes)
    ) {
      fail('指令 embed 与 component 的属性数据不一致（同义指令须经 aliasOf 引用或保持完全一致）');
    }
  }
}

if (propsEntry && hasComponentPlugin && expectedDirectives.has('props')) {
  if (propsEntry.block !== false) {
    fail('指令 props 应为单行声明指令（block 应为 false）');
  }
  const propTypes = stringList(propsEntry.types, 'props', 'types');
  const propsReserved = stringList(propsEntry.reserved, 'props', 'reserved');
  if (propTypes !== null && propsReserved !== null) {
    dataPropTypeCount = propTypes.size;
    if (propTypes.has('required')) {
      fail('指令 props 的 types 不应包含 required（必填修饰，不是类型）');
    }
    for (const word of propsReserved) {
      if (propTypes.has(word)) {
        fail(`指令 props 的 types 与 reserved 不应有交集：${word}`);
      }
    }
    compareSets('指令 props 的类型', expectedPropTypes, propTypes);
    compareSets('指令 props 的保留字', expectedPropsReserved, propsReserved);
  }
}

/* ------------------------------ 输出结果 ------------------------------ */

const directiveErrors = errors.filter((item) => item.startsWith('指令'));
const filterErrors = errors.filter((item) => item.startsWith('过滤器'));
const isTypeErrors = errors.filter((item) => item.startsWith('is 测试'));
const otherErrors = errors.filter(
  (item) =>
    !item.startsWith('指令') && !item.startsWith('过滤器') && !item.startsWith('is 测试')
);

console.log('ZPTE 数据漂移检测（zpte-language-server）');
console.log(`  引擎仓库：${engineDir}`);
console.log(`  数据文件：${DATA_FILE}`);
console.log(`  插件文件：${pluginFiles.length} 个（已排除脚手架：${[...EXCLUDED_PLUGIN_FILES].join('、') || '无'}）`);
console.log('');
console.log(
  `  指令：引擎 ${expectedDirectives.size} / 数据 ${dataDirectiveNames.size - impliedCloseTags.size} + 隐含闭合 ${impliedCloseTags.size}（总计 ${dataDirectiveNames.size}）`
);
if (impliedCloseTags.size > 0) {
  console.log(`  闭合标签：数据按块指令收录 ${impliedCloseTags.size} 项引擎隐含的插件块闭合标签（${[...impliedCloseTags].sort().join('、')}）`);
}
console.log(`  过滤器：引擎 ${expectedFilters.size} 项 / 数据 ${dataFilterNames.size} 项`);
console.log(`  is 测试：引擎 ${expectedIsTypes.size} 项 / 数据 ${dataIsTypeNames.size} 项`);
if (internalDirectives.length > 0) {
  console.log(`  内部指令：引擎侧已忽略 ${internalDirectives.length} 项（${[...new Set(internalDirectives)].join('、')}）`);
}
if (hasComponentPlugin) {
  console.log(
    `  组件属性：引擎 ${expectedComponentAttrs.size} 项 / 数据 ${dataComponentAttrCount} 项；` +
      `defer 模式：引擎 ${expectedDeferModes.size} 种 / 数据 ${dataDeferModeCount} 种；` +
      `props 类型：引擎 ${expectedPropTypes.size} 种 / 数据 ${dataPropTypeCount} 种；` +
      `props 保留字：${[...expectedPropsReserved].join(' / ')}`
  );
}
console.log('');

if (errors.length === 0) {
  console.log(`✓ 数据与引擎一致（指令 ${dataDirectiveNames.size} / 过滤器 ${dataFilterNames.size} / is 测试 ${dataIsTypeNames.size}）。`);
  process.exit(0);
}

if (directiveErrors.length > 0) {
  console.log('指令问题：');
  for (const item of directiveErrors) console.log(`  - ${item}`);
}
if (filterErrors.length > 0) {
  console.log('过滤器问题：');
  for (const item of filterErrors) console.log(`  - ${item}`);
}
if (isTypeErrors.length > 0) {
  console.log('is 测试问题：');
  for (const item of isTypeErrors) console.log(`  - ${item}`);
}
if (otherErrors.length > 0) {
  console.log('其他问题：');
  for (const item of otherErrors) console.log(`  - ${item}`);
}

console.log('');
console.log(`✗ 检测到 ${errors.length} 处漂移，请同步 data/zpte.json 与引擎仓库。`);
process.exit(1);
