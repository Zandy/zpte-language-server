<?php
/**
 * 引擎桥接（诊断后端）
 *
 * 通过 require 引擎仓库的 Template.php 复用静态方法 validateDetailed($content)
 * 做模板结构诊断——该方法签收模板源码字符串（不是文件路径），直接传编辑器内存 contents。
 *
 * 诊断入口类名解析（引擎 v1.21.0 起真身为 Zpte，旧名 Zandy_Template 为兼容别名，
 * 兼容区可整体移除）：
 *   1. 优先 Zpte::validateDetailed()；
 *   2. 回退旧名 Zandy_Template::validateDetailed()（v1.21.0 之前的引擎只有旧类名）；
 *   3. 两者皆无 → 按加载失败处理。
 * 加载日志记录实际入口类名，便于核对当前引擎走的是哪个入口。
 *
 * 引擎路径解析顺序：
 *   1. initializationOptions.zpte.enginePath（client 显式指定）；
 *   2. 环境变量 ZPTE_ENGINE_PATH；
 *   3. 项目同级目录 ../php-template-engine/Template.php（默认布局）。
 *
 * 容错策略（静默降级，与 zpte-vscode 诊断管线一致）：引擎缺失 / 加载失败
 * / 调用异常时不中断服务，仅记 STDERR 中文日志并按「零诊断」返回。
 *
 * 引擎诊断项：{ code, level, line(1 基，0 为提取失败), message, suggestion, snippet }
 * LSP 映射：range 行号 -1 转 0 基、字符区间取整行；severity error→1；
 * message 拼接 suggestion；source 固定 zpte。
 */

class ZpteLsp_EngineBridge
{
    /** @var string|null 显式配置的引擎路径 */
    private $configuredPath;
    /** @var string|null 已解析并加载的引擎文件路径 */
    private $resolvedPath;
    /** @var string|null 诊断入口类名（Zpte 优先，回退旧名 Zandy_Template） */
    private $validatorClass;
    /** @var bool 是否已尝试加载（失败不再重试，避免每条消息刷日志） */
    private $loadAttempted = false;
    /** @var bool 加载失败（用于一次性日志） */
    private $loadFailed = false;
    /** @var callable 日志函数 function (string $message) */
    private $logger;

    /**
     * @param string|null $enginePath 显式引擎路径（可为空）
     * @param callable|null $logger 日志回调
     */
    public function __construct($enginePath = null, $logger = null)
    {
        $this->configuredPath = ($enginePath !== null && trim($enginePath) !== '') ? trim($enginePath) : null;
        $this->logger = is_callable($logger) ? $logger : null;
    }

    /**
     * 记日志
     * @param string $message 中文日志
     */
    private function log($message)
    {
        if ($this->logger) {
            call_user_func($this->logger, $message);
        }
    }

    /**
     * 解析引擎文件路径
     * @return string|null 候选都不存在时返回 null
     */
    private function resolvePath()
    {
        $root = defined('ZPTE_LSP_ROOT') ? ZPTE_LSP_ROOT : dirname(__DIR__);
        $candidates = array();
        if ($this->configuredPath !== null) {
            $candidates[] = $this->configuredPath;
        }
        $env = getenv('ZPTE_ENGINE_PATH');
        if ($env !== false && trim($env) !== '') {
            $candidates[] = trim($env);
        }
        $candidates[] = dirname($root) . '/php-template-engine/Template.php';
        $candidates[] = $root . '/php-template-engine/Template.php';
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * 确保引擎已加载（require_once；失败后不再重试）
     * @return bool
     */
    private function ensureLoaded()
    {
        if ($this->loadAttempted) {
            return !$this->loadFailed;
        }
        $this->loadAttempted = true;
        $path = $this->resolvePath();
        if ($path === null) {
            $this->loadFailed = true;
            $this->log('未找到引擎 Template.php，结构诊断已停用（可用 initializationOptions.zpte.enginePath 指定）');
            return false;
        }
        try {
            require_once $path;
            $this->validatorClass = $this->resolveValidatorClass();
            if ($this->validatorClass === null) {
                throw new RuntimeException('加载后未找到可用的诊断入口（Zpte::validateDetailed / Zandy_Template::validateDetailed）');
            }
            $this->resolvedPath = $path;
            $this->log('引擎诊断后端已加载：' . $path . '（诊断入口 ' . $this->validatorClass . '::validateDetailed）');
            return true;
        } catch (Exception $e) {
            $this->loadFailed = true;
            $this->log('引擎加载失败，结构诊断已停用：' . $e->getMessage());
            return false;
        }
    }

    /**
     * 解析诊断入口类名：Zpte 优先（引擎 v1.21.0 起的真身），回退旧名 Zandy_Template
     * @return string|null 两类名均不可用时返回 null
     */
    private function resolveValidatorClass()
    {
        foreach (array('Zpte', 'Zandy_Template') as $class) {
            if (class_exists($class, false) && is_callable(array($class, 'validateDetailed'))) {
                return $class;
            }
        }
        return null;
    }

    /**
     * 对模板全文跑结构诊断
     *
     * @param string $content 模板源码字符串（编辑器内存 contents，非文件路径）
     * @return array 引擎诊断项列表（异常时返回空数组）
     */
    public function validate($content)
    {
        if (!$this->ensureLoaded() || $this->validatorClass === null) {
            return array();
        }
        try {
            $items = call_user_func(array($this->validatorClass, 'validateDetailed'), (string)$content);
            return is_array($items) ? $items : array();
        } catch (Exception $e) {
            $this->log('诊断执行异常（按零诊断处理）：' . $e->getMessage());
            return array();
        }
    }

    /**
     * 引擎诊断项 → LSP Diagnostic 列表
     *
     * @param ZpteLsp_TextDoc $doc 文档（用于行内容与越界夹取）
     * @param array $items 引擎诊断项
     * @return array LSP Diagnostic 数组
     */
    public function toLspDiagnostics($doc, $items)
    {
        $lines = $doc->getLines();
        $lastLine = max(0, count($lines) - 1);
        $out = array();
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            // 引擎行号 1 基；0（提取失败）与越界行统一夹取到有效范围
            $line = (isset($item['line']) ? (int)$item['line'] : 1) - 1;
            if ($line < 0) {
                $line = 0;
            }
            if ($line > $lastLine) {
                $line = $lastLine;
            }
            // 字符区间：整行（0 → 行 UTF-16 长度），与 zpte-vscode 的整行诊断一致
            $lineLength = ZpteLsp_TextDoc::lineUtf16Length(isset($lines[$line]) ? $lines[$line] : '');
            $message = isset($item['message']) ? (string)$item['message'] : '';
            if (!empty($item['suggestion'])) {
                $message .= "\n建议：" . $item['suggestion'];
            }
            $diag = array(
                'range' => array(
                    'start' => array('line' => $line, 'character' => 0),
                    'end' => array('line' => $line, 'character' => $lineLength),
                ),
                'severity' => $this->mapSeverity(isset($item['level']) ? $item['level'] : ''),
                'code' => isset($item['code']) ? (string)$item['code'] : 'ZPTE100',
                'source' => 'zpte',
                'message' => $message,
            );
            $out[] = $diag;
        }
        return $out;
    }

    /**
     * 级别映射：error→1（Error）、warning→2（Warning）、其余→3（Information）
     * @param string $level 引擎级别
     * @return int
     */
    private function mapSeverity($level)
    {
        if ($level === 'error') {
            return 1;
        }
        if ($level === 'warning') {
            return 2;
        }
        return 3;
    }

    /** @return string|null 已解析的引擎路径（未加载成功为 null，测试可观测） */
    public function getResolvedPath()
    {
        return $this->resolvedPath;
    }

    /** @return string|null 实际使用的诊断入口类名（Zpte 或旧名 Zandy_Template；未加载成功为 null） */
    public function getValidatorClass()
    {
        return $this->validatorClass;
    }
}
