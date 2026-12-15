<?php
/**
 * Module:      bank_info.db.php
 * Description: Lazy-create and fetch the payment bank info stored in the DB.
 *
 * Seoul Cup: bank transfer details (bank name, account number, recipient)
 * and the PayPal link offered to international entries are stored in the
 * `payment_bank_info` table rather than in language decode files, so no
 * account or payment-link details are committed to the repo.
 * The table is created on first use if missing (self-healing), and values
 * are seeded by the Ansible bcoem-seed role from the bcoem-secrets env.
 *
 * Seoul-cup customization - not upstream.
 */

if (!function_exists("get_payment_bank_info")) {

    function bank_info_table_ready($database) {
        // Cached per-request
        static $ready = NULL;
        static $checked = FALSE;
        if ($checked) return $ready;
        $checked = TRUE;
        $ready = check_setup("payment_bank_info", $database);
        return $ready;
    }

    function bank_info_ensure_table() {
        global $db_conn, $prefix, $database;
        if (bank_info_table_ready($database)) return TRUE;

        $sql = sprintf("CREATE TABLE IF NOT EXISTS `%s` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `bank_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
            `account_number` varchar(60) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
            `account_holder` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
            `paypal_url` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
            `updated` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",
        $prefix."payment_bank_info");

        $db_conn->rawQuery($sql);
        return check_setup("payment_bank_info", $database);
    }

    /**
     * Adds the paypal_url column to a table created before it existed.
     * CREATE TABLE IF NOT EXISTS above is a no-op on an existing install, so
     * the column has to be added separately. Cached per request: the check
     * reads information_schema, and the pay page renders the block twice.
     */
    function bank_info_ensure_paypal_column() {
        global $db_conn, $prefix;

        static $ready = NULL;
        if ($ready !== NULL) return $ready;

        if (!check_update("paypal_url", $prefix."payment_bank_info")) {
            $sql = sprintf("ALTER TABLE `%s` ADD COLUMN `paypal_url` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `account_holder`",
                $prefix."payment_bank_info");
            $db_conn->rawQuery($sql);
        }

        $ready = check_update("paypal_url", $prefix."payment_bank_info");
        return $ready;
    }

    /**
     * Returns assoc array (bank_name, account_number, account_holder,
     * paypal_url) or NULL.
     */
    function get_payment_bank_info() {
        global $db_conn, $prefix, $database;

        if (!bank_info_table_ready($database)) {
            if (!bank_info_ensure_table()) return NULL;
        }

        // Best effort: installs whose table predates the column just get no
        // PayPal note rather than a broken pay page.
        bank_info_ensure_paypal_column();

        $db_conn->orderBy("id", "ASC");
        $row = $db_conn->getOne($prefix."payment_bank_info");
        if ($db_conn->count > 0) return $row;
        return NULL;
    }

    /**
     * Builds the translated bank-transfer instruction block, overlaying the
     * DB-stored details when present. Falls back to the plain decode when
     * the table/values are not (yet) configured.
     */
    function payment_bank_transfer_text() {
        global $pay_text_015, $label_bank, $label_account_number, $label_account_holder,
               $pay_text_bank_name_match_note, $pay_text_bank_transfer_note,
               $pay_text_paypal_intl_note;

        $bank = get_payment_bank_info();

        // Trailing notes (translated), in order: the sender-name warning first,
        // then the processing-time note. Each is omitted when the active
        // language does not define it.
        $notes = "";
        if (isset($pay_text_bank_name_match_note) && $pay_text_bank_name_match_note !== "")
            $notes .= "<p>".$pay_text_bank_name_match_note."</p>";
        if (isset($pay_text_bank_transfer_note) && $pay_text_bank_transfer_note !== "")
            $notes .= "<p>".$pay_text_bank_transfer_note."</p>";

        // The PayPal alternative for international entries, rendered only once
        // the link has been stored in the DB (it is never committed to the
        // repo), so an unset link simply leaves the note out.
        if (!empty($bank['paypal_url']) && isset($pay_text_paypal_intl_note) && $pay_text_paypal_intl_note !== "") {
            $paypal_url = htmlspecialchars($bank['paypal_url']);
            $notes .= sprintf("<p>%s <a href=\"%s\" target=\"_blank\" rel=\"noopener noreferrer\">%s</a></p>",
                              $pay_text_paypal_intl_note, $paypal_url, $paypal_url);
        }

        if (empty($bank) || (empty($bank['bank_name']) && empty($bank['account_number']))) {
            // Not configured yet: show the plain decode sentence.
            return $pay_text_015.$notes;
        }

        $html  = $pay_text_015;
        $html .= "<ul>";
        if (!empty($bank['bank_name']))      $html .= "<li>".htmlspecialchars($label_bank).": ".htmlspecialchars($bank['bank_name'])."</li>";
        if (!empty($bank['account_number'])) $html .= "<li>".htmlspecialchars($label_account_number).": ".htmlspecialchars($bank['account_number'])."</li>";
        if (!empty($bank['account_holder'])) $html .= "<li>".htmlspecialchars($label_account_holder).": ".htmlspecialchars($bank['account_holder'])."</li>";
        $html .= "</ul>";
        $html .= $notes;

        return $html;
    }

}
?>
