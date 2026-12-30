<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Check Generator manager: remotely created check (demand draft)
 * printing support, deposit/clear tracking and audit.
 *
 * SECURITY RULE: customer routing/account numbers are NEVER accepted by
 * this class, never stored in any table, never written to audit/order
 * history and never logged. They exist only in the single print request
 * that renders the PDF (see the admin page). Draft rows keep payee,
 * amount, customer name, status and tracking dates only - not even a
 * last-4.
 *
 * @license GNU General Public License v2.0
 */
class ZenxRemoteCheckManager
{
    public const VERSION = 'v1.0.14';

    public static function tables(): array
    {
        $p = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        return [
            'drafts' => $p . 'zenx_check_drafts',
            'settings' => $p . 'zenx_remote_check_settings',
            'audit' => $p . 'zenx_remote_check_audit',
            'clients' => $p . 'zenx_check_clients',
            'banks' => $p . 'zenx_check_banks',
            'payees' => $p . 'zenx_check_payees',
            'recurring' => $p . 'zenx_check_recurring',
            'saved' => $p . 'zenx_check_saved',
        ];
    }

    public static function defaults(): array
    {
        return [
            'enabled' => '1',
            'payee_name' => '',               // blank = Check Payment payee / store name
            'indemnification_text' => 'Payment authorized by account holder. '
                . 'Indemnification agreement provided by payee.',
            'signature_text' => 'Authorized by account holder - no signature required',
            'check_style' => 'voucher_top',   // voucher_top|voucher_middle|voucher_bottom|three_per_page
            'align_x' => '0',                 // hundredths of an inch, whole check face
            'align_y' => '0',
            'micr_align_x' => '0',            // extra MICR-line offset, hundredths
            'micr_align_y' => '0',
            'micr_font_size' => '12',
            'print_customer_address' => '1',
            'print_bank_name' => '1',
            'require_confirmations' => '1',   // authorization + voided check + amount ticks
            'awaiting_status_id' => '0',      // 0 = find awaiting_status_name
            'awaiting_status_name' => 'Awaiting Check Payment',
            'release_status_id' => '0',       // 0 = find release_status_name (on cleared)
            'release_status_name' => 'Processing',
            'order_memo_template' => 'Order #{order_id}',
            'queue_limit' => '100',           // awaiting orders shown in Queue
            'drafts_limit' => '200',          // drafts shown in Tracking
            'audit_limit' => '200',           // audit rows shown
            'recurring_frequencies' => 'weekly,biweekly,monthly,quarterly,yearly',
            'recurring_default_frequency' => 'monthly',
            'deposit_channels' => '',         // comma list; blank = free text
            'release_on_clear' => '1',        // move awaiting order to Processing when cleared
            'expected_clear_days' => '5',
            'returned_fee' => '35.00',
            'next_draft_number' => '1001',
            'alert_banner_enabled' => '1',    // awaiting-check banner on Orders page
            'alert_snooze_days' => '5,10,15,20,25', // Remind-me-in choices (days)
        ];
    }

    public static function ensureSchema(): void
    {
        global $db;
        // v1.0.9 rename migration: zenx_check_composer_* -> zenx_remote_check_*
        $p = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        foreach (['settings', 'audit'] as $suffix) {
            $oldT = $p . 'zenx_check_composer_' . $suffix;
            $newT = $p . 'zenx_remote_check_' . $suffix;
            $has = static function ($name) use ($db) {
                $r = $db->Execute("SHOW TABLES LIKE '" . zen_db_input($name) . "'");
                return !$r->EOF;
            };
            if ($has($oldT) && !$has($newT)) {
                $db->Execute("RENAME TABLE " . $oldT . " TO " . $newT);
            }
        }
        $t = self::tables();
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $t['drafts'] . " (
            draft_id INT(11) NOT NULL AUTO_INCREMENT,
            draft_number INT(11) NOT NULL DEFAULT 0,
            orders_id INT(11) NOT NULL DEFAULT 0,
            customers_id INT(11) NOT NULL DEFAULT 0,
            customer_name VARCHAR(128) NOT NULL DEFAULT '',
            payee_name VARCHAR(128) NOT NULL DEFAULT '',
            amount DECIMAL(15,2) NOT NULL DEFAULT 0,
            memo VARCHAR(191) NOT NULL DEFAULT '',
            status VARCHAR(12) NOT NULL DEFAULT 'printed',
            printed_by VARCHAR(100) NOT NULL DEFAULT '',
            printed_at DATETIME DEFAULT NULL,
            deposited_by VARCHAR(100) NOT NULL DEFAULT '',
            deposited_at DATETIME DEFAULT NULL,
            deposit_channel VARCHAR(64) NOT NULL DEFAULT '',
            expected_clear_date DATE DEFAULT NULL,
            cleared_by VARCHAR(100) NOT NULL DEFAULT '',
            cleared_at DATETIME DEFAULT NULL,
            returned_by VARCHAR(100) NOT NULL DEFAULT '',
            returned_at DATETIME DEFAULT NULL,
            return_reason VARCHAR(191) NOT NULL DEFAULT '',
            return_fee DECIMAL(10,2) NOT NULL DEFAULT 0,
            voided_by VARCHAR(100) NOT NULL DEFAULT '',
            voided_at DATETIME DEFAULT NULL,
            void_reason VARCHAR(191) NOT NULL DEFAULT '',
            date_added DATETIME NOT NULL,
            last_modified DATETIME DEFAULT NULL,
            PRIMARY KEY (draft_id),
            UNIQUE KEY draft_number (draft_number),
            KEY orders_id (orders_id),
            KEY status (status)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $t['settings'] . " (
            setting_key VARCHAR(100) NOT NULL,
            setting_value TEXT,
            PRIMARY KEY (setting_key)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $t['audit'] . " (
            audit_id INT(11) NOT NULL AUTO_INCREMENT,
            admin_name VARCHAR(100) NOT NULL DEFAULT '',
            action VARCHAR(50) NOT NULL DEFAULT '',
            orders_id INT(11) NOT NULL DEFAULT 0,
            draft_id INT(11) NOT NULL DEFAULT 0,
            detail VARCHAR(255) NOT NULL DEFAULT '',
            date_added DATETIME NOT NULL,
            PRIMARY KEY (audit_id),
            KEY orders_id (orders_id),
            KEY date_added (date_added)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        // Saved parties. Deliberately NO routing/account columns anywhere:
        // clients = who the draft is drawn on (name/address only),
        // banks = bank NAMES only, payees = who it is payable to.
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $t['clients'] . " (
            client_id INT(11) NOT NULL AUTO_INCREMENT,
            name VARCHAR(128) NOT NULL DEFAULT '',
            company VARCHAR(128) NOT NULL DEFAULT '',
            address VARCHAR(191) NOT NULL DEFAULT '',
            city VARCHAR(96) NOT NULL DEFAULT '',
            state VARCHAR(64) NOT NULL DEFAULT '',
            postcode VARCHAR(32) NOT NULL DEFAULT '',
            email VARCHAR(128) NOT NULL DEFAULT '',
            phone VARCHAR(48) NOT NULL DEFAULT '',
            notes VARCHAR(255) NOT NULL DEFAULT '',
            date_added DATETIME NOT NULL,
            last_modified DATETIME DEFAULT NULL,
            PRIMARY KEY (client_id), KEY name (name)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $t['banks'] . " (
            bank_id INT(11) NOT NULL AUTO_INCREMENT,
            name VARCHAR(128) NOT NULL DEFAULT '',
            address VARCHAR(191) NOT NULL DEFAULT '',
            city VARCHAR(96) NOT NULL DEFAULT '',
            state VARCHAR(64) NOT NULL DEFAULT '',
            postcode VARCHAR(32) NOT NULL DEFAULT '',
            phone VARCHAR(48) NOT NULL DEFAULT '',
            notes VARCHAR(255) NOT NULL DEFAULT '',
            date_added DATETIME NOT NULL,
            last_modified DATETIME DEFAULT NULL,
            PRIMARY KEY (bank_id), KEY name (name)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $t['payees'] . " (
            payee_id INT(11) NOT NULL AUTO_INCREMENT,
            name VARCHAR(128) NOT NULL DEFAULT '',
            address VARCHAR(191) NOT NULL DEFAULT '',
            city VARCHAR(96) NOT NULL DEFAULT '',
            state VARCHAR(64) NOT NULL DEFAULT '',
            postcode VARCHAR(32) NOT NULL DEFAULT '',
            default_memo VARCHAR(191) NOT NULL DEFAULT '',
            notes VARCHAR(255) NOT NULL DEFAULT '',
            date_added DATETIME NOT NULL,
            last_modified DATETIME DEFAULT NULL,
            PRIMARY KEY (payee_id), KEY name (name)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $t['recurring'] . " (
            recurring_id INT(11) NOT NULL AUTO_INCREMENT,
            client_name VARCHAR(128) NOT NULL DEFAULT '',
            customer_address VARCHAR(255) NOT NULL DEFAULT '',
            payee_name VARCHAR(128) NOT NULL DEFAULT '',
            bank_name VARCHAR(128) NOT NULL DEFAULT '',
            amount DECIMAL(15,2) NOT NULL DEFAULT 0,
            memo VARCHAR(191) NOT NULL DEFAULT '',
            frequency VARCHAR(16) NOT NULL DEFAULT 'monthly',
            next_due DATE DEFAULT NULL,
            end_date DATE DEFAULT NULL,
            active TINYINT(1) NOT NULL DEFAULT 1,
            last_printed_at DATETIME DEFAULT NULL,
            occurrences_printed INT(11) NOT NULL DEFAULT 0,
            notes VARCHAR(255) NOT NULL DEFAULT '',
            date_added DATETIME NOT NULL,
            last_modified DATETIME DEFAULT NULL,
            PRIMARY KEY (recurring_id), KEY active_due (active, next_due)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        // Paused (saved) print forms for interruptions: form fields only.
        // Deliberately NO routing/account/fraction/check-number columns - bank numbers
        // are retyped from the voided check when the draft is resumed.
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $t['saved'] . " (
            saved_id INT(11) NOT NULL AUTO_INCREMENT,
            orders_id INT(11) NOT NULL DEFAULT 0,
            recurring_id INT(11) NOT NULL DEFAULT 0,
            customer_name VARCHAR(128) NOT NULL DEFAULT '',
            customer_address VARCHAR(255) NOT NULL DEFAULT '',
            customer_city VARCHAR(96) NOT NULL DEFAULT '',
            customer_state VARCHAR(64) NOT NULL DEFAULT '',
            customer_postcode VARCHAR(32) NOT NULL DEFAULT '',
            customer_phone VARCHAR(48) NOT NULL DEFAULT '',
            payee_name VARCHAR(128) NOT NULL DEFAULT '',
            amount DECIMAL(15,2) NOT NULL DEFAULT 0,
            memo VARCHAR(191) NOT NULL DEFAULT '',
            bank_name VARCHAR(128) NOT NULL DEFAULT '',
            bank_address VARCHAR(191) NOT NULL DEFAULT '',
            bank_city VARCHAR(96) NOT NULL DEFAULT '',
            bank_state VARCHAR(64) NOT NULL DEFAULT '',
            bank_postcode VARCHAR(32) NOT NULL DEFAULT '',
            bank_phone VARCHAR(48) NOT NULL DEFAULT '',
            signature_text VARCHAR(191) NOT NULL DEFAULT '',
            indemnification_text VARCHAR(255) NOT NULL DEFAULT '',
            draft_date VARCHAR(16) NOT NULL DEFAULT '',
            saved_by VARCHAR(100) NOT NULL DEFAULT '',
            date_added DATETIME NOT NULL,
            last_modified DATETIME DEFAULT NULL,
            PRIMARY KEY (saved_id), KEY orders_id (orders_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        // v1.0.6 field-match columns on existing installs.
        $addCols = [
            'banks' => [
                'address' => "VARCHAR(191) NOT NULL DEFAULT ''",
                'postcode' => "VARCHAR(32) NOT NULL DEFAULT ''",
                'phone' => "VARCHAR(48) NOT NULL DEFAULT ''",
            ],
            'saved' => [
                'customer_city' => "VARCHAR(96) NOT NULL DEFAULT ''",
                'customer_state' => "VARCHAR(64) NOT NULL DEFAULT ''",
                'customer_postcode' => "VARCHAR(32) NOT NULL DEFAULT ''",
                'customer_phone' => "VARCHAR(48) NOT NULL DEFAULT ''",
                'bank_address' => "VARCHAR(191) NOT NULL DEFAULT ''",
                'bank_city' => "VARCHAR(96) NOT NULL DEFAULT ''",
                'bank_state' => "VARCHAR(64) NOT NULL DEFAULT ''",
                'bank_postcode' => "VARCHAR(32) NOT NULL DEFAULT ''",
                'bank_phone' => "VARCHAR(48) NOT NULL DEFAULT ''",
                'signature_text' => "VARCHAR(191) NOT NULL DEFAULT ''",
                'indemnification_text' => "VARCHAR(255) NOT NULL DEFAULT ''",
            ],
        ];
        foreach ($addCols as $kind => $cols) {
            $existing = [];
            $r = $db->Execute("SHOW COLUMNS FROM " . $t[$kind]);
            while (!$r->EOF) { $existing[] = (string)$r->fields['Field']; $r->MoveNext(); }
            foreach ($cols as $col => $def) {
                if (!in_array($col, $existing, true)) {
                    $db->Execute("ALTER TABLE " . $t[$kind] . " ADD COLUMN " . $col . " " . $def);
                }
            }
        }
        foreach (self::defaults() as $k => $v) {
            $db->Execute("INSERT IGNORE INTO " . $t['settings']
                . " (setting_key, setting_value) VALUES ('" . zen_db_input($k) . "', '"
                . zen_db_input($v) . "')");
        }
    }

    public static function settings(): array
    {
        global $db;
        $out = self::defaults();
        try {
            $r = $db->Execute("SELECT setting_key, setting_value FROM " . self::tables()['settings']);
            while (!$r->EOF) {
                $out[(string)$r->fields['setting_key']] = (string)$r->fields['setting_value'];
                $r->MoveNext();
            }
        } catch (Throwable $e) {
        }
        return $out;
    }

    public static function saveSettings(array $values): void
    {
        global $db;
        foreach (self::defaults() as $k => $def) {
            if (!array_key_exists($k, $values)) continue;
            $v = trim((string)$values[$k]);
            if ($k === 'check_style'
                && !in_array($v, ['voucher_top', 'voucher_middle', 'voucher_bottom', 'three_per_page'], true)) {
                $v = 'voucher_top';
            }
            if (in_array($k, ['align_x', 'align_y', 'micr_align_x', 'micr_align_y'], true)) {
                $v = (string)max(-100, min(100, (int)$v));
            }
            if ($k === 'micr_font_size') $v = (string)max(8, min(16, (int)$v));
            if ($k === 'expected_clear_days') $v = (string)max(0, min(30, (int)$v));
            if ($k === 'next_draft_number') $v = (string)max(1, (int)$v);
            if ($k === 'alert_banner_enabled') $v = ($v === '1') ? '1' : '0';
            if ($k === 'alert_snooze_days') $v = implode(',', self::snoozeDayChoices($v));
            if ($k === 'returned_fee') $v = number_format(max(0, (float)$v), 2, '.', '');
            if (in_array($k, ['queue_limit', 'drafts_limit', 'audit_limit'], true)) {
                $v = (string)max(1, min(5000, (int)$v));
            }
            if ($k === 'awaiting_status_name' || $k === 'release_status_name') {
                $v = substr($v, 0, 64);
                if ($v === '') $v = $def;
            }
            if ($k === 'order_memo_template') $v = substr($v, 0, 191);
            if ($k === 'recurring_frequencies') {
                $v = implode(',', self::recurringFrequencyChoices($v));
            }
            if ($k === 'recurring_default_frequency') {
                $choices = self::recurringFrequencyChoices(
                    (string)($values['recurring_frequencies'] ?? self::settings()['recurring_frequencies'] ?? ''));
                if (!in_array($v, $choices, true)) $v = $choices[0] ?? 'monthly';
            }
            if ($k === 'deposit_channels') $v = implode(',', self::depositChannels($v));
            $db->Execute("INSERT INTO " . self::tables()['settings']
                . " (setting_key, setting_value) VALUES ('" . zen_db_input($k) . "', '"
                . zen_db_input($v) . "') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        }
    }

    /** Parse a comma list of snooze day choices: positive whole days,
     *  capped at 365, de-duplicated, sorted, at most 10 choices.
     *  Empty/invalid input falls back to the default 5,10,15,20,25. */
    public static function snoozeDayChoices($raw = null): array
    {
        if ($raw === null) {
            $s = self::settings();
            $raw = (string)($s['alert_snooze_days'] ?? '');
        }
        $days = [];
        foreach (explode(',', (string)$raw) as $part) {
            $part = trim($part);
            if ($part === '' || !ctype_digit($part)) continue;
            $d = (int)$part;
            if ($d >= 1 && $d <= 365) $days[$d] = $d;
        }
        $days = array_values($days);
        sort($days);
        $days = array_slice($days, 0, 10);
        return $days !== [] ? $days : [5, 10, 15, 20, 25];
    }

    /** Status name from settings, falling back to the general default. */
    public static function statusName(array $s, string $key): string
    {
        $v = trim((string)($s[$key] ?? ''));
        if ($v !== '') return $v;
        $d = self::defaults();
        return (string)($d[$key] ?? '');
    }

    public static function awaitingStatusId(array $s): int
    {
        return self::statusIdByName(self::statusName($s, 'awaiting_status_name'),
            (int)($s['awaiting_status_id'] ?? 0));
    }

    public static function releaseStatusId(array $s): int
    {
        return self::statusIdByName(self::statusName($s, 'release_status_name'),
            (int)($s['release_status_id'] ?? 0));
    }

    /** Memo prefill for an order draft, from order_memo_template. */
    public static function orderMemo(int $ordersId, ?array $s = null): string
    {
        if ($s === null) $s = self::settings();
        $tpl = (string)($s['order_memo_template'] ?? 'Order #{order_id}');
        return str_replace('{order_id}', (string)$ordersId, $tpl);
    }

    /** Recurring frequencies offered, from the setting. Only known
     *  interval names are accepted; empty/invalid falls back to all. */
    public static function recurringFrequencyChoices($raw = null): array
    {
        if ($raw === null) {
            $s = self::settings();
            $raw = (string)($s['recurring_frequencies'] ?? '');
        }
        $known = self::frequencies();
        $out = [];
        foreach (explode(',', (string)$raw) as $part) {
            $part = strtolower(trim($part));
            if (isset($known[$part]) && !in_array($part, $out, true)) $out[] = $part;
        }
        return $out !== [] ? $out : array_keys($known);
    }

    public static function defaultFrequency(): string
    {
        $s = self::settings();
        $choices = self::recurringFrequencyChoices();
        $v = strtolower(trim((string)($s['recurring_default_frequency'] ?? 'monthly')));
        return in_array($v, $choices, true) ? $v : ($choices[0] ?? 'monthly');
    }

    /** Deposit channel choices from the setting; [] = free text. */
    public static function depositChannels($raw = null): array
    {
        if ($raw === null) {
            $s = self::settings();
            $raw = (string)($s['deposit_channels'] ?? '');
        }
        $out = [];
        foreach (explode(',', (string)$raw) as $part) {
            $part = trim($part);
            if ($part !== '' && !in_array($part, $out, true)) $out[] = substr($part, 0, 64);
        }
        return $out;
    }

    /** Strip anything that looks like a bank number out of free text. */
    public static function scrub(string $s): string
    {
        $s = preg_replace('/\d[\d\s\-]{5,}\d/', '[number removed]', $s);
        return substr(trim((string)$s), 0, 255);
    }

    /** Phone numbers are contact info, not bank numbers: keep formatting. */
    public static function cleanPhone(string $s): string
    {
        $s = preg_replace('/[^0-9+().\- xX]/', '', trim($s));
        return substr(trim((string)$s), 0, 48);
    }

    public static function audit(string $who, string $action, int $ordersId, int $draftId, string $detail = ''): void
    {
        global $db;
        try {
            $db->Execute("INSERT INTO " . self::tables()['audit']
                . " (admin_name, action, orders_id, draft_id, detail, date_added) VALUES ('"
                . zen_db_input($who) . "', '" . zen_db_input($action) . "', " . $ordersId
                . ", " . $draftId . ", '" . zen_db_input(self::scrub($detail)) . "', NOW())");
        } catch (Throwable $e) {
        }
    }

    // ---------- pure validation / wording (no storage) ----------

    /**
     * Fractional ABA number printed top-right on the check face,
     * e.g. 63-1234/5678. Optional; when typed it must match that shape
     * and its denominator (after the slash) must equal the first four
     * routing digits, which catches a misread voided check. Returns the
     * normalized value, '' when blank, or null when invalid.
     */
    public static function cleanFraction(string $fraction, string $routing = ''): ?string
    {
        $f = preg_replace('/\s+/', '', trim($fraction));
        if ($f === '') return '';
        if (!preg_match('/^\d{1,3}-\d{1,6}\/(\d{4})$/', $f, $m)) return null;
        $r = preg_replace('/\D/', '', $routing);
        if (strlen($r) === 9 && $m[1] !== substr($r, 0, 4)) return null;
        return $f;
    }

    /**
     * Customer check number from the top right of the voided check.
     * Optional; digits only (leading zeros preserved), 1-10 digits.
     * Printed top right and used as the MICR serial so they match.
     * Returns normalized value, '' when blank, or null when invalid.
     */
    public static function cleanCheckNumber(string $checkNumber): ?string
    {
        $n = preg_replace('/[\s\-]/', '', trim($checkNumber));
        if ($n === '') return '';
        if (!preg_match('/^\d{1,10}$/', $n)) return null;
        return $n;
    }

    /** ABA routing checksum. Input digits only expected. */
    public static function validRouting(string $routing): bool
    {
        $r = preg_replace('/\D/', '', $routing);
        if (strlen($r) !== 9) return false;
        $sum = 0;
        $weights = [3, 7, 1, 3, 7, 1, 3, 7, 1];
        for ($i = 0; $i < 9; $i++) $sum += $weights[$i] * (int)$r[$i];
        return $sum % 10 === 0;
    }

    /** US account: 4-17 digits (spaces/dashes tolerated on entry). */
    public static function cleanAccount(string $account): string
    {
        return preg_replace('/[\s\-]/', '', trim($account));
    }

    public static function validAccount(string $account): bool
    {
        $a = self::cleanAccount($account);
        return (bool)preg_match('/^\d{4,17}$/', $a);
    }

    public static function amountWords(int $cents): string
    {
        $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine',
            'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen',
            'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
        $under1000 = static function (int $n) use ($ones, $tens): string {
            $out = '';
            if ($n >= 100) {
                $out .= $ones[intdiv($n, 100)] . ' Hundred';
                $n %= 100;
                if ($n) $out .= ' ';
            }
            if ($n >= 20) {
                $out .= $tens[intdiv($n, 10)];
                if ($n % 10) $out .= '-' . $ones[$n % 10];
            } elseif ($n > 0) {
                $out .= $ones[$n];
            }
            return $out;
        };
        $dollars = intdiv($cents, 100);
        $c = $cents % 100;
        if ($dollars === 0) {
            $words = 'Zero';
        } else {
            $parts = [];
            $scales = [[1000000000, 'Billion'], [1000000, 'Million'], [1000, 'Thousand'], [1, '']];
            foreach ($scales as [$div, $label]) {
                $chunk = intdiv($dollars, $div);
                if ($chunk > 0) {
                    $parts[] = $under1000($chunk) . ($label ? ' ' . $label : '');
                    $dollars %= $div;
                }
            }
            $words = implode(' ', $parts);
        }
        return $words . ' and ' . sprintf('%02d/100', $c);
    }

    // ---------- orders / drafts ----------

    public static function statusIdByName(string $name, int $configured = 0): int
    {
        global $db;
        if ($configured > 0) return $configured;
        try {
            $r = $db->Execute("SELECT orders_status_id FROM " . TABLE_ORDERS_STATUS
                . " WHERE orders_status_name = '" . zen_db_input($name)
                . "' ORDER BY language_id, orders_status_id LIMIT 1");
            return $r->EOF ? 0 : (int)$r->fields['orders_status_id'];
        } catch (Throwable $e) {
            return 0;
        }
    }

    public static function payeeName(array $s): string
    {
        if (trim((string)($s['payee_name'] ?? '')) !== '') return trim((string)$s['payee_name']);
        if (defined('MODULE_PAYMENT_ZENX_CHECK_PAYTO')
            && trim((string)MODULE_PAYMENT_ZENX_CHECK_PAYTO) !== '') {
            return trim((string)MODULE_PAYMENT_ZENX_CHECK_PAYTO);
        }
        return defined('STORE_NAME') ? (string)STORE_NAME : '';
    }

    public static function orderInfo(int $ordersId): ?array
    {
        global $db;
        $r = $db->Execute("SELECT orders_id, customers_id, customers_name, customers_email_address,"
            . " billing_name, billing_company, billing_street_address, billing_suburb, billing_city,"
            . " billing_state, billing_postcode, billing_country, customers_telephone, order_total, orders_status,"
            . " payment_method, payment_module_code, date_purchased FROM " . TABLE_ORDERS
            . " WHERE orders_id = " . $ordersId . " LIMIT 1");
        return $r->EOF ? null : $r->fields;
    }

    /** Orders waiting on a check, newest first, with any live draft joined. */
    public static function awaitingOrders(array $s): array
    {
        global $db;
        $statusId = self::awaitingStatusId($s);
        if ($statusId <= 0) return [];
        $rows = [];
        $r = $db->Execute("SELECT o.orders_id, o.customers_name, o.customers_email_address,"
            . " o.order_total, o.date_purchased, o.payment_method,"
            . " d.draft_id, d.draft_number, d.status AS draft_status, d.printed_at"
            . " FROM " . TABLE_ORDERS . " o"
            . " LEFT JOIN " . self::tables()['drafts'] . " d ON d.orders_id = o.orders_id"
            . " AND d.status IN ('printed','deposited','cleared')"
            . " WHERE o.orders_status = " . $statusId
            . " ORDER BY o.orders_id DESC LIMIT "
            . max(1, min(5000, (int)($s['queue_limit'] ?? 100))));
        while (!$r->EOF) {
            $rows[] = $r->fields;
            $r->MoveNext();
        }
        return $rows;
    }

    public static function drafts(string $filter = 'all', ?int $limit = null): array
    {
        global $db;
        if ($limit === null) {
            $s = self::settings();
            $limit = max(1, min(5000, (int)($s['drafts_limit'] ?? 200)));
        }
        $where = '1=1';
        if (in_array($filter, ['printed', 'deposited', 'cleared', 'returned', 'voided'], true)) {
            $where = "status = '" . $filter . "'";
        } elseif ($filter === 'open') {
            $where = "status IN ('printed','deposited')";
        }
        $rows = [];
        $r = $db->Execute("SELECT * FROM " . self::tables()['drafts']
            . " WHERE " . $where . " ORDER BY draft_id DESC LIMIT " . max(1, $limit));
        while (!$r->EOF) {
            $rows[] = $r->fields;
            $r->MoveNext();
        }
        return $rows;
    }

    public static function draft(int $draftId): ?array
    {
        global $db;
        $r = $db->Execute("SELECT * FROM " . self::tables()['drafts']
            . " WHERE draft_id = " . $draftId . " LIMIT 1");
        return $r->EOF ? null : $r->fields;
    }

    /** Live (non-voided, non-returned) draft for an order, if any. */
    public static function activeDraftForOrder(int $ordersId): ?array
    {
        global $db;
        if ($ordersId <= 0) return null;
        $r = $db->Execute("SELECT * FROM " . self::tables()['drafts']
            . " WHERE orders_id = " . $ordersId
            . " AND status IN ('printed','deposited','cleared')"
            . " ORDER BY draft_id DESC LIMIT 1");
        return $r->EOF ? null : $r->fields;
    }

    public static function counts(array $s): array
    {
        global $db;
        $out = ['awaiting' => 0, 'printed' => 0, 'deposited' => 0, 'cleared' => 0,
            'returned' => 0, 'voided' => 0];
        $statusId = self::awaitingStatusId($s);
        if ($statusId > 0) {
            $r = $db->Execute("SELECT COUNT(*) AS c FROM " . TABLE_ORDERS
                . " WHERE orders_status = " . $statusId);
            $out['awaiting'] = $r->EOF ? 0 : (int)$r->fields['c'];
        }
        $r = $db->Execute("SELECT status, COUNT(*) AS c FROM " . self::tables()['drafts']
            . " GROUP BY status");
        while (!$r->EOF) {
            if (isset($out[$r->fields['status']])) $out[$r->fields['status']] = (int)$r->fields['c'];
            $r->MoveNext();
        }
        return $out;
    }

    /**
     * Claim a draft row BEFORE rendering, so a double submit / second
     * admin cannot print two live drafts for one order. Returns the row.
     * Throws RuntimeException with a staff-readable message on guard hits.
     * Bank numbers are not parameters here on purpose.
     */
    public static function claimDraft(array $data, string $who, bool $reprint, string $reprintReason): array
    {
        global $db;
        $ordersId = (int)($data['orders_id'] ?? 0);
        $active = self::activeDraftForOrder($ordersId);
        if ($active) {
            if (!$reprint) {
                throw new RuntimeException('Order #' . $ordersId . ' already has live draft #'
                    . $active['draft_number'] . ' (' . $active['status'] . ', printed '
                    . $active['printed_at'] . ' by ' . $active['printed_by']
                    . '). Printing again would create a duplicate check. Use the reprint'
                    . ' option only if the first draft was destroyed/voided.');
            }
            if ($active['status'] !== 'printed') {
                throw new RuntimeException('Draft #' . $active['draft_number'] . ' is already '
                    . $active['status'] . ' - it cannot be reprinted. Handle it through'
                    . ' Tracking (return/void) instead.');
            }
            if (trim($reprintReason) === '') {
                throw new RuntimeException('A reprint reason is required (e.g. printer jam,'
                    . ' first copy destroyed).');
            }
            self::transition((int)$active['draft_id'], 'void', $who,
                ['reason' => 'Reprint: ' . $reprintReason]);
        }
        $s = self::settings();
        $next = max(1, (int)$s['next_draft_number']);
        $r = $db->Execute("SELECT COALESCE(MAX(draft_number), 0) AS mx FROM " . self::tables()['drafts']);
        $number = max($next, ($r->EOF ? 0 : (int)$r->fields['mx']) + 1);
        $db->Execute("INSERT INTO " . self::tables()['drafts']
            . " (draft_number, orders_id, customers_id, customer_name, payee_name, amount, memo,"
            . " status, printed_by, printed_at, date_added, last_modified) VALUES ("
            . $number . ", " . $ordersId . ", " . (int)($data['customers_id'] ?? 0) . ", '"
            . zen_db_input(self::scrub((string)($data['customer_name'] ?? ''))) . "', '"
            . zen_db_input((string)($data['payee_name'] ?? '')) . "', "
            . number_format((float)($data['amount'] ?? 0), 2, '.', '') . ", '"
            . zen_db_input(self::scrub((string)($data['memo'] ?? '')))
            . "', 'printed', '" . zen_db_input($who) . "', NOW(), NOW(), NOW())");
        $draftId = (int)$db->insert_ID();
        self::saveSettings(['next_draft_number' => (string)($number + 1)]);
        self::audit($who, $reprint ? 'reprint' : 'print', $ordersId, $draftId,
            'Draft #' . $number . ' $' . number_format((float)($data['amount'] ?? 0), 2)
            . ' to ' . (string)($data['payee_name'] ?? '')
            . ($reprint ? ' - ' . $reprintReason : ''));
        if ($ordersId > 0) {
            self::orderHistory($ordersId, 'Check draft #' . $number . ' printed by ' . $who
                . ' ($' . number_format((float)($data['amount'] ?? 0), 2)
                . '). DO NOT SHIP until the draft is deposited and funds clear.');
        }
        return self::draft($draftId);
    }

    /** Deposit / clear / return / void transitions with order-history notes. */
    public static function transition(int $draftId, string $action, string $who, array $fields = []): array
    {
        global $db;
        $d = self::draft($draftId);
        if (!$d) throw new RuntimeException('Draft not found.');
        $t = self::tables()['drafts'];
        $s = self::settings();
        $ordersId = (int)$d['orders_id'];
        $note = '';
        if ($action === 'deposit') {
            if ($d['status'] !== 'printed') {
                throw new RuntimeException('Only a printed draft can be marked deposited (this one is '
                    . $d['status'] . ').');
            }
            $channel = self::scrub((string)($fields['channel'] ?? ''));
            $days = max(0, (int)$s['expected_clear_days']);
            $expected = date('Y-m-d', strtotime('+' . $days . ' days'));
            $db->Execute("UPDATE " . $t . " SET status = 'deposited', deposited_by = '"
                . zen_db_input($who) . "', deposited_at = NOW(), deposit_channel = '"
                . zen_db_input($channel) . "', expected_clear_date = '" . $expected
                . "', last_modified = NOW() WHERE draft_id = " . $draftId);
            $note = 'Check draft #' . $d['draft_number'] . ' deposited'
                . ($channel !== '' ? ' (' . $channel . ')' : '') . ' by ' . $who
                . '. Expected clear around ' . $expected . ' - do not ship until cleared.';
        } elseif ($action === 'clear') {
            if (!in_array($d['status'], ['printed', 'deposited'], true)) {
                throw new RuntimeException('Only a printed/deposited draft can be marked cleared (this one is '
                    . $d['status'] . ').');
            }
            $db->Execute("UPDATE " . $t . " SET status = 'cleared', cleared_by = '"
                . zen_db_input($who) . "', cleared_at = NOW(), last_modified = NOW()"
                . " WHERE draft_id = " . $draftId);
            $note = 'Check draft #' . $d['draft_number'] . ' funds CLEARED (confirmed by '
                . $who . '). Order may be released.';
            if ($ordersId > 0 && (string)$s['release_on_clear'] === '1') {
                $awaiting = self::awaitingStatusId($s);
                $release = self::releaseStatusId($s);
                $order = self::orderInfo($ordersId);
                if ($order && $awaiting > 0 && $release > 0
                    && (int)$order['orders_status'] === $awaiting) {
                    $db->Execute("UPDATE " . TABLE_ORDERS . " SET orders_status = " . $release
                        . ", last_modified = NOW() WHERE orders_id = " . $ordersId);
                    $note .= ' Order moved to ' . self::statusName($s, 'release_status_name') . '.';
                }
            }
        } elseif ($action === 'return') {
            if (!in_array($d['status'], ['deposited', 'cleared'], true)) {
                throw new RuntimeException('Only a deposited/cleared draft can be marked returned (this one is '
                    . $d['status'] . ').');
            }
            $reason = self::scrub((string)($fields['reason'] ?? ''));
            $fee = max(0, (float)($fields['fee'] ?? $s['returned_fee']));
            $db->Execute("UPDATE " . $t . " SET status = 'returned', returned_by = '"
                . zen_db_input($who) . "', returned_at = NOW(), return_reason = '"
                . zen_db_input($reason) . "', return_fee = " . number_format($fee, 2, '.', '')
                . ", last_modified = NOW() WHERE draft_id = " . $draftId);
            $note = 'Check draft #' . $d['draft_number'] . ' RETURNED by the bank'
                . ($reason !== '' ? ' (' . $reason . ')' : '')
                . '. Returned fee $' . number_format($fee, 2)
                . '. DO NOT SHIP - payment not received.';
            if ($ordersId > 0) {
                $awaiting = self::awaitingStatusId($s);
                $order = self::orderInfo($ordersId);
                if ($order && $awaiting > 0 && (int)$order['orders_status'] !== $awaiting) {
                    $db->Execute("UPDATE " . TABLE_ORDERS . " SET orders_status = " . $awaiting
                        . ", last_modified = NOW() WHERE orders_id = " . $ordersId);
                    $note .= ' Order moved back to ' . self::statusName($s, 'awaiting_status_name') . '.';
                }
            }
        } elseif ($action === 'void') {
            if ($d['status'] !== 'printed') {
                throw new RuntimeException('Only a printed (not deposited) draft can be voided (this one is '
                    . $d['status'] . ').');
            }
            $reason = self::scrub((string)($fields['reason'] ?? ''));
            $db->Execute("UPDATE " . $t . " SET status = 'voided', voided_by = '"
                . zen_db_input($who) . "', voided_at = NOW(), void_reason = '"
                . zen_db_input($reason) . "', last_modified = NOW() WHERE draft_id = " . $draftId);
            $note = 'Check draft #' . $d['draft_number'] . ' voided by ' . $who
                . ($reason !== '' ? ' (' . $reason . ')' : '') . '. Destroy the paper draft.';
        } else {
            throw new RuntimeException('Unknown draft action.');
        }
        self::audit($who, $action, $ordersId, $draftId, $note);
        if ($ordersId > 0 && $note !== '') self::orderHistory($ordersId, $note);
        return self::draft($draftId);
    }

    /** Admin-only order history note (customer_notified = -1 hides it). */
    public static function orderHistory(int $ordersId, string $comment): void
    {
        global $db;
        try {
            $order = self::orderInfo($ordersId);
            $statusId = $order ? (int)$order['orders_status'] : 1;
            $db->Execute("INSERT INTO " . TABLE_ORDERS_STATUS_HISTORY
                . " (orders_id, orders_status_id, date_added, customer_notified, comments) VALUES ("
                . $ordersId . ", " . $statusId . ", NOW(), -1, '"
                . zen_db_input(self::scrub($comment)) . "')");
        } catch (Throwable $e) {
        }
    }

    // ---------- saved parties: clients / banks (names only) / payees ----------

    public static function partyFields(string $kind): array
    {
        switch ($kind) {
            case 'clients':
                return ['name', 'company', 'address', 'city', 'state', 'postcode', 'email', 'phone', 'notes'];
            case 'banks':
                return ['name', 'address', 'city', 'state', 'postcode', 'phone', 'notes']; // contact only, never bank numbers
            case 'payees':
                return ['name', 'address', 'city', 'state', 'postcode', 'default_memo', 'notes'];
            default:
                return [];
        }
    }

    public static function parties(string $kind): array
    {
        global $db;
        if (!self::partyFields($kind)) return [];
        $rows = [];
        $r = $db->Execute("SELECT * FROM " . self::tables()[$kind] . " ORDER BY name, " . rtrim($kind, 's') . "_id");
        while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
        return $rows;
    }

    public static function party(string $kind, int $id): ?array
    {
        global $db;
        if (!self::partyFields($kind) || $id <= 0) return null;
        $r = $db->Execute("SELECT * FROM " . self::tables()[$kind]
            . " WHERE " . rtrim($kind, 's') . "_id = " . $id . " LIMIT 1");
        return $r->EOF ? null : $r->fields;
    }

    /** Save a client/bank/payee. Every field is digit-scrubbed so a bank
     *  number typed into the wrong box can never be stored. */
    public static function saveParty(string $kind, int $id, array $data, string $who): int
    {
        global $db;
        $fields = self::partyFields($kind);
        if (!$fields) throw new RuntimeException('Unknown party type.');
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '') throw new RuntimeException('Name is required.');
        $sets = [];
        foreach ($fields as $f) {
            $val = $f === 'phone' ? self::cleanPhone((string)($data[$f] ?? ''))
                : self::scrub((string)($data[$f] ?? ''));
            $sets[] = $f . " = '" . zen_db_input($val) . "'";
        }
        $table = self::tables()[$kind];
        $idCol = rtrim($kind, 's') . '_id';
        if ($id > 0 && self::party($kind, $id)) {
            $db->Execute("UPDATE " . $table . " SET " . implode(', ', $sets)
                . ", last_modified = NOW() WHERE " . $idCol . " = " . $id);
        } else {
            $cols = implode(', ', $fields);
            $vals = [];
            foreach ($fields as $f) {
                $val = $f === 'phone' ? self::cleanPhone((string)($data[$f] ?? ''))
                    : self::scrub((string)($data[$f] ?? ''));
                $vals[] = "'" . zen_db_input($val) . "'";
            }
            $db->Execute("INSERT INTO " . $table . " (" . $cols . ", date_added, last_modified) VALUES ("
                . implode(', ', $vals) . ", NOW(), NOW())");
            $id = (int)$db->insert_ID();
        }
        self::audit($who, $kind . '_saved', 0, 0, ucfirst(rtrim($kind, 's')) . ': ' . $name);
        return $id;
    }

    public static function deleteParty(string $kind, int $id, string $who): void
    {
        global $db;
        if (!self::partyFields($kind)) return;
        $row = self::party($kind, $id);
        $db->Execute("DELETE FROM " . self::tables()[$kind]
            . " WHERE " . rtrim($kind, 's') . "_id = " . $id);
        self::audit($who, $kind . '_deleted', 0, 0,
            ucfirst(rtrim($kind, 's')) . ': ' . ($row['name'] ?? $id));
    }

    // ---------- recurring draft schedules (print each time, never auto) ----------

    public static function frequencies(): array
    {
        return ['weekly' => '+1 week', 'biweekly' => '+2 weeks', 'monthly' => '+1 month',
            'quarterly' => '+3 months', 'yearly' => '+1 year'];
    }

    public static function recurringList(bool $dueOnly = false): array
    {
        global $db;
        $where = $dueOnly
            ? "WHERE active = 1 AND next_due IS NOT NULL AND next_due <= CURDATE()"
            . " AND (end_date IS NULL OR end_date >= CURDATE())"
            : '';
        $rows = [];
        $r = $db->Execute("SELECT * FROM " . self::tables()['recurring'] . " " . $where
            . " ORDER BY active DESC, next_due, recurring_id");
        while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
        return $rows;
    }

    public static function recurring(int $id): ?array
    {
        global $db;
        if ($id <= 0) return null;
        $r = $db->Execute("SELECT * FROM " . self::tables()['recurring']
            . " WHERE recurring_id = " . $id . " LIMIT 1");
        return $r->EOF ? null : $r->fields;
    }

    public static function saveRecurring(int $id, array $data, string $who): int
    {
        global $db;
        $client = trim((string)($data['client_name'] ?? ''));
        $payee = trim((string)($data['payee_name'] ?? ''));
        $amount = round((float)str_replace([',', '$'], '', (string)($data['amount'] ?? '0')), 2);
        $freq = (string)($data['frequency'] ?? self::defaultFrequency());
        if ($client === '' || $payee === '') throw new RuntimeException('Client and payee are required.');
        if ($amount <= 0) throw new RuntimeException('Recurring amount must be more than $0.');
        if (!in_array($freq, self::recurringFrequencyChoices(), true)) {
            $freq = self::defaultFrequency();
        }
        $next = trim((string)($data['next_due'] ?? ''));
        $nextSql = ($next !== '' && strtotime($next) !== false)
            ? "'" . date('Y-m-d', strtotime($next)) . "'" : 'NULL';
        $end = trim((string)($data['end_date'] ?? ''));
        $endSql = ($end !== '' && strtotime($end) !== false)
            ? "'" . date('Y-m-d', strtotime($end)) . "'" : 'NULL';
        $sets = "client_name = '" . zen_db_input(self::scrub($client)) . "'"
            . ", customer_address = '" . zen_db_input(self::scrub((string)($data['customer_address'] ?? ''))) . "'"
            . ", payee_name = '" . zen_db_input(self::scrub($payee)) . "'"
            . ", bank_name = '" . zen_db_input(self::scrub((string)($data['bank_name'] ?? ''))) . "'"
            . ", amount = " . number_format($amount, 2, '.', '')
            . ", memo = '" . zen_db_input(self::scrub((string)($data['memo'] ?? ''))) . "'"
            . ", frequency = '" . $freq . "', next_due = " . $nextSql
            . ", end_date = " . $endSql
            . ", active = " . (!empty($data['active']) ? 1 : 0)
            . ", notes = '" . zen_db_input(self::scrub((string)($data['notes'] ?? ''))) . "'";
        $table = self::tables()['recurring'];
        if ($id > 0 && self::recurring($id)) {
            $db->Execute("UPDATE " . $table . " SET " . $sets
                . ", last_modified = NOW() WHERE recurring_id = " . $id);
        } else {
            $db->Execute("INSERT INTO " . $table . " SET " . $sets
                . ", date_added = NOW(), last_modified = NOW()");
            $id = (int)$db->insert_ID();
        }
        self::audit($who, 'recurring_saved', 0, 0,
            'Recurring: ' . $client . ' to ' . $payee . ' $' . number_format($amount, 2) . ' ' . $freq);
        return $id;
    }

    public static function deleteRecurring(int $id, string $who): void
    {
        global $db;
        $row = self::recurring($id);
        $db->Execute("DELETE FROM " . self::tables()['recurring'] . " WHERE recurring_id = " . $id);
        self::audit($who, 'recurring_deleted', 0, 0,
            'Recurring: ' . ($row['client_name'] ?? $id));
    }

    /** After a recurring occurrence actually prints: advance next_due. */
    public static function advanceRecurring(int $id, string $who): void
    {
        global $db;
        $row = self::recurring($id);
        if (!$row) return;
        $freq = self::frequencies()[$row['frequency']] ?? '+1 month';
        $base = !empty($row['next_due']) ? strtotime((string)$row['next_due']) : time();
        $next = strtotime($freq, $base);
        // If it was overdue by more than one period, step to the future.
        while ($next !== false && $next < strtotime('today')) {
            $next = strtotime($freq, $next);
        }
        $nextSql = $next ? "'" . date('Y-m-d', $next) . "'" : 'NULL';
        $db->Execute("UPDATE " . self::tables()['recurring']
            . " SET next_due = " . $nextSql . ", last_printed_at = NOW()"
            . ", occurrences_printed = occurrences_printed + 1, last_modified = NOW()"
            . " WHERE recurring_id = " . $id);
        self::audit($who, 'recurring_printed', 0, 0,
            'Recurring occurrence printed: ' . $row['client_name']
            . ', next due ' . ($next ? date('Y-m-d', $next) : 'none'));
    }

    // ---------- paused (saved) print forms ----------
    // Interruption support: save the form, serve the customer, resume
    // later (admin or Store Manager desktop). Bank numbers are never
    // accepted here - routing/account/fraction/check number stay print-time only,
    // and confirmations are not saved either (re-tick on resume).

    public static function savePaused(array $data, string $who, bool $audit = true): array
    {
        global $db;
        self::ensureSchema();
        $savedId = (int)($data['saved_id'] ?? 0);
        $fields = [
            'orders_id' => (int)($data['orders_id'] ?? 0),
            'recurring_id' => (int)($data['recurring_id'] ?? 0),
            'customer_name' => self::scrub((string)($data['customer_name'] ?? '')),
            'customer_address' => substr(trim((string)($data['customer_address'] ?? '')), 0, 255),
            'customer_city' => self::scrub((string)($data['customer_city'] ?? '')),
            'customer_state' => self::scrub((string)($data['customer_state'] ?? '')),
            'customer_postcode' => substr(trim((string)($data['customer_postcode'] ?? '')), 0, 32),
            'customer_phone' => self::cleanPhone((string)($data['customer_phone'] ?? '')),
            'payee_name' => self::scrub((string)($data['payee_name'] ?? '')),
            'amount' => number_format(max(0, (float)str_replace([',', '$'], '',
                (string)($data['amount'] ?? '0'))), 2, '.', ''),
            'memo' => self::scrub((string)($data['memo'] ?? '')),
            'bank_name' => self::scrub((string)($data['bank_name'] ?? '')),
            'bank_address' => self::scrub((string)($data['bank_address'] ?? '')),
            'bank_city' => self::scrub((string)($data['bank_city'] ?? '')),
            'bank_state' => self::scrub((string)($data['bank_state'] ?? '')),
            'bank_postcode' => substr(trim((string)($data['bank_postcode'] ?? '')), 0, 32),
            'bank_phone' => self::cleanPhone((string)($data['bank_phone'] ?? '')),
            'signature_text' => self::scrub((string)($data['signature_text'] ?? '')),
            'indemnification_text' => self::scrub((string)($data['indemnification_text'] ?? '')),
            'draft_date' => substr(trim((string)($data['draft_date'] ?? '')), 0, 16),
        ];
        if ($fields['customer_name'] === '' && $fields['orders_id'] <= 0) {
            throw new RuntimeException('Type the customer name (or open the order) before saving a paused draft.');
        }
        $sets = [];
        foreach ($fields as $k => $v) {
            $sets[] = $k . " = '" . zen_db_input((string)$v) . "'";
        }
        if ($savedId > 0 && self::pausedDraft($savedId)) {
            $db->Execute("UPDATE " . self::tables()['saved'] . " SET "
                . implode(', ', $sets) . ", saved_by = '" . zen_db_input($who)
                . "', last_modified = NOW() WHERE saved_id = " . $savedId);
        } else {
            $db->Execute("INSERT INTO " . self::tables()['saved'] . " SET "
                . implode(', ', $sets) . ", saved_by = '" . zen_db_input($who)
                . "', date_added = NOW()");
            $savedId = (int)$db->insert_ID();
        }
        if ($audit) {
            self::audit($who, 'paused_saved', $fields['orders_id'], 0,
                'Paused draft #' . $savedId . ' saved (no bank numbers)');
        }
        return self::pausedDraft($savedId);
    }

    public static function pausedDrafts(): array
    {
        global $db;
        self::ensureSchema();
        $out = [];
        $r = $db->Execute("SELECT * FROM " . self::tables()['saved']
            . " ORDER BY last_modified DESC, date_added DESC");
        while (!$r->EOF) { $out[] = $r->fields; $r->MoveNext(); }
        return $out;
    }

    public static function pausedDraft(int $savedId): ?array
    {
        global $db;
        if ($savedId <= 0) return null;
        self::ensureSchema();
        $r = $db->Execute("SELECT * FROM " . self::tables()['saved']
            . " WHERE saved_id = " . $savedId);
        return $r->EOF ? null : $r->fields;
    }

    public static function deletePaused(int $savedId, string $who): void
    {
        global $db;
        self::ensureSchema();
        $row = self::pausedDraft($savedId);
        if (!$row) return;
        $db->Execute("DELETE FROM " . self::tables()['saved']
            . " WHERE saved_id = " . $savedId);
        self::audit($who, 'paused_deleted', (int)$row['orders_id'], 0,
            'Paused draft #' . $savedId . ' deleted');
    }
}
