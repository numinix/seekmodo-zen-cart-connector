<?php
/**
 * SM-283 -- which products fit which vehicles, for the indexer.
 *
 * Seekmodo holds the store's product-to-vehicle list. This library keeps a
 * local copy, so each product can be uploaded with its vehicles without
 * asking Seekmodo product by product, and queues products for upload when
 * their vehicles change.
 *
 * Vehicle id 0 means the product fits every vehicle. A store that never
 * enables vehicle fitment never gets the table.
 */

if (!function_exists('numinix_seekmodo_fitment_table')) {
    function numinix_seekmodo_fitment_table(): string
    {
        return (defined('DB_PREFIX') ? (string) constant('DB_PREFIX') : '') . 'seekmodo_fitment';
    }
}

if (!function_exists('numinix_seekmodo_fitment_tenant')) {
    function numinix_seekmodo_fitment_tenant(): string
    {
        return defined('NUMINIX_SEEKMODO_TENANT_ID') ? trim((string) constant('NUMINIX_SEEKMODO_TENANT_ID')) : '';
    }
}

if (!function_exists('numinix_seekmodo_fitment_state')) {
    /**
     * How far the copy has got, and the Seekmodo account it came from.
     * Null until the first sync, which also means there is no table.
     *
     * @return array{tenant:string, cursor:string}|null
     */
    function numinix_seekmodo_fitment_state(): ?array
    {
        if (!isset($GLOBALS['db']) || !is_object($GLOBALS['db']) || !defined('TABLE_CONFIGURATION')) {
            return null;
        }
        $row = $GLOBALS['db']->Execute(
            'SELECT configuration_value FROM ' . TABLE_CONFIGURATION
            . " WHERE configuration_key = 'NUMINIX_SEEKMODO_FITMENT_STATE' LIMIT 1"
        );
        $state = is_object($row) && !$row->EOF
            ? json_decode((string) $row->fields['configuration_value'], true)
            : null;
        if (!is_array($state)) {
            return null;
        }
        return ['tenant' => (string) ($state['tenant'] ?? ''), 'cursor' => (string) ($state['cursor'] ?? '')];
    }
}

if (!function_exists('_numinix_seekmodo_fitment_save_state')) {
    function _numinix_seekmodo_fitment_save_state(string $tenant, string $cursor, bool $exists): void
    {
        $value = zen_db_input((string) json_encode(['tenant' => $tenant, 'cursor' => $cursor]));
        $GLOBALS['db']->Execute($exists
            ? 'UPDATE ' . TABLE_CONFIGURATION . " SET configuration_value = '" . $value . "'"
                . " WHERE configuration_key = 'NUMINIX_SEEKMODO_FITMENT_STATE'"
            : 'INSERT INTO ' . TABLE_CONFIGURATION
                . ' (configuration_key, configuration_value, configuration_title,'
                . '  configuration_description, configuration_group_id, sort_order, date_added)'
                . " VALUES ('NUMINIX_SEEKMODO_FITMENT_STATE', '" . $value . "', 'Seekmodo fitment state',"
                . "  'Internal Seekmodo connector state.', 6, 1, NOW())");
    }
}

if (!function_exists('_numinix_seekmodo_fitment_queue')) {
    /**
     * Queue products for upload. After a large import the queue would take
     * days to drain and outgrow its column, so the rest is left to the next
     * full catalog push, which uploads every product anyway.
     *
     * @param int[] $productIds
     */
    function _numinix_seekmodo_fitment_queue(array $productIds): int
    {
        if ($productIds === []) {
            return 0;
        }
        $pending = _numinix_seekmodo_config_json_queue_read('NUMINIX_SEEKMODO_DIRTY_PRODUCTS');
        $productIds = array_values(array_diff($productIds, $pending));
        $room = max(0, 5000 - count($pending));
        if (count($productIds) > $room) {
            if (function_exists('numinix_seekmodo_log_append')) {
                numinix_seekmodo_log_append(date('c') . ' fitment: ' . (count($productIds) - $room)
                    . " changed products wait for the next full catalog push\n");
            }
            $productIds = array_slice($productIds, 0, $room);
        }
        if ($productIds !== []) {
            _numinix_seekmodo_config_json_queue_write(
                'NUMINIX_SEEKMODO_DIRTY_PRODUCTS',
                array_merge($pending, $productIds)
            );
        }
        return count($productIds);
    }
}

if (!function_exists('_numinix_seekmodo_fitment_apply')) {
    /**
     * Write one page of changes to the local copy.
     *
     * @param array<int,mixed> $rows
     * @return int Products queued for upload.
     */
    function _numinix_seekmodo_fitment_apply(array $rows): int
    {
        $wanted = [];
        foreach ($rows as $row) {
            $pid = is_array($row) ? (int) ($row['product_id'] ?? 0) : 0;
            if ($pid > 0) {
                $wanted[$pid][(int) ($row['seekmodo_vehicle_id'] ?? 0)] = empty($row['deleted']);
            }
        }
        if ($wanted === []) {
            return 0;
        }
        $table = numinix_seekmodo_fitment_table();
        $have = [];
        $res = $GLOBALS['db']->Execute(
            'SELECT product_id, seekmodo_vehicle_id FROM ' . $table
            . ' WHERE product_id IN (' . implode(',', array_keys($wanted)) . ')'
        );
        while (!$res->EOF) {
            $have[(int) $res->fields['product_id']][(int) $res->fields['seekmodo_vehicle_id']] = true;
            $res->MoveNext();
        }
        // The last second is read again on every run, so most rows are known.
        $add = [];
        $remove = [];
        $changed = [];
        foreach ($wanted as $pid => $vehicles) {
            foreach ($vehicles as $vid => $fits) {
                if ($fits === isset($have[$pid][$vid])) {
                    continue;
                }
                $changed[$pid] = $pid;
                if ($fits) {
                    $add[] = '(' . $pid . ', ' . $vid . ')';
                } else {
                    $remove[] = '(product_id = ' . $pid . ' AND seekmodo_vehicle_id = ' . $vid . ')';
                }
            }
        }
        // Queued first: if this run stops here, the next one sees the same
        // changes again instead of losing them.
        $queued = _numinix_seekmodo_fitment_queue(array_values($changed));
        if ($add !== []) {
            $GLOBALS['db']->Execute(
                'INSERT IGNORE INTO ' . $table . ' (product_id, seekmodo_vehicle_id) VALUES ' . implode(', ', $add)
            );
        }
        foreach (array_chunk($remove, 200) as $chunk) {
            $GLOBALS['db']->Execute('DELETE FROM ' . $table . ' WHERE ' . implode(' OR ', $chunk));
        }
        return $queued;
    }
}

if (!function_exists('numinix_seekmodo_fitment_sync')) {
    /**
     * Fetch the changes since the last run.
     *
     * @return array{ok:bool, rows:int, queued:int, error?:string}
     */
    function numinix_seekmodo_fitment_sync(): array
    {
        $out = ['ok' => true, 'rows' => 0, 'queued' => 0];
        $config = function_exists('numinix_seekmodo_ui_config') ? numinix_seekmodo_ui_config('fitment') : [];
        $tenant = numinix_seekmodo_fitment_tenant();
        if (empty($config['enabled']) || $tenant === '' || !isset($GLOBALS['db']) || !is_object($GLOBALS['db'])) {
            return $out;
        }

        $table = numinix_seekmodo_fitment_table();
        $state = numinix_seekmodo_fitment_state();
        if ($state === null) {
            // No charset: a latin1 store must not trip on utf8mb4.
            $GLOBALS['db']->Execute(
                'CREATE TABLE IF NOT EXISTS ' . $table . ' (
                    product_id INT UNSIGNED NOT NULL,
                    seekmodo_vehicle_id INT UNSIGNED NOT NULL,
                    PRIMARY KEY (product_id, seekmodo_vehicle_id)
                )'
            );
        }
        if ($state === null || $state['tenant'] !== $tenant) {
            // Another account's rows and position say nothing about this one.
            $old = [];
            $res = $GLOBALS['db']->Execute('SELECT DISTINCT product_id FROM ' . $table);
            while (!$res->EOF) {
                $old[] = (int) $res->fields['product_id'];
                $res->MoveNext();
            }
            $out['queued'] += _numinix_seekmodo_fitment_queue($old);
            $GLOBALS['db']->Execute('DELETE FROM ' . $table);
            _numinix_seekmodo_fitment_save_state($tenant, '', $state !== null);
            $state = ['tenant' => $tenant, 'cursor' => ''];
        }

        $cursor = $state['cursor'];
        for ($page = 0; $page < 200; $page++) {
            $args = [
                'limit' => 1000,
                'updated_since' => $cursor !== '' ? explode('|', $cursor)[0] : '1970-01-01T00:00:00Z',
            ];
            if ($cursor !== '') {
                $args['cursor'] = $cursor;
            }
            $resp = numinix_seekmodo_tool('fitment.assignments.changes', $args, 15000);
            if (!is_array($resp) || !isset($resp['rows']) || !is_array($resp['rows'])) {
                // The position stays put, so the next run continues here.
                $out['ok'] = false;
                $out['error'] = 'gateway_failure';
                return $out;
            }
            $out['queued'] += _numinix_seekmodo_fitment_apply($resp['rows']);
            $out['rows'] += count($resp['rows']);

            $more = !empty($resp['has_more']) && !empty($resp['next_cursor']);
            $last = end($resp['rows']);
            if ($more) {
                $next = (string) $resp['next_cursor'];
            } elseif (is_array($last) && !empty($last['updated_at'])) {
                // The last page has no cursor. Start the next run at its
                // final second, because more rows may land in that second.
                $next = $last['updated_at'] . '|0|0';
            } else {
                $next = $cursor;
            }
            if ($next !== $cursor) {
                $cursor = $next;
                _numinix_seekmodo_fitment_save_state($tenant, $cursor, true);
            }
            if (!$more) {
                break;
            }
        }
        return $out;
    }
}

if (!function_exists('numinix_seekmodo_fitment_stamp')) {
    /**
     * Add `fits_vehicles` and `universal_fit` to products about to be
     * uploaded. Products that already carry vehicles keep them.
     *
     * Runs while the picker is switched off too. Otherwise products uploaded
     * in the meantime would lose their vehicles, and switching it back on
     * would not bring them back.
     *
     * @param array<int,array<string,mixed>> $documents
     * @return array<int,array<string,mixed>>
     */
    function numinix_seekmodo_fitment_stamp(array $documents): array
    {
        $ids = [];
        foreach ($documents as $i => $doc) {
            $pid = is_array($doc) && !isset($doc['fits_vehicles']) ? (int) ($doc['products_id'] ?? $doc['id'] ?? 0) : 0;
            if ($pid > 0) {
                $ids[$i] = $pid;
            }
        }
        if ($ids === []) {
            return $documents;
        }
        $state = numinix_seekmodo_fitment_state();
        if ($state === null || $state['tenant'] !== numinix_seekmodo_fitment_tenant()) {
            return $documents;
        }
        $fits = [];
        foreach (array_chunk(array_unique($ids), 1000) as $chunk) {
            $res = $GLOBALS['db']->Execute(
                'SELECT product_id, seekmodo_vehicle_id FROM ' . numinix_seekmodo_fitment_table()
                . ' WHERE product_id IN (' . implode(',', $chunk) . ')'
            );
            while (!$res->EOF) {
                $fits[(int) $res->fields['product_id']][] = (int) $res->fields['seekmodo_vehicle_id'];
                $res->MoveNext();
            }
        }
        foreach ($ids as $i => $pid) {
            $vehicles = $fits[$pid] ?? [];
            $documents[$i]['fits_vehicles'] = array_values(array_diff($vehicles, [0]));
            $documents[$i]['universal_fit'] = in_array(0, $vehicles, true);
        }
        return $documents;
    }
}
