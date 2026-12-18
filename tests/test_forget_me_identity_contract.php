<?php
/**
 * Contract test for shopper self-service erasure identity mapping.
 *
 * Current telemetry never stores raw Zen Cart customer ids, sm_pid
 * cookies, or PHP session ids. ShopperContextResolver namespaces the
 * current and legacy identities as:
 *
 *   cust-<tenant-HMAC customer pseudonym>   (current telemetry)
 *   cust-<customer_id>                      (legacy pre-v1.3.115 rows;
 *                                            included only for explicit
 *                                            shopper-initiated erasure)
 *   smpid-<first 16 hex chars of sha256(raw sm_pid)>
 *   sess-<first 16 hex chars of sha256(session_id payload)>
 *
 * The storefront must send those exact fully-prefixed ids to
 * tenant.shopper.forget. It must also pseudonymise the PHP session id
 * before using it as the session_id payload, so gateway telemetry never
 * contains a token that could be replayed against the storefront.
 *
 * Self-contained; run with: php tests/test_forget_me_identity_contract.php
 */

declare(strict_types=1);

define('NUMINIX_SEEKMODO_TENANT_ID', 'tenant-forget-test');
define('NUMINIX_SEEKMODO_SHARED_SECRET', 'forget-test-shared-secret');

// Sessions must be started before any test output: even in CLI, prior
// output counts as headers sent and PHP refuses to start the session.
$rawSession = '0123456789abcdef0123456789abcdef';
session_id($rawSession);
session_start();

$errors = [];
$passed = 0;

function assertEq(string $label, $expected, $actual, array &$errors, int &$passed): void
{
    if ($expected === $actual) {
        $passed++;
        echo "  PASS {$label}\n";
        return;
    }
    $msg = "  FAIL {$label}: expected " . var_export($expected, true)
        . ", got " . var_export($actual, true);
    $errors[] = $msg;
    echo $msg . "\n";
}

function assertTruthy(string $label, bool $cond, array &$errors, int &$passed): void
{
    if ($cond) {
        $passed++;
        echo "  PASS {$label}\n";
        return;
    }
    $errors[] = "  FAIL {$label}";
    echo "  FAIL {$label}\n";
}

require_once __DIR__ . '/../zc_plugins/Seekmodo/v1.3.115/catalog/includes/functions/numinix_seekmodo_shopper_lib.php';
require_once __DIR__ . '/../zc_plugins/Seekmodo/v1.3.115/catalog/includes/functions/numinix_seekmodo_search_lib.php';

echo "Case 1. session payload is pseudonymised before leaving the storefront\n";

$payloadSession = _numinix_seekmodo_session_id();
$expectedPayloadSession = 'zcs_' . substr(hash_hmac(
    'sha256',
    'zen-cart-session|tenant-forget-test|' . $rawSession,
    'forget-test-shared-secret'
), 0, 32);

assertEq('session_payload_exact_pseudonym', $expectedPayloadSession, $payloadSession, $errors, $passed);
assertTruthy('session_payload_not_raw', $payloadSession !== $rawSession, $errors, $passed);
assertTruthy('session_payload_zcs_shape', preg_match('/^zcs_[a-f0-9]{32}$/', $payloadSession) === 1, $errors, $passed);
assertEq('session_payload_stable', $payloadSession, _numinix_seekmodo_session_id(), $errors, $passed);

echo "Case 2. forget-me candidates exactly match the gateway resolver contract\n";

$_SESSION['customer_id'] = 73;
$_COOKIE['sm_pid'] = 'ABCDEFGHIJKLMNOP';

$expectedCustomerToken = 'cust-zcc_' . substr(hash_hmac(
    'sha256',
    'zen-cart-customer|tenant-forget-test|73',
    'forget-test-shared-secret'
), 0, 32);
$expected = [
    [
        'shopper_id' => $expectedCustomerToken,
        'source' => 'identified',
    ],
    [
        'shopper_id' => 'cust-73',
        'source' => 'identified_legacy',
    ],
    [
        'shopper_id' => 'smpid-' . substr(hash('sha256', 'ABCDEFGHIJKLMNOP'), 0, 16),
        'source' => 'cookie',
    ],
    [
        'shopper_id' => 'sess-' . substr(hash('sha256', $payloadSession), 0, 16),
        'source' => 'session',
    ],
];

$candidates = numinix_seekmodo_forget_identity_candidates();
assertEq('all_linked_identities_returned', $expected, $candidates, $errors, $passed);
assertTruthy('ordinary_shopper_context_uses_customer_pseudonym', (numinix_seekmodo_shopper_context()['customer_id'] ?? '') === substr($expectedCustomerToken, 5), $errors, $passed);
assertTruthy('customer_identity_prefixed', str_starts_with($candidates[0]['shopper_id'], 'cust-'), $errors, $passed);
assertTruthy('cookie_identity_hashed', strpos($candidates[1]['shopper_id'], 'ABCDEFGHIJKLMNOP') === false, $errors, $passed);
assertTruthy('session_identity_double_hashed', strpos($candidates[2]['shopper_id'], $rawSession) === false, $errors, $passed);

echo "Case 3. anonymous shopper still erases cookie and session history\n";

unset($_SESSION['customer_id']);
$anon = numinix_seekmodo_forget_identity_candidates();
assertEq('anonymous_candidate_count', 2, count($anon), $errors, $passed);
assertEq('anonymous_first_source', 'cookie', $anon[0]['source'], $errors, $passed);
assertEq('anonymous_second_source', 'session', $anon[1]['source'], $errors, $passed);

echo "Case 4. endpoint uses server-side identity only and self_serve actor kind\n";

$endpoint = file_get_contents(__DIR__ . '/../zc_plugins/Seekmodo/v1.3.115/catalog/numinix_seekmodo_forget_me.php');
assertTruthy('endpoint_delegates_identity_mapping', strpos($endpoint, 'numinix_seekmodo_forget_identity_candidates()') !== false, $errors, $passed);
assertTruthy('endpoint_uses_self_serve_actor', strpos($endpoint, "'actor_kind' => 'self_serve'") !== false, $errors, $passed);
assertTruthy('endpoint_posts_csrf_token', strpos($endpoint, 'hash_equals($sessionToken, $postedToken)') !== false, $errors, $passed);
assertTruthy(
    'endpoint_relies_on_core_seeded_csrf_token',
    strpos($endpoint, "bin2hex(random_bytes(32))") === false
        && strpos($endpoint, "\$_SESSION['securityToken']") !== false,
    $errors,
    $passed
);
assertTruthy(
    'endpoint_ignores_request_shopper_id',
    strpos($endpoint, '$_POST' . "['shopper_id']") === false
        && strpos($endpoint, '$_REQUEST' . "['shopper_id']") === false
        && strpos($endpoint, '$_GET' . "['shopper_id']") === false,
    $errors,
    $passed
);
assertTruthy('endpoint_does_not_read_get_input', strpos($endpoint, '$_GET[') === false, $errors, $passed);

session_write_close();

echo "\n";
if ($errors === []) {
    echo "test_forget_me_identity_contract: {$passed} assertion(s) passed.\n";
    exit(0);
}
echo "test_forget_me_identity_contract: " . count($errors) . " failure(s), {$passed} passed.\n";
exit(1);
