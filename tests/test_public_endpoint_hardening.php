<?php
declare(strict_types=1);

// Static regression checks for public-endpoint trust boundaries that the
// Zen Cart Plugins Library review called out (plus adjacent abuse paths).

$trees = glob(__DIR__ . '/../zc_plugins/Seekmodo/v*', GLOB_ONLYDIR);
usort($trees, static function (string $a, string $b): int {
    return version_compare(basename($a), basename($b));
});
$tree = end($trees);
$chatbotTrees = glob(__DIR__ . '/../zc_plugins/SeekmodoAiChatbot/v*', GLOB_ONLYDIR);
usort($chatbotTrees, static function (string $a, string $b): int {
    return version_compare(basename($a), basename($b));
});
$chatbotTree = end($chatbotTrees);

function public_endpoint_check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $what);
    }
    echo "PASS {$what}\n";
}

$suggest = file_get_contents($tree . '/catalog/numinix_seekmodo_suggest.php');
public_endpoint_check(is_string($suggest) && strpos($suggest, 'stamp-cloud-denied') === false, 'suggest has no public quota-stamping action');
public_endpoint_check(is_string($suggest) && strpos($suggest, 'mark_dirty') === false, 'image hydration cannot queue catalog dirty state');

$proxy = file_get_contents($tree . '/catalog/v1/suggest.php');
public_endpoint_check(is_string($proxy) && strpos($proxy, "foreach (['filter_by', 'lang', 'language', 'vertical']") !== false, 'v1 suggest does not pass client-supplied identity fields through');
public_endpoint_check(is_string($proxy) && strpos($proxy, "\$body['session_id'] = function_exists('_numinix_seekmodo_session_id')") !== false, 'v1 suggest derives session id server-side');
public_endpoint_check(is_string($proxy) && strpos($proxy, "\$body['ip'] = function_exists('_numinix_seekmodo_client_ip')") !== false, 'v1 suggest derives client IP server-side');
public_endpoint_check(is_string($proxy) && strpos($proxy, 'numinix_seekmodo_shopper_context()') !== false, 'v1 suggest derives shopper context server-side');

$click = file_get_contents($tree . '/catalog/numinix_seekmodo_click.php');
public_endpoint_check(is_string($click) && strpos($click, 'numinix_seekmodo_verify_click_nonce($clickNonce)') !== false, 'click beacons require the session-bound nonce');

$pairing = file_get_contents($tree . '/catalog/includes/library/Numinix/Seekmodo/Pairing.php');
public_endpoint_check(is_string($pairing) && strpos($pairing, '$exp <= 0 || $exp < time()') !== false, 'pair callback rejects zero or expired install-token expiry');

$portal = file_get_contents($chatbotTree . '/catalog/seekmodo_ai_chatbot_portal_token.php');
$portalGuard = is_string($portal) ? strpos($portal, 'SEEKMODO_AI_CHATBOT_ENCAPSULATED_ENDPOINT') : false;
$portalBootstrap = is_string($portal) ? strpos($portal, 'application_top') : false;
public_endpoint_check($portalGuard !== false, 'portal token has the encapsulated-endpoint guard');
public_endpoint_check(is_string($portal) && strpos($portal, 'direct_endpoint_access_forbidden') !== false, 'portal token forbids direct web execution');
public_endpoint_check($portalGuard !== false && $portalBootstrap !== false && $portalGuard < $portalBootstrap, 'portal token guard runs before any legacy bootstrap code');

$inbox = file_get_contents($chatbotTree . '/catalog/seekmodo_ai_chatbot_inbox_api.php');
public_endpoint_check(is_string($inbox) && strpos($inbox, 'HTTP_X_SEEKMODO_SIGNATURE_V2') !== false, 'inbox API requires timestamp-covered v2 signatures');
public_endpoint_check(is_string($inbox) && strpos($inbox, 'timestamp_out_of_window') !== false, 'inbox API enforces timestamp skew');
public_endpoint_check(is_string($inbox) && strpos($inbox, 'seekmodo_ai_chatbot_replay_claim(') !== false, 'inbox API uses the replay guard');

echo "OK: public endpoint hardening\n";
