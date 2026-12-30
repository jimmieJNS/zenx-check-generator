<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Check Generator admin: awaiting-check count pill on the orders
 * page, stacked above the Fraud Guard / Order Alerts pills.
 * @license GNU General Public License v2.0
 */
class zcObserverZenxRemoteCheckAdmin extends base
{
    public function __construct()
    {
        $this->attach($this, ['NOTIFY_ADMIN_FOOTER_END']);
    }
    public function updateNotifyAdminFooterEnd(&$callingClass, $notifier)
    {
        if (empty($_SESSION['admin_id'])) return;
        $cmd = (string)($_GET['cmd'] ?? '');
        if ($cmd !== 'orders' && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) !== 'orders.php') return;
        global $db;
        try {
            $r = $db->Execute("SELECT orders_status_id FROM " . TABLE_ORDERS_STATUS
                . " WHERE orders_status_name = 'Awaiting Check Payment'"
                . " ORDER BY language_id, orders_status_id LIMIT 1");
            if ($r->EOF) return;
            $r = $db->Execute("SELECT COUNT(*) AS c FROM " . TABLE_ORDERS
                . " WHERE orders_status = " . (int)$r->fields['orders_status_id']);
            $n = $r->EOF ? 0 : (int)$r->fields['c'];
            if ($n <= 0) return;
            $url = zen_href_link('zenx_remote_check', 'tab=queue');
            echo '<div style="position:fixed;right:16px;bottom:120px;z-index:9999;background:#027a48;color:#fff;'
                . 'padding:10px 14px;border-radius:999px;font-weight:700;box-shadow:0 4px 16px rgba(0,0,0,.35)">'
                . '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" style="color:#fff;text-decoration:none">'
                . 'Check Generator: ' . $n . ' awaiting check' . ($n === 1 ? '' : 's') . '</a></div>';
        } catch (Throwable $e) {
        }
    }
}
