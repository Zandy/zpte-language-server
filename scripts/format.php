<?php
/**
 * 模板格式化 CLI（scripts/format.php）
 *
 * 与 LSP textDocument/formatting 同一实现（ZpteLsp_FormattingProvider）。
 *
 * 用法：
 *   php scripts/format.php <file>          就地格式化（写回文件）
 *   php scripts/format.php <file> --check  仅检查（格式漂移 → exit 1，CI 门禁用）
 *   cat template.htm | php scripts/format.php -   从 stdin 读，stdout 出
 *
 * 退出码：0 = 无变更/已写回；1 = --check 检出格式漂移；2 = 用法/IO 错误。
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "format.php 仅支持命令行运行\n");
    exit(2);
}

define('ZPTE_LSP_ROOT', dirname(__DIR__));

spl_autoload_register(function ($class) {
    if (strpos($class, 'ZpteLsp_') === 0) {
        $file = ZPTE_LSP_ROOT . '/src/' . substr($class, strlen('ZpteLsp_')) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$args = array_slice($argv, 1);
$path = null;
$check = false;
foreach ($args as $arg) {
    if ($arg === '--check') {
        $check = true;
        continue;
    }
    if ($arg === '-h' || $arg === '--help') {
        fwrite(STDERR, "用法：php scripts/format.php <file> [--check]\n  <file>  模板文件（用 - 表示 stdin→stdout）\n  --check 仅检查格式漂移（exit 1），不写回\n");
        exit(0);
    }
    if ($path === null) {
        $path = $arg;
    } else {
        fwrite(STDERR, "多余的参数：{$arg}\n");
        exit(2);
    }
}
if ($path === null) {
    fwrite(STDERR, "用法：php scripts/format.php <file> [--check]\n");
    exit(2);
}

$fromStdin = ($path === '-');
if ($fromStdin) {
    $text = stream_get_contents(STDIN);
    if ($text === false) {
        fwrite(STDERR, "stdin 读取失败\n");
        exit(2);
    }
} else {
    if (!is_file($path)) {
        fwrite(STDERR, "文件不存在：{$path}\n");
        exit(2);
    }
    $text = file_get_contents($path);
    if ($text === false) {
        fwrite(STDERR, "文件读取失败：{$path}\n");
        exit(2);
    }
}

$data = new ZpteLsp_LanguageData();
$scanner = new ZpteLsp_StructureScanner($data);
$provider = new ZpteLsp_FormattingProvider($data, $scanner);
$doc = new ZpteLsp_TextDoc('file://' . str_replace('\\', '/', $path), $text, null);
$edits = $provider->format($doc, array('tabSize' => 2, 'insertSpaces' => true));

if ($edits === null) {
    echo ($check ? "格式无漂移\n" : "格式无变更\n");
    exit(0);
}

// 从后往前应用编辑（避免偏移失效）
usort($edits, function ($a, $b) {
    if ($a['range']['start']['line'] !== $b['range']['start']['line']) {
        return $b['range']['start']['line'] - $a['range']['start']['line'];
    }
    return $b['range']['start']['character'] - $a['range']['start']['character'];
});
foreach ($edits as $edit) {
    $doc->applyRangeChange($edit['range'], $edit['newText']);
}
$formatted = $doc->getText();

if ($check) {
    fwrite(STDERR, "格式漂移：" . count($edits) . " 处需要调整\n");
    exit(1);
}

if ($fromStdin) {
    echo $formatted;
    exit(0);
}
if (file_put_contents($path, $formatted) === false) {
    fwrite(STDERR, "写回失败：{$path}\n");
    exit(2);
}
echo "已格式化（" . count($edits) . " 处调整）\n";
exit(0);
