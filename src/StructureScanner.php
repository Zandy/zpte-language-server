<?php
/**
 * 结构扫描器（foldingRange 与 documentSymbol 的共享底座）
 *
 * 按默认定界符（data/zpte.json 的 delimiters）扫描逻辑标签，然后做栈式
 * 块配对——思路对齐引擎 v1.15.0 validateBlockStack 的平衡配对（后开先闭），
 * 简化取舍：只按开/闭标签家族计数配对，用于大纲与折叠够用：
 *   - 闭合标签与栈顶家族不一致时丢弃该闭合标签（结构错误由诊断负责拦截，
 *     大纲/折叠对错排结构保持宽容，不产生垃圾节点）；
 *   - 未闭合块不入结果（引擎会报 ZTE101，大纲保持干净）；
 *   - 分支/子块标记（else/case/loop-else 等）挂为所在块的子节点。
 *
 * 对齐 zpte-vscode providers/scanner.js 的行为，含空白控制修饰符（-）与
 * 模板注释（<!--{* … *}-->）的识别；指令名以 data/zpte.json 清单为准。
 */

class ZpteLsp_StructureScanner
{
    /** @var ZpteLsp_LanguageData */
    private $data;

    /** @var string 逻辑左定界符 */
    private $logicLeft;
    /** @var string 逻辑右定界符 */
    private $logicRight;

    /**
     * @param ZpteLsp_LanguageData $data 语言数据
     */
    public function __construct($data)
    {
        $this->data = $data;
        $delims = isset($data->delimiters) ? null : null; // 占位：定界符从原始数据读取
        $raw = $data->getRawData();
        $this->logicLeft = isset($raw['delimiters']['logic'][0]) ? $raw['delimiters']['logic'][0] : '<!--{';
        $this->logicRight = isset($raw['delimiters']['logic'][1]) ? $raw['delimiters']['logic'][1] : '}-->';
    }

    /**
     * 扫描全部逻辑标签
     *
     * @param string $text 文档全文
     * @return array 标签列表：{start,end,nameStart,nameEnd,name,isClose}（字节偏移）
     */
    public function scanTags($text)
    {
        $tags = array();
        $left = $this->logicLeft;
        $right = $this->logicRight;
        $len = strlen($text);
        $pos = 0;
        while ($pos < $len) {
            $openIdx = strpos($text, $left, $pos);
            if ($openIdx === false) {
                break;
            }
            $closeIdx = strpos($text, $right, $openIdx + strlen($left));
            if ($closeIdx === false) {
                break; // 未闭合：余下内容不再产出结构
            }
            $tagEnd = $closeIdx + strlen($right);
            $bodyPos = $openIdx + strlen($left);
            // 空白控制修饰符：前导 '-'（如 <!--{-if $a}-->）
            if (isset($text[$bodyPos]) && $text[$bodyPos] === '-') {
                $bodyPos += 1;
            }
            // 模板注释：左定界符后紧跟 '*'（<!--{* ... *}-->）
            if (isset($text[$bodyPos]) && $text[$bodyPos] === '*') {
                $tags[] = array(
                    'start' => $openIdx,
                    'end' => $tagEnd,
                    'nameStart' => $bodyPos,
                    'nameEnd' => $bodyPos + 1,
                    'name' => '*comment*',
                    'isClose' => false,
                    'isComment' => true,
                );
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
                'start' => $openIdx,
                'end' => $tagEnd,
                'nameStart' => $bodyPos,
                'nameEnd' => $bodyPos + strlen($name),
                'name' => $name,
                'isClose' => ($name !== '' && $name[0] === '/'),
                'isComment' => false,
            );
            $pos = $tagEnd;
        }
        return $tags;
    }

    /**
     * 块配对（统一栈，后开先闭）
     *
     * @param array $tags scanTags 产出的标签列表
     * @return array 顶层块节点：{name,open,close,children,markers}（仅已配对节点）
     */
    public function pairBlocks($tags)
    {
        $roots = array();
        $stack = array();
        foreach ($tags as $tag) {
            if (!empty($tag['isComment'])) {
                continue;
            }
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
        $tags = $this->scanTags($text);
        $roots = $this->pairBlocks($tags);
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
        foreach ($tags as $tag) {
            if (empty($tag['isComment'])) {
                continue;
            }
            $startLine = $doc->offsetToLine($tag['start']);
            $endLine = $doc->offsetToLine($tag['end'] - 1);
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
        $tags = $this->scanTags($text);
        $roots = $this->pairBlocks($tags);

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
        $argsText = substr($text, $open['nameEnd'], $close['end'] - strlen($this->logicRight) - $open['nameEnd']);
        // 命名块（macro/block）把 name 属性并进标签，便于大纲中区分同名块
        $label = $node['name'];
        if (preg_match('/\bname\s*=\s*"([^"]*)"/', $argsText, $m)) {
            $label .= '·' . $m[1];
        }
        $children = array();
        foreach ($node['markers'] as $marker) {
            $markerArgs = substr($text, $marker['nameEnd'], $marker['end'] - strlen($this->logicRight) - $marker['nameEnd']);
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
