<?php
/**
 * textDocument/hover（指令 / 过滤器 / is 测试类型 / is 关键字）
 *
 * 悬停优先级（对齐 zpte-vscode providers/hover.js）：
 *   1. is 关键字     → is 测试总览；
 *   2. is 测试类型   → `is [not] <type>` 命中 isTypes；
 *   3. 过滤器        → 前缀为 `|` 的名称命中 filters；
 *   4. 指令名        → 逻辑标签内名称（含闭合标签 /if）命中 directives。
 *
 * 返回 MarkupContent（markdown）+ 悬停词的 range；上下文不匹配返回 null。
 */

class ZpteLsp_HoverProvider
{
    /** @var ZpteLsp_LanguageData */
    private $data;

    /**
     * @param ZpteLsp_LanguageData $data 语言数据
     */
    public function __construct($data)
    {
        $this->data = $data;
    }

    /**
     * 计算悬停内容
     *
     * @param ZpteLsp_TextDoc $doc 文档
     * @param array $position LSP 位置
     * @return array|null {contents:{kind,value},range:{start,end}}
     */
    public function hover($doc, $position)
    {
        $token = $this->findToken($doc, $position);
        if ($token === null) {
            return null;
        }

        $word = $token['token'];
        $kind = $token['kind'];
        $prevText = $token['prevText'];

        // 1) is 关键字总览
        if ($kind === 'logic' && strtolower($word) === 'is') {
            return $this->build($this->data->isOverviewMarkdown(), $token['range']);
        }

        // 2) is 测试类型：`is <type>` / `is not <type>`
        if ($kind === 'logic' && preg_match('/\bis\s+(?:not\s+)?$/i', $prevText)) {
            $isType = $this->data->getIsType($word);
            if ($isType !== null) {
                return $this->build($this->data->isTypeMarkdown($isType), $token['range']);
            }
        }

        // 3) 过滤器：`|name`
        if (substr($prevText, -1) === '|') {
            $filter = $this->data->getFilter($word);
            if ($filter !== null) {
                return $this->build($this->data->filterMarkdown($filter), $token['range']);
            }
        }

        // 4) 指令名（含闭合标签 /if）
        if ($kind === 'logic') {
            $directive = $this->data->getDirective($word);
            if ($directive !== null) {
                return $this->build($this->data->directiveMarkdown($directive), $token['range']);
            }
        }

        return null;
    }

    /**
     * 组装 LSP Hover
     * @param string $markdown 文档内容
     * @param array $range 悬停词范围
     * @return array
     */
    private function build($markdown, $range)
    {
        return array(
            'contents' => array('kind' => 'markdown', 'value' => $markdown),
            'range' => $range,
        );
    }

    /**
     * 定位光标下的名称 token
     *
     * @param ZpteLsp_TextDoc $doc 文档
     * @param array $position LSP 位置
     * @return array|null {token,range,kind,prevText}
     */
    private function findToken($doc, $position)
    {
        $context = $this->data->getContext($doc, $position);
        $kind = $context['kind'];
        if ($kind !== 'logic' && $kind !== 'output') {
            return null;
        }
        $text = $doc->getText();
        $offset = $doc->positionToOffset($position);
        $len = strlen($text);

        // 名称字符：字母数字下划线连字符（与引擎指令名一致）
        $isWordChar = function ($ch) {
            return $ch !== null && preg_match('/[A-Za-z0-9_-]/', $ch) === 1;
        };
        $charAt = function ($o) use ($text, $len) {
            return ($o >= 0 && $o < $len) ? $text[$o] : null;
        };

        $start = $offset;
        $end = $offset;
        // 光标正停在闭合标签的 `/` 上：`<!--{/if}` 的 `/` 属于名称
        if ($charAt($offset) === '/' && $isWordChar($charAt($offset + 1))) {
            $end = $offset + 1;
        }
        while ($start > 0 && $isWordChar($charAt($start - 1))) {
            $start -= 1;
        }
        while ($end < $len && $isWordChar($charAt($end))) {
            $end += 1;
        }
        if ($start === $end) {
            return null;
        }
        // 闭合标签：`<!--{/if}` 的 `/` 属于名称
        if ($start > 0 && $text[$start - 1] === '/') {
            $start -= 1;
        }
        $token = substr($text, $start, $end - $start);
        $prevText = substr($text, max(0, $start - 24), $start - max(0, $start - 24));
        return array(
            'token' => $token,
            'range' => array(
                'start' => $doc->offsetToPosition($start),
                'end' => $doc->offsetToPosition($end),
            ),
            'kind' => $kind,
            'prevText' => $prevText,
        );
    }
}
