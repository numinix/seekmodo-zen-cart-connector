<?php
/**
 * Regression: encapsulated endpoint files must not mutate the core request
 * state — specifically the legacy `$_SERVER['REQUEST_METHOD'] = 'GET'` /
 * `$_POST = []` downgrade that predated the encapsulated dispatcher.
 *
 * History: when these endpoints were standalone files copied into the
 * catalog root, they required application_top.php themselves, so the
 * downgrade had to run before Zen Cart's init_sanitize.php CSRF gate saw
 * the POST. Since the encapsulated dispatch refactor, endpoint files are
 * include-only implementations the dispatcher requires at init breakpoint
 * 179 — long after init_sanitize.php (96) ran. The downgrade therefore
 * executed too late to influence core sanitization and was dead code.
 *
 * It was also never needed in the first place for these routes: core's
 * time-out redirect only fires when the POST carries an `action`
 * parameter (see includes/init_includes/init_sanitize.php in every
 * supported Zen Cart version), and Seekmodo endpoints deliberately never
 * use `action` — they route through the namespaced `seekmodo_endpoint` /
 * `seekmodo_action` parameters, which core ignores.
 *
 * Removing the dead mutation matters for reviewability: code that
 * rewrites REQUEST_METHOD reads like a CSRF bypass even when it is not
 * one. This test keeps it from coming back, and pins the captures that
 * ARE load-bearing (the signed-body read for the index trigger and the
 * JSON body read for rich suggest).
 *
 *     php tests/test_endpoints_no_request_method_mutation.php
 */
declare(strict_types=1);

$repoRoot = dirname(__DIR__);
$errors = [];
$passed = 0;
$assert = static function (bool $ok, string $label) use (&$errors, &$passed): void {
    if ($ok) {
        $passed++;
        echo "  PASS {$label}\n";
        return;
    }
    $errors[] = $label;
    echo "  FAIL {$label}\n";
};

$latestSeekmodo = static function () use ($repoRoot): ?string {
    $base = $repoRoot . DIRECTORY_SEPARATOR . 'zc_plugins' . DIRECTORY_SEPARATOR . 'Seekmodo';
    $best = null;
    $bestParts = [-1, -1, -1];
    foreach (glob($base . DIRECTORY_SEPARATOR . 'v1.3.*', GLOB_ONLYDIR) ?: [] as $dir) {
        $name = basename($dir);
        if (!preg_match('/^v(\d+)\.(\d+)\.(\d+)$/', $name, $m)) {
            continue;
        }
        $parts = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if ($parts > $bestParts) {
            $bestParts = $parts;
            $best = $dir;
        }
    }
    return is_string($best) ? $best : null;
};

$latestChatbot = static function () use ($repoRoot): ?string {
    $base = $repoRoot . DIRECTORY_SEPARATOR . 'zc_plugins' . DIRECTORY_SEPARATOR . 'SeekmodoAiChatbot';
    $best = null;
    $bestParts = [-1, -1, -1];
    foreach (glob($base . DIRECTORY_SEPARATOR . 'v*', GLOB_ONLYDIR) ?: [] as $dir) {
        $name = basename($dir);
        if (!preg_match('/^v(\d+)\.(\d+)\.(\d+)$/', $name, $m)) {
            continue;
        }
        $parts = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if ($parts > $bestParts) {
            $bestParts = $parts;
            $best = $dir;
        }
    }
    return is_string($best) ? $best : null;
};

$seekmodoTree = $latestSeekmodo();
$chatbotTree = $latestChatbot();
$assert(is_string($seekmodoTree), 'latest Seekmodo v1.3.* tree found');
$assert(is_string($chatbotTree), 'latest SeekmodoAiChatbot tree found');

if (!is_string($seekmodoTree) || !is_string($chatbotTree)) {
    fwrite(STDERR, "FAIL: plugin trees missing\n");
    exit(1);
}

$ver = basename($seekmodoTree);
echo "Using {$ver} + " . basename($chatbotTree) . "\n";

// ----- 1. No endpoint implementation mutates core request state --------

$endpointFiles = array_merge(
    glob($seekmodoTree . DIRECTORY_SEPARATOR . 'catalog' . DIRECTORY_SEPARATOR . 'numinix_seekmodo_*.php') ?: [],
    glob($seekmodoTree . DIRECTORY_SEPARATOR . 'catalog' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . '*.php') ?: [],
    glob($chatbotTree . DIRECTORY_SEPARATOR . 'catalog' . DIRECTORY_SEPARATOR . '*.php') ?: []
);
$assert($endpointFiles !== [], 'endpoint file inventory is non-empty');

foreach ($endpointFiles as $file) {
    $rel = substr((string) $file, strlen((string) $repoRoot) + 1);
    $src = (string) file_get_contents((string) $file);
    $rel = str_replace('\\', '/', $rel);
    $assert(
        preg_match('/\$_SERVER\[[\'"]REQUEST_METHOD[\'"]\]\s*=(?![=>])/', $src) !== 1,
        "{$rel} does not rewrite REQUEST_METHOD"
    );
    $assert(
        preg_match('/\$_POST\s*=\s*\[\s*\]\s*;/', $src) !== 1,
        "{$rel} does not clear \$_POST"
    );
}

// ----- 2. Load-bearing captures survive ---------------------------------

$richSuggest = $seekmodoTree . DIRECTORY_SEPARATOR . 'catalog' . DIRECTORY_SEPARATOR . 'v1' . DIRECTORY_SEPARATOR . 'suggest.php';
$richSrc = is_file($richSuggest) ? (string) file_get_contents($richSuggest) : '';
$assert(
    strpos($richSrc, "file_get_contents('php://input')") !== false,
    'rich suggest still reads the raw JSON body from php://input'
);
$assert(
    strpos($richSrc, 'json_decode($rawInput, true)') !== false,
    'rich suggest still decodes the captured raw body'
);

$trigger = $seekmodoTree . DIRECTORY_SEPARATOR . 'catalog' . DIRECTORY_SEPARATOR . 'numinix_seekmodo_index_trigger.php';
$triggerSrc = is_file($trigger) ? (string) file_get_contents($trigger) : '';
$assert(
    strpos($triggerSrc, "file_get_contents('php://input')") !== false
        && strpos($triggerSrc, '$___smMethod') !== false
        && strpos($triggerSrc, '$___smRawBody') !== false,
    'index trigger still captures method + raw body for the HMAC check'
);
$assert(
    strpos($triggerSrc, 'IndexTrigger::handle(') !== false,
    'index trigger still delegates to IndexTrigger::handle'
);

// ----- 3. Endpoints never introduce a bare `action` parameter -----------
// Core's CSRF gate only fires for POSTs carrying `action`; routing must
// stay on the namespaced seekmodo_* parameters so that remains true.
// Comment lines are stripped first — several files legitimately document
// the core `action` behaviour in prose.

$stripCommentLines = static function (string $src): string {
    $out = [];
    foreach (preg_split('/\r?\n/', $src) ?: [] as $line) {
        $trimmed = ltrim($line);
        if (strpos($trimmed, '//') === 0 || strpos($trimmed, '*') === 0 || strpos($trimmed, '/*') === 0) {
            continue;
        }
        $out[] = $line;
    }
    return implode("\n", $out);
};

foreach ($endpointFiles as $file) {
    $rel = substr((string) $file, strlen((string) $repoRoot) + 1);
    $rel = str_replace('\\', '/', $rel);
    $src = $stripCommentLines((string) file_get_contents((string) $file));
    $assert(
        preg_match('/\$_(GET|POST|REQUEST)\[[\'"]action[\'"]\]/', $src) !== 1,
        "{$rel} does not read a bare action parameter"
    );
}

if ($errors !== []) {
    fwrite(STDERR, 'FAIL: ' . count($errors) . " assertion(s) failed\n");
    exit(1);
}
fwrite(STDOUT, "OK: {$passed} assertion(s)\n");
exit(0);
