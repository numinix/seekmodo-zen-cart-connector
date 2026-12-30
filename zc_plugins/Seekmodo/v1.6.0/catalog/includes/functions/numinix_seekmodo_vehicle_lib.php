<?php
/**
 * SM-283 -- vehicle picker and VIN lookups for the storefront.
 *
 *   - the picker lists only vehicles the store has parts for
 *     (`vehicles.picker.options`)
 *   - a picked year, make and model becomes a vehicle (`fitment.resolve`)
 *   - a VIN is decoded by NHTSA, the US vehicle safety agency, and then
 *     looked up the same way
 *
 * All calls are made by the store's server; the browser never sees the
 * store's Seekmodo credentials.
 */

if (!function_exists('_numinix_seekmodo_vehicle_cache_key')) {
    function _numinix_seekmodo_vehicle_cache_key(string $kind, array $parts): string
    {
        $tenant = defined('NUMINIX_SEEKMODO_TENANT_ID') ? (string) constant('NUMINIX_SEEKMODO_TENANT_ID') : '';
        // Hashed, so a shopper's VIN never appears in a cache key or file name.
        return numinix_seekmodo_installation_cache_key(
            'sm_vehicle_v1:' . $kind . ':' . $tenant . ':' . hash('sha256', (string) json_encode($parts))
        );
    }
}

if (!function_exists('numinix_seekmodo_vehicle_picker_options')) {
    /**
     * @param array{year?:int,make?:string,list?:string} $narrow
     * @return array{years:array,makes:array,models:array}|null Null when Seekmodo did not answer.
     */
    function numinix_seekmodo_vehicle_picker_options(array $narrow = []): ?array
    {
        $key = _numinix_seekmodo_vehicle_cache_key('picker', $narrow);
        $hit = _numinix_seekmodo_search_cache_get($key, 300);
        if (is_array($hit)) {
            return $hit;
        }
        $resp = numinix_seekmodo_tool('vehicles.picker.options', $narrow, 8000);
        if (!is_array($resp)) {
            return null;
        }
        $out = [];
        foreach (['years', 'makes', 'models'] as $list) {
            $out[$list] = isset($resp[$list]) && is_array($resp[$list]) ? $resp[$list] : [];
        }
        _numinix_seekmodo_search_cache_put($key, $out, 300);
        return $out;
    }
}

if (!function_exists('_numinix_seekmodo_vehicle_exact_range')) {
    function _numinix_seekmodo_vehicle_exact_range(int $year, int $yearEnd, string $make, string $model): array
    {
        $none = ['ok' => false, 'error' => 'no_parts_for_vehicle'];
        $unavailable = ['ok' => false, 'error' => 'vehicle_unavailable'];
        if ($yearEnd < $year || $yearEnd > 2100) {
            return $none;
        }
        $expectedYear = $yearEnd === $year ? (string) $year : $year . '-' . $yearEnd;

        $resp = numinix_seekmodo_tool('fitment.resolve', ['year' => $year, 'make' => $make, 'model' => $model], 8000);
        if (!is_array($resp)) {
            return $unavailable;
        }
        $vehicle = !empty($resp['resolved']) && is_array($resp['vehicle'] ?? null) ? $resp['vehicle'] : [];
        if ((int) ($vehicle['vehicle_id'] ?? 0) > 0
            && (int) ($vehicle['product_count'] ?? 0) > 0
            && (string) ($vehicle['year'] ?? '') === $expectedYear) {
            return ['ok' => true, 'vehicle' => [
                'vehicle_id' => (int) $vehicle['vehicle_id'],
                'label' => trim($expectedYear . ' ' . ($vehicle['make'] ?? $make) . ' ' . ($vehicle['model'] ?? $model)),
            ]];
        }

        $options = numinix_seekmodo_vehicle_picker_options(['year' => $year, 'make' => $make]);
        if ($options === null) {
            return $unavailable;
        }
        $ids = [];
        foreach (($options['models'] ?? []) as $entry) {
            if (!is_array($entry) || strcasecmp(trim((string) ($entry['value'] ?? '')), $model) !== 0) {
                continue;
            }
            foreach ((array) ($entry['seekmodo_vehicle_ids'] ?? []) as $vehicleId) {
                $vehicleId = (int) $vehicleId;
                if ($vehicleId > 0) {
                    $ids[$vehicleId] = true;
                }
            }
            break;
        }
        if ($ids === []) {
            return $none;
        }

        $matches = [];
        foreach (array_map('intval', array_keys($ids)) as $vehicleId) {
            $lookup = numinix_seekmodo_tool('vehicle.taxonomy.lookup', ['vehicle_id' => $vehicleId], 8000);
            if (!is_array($lookup)) {
                return $unavailable;
            }
            $row = !empty($lookup['found']) && is_array($lookup['vehicle'] ?? null) ? $lookup['vehicle'] : null;
            if ($row === null) {
                continue;
            }
            $start = (int) ($row['year_start'] ?? 0);
            $end = !isset($row['year_end']) ? $start : (int) $row['year_end'];
            if ($start !== $year || $end !== $yearEnd) {
                continue;
            }
            if (strcasecmp(trim((string) ($row['make_name'] ?? '')), $make) !== 0
                || strcasecmp(trim((string) ($row['model_name'] ?? '')), $model) !== 0
                || (int) ($row['product_count'] ?? 0) <= 0) {
                continue;
            }
            $matches[] = $row;
        }
        if ($matches === []) {
            return $none;
        }
        usort($matches, static function (array $a, array $b): int {
            $count = ((int) ($b['product_count'] ?? 0)) <=> ((int) ($a['product_count'] ?? 0));
            return $count !== 0 ? $count : ((int) ($a['vehicle_id'] ?? 0)) <=> ((int) ($b['vehicle_id'] ?? 0));
        });
        $row = $matches[0];
        return ['ok' => true, 'vehicle' => [
            'vehicle_id' => (int) ($row['vehicle_id'] ?? 0),
            'label' => trim($expectedYear . ' ' . ($row['make_name'] ?? $make) . ' ' . ($row['model_name'] ?? $model)),
        ]];
    }
}

if (!function_exists('numinix_seekmodo_vehicle_resolve')) {
    /**
     * @return array{ok:bool, vehicle?:array{vehicle_id:int,label:string}, error?:string}
     */
    function numinix_seekmodo_vehicle_resolve(int $year, string $make, string $model, ?int $yearEnd = null): array
    {
        $none = ['ok' => false, 'error' => 'no_parts_for_vehicle'];
        if ($year < 1900 || $year > 2100 || $make === '' || $model === '') {
            return $none;
        }
        if ($yearEnd !== null) {
            return _numinix_seekmodo_vehicle_exact_range($year, $yearEnd, $make, $model);
        }
        $resp = numinix_seekmodo_tool('fitment.resolve', ['year' => $year, 'make' => $make, 'model' => $model], 8000);
        if (!is_array($resp)) {
            return ['ok' => false, 'error' => 'vehicle_unavailable'];
        }
        $vehicle = !empty($resp['resolved']) && is_array($resp['vehicle'] ?? null) ? $resp['vehicle'] : [];
        if ((int) ($vehicle['vehicle_id'] ?? 0) <= 0 || (int) ($vehicle['product_count'] ?? 0) <= 0) {
            return $none;
        }
        // The shopper's own choice. A stored vehicle can cover several years.
        return ['ok' => true, 'vehicle' => [
            'vehicle_id' => (int) $vehicle['vehicle_id'],
            'label' => trim($year . ' ' . ($vehicle['make'] ?? $make) . ' ' . ($vehicle['model'] ?? $model)),
        ]];
    }
}

if (!function_exists('_numinix_seekmodo_vehicle_fetch_vin')) {
    /**
     * @return array<string,mixed>|null NHTSA's answer, or null when it did not answer.
     */
    function _numinix_seekmodo_vehicle_fetch_vin(string $vin): ?array
    {
        $ch = curl_init('https://vpic.nhtsa.dot.gov/api/vehicles/DecodeVin/' . rawurlencode($vin) . '?format=json');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'seekmodo-zen-cart-connector',
        ]);
        $raw = curl_exec($ch);
        $body = is_string($raw) && (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200
            ? json_decode($raw, true)
            : null;
        return is_array($body) && isset($body['Results']) && is_array($body['Results']) ? $body : null;
    }
}

if (!function_exists('numinix_seekmodo_vehicle_from_vin')) {
    /**
     * @return array{ok:bool, vehicle?:array{vehicle_id:int,label:string}, error?:string}
     */
    function numinix_seekmodo_vehicle_from_vin(string $vin): array
    {
        $vin = strtoupper((string) preg_replace('/\s+/', '', $vin));
        // 17 characters; I, O and Q are never used.
        if (preg_match('/^[A-HJ-NPR-Z0-9]{17}$/', $vin) !== 1) {
            return ['ok' => false, 'error' => 'invalid_vin'];
        }
        $key = _numinix_seekmodo_vehicle_cache_key('vin', [$vin]);
        $decoded = _numinix_seekmodo_search_cache_get($key, 86400);
        if (!is_array($decoded)) {
            $body = _numinix_seekmodo_vehicle_fetch_vin($vin);
            if ($body === null) {
                return ['ok' => false, 'error' => 'decoder_unreachable'];
            }
            $decoded = [];
            foreach ($body['Results'] as $row) {
                if (is_array($row) && in_array($row['Variable'] ?? null, ['Model Year', 'Make', 'Model'], true)) {
                    $decoded[$row['Variable']] = trim((string) ($row['Value'] ?? ''));
                }
            }
            _numinix_seekmodo_search_cache_put($key, $decoded, 86400);
        }
        $year = (int) ($decoded['Model Year'] ?? 0);
        $make = (string) ($decoded['Make'] ?? '');
        $model = (string) ($decoded['Model'] ?? '');
        if ($year === 0 || $make === '' || $model === '') {
            return ['ok' => false, 'error' => 'vin_not_found'];
        }
        return numinix_seekmodo_vehicle_resolve($year, $make, $model);
    }
}
