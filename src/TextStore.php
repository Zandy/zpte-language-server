<?php
/**
 * 文档状态管理（内存 contents，非读盘）
 *
 *   - ZpteLsp_TextStore：uri → 文档映射，处理 didOpen/didChange/didClose；
 *   - ZpteLsp_TextDoc  ：单篇文档，提供 LSP 位置（0 基行 + UTF-16 字符列）
 *     与内部字节偏移的双向换算——LSP 默认 positionEncoding 为 utf-16，
 *     中文等多字节内容的位置映射必须按 UTF-16 code unit 计数，不能用字节。
 *
 * didChange 同时支持整文替换（无 range）与增量修改（range 内替换）。
 */

class ZpteLsp_TextStore
{
    /** @var array uri(string) => ZpteLsp_TextDoc */
    private $docs = array();

    /**
     * didOpen：登记文档
     * @param string $uri 文档 URI
     * @param string $text 全文
     * @param int|null $version 版本号
     * @return ZpteLsp_TextDoc
     */
    public function open($uri, $text, $version = null)
    {
        $doc = new ZpteLsp_TextDoc($uri, $text, $version);
        $this->docs[$uri] = $doc;
        return $doc;
    }

    /**
     * didClose：移除文档
     * @param string $uri 文档 URI
     * @return void
     */
    public function close($uri)
    {
        if (array_key_exists($uri, $this->docs)) {
            unset($this->docs[$uri]);
        }
    }

    /**
     * didChange：按 contentChanges 顺序应用修改
     *
     * @param string $uri 文档 URI
     * @param array $changes contentChanges 数组（每项含 text，可含 range）
     * @param int|null $version 版本号
     * @return ZpteLsp_TextDoc|null 文档不存在时返回 null
     */
    public function applyChanges($uri, $changes, $version = null)
    {
        if (!isset($this->docs[$uri])) {
            return null;
        }
        $doc = $this->docs[$uri];
        if (is_array($changes)) {
            foreach ($changes as $change) {
                if (!is_array($change) || !isset($change['text'])) {
                    continue;
                }
                if (isset($change['range']) && is_array($change['range'])) {
                    $doc->applyRangeChange($change['range'], (string)$change['text']);
                } else {
                    $doc->setText((string)$change['text']);
                }
            }
        }
        if ($version !== null) {
            $doc->setVersion($version);
        }
        return $doc;
    }

    /**
     * 取文档
     * @param string $uri 文档 URI
     * @return ZpteLsp_TextDoc|null
     */
    public function get($uri)
    {
        return isset($this->docs[$uri]) ? $this->docs[$uri] : null;
    }

    /** @return array 全部已打开文档 */
    public function all()
    {
        return $this->docs;
    }
}

class ZpteLsp_TextDoc
{
    /** @var string 文档 URI */
    private $uri;
    /** @var string 全文（UTF-8 字节串） */
    private $text;
    /** @var int|null 版本号 */
    private $version;
    /** @var array|null 行字节内容缓存（text 变更时失效） */
    private $lines;

    /**
     * @param string $uri 文档 URI
     * @param string $text 全文
     * @param int|null $version 版本号
     */
    public function __construct($uri, $text, $version = null)
    {
        $this->uri = (string)$uri;
        $this->setText((string)$text);
        $this->version = $version;
    }

    /** @return string */
    public function getUri()
    {
        return $this->uri;
    }

    /** @return string */
    public function getText()
    {
        return $this->text;
    }

    /** @return int|null */
    public function getVersion()
    {
        return $this->version;
    }

    /** @param int|null $version */
    public function setVersion($version)
    {
        $this->version = $version;
    }

    /**
     * 整文替换（行尾统一归一为 \n，保证位置映射与字节偏移一致）
     * @param string $text
     */
    public function setText($text)
    {
        $this->text = str_replace(array("\r\n", "\r"), "\n", (string)$text);
        $this->lines = null;
    }

    /**
     * 增量修改：把 [range.start, range.end) 的内容替换为 $insert
     *
     * @param array $range LSP range（start/end 的 line/character，UTF-16 列）
     * @param string $insert 新文本
     * @return void
     */
    public function applyRangeChange($range, $insert)
    {
        $start = isset($range['start']) ? $range['start'] : array('line' => 0, 'character' => 0);
        $end = isset($range['end']) ? $range['end'] : $start;
        $startOffset = $this->positionToOffset($start);
        $endOffset = $this->positionToOffset($end);
        if ($endOffset < $startOffset) {
            $tmp = $startOffset;
            $startOffset = $endOffset;
            $endOffset = $tmp;
        }
        $this->setText(
            substr($this->text, 0, $startOffset) . $insert . substr($this->text, $endOffset)
        );
    }

    /**
     * 拆行（\n 切分，行内容不含换行符；与 LSP 行号一一对应）
     * @return array
     */
    public function getLines()
    {
        if ($this->lines === null) {
            $this->lines = explode("\n", str_replace("\r\n", "\n", $this->text));
        }
        return $this->lines;
    }

    /**
     * 取指定行文本（0 基；越界返回空串）
     * @param int $line 行号
     * @return string
     */
    public function getLineText($line)
    {
        $lines = $this->getLines();
        return isset($lines[$line]) ? $lines[$line] : '';
    }

    /**
     * 指定行的起始字节偏移
     * @param int $line 行号
     * @return int
     */
    public function getLineStartOffset($line)
    {
        $start = 0;
        $lines = $this->getLines();
        $n = min($line, count($lines));
        for ($i = 0; $i < $n; $i++) {
            $start += strlen($lines[$i]) + 1; // +1 为换行符（CRLF 已归一为 \n 计数）
        }
        return $start;
    }

    /**
     * 字节偏移 → 行号（0 基）
     * @param int $offset 字节偏移（越界夹取到文档末尾）
     * @return int
     */
    public function offsetToLine($offset)
    {
        $lines = $this->getLines();
        $pos = 0;
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $len = strlen($lines[$i]);
            if ($offset <= $pos + $len) {
                return $i;
            }
            $pos += $len + 1;
        }
        return max(0, $count - 1);
    }

    /**
     * LSP 位置 → 字节偏移
     *
     * @param array $position {line:int, character:int}（character 为 UTF-16 code unit）
     * @return int 字节偏移（行/列越界时夹取到合法范围）
     */
    public function positionToOffset($position)
    {
        $line = isset($position['line']) ? (int)$position['line'] : 0;
        $character = isset($position['character']) ? (int)$position['character'] : 0;
        $lines = $this->getLines();
        $count = count($lines);
        if ($count === 0) {
            return 0;
        }
        if ($line < 0) {
            $line = 0;
        }
        $clamped = false;
        if ($line >= $count) {
            $line = $count - 1;
            $clamped = true;
        }
        $lineText = $lines[$line];
        if ($clamped) {
            // 行越界：夹到文档末尾（最后一行的行尾）
            return $this->getLineStartOffset($line) + strlen($lineText);
        }
        return $this->getLineStartOffset($line) + self::utf16ColumnToByteOffset($lineText, $character);
    }

    /**
     * 字节偏移 → LSP 位置
     *
     * @param int $offset 字节偏移（越界夹取）
     * @return array {line:int, character:int}（character 为 UTF-16 code unit）
     */
    public function offsetToPosition($offset)
    {
        $text = $this->text;
        $max = strlen($text);
        if ($offset < 0) {
            $offset = 0;
        }
        if ($offset > $max) {
            $offset = $max;
        }
        $line = $this->offsetToLine($offset);
        $lineStart = $this->getLineStartOffset($line);
        $column = self::byteOffsetToUtf16Column($this->getLineText($line), $offset - $lineStart);
        return array('line' => $line, 'character' => $column);
    }

    /**
     * UTF-16 列号 → 行内字节偏移（列超出行尾时夹取到行尾）
     *
     * @param string $lineText 行文本（UTF-8 字节串）
     * @param int $column UTF-16 code unit 列号
     * @return int 行内字节偏移
     */
    public static function utf16ColumnToByteOffset($lineText, $column)
    {
        $n = strlen($lineText);
        $i = 0;
        $units = 0;
        while ($i < $n && $units < $column) {
            $b = ord($lineText[$i]);
            if ($b < 0x80) {
                $len = 1;
            } elseif (($b & 0xE0) === 0xC0) {
                $len = 2;
            } elseif (($b & 0xF0) === 0xE0) {
                $len = 3;
            } elseif (($b & 0xF8) === 0xF0) {
                $len = 4;
            } else {
                $len = 1; // 非法字节：按 1 字节跳过
            }
            // 4 字节序列（辅助平面字符）占 2 个 UTF-16 code unit
            $units += ($len >= 4) ? 2 : 1;
            $i += $len;
        }
        return $i;
    }

    /**
     * 行内字节偏移 → UTF-16 列号（偏移落在多字节序列中间时向下取字符边界）
     *
     * @param string $lineText 行文本（UTF-8 字节串）
     * @param int $byteOffset 行内字节偏移
     * @return int UTF-16 code unit 列号
     */
    public static function byteOffsetToUtf16Column($lineText, $byteOffset)
    {
        $n = strlen($lineText);
        if ($byteOffset > $n) {
            $byteOffset = $n;
        }
        $i = 0;
        $units = 0;
        while ($i < $n && $i < $byteOffset) {
            $b = ord($lineText[$i]);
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
            if ($i + $len > $byteOffset) {
                break; // 偏移落在字符中间：以该字符起点计
            }
            $units += ($len >= 4) ? 2 : 1;
            $i += $len;
        }
        return $units;
    }

    /**
     * 行文本的 UTF-16 长度（整行 code unit 数）
     * @param string $lineText 行文本
     * @return int
     */
    public static function lineUtf16Length($lineText)
    {
        return self::byteOffsetToUtf16Column($lineText, strlen($lineText));
    }
}
