<?php
/**
 * textDocument/documentLink（include / include_once / template / extends 路径可点击跳转）
 *
 * 扫描文档中的路径指令标签，解析目标模板文件（tplDir + 自动补 .htm + 越界防护，
 * 与 definition 同一解析实现），产出 DocumentLink：
 *   - range：路径参数区间（不含引号）
 *   - target：目标文件 URI
 * 解析失败（文件不存在 / 越界）的路径不产链接；literal 保护区内的标签不产链接。
 */

class ZpteLsp_DocumentLinkProvider
{
    /** 惰性解析阈值：tplDir 文件数超过该值时 documentLink 只带 data，目标经 resolve 补齐 */
    const LAZY_THRESHOLD = 300;

    /** @var array 支持路径跳转的指令清单（与 DefinitionProvider 一致） */
    /** @var bool|null 惰性解析判定缓存（null = 未探测） */
    private $lazyCache;

    private $pathDirectives = array('template', 'include', 'include_once', 'extends');

    /** @var string 模板根目录（空串 = 未配置） */
    private $tplDir;
    /** @var ZpteLsp_DefinitionProvider|null 复用路径解析 */
    private $definition;
    /** @var ZpteLsp_StructureScanner */
    private $scanner;
    /** @var ZpteLsp_LanguageData */
    private $data;

    /**
     * @param string $tplDir 模板根目录
     * @param ZpteLsp_DefinitionProvider|null $definition 路径解析复用
     * @param ZpteLsp_StructureScanner $scanner 结构扫描
     * @param ZpteLsp_LanguageData $data 语言数据（定界符）
     */
    public function __construct($tplDir, $definition, $scanner, $data)
    {
        $this->tplDir = rtrim((string)$tplDir, "/\\");
        $this->definition = $definition;
        $this->scanner = $scanner;
        $this->data = $data;
    }

    /**
     * 全文档链接
     * @param ZpteLsp_TextDoc $doc 文档
     * @return array|null DocumentLink 数组（未配置 tplDir 返回 null）
     */
    public function documentLinks($doc)
    {
        if ($this->tplDir === '' || $this->definition === null || $this->scanner === null || $this->data === null) {
            return null;
        }
        $text = $doc->getText();
        $scan = $this->scanner->scanDocument($text);
        $literalRegions = $this->scanner->collectLiteralRegions($scan['tags'], strlen($text));
        $logicRightLen = strlen($this->data->getLogicRight());

        // 大 tplDir（> LAZY_THRESHOLD 文件）走惰性解析：初始响应只带 data.rawPath，
        // 目标由 documentLink/resolve 按需解析（避免每次打开文档全目录探测）
        $lazy = $this->isLazy();
        $links = array();
        foreach ($scan['tags'] as $tag) {
            if (ZpteLsp_SemanticTokensProvider::offsetInRegions($tag['start'], $literalRegions)) {
                continue; // literal 内容不产链接
            }
            $name = ltrim($tag['name'], '/');
            if (!in_array($name, $this->pathDirectives, true)) {
                continue;
            }
            $arg = self::parsePathArg($text, $tag, $logicRightLen);
            if ($arg === null) {
                continue;
            }
            $link = array(
                'range' => array(
                    'start' => $doc->offsetToPosition($arg['start']),
                    'end' => $doc->offsetToPosition($arg['end']),
                ),
                // data.rawPath 恒定携带：resolve 幂等（已有 target 的链接原样返回）
                'data' => array('rawPath' => $arg['path']),
            );
            if ($lazy) {
                $links[] = $link;
                continue;
            }
            $target = $this->definition->resolvePath($arg['path']);
            if ($target === null) {
                continue; // 小目录急切模式：解析不到的路径不产链接（既有口径）
            }
            $link['target'] = $this->definition->pathToUri($target);
            $links[] = $link;
        }
        return ($links !== array()) ? $links : null;
    }

    /**
     * documentLink/resolve：为缺 target 的链接按需解析目标
     *
     * @param array $link 客户端回传的链接（含 data.rawPath）
     * @return array 链接（target 就位或原样返回）
     */
    public function resolveLink($link)
    {
        if (!is_array($link) || isset($link['target']) || !isset($link['data']['rawPath'])) {
            return $link;
        }
        if ($this->definition === null) {
            return $link;
        }
        $target = $this->definition->resolvePath((string)$link['data']['rawPath']);
        if ($target !== null) {
            $link['target'] = $this->definition->pathToUri($target);
        }
        return $link;
    }

    /** 是否走惰性解析（tplDir 文件数 > 阈值；实例内缓存目录计数） */
    private function isLazy()
    {
        if ($this->lazyCache === null) {
            $this->lazyCache = false;
            if ($this->tplDir !== '' && is_dir($this->tplDir)) {
                $count = 0;
                $it = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($this->tplDir, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::LEAVES_ONLY
                );
                foreach ($it as $file) {
                    if ($file->isFile()) {
                        $count += 1;
                        if ($count > self::LAZY_THRESHOLD) {
                            $this->lazyCache = true;
                            break;
                        }
                    }
                }
            }
        }
        return $this->lazyCache;
    }

    /**
     * 解析路径指令的路径参数与区间（字节偏移）
     *
     * @param string $text 文档全文
     * @param array $tag 逻辑标签（scanDocument 产出）
     * @param int $logicRightLen 右定界符字节长度
     * @return array|null {path:string, start:int, end:int}
     */
    public static function parsePathArg($text, $tag, $logicRightLen)
    {
        $bodyStart = $tag['nameEnd'];
        $bodyEnd = $tag['end'] - $logicRightLen;
        if ($bodyEnd <= $bodyStart) {
            return null;
        }
        $body = substr($text, $bodyStart, $bodyEnd - $bodyStart); // body 从指令名之后开始（含前导空白）
        $argsRaw = $body;
        $args = ltrim($argsRaw);
        // 被跳过的前导空白要计入绝对偏移（指令名与路径之间的空格）
        $skippedWs = strlen($argsRaw) - strlen($args);
        if (!preg_match('/^(["\']?)([^"\'}\s]+)\1/', $args, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $path = $m[2][0];
        if ($path === '') {
            return null;
        }
        $start = $bodyStart + $skippedWs + strlen($m[1][0]) + $m[2][1];
        $end = $start + strlen($path);
        return array('path' => $path, 'start' => $start, 'end' => $end);
    }
}
