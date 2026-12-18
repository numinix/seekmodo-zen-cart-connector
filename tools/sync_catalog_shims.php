<?php
/**
 * Retire legacy Seekmodo catalog-root HTTP shims.
 *
 * v1.3.115 encapsulates every runtime endpoint inside zc_plugins and routes
 * it through Zen Cart's index.php init system. This script intentionally does
 * NOT copy replacement files into the catalog root. It exists so older deploy
 * pipelines that already call tools/sync_catalog_shims.php converge the store
 * to the encapsulated state instead of recreating rejected root shims.
 *
 * Files are removed only when their contents carry an unmistakable Seekmodo
 * marker. Unknown or merchant-replaced files are left untouched.
 *
 *   cd /path/to/catalog
 *   php tools/sync_catalog_shims.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die("CLI only\n");
}

$catalogRoot = realpath(__DIR__ . '/..');
if ($catalogRoot === false || !is_dir($catalogRoot . '/zc_plugins')) {
    fwrite(STDERR, "FATAL: catalog root missing or does not contain zc_plugins\n");
    exit(2);
}
$catalogRoot = str_replace('\\', '/', $catalogRoot);

$removed = 0;
$kept = 0;

/**
 * @param list<string> $markers
 */
function remove_owned_legacy_file(string $path, array $markers): int
{
    if ($path === '' || is_link($path) || !is_file($path)) {
        return 0;
    }
    $contents = @file_get_contents($path);
    if (!is_string($contents)) {
        fwrite(STDOUT, "kept unreadable {$path}\n");
        return 1;
    }
    foreach ($markers as $marker) {
        if ($marker !== '' && stripos($contents, $marker) !== false) {
            if (@unlink($path)) {
                fwrite(STDOUT, "removed legacy {$path}\n");
                return 0;
            }
            fwrite(STDERR, "ERROR: could not remove {$path}\n");
            return 2;
        }
    }
    fwrite(STDOUT, "kept unmarked/merchant file {$path}\n");
    return 1;
}

function remove_empty_directory(string $path): void
{
    if ($path !== '' && is_dir($path) && !is_link($path)) {
        @rmdir($path);
    }
}

$rootFiles = [
    'numinix_seekmodo_pair_callback.php',
    'numinix_seekmodo_suggest.php',
    'numinix_seekmodo_push_catalog.php',
    'numinix_seekmodo_push_restock.php',
    'numinix_seekmodo_click.php',
    'numinix_seekmodo_recommend.php',
    'numinix_seekmodo_index_delta.php',
    'numinix_seekmodo_forget_me.php',
    'numinix_seekmodo_reconcile_cron.php',
    'numinix_seekmodo_index_trigger.php',
];

$errors = 0;
foreach ($rootFiles as $file) {
    $result = remove_owned_legacy_file($catalogRoot . '/' . $file, ['numinix_seekmodo', 'Seekmodo']);
    if ($result === 2) {
        $errors++;
    } elseif ($result === 1) {
        $kept++;
    } else {
        $removed++;
    }
}

foreach (['suggest.php', 'suggest', '.htaccess'] as $file) {
    $result = remove_owned_legacy_file($catalogRoot . '/v1/' . $file, ['Seekmodo', 'numinix_seekmodo']);
    if ($result === 2) {
        $errors++;
    } elseif ($result === 1) {
        $kept++;
    } else {
        $removed++;
    }
}
remove_empty_directory($catalogRoot . '/v1');

foreach (['mcp.json', '.htaccess'] as $file) {
    $result = remove_owned_legacy_file(
        $catalogRoot . '/.well-known/' . $file,
        ['numinix-seekmodo-zen-cart-connector', 'Seekmodo product search', 'Auto-written by Numinix Seekmodo connector']
    );
    if ($result === 2) {
        $errors++;
    } elseif ($result === 1) {
        $kept++;
    } else {
        $removed++;
    }
}
remove_empty_directory($catalogRoot . '/.well-known');

fwrite(STDOUT, "encapsulated shim cleanup complete: {$removed} legacy file(s) absent/removed, {$kept} unmarked file(s) kept\n");
exit($errors === 0 ? 0 : 2);
