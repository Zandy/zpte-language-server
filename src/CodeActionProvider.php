<?php
/**
 * textDocument/codeAction（结构诊断快速修复）
 *
 * 基于标签序列自行计算两类结构缺陷（literal 保护区内的标签跳过）：
 *   1. 多余闭合标签（栈空 / 家族不匹配）→ 删除该闭合标签（独占一行时连行删除）；
 *   2. 未闭合块（EOF 时栈非空）→ 在文档末尾按后开先闭顺序补全部闭合标签。
 *
 * 与诊断的关联：context.diagnostics 中 range 覆盖缺陷位置的条目会被挂到
 * 对应 CodeAction 上（kind = quickfix）。交错嵌套（ZTE103）的重排暂不提供。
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

        $stack = array();
        $stray = array();
        foreach ($scan['tags'] as $tag) {
            if (ZpteLsp_SemanticTokensProvider::offsetInRegions($tag['start'], $regions)) {
                continue;
            }
            if ($tag['isClose']) {
                $n = count($stack);
                if ($n === 0 || $this->data->closeTagOf($stack[$n - 1]['name']) !== $tag['name']) {
                    $stray[] = $tag;
                    continue;
                }
                array_pop($stack);
                continue;
            }
            if ($this->data->isBlockDirective($tag['name'])) {
                $stack[] = $tag;
            }
        }

        $diagnostics = array();
        if (isset($params['context']['diagnostics']) && is_array($params['context']['diagnostics'])) {
            $diagnostics = $params['context']['diagnostics'];
        }

        $actions = array();
        foreach ($stray as $tag) {
            $actions[] = array(
                'title' => '删除多余的闭合标签 <!--{' . $tag['name'] . '}-->',
                'kind' => 'quickfix',
                'isPreferred' => true,
                'diagnostics' => $this->diagnosticsAt($diagnostics, $doc, $tag['start'], $tag['end']),
                'edit' => array('changes' => array($uri => $this->strayDeleteEdits($doc, $text, $tag))),
            );
        }
        if (count($stack) > 0) {
            // 后开先闭：栈序为外→内，闭合顺序需内→外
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
                'diagnostics' => $this->diagnosticsFrom($diagnostics, $doc, $minOffset),
                'edit' => array('changes' => array($uri => array(array(
                    'range' => array(
                        'start' => $doc->offsetToPosition(strlen($text)),
                        'end' => $doc->offsetToPosition(strlen($text)),
                    ),
                    'newText' => $insert,
                )))),
            );
        }
        return ($actions !== array()) ? $actions : null;
    }

    /** 多余闭合的删除编辑：独占一行时连行删除（含换行），否则仅删标签跨度 */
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
