<?php
/**
 * zpte-language-server 端到端协议测试（scripts/e2e.php）
 *
 * 用真实子进程跑通 LSP 全链路：proc_open 启动 bin/zpte-lsp → Content-Length
 * 帧编解码 → initialize/initialized → didOpen/didChange（push 诊断）→
 * completion / hover / definition / foldingRange / documentSymbol →
 * shutdown → exit。全程 JSON-RPC 帧真实编解码，不 mock。
 *
 * 覆盖用例：
 *   1. initialize 能力声明（capabilities / serverInfo）；
 *   2. 多消息同一缓冲区分帧：initialized + didOpen 两个帧一次 fwrite；
 *   3. publishDiagnostics 内容断言（code / line / severity / message 拼建议）；
 *   4. didChange 整文替换清空与再报错（ZPTE103 交错嵌套）；
 *   5. didChange 增量修改（range 插入）修复未闭合块；
 *   6. 补全三类上下文（指令 / 过滤器 / is 测试），中文行验证 UTF-16 位置映射；
 *   7. 悬停四类目标（指令 / is 类型 / is 关键字 / 过滤器）与 Markdown 文档；
 *   8. definition 真实文件跳转（tplDir 相对路径 + 自动补 .htm）；
 *   9. foldingRange（region + comment）与 documentSymbol（层级大纲）；
 *  10. 未知方法回 -32601；$/cancelRequest 不回包；
 *  12–19. documentLink / documentHighlight / signatureHelp / inlayHint /
 *         codeAction（补闭合·删多余）/ formatting / rename+prepareRename /
 *         workspace/symbol；
 *  11. shutdown → exit 退出码 0；STDERR 中文日志；
 *  28–31. 引擎语法面对齐：props 指令（补全 / 悬停 / 着色）；component / embed
 *         的 definition / documentLink / inlayHint / references（name="…" 路径）、
 *         属性名与 defer 四模式补全、props 类型补全、with quickfix 与着色；
 *  32. EngineBridge 诊断入口：Zpte::validateDetailed 优先、旧名
 *      Zandy_Template 回退、加载失败降级（引擎桩 + 独立 server 实例）；
 *  33. 文档口径机械校验（README / CHANGELOG 与实际能力一致）。
 *
 * 用法：
 *   php scripts/e2e.php            # 用 PHP_BINARY 启动本仓库 bin/zpte-lsp
 *
 * 退出码：0 = 全部通过；1 = 存在失败用例；2 = 环境错误。
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "e2e 测试仅支持命令行运行\n");
    exit(2);
}

$root = dirname(__DIR__);
$serverScript = $root . '/bin/zpte-lsp';
if (!is_file($serverScript)) {
    fwrite(STDERR, "找不到服务入口：{$serverScript}\n");
    exit(2);
}

/* ------------------------------ 测试基础设施 ------------------------------ */

$passCount = 0;
$failCount = 0;

/**
 * 断言并输出结果（中文）
 *
 * @param string $name 用例名
 * @param bool $cond 断言条件
 * @param string $detail 失败详情
 * @return bool 是否通过
 */
function check($name, $cond, $detail = '')
{
    global $passCount, $failCount;
    if ($cond) {
        $passCount++;
        echo "  ✓ {$name}\n";
        return true;
    }
    $failCount++;
    echo "  ✗ {$name}" . ($detail !== '' ? " —— {$detail}" : '') . "\n";
    return false;
}

/**
 * LSP 帧编码：Content-Length 头 + JSON body
 *
 * @param array $msg 消息体
 * @return string
 */
function lspFrame($msg)
{
    $body = json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body;
}

/**
 * LSP 测试客户端：真实子进程 + 帧解析
 */
class E2eClient
{
    /** @var resource 进程 */
    public $proc;
    /** @var array 管道 */
    public $pipes;
    /** @var string stdout 累积缓冲 */
    public $buf = '';
    /** @var array 待领取的通知（与当前等待目标不匹配的消息暂存） */
    public $pendingNotifications = array();
    /** @var array 待领取的响应（按 id 暂存） */
    public $pendingResponses = array();
    /** @var string stderr 日志文件 */
    public $stderrFile;

    /**
     * @param string $command 启动命令
     * @param string $stderrFile stderr 落盘文件
     */
    public function __construct($command, $stderrFile)
    {
        $this->stderrFile = $stderrFile;
        $spec = array(
            0 => array('pipe', 'r'),
            1 => array('pipe', 'w'),
            2 => array('file', $stderrFile, 'a'),
        );
        $this->proc = proc_open($command, $spec, $this->pipes);
        if (!is_resource($this->proc)) {
            fwrite(STDERR, "无法启动服务进程：{$command}\n");
            exit(2);
        }
        stream_set_blocking($this->pipes[0], true);
        stream_set_blocking($this->pipes[1], false);
    }

    /**
     * 发送一条消息（单次 fwrite）
     * @param array $msg
     */
    public function send($msg)
    {
        fwrite($this->pipes[0], lspFrame($msg));
    }

    /**
     * 一次 fwrite 连发多条消息（分帧边界用例）
     * @param array $msgs
     */
    public function sendMany($msgs)
    {
        $frames = '';
        foreach ($msgs as $msg) {
            $frames .= lspFrame($msg);
        }
        fwrite($this->pipes[0], $frames);
    }

    /**
     * 从缓冲提取一帧（未完整返回 null）
     * @return array|null
     */
    private function popFrame()
    {
        $pos = strpos($this->buf, "\r\n\r\n");
        if ($pos === false) {
            return null;
        }
        $header = substr($this->buf, 0, $pos);
        $len = 0;
        foreach (explode("\r\n", $header) as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2 && strtolower(trim($parts[0])) === 'content-length') {
                $len = (int)trim($parts[1]);
            }
        }
        $bodyStart = $pos + 4;
        if ($len <= 0 || strlen($this->buf) - $bodyStart < $len) {
            return null;
        }
        $body = substr($this->buf, $bodyStart, $len);
        $this->buf = substr($this->buf, $bodyStart + $len);
        $msg = json_decode($body, true);
        return is_array($msg) ? $msg : null;
    }

    /**
     * 接收下一条消息（响应 / 通知都可能），带总超时
     *
     * @param int $timeoutMs 超时毫秒
     * @return array|null 超时或 EOF 返回 null
     */
    public function recv($timeoutMs = 10000)
    {
        $deadline = microtime(true) + $timeoutMs / 1000;
        while (true) {
            $msg = $this->popFrame();
            if ($msg !== null) {
                return $msg;
            }
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                return null;
            }
            $sec = (int)floor($remaining);
            $usec = (int)(($remaining - $sec) * 1000000);
            $read = array($this->pipes[1]);
            $write = null;
            $except = null;
            $n = stream_select($read, $write, $except, $sec, $usec);
            if ($n === false) {
                return null;
            }
            if ($n === 0) {
                continue;
            }
            $chunk = fread($this->pipes[1], 65536);
            if ($chunk === '' || $chunk === false) {
                if (feof($this->pipes[1])) {
                    return null; // EOF：服务已退出
                }
                continue;
            }
            $this->buf .= $chunk;
        }
    }

    /**
     * 等待指定 id 的响应（沿途通知入暂存区）
     *
     * @param mixed $id
     * @param int $timeoutMs
     * @return array|null 响应消息
     */
    public function waitResponse($id, $timeoutMs = 15000)
    {
        if (isset($this->pendingResponses[$id])) {
            $msg = $this->pendingResponses[$id];
            unset($this->pendingResponses[$id]);
            return $msg;
        }
        $deadline = microtime(true) + $timeoutMs / 1000;
        while (true) {
            $remainingMs = (int)(($deadline - microtime(true)) * 1000);
            if ($remainingMs <= 0) {
                return null;
            }
            $msg = $this->recv($remainingMs);
            if ($msg === null) {
                return null;
            }
            if (array_key_exists('id', $msg) && !isset($msg['method'])) {
                if ($msg['id'] === $id) {
                    return $msg;
                }
                $this->pendingResponses[$msg['id']] = $msg;
                continue;
            }
            $this->pendingNotifications[] = $msg;
        }
    }

    /**
     * 等待第一条满足条件的通知（沿途响应入暂存区）
     *
     * @param callable $predicate function (array $msg): bool
     * @param int $timeoutMs
     * @return array|null 通知消息
     */
    public function waitNotification($predicate, $timeoutMs = 15000)
    {
        foreach ($this->pendingNotifications as $i => $msg) {
            if (call_user_func($predicate, $msg)) {
                unset($this->pendingNotifications[$i]);
                $this->pendingNotifications = array_values($this->pendingNotifications);
                return $msg;
            }
        }
        $deadline = microtime(true) + $timeoutMs / 1000;
        while (true) {
            $remainingMs = (int)(($deadline - microtime(true)) * 1000);
            if ($remainingMs <= 0) {
                return null;
            }
            $msg = $this->recv($remainingMs);
            if ($msg === null) {
                return null;
            }
            if (isset($msg['method']) && call_user_func($predicate, $msg)) {
                return $msg;
            }
            if (array_key_exists('id', $msg) && !isset($msg['method'])) {
                $this->pendingResponses[$msg['id']] = $msg;
                continue;
            }
            $this->pendingNotifications[] = $msg;
        }
    }

    /**
     * 排干：等某文档的下一条 publishDiagnostics（不校验内容，仅为消费队列）
     *
     * @param string $uri
     * @param int $timeoutMs
     * @return array|null
     */
    public function drainDiagnostics($uri, $timeoutMs = 10000)
    {
        return $this->waitNotification(function ($msg) use ($uri) {
            return isset($msg['method']) && $msg['method'] === 'textDocument/publishDiagnostics'
                && isset($msg['params']['uri']) && $msg['params']['uri'] === $uri;
        }, $timeoutMs);
    }

    /**
     * 结束服务（shutdown + exit），返回退出码
     *
     * @param bool $withShutdown 是否先发 shutdown
     * @return int|null 退出码（超时返回 null）
     */
    public function stop($withShutdown = true)
    {
        if ($withShutdown) {
            $this->send(array('jsonrpc' => '2.0', 'id' => 'shutdown-1', 'method' => 'shutdown', 'params' => array()));
            $resp = $this->waitResponse('shutdown-1', 5000);
            if ($resp === null) {
                fwrite(STDERR, "shutdown 无响应，直接终止进程\n");
                proc_terminate($this->proc);
                return null;
            }
        }
        $this->send(array('jsonrpc' => '2.0', 'method' => 'exit', 'params' => array()));
        $deadline = microtime(true) + 5;
        $code = null;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($this->proc);
            if (!$status['running']) {
                $code = $status['exitcode'];
                break;
            }
            usleep(50000);
        }
        if ($code === null) {
            proc_terminate($this->proc);
            proc_close($this->proc);
            return null;
        }
        proc_close($this->proc);
        return $code;
    }
}

/* ------------------------------ 测试环境准备 ------------------------------ */

// 临时模板目录（definition 用例的真实文件）
$tmpDir = rtrim(sys_get_temp_dir(), '/') . '/zpte-lsp-e2e-' . getmypid();
if (is_dir($tmpDir)) {
    // 上轮残留：清空重建
    foreach (glob($tmpDir . '/*') as $f) {
        @unlink($f);
    }
} elseif (!mkdir($tmpDir, 0777, true)) {
    fwrite(STDERR, "无法创建临时目录：{$tmpDir}\n");
    exit(2);
}
if (!mkdir($tmpDir . '/partials', 0777, true)) {
    fwrite(STDERR, "无法创建 partials 子目录\n");
    exit(2);
}
file_put_contents($tmpDir . '/partials/card.htm', "<!--{if \$title}--><h1>{\$title}</h1><!--{/if}-->");
file_put_contents($tmpDir . '/header.htm', "<header>{\$siteName}</header>");

$stderrFile = rtrim(sys_get_temp_dir(), '/') . '/zpte-lsp-e2e-stderr-' . getmypid() . '.log';
@unlink($stderrFile);

echo "zpte-language-server e2e 协议测试\n";
echo "  服务入口：{$serverScript}\n";
echo "  PHP 版本：" . PHP_VERSION . "（" . PHP_BINARY . "）\n";
echo "  模板目录：{$tmpDir}\n\n";

$client = new E2eClient(PHP_BINARY . ' ' . escapeshellarg($serverScript), $stderrFile);

/** 文档 URI 助手 */
function docUri($tmpDir, $name)
{
    return 'file://' . $tmpDir . '/' . $name;
}

/** 构造 didOpen 通知 */
function didOpen($uri, $text, $version = 1)
{
    return array(
        'jsonrpc' => '2.0',
        'method' => 'textDocument/didOpen',
        'params' => array(
            'textDocument' => array(
                'uri' => $uri,
                'languageId' => 'zpte',
                'version' => $version,
                'text' => $text,
            ),
        ),
    );
}

/** 构造整文 didChange 通知 */
function didChangeFull($uri, $text, $version)
{
    return array(
        'jsonrpc' => '2.0',
        'method' => 'textDocument/didChange',
        'params' => array(
            'textDocument' => array('uri' => $uri, 'version' => $version),
            'contentChanges' => array(array('text' => $text)),
        ),
    );
}

/** 发布诊断谓词：按 uri 匹配 */
function diagFor($uri)
{
    return function ($msg) use ($uri) {
        return isset($msg['method'])
            && $msg['method'] === 'textDocument/publishDiagnostics'
            && isset($msg['params']['uri'])
            && $msg['params']['uri'] === $uri;
    };
}

/**
 * 解码 semanticTokens data 数组 → 绝对位置 token 列表（验证 delta 非负）
 *
 * @param array $data 五元组扁平数组
 * @param bool|null $deltaOk 输出：delta 是否全部非负（协议合法性）
 * @return array {line,char,len,type}[]（type 为图例下标）
 */
function decodeSemanticTokens($data, &$deltaOk = null)
{
    $deltaOk = true;
    $tokens = array();
    $line = 0;
    $char = 0;
    for ($i = 0; $i + 4 < count($data); $i += 5) {
        $deltaLine = $data[$i];
        $deltaStart = $data[$i + 1];
        if ($deltaLine < 0 || $deltaStart < 0) {
            $deltaOk = false;
            return $tokens;
        }
        if ($deltaLine === 0) {
            $char = $char + $deltaStart;
        } else {
            $line = $line + $deltaLine;
            $char = $deltaStart;
        }
        $tokens[] = array('line' => $line, 'char' => $char, 'len' => $data[$i + 2], 'type' => $data[$i + 3]);
    }
    return $tokens;
}

/**
 * 文本的 UTF-16 code unit 长度（与服务端 TextDoc 同口径：4 字节序列计 2）
 *
 * @param string $text UTF-8 文本
 * @return int
 */
function utf16Len($text)
{
    $units = 0;
    $i = 0;
    $n = strlen($text);
    while ($i < $n) {
        $b = ord($text[$i]);
        if ($b < 0x80) {
            $len = 1;
        } elseif (($b & 0xE0) === 0xC0) {
            $len = 2;
        } elseif (($b & 0xF0) === 0xE0) {
            $len = 3;
        } elseif (($b & 0xF8) === 0xF0) {
            $len = 4;
        } else {
            $len = 1;
        }
        $units += ($len >= 4) ? 2 : 1;
        $i += $len;
    }
    return $units;
}

/**
 * 子串第 $nth 次出现处的 LSP 位置（0 基行 / UTF-16 列）——用例免手数字符列
 *
 * @param string $text 文档全文
 * @param string $needle 定位子串
 * @param int $nth 第几次出现（0 基）
 * @param bool $atEnd true = 子串末尾之后，false = 子串起点
 * @return array {line, character}
 */
function posOf($text, $needle, $nth = 0, $atEnd = true)
{
    $offset = -strlen($needle);
    for ($i = 0; $i <= $nth; $i++) {
        $offset = strpos($text, $needle, $offset + strlen($needle));
        if ($offset === false) {
            fwrite(STDERR, "e2e 定位失败：文档中第 {$nth} 次 {$needle} 不存在\n");
            exit(2);
        }
    }
    if ($atEnd) {
        $offset += strlen($needle);
    }
    $line = substr_count(substr($text, 0, $offset), "\n");
    $lineStart = ($line === 0) ? 0 : strrpos(substr($text, 0, $offset), "\n") + 1;
    return array('line' => $line, 'character' => utf16Len(substr($text, $lineStart, $offset - $lineStart)));
}

/**
 * 期望语义 token（行, 列, 长度, 类型）——由子串位置推导，免手数偏移
 *
 * @param string $text 文档全文
 * @param string $needle token 文本
 * @param int $type 图例下标
 * @param int $nth 第几次出现（0 基）
 * @return array {line, char, len, type}
 */
function tokAt($text, $needle, $type, $nth = 0)
{
    $pos = posOf($text, $needle, $nth, false);
    return array('line' => $pos['line'], 'char' => $pos['character'], 'len' => utf16Len($needle), 'type' => $type);
}

/**
 * 补全请求助手：返回 CompletionItem 数组（非数组结果按空数组计）
 *
 * @param E2eClient $client 测试客户端
 * @param string $uri 文档 URI
 * @param int $id 请求 id
 * @param int $line 0 基行
 * @param int $char UTF-16 列
 * @return array
 */
function completionAt($client, $uri, $id, $line, $char)
{
    $client->send(array(
        'jsonrpc' => '2.0', 'id' => $id, 'method' => 'textDocument/completion',
        'params' => array(
            'textDocument' => array('uri' => $uri),
            'position' => array('line' => $line, 'character' => $char),
        ),
    ));
    $resp = $client->waitResponse($id);
    return ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
}

/** 补全项 label 列表（保持服务端顺序） */
function labelsOf($items)
{
    $labels = array();
    foreach ($items as $it) {
        if (isset($it['label'])) {
            $labels[] = $it['label'];
        }
    }
    return $labels;
}

/** 按 label 取补全项（无则 null） */
function itemLabeled($items, $label)
{
    foreach ($items as $it) {
        if (isset($it['label']) && $it['label'] === $label) {
            return $it;
        }
    }
    return null;
}

/**
 * codeAction 请求助手：返回全部 CodeAction
 *
 * @param E2eClient $client 测试客户端
 * @param string $uri 文档 URI
 * @param int $id 请求 id
 * @param int $line 0 基行
 * @param int $startChar 请求区间起列
 * @param int $endChar 请求区间止列
 * @return array
 */
function codeActionsAll($client, $uri, $id, $line, $startChar, $endChar)
{
    $client->send(array(
        'jsonrpc' => '2.0', 'id' => $id, 'method' => 'textDocument/codeAction',
        'params' => array(
            'textDocument' => array('uri' => $uri),
            'range' => array(
                'start' => array('line' => $line, 'character' => $startChar),
                'end' => array('line' => $line, 'character' => $endChar),
            ),
            'context' => array('diagnostics' => array()),
        ),
    ));
    $resp = $client->waitResponse($id);
    return ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
}

/**
 * codeAction 请求助手：返回标题含 $titlePart 的首个 CodeAction（无则 null）
 *
 * @param E2eClient $client 测试客户端
 * @param string $uri 文档 URI
 * @param int $id 请求 id
 * @param int $line 0 基行
 * @param int $startChar 请求区间起列
 * @param int $endChar 请求区间止列
 * @param string $titlePart 标题片段
 * @return array|null
 */
function codeActionTitled($client, $uri, $id, $line, $startChar, $endChar, $titlePart)
{
    foreach (codeActionsAll($client, $uri, $id, $line, $startChar, $endChar) as $act) {
        if (isset($act['title']) && strpos($act['title'], $titlePart) !== false) {
            return $act;
        }
    }
    return null;
}

/**
 * 用引擎桩启动独立 server 实例：didOpen 后取回诊断与 STDERR 日志
 * （验证 EngineBridge 诊断入口类名解析：Zpte 优先 / 旧名回退 / 加载失败降级）
 *
 * @param string $serverScript 服务入口
 * @param string $stubDir 桩文件目录（兼作该实例的 tplDir）
 * @param string $name 用例名（桩文件与日志文件后缀）
 * @param string $stubCode 桩引擎 PHP 源码
 * @param string $docText 打开的文档内容
 * @return array {initialized:bool, diagnostics:array|null, log:string}
 */
function runEngineStub($serverScript, $stubDir, $name, $stubCode, $docText)
{
    $stubFile = $stubDir . '/engine-stub-' . $name . '.php';
    file_put_contents($stubFile, $stubCode);
    $stderrFile = rtrim(sys_get_temp_dir(), '/') . '/zpte-lsp-e2e-stderr-stub-' . $name . '-' . getmypid() . '.log';
    @unlink($stderrFile);
    $stubClient = new E2eClient(PHP_BINARY . ' ' . escapeshellarg($serverScript), $stderrFile);
    $stubClient->send(array(
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
        'params' => array(
            'processId' => getmypid(),
            'rootUri' => 'file://' . $stubDir,
            'capabilities' => array(),
            'initializationOptions' => array(
                // enginePath 显式指向桩：覆盖「同级 ../php-template-engine」默认解析
                'zpte' => array('tplDir' => $stubDir, 'enginePath' => $stubFile),
            ),
        ),
    ));
    $initResp = $stubClient->waitResponse(1);
    $stubClient->send(array('jsonrpc' => '2.0', 'method' => 'initialized', 'params' => array()));
    $uri = docUri($stubDir, 'stub-' . $name . '.htm');
    $stubClient->send(didOpen($uri, $docText));
    $notif = $stubClient->drainDiagnostics($uri);
    $stubClient->stop(true);
    $log = is_file($stderrFile) ? file_get_contents($stderrFile) : '';
    @unlink($stderrFile);
    return array(
        'initialized' => ($initResp !== null && isset($initResp['result']['capabilities'])),
        'diagnostics' => ($notif !== null && isset($notif['params']['diagnostics'])) ? $notif['params']['diagnostics'] : null,
        'log' => $log,
    );
}

/* ------------------------------ 1. initialize ------------------------------ */

echo "[1] initialize：能力声明\n";
$client->send(array(
    'jsonrpc' => '2.0',
    'id' => 1,
    'method' => 'initialize',
    'params' => array(
        'processId' => getmypid(),
        'rootUri' => 'file://' . $tmpDir,
        'capabilities' => array(),
        // enginePath 不显式传：验证「同级 ../php-template-engine」默认解析
        'initializationOptions' => array(
            'zpte' => array('tplDir' => $tmpDir),
        ),
    ),
));
$initResp = $client->waitResponse(1);
if (!check('initialize 收到响应', $initResp !== null && isset($initResp['result']['capabilities']))) {
    $client->stop(false);
    exit(1);
}
$caps = $initResp['result']['capabilities'];
check('completionProvider 触发字符 = { | 空格 / -', isset($caps['completionProvider']['triggerCharacters'])
    && $caps['completionProvider']['triggerCharacters'] === array('{', '|', ' ', '/', '-'),
    json_encode($caps, JSON_UNESCAPED_UNICODE));
check('hoverProvider / definitionProvider 声明', !empty($caps['hoverProvider']) && !empty($caps['definitionProvider']));
check('documentSymbolProvider / foldingRangeProvider 声明', !empty($caps['documentSymbolProvider']) && !empty($caps['foldingRangeProvider']));
check('textDocumentSync：openClose + 增量(2)', isset($caps['textDocumentSync']['openClose']) && $caps['textDocumentSync']['openClose'] === true
    && isset($caps['textDocumentSync']['change']) && $caps['textDocumentSync']['change'] === 2);
check('serverInfo.name = zpte-language-server', isset($initResp['result']['serverInfo']['name'])
    && $initResp['result']['serverInfo']['name'] === 'zpte-language-server');
check('serverInfo.version = 0.6.1', isset($initResp['result']['serverInfo']['version'])
    && $initResp['result']['serverInfo']['version'] === '0.6.1');
check('semanticTokensProvider：图例（含 declaration 修饰符）+ full/range 声明；pull 默认关（opt-in）',
    isset($caps['semanticTokensProvider']['legend']['tokenTypes'])
    && $caps['semanticTokensProvider']['legend']['tokenTypes'] === array('directive', 'directiveClose', 'output', 'filter', 'string', 'comment-literal', 'keyword')
    && isset($caps['semanticTokensProvider']['legend']['tokenModifiers'])
    && $caps['semanticTokensProvider']['legend']['tokenModifiers'] === array('declaration')
    && $caps['semanticTokensProvider']['full'] === true
    && isset($caps['semanticTokensProvider']['range']) && $caps['semanticTokensProvider']['range'] === true
    && !isset($caps['diagnosticProvider']),
    json_encode(isset($caps['semanticTokensProvider']) ? $caps['semanticTokensProvider'] : null, JSON_UNESCAPED_UNICODE));

/* ------------------------------ 2. 分帧 + 诊断推送 ------------------------------ */

echo "\n[2] 两帧一次 fwrite（initialized + didOpen）→ publishDiagnostics\n";
$docA = docUri($tmpDir, 'broken.htm');
$client->sendMany(array(
    array('jsonrpc' => '2.0', 'method' => 'initialized', 'params' => array()),
    didOpen($docA, "<!--{if \$a}-->x\n"),
));
$notif = $client->waitNotification(diagFor($docA));
if (!check('两帧同一缓冲区均被正确解析，publishDiagnostics 到达', $notif !== null)) {
    $client->stop(false);
    exit(1);
}
$diags = isset($notif['params']['diagnostics']) ? $notif['params']['diagnostics'] : array();
check('结构错误被识别且恰好 1 条（ZPTE101 未闭合 if）', count($diags) === 1
    && isset($diags[0]['code']) && $diags[0]['code'] === 'ZPTE101',
    json_encode($diags, JSON_UNESCAPED_UNICODE));
check('行号 1 基 → 0 基（第 1 行 → line 0）', count($diags) === 1 && $diags[0]['range']['start']['line'] === 0);
check('severity error→1，source=zpte', count($diags) === 1 && $diags[0]['severity'] === 1 && $diags[0]['source'] === 'zpte');
check('message 拼接修复建议', count($diags) === 1 && strpos($diags[0]['message'], '建议：') !== false);
check('字符区间为整行（0 → 行长）', count($diags) === 1
    && $diags[0]['range']['start']['character'] === 0
    && $diags[0]['range']['end']['character'] === strlen("<!--{if \$a}-->x"));

/* ------------------------------ 3. didChange 整文替换 ------------------------------ */

echo "\n[3] didChange 整文替换：修复清空 → 再破坏报 ZPTE103\n";
$client->send(didChangeFull($docA, "<!--{if \$a}-->x<!--{/if}-->", 2));
$notif = $client->waitNotification(diagFor($docA));
check('修复后诊断清空', $notif !== null && $notif['params']['diagnostics'] === array(),
    json_encode(isset($notif['params']) ? $notif['params'] : null, JSON_UNESCAPED_UNICODE));

$brokenTpl = "<!--{if \$a}-->x\n<!--{/loop}-->\n<!--{/if}-->\n";
$client->send(didChangeFull($docA, $brokenTpl, 3));
$notif = $client->waitNotification(diagFor($docA));
$diags = $notif !== null ? $notif['params']['diagnostics'] : array();
// 引擎对交错嵌套报两条：ZTE103（/loop 与 if 家族错排，第 2 行）与 ZTE102（错排后 /if 变多余，第 3 行）
check('交错嵌套报 ZPTE103（第 2 行 → line 1）', count($diags) >= 1
    && isset($diags[0]['code']) && $diags[0]['code'] === 'ZPTE103'
    && $diags[0]['range']['start']['line'] === 1,
    json_encode($diags, JSON_UNESCAPED_UNICODE));
check('错排后的 /if 报 ZPTE102（第 3 行 → line 2）', count($diags) >= 2
    && isset($diags[1]['code']) && $diags[1]['code'] === 'ZPTE102'
    && $diags[1]['range']['start']['line'] === 2,
    json_encode($diags, JSON_UNESCAPED_UNICODE));
$client->send(didChangeFull($docA, "<!--{if \$a}-->x<!--{/if}-->", 4));
$client->drainDiagnostics($docA);

/* ------------------------------ 4. didChange 增量修改 ------------------------------ */

echo "\n[4] didChange 增量修改（range 插入闭合标签）\n";
$docG = docUri($tmpDir, 'incremental.htm');
$gOpen = "<!--{loop \$rows as \$r}-->y";
$client->send(didOpen($docG, $gOpen . "\n"));
$notif = $client->drainDiagnostics($docG);
$diags = $notif !== null ? $notif['params']['diagnostics'] : array();
check('增量前：loop 未闭合报 ZPTE101', count($diags) === 1 && $diags[0]['code'] === 'ZPTE101',
    json_encode($diags, JSON_UNESCAPED_UNICODE));
$insertAt = strlen("<!--{loop \$rows as \$r}-->");
$client->send(array(
    'jsonrpc' => '2.0',
    'method' => 'textDocument/didChange',
    'params' => array(
        'textDocument' => array('uri' => $docG, 'version' => 2),
        'contentChanges' => array(array(
            'range' => array(
                'start' => array('line' => 0, 'character' => $insertAt),
                'end' => array('line' => 0, 'character' => $insertAt),
            ),
            'text' => "<!--{/loop}-->",
        )),
    ),
));
$notif = $client->drainDiagnostics($docG);
check('增量插入后诊断清空（range 变更生效）', $notif !== null && $notif['params']['diagnostics'] === array(),
    json_encode(isset($notif['params']) ? $notif['params'] : null, JSON_UNESCAPED_UNICODE));

/* ------------------------------ 5. 补全（指令 / 过滤器 / is 测试） ------------------------------ */

echo "\n[5] textDocument/completion\n";
// 中文前缀行：验证 UTF-16 位置映射（`中文 ` 占 3 个 code unit，而非 7 字节）
$docB = docUri($tmpDir, 'cn-prefix.htm');
$client->send(didOpen($docB, "中文 <!--{"));
$client->drainDiagnostics($docB);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 2, 'method' => 'textDocument/completion',
    'params' => array(
        'textDocument' => array('uri' => $docB),
        'position' => array('line' => 0, 'character' => 8),
    ),
));
$resp = $client->waitResponse(2);
$items = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
$labels = array();
foreach ($items as $it) {
    if (isset($it['label'])) {
        $labels[] = $it['label'];
    }
}
check('中文行 `<!--{` 后补全生效（UTF-16 列映射正确）', count($items) > 0,
    '响应：' . json_encode($resp, JSON_UNESCAPED_UNICODE));
check('指令清单含 if / loop / set', in_array('if', $labels, true) && in_array('loop', $labels, true) && in_array('set', $labels, true));
check('指令清单含闭合标签 /if', in_array('/if', $labels, true));
$ifItem = null;
$closeItem = null;
foreach ($items as $it) {
    if (isset($it['label']) && $it['label'] === 'if') {
        $ifItem = $it;
    }
    if (isset($it['label']) && $it['label'] === '/if') {
        $closeItem = $it;
    }
}
check('指令项带 Markdown 文档（含「指令」字样与语法示例）', $ifItem !== null
    && isset($ifItem['documentation']['value'])
    && strpos($ifItem['documentation']['value'], '指令 `if`') !== false
    && strpos($ifItem['documentation']['value'], '```html') !== false);
check('开启项排在闭合项之前（sortText 0/1 前缀）', $ifItem !== null && $closeItem !== null
    && substr($ifItem['sortText'], 0, 1) === '0' && substr($closeItem['sortText'], 0, 1) === '1');
check('带参指令插入片段占位（insertTextFormat=2）', $ifItem !== null
    && isset($ifItem['insertTextFormat']) && $ifItem['insertTextFormat'] === 2
    && strpos($ifItem['insertText'], 'if ${1:') === 0
    && strpos($ifItem['insertText'], '$cond') !== false);

// 过滤器补全（中文输出体）
$docC = docUri($tmpDir, 'filter.htm');
$client->send(didOpen($docC, "{\$标题|escape}"));
$client->drainDiagnostics($docC);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 3, 'method' => 'textDocument/completion',
    'params' => array(
        'textDocument' => array('uri' => $docC),
        'position' => array('line' => 0, 'character' => 5), // `|` 之后
    ),
));
$resp = $client->waitResponse(3);
$items = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
$labels = array();
$sorts = array();
foreach ($items as $it) {
    if (isset($it['label'])) {
        $labels[] = $it['label'];
        $sorts[$it['label']] = isset($it['sortText']) ? $it['sortText'] : '';
    }
}
check('`{$x|` 补全过滤器清单', in_array('escape', $labels, true) && in_array('upper', $labels, true) && in_array('page_links', $labels, true));
check('内置过滤器优先于插件过滤器（sortText 前缀）', isset($sorts['escape']) && isset($sorts['page_links'])
    && substr($sorts['escape'], 0, 1) === '0' && substr($sorts['page_links'], 0, 1) === '1');

// is 测试补全
$docD = docUri($tmpDir, 'is-test.htm');
$client->send(didOpen($docD, "<!--{if \$v is not "));
$client->drainDiagnostics($docD);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 4, 'method' => 'textDocument/completion',
    'params' => array(
        'textDocument' => array('uri' => $docD),
        'position' => array('line' => 0, 'character' => 18),
    ),
));
$resp = $client->waitResponse(4);
$items = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
$labels = array();
foreach ($items as $it) {
    if (isset($it['label'])) {
        $labels[] = $it['label'];
    }
}
check('`is not ` 后补全 is 测试类型（empty/null/array…）', in_array('empty', $labels, true) && in_array('null', $labels, true) && in_array('array', $labels, true));

/* ------------------------------ 6. 悬停 ------------------------------ */

echo "\n[6] textDocument/hover\n";
$docH = docUri($tmpDir, 'hover.htm');
$client->send(didOpen($docH, "<!--{if \$user is not null}-->"));
$client->drainDiagnostics($docH);

/** hover 请求助手 */
function hoverReq($client, $uri, $id, $line, $char)
{
    $client->send(array(
        'jsonrpc' => '2.0', 'id' => $id, 'method' => 'textDocument/hover',
        'params' => array(
            'textDocument' => array('uri' => $uri),
            'position' => array('line' => $line, 'character' => $char),
        ),
    ));
    $resp = $client->waitResponse($id);
    return ($resp !== null) ? $resp['result'] : null;
}

$hover = hoverReq($client, $docH, 10, 0, 6);
check('悬停指令名 → Markdown 文档', $hover !== null
    && isset($hover['contents']['kind']) && $hover['contents']['kind'] === 'markdown'
    && strpos($hover['contents']['value'], '指令 `if`') !== false
    && strpos($hover['contents']['value'], '<!--{if $cond}-->') !== false,
    json_encode($hover, JSON_UNESCAPED_UNICODE));
check('悬停 range 覆盖指令名', $hover !== null && isset($hover['range'])
    && $hover['range']['start']['line'] === 0 && $hover['range']['start']['character'] === 5
    && $hover['range']['end']['character'] === 7);

$hover = hoverReq($client, $docH, 11, 0, 22);
check('悬停 is 测试类型 → 等价 PHP 映射', $hover !== null
    && strpos($hover['contents']['value'], 'is 测试 `null`') !== false
    && strpos($hover['contents']['value'], '$var === null') !== false);

$hover = hoverReq($client, $docH, 12, 0, 14);
check('悬停 is 关键字 → 总览文档', $hover !== null
    && strpos($hover['contents']['value'], '### is 测试') !== false
    && strpos($hover['contents']['value'], '可用类型') !== false);

$hover = hoverReq($client, $docC, 13, 0, 7);
check('悬停过滤器（中文输出体）→ Markdown 文档', $hover !== null
    && strpos($hover['contents']['value'], '过滤器 `escape`') !== false,
    json_encode($hover, JSON_UNESCAPED_UNICODE));
check('悬停 range 按 UTF-16 计列（escape: 5..11）', $hover !== null && isset($hover['range'])
    && $hover['range']['start']['character'] === 5 && $hover['range']['end']['character'] === 11);

/* ------------------------------ 7. definition ------------------------------ */

echo "\n[7] textDocument/definition\n";
$docE = docUri($tmpDir, 'entry.htm');
$client->send(didOpen($docE, "<!--{template partials/card.htm}-->\n<!--{include header}-->\n纯文本行无指令"));
$client->drainDiagnostics($docE);

/** definition 请求助手 */
function defReq($client, $uri, $id, $line, $char)
{
    $client->send(array(
        'jsonrpc' => '2.0', 'id' => $id, 'method' => 'textDocument/definition',
        'params' => array(
            'textDocument' => array('uri' => $uri),
            'position' => array('line' => $line, 'character' => $char),
        ),
    ));
    $resp = $client->waitResponse($id);
    return ($resp !== null) ? $resp['result'] : null;
}

$loc = defReq($client, $docE, 20, 0, 20);
check('template 路径 → 目标文件 Location', $loc !== null && isset($loc['uri'])
    && substr($loc['uri'], 0, 7) === 'file://'
    && substr($loc['uri'], -strlen('partials/card.htm')) === 'partials/card.htm',
    json_encode($loc, JSON_UNESCAPED_UNICODE));
check('Location 带 range', $loc !== null && isset($loc['range']['start']['line']) && isset($loc['range']['end']['line']));
$loc = defReq($client, $docE, 21, 1, 15);
check('include 无扩展名路径自动补 .htm → header.htm', $loc !== null && isset($loc['uri'])
    && substr($loc['uri'], -strlen('header.htm')) === 'header.htm',
    json_encode($loc, JSON_UNESCAPED_UNICODE));
$loc = defReq($client, $docE, 22, 0, 5);
check('光标在指令名上（标签内）同样可解析 → card.htm', $loc !== null && isset($loc['uri'])
    && substr($loc['uri'], -strlen('partials/card.htm')) === 'partials/card.htm',
    json_encode($loc, JSON_UNESCAPED_UNICODE));
$loc = defReq($client, $docE, 23, 2, 2);
check('纯文本行（无指令标签）返回 null 且服务存活', $loc === null);

/* ------------------------------ 8. foldingRange + documentSymbol ------------------------------ */

echo "\n[8] textDocument/foldingRange + textDocument/documentSymbol\n";
$docF = docUri($tmpDir, 'outline.htm');
$outlineTpl = "<!--{* 注释\n"
    . "  跨行说明 *}-->\n"
    . "<!--{if \$list}-->\n"
    . "  <!--{loop \$list as \$v}-->\n"
    . "    <li>{\$v}</li>\n"
    . "  <!--{/loop}-->\n"
    . "<!--{else}-->\n"
    . "  <p>空</p>\n"
    . "<!--{/if}-->\n";
$client->send(didOpen($docF, $outlineTpl));
$client->drainDiagnostics($docF);

$client->send(array(
    'jsonrpc' => '2.0', 'id' => 30, 'method' => 'textDocument/foldingRange',
    'params' => array('textDocument' => array('uri' => $docF)),
));
$resp = $client->waitResponse(30);
$ranges = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
$hasComment = false;
$hasIf = false;
$hasLoop = false;
foreach ($ranges as $r) {
    if (!isset($r['startLine'], $r['endLine'])) {
        continue;
    }
    if ($r['startLine'] === 0 && $r['endLine'] === 1 && isset($r['kind']) && $r['kind'] === 'comment') {
        $hasComment = true;
    }
    if ($r['startLine'] === 2 && $r['endLine'] === 8 && (!isset($r['kind']) || $r['kind'] === 'region')) {
        $hasIf = true;
    }
    if ($r['startLine'] === 3 && $r['endLine'] === 5) {
        $hasLoop = true;
    }
}
check('foldingRange：跨行注释 → comment 折叠', $hasComment, json_encode($ranges));
check('foldingRange：if 块起止行（2..8）region', $hasIf);
check('foldingRange：嵌套 loop 起止行（3..5）', $hasLoop);

$client->send(array(
    'jsonrpc' => '2.0', 'id' => 31, 'method' => 'textDocument/documentSymbol',
    'params' => array('textDocument' => array('uri' => $docF)),
));
$resp = $client->waitResponse(31);
$symbols = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
check('documentSymbol：根符号为模板文件（File）', count($symbols) === 1
    && isset($symbols[0]['kind']) && $symbols[0]['kind'] === 1
    && isset($symbols[0]['name']) && $symbols[0]['name'] === 'outline.htm',
    json_encode($symbols, JSON_UNESCAPED_UNICODE));
$children = (isset($symbols[0]['children']) && is_array($symbols[0]['children'])) ? $symbols[0]['children'] : array();
check('根下为大纲块 if', count($children) === 1 && isset($children[0]['name']) && $children[0]['name'] === 'if');
$ifChildren = (isset($children[0]['children']) && is_array($children[0]['children'])) ? $children[0]['children'] : array();
$childNames = array();
foreach ($ifChildren as $c) {
    $childNames[] = isset($c['name']) ? $c['name'] : '?';
}
check('if 子节点含嵌套 loop 与 else 标记（按行排序）', $childNames === array('loop', 'else'),
    json_encode($childNames, JSON_UNESCAPED_UNICODE));
check('符号 selectionRange 在 range 之内（if）', isset($children[0]['range'], $children[0]['selectionRange'])
    && ($children[0]['selectionRange']['start']['line'] > $children[0]['range']['start']['line']
        || ($children[0]['selectionRange']['start']['line'] === $children[0]['range']['start']['line']
            && $children[0]['selectionRange']['start']['character'] >= $children[0]['range']['start']['character'])));

/* ------------------------------ 9. 协议边界 ------------------------------ */

echo "\n[9] 协议边界：未知方法 / cancelRequest\n";
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 99, 'method' => 'workspace/doesNotExist',
    'params' => array(),
));
$resp = $client->waitResponse(99);
check('未知请求方法回 -32601', $resp !== null
    && isset($resp['error']['code']) && $resp['error']['code'] === -32601,
    json_encode($resp, JSON_UNESCAPED_UNICODE));

$client->send(array(
    'jsonrpc' => '2.0', 'method' => '$/cancelRequest',
    'params' => array('id' => 999),
));
// cancelRequest 是通知不回包：随后发一个请求确认服务仍然存活
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 101, 'method' => 'textDocument/hover',
    'params' => array('textDocument' => array('uri' => $docH), 'position' => array('line' => 0, 'character' => 6)),
));
$resp = $client->waitResponse(101);
check('$/cancelRequest 不回包且服务存活（后续 hover 正常响应）', $resp !== null && array_key_exists('result', $resp));

/* ------------------------------ 10. semanticTokens（默认定界符） ------------------------------ */

echo "\n[10] textDocument/semanticTokens/full（默认定界符 + literal 透传 + delta 编码）\n";
$docS = docUri($tmpDir, 'semantics.htm');
$semTpl = "<!--{if \$flag}-->A<!--{/if}-->\n"
    . "{\$name|escape}\n"
    . "<!--{literal}-->raw {\$v} text<!--{/literal}-->\n"
    . "<!--{* 注释 *}-->\n"
    . "<!--{trans key=\"apples\"}-->\n"
    . "<!--{loop \$rows as \$row}-->X<!--{/loop}-->\n"
    . "<!--{template child.htm with=[\"k\"=>\"v\"] only}-->\n";
$client->send(didOpen($docS, $semTpl));
$client->drainDiagnostics($docS);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 40, 'method' => 'textDocument/semanticTokens/full',
    'params' => array('textDocument' => array('uri' => $docS)),
));
$resp = $client->waitResponse(40);
$semData = ($resp !== null && isset($resp['result']['data']) && is_array($resp['result']['data']))
    ? $resp['result']['data'] : array();
check('semanticTokens 返回五元组扁平数组（data 长度 = token 数 × 5）', count($semData) > 0 && count($semData) % 5 === 0,
    'data 长度：' . count($semData));
$deltaOk = true;
$decoded = decodeSemanticTokens($semData, $deltaOk);
check('delta 编码合法（全部增量非负，可无损解码回绝对偏移）', $deltaOk && count($decoded) > 0);
// 期望 token（图例下标：0=directive 1=directiveClose 2=output 3=filter 4=string 5=comment-literal 6=keyword）
$expectedTokens = array(
    array('line' => 0, 'char' => 5, 'len' => 2, 'type' => 0),  // if
    array('line' => 0, 'char' => 23, 'len' => 3, 'type' => 1), // /if
    array('line' => 1, 'char' => 1, 'len' => 5, 'type' => 2),  // $name
    array('line' => 1, 'char' => 7, 'len' => 6, 'type' => 3),  // escape
    array('line' => 2, 'char' => 5, 'len' => 7, 'type' => 0),  // literal
    array('line' => 2, 'char' => 34, 'len' => 8, 'type' => 1), // /literal
    array('line' => 3, 'char' => 0, 'len' => 15, 'type' => 5), // <!--{* 注释 *}-->（UTF-16 计 15）
    array('line' => 4, 'char' => 5, 'len' => 5, 'type' => 0),  // trans
    array('line' => 4, 'char' => 15, 'len' => 8, 'type' => 4), // "apples"（key= 之后）
    array('line' => 5, 'char' => 5, 'len' => 4, 'type' => 0),   // loop
    array('line' => 5, 'char' => 16, 'len' => 2, 'type' => 6),  // as（keyword）
    array('line' => 5, 'char' => 33, 'len' => 5, 'type' => 1),  // /loop
    array('line' => 6, 'char' => 5, 'len' => 8, 'type' => 0),   // template
    array('line' => 6, 'char' => 24, 'len' => 4, 'type' => 6),  // with（keyword）
    array('line' => 6, 'char' => 30, 'len' => 3, 'type' => 4),  // "k"
    array('line' => 6, 'char' => 35, 'len' => 3, 'type' => 4),  // "v"
);
check('token 总数与全部（行,列,长度,类型）精确匹配', $decoded === $expectedTokens,
    '解码结果：' . json_encode($decoded) . "\n    期望：" . json_encode($expectedTokens));
$literalContentTokens = 0;
foreach ($decoded as $t) {
    // literal 内容区：line2 的 16..28（开/闭标签之外）
    if ($t['line'] === 2 && $t['char'] >= 16 && $t['char'] < 29) {
        $literalContentTokens++;
    }
}
check('literal 保护区内容不产 token（{$v} 透传），开/闭标签仍着色', $literalContentTokens === 0
    && count($decoded) === 16,
    json_encode(array_filter($decoded, function ($t) { return $t['line'] === 2; })));

/* ------------------------------ 12. documentLink ------------------------------ */

echo "\n[12] textDocument/documentLink（include 路径可点击）\n";
file_put_contents($tmpDir . '/nav.htm', '<nav>导航</nav>');
$docL = docUri($tmpDir, 'links.htm');
$client->send(didOpen($docL, "<!--{include nav.htm}-->\n<!--{include missing.htm}-->"));
$client->drainDiagnostics($docL);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 50, 'method' => 'textDocument/documentLink',
    'params' => array('textDocument' => array('uri' => $docL)),
));
$resp = $client->waitResponse(50);
$links = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
check('documentLink 只产可解析路径（missing.htm 无链接）', count($links) === 1,
    json_encode($links, JSON_UNESCAPED_UNICODE));
if (count($links) === 1) {
    $link = $links[0];
    check('链接 target 指向 nav.htm（file URI）', substr($link['target'], -7) === 'nav.htm',
        $link['target']);
    check('链接 range 覆盖路径参数（13 → 20）', $link['range']['start']['character'] === 13
        && $link['range']['end']['character'] === 20,
        json_encode($link['range']));
}

/* ------------------------------ 13. documentHighlight ------------------------------ */

echo "\n[13] textDocument/documentHighlight（块指令同族高亮）\n";
$docH = docUri($tmpDir, 'hl.htm');
$hlTpl = "<!--{if \$a}-->A<!--{else}-->B<!--{/if}-->";
$client->send(didOpen($docH, $hlTpl));
$client->drainDiagnostics($docH);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 51, 'method' => 'textDocument/documentHighlight',
    'params' => array(
        'textDocument' => array('uri' => $docH),
        'position' => array('line' => 0, 'character' => 21), // else 分支标记上
    ),
));
$resp = $client->waitResponse(51);
$hl = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
$hlChars = array();
foreach ($hl as $h) {
    $hlChars[] = $h['range']['start']['character'];
}
check('else 上高亮 3 处（if / else / /if 名字跨度）', count($hl) === 3
    && $hlChars === array(5, 20, 34), json_encode($hl));

$client->send(array(
    'jsonrpc' => '2.0', 'id' => 51, 'method' => 'textDocument/documentHighlight',
    'params' => array(
        'textDocument' => array('uri' => $docH),
        'position' => array('line' => 0, 'character' => 14), // 文本 A 上
    ),
));
$resp = $client->waitResponse(51);
check('普通文本上无高亮（null）', $resp !== null && $resp['result'] === null,
    json_encode($resp, JSON_UNESCAPED_UNICODE));

/* ------------------------------ 14. signatureHelp ------------------------------ */

echo "\n[14] textDocument/signatureHelp（过滤器 / 指令签名）\n";
$docSig = docUri($tmpDir, 'sig.htm');
$sigTpl = "{\$name|truncate:50}\n<!--{if \$a}-->X<!--{/if}-->";
$client->send(didOpen($docSig, $sigTpl));
$client->drainDiagnostics($docSig);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 52, 'method' => 'textDocument/signatureHelp',
    'params' => array(
        'textDocument' => array('uri' => $docSig),
        'position' => array('line' => 0, 'character' => 12), // truncate 中间
    ),
));
$resp = $client->waitResponse(52);
$sig = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
check('过滤器签名命中 truncate（label 含默认参数）', isset($sig['signatures'][0]['label'])
    && strpos($sig['signatures'][0]['label'], '|truncate:50') !== false
    && $sig['activeSignature'] === 0,
    json_encode($sig, JSON_UNESCAPED_UNICODE));

$client->send(array(
    'jsonrpc' => '2.0', 'id' => 52, 'method' => 'textDocument/signatureHelp',
    'params' => array(
        'textDocument' => array('uri' => $docSig),
        'position' => array('line' => 1, 'character' => 8), // if 指令名上
    ),
));
$resp = $client->waitResponse(52);
$sig = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
check('指令签名命中（label 为 syntax 或 name+args）', isset($sig['signatures'][0]['label'])
    && strpos($sig['signatures'][0]['label'], 'if') !== false,
    json_encode($sig, JSON_UNESCAPED_UNICODE));

/* ------------------------------ 15. inlayHint ------------------------------ */

echo "\n[15] textDocument/inlayHint（include 自动补 .htm 提示）\n";
file_put_contents($tmpDir . '/page.htm', '<p>page</p>');
$docI = docUri($tmpDir, 'inlay.htm');
$client->send(didOpen($docI, "<!--{include page}-->"));
$client->drainDiagnostics($docI);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 53, 'method' => 'textDocument/inlayHint',
    'params' => array('textDocument' => array('uri' => $docI)),
));
$resp = $client->waitResponse(53);
$hints = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
check('自动补 .htm 产出 inlay 提示（→ page.htm，标签行尾）', count($hints) === 1
    && strpos($hints[0]['label'], 'page.htm') !== false
    && $hints[0]['position']['line'] === 0
    && $hints[0]['position']['character'] === 21,
    json_encode($hints, JSON_UNESCAPED_UNICODE));

/* ------------------------------ 16. codeAction ------------------------------ */

echo "\n[16] textDocument/codeAction（补闭合 / 删多余闭合）\n";
$docK = docUri($tmpDir, 'ca-open.htm');
$client->send(didOpen($docK, "<!--{if \$a}-->x"));
$notif = $client->drainDiagnostics($docK);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 54, 'method' => 'textDocument/codeAction',
    'params' => array(
        'textDocument' => array('uri' => $docK),
        'range' => array('start' => array('line' => 0, 'character' => 0), 'end' => array('line' => 0, 'character' => 1)),
        'context' => array('diagnostics' => ($notif !== null && isset($notif['params']['diagnostics'])) ? $notif['params']['diagnostics'] : array()),
    ),
));
$resp = $client->waitResponse(54);
$actions = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
$fix = null;
foreach ($actions as $act) {
    if (strpos($act['title'], '补闭合') !== false) {
        $fix = $act;
    }
}
check('未闭合 if 提供补闭合 quickfix', $fix !== null
    && $fix['kind'] === 'quickfix'
    && isset($fix['edit']['changes'][$docK][0]['newText'])
    && $fix['edit']['changes'][$docK][0]['newText'] === "\n<!--{/if}-->",
    json_encode($actions, JSON_UNESCAPED_UNICODE));

$docK2 = docUri($tmpDir, 'ca-stray.htm');
$strayTpl = "<!--{if \$a}-->x<!--{/if}-->\n<!--{/loop}-->y";
$client->send(didOpen($docK2, $strayTpl));
$client->drainDiagnostics($docK2);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 55, 'method' => 'textDocument/codeAction',
    'params' => array(
        'textDocument' => array('uri' => $docK2),
        'range' => array('start' => array('line' => 1, 'character' => 0), 'end' => array('line' => 1, 'character' => 1)),
        'context' => array('diagnostics' => array()),
    ),
));
$resp = $client->waitResponse(55);
$actions = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
$del = null;
foreach ($actions as $act) {
    if (strpos($act['title'], '删除多余') !== false) {
        $del = $act;
    }
}
check('多余闭合提供删除 quickfix（仅删标签跨度，保留行尾文本）', $del !== null
    && isset($del['edit']['changes'][$docK2][0]['range']['start']['line'])
    && $del['edit']['changes'][$docK2][0]['range']['start']['line'] === 1
    && $del['edit']['changes'][$docK2][0]['range']['start']['character'] === 0
    && $del['edit']['changes'][$docK2][0]['range']['end']['character'] === strlen('<!--{/loop}-->')
    && $del['edit']['changes'][$docK2][0]['newText'] === '',
    json_encode($actions, JSON_UNESCAPED_UNICODE));

/* ------------------------------ 17. formatting ------------------------------ */

echo "\n[17] textDocument/formatting（保守块缩进）\n";
$docF = docUri($tmpDir, 'fmt.htm');
$fmtBefore = "<!--{if \$a}-->\n<p>x</p>\n    <!--{if \$b}-->N<!--{/if}-->\n<!--{else}-->\n        <!--{/if}-->";
$client->send(didOpen($docF, $fmtBefore));
$client->drainDiagnostics($docF);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 56, 'method' => 'textDocument/formatting',
    'params' => array(
        'textDocument' => array('uri' => $docF),
        'options' => array('tabSize' => 2, 'insertSpaces' => true),
    ),
));
$resp = $client->waitResponse(56);
$edits = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
// 按 range 从后往前应用
usort($edits, function ($a, $b) {
    if ($a['range']['start']['line'] !== $b['range']['start']['line']) {
        return $b['range']['start']['line'] - $a['range']['start']['line'];
    }
    return $b['range']['start']['character'] - $a['range']['start']['character'];
});
$applied = $fmtBefore;
foreach ($edits as $edit) {
    $lines = explode("\n", $applied);
    $lineIdx = $edit['range']['start']['line'];
    $raw = $lines[$lineIdx];
    $pre = substr($raw, 0, $edit['range']['start']['character']);
    $post = substr($raw, $edit['range']['end']['character']);
    $lines[$lineIdx] = $pre . $edit['newText'] . $post;
    $applied = implode("\n", $lines);
}
$fmtExpected = "<!--{if \$a}-->\n<p>x</p>\n  <!--{if \$b}-->N<!--{/if}-->\n  <!--{else}-->\n<!--{/if}-->";
check('格式化按块深度重排指令行缩进（非指令行不动）', count($edits) >= 3 && $applied === $fmtExpected,
    'edits=' . json_encode($edits, JSON_UNESCAPED_UNICODE) . "\n结果=" . var_export($applied, true));

/* ------------------------------ 18. rename + prepareRename ------------------------------ */

echo "\n[18] textDocument/rename + prepareRename（block 继承链改名）\n";
file_put_contents($tmpDir . '/base_r.htm', '<!--{block name="title"}-->T<!--{/block}-->');
file_put_contents($tmpDir . '/page_r.htm', "<!--{extends base_r.htm}-->\n<!--{block name=\"title\"}-->P<!--{/block}-->");
$docR = docUri($tmpDir, 'page_r.htm');
$client->send(didOpen($docR, "<!--{extends base_r.htm}-->\n<!--{block name=\"title\"}-->P<!--{/block}-->"));
$client->drainDiagnostics($docR);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 57, 'method' => 'textDocument/prepareRename',
    'params' => array(
        'textDocument' => array('uri' => $docR),
        'position' => array('line' => 1, 'character' => 19), // name 值 "title" 内
    ),
));
$resp = $client->waitResponse(57);
check('prepareRename 返回值区间与占位符', $resp !== null && is_array($resp['result'])
    && isset($resp['result']['placeholder']) && $resp['result']['placeholder'] === 'title'
    && $resp['result']['range']['start']['character'] === 17,
    json_encode(isset($resp['result']) ? $resp['result'] : null));

$client->send(array(
    'jsonrpc' => '2.0', 'id' => 58, 'method' => 'textDocument/rename',
    'params' => array(
        'textDocument' => array('uri' => $docR),
        'position' => array('line' => 1, 'character' => 19),
        'newName' => 'heading',
    ),
));
$resp = $client->waitResponse(58);
$changes = ($resp !== null && is_array($resp['result']) && isset($resp['result']['changes'])) ? $resp['result']['changes'] : array();
$pageEdits = isset($changes[$docR]) ? $changes[$docR] : array();
$baseUri = '';
foreach ($changes as $uriX => $editsX) {
    if (strpos($uriX, 'base_r.htm') !== false) {
        $baseUri = $uriX;
    }
}
$baseEdits = ($baseUri !== '') ? $changes[$baseUri] : array();
check('rename 命中继承链两个文件（page + base）', count($changes) === 2
    && count($pageEdits) === 1 && count($baseEdits) === 1
    && $pageEdits[0]['newText'] === 'heading' && $baseEdits[0]['newText'] === 'heading',
    json_encode($changes, JSON_UNESCAPED_UNICODE));

/* ------------------------------ 19. workspace/symbol ------------------------------ */

echo "\n[19] workspace/symbol（tplDir 模板 / block / 宏大纲）\n";
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 59, 'method' => 'workspace/symbol',
    'params' => array('query' => 'title'),
));
$resp = $client->waitResponse(59);
$syms = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
$kindSet = array();
foreach ($syms as $sym) {
    $kindSet[$sym['kind']] = true;
}
check('workspace/symbol 命中继承链 block（page_r + base_r）', count($syms) >= 2
    && isset($kindSet[8]),
    json_encode(array_slice($syms, 0, 5), JSON_UNESCAPED_UNICODE));


/* ------------------------------ 20. codeAction：with 缺 "=" ------------------------------ */

echo "\n[20] codeAction：with 缺 =（主动探测 quickfix）\n";
$docW = docUri($tmpDir, 'with-fix.htm');
$client->send(didOpen($docW, "<!--{template sub.htm with [\"k\"=>1]}-->"));
$client->drainDiagnostics($docW);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 60, 'method' => 'textDocument/codeAction',
    'params' => array(
        'textDocument' => array('uri' => $docW),
        'range' => array('start' => array('line' => 0, 'character' => 22), 'end' => array('line' => 0, 'character' => 26)),
        'context' => array('diagnostics' => array()),
    ),
));
$resp = $client->waitResponse(60);
$acts = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
$withFix = null;
foreach ($acts as $act) {
    if (strpos($act['title'], '为 with 传参补 "="') !== false) {
        $withFix = $act;
    }
}
check('裸 with 提供补 = quickfix（插入点在 with 之后）', $withFix !== null
    && isset($withFix['edit']['changes'][$docW][0]['range']['start']['character'])
    && $withFix['edit']['changes'][$docW][0]['range']['start']['character'] === 26
    && $withFix['edit']['changes'][$docW][0]['newText'] === '=',
    json_encode($acts, JSON_UNESCAPED_UNICODE));

// 合法形态（with=）不误报
$docOK = docUri($tmpDir, 'with-ok.htm');
$client->send(didOpen($docOK, "<!--{template sub.htm with=[\"k\"=>1]}-->"));
$client->drainDiagnostics($docOK);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 60, 'method' => 'textDocument/codeAction',
    'params' => array(
        'textDocument' => array('uri' => $docOK),
        'range' => array('start' => array('line' => 0, 'character' => 0), 'end' => array('line' => 0, 'character' => 1)),
        'context' => array('diagnostics' => array()),
    ),
));
$resp = $client->waitResponse(60);
$acts = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
$noFalse = true;
foreach ($acts as $act) {
    if (strpos($act['title'], 'with') !== false) {
        $noFalse = false;
    }
}
check('合法 with= 不产生 quickfix（无误报）', $noFalse, json_encode($acts, JSON_UNESCAPED_UNICODE));

/* ------------------------------ 21. codeAction：交错嵌套交换 ------------------------------ */

echo "\n[21] codeAction：交错嵌套闭合交换\n";
$docSW = docUri($tmpDir, 'swap.htm');
$client->send(didOpen($docSW, "<!--{if \$a}--><!--{loop \$b}--><!--{/if}--><!--{/loop}-->"));
$client->drainDiagnostics($docSW);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 61, 'method' => 'textDocument/codeAction',
    'params' => array(
        'textDocument' => array('uri' => $docSW),
        'range' => array('start' => array('line' => 0, 'character' => 36), 'end' => array('line' => 0, 'character' => 37)),
        'context' => array('diagnostics' => array()),
    ),
));
$resp = $client->waitResponse(61);
$acts = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
$swapFix = null;
foreach ($acts as $act) {
    if (strpos($act['title'], '交换交错嵌套') !== false) {
        $swapFix = $act;
    }
}
check('交错嵌套提供交换 quickfix', $swapFix !== null,
    json_encode($acts, JSON_UNESCAPED_UNICODE));
if ($swapFix !== null) {
    $edit = isset($swapFix['edit']['changes'][$docSW][0]) ? $swapFix['edit']['changes'][$docSW][0] : null;
    check('交换编辑 = 后闭合 + 前闭合（相邻无内容）', $edit !== null
        && $edit['range']['start']['character'] === 30
        && $edit['range']['end']['character'] === 56
        && $edit['newText'] === '<!--{/loop}--><!--{/if}-->',
        json_encode($edit));
}

/* ------------------------------ 22. references ------------------------------ */

echo "\n[22] textDocument/references（include 路径 / block 名）\n";
$docRf = docUri($tmpDir, 'ref-include.htm');
file_put_contents($tmpDir . '/ref-include.htm', "<!--{include nav.htm}-->\n<!--{include nav.htm}-->");
$client->send(didOpen($docRf, file_get_contents($tmpDir . '/ref-include.htm')));
$client->drainDiagnostics($docRf);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 62, 'method' => 'textDocument/references',
    'params' => array(
        'textDocument' => array('uri' => $docRf),
        'position' => array('line' => 0, 'character' => 15),
        'context' => array('includeDeclaration' => true),
    ),
));
$resp = $client->waitResponse(62);
$refs = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
check('include 路径引用：自身 2 处 + 目标文件可解析', count($refs) === 2,
    json_encode($refs, JSON_UNESCAPED_UNICODE));

// includeDeclaration=false：排除光标所在出现点 → 1 处
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 63, 'method' => 'textDocument/references',
    'params' => array(
        'textDocument' => array('uri' => $docRf),
        'position' => array('line' => 0, 'character' => 15),
        'context' => array('includeDeclaration' => false),
    ),
));
$resp = $client->waitResponse(63);
$refs2 = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
check('includeDeclaration=false 排除光标出现点（2 → 1）', count($refs2) === 1,
    json_encode($refs2, JSON_UNESCAPED_UNICODE));

// block 名引用（继承链：page_r ↔ base_r 已在 tplDir）
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 62, 'method' => 'textDocument/references',
    'params' => array(
        'textDocument' => array('uri' => $docR),
        'position' => array('line' => 1, 'character' => 19), // name="title" 值上
        'context' => array('includeDeclaration' => true),
    ),
));
$resp = $client->waitResponse(62);
$refs = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
$refFiles = array();
foreach ($refs as $r) {
    $refFiles[] = $r['uri'];
}
check('block 名引用命中继承链（page_r + base_r）', count($refs) === 2
    && in_array($docR, $refFiles, true),
    json_encode($refs, JSON_UNESCAPED_UNICODE));


/* ------------------------------ 23. documentLink resolve（惰性解析） ------------------------------ */

echo "\n[23] documentLink/resolve（data.rawPath → target 按需补齐）\n";
$docDl = docUri($tmpDir, 'dl-resolve.htm');
$client->send(didOpen($docDl, "<!--{include nav.htm}-->"));
$client->drainDiagnostics($docDl);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 70, 'method' => 'textDocument/documentLink',
    'params' => array('textDocument' => array('uri' => $docDl)),
));
$resp = $client->waitResponse(70);
$links = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
check('documentLink 携带 data.rawPath（小目录急切模式直接给 target）',
    count($links) === 1 && isset($links[0]['data']['rawPath']) && $links[0]['data']['rawPath'] === 'nav.htm',
    json_encode($links, JSON_UNESCAPED_UNICODE));
// resolve 幂等：带 target 的链接原样返回；缺 target 的按 rawPath 补齐
$linkIn = $links[0];
unset($linkIn['target']);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 71, 'method' => 'documentLink/resolve',
    'params' => $linkIn,
));
$resp = $client->waitResponse(71);
$resolved = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
check('resolve 按 data.rawPath 补 target（指向 nav.htm）',
    isset($resolved['target']) && strpos($resolved['target'], 'nav.htm') !== false,
    json_encode($resolved, JSON_UNESCAPED_UNICODE));
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 72, 'method' => 'documentLink/resolve',
    'params' => $links[0],
));
$resp = $client->waitResponse(72);
check('resolve 幂等：已有 target 的链接原样返回',
    $resp !== null && is_array($resp['result']) && $resp['result'] === $links[0],
    json_encode($resp, JSON_UNESCAPED_UNICODE));

/* ------------------------------ 24. semanticTokens declaration 修饰符 ------------------------------ */

echo "\n[24] semanticTokens declaration 修饰符（block/macro 定义名）\n";
$docDecl = docUri($tmpDir, 'decl-mod.htm');
$client->send(didOpen($docDecl, "<!--{macro hero}-->M<!--{/macro}--><!--{call hero}-->"));
$client->drainDiagnostics($docDecl);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 73, 'method' => 'textDocument/semanticTokens/full',
    'params' => array('textDocument' => array('uri' => $docDecl)),
));
$resp = $client->waitResponse(73);
$declOk = false;
if ($resp !== null && isset($resp['result']['data'])) {
    $data = $resp['result']['data'];
    // 图例下标：directive=0；扫描五元组找「macro 定义名（第 0 行 char 8 附近，长度 4）带 mod bit0」
    $line = 0; $char = 0;
    for ($i = 0; $i + 4 < count($data); $i += 5) {
        if ($data[$i] === 0) { $char += $data[$i + 1]; } else { $line += $data[$i]; $char = $data[$i + 1]; }
        if ($line === 0 && $char === 5 && $data[$i + 2] === 5 && $data[$i + 3] === 0 && ($data[$i + 4] & 1) === 1) {
            $declOk = true;
        }
    }
}
check('macro 定义名（directive token）携带 declaration 修饰符位', $declOk);


/* ------------------------------ 25. completion：name= 值上下文 ------------------------------ */

echo "\n[25] completion：block/macro name= 值补全（继承链 + tplDir 宏）\n";
file_put_contents($tmpDir . '/base_r.htm', '<!--{block name="title"}-->T<!--{/block}--><!--{block name="footer"}-->F<!--{/block}-->');
file_put_contents($tmpDir . '/macros_r.htm', '<!--{macro name="hero"}-->H<!--{/macro}--><!--{macro name="foot"}-->F<!--{/macro}-->');
// 打开未写完的 block name="（光标在引号后）：应补出祖先 base_r 的块名
$docNameC = docUri($tmpDir, 'name-complete.htm');
$client->send(didOpen($docNameC, "<!--{extends base_r.htm}-->\n<!--{block name=\"\"}-->X<!--{/block}-->"));
$client->drainDiagnostics($docNameC);
// 光标定位到 name="" 两个引号之间：行 1（0 基），`<!--{block name="` = 17 字符 → char 17
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 80, 'method' => 'textDocument/completion',
    'params' => array(
        'textDocument' => array('uri' => $docNameC),
        'position' => array('line' => 1, 'character' => 17),
    ),
));
$resp = $client->waitResponse(80);
$items = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
$labels = array();
foreach ($items as $it) {
    $labels[] = $it['label'];
}
check('block name= 补全命中祖先链块名（title/footer）',
    in_array('title', $labels, true) && in_array('footer', $labels, true),
    json_encode($items, JSON_UNESCAPED_UNICODE));
$detailHit = false;
foreach ($items as $it) {
    if ($it['label'] === 'title' && strpos($it['detail'], '父模板块') !== false) {
        $detailHit = true;
    }
}
check('祖先块名条目携带「父模板块」来源 detail', $detailHit);

// call name= 补全 → tplDir 宏名（macros_r.htm 的 hero/foot）
$docCall = docUri($tmpDir, 'call_r.htm');
file_put_contents($tmpDir . '/call_r.htm', '<!--{call name=""}-->');
$client->send(didOpen($docCall, '<!--{call name=""}-->'));
$client->drainDiagnostics($docCall);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 81, 'method' => 'textDocument/completion',
    'params' => array(
        'textDocument' => array('uri' => $docCall),
        'position' => array('line' => 0, 'character' => 16),
    ),
));
$resp = $client->waitResponse(81);
$items = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
$labels = array();
foreach ($items as $it) {
    $labels[] = $it['label'];
}
check('call name= 补全命中 tplDir 宏名（hero/foot）',
    in_array('hero', $labels, true) && in_array('foot', $labels, true),
    json_encode($items, JSON_UNESCAPED_UNICODE));

/* ------------------------------ 26. pull 诊断 ------------------------------ */

echo "\n[26] textDocument/diagnostic（LSP 3.17 pull 模式）\n";
$docPD = docUri($tmpDir, 'pull-diag.htm');
$client->send(didOpen($docPD, "<!--{if \$x}-->未闭合"));
$client->drainDiagnostics($docPD);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 82, 'method' => 'textDocument/diagnostic',
    'params' => array('textDocument' => array('uri' => $docPD)),
));
$resp = $client->waitResponse(82);
$report = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
check('pull 诊断返回 full 报告且 items 非空（结构错误在列）',
    isset($report['kind']) && $report['kind'] === 'full' && count($report['items']) >= 1
    && strpos(json_encode($report['items'], JSON_UNESCAPED_UNICODE), '未闭合') !== false,
    json_encode($report, JSON_UNESCAPED_UNICODE));
// 合法模板 → items 空
$client->send(didOpen($docPD, "OK 文本"));
$client->drainDiagnostics($docPD);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 83, 'method' => 'textDocument/diagnostic',
    'params' => array('textDocument' => array('uri' => $docPD)),
));
$resp = $client->waitResponse(83);
$report = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
check('合法模板 pull 诊断 items 为空', isset($report['kind']) && $report['kind'] === 'full' && $report['items'] === array(),
    json_encode($report, JSON_UNESCAPED_UNICODE));

/* ------------------------------ 27. semanticTokens/range ------------------------------ */

echo "\n[27] semanticTokens/range（行区间子集）\n";
$docRT = docUri($tmpDir, 'range-token.htm');
$client->send(didOpen($docRT, "<!--{if \$a}-->L1<!--{/if}-->\n<!--{if \$b}-->L2<!--{/if}-->"));
$client->drainDiagnostics($docRT);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 84, 'method' => 'textDocument/semanticTokens/full',
    'params' => array('textDocument' => array('uri' => $docRT)),
));
$resp = $client->waitResponse(84);
$full = ($resp !== null && isset($resp['result']['data'])) ? $resp['result']['data'] : array();
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 85, 'method' => 'textDocument/semanticTokens/range',
    'params' => array(
        'textDocument' => array('uri' => $docRT),
        'range' => array('start' => array('line' => 0, 'character' => 0), 'end' => array('line' => 0, 'character' => 30)),
    ),
));
$resp = $client->waitResponse(85);
$ranged = ($resp !== null && isset($resp['result']['data'])) ? $resp['result']['data'] : array();
// 解码 range 结果行号（应全为 deltaLine 0 或首行绝对 0——只含第 0 行 token）
$rLine = 0;
$onlyLine0 = true;
for ($i = 0; $i + 4 < count($ranged); $i += 5) {
    if ($ranged[$i] === 0) { /* 同行 */ } else { $rLine += $ranged[$i]; }
    if ($rLine !== 0) { $onlyLine0 = false; }
}
check('range 结果只含请求行区间的 token（第 0 行）',
    count($ranged) > 0 && count($ranged) < count($full) && $onlyLine0,
    'full=' . count($full) . ' range=' . count($ranged));
check('range 结果 = 第 0 行 token 集（每行 if+关闭 2 token）',
    count($ranged) / 5 === 2,
    'full 段数=' . (count($full) / 5) . ' range 段数=' . (count($ranged) / 5));


/* ------------------------------ 28. props 指令 ------------------------------ */

echo "\n[28] props 指令：补全 / 悬停 / 语义着色（数据对齐引擎 props 契约）\n";
$docProps = docUri($tmpDir, 'props.htm');
$propsTpl = "<!--{props title=\"未命名\" count:int=\"0\" tags:array}-->\n<div>{\$title}</div>";
$client->send(didOpen($docProps, $propsTpl));
$notif = $client->drainDiagnostics($docProps);
check('props 声明零诊断（引擎结构扫描放行）', $notif !== null && $notif['params']['diagnostics'] === array(),
    json_encode($notif !== null ? $notif['params'] : null, JSON_UNESCAPED_UNICODE));

// 指令补全清单含 props（复用 [5] 的中文前缀文档 `中文 <!--{`）
$items = completionAt($client, $docB, 200, 0, 8);
$propsItem = itemLabeled($items, 'props');
check('`<!--{` 后指令补全清单含 props', $propsItem !== null, json_encode(labelsOf($items)));
check('props 补全项带中英文档并标注 component 插件来源', $propsItem !== null
    && isset($propsItem['documentation']['value'])
    && strpos($propsItem['documentation']['value'], '指令 `props`') !== false
    && strpos($propsItem['documentation']['value'], 'plugins/component.php') !== false,
    json_encode($propsItem, JSON_UNESCAPED_UNICODE));
// component / slot / embed 是块指令，闭合标签须在指令词汇表内（块配对 / 折叠 / 大纲 / 着色依赖它）
$directiveLabels = labelsOf($items);
check('component / slot / embed 的闭合标签在指令词汇表内（/component、/slot、/embed 可补全）',
    in_array('/component', $directiveLabels, true) && in_array('/slot', $directiveLabels, true)
    && in_array('/embed', $directiveLabels, true),
    json_encode($directiveLabels));

$hover = hoverReq($client, $docProps, 201, 0, 7);
check('悬停 props → 契约文档（类型白名单 / required）', $hover !== null
    && strpos($hover['contents']['value'], '指令 `props`') !== false
    && strpos($hover['contents']['value'], 'required') !== false,
    json_encode($hover, JSON_UNESCAPED_UNICODE));
check('props 悬停 range 覆盖指令名（5..10）', $hover !== null && isset($hover['range'])
    && $hover['range']['start']['character'] === 5 && $hover['range']['end']['character'] === 10);

// 语义着色：props 被识别为指令（directive），属性值字符串着 string
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 202, 'method' => 'textDocument/semanticTokens/full',
    'params' => array('textDocument' => array('uri' => $docProps)),
));
$resp = $client->waitResponse(202);
$semData = ($resp !== null && isset($resp['result']['data']) && is_array($resp['result']['data']))
    ? $resp['result']['data'] : array();
$deltaOk = true;
$decoded = decodeSemanticTokens($semData, $deltaOk);
$expectedTokens = array(
    tokAt($propsTpl, 'props', 0),       // 指令名 → directive
    tokAt($propsTpl, '"未命名"', 4),    // 默认值字符串 → string（列按 UTF-16 计）
    tokAt($propsTpl, '"0"', 4),         // int 默认值 → string
    tokAt($propsTpl, '$title', 2),      // 第 1 行输出值段 {$title} → output
);
check('semanticTokens：props 指令名着 directive、属性值字符串着 string（偏移精确）',
    $deltaOk && $decoded === $expectedTokens,
    '解码结果：' . json_encode($decoded) . "\n    期望：" . json_encode($expectedTokens));

/* ------------------------------ 29. component / embed：跳转 / 链接 / 提示 / 引用 ------------------------------ */

echo "\n[29] component / embed：definition / documentLink / inlayHint / references（name=\"…\" 路径）\n";
file_put_contents($tmpDir . '/comp-target.htm', '<b>组件</b>');
$docComp = docUri($tmpDir, 'comp-nav.htm');
$compTpl = "<!--{embed name=\"partials/card.htm\"}-->x<!--{/embed}-->\n"
    . "<!--{embed name=\"partials/card\"}-->y<!--{/embed}-->\n"
    . "<!--{component title=\"see name='evil.htm'\" name=\"partials/card.htm\"}-->z<!--{/component}-->\n"
    . "<!--{component name=\"comp-target\"}-->w<!--{/component}-->\n";
$client->send(didOpen($docComp, $compTpl));
$client->drainDiagnostics($docComp);

$pos = posOf($compTpl, 'partials/card.htm', 0, false);
$loc = defReq($client, $docComp, 210, $pos['line'], $pos['character'] + 4);
check('embed name="…" → 组件模板 Location（card.htm）', $loc !== null && isset($loc['uri'])
    && substr($loc['uri'], -strlen('partials/card.htm')) === 'partials/card.htm',
    json_encode($loc, JSON_UNESCAPED_UNICODE));
$pos = posOf($compTpl, 'partials/card', 1, false);
$loc = defReq($client, $docComp, 211, $pos['line'], $pos['character'] + 4);
check('embed 无扩展名路径自动补 .htm', $loc !== null && isset($loc['uri'])
    && substr($loc['uri'], -strlen('partials/card.htm')) === 'partials/card.htm',
    json_encode($loc, JSON_UNESCAPED_UNICODE));
$loc = defReq($client, $docComp, 212, 0, 7);
check('embed 光标在指令名上（name 值之外）不跳转', $loc === null, json_encode($loc, JSON_UNESCAPED_UNICODE));
$pos = posOf($compTpl, 'partials/card.htm', 1, false);
$loc = defReq($client, $docComp, 213, $pos['line'], $pos['character'] + 4);
check('component：name 提取引号感知——title 值内的 name=… 不误判，仍跳 card.htm', $loc !== null && isset($loc['uri'])
    && substr($loc['uri'], -strlen('partials/card.htm')) === 'partials/card.htm',
    json_encode($loc, JSON_UNESCAPED_UNICODE));
$pos = posOf($compTpl, 'comp-target', 0, false);
$loc = defReq($client, $docComp, 214, $pos['line'], $pos['character'] + 2);
check('component 无扩展名路径自动补 .htm（comp-target.htm）', $loc !== null && isset($loc['uri'])
    && substr($loc['uri'], -strlen('comp-target.htm')) === 'comp-target.htm',
    json_encode($loc, JSON_UNESCAPED_UNICODE));

// documentLink：四个开标签各一条链接，闭合标签与缺失路径不产链接
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 215, 'method' => 'textDocument/documentLink',
    'params' => array('textDocument' => array('uri' => $docComp)),
));
$resp = $client->waitResponse(215);
$links = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
check('documentLink：component / embed 的 name 路径各产一条链接（4 条，闭合标签不产）', count($links) === 4,
    json_encode($links, JSON_UNESCAPED_UNICODE));
// 期望：所写路径 / 第几次出现 / 解析目标文件名
$expectedLinks = array(
    array('raw' => 'partials/card.htm', 'nth' => 0, 'resolved' => 'partials/card.htm'),
    array('raw' => 'partials/card', 'nth' => 1, 'resolved' => 'partials/card.htm'),
    array('raw' => 'partials/card.htm', 'nth' => 1, 'resolved' => 'partials/card.htm'),
    array('raw' => 'comp-target', 'nth' => 0, 'resolved' => 'comp-target.htm'),
);
$linkOk = count($links) === 4;
for ($li = 0; $li < count($expectedLinks); $li++) {
    if (!$linkOk) {
        break;
    }
    $exp = $expectedLinks[$li];
    $link = $links[$li];
    $start = posOf($compTpl, $exp['raw'], $exp['nth'], false);
    $end = posOf($compTpl, $exp['raw'], $exp['nth'], true);
    $linkOk = $link['range']['start']['line'] === $start['line']
        && $link['range']['start']['character'] === $start['character']
        && $link['range']['end']['line'] === $end['line']
        && $link['range']['end']['character'] === $end['character']
        && substr($link['target'], -strlen($exp['resolved'])) === $exp['resolved']
        && $link['data']['rawPath'] === $exp['raw'];
}
check('documentLink：range 覆盖 name 值、target 指向解析文件、data.rawPath 为所写路径', $linkOk,
    json_encode($links, JSON_UNESCAPED_UNICODE));

// inlayHint：无扩展名的两条路径提示自动补 .htm
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 216, 'method' => 'textDocument/inlayHint',
    'params' => array('textDocument' => array('uri' => $docComp)),
));
$resp = $client->waitResponse(216);
$hints = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
check('inlayHint：embed / component 无扩展名路径提示自动补 .htm（2 条）', count($hints) === 2
    && $hints[0]['label'] === '→ card.htm' && $hints[0]['position']['line'] === 1
    && $hints[1]['label'] === '→ comp-target.htm' && $hints[1]['position']['line'] === 3,
    json_encode($hints, JSON_UNESCAPED_UNICODE));

// references：按 tplDir 磁盘扫描——当前文档落盘，另加一个引用方文件
file_put_contents($tmpDir . '/comp-nav.htm', $compTpl);
file_put_contents($tmpDir . '/comp-other.htm', "<!--{component name=\"partials/card.htm\"}-->o<!--{/component}-->");
$pos = posOf($compTpl, 'partials/card.htm', 0, false);
foreach (array(true, false) as $ri => $includeDecl) {
    $client->send(array(
        'jsonrpc' => '2.0', 'id' => 217 + $ri, 'method' => 'textDocument/references',
        'params' => array(
            'textDocument' => array('uri' => $docComp),
            'position' => array('line' => $pos['line'], 'character' => $pos['character'] + 4),
            'context' => array('includeDeclaration' => $includeDecl),
        ),
    ));
    $resp = $client->waitResponse(217 + $ri);
    $refs = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
    $refLines = array();
    $otherHits = 0;
    foreach ($refs as $r) {
        if ($r['uri'] === $docComp) {
            $refLines[] = $r['range']['start']['line'];
        } else {
            $otherHits++;
        }
    }
    sort($refLines);
    if ($includeDecl) {
        check('references：指向 card.htm 的 component / embed name 路径全部命中（本文件 3 处 + 其他文件 1 处）',
            $refLines === array(0, 1, 2) && $otherHits === 1, json_encode($refs, JSON_UNESCAPED_UNICODE));
    } else {
        check('references：includeDeclaration=false 排除光标出现点（本文件 3 → 2）',
            $refLines === array(1, 2) && $otherHits === 1, json_encode($refs, JSON_UNESCAPED_UNICODE));
    }
}

// 结构识别：component / embed / slot 的闭合标签须在指令词汇表内（块配对 / 折叠 / 大纲依赖它）
$docStruct = docUri($tmpDir, 'comp-struct.htm');
$structTpl = "<!--{component name=\"partials/card.htm\"}-->\n"
    . "  <!--{embed name=\"header\"}-->\n"
    . "    <!--{slot name=\"footer\"}-->F<!--{/slot}-->\n"
    . "  <!--{/embed}-->\n"
    . "<!--{/component}-->\n";
$client->send(didOpen($docStruct, $structTpl));
$client->drainDiagnostics($docStruct);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 240, 'method' => 'textDocument/foldingRange',
    'params' => array('textDocument' => array('uri' => $docStruct)),
));
$resp = $client->waitResponse(240);
$ranges = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
$regionPairs = array();
foreach ($ranges as $r) {
    if (isset($r['startLine'], $r['endLine']) && (!isset($r['kind']) || $r['kind'] === 'region')) {
        $regionPairs[] = array($r['startLine'], $r['endLine']);
    }
}
check('foldingRange：component / embed 块按闭合标签配对（0..4、1..3；单行 slot 不折叠）',
    $regionPairs === array(array(0, 4), array(1, 3)), json_encode($ranges));
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 241, 'method' => 'textDocument/documentSymbol',
    'params' => array('textDocument' => array('uri' => $docStruct)),
));
$resp = $client->waitResponse(241);
$symbols = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
$top = (isset($symbols[0]['children']) && is_array($symbols[0]['children'])) ? $symbols[0]['children'] : array();
$nested = (isset($top[0]['children']) && is_array($top[0]['children'])) ? $top[0]['children'] : array();
$leaf = (isset($nested[0]['children']) && is_array($nested[0]['children'])) ? $nested[0]['children'] : array();
check('documentSymbol：component → embed → slot 层级大纲（闭合标签参与块配对）',
    count($top) === 1 && $top[0]['name'] === 'component·partials/card.htm'
    && count($nested) === 1 && $nested[0]['name'] === 'embed·header'
    && count($leaf) === 1 && $leaf[0]['name'] === 'slot·footer',
    json_encode($symbols, JSON_UNESCAPED_UNICODE));
// 格式化：闭合标签参与块深度计算——component 块内缩进一层，闭合之后回到基础缩进
$docFmtC = docUri($tmpDir, 'comp-fmt.htm');
$fmtBeforeC = "<!--{component name=\"a.htm\"}-->\n      <!--{if \$b}-->N<!--{/if}-->\n<!--{/component}-->\n      <!--{if \$c}-->N<!--{/if}-->";
$client->send(didOpen($docFmtC, $fmtBeforeC));
$client->drainDiagnostics($docFmtC);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 242, 'method' => 'textDocument/formatting',
    'params' => array(
        'textDocument' => array('uri' => $docFmtC),
        'options' => array('tabSize' => 2, 'insertSpaces' => true),
    ),
));
$resp = $client->waitResponse(242);
$fmtEditsC = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
usort($fmtEditsC, function ($a, $b) {
    if ($a['range']['start']['line'] !== $b['range']['start']['line']) {
        return $b['range']['start']['line'] - $a['range']['start']['line'];
    }
    return $b['range']['start']['character'] - $a['range']['start']['character'];
});
$fmtAppliedC = $fmtBeforeC;
foreach ($fmtEditsC as $edit) {
    $fmtLines = explode("\n", $fmtAppliedC);
    $fmtIdx = $edit['range']['start']['line'];
    $fmtRaw = $fmtLines[$fmtIdx];
    $fmtLines[$fmtIdx] = substr($fmtRaw, 0, $edit['range']['start']['character']) . $edit['newText']
        . substr($fmtRaw, $edit['range']['end']['character']);
    $fmtAppliedC = implode("\n", $fmtLines);
}
check('formatting：component 块内缩进一层、闭合后回到基础缩进（闭合标签参与深度计算）',
    $fmtAppliedC === "<!--{component name=\"a.htm\"}-->\n  <!--{if \$b}-->N<!--{/if}-->\n<!--{/component}-->\n<!--{if \$c}-->N<!--{/if}-->",
    '结果=' . var_export($fmtAppliedC, true));

/* ------------------------------ 30. completion：组件属性 / defer 四模式 / props 类型 ------------------------------ */

echo "\n[30] completion：组件属性名 / defer 四模式 / props 类型\n";
$docAttr = docUri($tmpDir, 'comp-attr.htm');
$attrLines = array(
    "<!--{component }-->",
    "<!--{component}-->",
    "<!--{component name=\"card.htm\" c}-->",
    "<!--{component name=\"card.htm\" defer=\"sc}-->",
    "<!--{component name=\"card.htm\" defer=\"}-->",
    "<!--{embed defer=}-->",
    "<!--{component name=\"card.htm\" with=[\"k\" => }-->",
    "<!--{template sub.htm }-->",
    "<!--{props title=\"t\" count:}-->",
    "<!--{props count:i}-->",
    "<!--{ component ca}-->",
    "<!--{ props count:nu}-->",
);
$attrTpl = implode("\n", $attrLines);
$client->send(didOpen($docAttr, $attrTpl));
$client->drainDiagnostics($docAttr);
/** 第 $lineNo 行闭括号之前（已写内容末尾）的补全项 */
$attrComplete = function ($id, $lineNo) use ($client, $docAttr, $attrLines) {
    return completionAt($client, $docAttr, $id, $lineNo, strlen($attrLines[$lineNo]) - strlen('}-->'));
};
$deferModes = array('append', 'script', 'event', 'esi');
$allAttrNames = array('name', 'with', 'cache', 'cache-key', 'cache-tags', 'defer');

$items = $attrComplete(220, 0);
$cursorChar = strlen($attrLines[0]) - strlen('}-->');
check('component 空格后补全属性名：name / with / cache / cache-key / cache-tags / defer',
    labelsOf($items) === $allAttrNames, json_encode($items, JSON_UNESCAPED_UNICODE));
$cacheItem = itemLabeled($items, 'cache');
check('属性项为片段补全：insertText 与 textEdit.newText 同为 cache="${1:3600}"，替换光标处零宽区间',
    $cacheItem !== null && $cacheItem['insertTextFormat'] === 2
    && $cacheItem['insertText'] === 'cache="${1:3600}"'
    && $cacheItem['textEdit']['newText'] === $cacheItem['insertText']
    && $cacheItem['textEdit']['range']['start']['line'] === 0
    && $cacheItem['textEdit']['range']['start']['character'] === $cursorChar
    && $cacheItem['textEdit']['range']['end']['line'] === 0
    && $cacheItem['textEdit']['range']['end']['character'] === $cursorChar
    && strpos($cacheItem['documentation']['value'], 'cache="3600"') !== false,
    json_encode($cacheItem, JSON_UNESCAPED_UNICODE));
$withItem = itemLabeled($items, 'with');
check('with 属性项片段：with=${1:["k" => $v]}（$ 与 } 已按片段语法转义）',
    $withItem !== null && $withItem['insertText'] === 'with=${1:["k" => \$v]}'
    && strpos($withItem['documentation']['value'], 'with=["k" => $v]') !== false,
    json_encode($withItem, JSON_UNESCAPED_UNICODE));
$deferItem = itemLabeled($items, 'defer');
$deferDoc = ($deferItem !== null && isset($deferItem['documentation']['value'])) ? $deferItem['documentation']['value'] : '';
$deferDocOk = $deferItem !== null;
foreach ($deferModes as $mode) {
    if (strpos($deferDoc, '`' . $mode . '`') === false) {
        $deferDocOk = false;
    }
}
check('defer 属性项文档列出四模式取值（append / script / event / esi）', $deferDocOk,
    json_encode($deferItem, JSON_UNESCAPED_UNICODE));

$items = $attrComplete(221, 1);
// 光标紧贴指令名：仍是「指令名补全」上下文（client 按已输入词过滤），不得混入属性项
check('指令名后无空格不触发属性补全（仍为指令名补全，无属性项混入）',
    in_array('component', labelsOf($items), true)
    && array_intersect(labelsOf($items), array('name', 'with', 'cache-key', 'defer')) === array(),
    json_encode(labelsOf($items), JSON_UNESCAPED_UNICODE));
$items = $attrComplete(222, 2);
check('已写属性（name）不重复建议，前缀 c 过滤 → cache / cache-key / cache-tags',
    labelsOf($items) === array('cache', 'cache-key', 'cache-tags'), json_encode($items, JSON_UNESCAPED_UNICODE));
$cacheItem = itemLabeled($items, 'cache');
check('前缀输入经 textEdit 覆盖替换（c → cache="…"）', $cacheItem !== null
    && $cacheItem['textEdit']['range']['start']['character'] === strlen($attrLines[2]) - strlen('c}-->')
    && $cacheItem['textEdit']['range']['end']['character'] === strlen($attrLines[2]) - strlen('}-->'),
    json_encode($cacheItem, JSON_UNESCAPED_UNICODE));
$items = $attrComplete(223, 3);
$scriptItem = itemLabeled($items, 'script');
check('defer="sc → script（引号内取值补全，前缀过滤）',
    labelsOf($items) === array('script') && $scriptItem !== null
    && $scriptItem['textEdit']['newText'] === 'script' && $scriptItem['insertTextFormat'] === 1
    && $scriptItem['textEdit']['range']['start']['character'] === strlen($attrLines[3]) - strlen('sc}-->')
    && strpos($scriptItem['documentation']['value'], 'tpl_defer_allow_script') !== false,
    json_encode($items, JSON_UNESCAPED_UNICODE));
$items = $attrComplete(224, 4);
check('defer=" 后补全四模式取值（append / script / event / esi）', labelsOf($items) === $deferModes,
    json_encode($items, JSON_UNESCAPED_UNICODE));
$items = $attrComplete(225, 5);
check('embed 同义指令：不带引号的 defer= 同样补全四模式', labelsOf($items) === $deferModes,
    json_encode($items, JSON_UNESCAPED_UNICODE));
$items = $attrComplete(226, 6);
check('with=[…] 表达式内部不产属性噪音', $items === array(), json_encode($items, JSON_UNESCAPED_UNICODE));
$items = $attrComplete(227, 7);
check('template 标签不在组件属性补全范围', $items === array(), json_encode($items, JSON_UNESCAPED_UNICODE));
$items = $attrComplete(228, 8);
check('props 类型位置补全：九类型 + required',
    labelsOf($items) === array('int', 'float', 'bool', 'string', 'array', 'object', 'callable', 'scalar', 'numeric', 'required'),
    json_encode($items, JSON_UNESCAPED_UNICODE));
$intItem = itemLabeled($items, 'int');
check('props 类型项 detail 标注 props 类型，替换光标处零宽区间', $intItem !== null
    && strpos($intItem['detail'], 'props 类型') !== false
    && $intItem['textEdit']['range']['start']['character'] === strlen($attrLines[8]) - strlen('}-->')
    && $intItem['textEdit']['range']['end']['character'] === strlen($attrLines[8]) - strlen('}-->'),
    json_encode($intItem, JSON_UNESCAPED_UNICODE));
$items = $attrComplete(229, 9);
check('props 类型前缀过滤（i → int）', labelsOf($items) === array('int'),
    json_encode($items, JSON_UNESCAPED_UNICODE));
// 指令名前带空白：替换区间按前缀在文档中的真实位置计算，不偏移
$items = $attrComplete(250, 10);
$cacheItem = itemLabeled($items, 'cache');
check('指令名前有空白时属性前缀替换区间仍精确（ca → cache="…"）',
    labelsOf($items) === array('cache', 'cache-key', 'cache-tags') && $cacheItem !== null
    && $cacheItem['textEdit']['range']['start']['character'] === strlen($attrLines[10]) - strlen('ca}-->')
    && $cacheItem['textEdit']['range']['end']['character'] === strlen($attrLines[10]) - strlen('}-->'),
    json_encode($cacheItem, JSON_UNESCAPED_UNICODE));
$items = $attrComplete(251, 11);
$numericItem = itemLabeled($items, 'numeric');
check('props：指令名前有空白时类型前缀替换区间精确（nu → numeric）',
    labelsOf($items) === array('numeric') && $numericItem !== null
    && $numericItem['textEdit']['range']['start']['character'] === strlen($attrLines[11]) - strlen('nu}-->'),
    json_encode($numericItem, JSON_UNESCAPED_UNICODE));

/* ------------------------------ 31. component / embed：with quickfix + with 关键字着色 ------------------------------ */

echo "\n[31] component / embed：with 缺 = quickfix 与 with 关键字着色\n";
$withCases = array(
    array('comp-with.htm', "<!--{component name=\"a.htm\" with [\"k\"=>1]}-->x<!--{/component}-->", 'component'),
    array('embed-with.htm', "<!--{embed name=\"a.htm\" with [\"k\"=>1]}-->x<!--{/embed}-->", 'embed'),
);
foreach ($withCases as $wi => $case) {
    $docWI = docUri($tmpDir, $case[0]);
    $client->send(didOpen($docWI, $case[1]));
    $client->drainDiagnostics($docWI);
    $withStart = posOf($case[1], 'with ', 0, false);
    $fix = codeActionTitled($client, $docWI, 230 + $wi, 0, $withStart['character'], $withStart['character'] + 4, '为 with 传参补');
    check("{$case[2]} 裸 with → 补 = quickfix（插入点紧随 with）", $fix !== null
        && $fix['kind'] === 'quickfix'
        && $fix['edit']['changes'][$docWI][0]['range']['start']['character'] === $withStart['character'] + 4
        && $fix['edit']['changes'][$docWI][0]['range']['end']['character'] === $withStart['character'] + 4
        && $fix['edit']['changes'][$docWI][0]['newText'] === '=',
        json_encode($fix, JSON_UNESCAPED_UNICODE));
    // 块已正确闭合：不得因闭合标签不在词汇表而误报「补闭合」
    $bogusClose = null;
    foreach (codeActionsAll($client, $docWI, 234 + $wi, 0, 0, 10) as $act) {
        if (isset($act['title']) && strpos($act['title'], '补闭合') !== false) {
            $bogusClose = $act['title'];
        }
    }
    check("{$case[2]} 块已正确闭合：不产生误报的「补闭合」quickfix", $bogusClose === null,
    $bogusClose === null ? '' : '误报动作：' . $bogusClose);
}
// 引号内的 with 文本不误报；合法 with= 不误报
$docWQ = docUri($tmpDir, 'comp-with-ok.htm');
$client->send(didOpen($docWQ, "<!--{component name=\"a.htm\" title=\"go with me\" with=[\"k\"=>1]}-->x<!--{/component}-->"));
$client->drainDiagnostics($docWQ);
$fix = codeActionTitled($client, $docWQ, 232, 0, 0, 60, 'with');
check('component：属性值里的 with 文本与合法 with= 均不产生 quickfix', $fix === null,
    json_encode($fix, JSON_UNESCAPED_UNICODE));

// template 回归：与引擎口径一致——首参数（路径 token）不参与裸 with 判定
$docTW = docUri($tmpDir, 'tpl-with-path.htm');
$tplWithTpl = "<!--{template with.htm with [\"k\"=>1]}-->";
$client->send(didOpen($docTW, $tplWithTpl));
$client->drainDiagnostics($docTW);
$secondWith = posOf($tplWithTpl, 'with', 1, false);
$fix = codeActionTitled($client, $docTW, 235, 0, 0, 40, '为 with 传参补');
check('template：路径 token（with.htm）不误报，其后的裸 with 仍被识别', $fix !== null
    && $fix['edit']['changes'][$docTW][0]['range']['start']['character'] === $secondWith['character'] + 4,
    json_encode($fix, JSON_UNESCAPED_UNICODE));
$docTP = docUri($tmpDir, 'tpl-path-with.htm');
$client->send(didOpen($docTP, "<!--{template with a.htm}-->"));
$client->drainDiagnostics($docTP);
$fix = codeActionTitled($client, $docTP, 236, 0, 0, 26, 'with');
check('template：首参数本身是 with 词形时引擎不视为缺 =（剔除路径 token），不误报', $fix === null,
    json_encode($fix, JSON_UNESCAPED_UNICODE));

$docSemC = docUri($tmpDir, 'comp-sem.htm');
$semCompTpl = "<!--{component name=\"a.htm\" with=[\"k\" => \$v]}-->x<!--{/component}-->\n"
    . "<!--{embed name=\"a.htm\" title=\"go with me\" data-with=\"1\"}-->y<!--{/embed}-->";
$client->send(didOpen($docSemC, $semCompTpl));
$client->drainDiagnostics($docSemC);
$client->send(array(
    'jsonrpc' => '2.0', 'id' => 233, 'method' => 'textDocument/semanticTokens/full',
    'params' => array('textDocument' => array('uri' => $docSemC)),
));
$resp = $client->waitResponse(233);
$semData = ($resp !== null && isset($resp['result']['data']) && is_array($resp['result']['data']))
    ? $resp['result']['data'] : array();
$deltaOk = true;
$decoded = decodeSemanticTokens($semData, $deltaOk);
$expectedTokens = array(
    tokAt($semCompTpl, 'component', 0),      // 第 0 行：directive
    tokAt($semCompTpl, '"a.htm"', 4, 0),     // name 值 → string
    tokAt($semCompTpl, 'with', 6, 0),        // with → keyword
    tokAt($semCompTpl, '"k"', 4),            // with 表达式内的键 → string
    tokAt($semCompTpl, '/component', 1),     // 闭合 → directiveClose
    tokAt($semCompTpl, 'embed', 0),          // 第 1 行：directive
    tokAt($semCompTpl, '"a.htm"', 4, 1),     // name 值 → string
    tokAt($semCompTpl, '"go with me"', 4),   // 字符串内的 with 不着 keyword
    tokAt($semCompTpl, '"1"', 4),            // data-with 的值 → string（属性名尾段 with 不误着色）
    tokAt($semCompTpl, '/embed', 1),         // 闭合 → directiveClose
);
check('semanticTokens：component / embed 参数内的 with 着 keyword；字符串内与 data-with 中的 with 不误着色',
    $deltaOk && $decoded === $expectedTokens,
    '解码结果：' . json_encode($decoded) . "\n    期望：" . json_encode($expectedTokens));
$keywordCount = 0;
foreach ($decoded as $t) {
    if ($t['type'] === 6) {
        $keywordCount++;
    }
}
check('全文档 keyword token 仅 1 个（真实的 with）', $keywordCount === 1, json_encode($decoded));

/* ------------------------------ 32. EngineBridge：Zpte 优先 / 旧名回退 ------------------------------ */

echo "\n[32] EngineBridge 诊断入口：Zpte::validateDetailed 优先、旧名 Zandy_Template 回退（引擎桩）\n";
$stubDir = rtrim(sys_get_temp_dir(), '/') . '/zpte-lsp-e2e-stubs-' . getmypid();
if (!is_dir($stubDir) && !mkdir($stubDir, 0777, true)) {
    fwrite(STDERR, "无法创建引擎桩目录：{$stubDir}\n");
    exit(2);
}
$stubDoc = "首行\nSTUB-MARK 第二行\n第三行";
$stubOldOnly = <<<'EOT'
<?php
// 引擎桩（旧类名）：仅提供 Zandy_Template::validateDetailed——模拟 v1.21.0 之前的引擎
class Zandy_Template
{
    public static function validateDetailed($template)
    {
        if (strpos($template, 'STUB-MARK') === false) {
            return array();
        }
        return array(array(
            'code' => 'STUB001', 'level' => 'error', 'line' => 2,
            'message' => '旧名入口诊断', 'suggestion' => '旧名入口建议',
        ));
    }
}
EOT;
$stubBoth = <<<'EOT'
<?php
// 引擎桩（新旧类名并存）：两入口返回不同诊断码，验证 Zpte 优先
class Zpte
{
    public static function validateDetailed($template)
    {
        if (strpos($template, 'STUB-MARK') === false) {
            return array();
        }
        return array(array(
            'code' => 'STUB002', 'level' => 'warning', 'line' => 3,
            'message' => '新名入口诊断', 'suggestion' => '新名入口建议',
        ));
    }
}
class Zandy_Template
{
    public static function validateDetailed($template)
    {
        return array(array(
            'code' => 'STUB001', 'level' => 'error', 'line' => 1,
            'message' => '旧名入口诊断', 'suggestion' => '',
        ));
    }
}
EOT;
$stubNeither = <<<'EOT'
<?php
// 引擎桩（无诊断类）：加载后既无 Zpte 也无 Zandy_Template
function zpte_stub_nothing()
{
    return true;
}
EOT;
$oldOnly = runEngineStub($serverScript, $stubDir, 'old-only', $stubOldOnly, $stubDoc);
check('仅旧类名的引擎：回退 Zandy_Template::validateDetailed（诊断内容照常映射）',
    $oldOnly['initialized'] && is_array($oldOnly['diagnostics']) && count($oldOnly['diagnostics']) === 1
    && $oldOnly['diagnostics'][0]['code'] === 'STUB001'
    && $oldOnly['diagnostics'][0]['severity'] === 1
    && $oldOnly['diagnostics'][0]['range']['start']['line'] === 1
    && strpos($oldOnly['diagnostics'][0]['message'], '旧名入口诊断') !== false
    && strpos($oldOnly['diagnostics'][0]['message'], '建议：旧名入口建议') !== false,
    json_encode($oldOnly, JSON_UNESCAPED_UNICODE));
check('仅旧类名的引擎：STDERR 记录实际入口 Zandy_Template::validateDetailed',
    strpos($oldOnly['log'], 'Zandy_Template::validateDetailed') !== false
    && strpos($oldOnly['log'], 'Zpte::validateDetailed') === false,
    $oldOnly['log']);
$both = runEngineStub($serverScript, $stubDir, 'both', $stubBoth, $stubDoc);
check('新旧类名并存的引擎：优先走 Zpte::validateDetailed（得到新入口诊断）',
    $both['initialized'] && is_array($both['diagnostics']) && count($both['diagnostics']) === 1
    && $both['diagnostics'][0]['code'] === 'STUB002'
    && $both['diagnostics'][0]['severity'] === 2
    && $both['diagnostics'][0]['range']['start']['line'] === 2,
    json_encode($both, JSON_UNESCAPED_UNICODE));
check('新旧类名并存的引擎：STDERR 记录实际入口 Zpte::validateDetailed',
    strpos($both['log'], 'Zpte::validateDetailed') !== false
    && strpos($both['log'], 'Zandy_Template::validateDetailed') === false,
    $both['log']);
$neither = runEngineStub($serverScript, $stubDir, 'neither', $stubNeither, $stubDoc);
check('无诊断类的引擎文件：加载失败降级为零诊断且服务存活（请求有响应）',
    $neither['initialized'] && $neither['diagnostics'] === array()
    && strpos($neither['log'], '引擎加载失败') !== false,
    json_encode($neither, JSON_UNESCAPED_UNICODE));
// 桩目录为本次运行自建：用完即清
foreach (glob($stubDir . '/*') as $f) {
    @unlink($f);
}
@rmdir($stubDir);

/* ------------------------------ 11. shutdown → exit ------------------------------ */

echo "\n[11] shutdown → exit 优雅退出\n";
$code = $client->stop(true);
check('shutdown → exit 后进程退出码 0', $code === 0, '实际退出码：' . var_export($code, true));

/* ------------------------------ 汇总 ------------------------------ */

$stderrLog = is_file($stderrFile) ? file_get_contents($stderrFile) : '';
check('STDERR 中文日志（含启动与引擎加载记录）', strpos($stderrLog, '已启动') !== false
    && strpos($stderrLog, '引擎诊断后端已加载') !== false,
    $stderrLog !== '' ? '' : 'stderr 为空');
check('引擎诊断入口：真实引擎（新旧类名并存）走 Zpte::validateDetailed',
    strpos($stderrLog, 'Zpte::validateDetailed') !== false
    && strpos($stderrLog, 'Zandy_Template::validateDetailed') === false,
    $stderrLog);

/* ------------------------------ 12. 自定义定界符（独立 server 实例） ------------------------------ */

echo "\n[12] 自定义定界符贯通（[% %] + {\\$ \\$}，独立 server 实例）\n";
$customStderr = rtrim(sys_get_temp_dir(), '/') . '/zpte-lsp-e2e-stderr-custom-' . getmypid() . '.log';
@unlink($customStderr);
$customClient = new E2eClient(PHP_BINARY . ' ' . escapeshellarg($serverScript), $customStderr);
$customClient->send(array(
    'jsonrpc' => '2.0',
    'id' => 1,
    'method' => 'initialize',
    'params' => array(
        'processId' => getmypid(),
        'rootUri' => 'file://' . $tmpDir,
        'capabilities' => array(),
        'initializationOptions' => array(
            'zpte' => array(
                'tplDir' => $tmpDir,
                'delimiters' => array(
                    'logicLeft' => '[%',
                    'logicRight' => '%]',
                    'varLeft' => '{$',
                    'varRight' => '$}',
                ),
            ),
        ),
    ),
));
$initResp = $customClient->waitResponse(1);
check('自定义 server：initialize 成功（含 delimiters 配置）', $initResp !== null && isset($initResp['result']['capabilities']));

// 补全：`[%` 后指令清单
$docC2 = docUri($tmpDir, 'custom-open.htm');
$customClient->send(didOpen($docC2, '[%'));
$customClient->drainDiagnostics($docC2);
$customClient->send(array(
    'jsonrpc' => '2.0', 'id' => 2, 'method' => 'textDocument/completion',
    'params' => array(
        'textDocument' => array('uri' => $docC2),
        'position' => array('line' => 0, 'character' => 2), // `[%` 之后
    ),
));
$resp = $customClient->waitResponse(2);
$items = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
$labels = array();
foreach ($items as $it) {
    if (isset($it['label'])) {
        $labels[] = $it['label'];
    }
}
check('自定义定界符：`[%` 后补全指令清单', in_array('if', $labels, true) && in_array('/if', $labels, true) && count($items) >= 50,
    '响应条目数：' . count($items));

// 过滤器补全：`{$name|` 后（自定义输出定界符）
$docF2 = docUri($tmpDir, 'custom-filter.htm');
$customClient->send(didOpen($docF2, "{\$name|"));
$customClient->drainDiagnostics($docF2);
$customClient->send(array(
    'jsonrpc' => '2.0', 'id' => 3, 'method' => 'textDocument/completion',
    'params' => array(
        'textDocument' => array('uri' => $docF2),
        'position' => array('line' => 0, 'character' => 7), // `|` 之后
    ),
));
$resp = $customClient->waitResponse(3);
$items = ($resp !== null && is_array($resp['result'])) ? $resp['result'] : array();
$labels = array();
foreach ($items as $it) {
    if (isset($it['label'])) {
        $labels[] = $it['label'];
    }
}
check('自定义定界符：`{$x|` 后补全过滤器清单', in_array('escape', $labels, true) && in_array('upper', $labels, true));

// 悬停：自定义逻辑标签内的指令名
$docH2 = docUri($tmpDir, 'custom-hover.htm');
$customClient->send(didOpen($docH2, "[%if \$flag%]X[%/if%]\n{\$name|escape\$}"));
$customClient->drainDiagnostics($docH2);
$customClient->send(array(
    'jsonrpc' => '2.0', 'id' => 4, 'method' => 'textDocument/hover',
    'params' => array(
        'textDocument' => array('uri' => $docH2),
        'position' => array('line' => 0, 'character' => 3), // `if` 之上
    ),
));
$resp = $customClient->waitResponse(4);
$hover = ($resp !== null) ? $resp['result'] : null;
check('自定义定界符：悬停指令名 → Markdown 文档', $hover !== null
    && isset($hover['contents']['value'])
    && strpos($hover['contents']['value'], '指令 `if`') !== false
    && isset($hover['range'])
    && $hover['range']['start']['line'] === 0 && $hover['range']['start']['character'] === 2
    && $hover['range']['end']['character'] === 4,
    json_encode($hover, JSON_UNESCAPED_UNICODE));

// semanticTokens：自定义组合
$customClient->send(array(
    'jsonrpc' => '2.0', 'id' => 5, 'method' => 'textDocument/semanticTokens/full',
    'params' => array('textDocument' => array('uri' => $docH2)),
));
$resp = $customClient->waitResponse(5);
$semData = ($resp !== null && isset($resp['result']['data']) && is_array($resp['result']['data']))
    ? $resp['result']['data'] : array();
$deltaOk = true;
$decoded = decodeSemanticTokens($semData, $deltaOk);
$expectedTokens = array(
    array('line' => 0, 'char' => 2, 'len' => 2, 'type' => 0),  // if
    array('line' => 0, 'char' => 15, 'len' => 3, 'type' => 1), // /if
    array('line' => 1, 'char' => 2, 'len' => 4, 'type' => 2),  // name（值段）
    array('line' => 1, 'char' => 7, 'len' => 6, 'type' => 3),  // escape（过滤器）
);
check('自定义定界符：semanticTokens 按配置扫描（token 数/类型/偏移精确匹配）',
    $deltaOk && $decoded === $expectedTokens,
    '解码结果：' . json_encode($decoded) . "\n    期望：" . json_encode($expectedTokens));

$code = $customClient->stop(true);
check('自定义 server：shutdown → exit 退出码 0', $code === 0, '实际退出码：' . var_export($code, true));
$customLog = is_file($customStderr) ? file_get_contents($customStderr) : '';
check('自定义 server：STDERR 记录定界符配置生效', strpos($customLog, '定界符配置生效') !== false
    && strpos($customLog, '[%') !== false,
    $customLog !== '' ? '' : 'stderr 为空');

/* ------------------------------ 33. 文档口径机械校验 ------------------------------ */

echo "\n[33] 文档口径机械校验（README / CHANGELOG）\n";
$readme = file_get_contents($root . '/README.md');
$changelog = file_get_contents($root . '/CHANGELOG.md');
$dispatchSrc = file_get_contents($root . '/src/Server.php') . file_get_contents($root . '/src/Handlers.php');

// 1) pull 诊断行：中英各一条（此前英文 / 中文各重复一行）
check('README：pull 诊断行中英各一条（重复诊断行已清理）',
    substr_count($readme, '`textDocument/diagnostic` (pull)') === 1
    && substr_count($readme, '`textDocument/diagnostic`（pull）') === 1);

// 2) 过期限制：pull 诊断已作为 opt-in 提供，不再声称「不提供」
check('README：不再声称不提供 pull 诊断接口',
    strpos($readme, 'pull-style interface is provided') === false
    && strpos($readme, '拉取式接口') === false);

// 3) 诊断入口口径：Zpte 优先 + 旧名回退（中英各说明：概述段写入口与回退，诊断行写入口）
check('README：诊断入口写明 Zpte::validateDetailed() 并注明旧名回退',
    substr_count($readme, '`Zpte::validateDetailed()`') === 4
    && substr_count($readme, '`Zandy_Template::validateDetailed()`') === 2,
    'Zpte 出现 ' . substr_count($readme, '`Zpte::validateDetailed()`') . ' 次（期望 4），旧名出现 '
    . substr_count($readme, '`Zandy_Template::validateDetailed()`') . ' 次（期望 2）');

// 4) 能力清单首列的 LSP 方法均在 server 分发表中（文档不声明未实现的方法）
$rowsByMethod = array();
foreach (explode("\n", $readme) as $line) {
    if (preg_match('/^\| `((?:textDocument|workspace|documentLink)\/[^`]+)`/', $line, $rm)) {
        $rowsByMethod[$rm[1]][] = $line;
    }
}
$unknownMethods = array();
foreach (array_keys($rowsByMethod) as $method) {
    // 合并书写形态展开为三个方法
    $candidates = array($method);
    if ($method === 'textDocument/didOpen/didChange/didClose') {
        $candidates = array('textDocument/didOpen', 'textDocument/didChange', 'textDocument/didClose');
    }
    foreach ($candidates as $candidate) {
        if (strpos($dispatchSrc, "'" . $candidate . "'") === false) {
            $unknownMethods[] = $candidate;
        }
    }
}
check('README：能力清单出现的 LSP 方法均有 server 分发实现', count($rowsByMethod) > 10 && $unknownMethods === array(),
    json_encode($unknownMethods));

// 5) CHANGELOG：版本标题无重复（两段 0.6.1 已合并）
$headings = array();
if (preg_match_all('/^## (.+)$/m', $changelog, $hm)) {
    $headings = $hm[1];
}
$release061 = array();
foreach ($headings as $heading) {
    if (strpos($heading, '0.6.1') === 0) {
        $release061[] = $heading;
    }
}
check('CHANGELOG：版本标题无重复（0.6.1 仅一段）',
    count($headings) === count(array_unique($headings)) && count($release061) === 1,
    json_encode($headings, JSON_UNESCAPED_UNICODE));

// 6) 本次对齐的能力在中英两栏能力表均有记载（与上方用例一一对应；行集沿用第 4 项）
$rowTerms = array(
    'textDocument/definition' => array('component', 'embed'),
    'textDocument/documentLink' => array('component', 'embed'),
    'textDocument/references' => array('component', 'embed'),
    'textDocument/inlayHint' => array('component', 'embed'),
    'textDocument/completion' => array('props', 'defer'),
    'textDocument/codeAction' => array('component', 'embed'),
    'textDocument/semanticTokens/full' => array('component', 'embed'),
);
$docRowOk = true;
$docRowDetail = array();
foreach ($rowTerms as $method => $terms) {
    $rows = isset($rowsByMethod[$method]) ? $rowsByMethod[$method] : array();
    if (count($rows) !== 2) {
        $docRowOk = false;
        $docRowDetail[] = $method . ' 行数 ' . count($rows);
        continue;
    }
    foreach ($rows as $row) {
        foreach ($terms as $term) {
            if (strpos($row, $term) === false) {
                $docRowOk = false;
                $docRowDetail[] = $method . ' 缺 ' . $term;
            }
        }
    }
}
check('README：component / embed / props / defer 能力在中英能力表均有对应行', $docRowOk,
    implode('；', $docRowDetail));

// 7) Markdown 表格列数一致：各行未转义管道数须与所在表头相同（代码跨度内的管道同样分列，须写成 \|）
$tableOk = true;
$tableDetail = '';
$inFence = false;
$headerPipes = null;
foreach (explode("\n", $readme) as $no => $line) {
    if (strpos($line, '```') === 0) {
        $inFence = !$inFence;
        $headerPipes = null;
        continue;
    }
    if ($inFence) {
        continue;
    }
    if (strpos($line, '|') === 0) {
        $pipes = substr_count(preg_replace('/\\\\\|/', '', $line), '|');
        if ($headerPipes === null) {
            $headerPipes = $pipes;
        } elseif ($pipes !== $headerPipes) {
            $tableOk = false;
            $tableDetail .= '第 ' . ($no + 1) . ' 行（' . $pipes . ' ≠ 表头 ' . $headerPipes . '）；';
        }
    } else {
        $headerPipes = null;
    }
}
check('README：Markdown 表格各行列数与表头一致（代码跨度内的管道已转义）', $tableOk, $tableDetail);

echo "\n────────────────────────────────\n";
echo "通过 {$passCount} 项，失败 {$failCount} 项\n";
if ($failCount > 0) {
    echo "stderr 日志（{$stderrFile}）：\n{$stderrLog}\n";
    exit(1);
}
echo "✓ 全部用例通过\n";
exit(0);
