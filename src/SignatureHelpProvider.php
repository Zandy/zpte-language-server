<?php
/**
 * textDocument/signatureHelp（指令 / 过滤器签名）
 *
 * 光标上下文（LanguageData::getContext）：
 *   - 输出体（{$v|filter:args}）→ 按引号感知的顶层 | 定位所在过滤器段，
 *     段首名命中 filters → 签名 label = |name:默认参数，文档 = 过滤器 Markdown；
 *   - 逻辑标签参数体 → 指令名命中 directives → 签名 label = syntax（缺省 name args），
 *     文档 = 指令 Markdown。
 * activeSignature 恒 0（单一签名）；activeParameter 暂 0。
 */

class ZpteLsp_SignatureHelpProvider
{
    /** @var ZpteLsp_LanguageData */
    private $data;

    public function __construct($data)
    {
        $this->data = $data;
    }

    /**
     * @param ZpteLsp_TextDoc $doc 文档
     * @param array $position LSP 位置
     * @return array|null SignatureHelp
     */
    public function signatureHelp($doc, $position)
    {
        $ctx = $this->data->getContext($doc, $position);
        if ($ctx['kind'] === 'output') {
            return $this->filterSignature($doc, $position, $ctx);
        }
        if ($ctx['kind'] === 'logic') {
            return $this->directiveSignature($ctx);
        }
        return null;
    }

    /** 过滤器签名：光标所在顶层段以 |name 开头且命中 filters */
    private function filterSignature($doc, $position, $ctx)
    {
        $text = $doc->getText();
        $bodyStart = $ctx['bodyStart'];
        $offset = $doc->positionToOffset($position);
        $body = substr($text, $bodyStart, $offset - $bodyStart);
        // 取最后一个未引号 | 之后的段（引号内 | 不切）
        $segStart = 0;
        $inQuote = null;
        $len = strlen($body);
        for ($i = 0; $i < $len; $i++) {
            $char = $body[$i];
            if ($inQuote !== null) {
                if ($char === '\\') {
                    $i += 1;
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
                $segStart = $i + 1;
            }
        }
        $segment = substr($body, $segStart);
        if (!preg_match('/^\s*([A-Za-z_][A-Za-z0-9_]*)/', $segment, $m)) {
            return null;
        }
        $filter = $this->data->getFilter($m[1]);
        if ($filter === null) {
            // 输入未完成（如 `|tru`）→ 按前缀命中过滤器（编辑器体验：边打边出签名）
            foreach ($this->data->getFilters() as $candidate) {
                if (stripos($candidate['name'], $m[1]) === 0) {
                    $filter = $candidate;
                    break;
                }
            }
            if ($filter === null) {
                return null;
            }
        }
        $label = '|' . $filter['name'] . (($filter['args'] !== '') ? ':' . $filter['args'] : '');
        return array(
            'signatures' => array(array(
                'label' => $label,
                'documentation' => array('kind' => 'markdown', 'value' => $this->data->filterMarkdown($filter)),
            )),
            'activeSignature' => 0,
            'activeParameter' => 0,
        );
    }

    /** 指令签名：逻辑标签内首词命中 directives */
    private function directiveSignature($ctx)
    {
        $body = $ctx['body'];
        if ($body !== '' && $body[0] === '/') {
            $body = substr($body, 1); // 闭合标签签名同开标签
        }
        if (!preg_match('/^([A-Za-z][A-Za-z0-9_-]*)/', $body, $m)) {
            return null;
        }
        $directive = $this->data->getDirective($m[1]);
        if ($directive === null) {
            return null;
        }
        $label = ($directive['syntax'] !== '') ? $directive['syntax']
            : $directive['name'] . (($directive['args'] !== '') ? ' ' . $directive['args'] : '');
        return array(
            'signatures' => array(array(
                'label' => $label,
                'documentation' => array('kind' => 'markdown', 'value' => $this->data->directiveMarkdown($directive)),
            )),
            'activeSignature' => 0,
            'activeParameter' => 0,
        );
    }
}
