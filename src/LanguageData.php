<?php
/**
 * ZPTE 语言数据视图层（补全 / 悬停 / 结构扫描共享）
 *
 * 职责：
 *   1. 加载 data/zpte.json（唯一数据源），提供指令 / 过滤器 / is 测试的
 *      查询映射表，以及块指令、闭合家族、分支标记等结构信息；
 *   2. 构造悬停 / 补全共用的 Markdown 文档（中英双语，格式对齐
 *      zpte-vscode 扩展的 providers/common.js）；
 *   3. 判定光标所处的语法区域（指令体 / 输出体 / 注释），供补全与悬停使用。
 *
 * 数据漂移由 scripts/check-data.mjs 对照引擎仓库检测，本类不做运行时校验。
 */

class ZpteLsp_LanguageData
{
    /** @var array zpte.json 解析结果 */
    private $data;

    /** @var array 指令名 => 条目 */
    private $directiveMap;
    /** @var array 过滤器名 => 条目 */
    private $filterMap;
    /** @var array is 测试类型 => 条目 */
    private $isTypeMap;
    /** @var array 块指令名 => 闭合标签名（when 以 end-when 闭合，其余为 /名） */
    private $closeFamily;
    /** @var array 分支 / 子块标记指令名列表 */
    private $markerNames;

    /** @var string 逻辑左定界符 */
    private $logicLeft;
    /** @var string 逻辑右定界符 */
    private $logicRight;
    /** @var string 输出左定界符 */
    private $varLeft;
    /** @var string 输出右定界符 */
    private $varRight;
    /** @var array 数据文件给出的默认定界符（校验失败时回退） */
    private $defaultDelimiters;

    /**
     * 构造：加载数据文件
     *
     * @throws RuntimeException 数据文件缺失或非法 JSON 时抛出（入口层捕获后降级退出）
     */
    public function __construct()
    {
        $root = defined('ZPTE_LSP_ROOT') ? ZPTE_LSP_ROOT : dirname(__DIR__);
        $file = $root . '/data/zpte.json';
        if (!is_file($file)) {
            throw new RuntimeException('数据文件不存在：' . $file);
        }
        $raw = file_get_contents($file);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new RuntimeException('数据文件不是合法 JSON：' . $file);
        }
        $this->data = $data;

        $this->directiveMap = array();
        foreach ($this->listOf('directives', 'name') as $item) {
            $this->directiveMap[$item['name']] = $item;
        }
        $this->filterMap = array();
        foreach ($this->listOf('filters', 'name') as $item) {
            $this->filterMap[$item['name']] = $item;
        }
        $this->isTypeMap = array();
        foreach ($this->listOf('isTypes', 'type') as $item) {
            $this->isTypeMap[$item['type']] = $item;
        }

        // 块指令 → 闭合家族（数据 block:true 条目；when 的闭合写法是 end-when）
        $this->closeFamily = array();
        foreach ($this->data['directives'] as $item) {
            if (!empty($item['block']) && isset($item['name'])) {
                $name = $item['name'];
                $this->closeFamily[$name] = ($name === 'when') ? 'end-when' : '/' . $name;
            }
        }
        // 分支 / 子块标记：不参与配对，只作为所在块的子节点入大纲
        $this->markerNames = array(
            'elseif', 'else', 'else-when',
            'loop-else', 'foreach-else', 'for-else',
            'case', 'default', 'break-case', 'break-default',
        );

        // 定界符（数据缺省时回退默认组合；initialize 可经 applyDelimiters 覆盖）
        $this->defaultDelimiters = array(
            'logicLeft' => isset($data['delimiters']['logic'][0]) ? $data['delimiters']['logic'][0] : '<!--{',
            'logicRight' => isset($data['delimiters']['logic'][1]) ? $data['delimiters']['logic'][1] : '}-->',
            'varLeft' => isset($data['delimiters']['output'][0]) ? $data['delimiters']['output'][0] : '{',
            'varRight' => isset($data['delimiters']['output'][1]) ? $data['delimiters']['output'][1] : '}',
        );
        $this->logicLeft = $this->defaultDelimiters['logicLeft'];
        $this->logicRight = $this->defaultDelimiters['logicRight'];
        $this->varLeft = $this->defaultDelimiters['varLeft'];
        $this->varRight = $this->defaultDelimiters['varRight'];
    }

    /**
     * 应用 initialize 传入的定界符配置（全部可选，缺省键保持默认）
     *
     * 编译期校验：空串 / 含 NUL 或换行的值拒绝并回退引擎默认值
     * （对齐引擎 ZANDY_TEMPLATE_DELIMITER_* 常量守卫与 zpte-vscode
     * scanner.getDelimiters 的容错语义）。
     *
     * @param array $delims {logicLeft,logicRight,varLeft,varRight} 任意子集
     * @return void
     */
    public function applyDelimiters($delims)
    {
        if (!is_array($delims)) {
            return;
        }
        foreach (array('logicLeft', 'logicRight', 'varLeft', 'varRight') as $key) {
            if (!array_key_exists($key, $delims) || !is_string($delims[$key])) {
                continue;
            }
            $value = $delims[$key];
            // 非法值：拒绝并回退默认（一次到位，不做部分修正）
            $this->{$key} = $this->isValidDelimiter($value) ? $value : $this->defaultDelimiters[$key];
        }
    }

    /**
     * 定界符合法性：非空且不含 NUL / 换行（不可用作文本标记的字符）
     * @param string $value
     * @return bool
     */
    private function isValidDelimiter($value)
    {
        return $value !== ''
            && strpos($value, "\0") === false
            && strpos($value, "\n") === false
            && strpos($value, "\r") === false;
    }

    /** @return bool 当前定界符是否为默认组合 */
    public function isDefaultDelimiters()
    {
        return $this->logicLeft === $this->defaultDelimiters['logicLeft']
            && $this->logicRight === $this->defaultDelimiters['logicRight']
            && $this->varLeft === $this->defaultDelimiters['varLeft']
            && $this->varRight === $this->defaultDelimiters['varRight'];
    }

    /** @return string 输出左定界符 */
    public function getVarLeft()
    {
        return $this->varLeft;
    }

    /** @return string 输出右定界符 */
    public function getVarRight()
    {
        return $this->varRight;
    }

    /**
     * 按键取列表字段，容错非数组形态
     *
     * @param string $key 数据键名
     * @param string $idField 条目标识字段（仅用于异常信息）
     * @return array 条目列表
     */
    private function listOf($key, $idField)
    {
        if (!isset($this->data[$key]) || !is_array($this->data[$key])) {
            return array();
        }
        $out = array();
        foreach ($this->data[$key] as $item) {
            if (is_array($item) && isset($item[$idField])) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /** @return array 补全触发字符 */
    public function getTriggerCharacters()
    {
        return array('{', '|', ' ', '/', '-');
    }

    /** @return array 全部指令条目（含闭合标签） */
    public function getDirectives()
    {
        return array_values($this->directiveMap);
    }

    /** @return array 全部过滤器条目 */
    public function getFilters()
    {
        return array_values($this->filterMap);
    }

    /** @return array 全部 is 测试条目（按数据顺序） */
    public function getIsTypes()
    {
        return array_values($this->isTypeMap);
    }

    /**
     * 查指令
     * @param string $name 指令名（含 /if 等闭合形态）
     * @return array|null 条目
     */
    public function getDirective($name)
    {
        return isset($this->directiveMap[$name]) ? $this->directiveMap[$name] : null;
    }

    /**
     * 查过滤器
     * @param string $name 过滤器名
     * @return array|null 条目
     */
    public function getFilter($name)
    {
        return isset($this->filterMap[$name]) ? $this->filterMap[$name] : null;
    }

    /**
     * 查 is 测试类型
     * @param string $type 类型名
     * @return array|null 条目
     */
    public function getIsType($type)
    {
        return isset($this->isTypeMap[$type]) ? $this->isTypeMap[$type] : null;
    }

    /** @return bool 名字是否为块指令 */
    public function isBlockDirective($name)
    {
        return isset($this->closeFamily[$name]);
    }

    /** @return string|null 块指令的闭合标签名（非块指令返回 null） */
    public function closeTagOf($name)
    {
        return isset($this->closeFamily[$name]) ? $this->closeFamily[$name] : null;
    }

    /** @return bool 名字是否为分支 / 子块标记 */
    public function isMarkerDirective($name)
    {
        return in_array($name, $this->markerNames, true);
    }

    /**
     * 指令悬停 / 补全文档（Markdown 字符串）
     * @param array $item 指令条目
     * @return string
     */
    public function directiveMarkdown($item)
    {
        $md = '### 指令 `' . $this->inlineCode($item['name']) . "`\n\n";
        $md .= '**中文**　' . $item['desc']['zh'] . "\n\n";
        $md .= '**English**　' . $item['desc']['en'] . "\n\n";
        $md .= '**语法**　`' . $this->inlineCode($item['syntax']) . "`\n\n";
        if (!empty($item['args'])) {
            $md .= '**参数**　`' . $this->inlineCode($item['args']) . "`\n\n";
        }
        $md .= '**来源**　' . $this->sourceLabel(isset($item['plugin']) ? $item['plugin'] : null, 'directive') . "\n\n";
        $md .= "```html\n" . $item['sample'] . "\n```\n";
        return $md;
    }

    /**
     * 过滤器悬停 / 补全文档（Markdown 字符串）
     * @param array $item 过滤器条目
     * @return string
     */
    public function filterMarkdown($item)
    {
        $md = '### 过滤器 `' . $this->inlineCode($item['name']) . "`\n\n";
        $md .= '**中文**　' . $item['desc']['zh'] . "\n\n";
        $md .= '**English**　' . $item['desc']['en'] . "\n\n";
        $md .= '**参数**　' . (!empty($item['args']) ? '`' . $this->inlineCode($item['args']) . '`' : '无参数') . "\n\n";
        $md .= '**来源**　' . $this->sourceLabel(isset($item['plugin']) ? $item['plugin'] : null, 'filter') . "\n\n";
        $md .= "```html\n" . $item['sample'] . "\n```\n";
        return $md;
    }

    /**
     * is 测试类型悬停 / 补全文档（Markdown 字符串）
     * @param array $item is 测试条目
     * @return string
     */
    public function isTypeMarkdown($item)
    {
        $md = '### is 测试 `' . $this->inlineCode($item['type']) . "`\n\n";
        $md .= '**中文**　' . $item['desc']['zh'] . "\n\n";
        $md .= '**English**　' . $item['desc']['en'] . "\n\n";
        $md .= '**等价 PHP**　`' . $this->inlineCode($item['php']) . "`\n\n";
        $md .= '**否定形式**　`$var is not ' . $this->inlineCode($item['type']) . '` → `'
            . $this->inlineCode($this->negatedPhp($item)) . "`\n\n";
        $md .= "```html\n<!--{if \$var is " . $item['type'] . "}-->\n  …\n<!--{/if}-->\n```\n";
        return $md;
    }

    /**
     * is 关键字总览文档（悬停到 is 时展示）
     * @return string
     */
    public function isOverviewMarkdown()
    {
        $md = "### is 测试\n\n";
        $md .= '`$var is <类型>` 在编译期重写为等价的 PHP 判断，运行时零开销；支持 `is not` 否定，'
            . "并可用 `and` / `&&` / `or` / `||` 链式连接（后续项可省略主语）。\n\n";
        $md .= '**可用类型（' . count($this->isTypeMap) . " 种）**\n\n";
        foreach ($this->getIsTypes() as $item) {
            $md .= '- `' . $this->inlineCode($item['type']) . '` → `' . $this->inlineCode($item['php'])
                . '`　' . $item['desc']['zh'] . "\n";
        }
        $md .= "\n```html\n<!--{if \$items is array and is not empty}-->\n  …\n<!--{/if}-->\n```\n";
        return $md;
    }

    /**
     * is 测试的否定形式 PHP 表达式
     * @param array $item is 测试条目
     * @return string
     */
    private function negatedPhp($item)
    {
        if ($item['type'] === 'null') {
            return '$var !== null';
        }
        return '!' . $item['php'];
    }

    /**
     * 转义行内代码中的反引号
     * @param string $text 原始文本
     * @return string
     */
    private function inlineCode($text)
    {
        return str_replace('`', '\\`', (string)$text);
    }

    /**
     * 「来源」说明
     * @param string|null $plugin 插件基名（null 表示内置）
     * @param string $kind 条目类别 directive|filter
     * @return string
     */
    private function sourceLabel($plugin, $kind)
    {
        if (!$plugin) {
            return $kind === 'filter' ? '内置过滤器（plugins/filters.php）' : '内置指令（Template.php）';
        }
        return '按需插件（plugins/' . $plugin . '.php）';
    }

    /** @return string 逻辑左定界符 */
    public function getLogicLeft()
    {
        return $this->logicLeft;
    }

    /** @return string 逻辑右定界符 */
    public function getLogicRight()
    {
        return $this->logicRight;
    }

    /** @return array 原始数据（delimiters 等原样访问） */
    public function getRawData()
    {
        return $this->data;
    }

    /**
     * 判定光标所处的语法区域（对齐 zpte-vscode providers/common.js 的 getContext）
     *
     *   - logic   ：光标位于 <!--{ 与 }--> 之间（指令体，含闭合标签与 is 测试）；
     *   - output  ：光标位于 { 与 } 之间（输出体，按行判定避免误吞 CSS 花括号）；
     *   - comment ：指令体内以 * 开头（模板注释），不提供补全；
     *   - none    ：其余。
     *
     * @param ZpteLsp_TextDoc $doc 文档
     * @param array $position LSP 位置（0 基行 / UTF-16 字符列）
     * @return array{kind:string,bodyStart:int|null,body:string} bodyStart 为指令/输出体起点的字节偏移
     */
    public function getContext($doc, $position)
    {
        $offset = $doc->positionToOffset($position);
        $text = $doc->getText();
        // 只回看有限长度，避免大文件每次全量扫描
        $scanFrom = max(0, $offset - 4000);
        $before = substr($text, $scanFrom, $offset - $scanFrom);

        $logicOpen = strrpos($before, $this->logicLeft);
        $logicClose = strrpos($before, $this->logicRight);

        if ($logicOpen !== false && ($logicClose === false || $logicClose < $logicOpen)) {
            $bodyStart = $scanFrom + $logicOpen + strlen($this->logicLeft);
            // 空白控制修饰符：<!--{-if $a}-->
            if (isset($text[$bodyStart]) && $text[$bodyStart] === '-') {
                $bodyStart += 1;
            }
            $body = substr($text, $bodyStart, $offset - $bodyStart);
            if ($body !== '' && $body[0] === '*') {
                return array('kind' => 'comment', 'bodyStart' => null, 'body' => '');
            }
            return array('kind' => 'logic', 'bodyStart' => $bodyStart, 'body' => $body);
        }

        // 输出体按行判断：花括号输出不会跨行，按行扫描可避免误吞 CSS 的 {prop:value}
        $cursorOffset = $offset;
        $lineStartOffset = $doc->getLineStartOffset($position['line']);
        $prefix = substr($text, $lineStartOffset, $cursorOffset - $lineStartOffset);
        $outputOpen = strrpos($prefix, $this->varLeft);
        $outputClose = strrpos($prefix, $this->varRight);
        if ($outputOpen !== false && ($outputClose === false || $outputClose < $outputOpen)) {
            $bodyStart = $lineStartOffset + $outputOpen + 1;
            $body = substr($text, $bodyStart, $cursorOffset - $bodyStart);
            return array('kind' => 'output', 'bodyStart' => $bodyStart, 'body' => $body);
        }

        return array('kind' => 'none', 'bodyStart' => null, 'body' => '');
    }

    /**
     * 从数据 args 字段推导适合补全占位的短文本（对齐 common.js placeholderFor）
     * @param string $args 参数说明
     * @return string 占位文本（空串表示不插入参数）
     */
    public function placeholderFor($args)
    {
        $args = (string)$args;
        if ($args === '') {
            return '';
        }
        $cut = trim(preg_split('/[（(]/u', $args)[0]);
        if ($cut !== '') {
            // 字符数（UTF-8 感知，无 mbstring 依赖）
            $len = preg_match_all('/./us', $cut, $m);
            if ($len !== false && $len <= 30) {
                return $cut;
            }
        }
        return '';
    }
}
