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

/** 数据中禁止出现的第三方引擎名（描述面向 ZPTE 用户，不应攀附他者） */
const FORBIDDEN_ENGINE_NAMES = [
  'twig',
  'smarty',
  'blade',
  'laravel',
  'jinja',
  'handlebars',
  'mustache',
  'django',
];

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
 * @returns {string} 数组体
 */
function extractArrayBody(source, pattern, label) {
  const match = pattern.exec(source);
  if (!match) {
    fatal(`无法在 Template.php 中定位${label}——引擎源码结构可能已变更，请更新本脚本的正则。`);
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

// 第三方引擎名禁用
const lowerData = rawData.toLowerCase();
for (const name of FORBIDDEN_ENGINE_NAMES) {
  if (lowerData.includes(name)) {
    fail(`data/zpte.json 出现第三方引擎名「${name}」，描述应只谈 ZPTE 自身语义`);
  }
}

// 指令集合对比
const dataDirectiveNames = new Set(directives.map((item) => item.name));
compareSets('指令', new Set(expectedDirectives.keys()), dataDirectiveNames);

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
console.log(`  指令：引擎 ${expectedDirectives.size} 项 / 数据 ${dataDirectiveNames.size} 项`);
console.log(`  过滤器：引擎 ${expectedFilters.size} 项 / 数据 ${dataFilterNames.size} 项`);
console.log(`  is 测试：引擎 ${expectedIsTypes.size} 项 / 数据 ${dataIsTypeNames.size} 项`);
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
