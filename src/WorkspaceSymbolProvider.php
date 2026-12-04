<?php
/**
 * workspace/symbol（tplDir 全项目模板 / block / 宏大纲）
 *
 * 递归扫描 tplDir 的模板文件（htm / html / zpte / *.zpte.*，上限 2000 文件）：
 *   - 模板文件   → SymbolKind.File；
 *   - block 指令 → SymbolKind.Field（块名取 name 属性值）；
 *   - macro 指令 → SymbolKind.Function。
 * query 非空时按名称/相对路径不区分大小写包含匹配；结果上限 500 条。
 * literal 保护区内的标签不参与。
 */

class ZpteLsp_WorkspaceSymbolProvider
{
    /** @var string 模板根目录（空串 = 未配置） */
    private $tplDir;
    /** @var ZpteLsp_LanguageData */
    private $data;
    /** @var ZpteLsp_StructureScanner */
    private $scanner;

    public function __construct($tplDir, $data, $scanner)
    {
        $this->tplDir = rtrim((string)$tplDir, "/\\");
        $this->data = $data;
        $this->scanner = $scanner;
    }

    /**
     * @param string $query 查询词（空串 = 全部）
     * @return array|null SymbolInformation 数组
     */
    public function symbols($query)
    {
        if ($this->tplDir === '' || !is_dir($this->tplDir)) {
            return null;
        }
        $query = (string)$query;
        $out = array();
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tplDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        $fileCount = 0;
        foreach ($it as $file) {
            if (!$file->isFile() || $fileCount >= 2000) {
                continue;
            }
            $name = $file->getFilename();
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $isTemplate = in_array($ext, array('htm', 'html', 'zpte'), true) || strpos($name, '.zpte.') !== false;
            if (!$isTemplate) {
                continue;
            }
            $fileCount += 1;
            $path = $file->getPathname();
            $rel = ltrim(str_replace('\\', '/', substr($path, strlen(rtrim($this->tplDir, '/\\')) + 1)), '/');
            $text = @file_get_contents($path);
            if ($text === false || strlen($text) > 524288) {
                continue;
            }
            $doc = new ZpteLsp_TextDoc('file://' . str_replace('\\', '/', $path), $text, null);
            if ($query === '' || stripos($rel, $query) !== false) {
                $out[] = array(
                    'name' => $rel,
                    'kind' => 1, // File
                    'location' => array(
                        'uri' => 'file://' . str_replace('\\', '/', $path),
                        'range' => array('start' => array('line' => 0, 'character' => 0), 'end' => array('line' => 0, 'character' => 0)),
                    ),
                );
            }
            $scan = $this->scanner->scanDocument($text);
            $regions = $this->scanner->collectLiteralRegions($scan['tags'], strlen($text));
            foreach ($scan['tags'] as $tag) {
                if (ZpteLsp_SemanticTokensProvider::offsetInRegions($tag['start'], $regions)) {
                    continue;
                }
                $dirName = ltrim($tag['name'], '/');
                if ($dirName !== 'block' && $dirName !== 'macro' && $dirName !== 'call') {
                    continue;
                }
                $val = $this->nameAttr($text, $tag, strlen($this->data->getLogicRight()));
                if ($val === null) {
                    continue;
                }
                if ($query !== '' && stripos($val['value'], $query) === false) {
                    continue;
                }
                $out[] = array(
                    'name' => $val['value'] . ($dirName === 'call' ? ' (call)' : ''),
                    'kind' => ($dirName === 'macro') ? 12 : 8, // macro=Function, block/call 目标=Field
                    'location' => array(
                        'uri' => 'file://' . str_replace('\\', '/', $path),
                        'range' => array(
                            'start' => $doc->offsetToPosition($tag['start']),
                            'end' => $doc->offsetToPosition($tag['end']),
                        ),
                    ),
                );
                if (count($out) >= 500) {
                    return $out;
                }
            }
        }
        return ($out !== array()) ? $out : null;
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
}
