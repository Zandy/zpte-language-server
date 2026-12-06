<?php
/**
 * 结构扫描器（foldingRange / documentSymbol / semanticTokens 的共享底座）
 *
 * 按 configure 定界符（initialize 的 initializationOptions.zpte.delimiters，
 * 缺省用引擎默认值）扫描文档，产出三类结构：
 *   - tags    ：逻辑标签（指令名须命中 data/zpte.json 清单）；
 *   - outputs ：输出体（varLeft..varRight，含 bodyStart/bodyEnd）；
 *   - comments：模板注释（<!--{* … *}--> 形态，随配置左定界符变化）。
 *
 * 扫描消歧对齐 zpte-vscode providers/scanner.js 与引擎行为：
 *   - 分离形态：logicLeft 与 varLeft 互不重叠，纯位置判定；
 *   - 同位形态：两者相同/互为前缀时输出形态优先（{$v}/{CONST}/{echo}…按输出）；
 *   - 包含形态：varLeft 候选落在 logicLeft 跨度内（默认组合 <!--{ 与 {）→ 跳过后重找。
 *
 * 块配对：栈式后开先闭（对齐引擎 v1.15.0 validateBlockStack 思想的简化版，
 * 只按开/闭标签家族计数配对，用于大纲/折叠够用）：
 *   - 闭合标签与栈顶家族不一致时丢弃该闭合标签（结构错误由诊断负责拦截）；
 *   - 未闭合块不入结果；分支/子块标记挂为所在块的子节点。
 */

class ZpteLsp_StructureScanner
{
    /** @var ZpteLsp_LanguageData */
    private $data;

    /**
     * @param ZpteLsp_LanguageData $data 语言数据（定界符可在 initialize 后更新，扫描时动态读取）
     */
    public function __construct($data)
    {
        $this->data = $data;
    }

    /**
     * 当前定界符组（每次扫描动态读取，保证 initialize 覆盖后生效）
     * @return array
     */
    private function delimiters()
    {
        return array(
            'logicLeft' => $this->data->getLogicLeft(),
            'logicRight' => $this->data->getLogicRight(),
            'varLeft' => $this->data->getVarLeft(),
            'varRight' => $this->data->getVarRight(),
        );
    }

    /**
     * 输出形态判定（宽松，对齐 grammar lookahead：首字符须为 $/字母/下划线，
     * 且排除 CSS 的 {prop:value} 冒号形态）——分离形态的输出候选过滤
     * @param string $body 输出体候选
     * @return bool
     */
    /**
     * ICU 块配对扫描：从 bodyStart（$ 起）做引号感知的 { } 深度计数，
     * 返回配对 } 的偏移（右定界符起点）；未闭合返回 false。
     * 语义对齐引擎 scanIcuBodyEnd（含引号内 { } 不计数）。
     */
    private function scanIcuBalancedEnd($text, $bodyStart, $varRight)
    {
        $len = strlen($text);
        $depth = 0;
        $quote = null;
        $i = $bodyStart;
        $vrLen = strlen($varRight);
        $vrFirst = $vrLen > 0 ? $varRight[0] : '}';
        while ($i < $len) {
            $ch = $text[$i];
            if ($quote !== null) {
                if ($ch === '\\') {
                    $i += 2;
                    continue;
                }
                if ($ch === $quote) {
                    $quote = null;
                }
                $i++;
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
                $i++;
                continue;
            }
            if ($ch === '{') {
                $depth++;
                $i++;
                continue;
            }
            if ($ch === '}') {
                if ($depth === 0) {
                    return $i; // ICU 块自身的闭合 }（右定界符起点）
                }
                $depth--;
                $i++;
                continue;
            }
            $i++;
        }
        return false;
    }

    private function looksLikeOutput($body)
    {
        // v1.19：{| 函数输出形态（| 开头）纳入 output 识别
        return preg_match('/^[$_A-Za-z_|]/', $body) === 1
            && preg_match('/^[a-z-]+\s*:/', $body) !== 1;
    }

    /**
     * 严格输出形态判定（同位形态消歧用，对齐引擎「输出形态识别」规则）：
     * {$v} 变量输出 / {echo}/{time}/{now}/{date}/{LANG} 输出家族 / {CONST} 全大写常量
     * @param string $body 输出体候选
     * @return bool
     */
    private function looksLikeOutputForm($body)
    {
        if (preg_match('/^\$/', $body) === 1) {
            return true;
        }
        // v1.19：{| 函数输出形态（| 开头）
        if (preg_match('/^\|/', $body) === 1) {
            return true;
        }
        if (preg_match('/^(?:echo|time|now|date|LANG)\b/', $body) === 1) {
            return true;
        }
        return preg_match('/^[A-Z][A-Z0-9_]*\b/', $body) === 1;
    }

    /**
     * 按配置定界符扫描整篇文档（tags + outputs + comments）
     *
     * @param string $text 文档全文
     * @return array{tags:array,outputs:array,comments:array}
     *         tags：{start,end,nameStart,nameEnd,name,isClose}（字节偏移，含定界符）
     *         outputs：{start,end,bodyStart,bodyEnd}
     *         comments：{start,end}
     */
    public function scanDocument($text)
    {
        $delims = $this->delimiters();
        $logicLeft = $delims['logicLeft'];
        $logicRight = $delims['logicRight'];
        $varLeft = $delims['varLeft'];
        $varRight = $delims['varRight'];
        $llLen = strlen($logicLeft);
        $vlLen = strlen($varLeft);

        $tags = array();
        $outputs = array();
        $comments = array();
        $len = strlen($text);
        $pos = 0;
        while ($pos < $len) {
            $lIdx = strpos($text, $logicLeft, $pos);
            $vIdx = strpos($text, $varLeft, $pos);
            // 包含形态：varLeft 候选落在 logicLeft 跨度内 → 从逻辑左定界符之后重找
            if ($vIdx !== false && $lIdx !== false && $vIdx > $lIdx && $vIdx < $lIdx + $llLen) {
                $vIdx = strpos($text, $varLeft, $lIdx + $llLen);
            }
            if ($lIdx === false && $vIdx === false) {
                break; // 后续再无结构候选
            }

            // 位置判定：更靠前者获胜；同位时严格输出形态优先（引擎消歧规则）
            if ($lIdx === false) {
                $useLogic = false;
            } elseif ($vIdx === false || $lIdx < $vIdx) {
                $useLogic = true;
            } elseif ($vIdx < $lIdx) {
                $useLogic = false;
            } else {
                $useLogic = !$this->looksLikeOutputForm(substr($text, $vIdx + $vlLen, 64));
            }

            if (!$useLogic) {
                // 输出候选：过 CSS/形态守卫，右定界符首现即闭合
                if (!$this->looksLikeOutput(substr($text, $vIdx + $vlLen, 64))) {
                    $pos = $vIdx + 1; // 非输出形态（如 CSS 花括号）：跳过一个字符继续扫描
                    continue;
                }
                // v1.19 ICU 块（{$expr, plural|select, 分支序列}）：
                // 嵌套分支含 { }——右定界符首现会提前截断；确认 ICU 形态后
                // 走引号感知深度平衡扫描取配对 }（与引擎 scanIcuBodyEnd 同口径）
                $bodyAfter = substr($text, $vIdx + $vlLen, 64);
                $isIcu = preg_match('/^\$[^,}]+,\s*(?:plural|select)\s*,/i', $bodyAfter) === 1;
                if ($isIcu) {
                    $closeIdx = $this->scanIcuBalancedEnd($text, $vIdx + $vlLen, $varRight);
                    if ($closeIdx === false) {
                        break; // 未闭合：余下内容按纯文本处理
                    }
                    $outputs[] = array(
                        'start' => $vIdx,
                        'end' => $closeIdx + strlen($varRight),
                        'bodyStart' => $vIdx + $vlLen,
                        'bodyEnd' => $closeIdx,
                        'icu' => true, // v0.4.2：semanticTokens 的 ICU 细分着色用
                    );
                    $pos = $closeIdx + strlen($varRight);
                    continue;
                }
                $closeIdx = strpos($text, $varRight, $vIdx + $vlLen);
                if ($closeIdx === false) {
                    break; // 未闭合：余下内容按纯文本处理
                }
                $outputs[] = array(
                    'start' => $vIdx,
                    'end' => $closeIdx + strlen($varRight),
                    'bodyStart' => $vIdx + $vlLen,
                    'bodyEnd' => $closeIdx,
                );
                $pos = $closeIdx + strlen($varRight);
                continue;
            }

            // 逻辑标签：右定界符缺失时余下内容不再产出结构
            $closeIdx = strpos($text, $logicRight, $lIdx + $llLen);
            if ($closeIdx === false) {
                break;
            }
            $tagEnd = $closeIdx + strlen($logicRight);
            $bodyPos = $lIdx + $llLen;
            // 空白控制修饰符：前导 '-'（如 <!--{-if $a}-->）
            if (isset($text[$bodyPos]) && $text[$bodyPos] === '-') {
                $bodyPos += 1;
            }
            // 模板注释：左定界符后紧跟 '*'（<!--{* ... *}-->）
            if (isset($text[$bodyPos]) && $text[$bodyPos] === '*') {
                $comments[] = array('start' => $lIdx, 'end' => $tagEnd);
                $pos = $tagEnd;
                continue;
            }
            // 指令名：首词须命中指令词汇表（data/zpte.json），否则按文本继续扫描
            $body = substr($text, $bodyPos, $closeIdx - $bodyPos);
            if (!preg_match('/^(\/?[A-Za-z][A-Za-z0-9_-]*)/', $body, $m)) {
                $pos = $bodyPos + 1;
                continue;
            }
            $name = $m[1];
            if ($this->data->getDirective($name) === null) {
                $pos = $bodyPos + 1;
                continue;
            }
            $tags[] = array(
                'start' => $lIdx,
                'end' => $tagEnd,
                'nameStart' => $bodyPos,
                'nameEnd' => $bodyPos + strlen($name),
                'name' => $name,
                'isClose' => ($name !== '' && $name[0] === '/'),
            );
            $pos = $tagEnd;
        }

        return array('tags' => $tags, 'outputs' => $outputs, 'comments' => $comments);
    }

    /**
     * 按标签序列收集 literal 保护区（不依赖块配对树——编辑中的未闭合块不应
     * 使保护区失效；引擎中 literal 内容完全不解析，外层 literal 即生效边界）
     *
     * 区间只含内容（开标签 end 到闭标签 start）——semanticTokens 用：
     * 区间内不产 token（透传），literal 自身的开/闭标签仍正常着色。
     *
     * @param array $tags 扫描产出的逻辑标签
     * @param int $textLength 文档总长度（未闭合 literal 时区间延伸到文档末尾）
     * @return array{start:int,end:int}[] 内容区间的绝对字节偏移
     */
    public function collectLiteralRegions($tags, $textLength)
    {
        $regions = array();
        $openTag = null;
        foreach ($tags as $tag) {
            if ($tag['isClose']) {
                if ($openTag !== null && $tag['name'] === '/literal') {
                    $regions[] = array('start' => $openTag['end'], 'end' => $tag['start']);
                    $openTag = null;
                }
                continue;
            }
            // 开启 literal：嵌套写法以外层为准（内层属于字面内容，不参与解析）
            if ($tag['name'] === 'literal' && $openTag === null) {
                $openTag = $tag;
            }
        }
        if ($openTag !== null) {
            $regions[] = array('start' => $openTag['end'], 'end' => $textLength);
        }
        return $regions;
    }

    /**
     * 判断偏移是否落在任一区间内
     * @param int $offset 绝对偏移
     * @param array $regions 区间列表
     * @return bool
     */
    public static function insideRegions($offset, $regions)
    {
        foreach ($regions as $region) {
            if ($offset >= $region['start'] && $offset < $region['end']) {
                return true;
            }
        }
        return false;
    }

    /**
     * 块配对（统一栈，后开先闭）
     *
     * @param array $tags scanDocument 产出的标签列表
     * @return array 顶层块节点：{name,open,close,children,markers}（仅已配对节点）
     */
    public function pairBlocks($tags)
    {
        $roots = array();
        $stack = array();
        foreach ($tags as $tag) {
            if ($tag['isClose']) {
                // 闭合标签：与栈顶同家族才配对（后开先闭）
                $n = count($stack);
                if ($n === 0) {
                    continue;
                }
                $topIndex = $n - 1;
                if ($this->data->closeTagOf($stack[$topIndex]['name']) !== $tag['name']) {
                    continue; // 家族不匹配：丢弃该闭合标签（结构错误由诊断负责）
                }
                // 注意 PHP 数组值语义：先拷贝节点补上 close，再从栈中弹出，
                // 并把完整节点挂到（弹出后的）新栈顶——直接按下标改栈内数组
                $node = $stack[$topIndex];
                $node['close'] = $tag;
                array_pop($stack);
                $m = count($stack);
                if ($m > 0) {
                    $stack[$m - 1]['children'][] = $node;
                } else {
                    $roots[] = $node;
                }
                continue;
            }
            if ($this->data->isMarkerDirective($tag['name'])) {
                // 分支/子块标记：挂到当前最内层未闭合块
                $n = count($stack);
                if ($n > 0) {
                    $stack[$n - 1]['markers'][] = $tag;
                }
                continue;
            }
            if ($this->data->isBlockDirective($tag['name'])) {
                $stack[] = array(
                    'name' => $tag['name'],
                    'open' => $tag,
                    'close' => null,
                    'children' => array(),
                    'markers' => array(),
                );
            }
            // 非块指令（set/template/call 等单 token）不参与结构
        }
        // 只有配对成功的节点会离开栈（未闭合块不入结果）
        return $roots;
    }

    /**
     * textDocument/foldingRange：已配对块起止行（region）+ 跨行注释（comment）
     *
     * @param ZpteLsp_TextDoc $doc 文档
     * @return array FoldingRange 数组
     */
    public function foldingRanges($doc)
    {
        $text = $doc->getText();
        $scan = $this->scanDocument($text);
        $roots = $this->pairBlocks($scan['tags']);
        $ranges = array();

        // 块节点：起止行不同才折叠（单行无折叠意义）
        $collect = function ($nodes) use (&$collect, $doc, &$ranges) {
            foreach ($nodes as $node) {
                $startLine = $doc->offsetToLine($node['open']['start']);
                $endLine = $doc->offsetToLine($node['close']['end'] - 1); // 闭合标签尾字符所在行
                if ($endLine > $startLine) {
                    $ranges[] = array('startLine' => $startLine, 'endLine' => $endLine, 'kind' => 'region');
                }
                $collect($node['children']);
            }
        };
        $collect($roots);

        // 跨行模板注释按注释折叠
        foreach ($scan['comments'] as $comment) {
            $startLine = $doc->offsetToLine($comment['start']);
            $endLine = $doc->offsetToLine($comment['end'] - 1);
            if ($endLine > $startLine) {
                $ranges[] = array('startLine' => $startLine, 'endLine' => $endLine, 'kind' => 'comment');
            }
        }

        usort($ranges, array($this, 'compareRanges'));
        return $ranges;
    }

    /**
     * 折叠区间排序（起始行升序，同行时结束行降序）
     * @param array $a
     * @param array $b
     * @return int
     */
    private function compareRanges($a, $b)
    {
        if ($a['startLine'] !== $b['startLine']) {
            return $a['startLine'] < $b['startLine'] ? -1 : 1;
        }
        if ($a['endLine'] !== $b['endLine']) {
            return $a['endLine'] > $b['endLine'] ? -1 : 1;
        }
        return 0;
    }

    /**
     * textDocument/documentSymbol：层级大纲（根为模板文件名 File 符号）
     *
     * @param ZpteLsp_TextDoc $doc 文档
     * @param string $detailFileLabel 根符号名（文件名）
     * @return array DocumentSymbol 数组
     */
    public function documentSymbols($doc, $detailFileLabel)
    {
        $text = $doc->getText();
        $scan = $this->scanDocument($text);
        $roots = $this->pairBlocks($scan['tags']);

        $textLength = strlen($text);
        $lastPosition = $doc->offsetToPosition($textLength);
        $firstLineLength = ZpteLsp_TextDoc::lineUtf16Length($doc->getLineText(0));
        $root = array(
            'name' => $detailFileLabel,
            'detail' => 'ZPTE 模板',
            'kind' => 1, // File
            'range' => array(
                'start' => array('line' => 0, 'character' => 0),
                'end' => $lastPosition,
            ),
            'selectionRange' => array(
                'start' => array('line' => 0, 'character' => 0),
                'end' => array('line' => 0, 'character' => $firstLineLength),
            ),
            'children' => array(),
        );
        foreach ($roots as $node) {
            $root['children'][] = $this->buildBlockSymbol($doc, $node, $text);
        }
        usort($root['children'], array($this, 'compareSymbols'));
        return array($root);
    }

    /**
     * 递归构造块符号（分支标记与嵌套块作为子符号）
     *
     * @param ZpteLsp_TextDoc $doc 文档
     * @param array $node 块节点
     * @param string $text 文档全文
     * @return array DocumentSymbol
     */
    private function buildBlockSymbol($doc, $node, $text)
    {
        $open = $node['open'];
        $close = $node['close'];
        // 参数区：名称结束到闭合标签右定界符之前
        $logicRightLen = strlen($this->data->getLogicRight());
        $argsText = substr($text, $open['nameEnd'], $close['end'] - $logicRightLen - $open['nameEnd']);
        // 命名块（macro/block）把 name 属性并进标签，便于大纲中区分同名块
        $label = $node['name'];
        if (preg_match('/\bname\s*=\s*"([^"]*)"/', $argsText, $m)) {
            $label .= '·' . $m[1];
        }
        $children = array();
        foreach ($node['markers'] as $marker) {
            $markerArgs = substr($text, $marker['nameEnd'], $marker['end'] - $logicRightLen - $marker['nameEnd']);
            $children[] = $this->buildTagSymbol($doc, $marker, $this->markerKind($marker['name']), $this->trimDetail($markerArgs));
        }
        foreach ($node['children'] as $child) {
            $children[] = $this->buildBlockSymbol($doc, $child, $text);
        }
        usort($children, array($this, 'compareSymbols'));

        return array(
            'name' => $label,
            'detail' => $this->trimDetail($argsText),
            'kind' => $this->blockKind($node['name']),
            'range' => array(
                'start' => $doc->offsetToPosition($open['start']),
                'end' => $doc->offsetToPosition($close['end']),
            ),
            'selectionRange' => array(
                'start' => $doc->offsetToPosition($open['nameStart']),
                'end' => $doc->offsetToPosition($open['nameEnd']),
            ),
            'children' => $children,
        );
    }

    /**
     * 构造标签符号（分支标记用）
     * @param ZpteLsp_TextDoc $doc 文档
     * @param array $tag 标签
     * @param int $kind SymbolKind
     * @param string $detail 详情
     * @return array DocumentSymbol
     */
    private function buildTagSymbol($doc, $tag, $kind, $detail)
    {
        return array(
            'name' => $tag['name'],
            'detail' => $detail,
            'kind' => $kind,
            'range' => array(
                'start' => $doc->offsetToPosition($tag['start']),
                'end' => $doc->offsetToPosition($tag['end']),
            ),
            'selectionRange' => array(
                'start' => $doc->offsetToPosition($tag['nameStart']),
                'end' => $doc->offsetToPosition($tag['nameEnd']),
            ),
            'children' => array(),
        );
    }

    /**
     * 块指令 → LSP SymbolKind（语义映射，对齐 zpte-vscode 大纲 provider）
     * @param string $name 块指令名
     * @return int
     */
    private function blockKind($name)
    {
        switch ($name) {
            case 'if':
            case 'when':
                return 17; // Boolean
            case 'loop':
            case 'foreach':
            case 'for':
            case 'custom-loop':
                return 18; // Array
            case 'switch':
                return 10; // Enum
            case 'php':
                return 6; // Method
            case 'literal':
                return 15; // String
            case 'autoescape':
            case 'cache':
                return 4; // Package
            case 'block':
                return 2; // Module
            case 'macro':
                return 12; // Function
            default:
                return 2; // Module 兜底
        }
    }

    /**
     * 分支/子块标记 → LSP SymbolKind
     * @param string $name 标记名
     * @return int
     */
    private function markerKind($name)
    {
        switch ($name) {
            case 'elseif':
            case 'else':
            case 'else-when':
                return 17; // Boolean
            case 'loop-else':
            case 'foreach-else':
            case 'for-else':
                return 21; // Null
            case 'case':
            case 'default':
            case 'break-case':
            case 'break-default':
                return 22; // EnumMember
            default:
                return 20; // Key 兜底
        }
    }

    /**
     * 详情截断（超长参数折行省略）
     * @param string $detail 原始参数
     * @return string
     */
    private function trimDetail($detail)
    {
        $oneLine = trim(preg_replace('/\s+/', ' ', $detail));
        if (function_exists('mb_substr')) {
            if (mb_strlen($oneLine, 'UTF-8') > 80) {
                return mb_substr($oneLine, 0, 80, 'UTF-8') . '…';
            }
            return $oneLine;
        }
        $n = preg_match_all('/./us', $oneLine);
        if ($n !== false && $n > 80) {
            preg_match('/^(.{0,80}).*$/us', $oneLine, $m);
            return $m[1] . '…';
        }
        return $oneLine;
    }

    /**
     * 符号排序（按 range 起始位置）
     * @param array $a
     * @param array $b
     * @return int
     */
    private function compareSymbols($a, $b)
    {
        $sa = $a['range']['start'];
        $sb = $b['range']['start'];
        if ($sa['line'] !== $sb['line']) {
            return $sa['line'] < $sb['line'] ? -1 : 1;
        }
        if ($sa['character'] !== $sb['character']) {
            return $sa['character'] < $sb['character'] ? -1 : 1;
        }
        return 0;
    }
}
