<?php
/**
 * textDocument/inlayHint（路径指令的解析结果提示）
 *
 * include / include_once / template / extends 的路径参数无扩展名时引擎自动补
 * .htm——补齐发生的标签行尾给出行内提示「→ 目标文件名」，所见路径与真实目标
 * 不一致时一眼可见。解析失败的路径不产提示。
 */

class ZpteLsp_InlayHintProvider
{
    /** @var string 模板根目录（空串 = 未配置） */
    private $tplDir;
    /** @var ZpteLsp_DefinitionProvider|null 路径解析复用 */
    private $definition;
    /** @var ZpteLsp_StructureScanner */
    private $scanner;
    /** @var ZpteLsp_LanguageData */
    private $data;

    public function __construct($tplDir, $definition, $scanner, $data)
    {
        $this->tplDir = rtrim((string)$tplDir, "/\\");
        $this->definition = $definition;
        $this->scanner = $scanner;
        $this->data = $data;
    }

    /**
     * @param ZpteLsp_TextDoc $doc 文档
     * @return array|null InlayHint 数组
     */
    public function inlayHints($doc)
    {
        if ($this->tplDir === '' || $this->definition === null || $this->scanner === null || $this->data === null) {
            return null;
        }
        $text = $doc->getText();
        $scan = $this->scanner->scanDocument($text);
        $literalRegions = $this->scanner->collectLiteralRegions($scan['tags'], strlen($text));
        $logicRightLen = strlen($this->data->getLogicRight());

        $hints = array();
        foreach ($scan['tags'] as $tag) {
            if (ZpteLsp_SemanticTokensProvider::offsetInRegions($tag['start'], $literalRegions)) {
                continue;
            }
            $name = ltrim($tag['name'], '/');
            if (!in_array($name, array('template', 'include', 'include_once', 'extends'), true)) {
                continue;
            }
            $arg = ZpteLsp_DocumentLinkProvider::parsePathArg($text, $tag, $logicRightLen);
            if ($arg === null) {
                continue;
            }
            $target = $this->definition->resolvePath($arg['path']);
            if ($target === null) {
                continue;
            }
            $typed = basename(str_replace('\\', '/', $arg['path']));
            $resolved = basename(str_replace('\\', '/', $target));
            if ($typed === $resolved) {
                continue; // 所见即所得，无需提示
            }
            $hints[] = array(
                'position' => $doc->offsetToPosition($tag['end']),
                'label' => '→ ' . $resolved,
                'tooltip' => $target,
                'paddingLeft' => true,
            );
        }
        return ($hints !== array()) ? $hints : null;
    }
}
