<?php
/**
 * 能力处理层（协议方法 → 各 Provider 的编排）
 *
 * 职责：
 *   - initialize：读取 initializationOptions.zpte.{tplDir,enginePath}，
 *     声明能力清单（与实现一一对应）；
 *   - didOpen/didChange/didClose：文档状态维护 + push 诊断
 *     （publishDiagnostics 通知）；
 *   - completion / hover / definition / foldingRange / documentSymbol：
 *     委托对应 Provider，未知文档返回 null；
 *   - shutdown / exit 的状态标记。
 *
 * 语言范围：zpte、html。
 */

class ZpteLsp_Handlers
{
    /** @var ZpteLsp_TextStore */
    private $store;
    /** @var ZpteLsp_LanguageData|null（数据加载失败时为 null，能力降级） */
    private $data;
    /** @var ZpteLsp_EngineBridge|null */
    private $bridge;
    /** @var ZpteLsp_StructureScanner|null */
    private $scanner;
    /** @var ZpteLsp_CompletionProvider|null */
    private $completion;
    /** @var ZpteLsp_HoverProvider|null */
    private $hover;
    /** @var ZpteLsp_DefinitionProvider|null */
    private $definition;

    /** @var string 模板根目录（definition 用） */
    private $tplDir = '';
    /** @var bool initialize 已处理 */
    private $initialized = false;
    /** @var bool shutdown 已请求 */
    private $shutdownRequested = false;
    /** @var callable 通知发送器 function (string $method, array $params) */
    private $notify;

    /**
     * @param callable $notify 通知发送回调（由协议层注入）
     */
    public function __construct($notify)
    {
        $this->notify = $notify;
        try {
            $this->data = new ZpteLsp_LanguageData();
            $this->scanner = new ZpteLsp_StructureScanner($this->data);
            $this->completion = new ZpteLsp_CompletionProvider($this->data);
            $this->hover = new ZpteLsp_HoverProvider($this->data);
        } catch (RuntimeException $e) {
            $this->data = null;
            // 数据文件异常：能力降级，服务保持可用（诊断仍可由引擎承担）
            $this->sendNotify('window/logMessage', array(
                'type' => 1, // Error
                'value' => 'zpte-language-server 数据文件加载失败：' . $e->getMessage(),
            ));
        }
        $this->store = new ZpteLsp_TextStore();
    }

    /** @return bool shutdown 是否已请求 */
    public function isShutdownRequested()
    {
        return $this->shutdownRequested;
    }

    /**
     * initialize：能力声明与配置接收
     *
     * @param array $params initialize 参数
     * @return array InitializeResult
     */
    public function initialize($params)
    {
        $options = array();
        if (isset($params['initializationOptions']) && is_array($params['initializationOptions'])) {
            $options = $params['initializationOptions'];
        }
        $zpteOptions = array();
        if (isset($options['zpte']) && is_array($options['zpte'])) {
            $zpteOptions = $options['zpte'];
        }
        if (isset($zpteOptions['tplDir']) && is_string($zpteOptions['tplDir']) && trim($zpteOptions['tplDir']) !== '') {
            $this->tplDir = trim($zpteOptions['tplDir']);
        }
        $enginePath = null;
        if (isset($zpteOptions['enginePath']) && is_string($zpteOptions['enginePath']) && trim($zpteOptions['enginePath']) !== '') {
            $enginePath = trim($zpteOptions['enginePath']);
        }
        $this->bridge = new ZpteLsp_EngineBridge($enginePath, array($this, 'log'));
        $this->definition = new ZpteLsp_DefinitionProvider($this->tplDir);
        $this->initialized = true;

        return array(
            'capabilities' => array(
                // 文档同步：open/close + 增量（change:2，整文替换亦兼容）
                'textDocumentSync' => array(
                    'openClose' => true,
                    'change' => 2,
                ),
                'completionProvider' => array(
                    'triggerCharacters' => $this->data !== null ? $this->data->getTriggerCharacters() : array('{', '|', ' ', '/', '-'),
                    'resolveProvider' => false,
                ),
                'hoverProvider' => true,
                'definitionProvider' => true,
                'documentSymbolProvider' => true,
                'foldingRangeProvider' => true,
            ),
            'serverInfo' => array(
                'name' => 'zpte-language-server',
                'version' => '0.1.0',
            ),
        );
    }

    /**
     * shutdown：标记状态（响应由协议层回 null）
     * @return void
     */
    public function shutdown()
    {
        $this->shutdownRequested = true;
    }

    /**
     * textDocument/didOpen：登记文档并推送诊断
     * @param array $params
     * @return void
     */
    public function didOpen($params)
    {
        $doc = $this->docFromTextDocumentItem($params);
        if ($doc === null) {
            return;
        }
        $this->store->open($doc->getUri(), $doc->getText(), $doc->getVersion());
        $this->publishDiagnostics($doc->getUri());
    }

    /**
     * textDocument/didChange：应用变更并推送诊断
     * @param array $params
     * @return void
     */
    public function didChange($params)
    {
        $uri = isset($params['textDocument']['uri']) ? (string)$params['textDocument']['uri'] : '';
        if ($uri === '') {
            return;
        }
        $version = isset($params['textDocument']['version']) ? $params['textDocument']['version'] : null;
        $changes = isset($params['contentChanges']) ? $params['contentChanges'] : array();
        $doc = $this->store->applyChanges($uri, $changes, $version);
        if ($doc !== null) {
            $this->publishDiagnostics($uri);
        }
    }

    /**
     * textDocument/didClose：移除文档并清空诊断
     * @param array $params
     * @return void
     */
    public function didClose($params)
    {
        $uri = isset($params['textDocument']['uri']) ? (string)$params['textDocument']['uri'] : '';
        if ($uri === '') {
            return;
        }
        $this->store->close($uri);
        // 关闭即清空对应诊断（push 模式：推送空列表）
        $this->sendNotify('textDocument/publishDiagnostics', array(
            'uri' => $uri,
            'diagnostics' => array(),
        ));
    }

    /**
     * textDocument/completion
     * @param array $params
     * @return array|null
     */
    public function completion($params)
    {
        $doc = $this->docFor($params);
        if ($doc === null || $this->completion === null) {
            return null;
        }
        $position = isset($params['position']) ? $params['position'] : array('line' => 0, 'character' => 0);
        $items = $this->completion->complete($doc, $position);
        return ($items === null) ? null : $items;
    }

    /**
     * textDocument/hover
     * @param array $params
     * @return array|null
     */
    public function hover($params)
    {
        $doc = $this->docFor($params);
        if ($doc === null || $this->hover === null) {
            return null;
        }
        $position = isset($params['position']) ? $params['position'] : array('line' => 0, 'character' => 0);
        return $this->hover->hover($doc, $position);
    }

    /**
     * textDocument/definition
     * @param array $params
     * @return array|null
     */
    public function definition($params)
    {
        $doc = $this->docFor($params);
        if ($doc === null || $this->definition === null) {
            return null;
        }
        $position = isset($params['position']) ? $params['position'] : array('line' => 0, 'character' => 0);
        return $this->definition->definition($doc, $position);
    }

    /**
     * textDocument/foldingRange
     * @param array $params
     * @return array|null
     */
    public function foldingRange($params)
    {
        $doc = $this->docFor($params);
        if ($doc === null || $this->scanner === null) {
            return null;
        }
        return $this->scanner->foldingRanges($doc);
    }

    /**
     * textDocument/documentSymbol
     * @param array $params
     * @return array|null
     */
    public function documentSymbol($params)
    {
        $doc = $this->docFor($params);
        if ($doc === null || $this->scanner === null) {
            return null;
        }
        $label = $this->uriFileName($doc->getUri());
        return $this->scanner->documentSymbols($doc, $label);
    }

    /**
     * 推送文档诊断（push 模式）
     * @param string $uri
     * @return void
     */
    private function publishDiagnostics($uri)
    {
        $doc = $this->store->get($uri);
        if ($doc === null) {
            return;
        }
        $items = array();
        if ($this->bridge !== null) {
            $items = $this->bridge->validate($doc->getText());
        }
        $diagnostics = $this->bridge !== null
            ? $this->bridge->toLspDiagnostics($doc, $items)
            : array();
        $params = array(
            'uri' => $uri,
            'diagnostics' => $diagnostics,
        );
        if ($doc->getVersion() !== null) {
            $params['version'] = $doc->getVersion();
        }
        $this->sendNotify('textDocument/publishDiagnostics', $params);
    }

    /**
     * 从 didOpen 参数构造文档对象
     * @param array $params
     * @return ZpteLsp_TextDoc|null
     */
    private function docFromTextDocumentItem($params)
    {
        $item = isset($params['textDocument']) ? $params['textDocument'] : null;
        if (!is_array($item) || !isset($item['uri']) || !isset($item['text'])) {
            return null;
        }
        $version = isset($item['version']) ? $item['version'] : null;
        return new ZpteLsp_TextDoc((string)$item['uri'], (string)$item['text'], $version);
    }

    /**
     * 从请求参数（textDocument.uri + position）取文档
     * @param array $params
     * @return ZpteLsp_TextDoc|null 未打开的文档返回 null
     */
    private function docFor($params)
    {
        $uri = isset($params['textDocument']['uri']) ? (string)$params['textDocument']['uri'] : '';
        if ($uri === '') {
            return null;
        }
        return $this->store->get($uri);
    }

    /**
     * 从 URI 提取文件名（大纲根符号用）
     * @param string $uri
     * @return string
     */
    private function uriFileName($uri)
    {
        $path = $uri;
        $scheme = strpos($uri, '://');
        if ($scheme !== false) {
            $path = substr($uri, $scheme + 3);
        }
        $path = urldecode($path);
        $base = basename(str_replace('\\', '/', $path));
        return ($base !== '') ? $base : $uri;
    }

    /**
     * 发送通知（经协议层注入的回调）
     * @param string $method
     * @param array $params
     * @return void
     */
    private function sendNotify($method, $params)
    {
        call_user_func($this->notify, $method, $params);
    }

    /**
     * STDERR 中文日志（协议层注入的回调，window/logMessage 仅用于必要告警）
     * @param string $message
     * @return void
     */
    public function log($message)
    {
        if (defined('STDERR')) {
            fwrite(STDERR, '[' . date('H:i:s') . '] ' . $message . PHP_EOL);
        }
    }
}
