<?php
/**
 * textDocument/documentHighlight（同文件块指令高亮）
 *
 * 光标位于逻辑标签（开/闭/分支标记）上时，高亮同一块的：
 *   - 开标签名、闭标签名、各分支标记名（if → else → /if）；
 * 光标位于非块指令（set/template/call 等单 token）上时，高亮全文档同名标签。
 * literal 保护区内的标签不参与。
 */

class ZpteLsp_DocumentHighlightProvider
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
     * @param array $position LSP 位置
     * @return array|null DocumentHighlight 数组（{range}）
     */
    public function highlights($doc, $position)
    {
        $text = $doc->getText();
        $offset = $doc->positionToOffset($position);
        $scan = $this->scanner->scanDocument($text);
        $regions = $this->scanner->collectLiteralRegions($scan['tags'], strlen($text));

        $tag = $this->tagAt($scan['tags'], $offset, $regions);
        if ($tag === null) {
            return null;
        }
        $name = ltrim($tag['name'], '/');
        $isMarker = $this->data->isMarkerDirective($name);
        if ($this->data->isBlockDirective($name) || $isMarker) {
            $roots = $this->scanner->pairBlocks($scan['tags']);
            $node = $this->findNodeByOffset($roots, $offset);
            if ($node === null) {
                // 未闭合块/游离标记不在配对树里：高亮该标签自身
                return array($this->highlight($doc, $tag));
            }
            $spans = array();
            $spans[] = $this->nameSpan($node['open']);
            foreach ($node['markers'] as $marker) {
                $spans[] = $this->nameSpan($marker);
            }
            if ($node['close'] !== null) {
                $spans[] = $this->nameSpan($node['close']);
            }
            $out = array();
            foreach ($spans as $span) {
                $out[] = array('range' => array(
                    'start' => $doc->offsetToPosition($span[0]),
                    'end' => $doc->offsetToPosition($span[1]),
                ));
            }
            return ($out !== array()) ? $out : null;
        }
        // 非块指令：全文档同名标签
        $out = array();
        foreach ($scan['tags'] as $t) {
            if (ZpteLsp_SemanticTokensProvider::offsetInRegions($t['start'], $regions)) {
                continue;
            }
            if (ltrim($t['name'], '/') === $name) {
                $out[] = array('range' => array(
                    'start' => $doc->offsetToPosition($t['nameStart']),
                    'end' => $doc->offsetToPosition($t['nameEnd']),
                ));
            }
        }
        return ($out !== array()) ? $out : null;
    }

    /** 光标所在标签（区间含定界符与名字；literal 内排除） */
    private function tagAt($tags, $offset, $regions)
    {
        foreach ($tags as $tag) {
            if (ZpteLsp_SemanticTokensProvider::offsetInRegions($tag['start'], $regions)) {
                continue;
            }
            if ($offset >= $tag['start'] && $offset < $tag['end']) {
                return $tag;
            }
        }
        return null;
    }

    /** 在配对树中定位包含偏移的块节点（开/闭/标记跨度） */
    private function findNodeByOffset($nodes, $offset)
    {
        foreach ($nodes as $node) {
            if ($offset >= $node['open']['start'] && $offset < $node['open']['end']) {
                return $node;
            }
            if ($node['close'] !== null && $offset >= $node['close']['start'] && $offset < $node['close']['end']) {
                return $node;
            }
            foreach ($node['markers'] as $marker) {
                if ($offset >= $marker['start'] && $offset < $marker['end']) {
                    return $node;
                }
            }
            $inner = $this->findNodeByOffset($node['children'], $offset);
            if ($inner !== null) {
                return $inner;
            }
        }
        return null;
    }

    private function nameSpan($tag)
    {
        return array($tag['nameStart'], $tag['nameEnd']);
    }

    private function highlight($doc, $tag)
    {
        return array('range' => array(
            'start' => $doc->offsetToPosition($tag['nameStart']),
            'end' => $doc->offsetToPosition($tag['nameEnd']),
        ));
    }
}
