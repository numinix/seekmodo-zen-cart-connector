<?php
declare(strict_types=1);

/**
 * Static regressions for the v1.3.117 Zen Cart Plugins Library rejection.
 *
 * These checks intentionally pin the exact rejection modes so a future copy-
 * forward version cut cannot silently reintroduce them.
 */

$errors = 0;
$passed = 0;
function rejectionCheck(bool $ok, string $label): void
{
    global $errors, $passed;
    if ($ok) {
        $passed++;
        echo "PASS: {$label}\n";
        return;
    }
    $errors++;
    echo "FAIL: {$label}\n";
}

$connectorRoot = 'zc_plugins/Seekmodo/v1.6.0';
$chatbotRoot = 'zc_plugins/SeekmodoAiChatbot/v1.1.15';

// 1. Zen Cart 2.2.3 types queryFactoryResult::$resource as mysqli_result|bool.
$logLibPath = $connectorRoot . '/catalog/includes/functions/numinix_seekmodo_log_lib.php';
$logLib = (string) file_get_contents($logLibPath);
rejectionCheck(strpos($logLib, '$result->resource = null') === false, 'query result release never assigns null to the typed mysqli resource');
rejectionCheck(strpos($logLib, 'function numinix_seekmodo_release_query_result') !== false, 'query result release helper is present');

// 2. The click beacon is template output and may only be emitted at footer time.
$observerPath = $connectorRoot . '/catalog/includes/classes/observers/NuminixSeekmodoObserver.php';
$observer = (string) file_get_contents($observerPath);
$beaconCalls = substr_count($observer, '$this->emitSerpClickBeacon();');
$footerPos = strpos($observer, "case 'NOTIFY_FOOTER_END':");
$beaconPos = strpos($observer, '$this->emitSerpClickBeacon();');
rejectionCheck($beaconCalls === 1, 'click beacon has exactly one observer emission site');
rejectionCheck($footerPos !== false && $beaconPos !== false && $beaconPos > $footerPos, 'click beacon emission is inside the footer notifier path');
rejectionCheck(strpos($observer, 'NOTIFY_HEADER_END_INDEX') === false, 'index header hook no longer emits the click beacon');
rejectionCheck(strpos($observer, 'printing script output') !== false, 'advanced-search header path documents why it must not print the beacon');

// 3. Hostile array input must never be cast to a string/int directly from request superglobals.
$scanFiles = [];
foreach ([$connectorRoot, $chatbotRoot] as $root) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->isFile() && substr($file->getFilename(), -4) === '.php') {
            $scanFiles[] = str_replace(chr(92), '/', $file->getPathname());
        }
    }
}
$badCasts = [];
foreach ($scanFiles as $file) {
    $src = (string) file_get_contents($file);
    foreach ([
        '/\(\s*string\s*\)\s*\(?\s*\$_(?:GET|POST|REQUEST|COOKIE)\s*\[/',
        '/\(\s*(?:int|float|bool)\s*\)\s*\(?\s*\$_(?:GET|POST|REQUEST|COOKIE)\s*\[/',
    ] as $pattern) {
        if (preg_match($pattern, $src) === 1) {
            $badCasts[] = $file;
            break;
        }
    }
}
rejectionCheck($badCasts === [], 'no shipping PHP file directly casts request superglobals' . ($badCasts ? ': ' . implode(', ', $badCasts) : ''));

require_once $logLibPath;
rejectionCheck(numinix_seekmodo_input_scalar(['probe' => ['array']], 'probe', 'fallback') === 'fallback', 'connector scalar helper treats array input as fallback');
rejectionCheck(numinix_seekmodo_input_int(['probe' => ['array']], 'probe', 7) === 7, 'connector integer helper treats array input as fallback');
require_once $chatbotRoot . '/admin/includes/seekmodo_ai_chatbot_library.php';
rejectionCheck(seekmodo_ai_chatbot_input_scalar(['probe' => ['array']], 'probe', 'fallback') === 'fallback', 'chatbot scalar helper treats array input as fallback');
rejectionCheck(seekmodo_ai_chatbot_input_int(['probe' => ['array']], 'probe', 7) === 7, 'chatbot integer helper treats array input as fallback');
// Zen Cart's admin sanitizer encodes unknown fields exactly like this before the page runs.
$typed = 'p<a>&"s\'s &amp; more';
define('DO_STRICT_SANITIZATION', true);
$_POST = ['typed' => htmlspecialchars($typed, ENT_COMPAT, 'utf-8', true), 'list' => ['x']];
rejectionCheck(seekmodo_ai_chatbot_posted_text('typed') === $typed, 'posted text is read as the admin typed it');
rejectionCheck(seekmodo_ai_chatbot_posted_text('list', 'fallback') === 'fallback', 'posted text treats array input as fallback');
$_POST = [];

// Visitor-driven promotion counters are runtime cache state, not log writes.
$promotionTestRoot = sys_get_temp_dir() . '/sm237-promotion-' . bin2hex(random_bytes(4));
if (!mkdir($promotionTestRoot, 0775, true) && !is_dir($promotionTestRoot)) {
    rejectionCheck(false, 'promotion fallback test root can be created');
} else {
    define('DIR_FS_CATALOG', $promotionTestRoot);
    require_once $connectorRoot . '/catalog/includes/library/Numinix/Seekmodo/PromotionStore.php';
    $promotionStore = new \Numinix\Seekmodo\PromotionStore(false);
    $promotionStore->recordObservation(true);
    $promotionStore->recordObservation(false);
    $promotionCounters = $promotionStore->counters();
    $promotionCacheObservedMatches = glob($promotionTestRoot . '/cache/numinix_seekmodo/.numinix_seekmodo_promotion_observed_*') ?: [];
    $promotionLogObserved = $promotionTestRoot . '/logs/.numinix_seekmodo_promotion_observed';
    rejectionCheck(count($promotionCacheObservedMatches) === 1, 'APCu-less promotion counters are written under connector cache with an installation-scoped filename');
    rejectionCheck(!file_exists($promotionLogObserved), 'APCu-less promotion counters never write into Zen Cart logs');
    rejectionCheck(strpos((string) file_get_contents($connectorRoot . '/catalog/includes/library/Numinix/Seekmodo/PromotionStore.php'), 'sys_get_temp_dir') === false, 'APCu-less promotion counters do not use shared system temp state');
    rejectionCheck(($promotionCounters['observed'] ?? 0) === 2 && ($promotionCounters['errors'] ?? 0) === 1, 'APCu-less promotion counters still record observations and failures');
    foreach (glob($promotionTestRoot . '/cache/numinix_seekmodo/.numinix_seekmodo_promotion_*') ?: [] as $runtimeFile) {
        if (is_file($runtimeFile)) {
            unlink($runtimeFile);
        }
    }
    @rmdir($promotionTestRoot . '/cache/numinix_seekmodo');
    @rmdir($promotionTestRoot . '/cache');
    @rmdir($promotionTestRoot);
}

$presanitize = (string) file_get_contents($connectorRoot . '/catalog/includes/init_includes/init_numinix_seekmodo_endpoint_presanitize.php');
rejectionCheck(strpos($presanitize, 'is_scalar($___seekmodoEndpointRaw)') !== false, 'endpoint presanitize rejects array endpoint names before casting');
$endpointInit = (string) file_get_contents($connectorRoot . '/catalog/includes/init_includes/init_numinix_seekmodo_endpoints.php');
rejectionCheck(strpos($endpointInit, 'is_scalar($___seekmodoEndpointRaw)') !== false, 'endpoint dispatcher rejects array endpoint names before casting');

$pairCallback = (string) file_get_contents($connectorRoot . '/catalog/numinix_seekmodo_pair_callback.php');
rejectionCheck(strpos($pairCallback, "error_log('[seekmodo-pair-callback] ' .") === false, 'unauthenticated pairing verification failures are not written to the store log');
$pairing = (string) file_get_contents($connectorRoot . '/catalog/includes/library/Numinix/Seekmodo/Pairing.php');
rejectionCheck(strpos($pairing, 'body token must be a string') !== false, 'pairing JSON token is type-checked before use');
$ticketsProxy = (string) file_get_contents($chatbotRoot . '/admin/seekmodo_ai_chatbot_tickets.php');
rejectionCheck(strpos($ticketsProxy, "seekmodo_ai_chatbot_input_scalar(\$payload, 'action', '')") !== false, 'tickets admin proxy treats decoded JSON action as scalar-only');

// 4. Mode off must mean stock Zen Cart search unless Enhanced Native is an explicit opt-in.
$adminApi = (string) file_get_contents($connectorRoot . '/catalog/includes/library/Numinix/Seekmodo/AdminApi.php');
rejectionCheck(strpos($adminApi, "'enhanced_native'   => false") !== false, 'Enhanced Native admin default is off');
$enhancedNative = (string) file_get_contents($connectorRoot . '/catalog/includes/functions/numinix_seekmodo_enhanced_native_lib.php');
$enabledPos = strpos($enhancedNative, 'function numinix_seekmodo_enhanced_native_enabled');
$enabledBody = $enabledPos === false ? '' : substr($enhancedNative, $enabledPos, 900);
rejectionCheck(strpos($enabledBody, 'return false;') !== false, 'Enhanced Native fallback default is off');
rejectionCheck(strpos($enabledBody, 'return true;') === false, 'Enhanced Native never defaults on');
$installer = (string) file_get_contents($connectorRoot . '/Installer/ScriptedInstaller.php');
rejectionCheck(strpos($installer, 'resetEnhancedNativeUpgradeDefault($effectiveOldVersion)') !== false, 'upgrade migration resets the old implicit Enhanced Native default');
rejectionCheck(strpos($installer, 'currentPluginControlVersion()') !== false, 'upgrade migration can determine the pre-upgrade version when core does not pass it');

// 5. Merchant-facing install instructions must match Zen Cart 2.x Plugin Manager.
$readme = (string) file_get_contents('README.md');
$yaml = (string) file_get_contents('connector-docs/zen-cart.yaml');
$install = (string) file_get_contents('docs/INSTALL.md');
$upgrade = (string) file_get_contents('docs/UPGRADE.md');
$platform = (string) file_get_contents('docs/PLATFORM_NOTES.md');
$troubleshooting = (string) file_get_contents('docs/TROUBLESHOOTING.md');
$docsText = $readme . "\n" . $yaml . "\n" . $install . "\n" . $upgrade . "\n" . $platform . "\n" . $troubleshooting;
rejectionCheck(strpos($docsText, 'Tools → Plugin Manager → Upload New Plugin') === false, 'docs no longer contain the impossible Tools/upload install path');
rejectionCheck(strpos($docsText, 'choose <strong>Upload New Plugin</strong>') === false, 'packaged docs no longer tell merchants to choose an upload button');
rejectionCheck(strpos($docsText, 'click **Upload New Plugin**') === false, 'markdown docs no longer tell merchants to click an upload button');
rejectionCheck(strpos($readme, 'Modules → Plugin Manager') !== false, 'README uses the correct Modules → Plugin Manager menu');
rejectionCheck(strpos($yaml, '<strong>Modules → Plugin Manager</strong>') !== false, 'packaged README source uses the correct Modules → Plugin Manager menu');
rejectionCheck(strpos($readme, 'zen-cart.com/threads/207211') !== false, 'README links the chosen Zen Cart support thread');
rejectionCheck(strpos($readme, 'Development and verification') === false, 'store-owner README omits internal development instructions');
rejectionCheck(strpos($yaml, 'stock native results remain unless Enhanced native') !== false, 'packaged docs caveat shadow-mode native results for explicit Enhanced Native');
rejectionCheck(strpos($install, 'unless Enhanced native has been explicitly enabled') !== false, 'install guide caveats shadow-mode native results for explicit Enhanced Native');
$troubleshootingNormalized = (string) preg_replace('/\s+/', ' ', $troubleshooting);
rejectionCheck(
    strpos($troubleshootingNormalized, 'mode (from <https://admin.seekmodo.com> after pairing)') === false
        && strpos($troubleshootingNormalized, 'switch Mode to **Active** in <https://admin.seekmodo.com>') === false,
    'troubleshooting does not send merchants to cloud admin to change local mode'
);
rejectionCheck(strpos($troubleshootingNormalized, 'merchant-local Mode to **Active** in Zen Cart') !== false, 'troubleshooting points mode changes at merchant-local Zen Cart configuration');

// 6. Advisory regressions: redirect URL construction, updater residue, CSRF, and chat exception leakage.
$categoryRedirect = (string) file_get_contents($connectorRoot . '/catalog/includes/functions/numinix_seekmodo_category_redirect_lib.php');
rejectionCheck(strpos($categoryRedirect, 'numinix_seekmodo_href_link_raw') !== false, 'category redirects use raw hrefs rather than double-encoded HTML entities');
rejectionCheck(strpos($observer, "isset(\$parts['port'])") !== false, 'category redirect URL rebuild preserves nonstandard ports');

$adminJs = (string) file_get_contents($connectorRoot . '/admin/includes/seekmodo/admin.js');
rejectionCheck(strpos($adminJs, 'apply_update') === false && strpos($adminJs, 'updateAvailable') === false, 'removed in-plugin updater screen does not remain in admin.js');
$connect = (string) file_get_contents($connectorRoot . '/admin/numinix_seekmodo_connect.php');
rejectionCheck(strpos($connect, 'latestVersion') === false && strpos($connect, 'updateAvailable') === false, 'connect page no longer publishes dead updater boot data');
rejectionCheck(strpos($connect, "empty(\$_SESSION['securityToken'])") === false, 'connect CSRF check has no empty-session-token bypass');

$chatEndpoint = (string) file_get_contents($chatbotRoot . '/catalog/seekmodo_ai_chat.php');
rejectionCheck(strpos($chatEndpoint, "'context' =>") === false, 'chat endpoint no longer exposes exception context');
rejectionCheck(strpos($chatEndpoint, "'message' => \$e->getMessage()") === false, 'chat endpoint no longer exposes exception text as message');
rejectionCheck(strpos($chatEndpoint, "'error' => \$e->getMessage()") === false, 'chat endpoint no longer exposes exception text as error');
rejectionCheck(strpos($chatEndpoint, "'error_code' => 'internal_error'") !== false, 'chat endpoint uses stable public internal error code');

// 6b. v1.5.7 rejection: background endpoint traffic must keep a live session
// alive without rewriting it, and a second session_open in one request must
// not re-send the browser-supplied pre-login cookie.
$endpointSessionLib = (string) file_get_contents($connectorRoot . '/catalog/includes/functions/numinix_seekmodo_endpoint_lib.php');
$cookieGuard = "session_id() !== '' && session_id() === (\$_COOKIE[session_name()] ?? '')";
$connectorCookiePos = strpos($endpointSessionLib, $cookieGuard);
$connectorLimiterPos = strpos($endpointSessionLib, "session_cache_limiter('');");
rejectionCheck($connectorCookiePos !== false && $connectorLimiterPos !== false && $connectorCookiePos < $connectorLimiterPos, 'connector endpoint session suppresses a repeated browser-supplied session cookie before reopening');

$chatbotEndpointInit = (string) file_get_contents($chatbotRoot . '/catalog/includes/init_includes/init_seekmodo_ai_chatbot_endpoints.php');
rejectionCheck(strpos($chatbotEndpointInit, "UPDATE ' . TABLE_SESSIONS . ' SET expiry") !== false, 'chatbot endpoint extends the still-valid stored session expiry');
rejectionCheck(strpos($chatbotEndpointInit, 'AND expiry > ') !== false, 'chatbot session keepalive never extends or recreates an expired row');

$chatAgent = (string) file_get_contents($chatbotRoot . '/catalog/includes/library/SeekmodoAiChatbot/ChatAgent.php');
$chatCookiePos = strpos($chatAgent, $cookieGuard);
$chatLimiterPos = strpos($chatAgent, "session_cache_limiter('');");
rejectionCheck($chatCookiePos !== false && $chatLimiterPos !== false && $chatCookiePos < $chatLimiterPos, 'chatbot session reopen suppresses a repeated browser-supplied session cookie before reopening');
rejectionCheck(strpos($chatAgent, "'language', 'languages_id', 'languages_code', 'currency'") !== false, 'chatbot session reopen preserves only request language/currency context when the stored row has none');
rejectionCheck(strpos($chatAgent, 'restoreMissingSessionContext();') !== false && strpos($chatAgent, 'new \language()') !== false, 'chatbot session reopen restores missing fresh-session language context');
rejectionCheck(strpos($chatAgent, "defined('DEFAULT_CURRENCY')") !== false, 'chatbot session reopen restores missing default currency context');
$bootstrapKeys = '';
if (preg_match('/\$bootstrapKeys = \[(.*?)\];/s', $chatAgent, $bootstrapMatch) === 1) {
    $bootstrapKeys = (string) $bootstrapMatch[1];
}
rejectionCheck($bootstrapKeys !== '' && strpos($bootstrapKeys, "'cart'") === false && strpos($bootstrapKeys, "'customer_id'") === false, 'chatbot bootstrap preservation does not carry shopper-owned cart or login state');

// 7. v1.3.118 static-review regressions: Zen Cart 2.2 disp_order, relevance
// marker scope, menu-label translation order, and unambiguous version claims.
$searchLib = (string) file_get_contents($connectorRoot . '/catalog/includes/functions/numinix_seekmodo_search_lib.php');
rejectionCheck(strpos($searchLib, 'function _numinix_seekmodo_query_disp_order_value') !== false, 'search library reads the shopper disp_order choice');
rejectionCheck(strpos($searchLib, 'function _numinix_seekmodo_zc_disp_order_default') !== false, 'search library mirrors the Zen Cart display-order default');
rejectionCheck(strpos($searchLib, 'function _numinix_seekmodo_display_order_listing_sql') !== false, 'search library builds ordering for an intentional disp_order');
rejectionCheck(strpos($searchLib, '_numinix_seekmodo_display_order_listing_sql()') !== false, 'gateway listing ordering consults disp_order before relevance');
rejectionCheck(strpos($enhancedNative, '_numinix_seekmodo_display_order_listing_sql()') !== false, 'Enhanced Native ordering consults disp_order before popularity');
rejectionCheck(strpos($observer, '_numinix_seekmodo_capture_native_listing_order') !== false, 'observer captures the core ORDER BY before replacing results');
rejectionCheck(strpos($observer, "empty(\$GLOBALS['numinix_seekmodo_serp_results_rewritten'])") !== false, 'relevance UI is gated to connector-supplied result sets');
rejectionCheck(substr_count($observer, '_numinix_seekmodo_mark_serp_relevance_sort()') === 4, 'relevance marker has only the four connector-result call sites');

$adminPages = (string) file_get_contents($connectorRoot . '/admin/includes/functions/extra_functions/numinix_seekmodo_admin_pages.php');
rejectionCheck(strpos($adminPages, "define('BOX_TOOLS_NUMINIX_SEEKMODO_CONNECT'") === false, 'menu registration does not predefine the English menu label');
rejectionCheck(strpos($adminPages, 'Deliberately do not define BOX_TOOLS_NUMINIX_SEEKMODO_CONNECT') !== false, 'menu translation ordering is documented at the registration site');
rejectionCheck(strpos($docsText, '2.1.0 through 2.2.3') === false, 'docs do not imply unsupported Zen Cart 2.2.0 with a range');
rejectionCheck(strpos($readme, '2.1.0, 2.1.1, 2.2.1, 2.2.2, and 2.2.3') !== false, 'README enumerates the supported Zen Cart versions');

$buildRelease = (string) file_get_contents('tools/build_release.py');
rejectionCheck(strpos($buildRelease, 'validate_release_zip(') !== false, 'release builder validates the final package contract');
rejectionCheck(strpos($buildRelease, 'zc_plugins/SeekmodoAiChatbot/') !== false, 'release builder requires the bundled chatbot tree');
rejectionCheck(strpos($buildRelease, 'validate_release_package_manifest()') !== false, 'release builder validates the machine-readable bundle declaration');
$bundleDeclaration = json_decode((string) file_get_contents('release-package.json'), true);
rejectionCheck(is_array($bundleDeclaration), 'release-package.json is valid JSON');
$bundle = is_array($bundleDeclaration) && isset($bundleDeclaration['zenCartBundle']) && is_array($bundleDeclaration['zenCartBundle'])
    ? $bundleDeclaration['zenCartBundle']
    : [];
rejectionCheck(($bundleDeclaration['schema'] ?? null) === 1, 'release-package.json uses schema 1');
rejectionCheck(($bundle['primaryPlugin'] ?? '') === 'Seekmodo', 'release-package.json names Seekmodo as the primary plugin');
rejectionCheck(($bundle['plugins'] ?? null) === ['Seekmodo', 'SeekmodoAiChatbot'], 'release-package.json declares the exact connector plus chatbot bundle');

// 8. The package belongs to every store: no single store's branding, and commands name this version.
$foreignBranding = [];
$staleCommands = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($chatbotRoot, FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getFilename() === 'CHANGELOG.md') {
        continue;
    }
    $src = (string) file_get_contents($file->getPathname());
    // The installer knows the old templates it removes by this line of theirs.
    $own = str_replace('Keep it Personal</strong> &mdash; personalised &amp; engraved gifts, made in the UK', '', $src);
    if (preg_match('~Keep (?:it )?Personal|genesis/images~i', $own) === 1) {
        $foreignBranding[] = $file->getFilename();
    }
    if (preg_match('~SeekmodoAiChatbot/v(?!1\.1\.15/)\d~', $src) === 1) {
        $staleCommands[] = $file->getFilename();
    }
}
rejectionCheck($foreignBranding === [], 'chatbot carries no single store\'s branding' . ($foreignBranding ? ': ' . implode(', ', $foreignBranding) : ''));
rejectionCheck($staleCommands === [], 'chatbot commands name the shipped version' . ($staleCommands ? ': ' . implode(', ', $staleCommands) : ''));

$topChangelog = (string) file_get_contents('CHANGELOG.md');
$versionedChangelog = (string) file_get_contents($connectorRoot . '/CHANGELOG.md');
$chatbotChangelog = (string) file_get_contents($chatbotRoot . '/CHANGELOG.md');
$connectorManifest = (string) file_get_contents($connectorRoot . '/manifest.php');
$chatbotManifest = (string) file_get_contents($chatbotRoot . '/manifest.php');
$releaseDate = '';
if (preg_match('/^## v1\.6\.0 — (\d{4}-\d{2}-\d{2})\r?$/m', $topChangelog, $dateMatch) === 1) {
    $releaseDate = $dateMatch[1];
}
rejectionCheck($releaseDate !== '', 'top-level changelog carries a dated v1.6.0 release entry');
rejectionCheck($releaseDate !== '' && strpos($versionedChangelog, '## v1.6.0 — ' . $releaseDate) !== false, 'versioned connector changelog uses the top-level v1.6.0 release date');
rejectionCheck($releaseDate !== '' && strpos($connectorManifest, 'v1.6.0 (' . $releaseDate . '):') !== false, 'connector manifest uses the top-level v1.6.0 release date');
// A chatbot version still listed under Unreleased has no date yet.
$chatbotDate = strpos((string) strstr($topChangelog, "\n## v", true), 'chatbot v1.1.15') !== false ? 'unreleased' : $releaseDate;
rejectionCheck($chatbotDate !== '' && strpos($chatbotChangelog, '## v1.1.15 — ' . $chatbotDate) !== false, 'bundled chatbot changelog uses the connector release date, or unreleased');
rejectionCheck($chatbotDate !== '' && strpos($chatbotManifest, 'v1.1.15 (' . $chatbotDate . '):') !== false, 'bundled chatbot manifest uses the same date');

// 9. The login-race matrix fixture uses the connector's maximum supported
// hot-path timeout and keeps the capture wait inside it. At the default
// 1.5 seconds, a loaded matrix host can finish the slow answer before the
// login finishes, making the race harness flaky instead of diagnostic.
$moderationSetup = (string) file_get_contents('zctest/moderation_gateway_setup.php');
$moderationCapture = (string) file_get_contents('zctest/moderation_capture_endpoint.php');
rejectionCheck(strpos($moderationSetup, "'NUMINIX_SEEKMODO_SEARCH_TIMEOUT_MS' => ['5000'") !== false, 'login-race fixture uses the maximum supported search timeout');
rejectionCheck(strpos($moderationCapture, '$slowDeadline = microtime(true) + 4.0;') !== false, 'login-race capture wait stays inside the configured search timeout');

echo "\n{$passed} passed, {$errors} failed\n";
exit($errors === 0 ? 0 : 1);
