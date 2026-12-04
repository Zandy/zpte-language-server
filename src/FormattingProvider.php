<?php
/**
 * textDocument/formatting（保守的块结构缩进）
 *
 * 只调整「以逻辑标签起始的行」的前导缩进到块深度，其余行（普通 HTML 文本、
 * literal / php 保护区、栅栏展示上下文）一律不动——安全优先：
 *   - 开标签 / 分支标记行：缩进 = 当前深度；
 *   - 闭标签行：缩进 = 深度 - 1；
 *   - 同行含闭标签时整行按闭包后深度；
 *   - 无逻辑标签的行不改缩进，也不影响深度。
 * 输出为逐行前导缩进的 TextEdit（不改行尾、不重排行序）。
 */

class ZpteLsp_FormattingProvider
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
     * @param array $options {tabSize:int, insertSpaces:bool}
     * @return array|null TextEdit 数组（无变更返回 null）
     */
    public function format($doc, $options)
    {
        $tabSize = (isset($options['tabSize']) && (int)$options['tabSize'] > 0) ? (int)$options['tabSize'] : 2;
        $insertSpaces = !isset($options['insertSpaces']) || $options['insertSpaces'] !== false;

        $text = $doc->getText();
        $scan = $this->scanner->scanDocument($text);
        $regions = $this->scanner->collectLiteralRegions($scan['tags'], strlen($text));
        $tags = $scan['tags'];

        // 行起点偏移表
        $rawLines = explode("\n", $text);
        $starts = array();
        $acc = 0;
        foreach ($rawLines as $raw) {
            $starts[] = $acc;
            $acc += strlen($raw) + 1; // +1 = "\n"
        }
        $lastLine = count($rawLines) - 1;

        $edits = array();
        $depth = 0;
        $tagIndex = 0;
        $tagCount = count($tags);

        foreach ($rawLines as $lineIndex => $raw) {
            $lineStart = $starts[$lineIndex];
            $lineEnd = ($lineIndex === $lastLine) ? strlen($text) : $lineStart + strlen($raw);

            // 本行的逻辑标签（literal 保护区内的标签跳过：内容透传，不计深度）
            $tagsOnLine = array();
            while ($tagIndex < $tagCount && $tags[$tagIndex]['start'] < $lineEnd) {
                $tag = $tags[$tagIndex];
                $tagIndex += 1;
                if (ZpteLsp_SemanticTokensProvider::offsetInRegions($tag['start'], $regions)) {
                    continue;
                }
                if ($tag['start'] >= $lineStart) {
                    $tagsOnLine[] = $tag;
                }
            }

            if (count($tagsOnLine) === 0) {
                continue; // 无指令行：不动，也不影响深度
            }
            $hasClose = false;
            foreach ($tagsOnLine as $tag) {
                if ($tag['isClose']) {
                    $hasClose = true;
                }
            }

            $depthAtStart = $depth;
            foreach ($tagsOnLine as $tag) {
                if ($tag['isClose']) {
                    $depth = max(0, $depth - 1);
                } elseif ($this->data->isBlockDirective($tag['name'])) {
                    $depth += 1;
                }
            }
            $intendedDepth = $hasClose ? $depth : $depthAtStart;
            $indent = $insertSpaces
                ? str_repeat(' ', $tabSize * $intendedDepth)
                : str_repeat("\t", $intendedDepth);

            if (preg_match('/^[ \t]*/', $raw, $m)) {
                $actual = $m[0];
                if ($actual !== $indent) {
                    $edits[] = array(
                        'range' => array(
                            'start' => array('line' => $lineIndex, 'character' => 0),
                            'end' => array('line' => $lineIndex, 'character' => $tabSize * 0 + strlen($actual)),
                        ),
                        'newText' => $indent,
                    );
                }
            }
        }
        return ($edits !== array()) ? $edits : null;
    }
}
