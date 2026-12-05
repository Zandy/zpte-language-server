<?php
/**
 * textDocument/codeAction（结构诊断快速修复）
 *
 * 基于标签序列自行计算两类结构缺陷（literal 保护区内的标签跳过）：
 *   1. 多余闭合标签（栈空 / 家族不匹配）→ 删除该闭合标签（独占一行时连行删除）；
 *   2. 未闭合块（EOF 时栈非空）→ 在文档末尾按后开先闭顺序补全部闭合标签。
 *
 * 与诊断的关联：context.diagnostics 中 range 覆盖缺陷位置的条目会被挂到
 * 对应 CodeAction 上（kind = quickfix）。交错嵌套（ZPTE103，历史码 ZTE103）的重排暂不提供。
 */

class ZpteLsp_CodeActionProvider
{
    /** @var ZpteLsp_LanguageData */
    private $data;
    /** @var ZpteLsp_StructureScanner */
    private $scanner;

    public function __construct($data, $scanner)
    {
        $this->data = $data;
        $this->scanner = $scanner;
    }

    /**
     * @param ZpteLsp_TextDoc $doc 文档
     * @param array $params {textDocument:{uri}, context:{diagnostics:[...]}}
     * @return array|null CodeAction 数组
     */
    public function codeActions($doc, $params)
    {
        $text = $doc->getText();
        $uri = isset($params['textDocument']['uri']) ? (string)$params['textDocument']['uri'] : '';
        if ($uri === '') {
            return null;
        }
        $scan = $this->scanner->scanDocument($text);
        $regions = $this->scanner->collectLiteralRegions($scan['tags'], strlen($text));
        $logicRightLen = strlen($this->data->getLogicRight());

        $diagnostics = array();
        if (isset($params['context']['diagnostics']) && is_array($params['context']['diagnostics'])) {
            $diagnostics = $params['context']['diagnostics'];
        }

        // ── 单趟结构走查：多余闭合（删）/ 交错嵌套（换）/ 未闭合（补）──
        $stack = array();
        $strayCandidates = array();
        $swapCandidates = array();
        $count = count($scan['tags']);
        for ($ti = 0; $ti < $count; $ti += 1) {
            $tag = $scan['tags'][$ti];
            if (ZpteLsp_SemanticTokensProvider::offsetInRegions($tag['start'], $regions)) {
                continue; // literal 保护区：内容透传，不产 quickfix
            }
            if (!$tag['isClose']) {
                if ($this->data->isBlockDirective($tag['name'])) {
                    $stack[] = $tag;
                }
                continue;
            }
            $n = count($stack);
            $family = ltrim($tag['name'], '/');

            // 1) 与栈顶家族匹配：正常闭合
            if ($n > 0 && $this->data->closeTagOf($stack[$n - 1]['name']) === $tag['name']) {
                array_pop($stack);
                continue;
            }
            // 2) 家族无处匹配（栈空 / 全栈无同家族）：多余闭合 → 删除
            $k = -1;
            if ($n > 0) {
                for ($i = $n - 1; $i >= 0; $i -= 1) {
                    if ($this->data->closeTagOf($stack[$i]['name']) === '/' . $family) {
                        $k = $i;
                        break;
                    }
                }
            }
            if ($k === -1) {
                $strayCandidates[] = $tag;
                continue;
            }
            // 3) 交错嵌套：当前闭合命中更深的开标签 k。
            //    仅当 k === n-2（相邻交错）且下一个闭合标签正好关栈顶时，
            //    提供交换（交换后两个块都正确闭合）；深层交错交由诊断说明。
            if ($k !== $n - 2) {
                continue;
            }
            $topName = $stack[$n - 1]['name'];
            $next = $this->nextCloseTag($text, $tag['end'], $topName, $this->data);
            if ($next === null || ltrim($next['name'], '/') !== $topName) {
                continue;
            }
            $sep = substr($text, $tag['end'], $next['start'] - $tag['end']);
            if (trim($sep) !== '') {
                continue; // 两个闭合之间有内容：交换不安全，交由诊断
            }
            $c1 = substr($text, $tag['start'], $tag['end'] - $tag['start']);
            $c2 = substr($text, $next['start'], $next['end'] - $next['start']);
            $swapCandidates[] = array(
                'tag' => $tag,
                'next' => $next,
                'sep' => $sep,
                'c1' => $c1,
                'c2' => $c2,
            );
            // 消费两个闭合（模拟交换后两块全部闭合）
            array_pop($stack);
            array_pop($stack);
            $ti += 1; // 跳过下一个闭合标签（已被交换消费）
        }

        // ── 末尾未闭合：补闭合 ──
        $actions = array();
        if (count($stack) > 0) {
            $closes = array();
            foreach (array_reverse($stack) as $open) {
                $closes[] = '<!--{' . $this->data->closeTagOf($open['name']) . '}-->';
            }
            $needNewline = (strlen($text) > 0 && substr($text, -1) !== "\n");
            $insert = ($needNewline ? "\n" : '') . implode("\n", $closes);
            $minOffset = $stack[0]['start'];
            $title = (count($closes) > 1)
                ? '在末尾补缺失的闭合标签（' . count($closes) . ' 处）'
                : '补闭合 <!--{' . $this->data->closeTagOf($stack[0]['name']) . '}-->';
            $actions[] = array(
                'title' => $title,
                'kind' => 'quickfix',
                'isPreferred' => true,
                'diagnostics' => $this->filterDiagnostics($diagnostics, $doc, $minOffset, strlen($text) + 1),
                'edit' => array('changes' => array($uri => array(array(
                    'range' => array(
                        'start' => $doc->offsetToPosition(strlen($text)),
                        'end' => $doc->offsetToPosition(strlen($text)),
                    ),
                    'newText' => $insert,
                )))),
            );
        }

        // ── 多余闭合：删除 ──
        foreach ($strayCandidates as $tag) {
            $actions[] = array(
                'title' => '删除多余的闭合标签 <!--{' . $tag['name'] . '}-->',
                'kind' => 'quickfix',
                'isPreferred' => true,
                'diagnostics' => $this->filterDiagnostics($diagnostics, $doc, $tag['start'], $tag['end']),
                'edit' => array('changes' => array($uri => $this->strayDeleteEdits($doc, $text, $tag))),
            );
        }

        // ── 交错嵌套：交换相邻闭合 ──
        foreach ($swapCandidates as $candidate) {
            $tag = $candidate['tag'];
            $next = $candidate['next'];
            $actions[] = array(
                'title' => '交换交错嵌套的闭合标签（' . ltrim($tag['name'], '/') . ' ↔ ' . ltrim($next['name'], '/') . '）',
                'kind' => 'quickfix',
                'diagnostics' => $this->filterDiagnostics($diagnostics, $doc, $tag['start'], $next['end']),
                'edit' => array('changes' => array($uri => array(array(
                    'range' => array(
                        'start' => $doc->offsetToPosition($tag['start']),
                        'end' => $doc->offsetToPosition($next['end']),
                    ),
                    'newText' => $candidate['c2'] . $candidate['sep'] . $candidate['c1'],
                )))),
            );
        }

        // ── with 缺 "="：主动探测（template 参数里的裸 with）──
        foreach ($scan['tags'] as $tag) {
            if (ZpteLsp_SemanticTokensProvider::offsetInRegions($tag['start'], $regions)) {
                continue;
            }
            if (ltrim($tag['name'], '/') !== 'template') {
                continue;
            }
            $with = $this->withMissingEq($doc, $text, $tag, $logicRightLen);
            if ($with === null) {
                continue;
            }
            $actions[] = array(
                'title' => '为 with 传参补 "="',
                'kind' => 'quickfix',
                'isPreferred' => true,
                'edit' => array('changes' => array($uri => array(array(
                    'range' => array(
                        'start' => $doc->offsetToPosition($with['start']),
                        'end' => $doc->offsetToPosition($with['end']),
                    ),
                    'newText' => '=',
                )))),
            );
        }

        return ($actions !== array()) ? $actions : null;
    }

    /**
     * 探测 template 标签的裸 with（缺 "="）
     *
     * 规则：body 里第一个 \bwith\b 之后（跳过空白）遇到 `[` / `{` / 结尾 →
     * 缺 "="（引擎 halt 的两种缺陷形态）；遇到 `=` → 合法；遇到其他字符 →
     * 视为 with 出现在路径字符串里，不误报。
     *
     * @return array|null {start,end} "=" 插入点（start==end）
     */
    private function withMissingEq($doc, $text, $tag, $logicRightLen)
    {
        $bodyStart = $tag['nameEnd'];
        $bodyEnd = $tag['end'] - $logicRightLen;
        if ($bodyEnd <= $bodyStart) {
            return null;
        }
        $body = substr($text, $bodyStart, $bodyEnd - $bodyStart);
        if (!preg_match('/\bwith\b/', $body, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $withEnd = $bodyStart + $m[0][1] + strlen($m[0][0]);
        $rest = ltrim(substr($text, $withEnd, $bodyEnd - $withEnd));
        if ($rest === '' || $rest[0] === '[' || $rest[0] === '{') {
            return array('start' => $withEnd, 'end' => $withEnd);
        }
        return null;
    }

    /**
     * 从指定偏移向后找第一个闭合标签
     * @return array|null {name,start,end,nameStart,nameEnd}
     */
    private function nextCloseTag($text, $from, $family, $data)
    {
        $logicLeft = $data->getLogicLeft();
        $logicRight = $data->getLogicRight();
        $llLen = strlen($logicLeft);
        $lrLen = strlen($logicRight);
        $pos = $from;
        $len = strlen($text);
        while ($pos < $len) {
            $open = strpos($text, $logicLeft, $pos);
            if ($open === false) {
                return null;
            }
            $bodyPos = $open + $llLen;
            if (isset($text[$bodyPos]) && $text[$bodyPos] === '-') {
                $bodyPos += 1;
            }
            if (isset($text[$bodyPos]) && $text[$bodyPos] === '*') {
                // 模板注释：跳到 *}--> 之后
                $end = strpos($text, '*}-->', $bodyPos);
                if ($end === false) {
                    return null;
                }
                $pos = $end + 5;
                continue;
            }
            if (!preg_match('/^(\/?[A-Za-z][A-Za-z0-9_-]*)/', substr($text, $bodyPos, 64), $m)) {
                $pos = $bodyPos + 1;
                continue;
            }
            $name = $m[1];
            $closeIdx = strpos($text, $logicRight, $bodyPos + strlen($name));
            if ($closeIdx === false) {
                return null;
            }
            $tagEnd = $closeIdx + $lrLen;
            if ($name[0] === '/') {
                $tagFamily = substr($name, 1);
                if ($tagFamily === $family) {
                    return array(
                        'name' => $name,
                        'nameStart' => $bodyPos,
                        'nameEnd' => $bodyPos + strlen($name),
                        'start' => $open,
                        'end' => $tagEnd,
                    );
                }
                // 非目标家族的闭合：跳过其跨度
                $pos = $tagEnd;
                continue;
            }
            // 开标签：跳过其跨度
            $pos = $tagEnd;
            continue;
        }
        return null;
    }
    /**
     * 多余闭合的删除编辑：独占一行时连行删除（含换行），否则仅删标签跨度
     *
     * @param ZpteLsp_TextDoc $doc 文档
     * @param string $text 文档全文
     * @param array $tag 多余闭合标签
     * @return array TextEdit 数组
     */
    private function strayDeleteEdits($doc, $text, $tag)
    {
        $startLine = $doc->offsetToLine($tag['start']);
        $lineStart = $doc->getLineStartOffset($startLine);
        $lineText = $doc->getLineText($startLine);
        $prefix = substr($lineText, 0, $tag['start'] - $lineStart);
        $suffixOffset = $tag['end'] - $lineStart;
        $suffix = substr($lineText, $suffixOffset);
        if (trim($prefix) === '' && trim($suffix) === '') {
            $lineLen = ZpteLsp_TextDoc::lineUtf16Length($lineText);
            $lastLine = count($doc->getLines()) - 1;
            $endChar = ($startLine === $lastLine) ? $lineLen : $lineLen + 1; // 含换行
            return array(array(
                'range' => array(
                    'start' => array('line' => $startLine, 'character' => 0),
                    'end' => array('line' => $startLine, 'character' => $endChar),
                ),
                'newText' => '',
            ));
        }
        return array(array(
            'range' => array(
                'start' => $doc->offsetToPosition($tag['start']),
                'end' => $doc->offsetToPosition($tag['end']),
            ),
            'newText' => '',
        ));
    }

    /** 命中缺陷区间的诊断（quickfix 与诊断的关联展示） */
    private function diagnosticsAt($diagnostics, $doc, $start, $end)
    {
        return $this->filterDiagnostics($diagnostics, $doc, $start, $end);
    }

    /** 起点在 minOffset 之后的诊断（末尾补闭合对应全部相关诊断） */
    private function diagnosticsFrom($diagnostics, $doc, $minOffset)
    {
        return $this->filterDiagnostics($diagnostics, $doc, $minOffset, strlen($doc->getText()) + 1);
    }

    private function filterDiagnostics($diagnostics, $doc, $from, $to)
    {
        $out = array();
        foreach ($diagnostics as $diag) {
            if (!isset($diag['range']['start']['line']) || !isset($diag['range']['end']['line'])) {
                continue;
            }
            $startOffset = $doc->positionToOffset($diag['range']['start']);
            $endOffset = $doc->positionToOffset($diag['range']['end']);
            if ($endOffset >= $from && $startOffset <= $to) {
                $out[] = $diag;
            }
        }
        return $out;
    }
}
