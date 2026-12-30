<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Check Generator admin: awaiting-check inline banner on the orders page
 * with an X Remind me next time dismiss (page view only).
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
            echo '<div id="zenx-check-alert" role="alert" style="background:#027a48;color:#fff;'
                . 'padding:10px 14px;border-radius:8px;font-weight:700;margin:10px 0;'
                . 'display:flex;gap:12px;align-items:center;justify-content:space-between;flex-wrap:wrap">'
                . '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" style="color:#fff;text-decoration:none">'
                . 'Check Generator: ' . $n . ' awaiting check' . ($n === 1 ? '' : 's') . '</a>'
                . '<button type="button" title="Remind me next time" aria-label="Dismiss, remind me next time"'
                . ' onclick="document.getElementById(\'zenx-check-alert\').style.display=\'none\'"'
                . ' style="background:transparent;border:1px solid rgba(255,255,255,.7);color:#fff;'
                . 'border-radius:999px;padding:4px 10px;font-weight:700;cursor:pointer">'
                . '&times; Remind me next time</button></div>'
                . '<script>(function(){var b=document.getElementById("zenx-check-alert");'
                . 'var h=document.querySelector("h1");'
                . 'if(b&&h&&h.parentNode){h.parentNode.insertBefore(b,h);}else if(b&&document.body){document.body.insertBefore(b,document.body.firstChild);}})();</script>';
        } catch (Throwable $e) {
        }
    }
}
