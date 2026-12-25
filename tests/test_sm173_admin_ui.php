<?php
/**
 * SM-173 smoke test: verifies AdminApi defaults/merge/validation,
 * all 11 Concept 4 admin screens, Desktop/Mobile 350px preview,
 * Restore default, and absence of legacy embedded Chat Inbox/Tickets pages.
 *
 *     php tests/test_sm173_admin_ui.php
 */
declare(strict_types=1);

$repoRoot = dirname(__DIR__);
$trees = glob($repoRoot . '/zc_plugins/Seekmodo/v*', GLOB_ONLYDIR) ?: [];
usort($trees, static function (string $a, string $b): int {
    return version_compare(basename($a), basename($b));
});
$vDir = (string) end($trees);
$errors = [];
$passed = 0;

function sm_assert(string $label, bool $cond, array &$errors, int &$passed): void
{
    if ($cond) {
        $passed++;
        echo "  PASS {$label}\n";
    } else {
        $errors[] = "FAIL {$label}";
        echo "  FAIL {$label}\n";
    }
}

require_once $vDir . '/catalog/includes/library/Numinix/Seekmodo/AdminApi.php';

use Numinix\Seekmodo\AdminApi;

$defaults = AdminApi::defaultUiConfig();
foreach (['settings', 'serp', 'typeahead', 'recommendations', 'chat', 'fitment'] as $section) {
    sm_assert("default_section_{$section}", isset($defaults[$section]) && is_array($defaults[$section]), $errors, $passed);
}

$merged = AdminApi::mergeUiConfig([
    'serp' => ['desktop_cols' => '5', 'typo_tolerance' => false, 'unknown_key' => 'drop'],
    'typeahead' => ['layout' => 'cinema-grid', 'max_products' => '12'],
    'unknown_top' => ['foo' => 'bar'],
]);
sm_assert('merge_int_coercion', $merged['serp']['desktop_cols'] === 5, $errors, $passed);
sm_assert('merge_bool_override', $merged['serp']['typo_tolerance'] === false, $errors, $passed);
sm_assert('merge_drops_unknown_nested', !array_key_exists('unknown_key', $merged['serp']), $errors, $passed);
sm_assert('merge_drops_unknown_top', !array_key_exists('unknown_top', $merged), $errors, $passed);
sm_assert('merge_layout_preserved', $merged['typeahead']['layout'] === 'cinema-grid', $errors, $passed);

$badMode = AdminApi::handleAction('mode_set', ['mode' => 'bogus'], ['is_paired' => false]);
sm_assert('rejects_invalid_mode', $badMode['ok'] === false, $errors, $passed);

$badMerch = AdminApi::handleAction('merchandising_list', ['kind' => 'invalid'], ['is_paired' => true]);
sm_assert('rejects_invalid_merch_kind', $badMerch['ok'] === false, $errors, $passed);

$unpairedMerch = AdminApi::handleAction('merchandising_list', ['kind' => 'synonyms'], ['is_paired' => false]);
sm_assert('rejects_unpaired_merch', $unpairedMerch['ok'] === false, $errors, $passed);

// A list where one value belongs is refused without a PHP warning, and a stored one falls back to its default.
$warnings = [];
set_error_handler(static function (int $no, string $message) use (&$warnings): bool {
    $warnings[] = $message;
    return true;
});
foreach ([
    'section' => ['settings_save', ['section' => ['serp'], 'data' => []]],
    'restore_section' => ['settings_restore_default', ['section' => ['serp']]],
    'mode' => ['mode_set', ['mode' => ['off']]],
    'kind' => ['merchandising_list', ['kind' => ['synonyms']]],
    'text' => ['settings_save', ['section' => 'serp', 'data' => ['empty_headline' => ['x']]]],
    'url' => ['settings_save', ['section' => 'settings', 'data' => ['storefront_origin' => ['x']]]],
    'color' => ['settings_save', ['section' => 'typeahead', 'data' => ['accent_color' => ['x']]]],
    'nested' => ['settings_save', ['section' => 'recommendations', 'data' => ['placements' => ['pdp_related' => ['heading' => ['x']]]]]],
    'group_as_text' => ['settings_save', ['section' => 'recommendations', 'data' => ['placements' => 'x']]],
    'whole_config' => ['settings_save', ['config' => ['chat' => ['greeting_text' => ['x']]]]],
] as $label => [$action, $payload]) {
    sm_assert("rejects_array_{$label}", AdminApi::handleAction($action, $payload, ['is_paired' => true])['ok'] === false, $errors, $passed);
}
$repaired = AdminApi::mergeUiConfig(['serp' => ['default_sort' => ['x'], 'empty_body' => ['x']], 'recommendations' => ['placements' => 'x'], 'chat' => 'x']);
sm_assert('stored_wrong_types_fall_back_to_defaults', $repaired === $defaults, $errors, $passed);
$saved = AdminApi::handleAction('settings_save', ['section' => 'recommendations', 'data' => ['placements' => ['pdp_related' => ['heading' => 'Pairs well with']]]], ['is_paired' => true]);
sm_assert('valid_nested_setting_saves', $saved['ok'] === true && $saved['config']['recommendations']['placements']['pdp_related']['heading'] === 'Pairs well with', $errors, $passed);
restore_error_handler();
sm_assert('array_values_raise_no_php_warnings', $warnings === [], $errors, $passed);

$js = (string)file_get_contents($vDir . '/admin/includes/seekmodo/admin.js');
foreach (['overview', 'analytics', 'settings', 'typeahead', 'recommendations', 'chat', 'merchandising', 'install', 'indexing', 'classic', 'magazine'] as $screen) {
    sm_assert("js_screen_{$screen}", strpos($js, "id: '{$screen}'") !== false, $errors, $passed);
}
sm_assert('js_has_mobile_350px', strpos($js, 'Mobile (350px)') !== false, $errors, $passed);
sm_assert('js_has_restore_default', strpos($js, 'Restore default') !== false, $errors, $passed);
sm_assert('js_has_portal_inbox_link', strpos($js, 'portalInboxUrl') !== false, $errors, $passed);
sm_assert('js_has_portal_tickets_link', strpos($js, 'portalTicketsUrl') !== false, $errors, $passed);

$css = (string)file_get_contents($vDir . '/admin/includes/seekmodo/admin.css');
sm_assert('css_concept4_charcoal', stripos($css, '#111827') !== false, $errors, $passed);
sm_assert('css_concept4_emerald', stripos($css, '#10b981') !== false, $errors, $passed);
sm_assert('css_concept4_aqua', stripos($css, '#06b6d4') !== false, $errors, $passed);
sm_assert('css_sidebar_224px', strpos($css, '224px') !== false, $errors, $passed);
sm_assert('css_mobile_350px', strpos($css, '350px') !== false, $errors, $passed);

$installer = (string)file_get_contents($vDir . '/Installer/ScriptedInstaller.php');
sm_assert('installer_cleans_legacy_chat_tickets', strpos($installer, 'removeLegacyChatTicketAdminPages') !== false, $errors, $passed);

echo "\nPassed: {$passed}, Failed: " . count($errors) . "\n";
exit(count($errors) === 0 ? 0 : 1);
