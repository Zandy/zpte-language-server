<?php
/**
 * LSP 协议层（stdIO JSON-RPC 2.0）
 *
 * 帧格式：Content-Length: <字节>\r\n（可含 Content-Type 等头）\r\n\r\n + JSON body。
 *
 * 关键约定：
 *   - stdout 只能走协议帧，日志一律走 STDERR；
 *   - 通知（无 id）不回包；请求（有 id）必须回 response（result 或 error）；
 *   - 优雅退出：exit 通知（shutdown 之后退出码 0，否则 1）/ 输入流 EOF；
 *   - 分帧边界：跨 fread 读取累积缓冲，逐帧提取，支持多条消息一次到达。
 */

class ZpteLsp_Server
{
    const SERVER_NAME = 'zpte-language-server';
    const SERVER_VERSION = '0.5.0';

    /** @var ZpteLsp_Handlers */
    private $handlers;
    /** @var resource 输入流 */
    private $input;
    /** @var resource 输出流（只写协议帧） */
    private $output;
    /** @var bool shutdown 已请求（决定 exit 退出码） */
    private $shutdownRequested = false;
    /** @var bool 是否仍在运行 */
    private $running = true;

    public function __construct()
    {
        $this->input = defined('STDIN') ? STDIN : fopen('php://stdin', 'rb');
        $this->output = defined('STDOUT') ? STDOUT : fopen('php://stdout', 'wb');
        $this->handlers = new ZpteLsp_Handlers(array($this, 'sendNotification'));
    }

    /**
     * 主循环：读取 → 累积缓冲 → 逐帧提取 → 分发
     * @return void
     */
    public function run()
    {
        $this->log(self::SERVER_NAME . ' ' . self::SERVER_VERSION . ' 已启动（stdIO JSON-RPC 2.0，日志走 STDERR）');
        $buffer = '';
        while ($this->running) {
            $chunk = fread($this->input, 65536);
            if ($chunk === false || $chunk === '') {
                if (feof($this->input)) {
                    break; // EOF：优雅退出
                }
                usleep(10000); // 理论上不可达：防忙轮询兜底
                continue;
            }
            $buffer .= $chunk;
            while (true) {
                $message = $this->extractMessage($buffer);
                if ($message === null) {
                    break; // 缓冲里没有完整帧
                }
                $this->dispatch($message);
                if (!$this->running) {
                    break;
                }
            }
        }
        $this->log('输入流已结束（EOF），服务退出');
        $this->shutdownProcess(0);
    }

    /**
     * 从缓冲提取一条完整消息（未完整时返回 null，缓冲保持不变）
     *
     * @param string $buffer 引用传递的累积缓冲
     * @return array|null 解码后的消息数组（JSON 非法时该帧被丢弃并返回 null）
     */
    private function extractMessage(&$buffer)
    {
        $headerEnd = strpos($buffer, "\r\n\r\n");
        if ($headerEnd === false) {
            return null;
        }
        $header = substr($buffer, 0, $headerEnd);
        $length = 0;
        foreach (explode("\r\n", $header) as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2 && strtolower(trim($parts[0])) === 'content-length') {
                $length = (int)trim($parts[1]);
            }
        }
        if ($length <= 0) {
            // 非法帧头：丢弃头部防死循环
            $this->log('收到非法帧头（缺少有效 Content-Length），已丢弃该帧头');
            $buffer = substr($buffer, $headerEnd + 4);
            return null;
        }
        $bodyStart = $headerEnd + 4;
        if (strlen($buffer) - $bodyStart < $length) {
            return null; // 帧体未到齐：等待下一次读取
        }
        $body = substr($buffer, $bodyStart, $length);
        $buffer = substr($buffer, $bodyStart + $length);
        $message = json_decode($body, true);
        if (!is_array($message)) {
            $this->log('消息体 JSON 解析失败，该帧已丢弃');
            return null;
        }
        return $message;
    }

    /**
     * 消息分发：请求必回包、通知不回包
     *
     * @param array $message 解码后的 JSON-RPC 消息
     * @return void
     */
    private function dispatch($message)
    {
        $method = isset($message['method']) ? (string)$message['method'] : '';
        $params = isset($message['params']) && is_array($message['params']) ? $message['params'] : array();
        $isRequest = array_key_exists('id', $message);
        $id = $isRequest ? $message['id'] : null;

        if ($method === '') {
            if ($isRequest) {
                $this->sendError($id, -32600, '无效请求：缺少 method 字段');
            } else {
                $this->log('收到无 method 的通知，已忽略');
            }
            return;
        }

        // exit 通知：立即退出（shutdown 之后 0，否则 1——LSP 规范）
        if ($method === 'exit' && !$isRequest) {
            $code = $this->shutdownRequested ? 0 : 1;
            $this->log('收到 exit 通知，服务退出（退出码 ' . $code . '）');
            $this->shutdownProcess($code);
            return;
        }

        if ($isRequest) {
            $this->handleRequest($method, $params, $id);
        } else {
            $this->handleNotification($method, $params);
        }
    }

    /**
     * 请求处理（一律回包：result 或 error）
     *
     * @param string $method
     * @param array $params
     * @param mixed $id
     * @return void
     */
    private function handleRequest($method, $params, $id)
    {
        try {
            switch ($method) {
                case 'initialize':
                    $result = $this->handlers->initialize($params);
                    $this->sendResponse($id, $result);
                    return;
                case 'shutdown':
                    $this->handlers->shutdown();
                    $this->shutdownRequested = true;
                    $this->sendResponse($id, null);
                    return;
                case 'textDocument/completion':
                    $this->sendResponse($id, $this->handlers->completion($params));
                    return;
                case 'textDocument/hover':
                    $this->sendResponse($id, $this->handlers->hover($params));
                    return;
                case 'textDocument/definition':
                    $this->sendResponse($id, $this->handlers->definition($params));
                    return;
                case 'textDocument/foldingRange':
                    $this->sendResponse($id, $this->handlers->foldingRange($params));
                    return;
                case 'textDocument/documentSymbol':
                    $this->sendResponse($id, $this->handlers->documentSymbol($params));
                    return;
                case 'textDocument/semanticTokens/full':
                    $this->sendResponse($id, $this->handlers->semanticTokensFull($params));
                    return;
                case 'textDocument/semanticTokens/range':
                    $this->sendResponse($id, $this->handlers->semanticTokensRange($params));
                    return;
                case 'textDocument/documentLink':
                    $this->sendResponse($id, $this->handlers->documentLink($params));
                    return;
                case 'textDocument/documentHighlight':
                    $this->sendResponse($id, $this->handlers->documentHighlight($params));
                    return;
                case 'workspace/symbol':
                    $this->sendResponse($id, $this->handlers->workspaceSymbol($params));
                    return;
                case 'textDocument/references':
                    $this->sendResponse($id, $this->handlers->references($params));
                    return;
                case 'textDocument/diagnostic':
                    $this->sendResponse($id, $this->handlers->diagnostic($params));
                    return;
                case 'documentLink/resolve':
                    $this->sendResponse($id, $this->handlers->documentLinkResolve($params));
                    return;
                case 'textDocument/signatureHelp':
                    $this->sendResponse($id, $this->handlers->signatureHelp($params));
                    return;
                case 'textDocument/inlayHint':
                    $this->sendResponse($id, $this->handlers->inlayHint($params));
                    return;
                case 'textDocument/codeAction':
                    $this->sendResponse($id, $this->handlers->codeAction($params));
                    return;
                case 'textDocument/formatting':
                    $this->sendResponse($id, $this->handlers->formatting($params));
                    return;
                case 'textDocument/rename':
                    $this->sendResponse($id, $this->handlers->rename($params));
                    return;
                case 'textDocument/prepareRename':
                    $this->sendResponse($id, $this->handlers->prepareRename($params));
                    return;
                default:
                    $this->sendError($id, -32601, '方法未实现：' . $method);
                    return;
            }
        } catch (Exception $e) {
            $this->log('请求处理异常（' . $method . '）：' . $e->getMessage());
            $this->sendError($id, -32603, '服务内部错误：' . $e->getMessage());
        }
    }

    /**
     * 通知处理（不回包）
     *
     * @param string $method
     * @param array $params
     * @return void
     */
    private function handleNotification($method, $params)
    {
        switch ($method) {
            case 'initialized':
                $this->log('客户端已就绪（initialized）');
                return;
            case 'textDocument/didOpen':
                $this->handlers->didOpen($params);
                return;
            case 'textDocument/didChange':
                $this->handlers->didChange($params);
                return;
            case 'textDocument/didClose':
                $this->handlers->didClose($params);
                return;
            case '$/cancelRequest':
                // 诊断与补全均为同步快速计算，取消请求无需处理
                return;
            default:
                // 未知通知静默忽略（仅记日志），不影响服务
                $this->log('收到未实现的通知，已忽略：' . $method);
                return;
        }
    }

    /**
     * 发送成功响应
     * @param mixed $id
     * @param mixed $result
     * @return void
     */
    private function sendResponse($id, $result)
    {
        $this->writeFrame(array(
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ));
    }

    /**
     * 发送错误响应
     * @param mixed $id
     * @param int $code
     * @param string $message
     * @return void
     */
    private function sendError($id, $code, $message)
    {
        $this->writeFrame(array(
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => array('code' => $code, 'message' => $message),
        ));
    }

    /**
     * 发送通知（服务端 → 客户端）
     *
     * @param string $method
     * @param array $params
     * @return void
     */
    public function sendNotification($method, $params)
    {
        $this->writeFrame(array(
            'jsonrpc' => '2.0',
            'method' => $method,
            'params' => $params,
        ));
    }

    /**
     * 编码并写出一帧协议消息
     *
     * @param array $message 消息体（将被 json_encode）
     * @return void
     */
    private function writeFrame($message)
    {
        if ($message === null) {
            return;
        }
        $body = json_encode(
            $message,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        if ($body === false) {
            // 编码失败（如非法 UTF-8）：回一个不含内容的内部错误，保证请求不悬挂
            $fallback = array('jsonrpc' => '2.0', 'id' => isset($message['id']) ? $message['id'] : null);
            if (array_key_exists('method', $message) === false) {
                $fallback['error'] = array('code' => -32603, 'message' => '响应 JSON 编码失败');
            } else {
                return; // 通知编码失败：放弃发送
            }
            $body = json_encode($fallback, JSON_UNESCAPED_UNICODE);
            if ($body === false) {
                return;
            }
        }
        $frame = 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body;
        $this->writeAll($frame);
    }

    /**
     * 循环写出直到全部字节落盘（fwrite 可能部分写入）
     * @param string $bytes
     * @return void
     */
    private function writeAll($bytes)
    {
        $total = strlen($bytes);
        $written = 0;
        while ($written < $total) {
            $n = fwrite($this->output, substr($bytes, $written));
            if ($n === false || $n === 0) {
                // 管道断裂：无法继续（客户端已退出）
                $this->running = false;
                return;
            }
            $written += $n;
        }
    }

    /**
     * 结束进程
     * @param int $code
     * @return void
     */
    private function shutdownProcess($code)
    {
        $this->running = false;
        exit($code);
    }

    /**
     * STDERR 中文日志（stdout 只走协议帧）
     * @param string $message
     * @return void
     */
    private function log($message)
    {
        if (defined('STDERR')) {
            fwrite(STDERR, '[' . date('H:i:s') . '] ' . $message . PHP_EOL);
        }
    }
}
