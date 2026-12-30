<?php
/**
 * SM-283 -- vehicle picker endpoint for the storefront, served as
 * `index.php?seekmodo_endpoint=vehicle&vehicle_action=...`:
 *
 *   options  [&year=2013[&make=Ford]]            what to list next
 *   resolve  &year=2013&make=Ford&model=F-150    the picked vehicle
 *   vin      (POST vin=...)                      the vehicle with that VIN
 *
 * Every answer is JSON with `ok`. A VIN is posted so that it stays out of
 * the web server's access log.
 */

declare(strict_types=1);

if (!defined('NUMINIX_SEEKMODO_ENCAPSULATED_ENDPOINT')) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'direct_endpoint_access_forbidden']);
    return;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');

if (!function_exists('numinix_seekmodo_vehicle_search_active') || !numinix_seekmodo_vehicle_search_active()) {
    echo json_encode(['ok' => false, 'error' => 'vehicle_unavailable']);
    return;
}
require_once __DIR__ . '/includes/functions/numinix_seekmodo_vehicle_lib.php';

$year = numinix_seekmodo_input_int($_GET, 'year');
$yearEnd = numinix_seekmodo_input_int($_GET, 'year_end');
$make = mb_substr(trim((string) numinix_seekmodo_input_scalar($_GET, 'make', '')), 0, 120);
$model = mb_substr(trim((string) numinix_seekmodo_input_scalar($_GET, 'model', '')), 0, 120);

switch (numinix_seekmodo_input_scalar($_GET, 'vehicle_action', '')) {
    case 'options':
        $narrow = [];
        if ($year >= 1900 && $year <= 2100) {
            $narrow['year'] = $year;
            if ($make !== '') {
                $narrow['make'] = $make;
            } else {
                $narrow['list'] = 'makes';
            }
        }
        $options = numinix_seekmodo_vehicle_picker_options($narrow);
        $answer = $options === null ? ['ok' => false, 'error' => 'vehicle_unavailable'] : ['ok' => true] + $options;
        break;

    case 'resolve':
        $answer = numinix_seekmodo_vehicle_resolve($year, $make, $model, $yearEnd > 0 ? $yearEnd : null);
        break;

    case 'vin':
        $fitment = numinix_seekmodo_ui_config('fitment');
        $answer = empty($fitment['vin_lookup'])
            ? ['ok' => false, 'error' => 'vehicle_unavailable']
            : numinix_seekmodo_vehicle_from_vin((string) numinix_seekmodo_input_scalar($_POST, 'vin', ''));
        break;

    default:
        $answer = ['ok' => false, 'error' => 'unknown_action'];
}

echo json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
