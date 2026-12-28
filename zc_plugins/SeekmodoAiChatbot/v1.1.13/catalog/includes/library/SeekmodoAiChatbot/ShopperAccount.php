<?php
declare(strict_types=1);

namespace SeekmodoAiChatbot;

/**
 * The customer account the shopper has signed in to.
 *
 * Read from the store session, never from the request.
 */
final class ShopperAccount
{
    /**
     * A guest checkout is not a signed-in account.
     *
     * @return array{customers_id: int, email: string, first_name: string, last_name: string}|null
     */
    public static function current(): ?array
    {
        global $db;

        $customersId = (int) ($_SESSION['customer_id'] ?? 0);
        if ($customersId < 1
            || !empty($_SESSION['COWOA'])
            || (defined('CHECKOUT_ONE_GUEST_CUSTOMER_ID') && $customersId === (int) CHECKOUT_ONE_GUEST_CUSTOMER_ID)
            || (function_exists('zen_in_guest_checkout') && zen_in_guest_checkout())
            || !isset($db) || !is_object($db) || !defined('TABLE_CUSTOMERS')
        ) {
            return null;
        }
        $row = $db->Execute(
            'SELECT * FROM ' . TABLE_CUSTOMERS . ' WHERE customers_id = ' . $customersId . ' LIMIT 1'
        );
        $email = ($row && !$row->EOF) ? strtolower(trim((string) $row->fields['customers_email_address'])) : '';
        if ($email === '' || !empty($row->fields['COWOA_account'])) {
            return null;
        }

        return [
            'customers_id' => $customersId,
            'email' => $email,
            'first_name' => trim((string) $row->fields['customers_firstname']),
            'last_name' => trim((string) ($row->fields['customers_lastname'] ?? '')),
        ];
    }
}
