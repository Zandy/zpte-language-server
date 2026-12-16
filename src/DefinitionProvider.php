<?php
/**
 * textDocument/definition（include / include_once / template / extends / component / embed 路径跳转）
 *
 * 光标位于上述指令标签内时，提取路径参数并解析为目标模板文件：
 *   解析规则：configuration 的 tplDir（initialize 时 client 经
 *   initializationOptions.zpte.tplDir 传入）+ 相对路径；路径无扩展名时
 *   自动补 .htm（先试原样、再试补 .htm）。
 *
 * 路径形态两类：
 *   - template / include / include_once / extends：标签内任意位置均可触发，取首参数；
 *   - component / embed（同义指令）：组件模板路径在 name="…" 属性，光标落在属性值
 *     （含引号）内才触发——提取与 documentLink / references 共用同一实现。
 *
 * 返回 Location（file URI + 目标文件首 range）；解析失败返回 null。
 */

class ZpteLsp_DefinitionProvider
{
    /** @var array 支持路径跳转的指令清单（首参数即路径） */
    private $pathDirectives = array('template', 'include', 'include_once', 'extends');

    /** @var string 模板根目录（tplDir） */
    private $tplDir;

    /** @var ZpteLsp_LanguageData 语言数据（定界符动态读取） */
    private $data;

    /**
     * @param string $tplDir 模板根目录
     * @param ZpteLsp_LanguageData $data 语言数据
     */
    public function __construct($tplDir, $data)
    {
        $this->tplDir = rtrim((string)$tplDir, "/\\");
        $this->data = $data;
    }

    /**
     * 计算定义位置
     *
     * @param ZpteLsp_TextDoc $doc 文档
     * @param array $position LSP 位置
     * @return array|null Location
     */
    public function definition($doc, $position)
    {
        if ($this->tplDir === '') {
            return null;
        }
        $text = $doc->getText();
        $offset = $doc->positionToOffset($position);

        // 定位光标所在的逻辑标签（按配置定界符：向前找左定界符，向后找右定界符）
        $logicLeft = $this->data->getLogicLeft();
        $logicRight = $this->data->getLogicRight();
        $llLen = strlen($logicLeft);
        $lrLen = strlen($logicRight);
        $tagOpen = strrpos(substr($text, 0, $offset), $logicLeft);
        if ($tagOpen === false) {
            return null;
        }
        $tagClose = strpos($text, $logicRight, $tagOpen + $llLen);
        if ($tagClose === false) {
            return null;
        }
        // 光标必须落在标签跨度之内（否则属于标签后的普通文本）
        if ($offset > $tagClose + $lrLen || $offset < $tagOpen) {
            return null;
        }
        $bodyStartAbs = $tagOpen + $llLen;
        $body = substr($text, $bodyStartAbs, $tagClose - $bodyStartAbs);
        // 空白控制修饰符
        if (isset($body[0]) && $body[0] === '-') {
            $body = substr($body, 1);
            $bodyStartAbs += 1;
        }
        // 解析「指令名 + 参数」
        if (!preg_match('/^([A-Za-z][A-Za-z0-9_-]*)\s+(.*)$/s', $body, $m)) {
            return null;
        }
        $name = $m[1];
        if (in_array($name, ZpteLsp_DocumentLinkProvider::COMPONENT_DIRECTIVES, true)) {
            // v0.4.2：组件模板在 name="..." 属性（component.php 插件约定）——
            // 光标落在属性值（含引号）内才触发跳转；embed 为 component 同义指令。
            // 引号感知顶层扫描：其他属性值里的 name=… 文本不算目标
            $attr = ZpteLsp_DocumentLinkProvider::findNameAttr($body, 0, strlen($body));
            if ($attr === null || $attr['path'] === '') {
                return null;
            }
            $valFrom = $bodyStartAbs + $attr['start'];
            $valTo = $bodyStartAbs + $attr['end'];
            if ($offset < $valFrom - 1 || $offset > $valTo + 1) {
                return null;
            }
            $compTarget = $this->resolvePath($attr['path']);
            if ($compTarget === null) {
                return null;
            }
            return array(
                'uri' => $this->pathToUri($compTarget),
                'range' => array(
                    'start' => array('line' => 0, 'character' => 0),
                    'end' => array('line' => 0, 'character' => 0),
                ),
            );
        }
        if (!in_array($name, $this->pathDirectives, true)) {
            return null;
        }
        // 路径参数：名称后的第一个 token（可带引号）
        $args = ltrim($m[2]);
        if (!preg_match('/^(["\']?)([^"\'}\s]+)\1/', $args, $pm)) {
            return null;
        }
        $relativePath = $pm[2];
        if ($relativePath === '') {
            return null;
        }

        $target = $this->resolvePath($relativePath);
        if ($target === null) {
            return null;
        }
        return array(
            'uri' => $this->pathToUri($target),
            'range' => array(
                'start' => array('line' => 0, 'character' => 0),
                'end' => array('line' => 0, 'character' => 0),
            ),
        );
    }

    /**
     * 解析相对路径为真实文件（tplDir + 相对路径 + 自动补 .htm）
     *
     * @param string $relativePath 相对路径
     * @return string|null 目标文件绝对路径（不存在返回 null）
     */
    public function resolvePath($relativePath)
    {
        // 禁止绝对路径与越出 tplDir 的相对路径（与引擎路径安全语义保持一致）
        if ($relativePath === '' || $relativePath[0] === '/' || $relativePath[0] === '\\'
            || strpos($relativePath, '..') !== false) {
            return null;
        }
        $candidates = array($relativePath);
        // 自动补 .htm（无扩展名时）
        if (pathinfo($relativePath, PATHINFO_EXTENSION) === '') {
            $candidates[] = $relativePath . '.htm';
        }
        foreach ($candidates as $candidate) {
            $full = $this->tplDir . '/' . $candidate;
            $real = realpath($full);
            if ($real !== false && is_file($real)) {
                // realpath 后仍在 tplDir 内（防符号链接越界）
                $realBase = realpath($this->tplDir);
                if ($realBase !== false && strpos($real, $realBase) === 0) {
                    return $real;
                }
            }
        }
        return null;
    }

    /**
     * 本地路径 → file URI
     * @param string $path 绝对路径
     * @return string
     */
    public function pathToUri($path)
    {
        $path = str_replace('\\', '/', $path);
        // URI 百分号编码（保留常见安全字符）
        $parts = explode('/', $path);
        foreach ($parts as $i => $part) {
            $parts[$i] = rawurlencode($part);
        }
        return 'file://' . implode('/', $parts);
    }
}
