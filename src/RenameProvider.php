<?php
/**
 * textDocument/rename + prepareRename（block 名 / 宏名）
 *
 * 光标目标与重命名范围：
 *   - block：`<!--{block name="x"}-->` 的 name 值——当前文件 + 继承链
 *     （extends 图的祖先与后代模板）里的同名 block 一并改名；
 *   - macro：`<!--{macro name="f"}-->` 定义与 `<!--{call name="f"}-->` 调用——
 *     宏为全局，tplDir 全部模板一并改名。
 *
 * literal 保护区内的标签不参与；tplDir 未配置时仅当前文件。
 * 新名字限制：字母/数字/下划线/点/连字符（防引号、定界符注入）。
 */

class ZpteLsp_RenameProvider
{
    /** @var string 模板根目录（空串 = 未配置） */
    private $tplDir;
    /** @var ZpteLsp_LanguageData */
    private $data;
    /** @var ZpteLsp_StructureScanner */
    private $scanner;
    /** @var ZpteLsp_DefinitionProvider|null 路径解析复用（extends 图构建） */
    private $definition;

    public function __construct($tplDir, $data, $scanner, $definition)
    {
        $this->tplDir = rtrim((string)$tplDir, "/\\");
        $this->data = $data;
        $this->scanner = $scanner;
        $this->definition = $definition;
    }

    /**
     * textDocument/prepareRename
     * @param ZpteLsp_TextDoc $doc
     * @param array $position
     * @return array|null {range, placeholder}
     */
    public function prepareRename($doc, $position)
    {
        $target = $this->findTarget($doc, $position);
        if ($target === null) {
            return null;
        }
        return array(
            'range' => array(
                'start' => $doc->offsetToPosition($target['start']),
                'end' => $doc->offsetToPosition($target['end']),
            ),
            'placeholder' => $target['old'],
        );
    }

    /**
     * textDocument/rename
     * @param ZpteLsp_TextDoc $doc
     * @param array $position
     * @param string $newName
     * @return array|null WorkspaceEdit {changes:{uri:[TextEdit]}}
     */
    public function rename($doc, $position, $newName)
    {
        if (!is_string($newName) || !preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]*$/', $newName)) {
            return null;
        }
        $target = $this->findTarget($doc, $position);
        if ($target === null) {
            return null;
        }
        $uri = $doc->getUri();
        $changes = array($uri => array(array(
            'range' => array(
                'start' => $doc->offsetToPosition($target['start']),
                'end' => $doc->offsetToPosition($target['end']),
            ),
            'newText' => $newName,
        )));

        if ($this->tplDir === '') {
            return array('changes' => $changes);
        }

        $selfPath = $this->normalizePath($this->uriToPath($uri));
        $files = array();
        if ($target['kind'] === 'block') {
            $files = $this->inheritanceChain($uri);
        } else {
            $files = $this->allTemplateFiles();
        }

        foreach ($files as $fileUri => $path) {
            if ($fileUri === $uri) {
                continue; // 当前文件已在上面
            }
            $text = @file_get_contents($path);
            if ($text === false || strlen($text) > 524288) {
                continue;
            }
            $scan = $this->scanner->scanDocument($text);
            $regions = $this->scanner->collectLiteralRegions($scan['tags'], strlen($text));
            $logicRightLen = strlen($this->data->getLogicRight());
            $edits = array();
            foreach ($scan['tags'] as $tag) {
                if (ZpteLsp_SemanticTokensProvider::offsetInRegions($tag['start'], $regions)) {
                    continue;
                }
                if ($this->normalizePath($this->uriToPath($fileUri)) === $selfPath) {
                    continue; // 当前文件已按 doc uri 记账，避免符号链接路径重复
                }
                if ($target['kind'] === 'block' && ltrim($tag['name'], '/') !== 'block') {
                    continue;
                }
                if ($target['kind'] === 'macro' && !in_array($tag['name'], array('macro', 'call'), true)) {
                    continue;
                }
                $val = $this->nameAttr($text, $tag, $logicRightLen);
                if ($val === null || $val['value'] !== $target['old']) {
                    continue;
                }
                $edits[] = array(
                    'range' => array(
                        'start' => $this->offsetPosition($text, $val['start']),
                        'end' => $this->offsetPosition($text, $val['end']),
                    ),
                    'newText' => $newName,
                );
            }
            if (count($edits) > 0) {
                $changes[$fileUri] = $edits;
            }
        }
        return array('changes' => $changes);
    }

    /**
     * 光标目标：block / macro / call 的 name 值区间
     * @return array|null {kind, old, start, end}
     */
    private function findTarget($doc, $position)
    {
        $text = $doc->getText();
        $offset = $doc->positionToOffset($position);
        $scan = $this->scanner->scanDocument($text);
        $regions = $this->scanner->collectLiteralRegions($scan['tags'], strlen($text));
        foreach ($scan['tags'] as $tag) {
            if (ZpteLsp_SemanticTokensProvider::offsetInRegions($tag['start'], $regions)) {
                continue;
            }
            if ($offset < $tag['start'] || $offset >= $tag['end']) {
                continue;
            }
            $name = ltrim($tag['name'], '/');
            if ($name === 'block') {
                $val = $this->nameAttr($text, $tag);
                if ($val !== null) {
                    return array('kind' => 'block', 'old' => $val['value'], 'start' => $val['start'], 'end' => $val['end']);
                }
            }
            if ($name === 'macro' || $name === 'call') {
                $val = $this->nameAttr($text, $tag);
                if ($val !== null) {
                    return array('kind' => 'macro', 'old' => $val['value'], 'start' => $val['start'], 'end' => $val['end']);
                }
            }
            return null; // 光标在其他指令内：不重命名
        }
        return null;
    }

    /** 标签 body 内 name 属性值与绝对字节区间 */
    private function nameAttr($text, $tag)
    {
        $logicRightLen = strlen($this->data->getLogicRight());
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

    /** 文本绝对偏移 → LSP 位置（复用 TextDoc 的换算规则） */
    private function offsetPosition($text, $offset)
    {
        $doc = new ZpteLsp_TextDoc('file://tmp', $text, null);
        return $doc->offsetToPosition($offset);
    }

    /** 继承链文件集：当前文件 + extends 图的祖先与后代（tplDir 限定） */
    private function inheritanceChain($uri)
    {
        $map = $this->templateFileMap();
        $byPath = array();
        foreach ($map as $uriX => $path) {
            $byPath[$uriX] = $path;
        }
        $currentPath = $this->uriToPath($uri);
        $extendsOf = array(); // path => 父模板 path
        foreach ($map as $uriX => $path) {
            $text = @file_get_contents($path);
            if ($text === false) {
                continue;
            }
            $scan = $this->scanner->scanDocument($text);
            foreach ($scan['tags'] as $tag) {
                if (ltrim($tag['name'], '/') === 'extends') {
                    $arg = ZpteLsp_DocumentLinkProvider::parsePathArg($text, $tag, strlen($this->data->getLogicRight()));
                    if ($arg !== null && $this->definition !== null) {
                        $resolved = $this->definition->resolvePath($arg['path']);
                        if ($resolved !== null) {
                            $extendsOf[$path] = $resolved;
                        }
                    }
                    break;
                }
            }
        }
        $set = array($currentPath, $uri);
        // 祖先
        $cursor = $currentPath;
        $guard = 0;
        while (isset($extendsOf[$cursor]) && $guard < 64) {
            $cursor = $extendsOf[$cursor];
            $set[] = $cursor;
            $guard += 1;
        }
        // 后代
        $changed = true;
        $descendants = array($currentPath);
        $guard = 0;
        while ($changed && $guard < 64) {
            $changed = false;
            $guard += 1;
            foreach ($extendsOf as $child => $parent) {
                if (in_array($parent, $descendants, true) && !in_array($child, $descendants, true)) {
                    $descendants[] = $child;
                    $changed = true;
                }
            }
        }
        $out = array();
        foreach ($byPath as $uriX => $path) {
            if (in_array($path, $set, true)) {
                $out[$uriX] = $path;
            }
        }
        return $out;
    }

    /** tplDir 全部模板（uri => path；宏全局改名用） */
    private function allTemplateFiles()
    {
        return $this->templateFileMap();
    }

    private function templateFileMap()
    {
        $out = array();
        $root = $this->tplDir;
        if ($root === '' || !is_dir($root)) {
            return $out;
        }
        $count = 0;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $name = $file->getFilename();
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $isZpte = ($ext === 'zpte') || (strpos($name, '.zpte.') !== false);
            if (!$isZpte && !in_array($ext, array('htm', 'html'), true)) {
                continue;
            }
            if ($count >= 2000) {
                break;
            }
            $count += 1;
            $pathname = $this->normalizePath($file->getPathname());
            $out['file://' . str_replace('\\', '/', $pathname)] = $pathname;
        }
        return $out;
    }

    private function uriToPath($uri)
    {
        $path = $uri;
        $scheme = strpos($uri, '://');
        if ($scheme !== false) {
            $path = substr($uri, $scheme + 3);
        }
        return $this->normalizePath(urldecode($path));
    }

    /** 路径规范化（realpath 解析符号链接；不存在时原样返回） */
    private function normalizePath($path)
    {
        $real = realpath($path);
        return ($real !== false) ? $real : $path;
    }
}
