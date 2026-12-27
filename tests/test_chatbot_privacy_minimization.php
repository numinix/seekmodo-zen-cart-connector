<?php
declare(strict_types=1);

/**
 * Privacy minimisation regression test for the v1.1.2 chatbot.
 *
 * The chatbot may transmit the chat transcript itself only after the visible
 * storefront consent notice, but it must not leak incidental browser/network
 * identifiers or Zen Cart's sequential customer id in telemetry/mirror calls.
 */

if (!defined('NUMINIX_SEEKMODO_TENANT_ID')) {
    define('NUMINIX_SEEKMODO_TENANT_ID', 'tenant-privacy-test');
}
if (!defined('NUMINIX_SEEKMODO_SHARED_SECRET')) {
    define('NUMINIX_SEEKMODO_SHARED_SECRET', 'privacy-test-shared-secret');
}

require_once __DIR__ . '/../zc_plugins/SeekmodoAiChatbot/v1.1.11/catalog/includes/library/SeekmodoAiChatbot/SeekmodoProductSearch.php';

$errors = 0;
$passed = 0;
function checkPrivacy(bool $ok, string $label): void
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

$search = new \SeekmodoAiChatbot\SeekmodoProductSearch();
$ref = new ReflectionClass($search);
$invoke = static function (string $method, array $args = []) use ($search, $ref) {
    $m = $ref->getMethod($method);
    $m->setAccessible(true);
    return $m->invokeArgs($search, $args);
};

$_SESSION['securityToken'] = 'raw-security-token-12345';
$_SERVER['REMOTE_ADDR'] = '203.0.113.45';
unset($_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['HTTP_X_FORWARDED_FOR']);

$session = (string) $invoke('shopperSessionId');
checkPrivacy(strpos($session, 'chat_zcs_') === 0, 'chat search session id is pseudonymised');
checkPrivacy(strpos($session, 'raw-security-token-12345') === false, 'chat search session id does not contain security token');
checkPrivacy((bool) preg_match('/^chat_zcs_[a-f0-9]+$/', $session), 'chat search session id has bounded hex shape');

$ip = (string) $invoke('shopperIp');
checkPrivacy((bool) preg_match('/^iph_[a-f0-9]{24}$/', $ip), 'chat search ip is a fixed pseudonymous token');
checkPrivacy($ip !== '203.0.113.45' && strpos($ip, '203.0.113') === false, 'chat search ip token does not contain raw ip');

$ua = (string) $invoke('privacyUserAgent', ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Safari/605.1.15']);
checkPrivacy($ua === 'browser', 'ordinary shopper user agent collapses to browser class');
$botUa = (string) $invoke('privacyUserAgent', ['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)']);
checkPrivacy($botUa === 'googlebot', 'crawler user agent keeps only crawler class');

$referer = (string) $invoke('privacyReferer', ['https://www.example.com/index.php?main_page=product_info&products_id=123#frag']);
checkPrivacy($referer === 'https://www.example.com/index.php', 'referer query and fragment stripped');
checkPrivacy((string) $invoke('privacyReferer', ['javascript:alert(1)']) === '', 'non-http referer suppressed');

$searchSrc = file_get_contents(__DIR__ . '/../zc_plugins/SeekmodoAiChatbot/v1.1.11/catalog/includes/library/SeekmodoAiChatbot/SeekmodoProductSearch.php');
checkPrivacy(is_string($searchSrc) && substr_count($searchSrc, 'privacyUserAgent(') >= 4, 'all chat search/suggest UA payloads use privacy classifier');
checkPrivacy(is_string($searchSrc) && preg_match('~ua.{0,80}substr.{0,80}\$_SERVER~s', $searchSrc) !== 1, 'no raw user-agent payload assignment remains');
checkPrivacy(is_string($searchSrc) && preg_match('~referer.{0,80}substr.{0,80}\$_SERVER~s', $searchSrc) !== 1, 'no raw referer payload assignment remains');

$archiveSrc = file_get_contents(__DIR__ . '/../zc_plugins/SeekmodoAiChatbot/v1.1.11/catalog/includes/library/SeekmodoAiChatbot/ChatArchive.php');
checkPrivacy(is_string($archiveSrc) && strpos($archiveSrc, "'customers_id' => 0,") !== false, 'chat mirror never exports sequential customer id');
checkPrivacy(is_string($archiveSrc) && strpos($archiveSrc, "\$emailVerified ? \$email : '',") !== false, 'chat mirror exports email only after verification');

echo "\n{$passed} passed, {$errors} failed\n";
exit($errors === 0 ? 0 : 1);
