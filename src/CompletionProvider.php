<?php
/**
 * textDocument/completion（指令 / 过滤器 / is 测试）
 *
 * 触发上下文（触发字符 { | 空格 / -，按默认定界符设计）：
 *   - `<!--{` 后            → 指令名（含闭合标签）；开启项优先，闭合项靠后；
 *   - 指令体内 `is [not] ` 后 → is 测试类型（未输入类型时附 not 否定提示）；
 *   - `{$var|` 后           → 过滤器（内置优先，插件过滤器靠后）。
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
        $context = $this->data->getContext($doc, $position);
        if ($context['kind'] === 'logic') {
            $items = $this->isTypeItems($doc, $position, $context['body']);
            if (count($items) > 0) {
                return $items;
            }
            return $this->directiveItems($doc, $position, $context['body'], $context['bodyStart']);
        }
        if ($context['kind'] === 'output') {
            return $this->filterItems($doc, $position, $context['body'], $context['bodyStart']);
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
