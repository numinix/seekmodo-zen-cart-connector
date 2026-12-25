<?php
/**
 * Register Zen Cart's class autoloader for the command-line tools.
 *
 * Zen Cart's class.base.php and query_factory.php use namespaced core classes,
 * so they stop with a fatal error unless the autoloader is registered first.
 * This repeats what core's application_top.php does. Require it after the
 * store's includes/configure.php.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
        header('Content-Type: text/plain; charset=UTF-8');
    }
    echo "FATAL: this script must run from CLI\n";
    exit(2);
}

require_once DIR_FS_CATALOG . 'includes/defined_paths.php';
require_once DIR_FS_CATALOG . 'includes/classes/vendors/AuraAutoload/src/Loader.php';
$psr4Autoloader = new \Aura\Autoload\Loader();
$psr4Autoloader->register();
require_once DIR_FS_CATALOG . 'includes/psr4Autoload.php';
