<?php
/**
 * Regression: encapsulated endpoint dispatch must happen after the core
 * catalog bootstrap needed by price/template helpers.
 *
 * Codex/PR review found that dispatching at breakpoint 95 exited before
 * init_languages.php and init_templates.php (breakpoint 110). The suggest
 * price-hydration route calls zen_get_products_display_price(), which reads
 * those language/template constants for free/call-for-price products and
 * could therefore 500. Breakpoint 179 keeps endpoint requests out of page
 * rendering while giving them the same dependencies the legacy root files
 * had after requiring application_top.php.
 *
 *     php tests/test_encapsulated_endpoint_bootstrap_order.php
 */
declare(strict_types=1);

$repoRoot = dirname(__DIR__);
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
if (!is_string($best)) {
    fwrite(STDERR, "FAIL: no zc_plugins/Seekmodo/v1.3.* tree\n");
    exit(1);
}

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

$ver = basename($best);
echo "Using {$ver}\n";

$autoloader = $best . '/catalog/includes/auto_loaders/config.numinix_seekmodo.php';
$autoloadSrc = is_file($autoloader) ? (string) file_get_contents($autoloader) : '';
$assert($autoloadSrc !== '', 'connector autoloader config present');
$assert(
    preg_match('/\$autoLoadConfig\[179\]\[\]\s*=\s*\[\s*\'autoType\'\s*=>\s*\'init_script\',\s*\'loadFile\'\s*=>\s*\'init_numinix_seekmodo_endpoints\.php\'/s', $autoloadSrc) === 1,
    'endpoint dispatcher registered at post-bootstrap breakpoint 179'
);
$assert(
    preg_match('/\$autoLoadConfig\[95\]\[\]\s*=\s*\[\s*\'autoType\'\s*=>\s*\'init_script\',\s*\'loadFile\'\s*=>\s*\'init_numinix_seekmodo_endpoint_presanitize\.php\'/s', $autoloadSrc) === 1,
    'click beacon capture registered before core sanitize at breakpoint 95'
);

$assert(
    preg_match('/\$autoLoadConfig\[95\]\[\]\s*=\s*\[\s*\'autoType\'\s*=>\s*\'init_script\',\s*\'loadFile\'\s*=>\s*\'init_numinix_seekmodo_endpoints\.php\'/s', $autoloadSrc) !== 1,
    'endpoint dispatcher no longer exits at pre-language breakpoint 95'
);

$presanitize = $best . '/catalog/includes/init_includes/init_numinix_seekmodo_endpoint_presanitize.php';
$presanitizeSrc = is_file($presanitize) ? (string) file_get_contents($presanitize) : '';
$assert($presanitizeSrc !== '', 'endpoint pre-sanitize capture present');
$assert(
    strpos($presanitizeSrc, "unset(\$_GET['products_id'], \$_POST['products_id'], \$_REQUEST['products_id']);") !== false
        && preg_match('/\bexit\s*(;|\()/', $presanitizeSrc) !== 1
        && strpos($presanitizeSrc, 'numinix_seekmodo_endpoint_json') === false,
    'pre-sanitize capture removes click products_id without dispatching or exiting'
);

$dispatcher = $best . '/catalog/includes/init_includes/init_numinix_seekmodo_endpoints.php';
$dispatcherSrc = is_file($dispatcher) ? (string) file_get_contents($dispatcher) : '';
$assert($dispatcherSrc !== '', 'endpoint dispatcher present');
$assert(
    strpos($dispatcherSrc, 'init_sanitize.php') !== false
        && strpos($dispatcherSrc, 'language/template initialization') !== false
        && strpos($dispatcherSrc, 'init_header.php') !== false,
    'dispatcher contract documents sanitize + language/template + pre-header ordering'
);
$assert(
    strpos($dispatcherSrc, "'suggest'") !== false && strpos($dispatcherSrc, "'recommend'") !== false,
    'dispatcher still routes price-dependent suggest/recommend endpoints'
);

$suggest = $best . '/catalog/numinix_seekmodo_suggest.php';
$suggestSrc = is_file($suggest) ? (string) file_get_contents($suggest) : '';
$assert(
    strpos($suggestSrc, "seekmodo_action'] ?? '') === 'prices'") !== false
        && strpos($suggestSrc, 'numinix_seekmodo_suggest_product_prices') !== false,
    'suggest prices hydration route is present'
);

$typeahead = $best . '/catalog/includes/functions/numinix_seekmodo_typeahead_lib.php';
$typeaheadSrc = is_file($typeahead) ? (string) file_get_contents($typeahead) : '';
$assert(
    strpos($typeaheadSrc, 'zen_get_products_display_price') !== false,
    'price hydration uses zen_get_products_display_price and needs late bootstrap'
);

$installDoc = $repoRoot . '/docs/INSTALL.md';
$installSrc = is_file($installDoc) ? (string) file_get_contents($installDoc) : '';
$assert(
    strpos($installSrc, 'init breakpoint 179') !== false
        && strpos($installSrc, 'breakpoint 95') !== false,
    'install documentation matches pre-sanitize + late endpoint breakpoints'
);

if ($errors !== []) {
    fwrite(STDERR, 'FAIL: ' . count($errors) . " assertion(s) against {$ver}\n");
    exit(1);
}
fwrite(STDOUT, "OK: {$passed} assertion(s) against {$ver}\n");
exit(0);
