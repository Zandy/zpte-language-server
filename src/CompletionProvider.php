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

    /**
     * @param ZpteLsp_LanguageData $data 语言数据
     */
    public function __construct($data)
    {
        $this->data = $data;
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
     * 转义 LSP 片段语法中的 $ 与 }（占位默认值按字面文本插入）
     * @param string $text 占位文本
     * @return string
     */
    private function escapeSnippet($text)
    {
        return str_replace(array('$', '}'), array('\$', '\}'), (string)$text);
    }
}
