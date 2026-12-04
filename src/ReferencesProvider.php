<?php
/**
 * textDocument/references（block / 宏 / include 路径引用查找）
 *
 * 光标目标 → 全 tplDir 引用（含声明处）：
 *   - block 名      → 模板继承链内所有 `<!--{block name="x"}-->`；
 *   - 宏名          → 全模板的 `<!--{macro name="x"}-->` 与 `<!--{call name="x"}-->`；
 *   - include 路径  → 指向同一目标文件的所有路径指令标签。
 *
 * 引用语义为「工程内全部出现位置」的保守近似：block 按继承链界定范围，
 * 宏 / include 按 tplDir 全量。literal 保护区内的命中不参与。
 */

class ZpteLsp_ReferencesProvider
{
    /** @var string 模板根目录（空串 = 未配置） */
    private $tplDir;
    /** @var ZpteLsp_LanguageData */
    private $data;
    /** @var ZpteLsp_StructureScanner */
    private $scanner;
    /** @var ZpteLsp_DefinitionProvider|null 路径解析复用 */
    private $definition;

    public function __construct($tplDir, $data, $scanner, $definition)
    {
        $this->tplDir = rtrim((string)$tplDir, "/\\");
        $this->data = $data;
        $this->scanner = $scanner;
        $this->definition = $definition;
    }

    /**
     * @param ZpteLsp_TextDoc $doc 文档
     * @param array $position LSP 位置
     * @param array $context {includeDeclaration?:bool}
     * @return array|null Location 数组
     */
    public function references($doc, $position, $context)
    {
        $target = $this->targetAt($doc, $position);
        if ($target === null) {
            return null;
        }
        // includeDeclaration=false：排除光标所在的出现点（保守口径——
        // 把当前命中视为声明出现；块/宏的「真定义」判定交由调用方语义）
        $excludeOrigin = !isset($context['includeDeclaration']) || !$context['includeDeclaration'];
        $originUri = $doc->getUri();
        $originStart = isset($target['start']) ? $target['start'] : -1;
        $originEnd = isset($target['end']) ? $target['end'] : -1;
        if ($this->tplDir === '') {
            return null;
        }
        $locations = array();
        $files = $this->templateFiles();
        foreach ($files as $uri => $path) {
            $text = @file_get_contents($path);
            if ($text === false || strlen($text) > 524288) {
                continue;
            }
            $scan = $this->scanner->scanDocument($text);
            $regions = $this->scanner->collectLiteralRegions($scan['tags'], strlen($text));
            $logicRightLen = strlen($this->data->getLogicRight());
            foreach ($scan['tags'] as $tag) {
                if (ZpteLsp_SemanticTokensProvider::offsetInRegions($tag['start'], $regions)) {
                    continue;
                }
                $name = ltrim($tag['name'], '/');
                $hit = null;
                if ($target['kind'] === 'path' && in_array($name, array('template', 'include', 'include_once', 'extends'), true)) {
                    $arg = ZpteLsp_DocumentLinkProvider::parsePathArg($text, $tag, $logicRightLen);
                    if ($arg !== null) {
                        $resolved = ($this->definition !== null) ? $this->definition->resolvePath($arg['path']) : null;
                        if ($resolved !== null && $resolved === $target['resolvedPath']) {
                            $hit = array('start' => $arg['start'], 'end' => $arg['end']);
                        }
                    }
                }
                if ($target['kind'] === 'block' && ltrim($tag['name'], '/') === 'block') {
                    $val = $this->nameAttr($text, $tag, $logicRightLen);
                    if ($val !== null && $val['value'] === $target['name']) {
                        $hit = array('start' => $val['start'], 'end' => $val['end']);
                    }
                }
                if ($target['kind'] === 'macro' && in_array($tag['name'], array('macro', 'call'), true)) {
                    $val = $this->nameAttr($text, $tag, $logicRightLen);
                    if ($val !== null && $val['value'] === $target['name']) {
                        $hit = array('start' => $val['start'], 'end' => $val['end']);
                    }
                }
                if (
                    $hit !== null
                    && !($excludeOrigin && $uri === $originUri && $hit['start'] === $originStart && $hit['end'] === $originEnd)
                ) {
                    $locations[] = array(
                        'uri' => $uri,
                        'range' => array(
                            'start' => $doc->offsetToPosition($hit['start']),
                            'end' => $doc->offsetToPosition($hit['end']),
                        ),
                    );
                }
            }
        }
        return ($locations !== array()) ? $locations : null;
    }

    /**
     * 光标目标：路径指令 / block / 宏（声明与调用共用判定）
     * @return array|null {kind, name?, resolvedPath?, start, end}
     */
    private function targetAt($doc, $position)
    {
        $text = $doc->getText();
        $offset = $doc->positionToOffset($position);
        $scan = $this->scanner->scanDocument($text);
        $regions = $this->scanner->collectLiteralRegions($scan['tags'], strlen($text));
        $logicRightLen = strlen($this->data->getLogicRight());
        foreach ($scan['tags'] as $tag) {
            if (ZpteLsp_SemanticTokensProvider::offsetInRegions($tag['start'], $regions)) {
                continue;
            }
            if ($offset < $tag['start'] || $offset >= $tag['end']) {
                continue;
            }
            $name = ltrim($tag['name'], '/');
            if (in_array($name, array('template', 'include', 'include_once', 'extends'), true)) {
                $arg = ZpteLsp_DocumentLinkProvider::parsePathArg($text, $tag, $logicRightLen);
                if ($arg === null) {
                    return null;
                }
                $resolved = ($this->definition !== null) ? $this->definition->resolvePath($arg['path']) : null;
                if ($resolved !== null) {
                    return array('kind' => 'path', 'resolvedPath' => $resolved, 'start' => $arg['start'], 'end' => $arg['end']);
                }
                return null;
            }
            if ($name === 'block' || $name === 'macro' || $name === 'call') {
                $val = $this->nameAttr($text, $tag, $logicRightLen);
                if ($val !== null) {
                    return array('kind' => $name === 'block' ? 'block' : 'macro', 'name' => $val['value'], 'start' => $val['start'], 'end' => $val['end']);
                }
            }
            return null;
        }
        return null;
    }

    /** 标签 body 内 name 属性值与绝对字节区间 */
    private function nameAttr($text, $tag, $logicRightLen)
    {
        $bodyStart = $tag['nameEnd'];
        $bodyEnd = $tag['end'] - $logicRightLen;
        if ($bodyEnd <= $bodyStart) {
            return null;
        }
        $body = substr($text, $bodyStart, $bodyEnd - $bodyStart);
        if (!preg_match('/\bname\s*=\s*(["\'])([^"\']+)\1/', $body, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $start = $bodyStart + $m[2][1];
        $end = $start + strlen($m[2][0]);
        return array('value' => $m[2][0], 'start' => $start, 'end' => $end);
    }

    /** tplDir 模板清单（uri => path；路径规范化，上限 2000 文件） */
    private function templateFiles()
    {
        $out = array();
        if ($this->tplDir === '' || !is_dir($this->tplDir)) {
            return $out;
        }
        $count = 0;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tplDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $file) {
            if (!$file->isFile() || $count >= 2000) {
                continue;
            }
            $name = $file->getFilename();
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $isZpte = ($ext === 'zpte') || (strpos($name, '.zpte.') !== false);
            if (!$isZpte && !in_array($ext, array('htm', 'html'), true)) {
                continue;
            }
            $count += 1;
            $path = str_replace('\\', '/', $file->getPathname());
            $out['file://' . $path] = $path;
        }
        return $out;
    }
}
