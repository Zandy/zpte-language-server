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
    /** @var ZpteLsp_SemanticTokensProvider|null */
    private $semanticTokens;
    /** @var ZpteLsp_DocumentHighlightProvider|null */
    private $documentHighlight;
    /** @var ZpteLsp_SignatureHelpProvider|null */
    private $signatureHelp;
    /** @var ZpteLsp_CodeActionProvider|null */
    private $codeAction;
    /** @var ZpteLsp_FormattingProvider|null */
    private $formatting;
    /** @var ZpteLsp_DocumentLinkProvider|null（tplDir 就绪后创建） */
    private $documentLink;
    /** @var ZpteLsp_WorkspaceSymbolProvider|null（tplDir 就绪后创建） */
    private $workspaceSymbol;
    /** @var ZpteLsp_InlayHintProvider|null（tplDir 就绪后创建） */
    private $inlayHint;
    /** @var ZpteLsp_RenameProvider|null（tplDir 就绪后创建） */
    private $rename;
    /** @var ZpteLsp_ReferencesProvider|null（tplDir 就绪后创建） */
    private $references;

    /** @var string 模板根目录（definition 用） */
    private $tplDir = '';
    /** @var bool initialize 已处理 */
    private $initialized = false;
    /** @var bool pull 诊断是否启用（initializationOptions.zpte.pullDiagnostics，默认关） */
    private $pullDiagnostics = false;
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
            $this->semanticTokens = new ZpteLsp_SemanticTokensProvider($this->data, $this->scanner);
            $this->documentHighlight = new ZpteLsp_DocumentHighlightProvider($this->data, $this->scanner);
            $this->signatureHelp = new ZpteLsp_SignatureHelpProvider($this->data);
            $this->codeAction = new ZpteLsp_CodeActionProvider($this->data, $this->scanner);
            $this->formatting = new ZpteLsp_FormattingProvider($this->data, $this->scanner);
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
        // 定界符配置（全部可选；空串/含 NUL 或换行的值拒绝并回退引擎默认）。
        // 边界：仅影响 LSP 自身的结构扫描 / 补全 / 悬停 / 语义着色判定；
        // 诊断始终走引擎自身常量（Template.php 顶部可预定义），结果反映引擎真实配置。
        // pull 诊断 opt-in（默认关）：client 12 会随能力声明自动注册 pull——
        // 与 push 双开在同文档可能重复展示；需要 pull 的客户端显式开启
        $this->pullDiagnostics = isset($zpteOptions['pullDiagnostics']) && $zpteOptions['pullDiagnostics'] === true;
        if ($this->data !== null && isset($zpteOptions['delimiters']) && is_array($zpteOptions['delimiters'])) {
            $this->data->applyDelimiters($zpteOptions['delimiters']);
            $this->log('定界符配置生效：logic ' . $this->data->getLogicLeft() . ' … ' . $this->data->getLogicRight()
                . '，var ' . $this->data->getVarLeft() . ' … ' . $this->data->getVarRight());
        }
        $this->bridge = new ZpteLsp_EngineBridge($enginePath, array($this, 'log'));
        $this->definition = new ZpteLsp_DefinitionProvider($this->tplDir, $this->data);
        $this->documentLink = new ZpteLsp_DocumentLinkProvider($this->tplDir, $this->definition, $this->scanner, $this->data);
        $this->workspaceSymbol = new ZpteLsp_WorkspaceSymbolProvider($this->tplDir, $this->data, $this->scanner);
        $this->inlayHint = new ZpteLsp_InlayHintProvider($this->tplDir, $this->definition, $this->scanner, $this->data);
        $this->rename = new ZpteLsp_RenameProvider($this->tplDir, $this->data, $this->scanner, $this->definition);
        $this->references = new ZpteLsp_ReferencesProvider($this->tplDir, $this->data, $this->scanner, $this->definition);
        // 补全器协作者此时才就绪（name= 值补全需要 tplDir + extends 链解析）
        if ($this->completion !== null) {
            $this->completion->configure($this->scanner, $this->tplDir, $this->definition);
        }
        $this->initialized = true;

        $capabilities = array(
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
            'documentLinkProvider' => array('resolveProvider' => true),
            'documentHighlightProvider' => true,
            'workspaceSymbolProvider' => true,
            'signatureHelpProvider' => array('triggerCharacters' => array('|', ':', '(')),
            'inlayHintProvider' => true,
            'codeActionProvider' => array('codeActionKinds' => array('quickfix')),
            'documentFormattingProvider' => true,
            'renameProvider' => array('prepareProvider' => true),
            'referencesProvider' => true,
            // 语义着色（full + range 请求；与 client 侧 TextMate 叠加）
            'semanticTokensProvider' => array(
                'legend' => $this->semanticTokens !== null
                    ? $this->semanticTokens->legend()
                    : array('tokenTypes' => array(), 'tokenModifiers' => array()),
                'full' => true,
                'range' => true,
            ),
        );
        if ($this->pullDiagnostics) {
            // 拉取诊断（LSP 3.17 pull 模式）——opt-in：与 push 双开在同文档
            // 可能重复展示（client 随能力声明自动注册 pull）
            $capabilities['diagnosticProvider'] = array(
                'interFileDependencies' => false,
                'workspaceDiagnostics' => false,
            );
        }

        return array(
            'capabilities' => $capabilities,
            'serverInfo' => array(
                'name' => 'zpte-language-server',
                // 单一真源：随 Server::SERVER_VERSION（此前硬编码 0.5.0 与
                // 常量漂移——0.6.0 起 e2e 断言随常量走）
                'version' => ZpteLsp_Server::SERVER_VERSION,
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
     * textDocument/semanticTokens/full
     * @param array $params
     * @return array|null {data:int[]}
     */
    public function semanticTokensFull($params)
    {
        $doc = $this->docFor($params);
        if ($doc === null || $this->semanticTokens === null) {
            return null;
        }
        return $this->semanticTokens->tokensFor($doc);
    }

    /**
     * textDocument/semanticTokens/range（行区间子集）
     * @param array $params
     * @return array {data:int[]}
     */
    public function semanticTokensRange($params)
    {
        $doc = $this->docFor($params);
        if ($doc === null || $this->semanticTokens === null) {
            return array('data' => array());
        }
        $range = isset($params['range']) && is_array($params['range']) ? $params['range'] : array();
        return $this->semanticTokens->tokensForRange($doc, $range);
    }

    /**
     * textDocument/documentLink
     * @param array $params
     * @return array|null
     */
    public function documentLink($params)
    {
        $doc = $this->docFor($params);
        if ($doc === null || $this->documentLink === null) {
            return null;
        }
        return $this->documentLink->documentLinks($doc);
    }

    /**
     * textDocument/documentHighlight
     * @param array $params
     * @return array|null
     */
    public function documentHighlight($params)
    {
        $doc = $this->docFor($params);
        if ($doc === null || $this->documentHighlight === null) {
            return null;
        }
        $position = isset($params['position']) ? $params['position'] : array('line' => 0, 'character' => 0);
        return $this->documentHighlight->highlights($doc, $position);
    }

    /**
     * workspace/symbol
     * @param array $params
     * @return array|null
     */
    public function workspaceSymbol($params)
    {
        if ($this->workspaceSymbol === null) {
            return null;
        }
        $query = isset($params['query']) ? (string)$params['query'] : '';
        return $this->workspaceSymbol->symbols($query);
    }

    /**
     * textDocument/signatureHelp
     * @param array $params
     * @return array|null
     */
    public function signatureHelp($params)
    {
        $doc = $this->docFor($params);
        if ($doc === null || $this->signatureHelp === null) {
            return null;
        }
        $position = isset($params['position']) ? $params['position'] : array('line' => 0, 'character' => 0);
        return $this->signatureHelp->signatureHelp($doc, $position);
    }

    /**
     * textDocument/inlayHint
     * @param array $params
     * @return array|null
     */
    public function inlayHint($params)
    {
        $doc = $this->docFor($params);
        if ($doc === null || $this->inlayHint === null) {
            return null;
        }
        return $this->inlayHint->inlayHints($doc);
    }

    /**
     * textDocument/codeAction
     * @param array $params
     * @return array|null
     */
    public function codeAction($params)
    {
        $doc = $this->docFor($params);
        if ($doc === null || $this->codeAction === null) {
            return null;
        }
        return $this->codeAction->codeActions($doc, $params);
    }

    /**
     * textDocument/formatting
     * @param array $params
     * @return array|null
     */
    public function formatting($params)
    {
        $doc = $this->docFor($params);
        if ($doc === null || $this->formatting === null) {
            return null;
        }
        $options = isset($params['options']) && is_array($params['options']) ? $params['options'] : array();
        return $this->formatting->format($doc, $options);
    }

    /**
     * documentLink/resolve（大 tplDir 惰性解析：按 data.rawPath 补 target）
     * @param array $link 客户端回传的链接
     * @return array
     */
    public function documentLinkResolve($link)
    {
        return ($this->documentLink !== null) ? $this->documentLink->resolveLink($link) : $link;
    }

    /**
     * textDocument/references（block / 宏 / include 路径引用查找）
     * @param array $params
     * @return array|null
     */
    public function references($params)
    {
        $doc = $this->docFor($params);
        if ($doc === null || $this->references === null) {
            return null;
        }
        $position = isset($params['position']) ? $params['position'] : array('line' => 0, 'character' => 0);
        $context = isset($params['context']) && is_array($params['context']) ? $params['context'] : array();
        return $this->references->references($doc, $position, $context);
    }

    /**
     * textDocument/rename
     * @param array $params
     * @return array|null
     */
    public function rename($params)
    {
        $doc = $this->docFor($params);
        if ($doc === null || $this->rename === null) {
            return null;
        }
        $position = isset($params['position']) ? $params['position'] : array('line' => 0, 'character' => 0);
        $newName = isset($params['newName']) ? (string)$params['newName'] : '';
        return $this->rename->rename($doc, $position, $newName);
    }

    /**
     * textDocument/prepareRename
     * @param array $params
     * @return array|null
     */
    public function prepareRename($params)
    {
        $doc = $this->docFor($params);
        if ($doc === null || $this->rename === null) {
            return null;
        }
        $position = isset($params['position']) ? $params['position'] : array('line' => 0, 'character' => 0);
        return $this->rename->prepareRename($doc, $position);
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
        $params = array(
            'uri' => $uri,
            'diagnostics' => $this->buildDiagnostics($doc),
        );
        if ($doc->getVersion() !== null) {
            $params['version'] = $doc->getVersion();
        }
        $this->sendNotify('textDocument/publishDiagnostics', $params);
    }

    /**
     * 计算文档诊断（push/pull 两模式共用）
     * @param ZpteLsp_TextDoc $doc 文档
     * @return array LSP Diagnostic[]
     */
    private function buildDiagnostics($doc)
    {
        if ($this->bridge === null) {
            return array();
        }
        $items = $this->bridge->validate($doc->getText());
        return $this->bridge->toLspDiagnostics($doc, $items);
    }

    /**
     * textDocument/diagnostic（LSP 3.17 pull 模式：客户端按需拉取）
     * @param array $params
     * @return array FullDocumentDiagnosticReport {kind:'full', items}
     */
    public function diagnostic($params)
    {
        $doc = $this->docFor($params);
        if ($doc === null) {
            return array('kind' => 'full', 'items' => array());
        }
        return array('kind' => 'full', 'items' => $this->buildDiagnostics($doc));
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
