<?php
/**
 * textDocument/documentLink（include / include_once / template / extends / component / embed 路径可点击跳转）
 *
 * 扫描文档中的路径指令标签，解析目标模板文件（tplDir + 自动补 .htm + 越界防护，
 * 与 definition 同一解析实现），产出 DocumentLink：
 *   - range：路径参数区间（不含引号）
 *   - target：目标文件 URI
 * 路径形态两类：template / include / include_once / extends 取首参数；component / embed
 * （同义指令）取 name="…" 属性值。解析失败（文件不存在 / 越界）的路径不产链接；
 * literal 保护区内的标签不产链接。
 *
 * 本类同时是「模板路径参数」提取的共享实现：definition / references / inlayHint
 * 经 templatePathArg / parsePathArg / parseNameArg 取同一路径与区间，保证四项能力同权。
 */

class ZpteLsp_DocumentLinkProvider
{
    /** 惰性解析阈值：tplDir 文件数超过该值时 documentLink 只带 data，目标经 resolve 补齐 */
    const LAZY_THRESHOLD = 300;

    /** @var array 路径指令清单（与 DefinitionProvider 一致）：首参数即模板路径 */
    const PATH_DIRECTIVES = array('template', 'include', 'include_once', 'extends');

    /** @var array 组件指令（component / embed 同义）：组件模板路径写在 name="…" 属性 */
    const COMPONENT_DIRECTIVES = array('component', 'embed');

    /** @var bool|null 惰性解析判定缓存（null = 未探测） */
    private $lazyCache;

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
            $arg = self::templatePathArg($text, $tag, $name, $logicRightLen);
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

    /**
     * 路径指令 / 组件指令的模板路径参数与区间（字节偏移）——definition / references /
     * inlayHint / documentLink 共用的统一入口
     *
     * template / include / include_once / extends 取首参数；component / embed 取
     * name="…" 属性（闭合标签无路径）；其余指令与非路径形态返回 null。
     *
     * @param string $text 文档全文
     * @param array $tag 逻辑标签（scanDocument 产出）
     * @param string $name 指令名（不含闭合斜线）
     * @param int $logicRightLen 右定界符字节长度
     * @return array|null {path:string, start:int, end:int}
     */
    public static function templatePathArg($text, $tag, $name, $logicRightLen)
    {
        if (in_array($name, self::PATH_DIRECTIVES, true)) {
            return self::parsePathArg($text, $tag, $logicRightLen);
        }
        if (in_array($name, self::COMPONENT_DIRECTIVES, true) && !$tag['isClose']) {
            return self::parseNameArg($text, $tag, $logicRightLen);
        }
        return null;
    }

    /**
     * component / embed 标签的 name="…" 属性路径与区间（字节偏移）
     *
     * @param string $text 文档全文
     * @param array $tag 逻辑标签（scanDocument 产出）
     * @param int $logicRightLen 右定界符字节长度
     * @return array|null {path:string, start:int, end:int}
     */
    public static function parseNameArg($text, $tag, $logicRightLen)
    {
        $attr = self::findNameAttr($text, $tag['nameEnd'], $tag['end'] - $logicRightLen);
        return ($attr !== null && $attr['path'] !== '') ? $attr : null;
    }

    /**
     * 在 [$from, $to) 区间内查找 name="…" 属性（引号感知顶层扫描）
     *
     * 对齐引擎 zpte_scan_directive_name_attr：引号字符串内的 name 文本不算属性
     * （如 title="see name='evil.htm'"），词首守卫排除 data-name / x_name 尾段。
     *
     * @param string $text 文档全文
     * @param int $from 区间起点（字节偏移）
     * @param int $to 区间终点（字节偏移，不含）
     * @return array|null {path:string, start:int, end:int}（path 为引号内原文，可为空串）
     */
    public static function findNameAttr($text, $from, $to)
    {
        // 只在区间内扫描：标签内引号未闭合时不得越界匹配到后文的引号
        $region = (string)substr($text, $from, max(0, min($to, strlen($text)) - $from));
        $len = strlen($region);
        $quote = null;
        for ($i = 0; $i < $len; $i++) {
            $ch = $region[$i];
            if ($quote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i += 1; // 跳过转义字符（循环自增再进一位）
                } elseif ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
                continue;
            }
            if (($ch === 'n' || $ch === 'N') && ($i === 0 || !preg_match('/[A-Za-z0-9_\-]/', $region[$i - 1]))) {
                // 值形态与引擎一致：双引号值内可含单引号，单引号值内可含双引号
                $value = null;
                if (preg_match('/\Gname\s*=\s*"([^"]*)"/i', $region, $m, PREG_OFFSET_CAPTURE, $i) === 1) {
                    $value = $m[1];
                } elseif (preg_match('/\Gname\s*=\s*\'([^\']*)\'/i', $region, $m, PREG_OFFSET_CAPTURE, $i) === 1) {
                    $value = $m[1];
                }
                if ($value !== null) {
                    return array(
                        'path' => $value[0],
                        'start' => $from + $value[1],
                        'end' => $from + $value[1] + strlen($value[0]),
                    );
                }
            }
        }
        return null;
    }
}
