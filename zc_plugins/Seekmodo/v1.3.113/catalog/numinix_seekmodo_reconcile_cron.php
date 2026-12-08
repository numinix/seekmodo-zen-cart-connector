<?php
/**
 * CLI entry to reconcile Seekmodo managed cron blocks.
 */
declare(strict_types=1);

// v1.3.113 — run from the catalog-root copy, hand off to the newest
// installed zc_plugins/Seekmodo/v* copy (see numinix_seekmodo_push_catalog.php).
if (basename(dirname(__DIR__, 2)) !== 'Seekmodo') {
    $___smCopies = glob(__DIR__ . '/zc_plugins/Seekmodo/v*/catalog/' . basename(__FILE__)) ?: [];
    usort($___smCopies, 'strnatcmp');
    $___smNewest = end($___smCopies);
    if (!is_string($___smNewest) || !is_file($___smNewest)) {
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, 'ERROR: no zc_plugins/Seekmodo/v*/catalog/' . basename(__FILE__) . ' under ' . __DIR__ . "\n");
        }
        exit(2);
    }
    // Run it as its own process. PHP declared this file's functions when it
    // compiled it, so requiring a second copy would fatal on redeclare.
    if (PHP_SAPI !== 'cli' || !function_exists('proc_open')) {
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, "ERROR: proc_open is disabled; run $___smNewest directly\n");
        }
        exit(2);
    }
    $___smProc = proc_open(
        array_merge([PHP_BINARY, $___smNewest], array_slice((array) ($_SERVER['argv'] ?? []), 1)),
        [STDIN, STDOUT, STDERR],
        $___smPipes
    );
    exit(is_resource($___smProc) ? proc_close($___smProc) : 2);
}

$___smLogLib = __DIR__ . '/includes/functions/numinix_seekmodo_log_lib.php';
if (is_file($___smLogLib)) {
    require_once $___smLogLib;
}
if (function_exists('numinix_seekmodo_require_cli')) {
    numinix_seekmodo_require_cli('numinix_seekmodo_reconcile_cron.php');
}

$catalogRoot = realpath(__DIR__ . '/../../../../');
if ($catalogRoot === false || !is_dir($catalogRoot . '/includes')) {
    if (function_exists("numinix_seekmodo_stderr")) { numinix_seekmodo_stderr("ERROR: cannot resolve catalog docroot\n"); }
    exit(2);
}
chdir($catalogRoot);
require './includes/configure.php';
ini_set('include_path', DIR_FS_CATALOG . PATH_SEPARATOR . ini_get('include_path'));
chdir(DIR_FS_CATALOG);
require_once 'includes/application_top.php';

// v1.3.24 — ensure zc_plugins catalog init when auto_loaders did not merge.
$ensureHelpers = [
    __DIR__ . '/includes/functions/numinix_seekmodo_ensure_plugin_init.php',
];
if (defined('DIR_FS_CATALOG') && is_string(DIR_FS_CATALOG) && DIR_FS_CATALOG !== '') {
    $ensureHelpers = array_merge(
        $ensureHelpers,
        glob(rtrim(str_replace('\\', '/', DIR_FS_CATALOG), '/') . '/zc_plugins/Seekmodo/v*/catalog/includes/functions/numinix_seekmodo_ensure_plugin_init.php') ?: []
    );
}
$ensureHelpers = array_values(array_unique(array_filter($ensureHelpers, 'is_file')));
usort($ensureHelpers, 'strnatcmp');
$ensureHelpers = array_reverse($ensureHelpers);
if ($ensureHelpers !== []) {
    require_once $ensureHelpers[0];
}
if (function_exists('numinix_seekmodo_ensure_plugin_init')) {
    numinix_seekmodo_ensure_plugin_init();
}

if (!class_exists(\Numinix\Seekmodo\CronReconciler::class)) {
    if (function_exists("numinix_seekmodo_stderr")) { numinix_seekmodo_stderr("CronReconciler not loaded\n"); }
    exit(3);
}

$result = (new \Numinix\Seekmodo\CronReconciler())->reconcile();
if (!empty($result['path'])) {
    fwrite(STDOUT, 'reconciled: ' . $result['path'] . "\n");
}
if (!empty($result['notice'])) {
    if (function_exists('numinix_seekmodo_stderr')) { numinix_seekmodo_stderr($result['notice'] . "\n"); }
}
exit(!empty($result['ok']) ? 0 : 1);
