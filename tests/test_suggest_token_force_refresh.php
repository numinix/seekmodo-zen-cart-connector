<?php
/**
 * Regression: after a 401 the suggest bundle must fetch a new browser
 * token instead of re-sending the cached one. Without this, gateway-direct
 * stores stay on 401s once the inline or refreshed token expires.
 *
 * The shipped bundle is minified, so inspect the canonical TypeScript
 * sources embedded in its source map instead of matching fragile mangled
 * variable names.
 *
 *     php tests/test_suggest_token_force_refresh.php
 */
declare(strict_types=1);

$base = dirname(__DIR__) . '/zc_plugins/Seekmodo';
$best = null;
$bestKey = [-1, -1, -1];
foreach (glob($base . '/v1.3.*', GLOB_ONLYDIR) ?: [] as $dir) {
    if (!preg_match('/^v(\d+)\.(\d+)\.(\d+)$/', basename($dir), $m)) {
        continue;
    }
    $key = [(int) $m[1], (int) $m[2], (int) $m[3]];
    if ($key > $bestKey) {
        $bestKey = $key;
        $best = $dir;
    }
}
if ($best === null) {
    fwrite(STDERR, "No zc_plugins/Seekmodo/v1.3.* directory found\n");
    exit(1);
}

$assetDir = $best . '/catalog/includes/templates/template_default/jscript';
$bundle = $assetDir . '/seekmodo_suggest.bundle.js';
$mapFile = $assetDir . '/suggest.global.js.map';
$js = is_file($bundle) ? (string) file_get_contents($bundle) : '';
$map = is_file($mapFile) ? json_decode((string) file_get_contents($mapFile), true) : null;

$sourceBySuffix = static function (string $suffix) use ($map): string {
    if (!is_array($map)) {
        return '';
    }
    $sources = $map['sources'] ?? [];
    $contents = $map['sourcesContent'] ?? [];
    foreach ($sources as $i => $source) {
        $source = (string) $source;
        if (substr($source, -strlen($suffix)) === $suffix) {
            return (string) ($contents[$i] ?? '');
        }
    }
    return '';
};

$sdkClient = $sourceBySuffix('sdk/src/client.ts');
$pageClient = $sourceBySuffix('src/shared/client.ts');

$checks = [
    'bundle exists' => $js !== '',
    'source map exists with complete embedded sources'
        => is_array($map)
        && isset($map['sources'], $map['sourcesContent'])
        && count($map['sources']) === count($map['sourcesContent'])
        && count($map['sources']) > 0,
    'SDK client source is embedded in source map' => $sdkClient !== '',
    'page client source is embedded in source map' => $pageClient !== '',
    'SDK passes forceRefresh to getToken on retry'
        => strpos($sdkClient, 'this.config.getToken({ forceRefresh })') !== false,
    'no getToken() call without the retry flag'
        => strpos($sdkClient, 'this.config.getToken()') === false,
    'page token cache is dropped on forced refresh'
        => strpos($pageClient, 'context?.forceRefresh && refreshUrl') !== false
        && strpos($pageClient, 'cachedToken = null;') !== false,
];

$failed = 0;
foreach ($checks as $label => $ok) {
    echo ($ok ? '  PASS ' : '  FAIL ') . $label . "\n";
    if (!$ok) {
        $failed++;
    }
}
echo 'test_suggest_token_force_refresh (' . basename($best) . "): {$failed} failure(s).\n";
exit($failed === 0 ? 0 : 1);
