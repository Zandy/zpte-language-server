<?php
/**
 * textDocument/semanticTokens/full（定界符感知语义着色）
 *
 * 图例与 zpte-vscode 扩展 providers/semantic-tokens.js 的 TOKEN_TYPES 严格
 * 一致（string 为标准类型，comment-literal 为自定义类型），tokenModifiers
 * 为空数组（无修饰符）。
 *
 * 产出语义（LSP 标准行为：与 client 侧 TextMate 着色叠加，未被覆盖的区域
 * 保留 TextMate 配色）：
 *   1. 模板注释整体 → comment-literal；
 *   2. 逻辑标签指令名（含闭合 /if）→ directive / directiveClose；参数区内的
 *      引号字符串 → string；
 *   3. 输出体按引号感知的顶层 | 分段：值段（除字符串）→ output；过滤器段
 *      段首名称 → filter；段内字符串 → string；
 *   4. literal 保护区内容不产 token（透传，literal 开/闭标签本身正常着色）。
 *
 * 编码约束：LSP delta 编码要求 token 严格按文档顺序且区间互不重叠——先把
 * 全部候选区间收集（绝对字节偏移），排序后按行拆分（多行 token 拆成每行
 * 一条，UTF-16 列），再按（行, 列）排序编码；同线重叠的条目丢弃（delta
 * 必须非负）。
 */

class ZpteLsp_SemanticTokensProvider
{
    /** 修饰符位：declaration（块/宏定义指令名） */
    const MOD_DECLARATION = 1;

    /** @var array token 类型图例（与 zpte-vscode TOKEN_TYPES 严格一致） */
    private static $tokenTypes = array(
        'directive',
        'directiveClose',
        'output',
        'filter',
        'string',
        'comment-literal',
        'keyword',
    );

    /** @var array 引号字符串正则（含转义，覆盖单双引号；字节偏移捕获） */
    private static $stringPattern = '#"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'#';

    /** @var ZpteLsp_LanguageData */
    private $data;
    /** @var ZpteLsp_StructureScanner */
    private $scanner;

    /**
     * @param ZpteLsp_LanguageData $data 语言数据
     * @param ZpteLsp_StructureScanner $scanner 结构扫描器
     */
    public function __construct($data, $scanner)
    {
        $this->data = $data;
        $this->scanner = $scanner;
    }

    /** @return array LSP SemanticTokensLegend */
    public function legend()
    {
        return array(
            'tokenTypes' => self::$tokenTypes,
            'tokenModifiers' => array('declaration'),
        );
    }

    /**
     * 全文档语义 token（full 请求）
     *
     * @param ZpteLsp_TextDoc $doc 文档
     * @return array {data:int[]} LSP SemanticTokens（delta 编码）
     */
    public function tokensFor($doc)
    {
        return array('data' => $this->encode($this->entriesFor($doc)));
    }

    /**
     * 语义 token（range 请求：仅返回与行区间相交的 token）
     *
     * @param ZpteLsp_TextDoc $doc 文档
     * @param array $range LSP Range {start:{line,character}, end:{line,character}}
     * @return array {data:int[]}
     */
    public function tokensForRange($doc, $range)
    {
        $startLine = isset($range['start']['line']) ? (int)$range['start']['line'] : 0;
        $endLine = isset($range['end']['line']) ? (int)$range['end']['line'] : $startLine;
        $spans = $this->spansFor($doc);
        $entries = array();
        foreach ($spans as $span) {
            $startPos = $doc->offsetToPosition($span['start']);
            $endPos = $doc->offsetToPosition($span['end']);
            // 相交判定：span 行区间与请求行区间有交集
            if ($endPos['line'] < $startLine || $startPos['line'] > $endLine) {
                continue;
            }
            $this->pushSpan(
                $entries,
                $doc,
                $span['start'],
                $span['end'],
                self::typeIndex($span['type']),
                isset($span['mods']) ? $span['mods'] : 0
            );
        }
        return array('data' => $this->encode($entries));
    }

    /** 全部候选 span（tokensFor/tokensForRange 共用） */
    private function spansFor($doc)
    {
        $text = $doc->getText();
        $scan = $this->scanner->scanDocument($text);
        $textLength = strlen($text);
        // literal 保护区（内容区间）：区间内不产 token
        $regions = $this->scanner->collectLiteralRegions($scan['tags'], $textLength);
        $logicRightLen = strlen($this->data->getLogicRight());

        /** @var array 候选区间列表 {start,end,type}（绝对字节偏移） */
        $spans = array();

        // 1) 模板注释：整体着 comment-literal（编译期移除的内容）
        foreach ($scan['comments'] as $comment) {
            $spans[] = array('start' => $comment['start'], 'end' => $comment['end'], 'type' => 'comment-literal');
        }

        // 2) 逻辑标签：指令名着 directive / directiveClose；参数区字符串着 string
        foreach ($scan['tags'] as $tag) {
            if (self::offsetInRegions($tag['start'], $regions)) {
                continue; // literal 内容（含其中的标签）不产 token
            }
            // 块/宏的「定义」（开标签带 name 属性）标 declaration 修饰符
            $isDecl = !$tag['isClose'] && in_array(ltrim($tag['name'], '/'), array('block', 'macro'), true);
            $spans[] = array(
                'start' => $tag['nameStart'],
                'end' => $tag['nameEnd'],
                'type' => $tag['isClose'] ? 'directiveClose' : 'directive',
                'mods' => $isDecl ? self::MOD_DECLARATION : 0,
            );
            $argsEnd = $tag['end'] - $logicRightLen;
            $this->addStrings($spans, $text, $tag['nameEnd'], $argsEnd);
            // 指令参数内的结构性关键字（as/with）→ 标准 keyword token：
            // 与 TextMate 兜底同色；仅限语义明确的位置，避免把属性/函数名误判
            $name = ltrim($tag['name'], '/');
            $words = array();
            if (in_array($name, array('loop', 'foreach', 'custom-loop'), true)) {
                $words[] = 'as';
            }
            // with：template 的 with= 与 component / embed（同义指令）的 with=[…] 传参
            if (in_array($name, array('template', 'component', 'embed'), true)) {
                $words[] = 'with';
            }
            if (!empty($words)) {
                $this->addKeywords($spans, $text, $tag['nameEnd'], $argsEnd, $words);
            }
        }

        // 3) 输出：literal 保护区内的输出不产 token（内容原样输出）
        foreach ($scan['outputs'] as $output) {
            if (self::offsetInRegions($output['start'], $regions)) {
                continue;
            }
            $this->addOutputBody($spans, $text, $output);
        }

        // 排序（起点升序、同点长者优先）
        usort($spans, array($this, 'compareSpans'));
        return $spans;
    }

    /** span → 按行拆分的 LSP 条目（tokensFor 全量路径） */
    private function entriesFor($doc)
    {
        $entries = array();
        foreach ($this->spansFor($doc) as $span) {
            $this->pushSpan(
                $entries,
                $doc,
                $span['start'],
                $span['end'],
                self::typeIndex($span['type']),
                isset($span['mods']) ? $span['mods'] : 0
            );
        }
        return $entries;
    }

    /** @return int 类型名 → 图例下标 */
    private static function typeIndex($type)
    {
        $index = array_search($type, self::$tokenTypes, true);
        return ($index === false) ? 0 : $index;
    }

    /**
     * 候选区间排序：起点升序，同起点时长者优先（长区间先占位，短的重叠被丢弃）
     * @param array $a
     * @param array $b
     * @return int
     */
    private function compareSpans($a, $b)
    {
        if ($a['start'] !== $b['start']) {
            return $a['start'] < $b['start'] ? -1 : 1;
        }
        if ($a['end'] !== $b['end']) {
            return $a['end'] > $b['end'] ? -1 : 1;
        }
        return 0;
    }

    /**
     * 条目排序：行升序，同行列升序，同列长者优先
     * @param array $a {line,startChar,length,typeIndex}
     * @param array $b
     * @return int
     */
    private function compareEntries($a, $b)
    {
        if ($a[0] !== $b[0]) {
            return $a[0] < $b[0] ? -1 : 1;
        }
        if ($a[1] !== $b[1]) {
            return $a[1] < $b[1] ? -1 : 1;
        }
        if ($a[2] !== $b[2]) {
            return $a[2] > $b[2] ? -1 : 1;
        }
        return 0;
    }

    /**
     * 把区间按行拆分成 LSP 条目（多行 token 拆成每行一条；UTF-16 列）
     *
     * @param array $entries 条目列表（引用追加）
     * @param ZpteLsp_TextDoc $doc 文档
     * @param int $startOffset 起始绝对偏移
     * @param int $endOffset 结束绝对偏移
     * @param int $typeIndex 图例下标
     * @param int $mods 修饰符位掩码（bit0 = declaration）
     * @return void
     */
    private function pushSpan(&$entries, $doc, $startOffset, $endOffset, $typeIndex, $mods = 0)
    {
        $startPos = $doc->offsetToPosition($startOffset);
        $endPos = $doc->offsetToPosition($endOffset);
        for ($line = $startPos['line']; $line <= $endPos['line']; $line++) {
            $lineLen = ZpteLsp_TextDoc::lineUtf16Length($doc->getLineText($line));
            $startChar = ($line === $startPos['line']) ? $startPos['character'] : 0;
            $endChar = ($line === $endPos['line']) ? $endPos['character'] : $lineLen;
            if ($endChar > $startChar) {
                $entries[] = array($line, $startChar, $endChar - $startChar, $typeIndex, $mods);
            }
        }
    }

    /**
     * delta 编码（协议要求非负增量；同线重叠条目丢弃）
     *
     * @param array $entries 已排序条目
     * @return int[] 五元组扁平数组 [deltaLine, deltaStart, length, tokenType, tokenModifiers]×N
     */
    private function encode($entries)
    {
        usort($entries, array($this, 'compareEntries'));
        $data = array();
        $prevLine = 0;
        $prevChar = 0;
        $prevEnd = 0;
        $first = true;
        foreach ($entries as $entry) {
            list($line, $startChar, $length, $typeIndex) = $entry;
            $mods = isset($entry[4]) ? $entry[4] : 0;
            if ($first) {
                $deltaLine = $line;
                $deltaChar = $startChar;
                $first = false;
            } elseif ($line === $prevLine) {
                $deltaChar = $startChar - $prevChar;
                if ($deltaChar < 0 || $startChar < $prevEnd) {
                    continue; // 同线重叠：丢弃（delta 必须非负、区间不得交叠）
                }
                $deltaLine = 0;
            } else {
                $deltaLine = $line - $prevLine;
                $deltaChar = $startChar;
            }
            $data[] = $deltaLine;
            $data[] = $deltaChar;
            $data[] = $length;
            $data[] = $typeIndex;
            $data[] = $mods; // tokenModifiers 位掩码（bit0 = declaration）
            $prevLine = $line;
            $prevChar = $startChar;
            $prevEnd = $startChar + $length;
        }
        return $data;
    }

    /**
     * 把区间内的引号字符串加入候选
     *
     * @param array $spans 候选区间列表（引用追加）
     * @param string $text 文档全文
     * @param int $from 区间起始偏移
     * @param int $to 区间结束偏移
     * @return void
     */
    private function addStrings(&$spans, $text, $from, $to)
    {
        if ($to <= $from) {
            return;
        }
        $region = substr($text, $from, $to - $from);
        if (preg_match_all(self::$stringPattern, $region, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $match) {
                $spans[] = array(
                    'start' => $from + $match[1],
                    'end' => $from + $match[1] + strlen($match[0]),
                    'type' => 'string',
                );
            }
        }
    }

    /**
     * 把指令参数内的关键字加入候选（整词匹配且带标识符守卫，跳过引号字符串）
     *
     * 守卫对齐引擎词形判定：关键字前后不能是标识符字符或连字符——组件属性
     * data-with="…" 的尾段、backup 等含关键字的词均不误着色。
     *
     * @param array $spans 候选区间列表（引用追加）
     * @param string $text 文档全文
     * @param int $from 区间起始偏移
     * @param int $to 区间结束偏移
     * @param array $words 关键字列表（如 as / with）
     * @return void
     */
    private function addKeywords(&$spans, $text, $from, $to, $words)
    {
        if ($to <= $from || empty($words)) {
            return;
        }
        $region = substr($text, $from, $to - $from);
        $holes = array();
        if (preg_match_all(self::$stringPattern, $region, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $match) {
                $holes[] = array($match[1], $match[1] + strlen($match[0]));
            }
        }
        $pattern = '/(?<![A-Za-z0-9_\-])(?:' . implode('|', $words) . ')(?![A-Za-z0-9_\-])/';
        if (preg_match_all($pattern, $region, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $match) {
                $start = $match[1];
                $end = $start + strlen($match[0]);
                $inside = false;
                foreach ($holes as $hole) {
                    if ($start >= $hole[0] && $start < $hole[1]) {
                        $inside = true;
                        break;
                    }
                }
                if (!$inside) {
                    $spans[] = array('start' => $from + $start, 'end' => $from + $end, 'type' => 'keyword');
                }
            }
        }
    }

    /**
     * 把「排除字符串字面量」的着色区间加入候选：字符串着 string，其余连续片段着指定类型
     *
     * @param array $spans 候选区间列表（引用追加）
     * @param string $text 文档全文
     * @param int $from 区间起始偏移
     * @param int $to 区间结束偏移
     * @param string $type 着色类型
     * @return void
     */
    private function addExcludingStrings(&$spans, $text, $from, $to, $type)
    {
        if ($to <= $from) {
            return;
        }
        $region = substr($text, $from, $to - $from);
        $regionLen = strlen($region);
        $holes = array();
        if (preg_match_all(self::$stringPattern, $region, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $match) {
                $holes[] = array($match[1], $match[1] + strlen($match[0]));
            }
        }
        $cursor = 0;
        foreach ($holes as $hole) {
            if ($hole[0] > $cursor) {
                $spans[] = array('start' => $from + $cursor, 'end' => $from + $hole[0], 'type' => $type);
            }
            $spans[] = array('start' => $from + $hole[0], 'end' => $from + $hole[1], 'type' => 'string');
            $cursor = $hole[1];
        }
        if ($cursor < $regionLen) {
            $spans[] = array('start' => $from + $cursor, 'end' => $from + $regionLen, 'type' => $type);
        }
    }

    /**
     * 解析输出体（按不在引号内的顶层 | 分段）并加入候选
     *
     * 首段为输出表达式（内部字符串单独着 string）；其余各段以过滤器名开头着
     * filter，过滤器名之后仅字符串着色。| 与 : 参数保持文本色（TextMate 兜底）。
     *
     * @param array $spans 候选区间列表（引用追加）
     * @param string $text 文档全文
     * @param array $output {start,end,bodyStart,bodyEnd}
     * @return void
     */
    private function addOutputBody(&$spans, $text, $output)
    {
        $bodyStart = $output['bodyStart'];
        $bodyEnd = $output['bodyEnd'];
        $body = substr($text, $bodyStart, $bodyEnd - $bodyStart);
        // v0.4.2：ICU 块（{$expr, plural|select, 分支}）走专属细分——
        // 表达式 output / 操作关键字与分支类别 keyword
        if (!empty($output['icu'])) {
            $this->addIcuSpans($spans, $text, $bodyStart, $body);
            return;
        }
        // v0.4.2：{| 函数输出形态（| 开头）——首段函数名着 filter，
        // 链式过滤器段照常（既有分段逻辑对 {|func|filter 同样适用：
        // 首个 | 分出的"值段"实为函数名，按 filter 着色）
        $funcForm = (isset($body[0]) && $body[0] === '|');
        // 顶层分段：跟踪引号状态，记录每个分段在 body 内的起止
        $bounds = array();
        $inQuote = null;
        $segStart = 0;
        $len = strlen($body);
        for ($i = 0; $i < $len; $i++) {
            $char = $body[$i];
            if ($inQuote !== null) {
                if ($char === '\\') {
                    $i += 1; // 跳过转义字符
                    continue;
                }
                if ($char === $inQuote) {
                    $inQuote = null;
                }
                continue;
            }
            if ($char === '"' || $char === "'") {
                $inQuote = $char;
            } elseif ($char === '|') {
                $bounds[] = array($segStart, $i);
                $segStart = $i + 1;
            }
        }
        $bounds[] = array($segStart, $len);

        foreach ($bounds as $segIndex => $bound) {
            $absFrom = $bodyStart + $bound[0];
            $absTo = $bodyStart + $bound[1];
            if ($segIndex === 0) {
                // 值段：字符串之外的连续片段着 output；{| 形态首段为函数名
                if ($funcForm) {
                    $this->addExcludingStrings($spans, $text, $absFrom, $absTo, 'filter');
                } else {
                    $this->addExcludingStrings($spans, $text, $absFrom, $absTo, 'output');
                }
                continue;
            }
            // 过滤器段：段首过滤器名着 filter
            $segText = substr($body, $bound[0], $bound[1] - $bound[0]);
            if (preg_match('/^\s*([A-Za-z_][A-Za-z0-9_]*)/', $segText, $nameMatch)) {
                $nameStart = $absFrom + strlen($nameMatch[0]) - strlen($nameMatch[1]);
                $spans[] = array('start' => $nameStart, 'end' => $absFrom + strlen($nameMatch[0]), 'type' => 'filter');
                $this->addStrings($spans, $text, $absFrom + strlen($nameMatch[0]), $absTo);
            } else {
                $this->addStrings($spans, $text, $absFrom, $absTo);
            }
        }
    }

    /**
     * ICU 块细分着色（v0.4.2）：
     *   {$expr, plural, =0 {文本} one {文本} other {文本}}
     * 表达式段 output；操作关键字（plural/select）与分支类别（=0/one/…/
     * other）keyword；分支体引号感知深度扫描取配对，内部按既有规则
     * （字符串 string、其余 output）着色。
     */
    private function addIcuSpans(&$spans, $text, $bodyStart, $body)
    {
        $len = strlen($body);
        // 表达式段：引号感知找第一个顶层逗号（表达式可含引号内逗号）
        $inQuote = null;
        $exprEnd = $len;
        for ($i = 0; $i < $len; $i++) {
            $c = $body[$i];
            if ($inQuote !== null) {
                if ($c === '\\') { $i += 1; continue; }
                if ($c === $inQuote) { $inQuote = null; }
                continue;
            }
            if ($c === '"' || $c === "'") { $inQuote = $c; continue; }
            if ($c === ',') { $exprEnd = $i; break; }
        }
        $this->addExcludingStrings($spans, $text, $bodyStart, $bodyStart + $exprEnd, 'output');
        // 操作段与分支序列（正则全局扫描：类别 token 紧随 { 为分支起始）
        $pattern = '/,\s*(plural|select)\b|([A-Za-z]+|=[\w-]+)\s*\{/';
        if (preg_match_all($pattern, $body, $ms, PREG_OFFSET_CAPTURE, $exprEnd) === false) {
            return;
        }
        $prevEnd = $exprEnd;
        $count = count($ms[0]);
        for ($k = 0; $k < $count; $k++) {
            $mStart = $ms[0][$k][1];
            // 分支体内出现的匹配（嵌套分支等）跳过——外层已整段着色
            if ($mStart < $prevEnd) { continue; }
            $mText = $ms[0][$k][0];
            if (isset($ms[1][$k]) && $ms[1][$k][1] >= 0 && $ms[1][$k][0] !== '') {
                // 操作关键字（plural/select）——PREG_OFFSET_CAPTURE 子组
                // 偏移即 body 内绝对偏移
                $opStart = $ms[1][$k][1];
                $spans[] = array('start' => $bodyStart + $opStart, 'end' => $bodyStart + $opStart + strlen($ms[1][$k][0]), 'type' => 'keyword');
            } else {
                // 分支类别 token（=0 / one / other…）——组 2 捕获
                $selStart = $ms[2][$k][1];
                $spans[] = array('start' => $bodyStart + $selStart, 'end' => $bodyStart + $selStart + strlen($ms[2][$k][0]), 'type' => 'keyword');
                // 分支体：从 { 起引号感知深度计数取配对 }
                $braceStart = $mStart + strlen($mText) - 1;
                $close = $this->icuBranchClose($body, $braceStart);
                $bodyFrom = $bodyStart + $braceStart + 1;
                $bodyTo = $bodyStart + ($close === -1 ? $len : $close);
                if ($bodyTo > $bodyFrom) {
                    $this->addExcludingStrings($spans, $text, $bodyFrom, $bodyTo, 'output');
                }
                if ($close === -1) {
                    return;
                }
                $prevEnd = $close + 1;
            }
        }
    }

    /** ICU 分支体的配对 }：引号感知 { } 深度计数（对齐引擎 scanIcuBodyEnd 口径） */
    private function icuBranchClose($body, $from)
    {
        $len = strlen($body);
        $depth = 1;
        $inQuote = null;
        for ($i = $from + 1; $i < $len; $i++) {
            $c = $body[$i];
            if ($inQuote !== null) {
                if ($c === '\\') { $i += 1; continue; }
                if ($c === $inQuote) { $inQuote = null; }
                continue;
            }
            if ($c === '"' || $c === "'") { $inQuote = $c; continue; }
            if ($c === '{') { $depth += 1; continue; }
            if ($c === '}') {
                $depth -= 1;
                if ($depth === 0) { return $i; }
            }
        }
        return -1;
    }

    /**
     * 判断偏移是否落在任一区间内
     * @param int $offset 绝对偏移
     * @param array $regions 区间列表
     * @return bool
     */
    public static function offsetInRegions($offset, $regions)
    {
        foreach ($regions as $region) {
            if ($offset >= $region['start'] && $offset < $region['end']) {
                return true;
            }
        }
        return false;
    }
}
