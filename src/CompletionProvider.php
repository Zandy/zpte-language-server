<?php
/**
 * textDocument/completion（指令 / 过滤器 / is 测试 / 组件属性 / props 类型）
 *
 * 触发上下文（触发字符 { | 空格 / -，按默认定界符设计）：
 *   - `<!--{` 后            → 指令名（含闭合标签）；开启项优先，闭合项靠后；
 *   - 指令体内 `is [not] ` 后 → is 测试类型（未输入类型时附 not 否定提示）；
 *   - `{$var|` 后           → 过滤器（内置优先，插件过滤器靠后）；
 *   - component / embed 标签内 → 组件属性名（name / with / cache / cache-key /
 *     cache-tags / defer，取自 data/zpte.json 的 attributes）；defer="…" 取值处 →
 *     四模式（append / script / event / esi）；
 *   - props 声明的「属性名:」或「|」之后 → 类型白名单与 required 修饰。
 *
 * 数据源 data/zpte.json；文档格式对齐 zpte-vscode providers/completion.js。
 * 部分输入的名称通过 textEdit 提供替换区间，保证前缀覆盖。
 */

class ZpteLsp_CompletionProvider
{
    /** @var ZpteLsp_LanguageData */
    private $data;
    /** @var ZpteLsp_StructureScanner|null 结构扫描器（initialize 注入） */
    private $scanner;
    /** @var string 模板根目录（空串 = 未配置，仅本文件块名可补） */
    private $tplDir;
    /** @var ZpteLsp_DefinitionProvider|null extends 链解析（initialize 注入） */
    private $definition;

    /**
     * @param ZpteLsp_LanguageData $data 语言数据
     */
    public function __construct($data)
    {
        $this->data = $data;
    }

    /**
     * initialize 注入协作者（tplDir/definition 此时才就绪）
     *
     * @param ZpteLsp_StructureScanner $scanner 结构扫描器
     * @param string $tplDir 模板根目录
     * @param ZpteLsp_DefinitionProvider $definition 路径解析
     * @return void
     */
    public function configure($scanner, $tplDir, $definition)
    {
        $this->scanner = $scanner;
        $this->tplDir = rtrim((string)$tplDir, "/\\");
        $this->definition = $definition;
    }

    /**
     * 计算补全项
     *
     * @param ZpteLsp_TextDoc $doc 文档
     * @param array $position LSP 位置
     * @return array|null CompletionItem 数组（上下文不匹配时为空数组，无文档时 null）
     */
    public function complete($doc, $position)
    {
        // name=" 值上下文优先于 getContext 判定（引号内光标不一定落在
        // logic 上下文；该探测自持扫描，与 getContext 独立）
        $items = $this->nameAttrItems($doc, $position);
        if (count($items) > 0) {
            return $items;
        }
        // 组件属性 / props 契约上下文（component / embed 的属性名与 defer 取值、
        // props 的类型修饰）
        $items = $this->directiveAttrItems($doc, $position);
        if (count($items) > 0) {
            return $items;
        }
        $context = $this->data->getContext($doc, $position);
        if ($context['kind'] === 'logic') {
            $items = $this->isTypeItems($doc, $position, $context['body']);
            if (count($items) > 0) {
                return $items;
            }
            return $this->directiveItems($doc, $position, $context['body'], $context['bodyStart']);
        }
        if ($context['kind'] === 'output') {
            $body = $context['body'];
            // v1.19：ICU 块形态（$expr, op, 分支）——完整形态（类别）优先，
            // 前缀形态（操作关键字）次之
            if (preg_match('/^\$[^,}]*,\s*(?:plural|select)\s*,\s*(?:offset\s*:\s*-?[0-9]+\s*)?([=A-Za-z0-9]*)$/i', $body, $icuSel) === 1) {
                return $this->icuSelectorItems($doc, $position, $body, $icuSel[1]);
            }
            if (preg_match('/^\$[^,}]*,\s*([A-Za-z]*)$/', $body, $icuOp) === 1) {
                return $this->icuOperationItems($doc, $position, $body, $icuOp[1]);
            }
            // v1.19：{| 函数输出形态（| 开头）——函数段补全 + 链式过滤器
            //（仅当已含第二个 | 进入链段时才触发过滤器补全，{|con 不出过滤器噪音）
            if (preg_match('/^\|/', $body) === 1) {
                $items = $this->funcOutputItems($doc, $position, $body, $context['bodyStart']);
                if (substr_count($body, '|') >= 2) {
                    $items = array_merge($items, $this->filterItems($doc, $position, substr($body, strpos($body, '|', 1)), $context['bodyStart']));
                }
                return $items;
            }
            return $this->filterItems($doc, $position, $body, $context['bodyStart']);
        }
        return array();
    }

    /**
     * 指令名补全（含闭合标签）
     *
     * @param ZpteLsp_TextDoc $doc 文档
     * @param array $position 光标位置
     * @param string $body 指令体（左定界符之后到光标）
     * @param int $bodyStart 指令体起始字节偏移
     * @return array
     */
    private function directiveItems($doc, $position, $body, $bodyStart)
    {
        // 指令体仍是「空白 + 名称（可只输入 /）」时才补全，避免覆盖已写好的参数
        if (!preg_match('/^(\s*)(\/|[A-Za-z][A-Za-z0-9_-]*|\/[A-Za-z][A-Za-z0-9_-]*)?$/', $body, $m)) {
            return array();
        }
        $nameStartOffset = $bodyStart + strlen($m[1]);
        $replaceRange = array(
            'start' => $doc->offsetToPosition($nameStartOffset),
            'end' => $position,
        );

        $items = array();
        foreach ($this->data->getDirectives() as $directive) {
            $name = $directive['name'];
            $args = isset($directive['args']) ? $directive['args'] : '';
            $item = array(
                'label' => $name,
                'kind' => 14, // Keyword
                'detail' => $args !== '' ? '指令 · ' . $args : '指令',
                'documentation' => array(
                    'kind' => 'markdown',
                    'value' => $this->data->directiveMarkdown($directive),
                ),
                'textEdit' => array(
                    'range' => $replaceRange,
                    'newText' => $name,
                ),
                'sortText' => ($name !== '' && $name[0] === '/' ? '1' : '0') . $name,
            );
            // 有参数的指令插入「名称 + 参数占位」片段；占位文本需转义 $ 与 }
            $placeholder = $this->data->placeholderFor($args);
            if ($placeholder !== '') {
                $item['insertText'] = $name . ' ${1:' . $this->escapeSnippet($placeholder) . '}';
                $item['insertTextFormat'] = 2; // Snippet
            } else {
                $item['insertText'] = $name;
                $item['insertTextFormat'] = 1; // PlainText
            }
            $items[] = $item;
        }
        return $items;
    }

    /**
     * is 测试类型补全（`is [not] ` 之后）
     *
     * @param ZpteLsp_TextDoc $doc 文档
     * @param array $position 光标位置
     * @param string $body 指令体
     * @return array（不匹配时为空数组）
     */
    private function isTypeItems($doc, $position, $body)
    {
        if (!preg_match('/(?:^|\s)is\s+(?:not\s+)?([A-Za-z]*)$/', $body, $m)) {
            return array();
        }
        $typed = $m[1];
        $typedStart = $doc->offsetToPosition(
            $doc->positionToOffset($position) - strlen($typed)
        );
        $replaceRange = array('start' => $typedStart, 'end' => $position);

        $items = array();
        $index = 0;
        foreach ($this->data->getIsTypes() as $isType) {
            $items[] = array(
                'label' => $isType['type'],
                'kind' => 20, // EnumMember
                'detail' => 'is ' . $isType['type'] . ' → ' . $isType['php'],
                'documentation' => array(
                    'kind' => 'markdown',
                    'value' => $this->data->isTypeMarkdown($isType),
                ),
                'insertText' => $isType['type'],
                'insertTextFormat' => 1,
                'textEdit' => array('range' => $replaceRange, 'newText' => $isType['type']),
                'sortText' => str_pad((string)$index, 2, '0', STR_PAD_LEFT),
            );
            $index++;
        }
        // 未输入类型时提示 is not 否定写法
        if ($typed === '') {
            $items[] = array(
                'label' => 'not',
                'kind' => 14, // Keyword
                'detail' => '否定形式：is not empty / is not null …',
                'documentation' => array(
                    'kind' => 'markdown',
                    'value' => "在 `is` 之后插入 `not` 表示否定测试，例如 `\$var is not empty`。",
                ),
                'insertText' => 'not ',
                'insertTextFormat' => 1,
                'textEdit' => array('range' => $replaceRange, 'newText' => 'not '),
                'sortText' => 'zz',
            );
        }
        return $items;
    }

    /**
     * 过滤器补全（`|` 之后）
     *
     * @param ZpteLsp_TextDoc $doc 文档
     * @param array $position 光标位置
     * @param string $body 输出体
     * @param int $bodyStart 输出体起始字节偏移
     * @return array
     */
    /**
     * ICU 分支类别补全（v1.19）：body = $expr, plural|select, sel前缀
     * 补 =0 / one / two / few / many / other（other 兜底必需）。
     */
    private function icuSelectorItems($doc, $position, $body, $typedSel)
    {
        $items = array();
        $rangeStartOffset = $doc->positionToOffset($position) - strlen($typedSel);
        $replaceRange = array(
            'start' => $doc->offsetToPosition($rangeStartOffset),
            'end' => $position,
        );
        $selectors = array(
            array('label' => 'offset:N', 'detail' => 'offset 子句（TR35）：类别判定与 =N 先减 N，# 显示原始值——置于分支序列最前（plural 专属）', 'insert' => 'offset:'),
            array('label' => '=0', 'detail' => '精确档：count 为 0（优先于类别）'),
            array('label' => 'one', 'detail' => 'CLDR 类别：one（典型单数）'),
            array('label' => 'two', 'detail' => 'CLDR 类别：two（典型双数，如阿拉伯语）'),
            array('label' => 'few', 'detail' => 'CLDR 类别：few（少数，俄语/波兰语等）'),
            array('label' => 'many', 'detail' => 'CLDR 类别：many（多数，俄语等）'),
            array('label' => 'other', 'detail' => 'CLDR 兜底类别（必需）'),
        );
        foreach ($selectors as $sel) {
            if ($typedSel !== '' && stripos($sel['label'], $typedSel) !== 0) {
                continue;
            }
            $insertText = isset($sel['insert']) ? $sel['insert'] : $sel['label'];
            $items[] = array(
                'label' => $sel['label'],
                'kind' => 12,
                'detail' => $sel['detail'],
                'insertText' => $insertText,
                'insertTextFormat' => 1,
                'textEdit' => array('range' => $replaceRange, 'newText' => $insertText),
                'sortText' => ($sel['label'] === 'other' ? '0' : '1') . $sel['label'],
            );
        }
        return $items;
    }

    /**
     * ICU 操作关键字补全（v1.19）：body = $expr, op前缀——补 plural/select。
     */
    private function icuOperationItems($doc, $position, $body, $typedOp)
    {
        $items = array();
        $rangeStartOffset = $doc->positionToOffset($position) - strlen($typedOp);
        $replaceRange = array(
            'start' => $doc->offsetToPosition($rangeStartOffset),
            'end' => $position,
        );
        $ops = array(
            array('label' => 'plural', 'detail' => 'ICU 复数块：按 count 的 CLDR 类别选分支（zero/one/two/few/many/other）'),
            array('label' => 'select', 'detail' => 'ICU 选择块：按值精确匹配分支（词类别 + other 兜底）'),
        );
        foreach ($ops as $op) {
            if ($typedOp !== '' && stripos($op['label'], $typedOp) !== 0) {
                continue;
            }
            $items[] = array(
                'label' => $op['label'],
                'kind' => 14,
                'detail' => $op['detail'],
                'documentation' => array('kind' => 'markdown', 'value' => '`{`$expr, ' . $op['label'] . ', 分支}` —— ' . $op['detail'] . '。other 分支必需。'),
                'insertText' => $op['label'],
                'insertTextFormat' => 1,
                'textEdit' => array('range' => $replaceRange, 'newText' => $op['label']),
                'sortText' => '0' . $op['label'],
            );
        }
        return $items;
    }

    /**
     * {| 函数输出的函数名补全（v1.19）：body = |func前缀——
     * 补高频 PHP 函数（引擎允许任意 PHP callable，此处高频子集）。
     */
    private function funcOutputItems($doc, $position, $body, $bodyStart)
    {
        if (!preg_match('/^\|([A-Za-z_][A-Za-z0-9_:]*)$/', $body, $m)) {
            return array();
        }
        $typed = $m[1];
        $rangeStartOffset = $doc->positionToOffset($position) - strlen($typed);
        $replaceRange = array(
            'start' => $doc->offsetToPosition($rangeStartOffset),
            'end' => $position,
        );
        $common = array(
            'constant' => "读取 PHP 常量（{|constant:'NAME'}；动态名 {|constant:\$name}）",
            'getcwd' => '当前工作目录',
            'phpversion' => 'PHP 版本号',
            'json_encode' => 'JSON 编码',
            'strtoupper' => '转大写',
            'strtolower' => '转小写',
            'ucfirst' => '首字母大写',
            'str_repeat' => '字符串重复（{|str_repeat:a, 3}）',
            'implode' => '数组拼接为字符串',
            'count' => '元素计数',
            'filesize' => '文件字节数',
            'date' => '格式化时间戳',
            'time' => '当前 Unix 时间戳',
            'number_format' => '数字格式化',
            'nl2br' => '换行转 br 标签',
            'strip_tags' => '去除 HTML 标签',
        );
        $items = array();
        foreach ($common as $name => $docText) {
            if ($typed !== '' && stripos($name, $typed) !== 0) {
                continue;
            }
            $items[] = array(
                'label' => $name,
                'kind' => 3,
                'detail' => '{| 函数输出 · ' . $docText,
                'documentation' => array('kind' => 'markdown', 'value' => '`{|' . $name . '(...)`} — ' . $docText),
                'insertText' => $name,
                'insertTextFormat' => 1,
                'textEdit' => array('range' => $replaceRange, 'newText' => $name),
                'sortText' => '0' . $name,
            );
        }
        return $items;
    }

    private function filterItems($doc, $position, $body, $bodyStart)
    {
        // 完整匹配形如 `|esc`（或仅 `|`）：typed 从匹配内容截取，
        // 避免可选捕获组未参与时的偏移与 null 处理差异
        if (!preg_match('/\|[A-Za-z_][A-Za-z0-9_]*$|\|$/', $body, $m)) {
            return array();
        }
        $typed = strlen($m[0]) > 1 ? substr($m[0], 1) : '';
        $rangeStartOffset = $doc->positionToOffset($position) - strlen($typed);
        $replaceRange = array(
            'start' => $doc->offsetToPosition($rangeStartOffset),
            'end' => $position,
        );

        $items = array();
        foreach ($this->data->getFilters() as $filter) {
            $name = $filter['name'];
            $args = isset($filter['args']) ? $filter['args'] : '';
            $plugin = isset($filter['plugin']) ? $filter['plugin'] : null;
            $suffix = $plugin ? ' · ' . $plugin . '.php' : '';
            $item = array(
                'label' => $name,
                'kind' => 3, // Function
                'detail' => $args !== '' ? '过滤器 · 参数 ' . $args . $suffix : '过滤器 · 无参数' . $suffix,
                'documentation' => array(
                    'kind' => 'markdown',
                    'value' => $this->data->filterMarkdown($filter),
                ),
                'insertText' => $name,
                'insertTextFormat' => 1,
                'textEdit' => array('range' => $replaceRange, 'newText' => $name),
                // 内置过滤器优先，按需插件靠后
                'sortText' => ($plugin ? '1' : '0') . $name,
            );
            // 短参数带占位片段（对齐 VSCode 扩展：args ≤30 字符时插入 name:占位）
            if ($args !== '' && strlen($args) <= 30) {
                $item['insertText'] = $name . ':${1:' . $this->escapeSnippet($args) . '}';
                $item['insertTextFormat'] = 2;
            }
            $items[] = $item;
        }
        return $items;
    }

    /**
     * name=" 值上下文补全（block / macro / call 属性值）
     *
     * block → 本文档块名 + extends 链祖先块名（覆盖点提示）；
     * macro/call → tplDir 全部宏定义名。
     *
     * @param ZpteLsp_TextDoc $doc 文档
     * @param array $position 光标位置
     * @return array（上下文不匹配时为空数组）
     */
    private function nameAttrItems($doc, $position)
    {
        if ($this->scanner === null) {
            return array();
        }
        $text = $doc->getText();
        $offset = $doc->positionToOffset($position);
        $scan = $this->scanner->scanDocument($text);
        $regions = $this->scanner->collectLiteralRegions($scan['tags'], strlen($text));
        $logicRightLen = strlen($this->data->getLogicRight());

        foreach ($scan['tags'] as $tag) {
            if (ZpteLsp_SemanticTokensProvider::offsetInRegions($tag['start'], $regions)) {
                continue;
            }
            if ($tag['isClose'] || $offset < $tag['start'] || $offset >= $tag['end']) {
                continue;
            }
            $name = ltrim($tag['name'], '/');
            if (!in_array($name, array('block', 'macro', 'call'), true)) {
                continue;
            }
            $bodyStart = $tag['nameEnd'];
            $bodyEnd = $tag['end'] - $logicRightLen;
            $limit = min($offset, $bodyEnd);
            if ($limit <= $bodyStart) {
                continue;
            }
            $bodyToCursor = substr($text, $bodyStart, $limit - $bodyStart);
            if (!preg_match('/\bname\s*=\s*(["\'])/', $bodyToCursor, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            $quoteOpen = $bodyStart + $m[1][1];
            $quote = $m[1][0];
            $closeIdx = strpos($text, $quote, $quoteOpen + 1);
            // 已越过闭合引号 = 值已写完，不补全
            if ($closeIdx !== false && $closeIdx < $offset) {
                continue;
            }
            $typedStart = $quoteOpen + 1;
            if ($offset < $typedStart) {
                continue;
            }
            $typed = substr($text, $typedStart, $offset - $typedStart);
            if (strpos($typed, "\n") !== false) {
                continue;
            }
            $replaceRange = array(
                'start' => $doc->offsetToPosition($typedStart),
                'end' => $position,
            );
            if ($name === 'block') {
                $items = $this->blockSuggestions($doc, $text);
            } else {
                $items = $this->macroSuggestions();
            }
            foreach ($items as &$item) {
                $item['textEdit'] = array('range' => $replaceRange, 'newText' => $item['label']);
            }
            unset($item);
            return array_slice($items, 0, 100);
        }
        return array();
    }

    /**
     * 组件属性 / props 契约补全的上下文判定与分发（component / embed / props 标签内）
     *
     * 判定基于逻辑左定界符到光标的指令体（引号感知），未闭合的标签（正在输入）同样
     * 生效；literal 保护区不补。指令名与光标之间没有空白时仍属「指令名补全」上下文。
     *
     * @param ZpteLsp_TextDoc $doc 文档
     * @param array $position 光标位置
     * @return array（上下文不匹配时为空数组）
     */
    private function directiveAttrItems($doc, $position)
    {
        $context = $this->data->getContext($doc, $position);
        if ($context['kind'] !== 'logic') {
            return array();
        }
        $body = $context['body'];
        if (!preg_match('/^\s*([A-Za-z][A-Za-z0-9_-]*)(.*)$/s', $body, $m)) {
            return array();
        }
        $name = $m[1];
        $rest = $m[2];
        if ($rest === '' || !preg_match('/^\s/', $rest)) {
            return array(); // 指令名紧贴光标：避免属性文本与指令名粘连
        }
        $isComponent = in_array($name, ZpteLsp_DocumentLinkProvider::COMPONENT_DIRECTIVES, true);
        $isProps = ($name === 'props');
        if (!$isComponent && !$isProps) {
            return array();
        }
        if ($this->scanner !== null) {
            $text = $doc->getText();
            $scan = $this->scanner->scanDocument($text);
            $regions = $this->scanner->collectLiteralRegions($scan['tags'], strlen($text));
            if (ZpteLsp_SemanticTokensProvider::offsetInRegions($doc->positionToOffset($position), $regions)) {
                return array(); // literal 保护区：内容原样输出
            }
        }
        // $rest 是指令体的后缀：其绝对起点 = 指令体起点 + 前导空白与指令名长度
        $restStart = $context['bodyStart'] + strlen($body) - strlen($rest);
        if ($isComponent) {
            return $this->componentAttrItems($doc, $position, $name, $rest, $restStart);
        }
        return $this->propsTypeItems($doc, $position, $rest, $restStart);
    }

    /**
     * 组件指令的属性清单（embed 经 aliasOf 复用 component；数据缺失时返回 null）
     * @param string $name 指令名
     * @return array|null
     */
    private function componentAttributes($name)
    {
        $directive = $this->data->getDirective($name);
        if ($directive === null) {
            return null;
        }
        if (isset($directive['aliasOf'])) {
            $target = $this->data->getDirective($directive['aliasOf']);
            if ($target !== null) {
                $directive = $target;
            }
        }
        return (isset($directive['attributes']) && is_array($directive['attributes'])) ? $directive['attributes'] : null;
    }

    /**
     * component / embed 标签内的属性名 / defer 取值补全
     *
     * 位置判定（$rest 为指令名之后到光标的文本，先做引号掩蔽）：
     *   - 未闭合引号内：所属属性为 defer → 补四模式取值；
     *   - 引号外 defer=裸值 → 同上；
     *   - 引号外、括号深度 0、行尾是（可空的）属性名词形 → 补属性名（已写属性不重复）。
     *   其余位置（表达式括号内、cache=36 等裸值之后）不补，避免噪音。
     *
     * @param ZpteLsp_TextDoc $doc 文档
     * @param array $position 光标位置
     * @param string $name 指令名
     * @param string $rest 指令名之后到光标的文本（以空白开头）
     * @param int $restStart $rest 在文档中的起始字节偏移
     * @return array
     */
    private function componentAttrItems($doc, $position, $name, $rest, $restStart)
    {
        $attributes = $this->componentAttributes($name);
        if ($attributes === null) {
            return array();
        }
        $masked = $this->maskQuoted($rest);
        $typed = null;
        $typedStart = 0;
        $valueMode = false;

        if ($masked['openQuote'] !== null) {
            // 引号内：仅 defer 的取值有枚举补全
            // substr 一律转字符串：PHP 8 之前起点等于长度时返回 false 而非空串
            $before = (string)substr($rest, 0, $masked['openQuote']);
            if (preg_match('/(?<![A-Za-z0-9_\-])([A-Za-z_][A-Za-z0-9_-]*)\s*=\s*$/i', $before, $om) === 1
                && strtolower($om[1]) === 'defer') {
                $valueMode = true;
                $typedStart = $masked['openQuote'] + 1;
                $typed = (string)substr($rest, $typedStart);
            }
        } elseif (preg_match('/(?<![A-Za-z0-9_\-])defer\s*=\s*([A-Za-z]*)$/i', $masked['masked'], $vm, PREG_OFFSET_CAPTURE) === 1) {
            // 裸值：defer=app…
            $valueMode = true;
            $typed = $vm[1][0];
            $typedStart = $vm[1][1];
        } elseif ($this->bracketDepth($masked['masked']) === 0
            && preg_match('/(?:^|\s)([A-Za-z]?[A-Za-z0-9_-]*)$/', $masked['masked'], $tm, PREG_OFFSET_CAPTURE) === 1
        ) {
            $typed = $tm[1][0];
            $typedStart = $tm[1][1];
        }
        if ($typed === null) {
            return array();
        }
        $replaceRange = array(
            'start' => $doc->offsetToPosition($restStart + $typedStart),
            'end' => $position,
        );
        if ($valueMode) {
            return $this->attrValueItems($attributes, $typed, $replaceRange);
        }
        return $this->attrNameItems($attributes, $masked['masked'], $typed, $replaceRange);
    }

    /**
     * 属性名补全项（已写属性不重复；按已输入前缀过滤；片段形态 name="${1:…}"）
     *
     * 片段同时写入 insertText 与 textEdit.newText：按 LSP 规范提供 textEdit 时
     * insertText 被忽略，二者一致可保证不同 client 行为相同。
     *
     * @param array $attributes 数据 attributes 清单
     * @param string $masked 引号掩蔽后的已写文本
     * @param string $typed 已输入前缀（可为空串）
     * @param array $replaceRange textEdit 替换区间
     * @return array
     */
    private function attrNameItems($attributes, $masked, $typed, $replaceRange)
    {
        $items = array();
        $index = 0;
        foreach ($attributes as $attr) {
            if (!is_array($attr) || !isset($attr['name'])) {
                continue;
            }
            if (!$this->attrPresent($masked, $attr['name'])
                && ($typed === '' || stripos($attr['name'], $typed) === 0)
            ) {
                $args = (isset($attr['args']) && is_string($attr['args'])) ? $attr['args'] : '';
                // 表达式属性（with=…）不加引号，其余属性值为引号字符串
                $isExpr = ($attr['name'] === 'with');
                $snippet = $attr['name'] . ($isExpr ? '=${1:' : '="${1:') . $this->escapeSnippet($args) . '}'
                    . ($isExpr ? '' : '"');
                $items[] = array(
                    'label' => $attr['name'],
                    'kind' => 5, // Field
                    'detail' => '组件属性 · ' . $this->attrUsage($attr) . ' · ' . $this->attrDesc($attr, 'zh'),
                    'documentation' => array('kind' => 'markdown', 'value' => $this->attrMarkdown($attr)),
                    'insertText' => $snippet,
                    'insertTextFormat' => 2, // Snippet
                    'textEdit' => array('range' => $replaceRange, 'newText' => $snippet),
                    'sortText' => str_pad((string)$index, 2, '0', STR_PAD_LEFT),
                );
            }
            $index++;
        }
        return $items;
    }

    /**
     * defer 取值补全项（四模式，取自数据 values；按已输入前缀过滤）
     * @param array $attributes 数据 attributes 清单
     * @param string $typed 已输入前缀（可为空串）
     * @param array $replaceRange textEdit 替换区间
     * @return array
     */
    private function attrValueItems($attributes, $typed, $replaceRange)
    {
        $defer = null;
        foreach ($attributes as $attr) {
            if (is_array($attr) && isset($attr['name']) && $attr['name'] === 'defer') {
                $defer = $attr;
                break;
            }
        }
        if ($defer === null || empty($defer['values']) || !is_array($defer['values'])) {
            return array();
        }
        $items = array();
        $index = 0;
        foreach ($defer['values'] as $option) {
            if (!is_array($option) || !isset($option['value']) || !is_string($option['value'])) {
                continue;
            }
            if ($typed === '' || stripos($option['value'], $typed) === 0) {
                $items[] = array(
                    'label' => $option['value'],
                    'kind' => 20, // EnumMember
                    'detail' => 'defer 模式 · ' . $this->attrDesc($option, 'zh'),
                    'documentation' => array(
                        'kind' => 'markdown',
                        'value' => "### defer 模式 `{$option['value']}`\n\n"
                            . '**中文**　' . $this->attrDesc($option, 'zh') . "\n\n"
                            . '**English**　' . $this->attrDesc($option, 'en') . "\n",
                    ),
                    'insertText' => $option['value'],
                    'insertTextFormat' => 1,
                    'textEdit' => array('range' => $replaceRange, 'newText' => $option['value']),
                    'sortText' => str_pad((string)$index, 2, '0', STR_PAD_LEFT),
                );
            }
            $index++;
        }
        return $items;
    }

    /**
     * props 声明的类型位补全（「属性名:」或「|」之后：类型白名单 + required 修饰）
     *
     * @param ZpteLsp_TextDoc $doc 文档
     * @param array $position 光标位置
     * @param string $rest 指令名之后到光标的文本（以空白开头）
     * @param int $restStart $rest 在文档中的起始字节偏移
     * @return array
     */
    private function propsTypeItems($doc, $position, $rest, $restStart)
    {
        $directive = $this->data->getDirective('props');
        if ($directive === null || empty($directive['types']) || !is_array($directive['types'])) {
            return array();
        }
        $masked = $this->maskQuoted($rest);
        if ($masked['openQuote'] !== null) {
            return array(); // 引号内是默认值，不是类型位
        }
        // 行尾形如「属性名:」「属性名:i」「属性名:int|」「属性名:int|req」才补
        if (preg_match('/(?<![A-Za-z0-9_\-])([A-Za-z_][A-Za-z0-9_]*):([A-Za-z_|]*)$/', $masked['masked'], $sm) !== 1
            || preg_match('/[A-Za-z_]*$/', $sm[2], $tm) !== 1
        ) {
            return array();
        }
        $typed = $tm[0];
        $typedStart = strlen($rest) - strlen($typed);
        $replaceRange = array(
            'start' => $doc->offsetToPosition($restStart + $typedStart),
            'end' => $position,
        );
        // 类型语义（对齐引擎 props 契约：字面量强转 / 无值默认 / 传值方式）
        $descriptions = array(
            'int' => '整数；字面量默认值与 k="v" 自动强转',
            'float' => '浮点数；字面量自动强转',
            'bool' => '布尔；true / false / 1 / 0 / yes / no / on / off 字面量自动强转',
            'string' => '字符串；未声明类型时默认值按字符串处理',
            'array' => '数组；无值默认 array()，字面量默认值须留空，传值用 with=[…]',
            'object' => '对象；无值默认 null，传值用 with=[…]',
            'callable' => '可调用；无值默认 null，传值用 with=[…]',
            'scalar' => '标量（int / float / string / bool 之一）',
            'numeric' => '数字或数字字符串',
        );
        $items = array();
        $index = 0;
        foreach ($directive['types'] as $type) {
            if (!is_string($type) || ($typed !== '' && stripos($type, $typed) !== 0)) {
                continue;
            }
            $desc = isset($descriptions[$type]) ? $descriptions[$type] : 'props 类型';
            $items[] = array(
                'label' => $type,
                'kind' => 20, // EnumMember
                'detail' => 'props 类型 · ' . $desc,
                'insertText' => $type,
                'insertTextFormat' => 1,
                'textEdit' => array('range' => $replaceRange, 'newText' => $type),
                'sortText' => str_pad((string)$index, 2, '0', STR_PAD_LEFT),
            );
            $index++;
        }
        if ($typed === '' || stripos('required', $typed) === 0) {
            $items[] = array(
                'label' => 'required',
                'kind' => 14, // Keyword
                'detail' => 'props 修饰 · 必填：调用方未传或传空即报错（可与类型组合，如 id:int|required）',
                'insertText' => 'required',
                'insertTextFormat' => 1,
                'textEdit' => array('range' => $replaceRange, 'newText' => 'required'),
                'sortText' => str_pad((string)$index, 2, '0', STR_PAD_LEFT),
            );
        }
        return $items;
    }

    /**
     * 属性区引号感知掩蔽：已闭合的引号字符串内容替换为等长占位符 x
     * （保留偏移与空白边界，使属性名 / 括号判定不被字符串内容干扰）
     *
     * @param string $rest 指令名之后到光标的文本
     * @return array {masked:string, openQuote:int|null} openQuote 为未闭合开引号在 rest 中的偏移
     */
    private function maskQuoted($rest)
    {
        $out = '';
        $len = strlen($rest);
        $quote = null;
        $quoteStart = null;
        $i = 0;
        while ($i < $len) {
            $ch = $rest[$i];
            if ($quote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $out .= 'xx'; // 转义字符连同被转义字符一起掩蔽
                    $i += 2;
                    continue;
                }
                $out .= ($ch === $quote) ? $ch : 'x';
                if ($ch === $quote) {
                    $quote = null;
                }
                $i += 1;
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
                $quoteStart = $i;
            }
            $out .= $ch;
            $i += 1;
        }
        return array('masked' => $out, 'openQuote' => ($quote !== null) ? $quoteStart : null);
    }

    /** 掩蔽文本末尾处的括号深度（[ ( { 计数；> 0 表示光标仍在表达式内） */
    private function bracketDepth($masked)
    {
        $depth = 0;
        $len = strlen($masked);
        for ($i = 0; $i < $len; $i++) {
            if (strpos('([{', $masked[$i]) !== false) {
                $depth += 1;
            } elseif (strpos(')]}', $masked[$i]) !== false) {
                $depth -= 1;
            }
        }
        return $depth;
    }

    /** 属性名是否已写在标签里（整词匹配，带标识符与连字符守卫） */
    private function attrPresent($masked, $attrName)
    {
        return preg_match('/(?<![A-Za-z0-9_\-])' . preg_quote($attrName, '/') . '(?![A-Za-z0-9_\-])/i', $masked) === 1;
    }

    /** 属性条目的双语描述字段（缺失时为空串） */
    private function attrDesc($entry, $lang)
    {
        return (isset($entry['desc'][$lang]) && is_string($entry['desc'][$lang])) ? $entry['desc'][$lang] : '';
    }

    /** 属性用法文本：with=[…] 表达式形态，其余为 name="…" 引号形态，无取值为裸属性名 */
    private function attrUsage($attr)
    {
        $args = (isset($attr['args']) && is_string($attr['args'])) ? $attr['args'] : '';
        if ($args === '') {
            return $attr['name'];
        }
        if ($attr['name'] === 'with') {
            return $attr['name'] . '=' . $args;
        }
        return $attr['name'] . '="' . $args . '"';
    }

    /** 属性补全文档（Markdown：用法 / 中英说明 / 取值枚举） */
    private function attrMarkdown($attr)
    {
        $md = '### 组件属性 `' . $attr['name'] . "`\n\n";
        $md .= '**用法**　`' . $this->attrUsage($attr) . "`\n\n";
        $md .= '**中文**　' . $this->attrDesc($attr, 'zh') . "\n\n";
        $md .= '**English**　' . $this->attrDesc($attr, 'en') . "\n\n";
        if (!empty($attr['values']) && is_array($attr['values'])) {
            $md .= "**取值**\n\n";
            foreach ($attr['values'] as $option) {
                if (is_array($option) && isset($option['value'])) {
                    $md .= '- `' . $option['value'] . '`　' . $this->attrDesc($option, 'zh') . "\n";
                }
            }
            $md .= "\n";
        }
        return $md;
    }

    /**
     * block 名建议：本文档块名（优先）+ extends 链祖先块名
     * @param ZpteLsp_TextDoc $doc 文档
     * @param string $text 文档全文（虚拟文档磁盘无文件：extends 从内存文本解析）
     * @return array CompletionItem[]
     */
    private function blockSuggestions($doc, $text)
    {
        $out = array();
        $seen = array();
        $text = $doc->getText();
        $scan = $this->scanner->scanDocument($text);
        // 本文档块名
        foreach ($scan['tags'] as $tag) {
            if ($tag['isClose'] || ltrim($tag['name'], '/') !== 'block') {
                continue;
            }
            $val = $this->nameValue($text, $tag);
            if ($val !== null && !isset($seen[$val])) {
                $seen[$val] = true;
                $out[] = array('label' => $val, 'kind' => 5, 'detail' => '本模板块', 'insertText' => $val, 'sortText' => '0' . $val);
            }
        }
        // extends 链祖先块名（覆盖点提示）
        foreach ($this->ancestorBlockNames($doc->getUri(), $text) as $entry) {
            if (!isset($seen[$entry['label']])) {
                $seen[$entry['label']] = true;
                $out[] = $entry;
            }
        }
        return $out;
    }

    /**
     * extends 图祖先逐级块名（tplDir 限定；环/深度守卫 64）
     *
     * 虚拟文档（didOpen 未落盘）磁盘 extends 图无键：第一父级从内存文本
     * 解析，后续层级再走磁盘 extends 图。
     *
     * @param string $uri 当前文档 uri
     * @param string $docText 当前文档全文
     * @return array {label,kind,detail,insertText,sortText}[]（由近及远）
     */
    private function ancestorBlockNames($uri, $docText)
    {
        $out = array();
        if ($this->tplDir === '' || $this->definition === null) {
            return $out;
        }
        $logicRightLen = strlen($this->data->getLogicRight());
        $files = $this->templateFiles();
        $extendsOf = array();
        foreach ($files as $path) {
            $text = @file_get_contents($path);
            if ($text === false) {
                continue;
            }
            $scan = $this->scanner->scanDocument($text);
            foreach ($scan['tags'] as $tag) {
                if (ltrim($tag['name'], '/') === 'extends') {
                    $arg = ZpteLsp_DocumentLinkProvider::parsePathArg($text, $tag, $logicRightLen);
                    if ($arg !== null) {
                        $resolved = $this->definition->resolvePath($arg['path']);
                        if ($resolved !== null) {
                            $extendsOf[$path] = $resolved;
                        }
                    }
                    break;
                }
            }
        }
        // 第一父级：优先内存文本（虚拟文档），其次磁盘 extends 图
        $cursor = null;
        $docScan = $this->scanner->scanDocument($docText);
        foreach ($docScan['tags'] as $tag) {
            if (ltrim($tag['name'], '/') === 'extends') {
                $arg = ZpteLsp_DocumentLinkProvider::parsePathArg($docText, $tag, $logicRightLen);
                if ($arg !== null) {
                    $resolved = $this->definition->resolvePath($arg['path']);
                    if ($resolved !== null) {
                        $cursor = $resolved;
                    }
                }
                break;
            }
        }
        if ($cursor === null) {
            $currentPath = str_replace('\\', '/', $this->uriToPath($uri));
            if (isset($extendsOf[$currentPath])) {
                $cursor = $extendsOf[$currentPath];
            }
        }
        $depth = 0;
        $seen = array();
        while ($cursor !== null && $depth < 64) {
            $depth += 1;
            $text = @file_get_contents($cursor);
            if ($text === false) {
                continue;
            }
            $scan = $this->scanner->scanDocument($text);
            $base = basename($cursor);
            foreach ($scan['tags'] as $tag) {
                if ($tag['isClose'] || ltrim($tag['name'], '/') !== 'block') {
                    continue;
                }
                $val = $this->nameValue($text, $tag);
                if ($val !== null && !isset($seen[$val])) {
                    $seen[$val] = true;
                    $out[] = array(
                        'label' => $val,
                        'kind' => 5, // Field
                        'detail' => '父模板块（' . $base . '，第 ' . ($this->lineOf($text, $tag['start']) + 1) . ' 行）',
                        'insertText' => $val,
                        'sortText' => str_pad((string)$depth, 2, '0', STR_PAD_LEFT) . $val,
                    );
                }
            }
            $cursor = isset($extendsOf[$cursor]) ? $extendsOf[$cursor] : null;
        }
        return $out;
    }

    /**
     * 宏名建议：tplDir 全部 macro 定义名（全局）
     * @return array CompletionItem[]
     */
    private function macroSuggestions()
    {
        $out = array();
        $seen = array();
        if ($this->tplDir === '') {
            return $out;
        }
        foreach ($this->templateFiles() as $path) {
            $text = @file_get_contents($path);
            if ($text === false) {
                continue;
            }
            $scan = $this->scanner->scanDocument($text);
            foreach ($scan['tags'] as $tag) {
                if ($tag['isClose'] || ltrim($tag['name'], '/') !== 'macro') {
                    continue;
                }
                $val = $this->nameValue($text, $tag);
                if ($val !== null && !isset($seen[$val])) {
                    $seen[$val] = true;
                    $out[] = array(
                        'label' => $val,
                        'kind' => 5, // Field
                        'detail' => '宏（' . basename($path) . '）',
                        'insertText' => $val,
                        'sortText' => '1' . $val,
                    );
                }
            }
        }
        return $out;
    }

    /** 标签 body 内 name 属性值（无区间） */
    private function nameValue($text, $tag)
    {
        $bodyStart = $tag['nameEnd'];
        $bodyEnd = $tag['end'] - strlen($this->data->getLogicRight());
        if ($bodyEnd <= $bodyStart) {
            return null;
        }
        $body = substr($text, $bodyStart, $bodyEnd - $bodyStart);
        if (!preg_match('/\bname\s*=\s*(["\'])([^"\']+)\1/', $body, $m)) {
            return null;
        }
        return $m[2];
    }

    /** 文件系统路径 → 绝对路径（uri 反解，tplDir 相对归一） */
    private function uriToPath($uri)
    {
        $path = (string)$uri;
        if (strpos($path, 'file://') === 0) {
            $path = substr($path, 7);
        }
        return $path;
    }

    /** 偏移 → 0 基行号（LF 计数） */
    private function lineOf($text, $offset)
    {
        return substr_count(substr($text, 0, $offset), "\n");
    }

    /** tplDir 全部模板文件（path => path；上限 2000；与 LS 其他 provider 同口径） */
    private function templateFiles()
    {
        $out = array();
        if ($this->tplDir === '' || !is_dir($this->tplDir)) {
            return $out;
        }
        $count = 0;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tplDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $file) {
            if (!$file->isFile() || $count >= 2000) {
                continue;
            }
            $fname = $file->getFilename();
            $ext = strtolower(pathinfo($fname, PATHINFO_EXTENSION));
            $isZpte = ($ext === 'zpte') || (strpos($fname, '.zpte.') !== false);
            if (!$isZpte && !in_array($ext, array('htm', 'html'), true)) {
                continue;
            }
            $count += 1;
            $path = str_replace('\\', '/', $file->getPathname());
            $out[$path] = $path;
        }
        return $out;
    }

    /**
     * 转义 LSP 片段语法中的 $ 与 }（占位默认值按字面文本插入）
     * @param string $text 占位文本
     * @return string
     */
    private function escapeSnippet($text)
    {
        return str_replace(array('$', '}'), array('\$', '\}'), (string)$text);
    }
}
