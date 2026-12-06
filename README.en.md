# zpte-language-server

A unified Language Server for the ZPTE template language (implemented in PHP, zero Composer dependencies).

One backend shared by all IDEs: structural diagnostics, directive/filter/is-test completion, hover documentation, include/extends go-to-definition, block outline, and code folding are all provided by the same process (stdIO JSON-RPC 2.0). Diagnostics directly reuse the engine's `Zandy_Template::validateDetailed()` (the same structural scanner as production compilation), and the language inventory comes from the single data source `data/zpte.json` (drift is checked against the engine repo by `scripts/check-data.mjs`).

## Runtime requirements

- PHP 5.6+ (the same compatibility constraint as the php-template-engine engine; PHP 7/8 also fine)
- The engine repo php-template-engine (by default auto-located at this repo's sibling path `../php-template-engine/Template.php`; if not found, diagnostics are silently disabled and the other capabilities are unaffected)

## Launching

```bash
php bin/zpte-lsp
```

The LSP client starts it as a subprocess and communicates over stdIO (`Content-Length` frame headers + JSON body). **stdout carries protocol frames only**; all service logs go to STDERR.

### Initialization options (initializationOptions)

```json
{
  "initializationOptions": {
    "zpte": {
      "tplDir": "/path/to/your/template/dir",
      "enginePath": "/optional/path/to/php-template-engine/Template.php",
      "delimiters": {
        "logicLeft": "<!--{",
        "logicRight": "}-->",
        "varLeft": "{",
        "varRight": "}"
      }
    }
  }
}
```

| Option | Description |
| --- | --- |
| `zpte.tplDir` | Template root directory. `include` / `template` / `extends` jumps resolve as “tplDir + relative path + auto-append .htm” |
| `zpte.enginePath` | Path to the engine `Template.php`. Default attempts in order: sibling `../php-template-engine/Template.php` → environment variable `ZPTE_ENGINE_PATH` |
| `zpte.delimiters` | Delimiter combination (all optional; defaults to the engine defaults `<!--{ }-->` / `{ }`). Empty strings / values containing NUL or newlines are rejected and fall back to defaults (aligned with the engine's constant guard semantics). Affects the LSP's own structural scanning / completion / hover / semantic coloring; **diagnostics always go through the engine's own constants** |

## Protocol capability list

| LSP capability | Implemented | Description |
| --- | --- | --- |
| `textDocument/didOpen/didChange/didClose` | ✓ | Document state fully managed in memory (not read from disk); didChange supports full-text replacement and incremental edits (`change: 2`) |
| `textDocument/publishDiagnostics` (push) | ✓ | On didOpen/didChange runs `Zandy_Template::validateDetailed()` on the full text; diagnostics carry ZPTE100–ZTE107 codes (legacy_code retains the ZTE1xx transition), 0-based line numbers, and messages concatenated with fix suggestions; cleared on didClose |
| `textDocument/completion` | ✓ | Trigger characters `{ \| space / -`: after `<!--{` directive names (including closing tags, open items first), after `is [not]` test types, after `\|` filters (built-ins first); partial input replaced via textEdit; context determined by the configured delimiters; `name="` value-context completion (ancestor block names along the block inheritance chain / tplDir macro names in macro-call, 0.5.0) |
| `textDocument/hover` | ✓ | Directive names / `\|filter` / is test types / the `is` keyword → bilingual Chinese-English documentation (syntax/args/sample/equivalent PHP); context determined by the configured delimiters |
| `textDocument/definition` | ✓ | `template` / `include` / `include_once` / `extends` paths → Location of the target file (tplDir-relative resolution + auto-append .htm; absolute paths and `..` escapes rejected); tags located by the configured delimiters |
| `textDocument/foldingRange` | ✓ | Stack-based block pairing (aligned with the engine's close-latest-open idea): region for block start/end lines + comment for multi-line template comments; scanned with the configured delimiters |
| `textDocument/documentSymbol` | ✓ | Hierarchical outline: the root is the template file (File), block directives mapped semantically to SymbolKind (if→Boolean, loop→Array, switch→Enum, macro→Function…), branch markers (else/case/loop-else…) attached as child symbols; scanned with the configured delimiters |
| `textDocument/documentLink` | ✓ | include/include_once/template/extends paths clickable (tplDir + auto-append .htm + escape protection) |
| `textDocument/references` | ✓ | Find references of block names (within the inheritance chain) / macro names (global) / include paths |
| `textDocument/diagnostic` (pull) | opt-in | LSP 3.17 pull diagnostics (full report): enabled via `initializationOptions.zpte.pullDiagnostics: true` — off by default (prevents duplicate display alongside push) |
| `textDocument/documentHighlight` | ✓ | Same-family highlighting of block directives (open tag / close tag / branch marker name spans) |
| `textDocument/codeAction` (quickfix) | ✓ | Unclosed block → append the closing tag at the end; extra closing tag → delete (line-merging delete when it sits on its own line); literal protected zones skipped |
| `textDocument/formatting` | ✓ | Conservative block-structure indentation: directive lines re-indented by block depth; non-directive lines / literal / php / protected zones untouched |
| `textDocument/rename` + `prepareRename` | ✓ | Rename block names along the inheritance chain (ancestors + same-chain descendants); macro names / call renamed across the whole tplDir |
| `workspace/symbol` | ✓ | tplDir template / block / macro outline (query matched as a case-insensitive substring, capped at 500) |
| `textDocument/signatureHelp` | ✓ | Filter signatures (`\|name:default-args`, prefix match on incomplete input) + directive signatures (syntax) |
| `textDocument/diagnostic` (pull) | opt-in | LSP 3.17 pull diagnostics (full report): enabled via `initializationOptions.zpte.pullDiagnostics: true` — off by default (with both push and pull enabled, the same document may be displayed twice) |
| `textDocument/inlayHint` | ✓ | Inline hints of the resolution result for auto-appending .htm on include paths |
| `textDocument/semanticTokens/full` | ✓ | Delimiter-aware semantic coloring (layered over the client-side TextMate). Legend `directive / directiveClose / output / filter / string / comment-literal / keyword` (the `as`/`with` keywords), modifier `declaration` (0.5.0: block/macro definition names); range variant over line spans (0.5.0); literal protected-zone content passes through without tokens; delta encoding (spans split per line, mutually non-overlapping) |

Supported languages: `zpte`, `html`.

### Delimiter configuration boundary (alignment notes)

- `zpte.delimiters` only affects server-side scanning (completion context / hover / definition tag
  location / folding / outline / semanticTokens);
- Diagnostics (publishDiagnostics) are not affected by it — the engine's `validateDetailed()` uses
  its own `ZANDY_TEMPLATE_DELIMITER_*` constants (pre-definable before requiring the engine), so
  diagnostic results always reflect the engine's real configuration. The client's delimiters
  configuration should stay consistent with the engine constants, otherwise you get the divergence
  of “coloring/completion per configuration, diagnostics per engine”;
- With the default combination semanticTokens are still produced (the server is unaware whether the
  client has its own TextMate grammar; layered rendering is decided by the client — VSCode merges
  the two layers automatically).

## IDE integration guide

### VSCode (LSP client extension example)

VSCode itself does not launch arbitrary LSPs; it needs a thin client extension. After declaring
the dependency in `package.json`, in `extension.js`:

```js
const { LanguageClient, TransportKind } = require('vscode-languageclient');

const serverOptions = {
  command: 'php',
  args: ['/path/to/zpte-language-server/bin/zpte-lsp'],
  transport: TransportKind.stdio,
};
const clientOptions = {
  documentSelector: [{ language: 'zpte' }, { language: 'html' }],
  initializationOptions: {
    zpte: {
      tplDir: '/path/to/your/template/dir',
    },
  },
};
client = new LanguageClient('zpteLsp', 'ZPTE Language Server', serverOptions, clientOptions);
client.start();
```

Use it together with the zpte-vscode extension's syntax highlighting for the full experience:
coloring/snippets come from TextMate, while diagnostics/completion/hover/definition/outline/folding
are uniformly provided by this service.

### JetBrains (built-in LSP support in 2023.2+)

Since 2023.2 the IntelliJ Platform ships a built-in LSP client (based on the LSP API); third-party
language plugins can mount this service by declaring the `com.intellij.platform.lsp` extension point:

- Entry point: Settings → Languages & Frameworks → Language Server (the LSP server configuration
  of the corresponding plugin);
- Rough plugin-side declaration:

```xml
<extensions defaultExtensionNs="com.intellij.platform">
  <lang.server
    id="zpte"
    languageIds="zpte"
    serverCommand="php;/path/to/zpte-language-server/bin/zpte-lsp"
    initializationOptions='{"zpte":{"tplDir":"/path/to/template"}}'/>
</extensions>
```

- Older JetBrains IDE versions without LSP support cannot use it directly; upgrade to 2023.2+.

### Other LSP clients (Neovim / Helix / Sublime, etc.)

Any editor that supports stdIO LSP works:

```lua
-- Neovim (nvim-lspconfig style)
vim.lsp.start({
  name = 'zpte-lsp',
  cmd = { 'php', '/path/to/zpte-language-server/bin/zpte-lsp' },
  init_options = { zpte = { tplDir = vim.fn.getcwd() } },
  filetypes = { 'zpte', 'html' },
})
```

## Project structure

```
bin/zpte-lsp              entry point (#!/usr/bin/env php, registers a minimal autoloader)
src/Server.php            protocol layer: frame parsing / JSON-RPC dispatch / requests always replied, notifications never
src/Handlers.php          capability orchestration: initialize config, lifecycle, diagnostics push scheduling
src/TextStore.php         in-memory document state + conversion between LSP positions (UTF-16 columns) and byte offsets
src/LanguageData.php      data view of data/zpte.json + Markdown documentation construction + cursor context detection
src/CompletionProvider.php  directive / filter / is-test completion
src/HoverProvider.php       hover documentation
src/DefinitionProvider.php  include/extends/template path resolution and jumps
src/StructureScanner.php    document scanning (delimiter-aware) + stack-based block pairing → folding ranges / outline symbols
src/SemanticTokensProvider.php  semantic tokens (delimiter-aware coloring, delta encoding)
src/EngineBridge.php        engine loading and validateDetailed() diagnostic mapping (fault-tolerant degradation)
data/zpte.json            single data source of the language inventory (evolved independently from the zpte-vscode copy)
scripts/check-data.mjs    data drift detection (against the engine repo's Template.php and plugins/)
scripts/e2e.php           end-to-end protocol test (real subprocess + frame codec)
```

## Verification

```bash
# syntax check
for f in bin/zpte-lsp src/*.php; do php -l "$f"; done

# data drift detection
node scripts/check-data.mjs

# end-to-end protocol test (local PHP)
php scripts/e2e.php

# PHP 5.6 compatibility (docker)
docker run --rm -v "$(pwd)/..":/work -w /work/zpte-language-server \
  docker.m.daocloud.io/library/php:5.6-cli php scripts/e2e.php
```

## Known limitations

- Diagnostics are only pushed on didOpen/didChange (push mode); no `textDocument/diagnostic`
  pull-style interface is provided;
- Delimiters are configured once at initialize; runtime changes
  (`workspace/didChangeConfiguration`) are not supported yet (restart the service to take effect);
- semanticTokens layer over the client-side TextMate: areas not covered by semantic tokens (HTML
  tags, CSS, directive-body expressions, etc.) keep their TextMate colors; if the client has no
  TextMate grammar, uncovered areas get no coloring;
- Structural scanning only pairs by open/close tag families — sufficient for outline and folding;
  interception of structural **errors** always defers to the engine's `validateDetailed()`;
- definition only resolves `tplDir`-relative paths (the engine's `template` supports more styles
  such as parent-template-relative; the most common form is used here).
