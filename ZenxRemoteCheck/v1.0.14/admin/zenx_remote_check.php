<?php
if (!defined('IS_ADMIN_FLAG') && !is_file('includes/application_top.php')) { die('Illegal Access'); }
/**
 * Tools > zenX Check Generator: print remotely created checks (demand
 * drafts) for Awaiting Check Payment orders, track deposit/clearance.
 *
 * Bank numbers: routing/account arrive in the single print POST, are
 * drawn into the streamed PDF, and are never stored, logged, put in a
 * filename, or repopulated into a form. Validation failures redirect
 * with the bank fields empty on purpose.
 *
 * @license GNU General Public License v2.0
 */
require 'includes/application_top.php';
global $db, $messageStack;
require_once dirname(__DIR__) . '/catalog/includes/classes/ZenxRemoteCheckManager.php';
require_once dirname(__DIR__) . '/catalog/includes/classes/ZenxRemoteCheckPdf.php';
ZenxRemoteCheckManager::ensureSchema();

function zrc_e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function zrc_money($v) { return '$' . number_format((float)$v, 2); }

$adminName = 'admin';
$aid = (int)($_SESSION['admin_id'] ?? 0);
if ($aid > 0) {
    $r = $db->Execute("SELECT admin_name FROM " . TABLE_ADMIN . " WHERE admin_id = " . $aid . " LIMIT 1");
    if (!$r->EOF) $adminName = (string)$r->fields['admin_name'];
}
$tab = (string)($_GET['tab'] ?? 'dashboard');
if (!in_array($tab, ['dashboard', 'queue', 'quick', 'print', 'recurring', 'clients', 'banks', 'payees', 'tracking', 'calibration', 'settings', 'audit', 'help'], true)) {
    $tab = 'dashboard';
}
$s = ZenxRemoteCheckManager::settings();
$awaitingName = ZenxRemoteCheckManager::statusName($s, 'awaiting_status_name');
$releaseName = ZenxRemoteCheckManager::statusName($s, 'release_status_name');

function zrc_stream_pdf(string $bytes, string $filename): void
{
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($bytes));
    header('Cache-Control: no-store, no-cache, must-revalidate, private');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
    echo $bytes;
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['securityToken'])
        || !hash_equals((string)($_SESSION['securityToken'] ?? ''), (string)$_POST['securityToken'])) {
        $messageStack->add_session('Security token mismatch. Please try again.', 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=' . $tab));
    }
    $action = (string)($_POST['zrc_action'] ?? '');

    if ($action === 'autosave_paused') {
        // Form autosave while typing / before Preview. The browser
        // strips routing/account/fraction/check number/confirmations
        // before sending, and savePaused() ignores them regardless.
        header('Content-Type: application/json');
        try {
            $sv = ZenxRemoteCheckManager::savePaused($_POST, $adminName, false);
            echo json_encode(['ok' => true, 'saved_id' => (int)$sv['saved_id'],
                'saved_at' => date('g:i:s A')]);
        } catch (RuntimeException $e) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'save_paused' || $action === 'delete_paused') {
        // Pause for an interruption: form fields only. Routing/account/
        // fraction/check number in the POST are deliberately ignored, never saved.
        try {
            if ($action === 'save_paused') {
                $sv = ZenxRemoteCheckManager::savePaused($_POST, $adminName);
                $messageStack->add_session('Paused draft saved for '
                    . $sv['customer_name'] . ' (' . zrc_money($sv['amount'])
                    . '). Resume it from the Queue tab - bank numbers were NOT saved, retype them from the voided check.', 'success');
            } else {
                ZenxRemoteCheckManager::deletePaused((int)($_POST['saved_id'] ?? 0), $adminName);
                $messageStack->add_session('Paused draft deleted.', 'success');
            }
        } catch (RuntimeException $e) {
            $messageStack->add_session($e->getMessage(), 'error');
        }
        zen_redirect(zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=queue'));
    }

    if ($action === 'print_draft' || $action === 'preview_draft') {
        $ordersId = (int)($_POST['orders_id'] ?? 0);
        $order = $ordersId > 0 ? ZenxRemoteCheckManager::orderInfo($ordersId) : null;
        $back = 'tab=print' . ($ordersId > 0 ? '&orders_id=' . $ordersId : '');
        $fail = static function (string $msg) use ($messageStack, $back): void {
            // Bank fields are deliberately NOT carried back to the form.
            $messageStack->add_session($msg, 'error');
            zen_redirect(zen_href_link(FILENAME_ZENX_REMOTE_CHECK, $back));
        };
        if ((string)$s['enabled'] !== '1') $fail('Check Generator is turned off in Settings.');
        if ($ordersId > 0 && !$order) $fail('Order #' . $ordersId . ' not found.');

        $customerName = trim((string)($_POST['customer_name'] ?? ''));
        $addressLines = array_filter(array_map('trim', explode("\n",
            (string)($_POST['customer_address'] ?? ''))));
        $custCityLine = trim(trim((string)($_POST['customer_city'] ?? '')) . ', '
            . trim((string)($_POST['customer_state'] ?? '')) . ' '
            . trim((string)($_POST['customer_postcode'] ?? '')), ', ');
        if ($custCityLine !== '') $addressLines[] = $custCityLine;
        $custPhone = ZenxRemoteCheckManager::cleanPhone((string)($_POST['customer_phone'] ?? ''));
        if ($custPhone !== '') $addressLines[] = $custPhone;
        $payee = trim((string)($_POST['payee_name'] ?? ''));
        $amount = round((float)str_replace([',', '$'], '', (string)($_POST['amount'] ?? '0')), 2);
        $memo = trim((string)($_POST['memo'] ?? ''));
        $bankName = trim((string)($_POST['bank_name'] ?? ''));
        $fraction = ZenxRemoteCheckManager::cleanFraction(
            (string)($_POST['fraction_number'] ?? ''));
        if ($fraction === null) {
            $fail('Fraction number must look like 63-1234/5678 - copy it from the top right of the voided check, or leave it blank.');
        }
        $checkNumber = ZenxRemoteCheckManager::cleanCheckNumber(
            (string)($_POST['customer_check_number'] ?? ''));
        if ($checkNumber === null) {
            $fail('Customer check number must be 1-10 digits - copy it from the top right of the voided check, or leave it blank to use the draft number.');
        }
        $date = trim((string)($_POST['draft_date'] ?? ''));
        if ($date === '' || strtotime($date) === false) $date = date('m/d/Y');
        else $date = date('m/d/Y', strtotime($date));
        if ($customerName === '') $fail('Customer (account holder) name is required.');
        if ($payee === '') $fail('Payee is required.');
        if ($amount <= 0) $fail('Amount must be more than $0.');
        if ($order && abs($amount - (float)$order['order_total']) > 0.005
            && empty($_POST['confirm_amount_diff'])) {
            $fail('Amount ' . zrc_money($amount) . ' differs from order #'
                . $ordersId . ' total ' . zrc_money($order['order_total'])
                . '. Tick the amount-differs confirmation if that is intended.');
        }

        $draftData = [
            'draft_number' => 'PREVIEW',
            'customer_name' => $customerName,
            'address_lines' => array_values($addressLines),
            'payee_name' => $payee,
            'amount' => $amount,
            'memo' => $memo,
            'date' => $date,
            'fraction' => $fraction,
            'check_number' => $checkNumber,
            'bank_address' => trim((string)($_POST['bank_address'] ?? '')),
            'bank_city' => trim((string)($_POST['bank_city'] ?? '')),
            'bank_state' => trim((string)($_POST['bank_state'] ?? '')),
            'bank_postcode' => trim((string)($_POST['bank_postcode'] ?? '')),
            'bank_phone' => ZenxRemoteCheckManager::cleanPhone((string)($_POST['bank_phone'] ?? '')),
            'signature_text' => trim((string)($_POST['signature_text'] ?? '')),
            'indemnification_text' => trim((string)($_POST['indemnification_text'] ?? '')),
        ];

        if ($action === 'preview_draft') {
            // Sample numbers only - entered bank numbers are never previewed.
            $bytes = ZenxRemoteCheckPdf::renderDraft($draftData, '000000000', '0000000000',
                $bankName !== '' ? $bankName : 'Sample Bank', $s, true);
            ZenxRemoteCheckManager::audit($adminName, 'preview', $ordersId, 0,
                'Watermarked preview (sample bank numbers)');
            zrc_stream_pdf($bytes, 'check-draft-PREVIEW.pdf');
        }

        if ((string)$s['require_confirmations'] === '1') {
            foreach (['confirm_authorization' => 'signed authorization received',
                      'confirm_voided' => 'voided check / name match checked',
                      'confirm_amount' => 'amount matches the authorization'] as $k => $label) {
                if (empty($_POST[$k])) $fail('Please confirm: ' . $label . '.');
            }
        }
        $routing = preg_replace('/\D/', '', (string)($_POST['routing_number'] ?? ''));
        $account = ZenxRemoteCheckManager::cleanAccount((string)($_POST['account_number'] ?? ''));
        if (!ZenxRemoteCheckManager::validRouting($routing)) {
            $fail('Routing number failed the ABA checksum - re-check the 9 digits on the voided check.');
        }
        if (ZenxRemoteCheckManager::cleanFraction($fraction, $routing) === null) {
            $fail('Fraction number does not match the routing number - the part after the slash should be the first four routing digits. Re-check the voided check.');
        }
        if (!ZenxRemoteCheckManager::validAccount($account)) {
            $fail('Account number must be 4-17 digits - re-check it on the voided check.');
        }
        $reprint = !empty($_POST['reprint']);
        $reprintReason = trim((string)($_POST['reprint_reason'] ?? ''));
        if ($reprint && empty($_POST['confirm_destroyed'])) {
            $fail('Reprint needs the confirmation that the first draft was destroyed/voided.');
        }
        try {
            $draft = ZenxRemoteCheckManager::claimDraft([
                'orders_id' => $ordersId,
                'customers_id' => $order ? (int)$order['customers_id'] : 0,
                'customer_name' => $customerName,
                'payee_name' => $payee,
                'amount' => $amount,
                'memo' => $memo,
            ], $adminName, $reprint, $reprintReason);
        } catch (RuntimeException $e) {
            $fail($e->getMessage());
        }
        $draftData['draft_number'] = (string)$draft['draft_number'];
        try {
            $bytes = ZenxRemoteCheckPdf::renderDraft($draftData, $routing, $account, $bankName, $s, false);
        } catch (Throwable $e) {
            try {
                ZenxRemoteCheckManager::transition((int)$draft['draft_id'], 'void', $adminName,
                    ['reason' => 'PDF render failed - draft never printed']);
            } catch (Throwable $ignored) {
            }
            $fail('PDF could not be generated; draft #' . $draft['draft_number']
                . ' was voided so nothing is outstanding. ' . $e->getMessage());
        }
        $recurringId = (int)($_POST['recurring_id'] ?? 0);
        if ($recurringId > 0) {
            ZenxRemoteCheckManager::advanceRecurring($recurringId, $adminName);
        }
        $savedId = (int)($_POST['saved_id'] ?? 0);
        if ($savedId > 0) ZenxRemoteCheckManager::deletePaused($savedId, $adminName);
        // $routing/$account go out of scope here; nothing persists them.
        zrc_stream_pdf($bytes, 'check-draft-' . $draft['draft_number']
            . ($ordersId > 0 ? '-order-' . $ordersId : '') . '.pdf');
    }

    if ($action === 'calibration_pdf') {
        ZenxRemoteCheckManager::audit($adminName, 'calibration', 0, 0, 'Calibration sheet printed');
        zrc_stream_pdf(ZenxRemoteCheckPdf::renderCalibration($s), 'remote-check-calibration.pdf');
    }

    if (in_array($action, ['deposit', 'clear', 'return', 'void'], true)) {
        $draftId = (int)($_POST['draft_id'] ?? 0);
        try {
            $d = ZenxRemoteCheckManager::transition($draftId, $action, $adminName, [
                'channel' => (string)($_POST['channel'] ?? ''),
                'reason' => (string)($_POST['reason'] ?? ''),
                'fee' => (string)($_POST['fee'] ?? ''),
            ]);
            $messageStack->add_session('Draft #' . $d['draft_number'] . ' marked '
                . $d['status'] . '.', 'success');
        } catch (RuntimeException $e) {
            $messageStack->add_session($e->getMessage(), 'error');
        }
        zen_redirect(zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=tracking'));
    }

    if (in_array($action, ['save_party', 'delete_party'], true)) {
        $kind = (string)($_POST['kind'] ?? '');
        if (!in_array($kind, ['clients', 'banks', 'payees'], true)) $kind = 'clients';
        try {
            if ($action === 'save_party') {
                ZenxRemoteCheckManager::saveParty($kind, (int)($_POST['party_id'] ?? 0), $_POST, $adminName);
                $messageStack->add_session(ucfirst(rtrim($kind, 's')) . ' saved. (Names/addresses only - no bank numbers stored.)', 'success');
            } else {
                ZenxRemoteCheckManager::deleteParty($kind, (int)($_POST['party_id'] ?? 0), $adminName);
                $messageStack->add_session(ucfirst(rtrim($kind, 's')) . ' deleted.', 'success');
            }
        } catch (RuntimeException $e) {
            $messageStack->add_session($e->getMessage(), 'error');
        }
        zen_redirect(zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=' . $kind));
    }

    if (in_array($action, ['save_recurring', 'delete_recurring'], true)) {
        try {
            if ($action === 'save_recurring') {
                ZenxRemoteCheckManager::saveRecurring((int)($_POST['recurring_id'] ?? 0), $_POST, $adminName);
                $messageStack->add_session('Recurring schedule saved. Each occurrence still prints manually with bank numbers typed at print time.', 'success');
            } else {
                ZenxRemoteCheckManager::deleteRecurring((int)($_POST['recurring_id'] ?? 0), $adminName);
                $messageStack->add_session('Recurring schedule deleted.', 'success');
            }
        } catch (RuntimeException $e) {
            $messageStack->add_session($e->getMessage(), 'error');
        }
        zen_redirect(zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=recurring'));
    }

    if ($action === 'save_settings') {
        $vals = [];
        foreach (array_keys(ZenxRemoteCheckManager::defaults()) as $k) {
            $vals[$k] = (string)($_POST[$k] ?? '');
        }
        foreach (['enabled', 'print_customer_address', 'print_bank_name',
                  'require_confirmations', 'release_on_clear', 'alert_banner_enabled'] as $cb) {
            $vals[$cb] = !empty($_POST[$cb]) ? '1' : '0';
        }
        // Never let a settings save rewind the draft-number counter below
        // numbers already issued.
        $r = $db->Execute("SELECT COALESCE(MAX(draft_number), 0) AS mx FROM "
            . ZenxRemoteCheckManager::tables()['drafts']);
        $issued = $r->EOF ? 0 : (int)$r->fields['mx'];
        if ((int)$vals['next_draft_number'] <= $issued) {
            $vals['next_draft_number'] = (string)($issued + 1);
        }
        ZenxRemoteCheckManager::saveSettings($vals);
        ZenxRemoteCheckManager::audit($adminName, 'settings_saved', 0, 0, '');
        $s = ZenxRemoteCheckManager::settings();
        $messageStack->add_session('Check Generator settings saved.', 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=settings'));
    }
}

$counts = ZenxRemoteCheckManager::counts($s);
// Standalone plugin that connects to Zen Books when Zen Books is installed.
$zenBooksInstalled = false;
try {
    $r = $db->Execute("SELECT status FROM plugin_control WHERE unique_key = 'ZenxChecks' LIMIT 1");
    $zenBooksInstalled = !$r->EOF && (int)$r->fields['status'] === 1;
} catch (Throwable $e) {
}
$token = htmlspecialchars((string)($_SESSION['securityToken'] ?? ''), ENT_QUOTES, 'UTF-8');
?>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
.zenx-cc{--cc-card:#fff;--cc-text:#1c2733;--cc-muted:#5b6b7d;--cc-border:#dbe3ec;
 --cc-soft:#f4f6f9;--cc-input:#fff;--cc-accent:#027a48;--cc-accent-text:#027a48;
 --cc-link:#175cd3;--cc-note:#fff4e5;--cc-note-text:#7a2e0e;--cc-note-border:#f0c36d;
 max-width:1400px;padding:18px 22px 90px;color:var(--cc-text)}
body.zenx-admin-skin.zenx-dark .zenx-cc,body.zenx-dark .zenx-cc,
[data-bs-theme="dark"] .zenx-cc,body.dark .zenx-cc{
 --cc-card:#1e242e;--cc-text:#e8edf3;--cc-muted:#9aa7b5;--cc-border:#39424f;
 --cc-soft:#161b22;--cc-input:#161b22;--cc-accent-text:#5fd3a5;--cc-link:#8fc1f0;
 --cc-note:#3a2f14;--cc-note-text:#fcd34d;--cc-note-border:#8a6d1f}
.zenx-cc *{box-sizing:border-box}
.zenx-cc h1{font-weight:700;margin:0 0 4px;color:var(--cc-text)}
.zenx-cc .zrc-head{display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap}
.zenx-cc .zrc-head h1{margin:0}
.zenx-cc .zrc-back{margin-left:auto;white-space:nowrap}
.zenx-cc h2,.zenx-cc h3{color:var(--cc-text)}
.zenx-cc a{color:var(--cc-link)}
.zenx-cc .zrc-ver{display:inline-block;vertical-align:4px;margin-left:10px;padding:2px 11px;
 border-radius:999px;background:#e8eef5;color:#1b3a5c;font-size:13px;font-weight:700}
body.zenx-dark .zenx-cc .zrc-ver,[data-bs-theme="dark"] .zenx-cc .zrc-ver{background:#2c3846;color:#c7d5e4}
.zenx-cc .zrc-sub{color:var(--cc-muted);margin:0 0 12px;max-width:1020px}
.zenx-cc .zrc-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin:14px 0 4px}
.zenx-cc .zrc-stat{display:block;background:var(--cc-card);border:1px solid var(--cc-border);
 border-top:4px solid #667085;border-radius:12px;padding:12px 16px;text-decoration:none;color:var(--cc-text)}
.zenx-cc .zrc-stat .n{display:block;font-size:30px;font-weight:800;line-height:1.1}
.zenx-cc .zrc-stat .l{display:block;color:var(--cc-muted);font-weight:700;font-size:13px;text-transform:uppercase;letter-spacing:.04em}
.zenx-cc .zrc-stat.s-await{border-top-color:#b54708}.zenx-cc .zrc-stat.s-printed{border-top-color:#175cd3}
.zenx-cc .zrc-stat.s-dep{border-top-color:#6941c6}.zenx-cc .zrc-stat.s-clear{border-top-color:#027a48}
.zenx-cc .zrc-stat.s-ret{border-top-color:#b42318}
.zenx-cc .zrc-tabs{display:flex;flex-wrap:wrap;gap:8px;margin:14px 0;position:sticky;top:0;z-index:30;
 padding:10px 0;background:var(--cc-soft)}
.zenx-cc .zrc-tabs a{padding:11px 24px;font-size:16px;font-weight:700;border-radius:999px;
 border:2px solid var(--cc-accent-text);color:var(--cc-accent-text);background:var(--cc-card);text-decoration:none}
.zenx-cc .zrc-tabs a.active{background:var(--cc-accent);border-color:var(--cc-accent);color:#fff}
.zenx-cc .zrc-card{background:var(--cc-card);border:1px solid var(--cc-border);border-radius:12px;
 padding:16px 18px;margin:14px 0;color:var(--cc-text);box-shadow:0 1px 4px rgba(0,0,0,.06)}
.zenx-cc .zrc-card h2{margin-top:0}
.zenx-cc .zrc-note{background:var(--cc-note);color:var(--cc-note-text);border:1px solid var(--cc-note-border);
 border-radius:10px;padding:11px 14px;margin:12px 0;font-weight:600}
.zenx-cc .zrc-chips{display:flex;gap:8px;flex-wrap:wrap;margin:4px 0 14px}
.zenx-cc .zrc-chip{display:inline-flex;gap:7px;align-items:center;padding:7px 16px;border-radius:999px;
 border:2px solid var(--cc-accent-text);color:var(--cc-accent-text);background:var(--cc-card);
 font-weight:700;text-decoration:none;font-size:14px}
.zenx-cc .zrc-chip.active{background:var(--cc-accent);border-color:var(--cc-accent);color:#fff}
.zenx-cc .zrc-table-wrap{overflow-x:auto}
.zenx-cc table{width:100%;border-collapse:collapse;min-width:820px}
.zenx-cc th,.zenx-cc td{padding:9px 8px;border-bottom:1px solid var(--cc-border);
 text-align:left;vertical-align:top;color:var(--cc-text)}
.zenx-cc th{color:var(--cc-muted);font-size:13px;text-transform:uppercase;letter-spacing:.03em}
.zenx-cc .badge{display:inline-block;padding:2px 11px;border-radius:999px;font-weight:700;color:#fff;white-space:nowrap}
.zenx-cc .b-await{background:#b54708}.zenx-cc .b-printed{background:#175cd3}
.zenx-cc .b-deposited{background:#6941c6}.zenx-cc .b-cleared{background:#027a48}
.zenx-cc .b-returned{background:#b42318}.zenx-cc .b-voided{background:#667085}
.zenx-cc input[type="text"],.zenx-cc input[type="number"],.zenx-cc input[type="date"],
.zenx-cc input[type="password"],.zenx-cc select,.zenx-cc textarea{padding:8px 10px;border-radius:8px;
 border:1px solid var(--cc-border);background:var(--cc-input);color:var(--cc-text);max-width:100%}
.zenx-cc input[type="checkbox"]{width:18px;height:18px;vertical-align:-3px;cursor:pointer}
.zenx-cc button,.zenx-cc .zrc-btn{padding:9px 18px;border-radius:999px;border:0;font-weight:700;cursor:pointer;
 background:#2b6cb0;color:#fff;margin:2px 0;display:inline-block;text-decoration:none;font-size:14px}
.zenx-cc button.good,.zenx-cc .zrc-btn.good{background:#027a48}
.zenx-cc button.danger{background:#b42318}.zenx-cc button.grey{background:#667085}
.zenx-cc button.pill-outline{background:var(--cc-card);color:var(--cc-accent-text);
 border:2px solid var(--cc-accent-text);padding:7px 16px}
.zenx-cc label{display:block;font-weight:600;margin:10px 0 3px;color:var(--cc-text)}
.zenx-cc label.zrc-check{font-weight:600;cursor:pointer;margin:8px 0}
.zenx-cc .hint{color:var(--cc-muted);font-size:13px}
.zenx-cc .zrc-empty{color:var(--cc-muted);padding:14px 8px;font-weight:600}
.zenx-cc .zrc-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:6px 22px}
.zenx-cc .zrc-grid input[type="text"],.zenx-cc .zrc-grid input[type="password"],
.zenx-cc .zrc-grid textarea,.zenx-cc .zrc-grid select{width:100%}
.zenx-cc .zrc-set-row{display:grid;grid-template-columns:minmax(220px,360px) 1fr;gap:8px 22px;
 padding:11px 0;border-bottom:1px solid var(--cc-border);align-items:start}
.zenx-cc .zrc-set-row:last-child{border-bottom:0}
.zenx-cc .zrc-set-label label{margin:6px 0 2px}
.zenx-cc .zrc-set-label .help{display:block;color:var(--cc-muted);font-size:13px;font-weight:400}
.zenx-cc .zrc-set-field input[type="text"],.zenx-cc .zrc-set-field textarea{width:100%;max-width:560px}
.zenx-cc .zrc-savebar{position:sticky;bottom:0;z-index:20;display:flex;gap:14px;align-items:center;
 justify-content:space-between;flex-wrap:wrap;background:var(--cc-card);
 border-top:2px solid var(--cc-border);padding:12px 4px;margin-top:14px}
.zenx-cc .zrc-actions form{display:inline-block;margin:0 6px 8px 0;vertical-align:top}
.zenx-cc .zrc-actions input[type="text"]{width:170px}
@media (max-width:760px){
 .zenx-cc{padding:12px 10px 70px}
 .zenx-cc .zrc-tabs a{padding:9px 15px;font-size:15px}
 .zenx-cc .zrc-set-row{grid-template-columns:1fr;gap:2px}
}
@media print{.zenx-cc .zrc-tabs,.zenx-cc button{display:none!important}}
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="zenx-cc">
<div class="zrc-head"><h1>zenX Check Generator<span class="zrc-ver"><?php echo ZenxRemoteCheckManager::VERSION; ?></span></h1>
<?php if ($zenBooksInstalled) { ?><a class="zrc-btn zrc-back" href="<?php echo zen_href_link('zenx_checks', 'view=dashboard'); ?>">&larr; Zen Books</a><?php } ?></div>
<p class="zrc-sub">Print a remotely created check (demand draft) for an
<strong><?php echo zrc_e($awaitingName); ?></strong> order from the signed authorization + voided check,
deposit it, and release the order only when funds <strong>clear</strong>.
Bank numbers are typed at print time only — <strong>never stored, never logged</strong>.</p>
<div class="zrc-stats">
<a class="zrc-stat s-await" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=queue'); ?>"><span class="n"><?php echo $counts['awaiting']; ?></span><span class="l">Awaiting check</span></a>
<a class="zrc-stat s-printed" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=tracking&filter=printed'); ?>"><span class="n"><?php echo $counts['printed']; ?></span><span class="l">Printed</span></a>
<a class="zrc-stat s-dep" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=tracking&filter=deposited'); ?>"><span class="n"><?php echo $counts['deposited']; ?></span><span class="l">Deposited</span></a>
<a class="zrc-stat s-clear" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=tracking&filter=cleared'); ?>"><span class="n"><?php echo $counts['cleared']; ?></span><span class="l">Cleared</span></a>
<a class="zrc-stat s-ret" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=tracking&filter=returned'); ?>"><span class="n"><?php echo $counts['returned']; ?></span><span class="l">Returned</span></a>
</div>
<nav class="zrc-tabs">
<?php foreach (['queue' => 'Queue (' . $counts['awaiting'] . ')', 'print' => 'Print Draft',
    'tracking' => 'Tracking', 'calibration' => 'Calibration', 'settings' => 'Settings',
    'audit' => 'Audit Log', 'help' => 'Help'] as $k => $label) { ?>
<a class="<?php echo $tab === $k ? 'active' : ''; ?>" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=' . $k); ?>"><?php echo zrc_e($label); ?></a>
<?php } ?>
</nav>
<?php if ($tab === 'queue') {
    $awaiting = ZenxRemoteCheckManager::awaitingOrders($s);
?>
<?php $paused = ZenxRemoteCheckManager::pausedDrafts(); if ($paused) { ?>
<div class="zrc-card"><h2>Paused drafts — resume when ready</h2>
<p class="hint">Saved during an interruption. Bank numbers were <strong>not</strong> saved — on resume, retype check number/routing/account/fraction from the voided check and re-tick the confirmations.</p>
<div class="zrc-table-wrap"><table>
<thead><tr><th>Customer</th><th>Order</th><th>Payee</th><th>Amount</th><th>Saved</th><th></th></tr></thead><tbody>
<?php foreach ($paused as $sv) { ?>
<tr><td><strong><?php echo zrc_e($sv['customer_name']); ?></strong></td>
<td><?php echo (int)$sv['orders_id'] > 0 ? '#' . (int)$sv['orders_id'] : '—'; ?></td>
<td><?php echo zrc_e($sv['payee_name']); ?></td><td><?php echo zrc_money($sv['amount']); ?></td>
<td><?php echo zrc_e($sv['last_modified'] ?: $sv['date_added']); ?><br><span class="hint"><?php echo zrc_e($sv['saved_by']); ?></span></td>
<td class="zrc-actions"><a class="zrc-btn good" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=print&saved_id=' . (int)$sv['saved_id']); ?>">Resume</a>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=queue'); ?>" style="display:inline">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="saved_id" value="<?php echo (int)$sv['saved_id']; ?>">
<button type="submit" name="zrc_action" value="delete_paused" class="grey" onclick="return confirm('Delete this paused draft?');">Delete</button></form></td></tr>
<?php } ?>
</tbody></table></div></div>
<?php } ?>
<div class="zrc-card">
<h2><?php echo zrc_e($awaitingName); ?> orders</h2>
<p class="hint">Do not ship these until a draft is printed, deposited, and marked
<strong>Cleared</strong> in Tracking. Print needs the signed authorization + voided check in hand.</p>
<div class="zrc-table-wrap"><table>
<thead><tr><th>Order</th><th>Customer</th><th>Total</th><th>Placed</th><th>Draft</th><th></th></tr></thead>
<tbody>
<?php if (!$awaiting) { ?><tr><td colspan="6" class="zrc-empty">No orders awaiting check payment. Clean.</td></tr><?php } ?>
<?php foreach ($awaiting as $o) { ?>
<tr>
<td><strong>#<?php echo (int)$o['orders_id']; ?></strong></td>
<td><?php echo zrc_e($o['customers_name']); ?><br><span class="hint"><?php echo zrc_e($o['customers_email_address']); ?></span></td>
<td><?php echo zrc_money($o['order_total']); ?></td>
<td><?php echo zrc_e($o['date_purchased']); ?></td>
<td><?php if (!empty($o['draft_id'])) { ?>
<span class="badge b-<?php echo zrc_e($o['draft_status']); ?>">#<?php echo (int)$o['draft_number']; ?> <?php echo zrc_e($o['draft_status']); ?></span>
<?php } else { ?><span class="badge b-await">not printed</span><?php } ?></td>
<td><?php if (empty($o['draft_id'])) { ?>
<a class="zrc-btn good" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=print&orders_id=' . (int)$o['orders_id']); ?>">Print draft</a>
<?php } else { ?>
<a class="zrc-btn" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=tracking&filter=open'); ?>">Track</a>
<a class="zrc-btn grey" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=print&orders_id=' . (int)$o['orders_id']); ?>">Reprint…</a>
<?php } ?></td>
</tr>
<?php } ?>
</tbody></table></div>
</div>
<?php } ?>

<?php if ($tab === 'print') {
    $ordersId = (int)($_GET['orders_id'] ?? 0);
    $order = $ordersId > 0 ? ZenxRemoteCheckManager::orderInfo($ordersId) : null;
    $active = $ordersId > 0 ? ZenxRemoteCheckManager::activeDraftForOrder($ordersId) : null;
    $custName = $order ? (string)($order['billing_name'] ?: $order['customers_name']) : '';
    $addr = ''; $custCity = ''; $custState = ''; $custZip = ''; $custPhone = '';
    $bankAddr = ''; $bankCity = ''; $bankState = ''; $bankZip = ''; $bankPhone = '';
    if ($order) {
        $addr = implode(', ', array_filter([
            trim((string)$order['billing_company']),
            trim((string)$order['billing_street_address']),
            trim((string)$order['billing_suburb']),
        ]));
        $custCity = (string)$order['billing_city'];
        $custState = (string)$order['billing_state'];
        $custZip = (string)$order['billing_postcode'];
        $custPhone = (string)($order['customers_telephone'] ?? '');
    }
    $amount = $order ? number_format((float)$order['order_total'], 2, '.', '') : '';
    $memo = $ordersId > 0 ? ZenxRemoteCheckManager::orderMemo($ordersId, $s) : '';
    $recurringId = (int)($_GET['recurring_id'] ?? 0);
    $rec = $recurringId > 0 ? ZenxRemoteCheckManager::recurring($recurringId) : null;
    $bankPrefill = '';
    $payeePrefill = ZenxRemoteCheckManager::payeeName($s);
    if ($rec) {
        $custName = (string)$rec['client_name'];
        $addr = (string)$rec['customer_address'];
        $amount = number_format((float)$rec['amount'], 2, '.', '');
        $memo = (string)$rec['memo'];
        $bankPrefill = (string)$rec['bank_name'];
        $payeePrefill = (string)$rec['payee_name'];
    }
    $savedId = (int)($_GET['saved_id'] ?? 0);
    $saved = $savedId > 0 ? ZenxRemoteCheckManager::pausedDraft($savedId) : null;
    if ($saved) {
        if ((int)$saved['orders_id'] > 0 && $ordersId <= 0) {
            $ordersId = (int)$saved['orders_id'];
            $order = ZenxRemoteCheckManager::orderInfo($ordersId);
            $active = ZenxRemoteCheckManager::activeDraftForOrder($ordersId);
        }
        $custName = (string)$saved['customer_name'];
        $addr = (string)$saved['customer_address'];
        $amount = number_format((float)$saved['amount'], 2, '.', '');
        $memo = (string)$saved['memo'];
        $bankPrefill = (string)$saved['bank_name'];
        $custCity = (string)($saved['customer_city'] ?? '');
        $custState = (string)($saved['customer_state'] ?? '');
        $custZip = (string)($saved['customer_postcode'] ?? '');
        $custPhone = (string)($saved['customer_phone'] ?? '');
        $bankAddr = (string)($saved['bank_address'] ?? '');
        $bankCity = (string)($saved['bank_city'] ?? '');
        $bankState = (string)($saved['bank_state'] ?? '');
        $bankZip = (string)($saved['bank_postcode'] ?? '');
        $bankPhone = (string)($saved['bank_phone'] ?? '');
        $payeePrefill = (string)$saved['payee_name'];
        $recurringId = (int)$saved['recurring_id'];
    }
    $clients = ZenxRemoteCheckManager::parties('clients');
    $banks = ZenxRemoteCheckManager::parties('banks');
    $payees = ZenxRemoteCheckManager::parties('payees');
?>
<div class="zrc-card">
<h2><?php echo $order ? 'Single check — order #' . $ordersId : ($rec ? 'Single check — recurring: ' . zrc_e($rec['client_name']) : 'Single check (manual draft)'); ?></h2>
<?php if ($ordersId > 0 && !$order) { ?>
<div class="zrc-note">Order #<?php echo $ordersId; ?> was not found. Pick one from the Queue tab,
or clear the order number for a manual draft.</div>
<?php } ?>
<?php if ($active) { ?>
<div class="zrc-note">This order already has live draft
<strong>#<?php echo (int)$active['draft_number']; ?></strong>
(<?php echo zrc_e($active['status']); ?>, printed <?php echo zrc_e($active['printed_at']); ?>
by <?php echo zrc_e($active['printed_by']); ?>). Printing again creates a duplicate check —
use the reprint confirmation at the bottom <strong>only</strong> if the first draft was
destroyed/voided. A deposited or cleared draft cannot be reprinted.</div>
<?php } ?>
<p class="hint">Type the routing/account from the voided check. They are used once to render
the PDF and are <strong>never saved</strong> — if anything fails validation you will retype them.
Load blank check stock, print at <strong>100% / Actual size</strong>.</p>
<form method="post" class="zrc-autosave-form" action="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=print'); ?>" autocomplete="off">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="orders_id" value="<?php echo $ordersId; ?>">
<input type="hidden" name="recurring_id" value="<?php echo $recurringId; ?>">
<input type="hidden" name="saved_id" value="<?php echo (int)($savedId ?? 0); ?>">
<?php if (!empty($saved)) { ?><div class="zrc-note">Resumed paused draft — bank numbers were not saved. Retype check number/routing/account/fraction from the voided check and re-tick the confirmations before printing.</div><?php } ?>
<?php if ($clients || $payees || $banks) { ?>
<div class="zrc-grid">
<?php if ($clients) { ?><div><label for="zccPickClient">Saved client</label>
<select id="zccPickClient"><option value="">— pick to fill name/address —</option>
<?php foreach ($clients as $c) { ?><option value="<?php echo (int)$c['client_id']; ?>"
 data-name="<?php echo zrc_e($c['name']); ?>"
 data-address="<?php echo zrc_e(trim(implode(', ', array_filter([$c['company'], $c['address']])))); ?>"
 data-city="<?php echo zrc_e($c['city']); ?>" data-state="<?php echo zrc_e($c['state']); ?>"
 data-postcode="<?php echo zrc_e($c['postcode']); ?>" data-phone="<?php echo zrc_e($c['phone']); ?>"><?php echo zrc_e($c['name']); ?></option><?php } ?>
</select></div><?php } ?>
<?php if ($payees) { ?><div><label for="zccPickPayee">Saved payee</label>
<select id="zccPickPayee"><option value="">— pick to fill payee/memo —</option>
<?php foreach ($payees as $c) { ?><option value="<?php echo (int)$c['payee_id']; ?>"
 data-name="<?php echo zrc_e($c['name']); ?>" data-memo="<?php echo zrc_e($c['default_memo']); ?>"><?php echo zrc_e($c['name']); ?></option><?php } ?>
</select></div><?php } ?>
<?php if ($banks) { ?><div><label for="zccPickBank">Saved bank (name only)</label>
<select id="zccPickBank"><option value="">— pick to fill bank name —</option>
<?php foreach ($banks as $c) { ?><option value="<?php echo (int)$c['bank_id']; ?>"
 data-name="<?php echo zrc_e($c['name']); ?>" data-address="<?php echo zrc_e($c['address'] ?? ''); ?>"
 data-city="<?php echo zrc_e($c['city']); ?>" data-state="<?php echo zrc_e($c['state']); ?>"
 data-postcode="<?php echo zrc_e($c['postcode'] ?? ''); ?>" data-phone="<?php echo zrc_e($c['phone'] ?? ''); ?>"><?php echo zrc_e($c['name']); ?></option><?php } ?>
</select></div><?php } ?>
</div>
<?php } ?>
<h3>Client / Payor</h3>
<div class="zrc-grid">
<div><label for="zccCust">Name</label>
<input type="text" id="zccCust" name="customer_name" value="<?php echo zrc_e($custName); ?>" required></div>
<div><label for="zccAddr">Address</label>
<input type="text" id="zccAddr" name="customer_address" value="<?php echo zrc_e($addr); ?>"></div>
<div><label for="zccCity">City</label>
<input type="text" id="zccCity" name="customer_city" value="<?php echo zrc_e($custCity); ?>"></div>
<div><label for="zccState">State</label>
<input type="text" id="zccState" name="customer_state" value="<?php echo zrc_e($custState); ?>"></div>
<div><label for="zccZip">ZIP</label>
<input type="text" id="zccZip" name="customer_postcode" value="<?php echo zrc_e($custZip); ?>"></div>
<div><label for="zccPhone">Phone</label>
<input type="text" id="zccPhone" name="customer_phone" value="<?php echo zrc_e($custPhone); ?>"></div>
</div>
<h3>Bank</h3>
<div class="zrc-grid">
<div><label for="zccBank">Bank name</label>
<input type="text" id="zccBank" name="bank_name" value="<?php echo zrc_e($bankPrefill); ?>" autocomplete="off"></div>
<div><label for="zccBankAddr">Address</label>
<input type="text" id="zccBankAddr" name="bank_address" value="<?php echo zrc_e($bankAddr); ?>"></div>
<div><label for="zccBankCity">City</label>
<input type="text" id="zccBankCity" name="bank_city" value="<?php echo zrc_e($bankCity); ?>"></div>
<div><label for="zccBankState">State</label>
<input type="text" id="zccBankState" name="bank_state" value="<?php echo zrc_e($bankState); ?>"></div>
<div><label for="zccBankZip">ZIP</label>
<input type="text" id="zccBankZip" name="bank_postcode" value="<?php echo zrc_e($bankZip); ?>"></div>
<div><label for="zccBankPhone">Phone</label>
<input type="text" id="zccBankPhone" name="bank_phone" value="<?php echo zrc_e($bankPhone); ?>"></div>
<div><label for="zccFraction">Fraction number (e.g. 63-1234/5678)</label>
<input type="text" id="zccFraction" name="fraction_number" autocomplete="off" spellcheck="false" placeholder="Printed top right, never saved"></div>
</div>
<h3>Check</h3>
<div class="zrc-grid">
<div><label for="zccPayee">Payee</label>
<input type="text" id="zccPayee" name="payee_name" value="<?php echo zrc_e($payeePrefill); ?>" required></div>
<div><label for="zccCheckNumber">Check # (top right of voided check)</label>
<input type="text" id="zccCheckNumber" name="customer_check_number" inputmode="numeric" autocomplete="off" spellcheck="false" placeholder="Printed top right + MICR serial - never saved"></div>
<div><label for="zccDate">Date</label>
<input type="text" id="zccDate" name="draft_date" value="<?php echo zrc_e(!empty($saved['draft_date']) ? $saved['draft_date'] : date('m/d/Y')); ?>"></div>
<div><label for="zccAmt">Amount ($)</label>
<input type="text" id="zccAmt" name="amount" inputmode="decimal" value="<?php echo zrc_e($amount); ?>" required>
<?php if ($order) { ?><span class="hint">Order total <?php echo zrc_money($order['order_total']); ?></span><?php } ?></div>
<div><label for="zccMemo">Memo</label>
<input type="text" id="zccMemo" name="memo" value="<?php echo zrc_e($memo); ?>"></div>
<div><label for="zccRouting">Routing number (9 digits, from voided check)</label>
<input type="text" id="zccRouting" name="routing_number" inputmode="numeric" autocomplete="off"
 autocapitalize="off" spellcheck="false" placeholder="Typed at print time only - never saved"></div>
<div><label for="zccAccount">Account number (from voided check)</label>
<input type="password" id="zccAccount" name="account_number" inputmode="numeric" autocomplete="new-password"
 autocapitalize="off" spellcheck="false" placeholder="Masked - never saved">
<label class="zrc-check"><input type="checkbox" id="zccShowAcct"> Show account number while typing</label></div>
<div><label for="zccSig">Signature line (not required)</label>
<input type="text" id="zccSig" name="signature_text" value="<?php echo zrc_e($saved['signature_text'] ?? $s['signature_text']); ?>"></div>
<div><label for="zccInd">Indemnification</label>
<input type="text" id="zccInd" name="indemnification_text" value="<?php echo zrc_e($saved['indemnification_text'] ?? $s['indemnification_text']); ?>"></div>
</div>
<?php if ($order) { ?>
<label class="zrc-check"><input type="checkbox" name="confirm_amount_diff" value="1">
Amount intentionally differs from the order total</label>
<?php } ?>
<?php if ((string)$s['require_confirmations'] === '1') { ?>
<h3>Confirm before printing</h3>
<label class="zrc-check"><input type="checkbox" name="confirm_authorization" value="1" required>
Signed authorization received, and it authorizes creating this draft for this amount/payee</label>
<label class="zrc-check"><input type="checkbox" name="confirm_voided" value="1" required>
Voided check received; name on it matches the customer above</label>
<label class="zrc-check"><input type="checkbox" name="confirm_amount" value="1" required>
Amount matches the signed authorization</label>
<?php } ?>
<?php if ($active) { ?>
<h3>Reprint</h3>
<label class="zrc-check"><input type="checkbox" name="reprint" value="1">
This is a reprint — void draft #<?php echo (int)$active['draft_number']; ?> and issue a new draft number</label>
<label class="zrc-check"><input type="checkbox" name="confirm_destroyed" value="1">
The first draft was destroyed/voided and will not be deposited</label>
<label for="zccReprintReason">Reprint reason (required for reprint)</label>
<input type="text" id="zccReprintReason" name="reprint_reason" value="" style="width:100%;max-width:560px">
<?php } ?>
<p style="margin-top:16px">
<button type="submit" name="zrc_action" value="print_draft" class="good"
 onclick="return confirm('Print this draft now? A draft number will be claimed and the PDF opens for printing. Bank numbers are not saved.');">Print draft PDF</button>
<button type="submit" name="zrc_action" value="preview_draft" class="pill-outline zrc-preview-btn" formnovalidate formtarget="_blank">Preview (sample numbers, VOID)</button>
<button type="submit" name="zrc_action" value="save_paused" class="pill-outline" formnovalidate>Save draft &amp; pause</button>
<span class="hint">Preview opens in a new tab — close it and you are right back here. <span class="zrc-autosave-status">Form autosaves as you type (never bank numbers) — resume from the Queue tab.</span></span>
</p>
<p class="hint">After printing: deposit the paper draft, then mark it
<strong>Deposited</strong> and later <strong>Cleared</strong> in Tracking.
Deposit is not clearance — do not ship until cleared.</p>
</form>
</div>
<script>
(function(){var c=document.getElementById('zccShowAcct'),a=document.getElementById('zccAccount');
if(c&&a){c.addEventListener('change',function(){a.type=c.checked?'text':'password';});}
function pick(selId,fn){var el=document.getElementById(selId);if(!el)return;
el.addEventListener('change',function(){var o=el.options[el.selectedIndex];if(o&&o.value)fn(o.dataset);});}
pick('zccPickClient',function(d){var set=function(id,v){var e=document.getElementById(id);if(e)e.value=v||'';};
set('zccCust',d.name);set('zccAddr',d.address);set('zccCity',d.city);set('zccState',d.state);set('zccZip',d.postcode);set('zccPhone',d.phone);});
pick('zccPickPayee',function(d){var n=document.getElementById('zccPayee'),m=document.getElementById('zccMemo');
if(n)n.value=d.name||'';if(m&&d.memo)m.value=d.memo;});
pick('zccPickBank',function(d){var set=function(id,v){var e=document.getElementById(id);if(e)e.value=v||'';};
set('zccBank',d.name);set('zccBankAddr',d.address);set('zccBankCity',d.city);set('zccBankState',d.state);set('zccBankZip',d.postcode);set('zccBankPhone',d.phone);});
})();
</script>
<script>
(function(){var form=document.querySelector('form.zrc-autosave-form');if(!form)return;
var status=form.querySelector('.zrc-autosave-status'),timer=null,dirty=false,saving=false;
var skip={routing_number:1,account_number:1,fraction_number:1,customer_check_number:1,
reprint:1,reprint_reason:1,zrc_action:1};
function buildData(){var fd=new FormData();
form.querySelectorAll('input,select,textarea').forEach(function(el){
if(!el.name||skip[el.name]||el.name.indexOf('confirm_')===0)return;
if((el.type==='checkbox'||el.type==='radio')&&!el.checked)return;
fd.append(el.name,el.value);});
fd.set('zrc_action','autosave_paused');return fd;}
function custName(){var c=form.querySelector('[name="customer_name"]');
return c?c.value.trim():'';}
function save(useBeacon){if(!dirty||!custName())return;
if(useBeacon&&navigator.sendBeacon){navigator.sendBeacon(form.action,buildData());dirty=false;return;}
if(saving)return;saving=true;var fd=buildData();dirty=false;
fetch(form.action,{method:'POST',body:fd,credentials:'same-origin',
headers:{'X-Requested-With':'XMLHttpRequest'}})
.then(function(r){return r.json();})
.then(function(j){saving=false;
if(j&&j.ok){var sid=form.querySelector('[name="saved_id"]');
if(sid)sid.value=j.saved_id;
if(status)status.textContent='Autosaved '+j.saved_at+' — bank numbers NOT saved. Resume from the Queue tab if you get interrupted.';}
else if(status)status.textContent='Autosave paused — use Save draft & pause.';})
.catch(function(){saving=false;dirty=true;
if(status)status.textContent='Autosave could not reach the store — use Save draft & pause.';});}
function queue(){dirty=true;clearTimeout(timer);timer=setTimeout(function(){save(false);},1200);}
form.addEventListener('input',queue);form.addEventListener('change',queue);
var pv=form.querySelector('.zrc-preview-btn');
if(pv)pv.addEventListener('click',function(){clearTimeout(timer);dirty=true;save(false);});
window.addEventListener('pagehide',function(){save(true);});
})();
</script>
<?php } ?>
<?php if ($tab === 'dashboard') {
    $due = ZenxRemoteCheckManager::recurringList(true);
    $awaiting = ZenxRemoteCheckManager::awaitingOrders($s);
?>
<div class="zrc-card"><h2>Dashboard</h2>
<div class="zrc-grid">
<div><h3>Quick Check</h3><p class="hint">Fast manual draft — client, payee, amount, bank numbers typed once, print.</p>
<a class="zrc-btn good" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=quick'); ?>">Quick Check</a></div>
<div><h3>Single Check</h3><p class="hint">Full single draft for an order or manual, with saved client/payee/bank pickers and preview.</p>
<a class="zrc-btn good" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=print'); ?>">Single Check</a></div>
<div><h3>Recurring</h3><p class="hint"><?php echo count($due); ?> due now. Schedules only — every occurrence prints manually, bank numbers never stored.</p>
<a class="zrc-btn" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=recurring'); ?>">Recurring</a></div>
<div><h3>Clients / Banks / Payees</h3><p class="hint">Saved names and addresses to fill the print form. Banks save the bank <strong>name only</strong> — never routing/account numbers.</p>
<a class="zrc-btn" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=clients'); ?>">Clients</a>
<a class="zrc-btn" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=banks'); ?>">Banks</a>
<a class="zrc-btn" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=payees'); ?>">Payees</a></div>
<div><h3>Dashboard, Quick Check, Single, Recurring, Clients, Banks, Payees</h3>
<p><strong>Dashboard</strong> is the home screen: counts, due recurring drafts and awaiting
orders. <strong>Quick Check</strong> is the fast manual draft. <strong>Single Check</strong>
is the full form (order drafts, saved-party pickers, preview, reprint).
<strong>Recurring</strong> saves schedules only — each occurrence prints manually and the
next due date advances after printing. <strong>Clients</strong> (name/address),
<strong>Banks</strong> (bank name only) and <strong>Payees</strong> (name/default memo)
fill the print form; none of them store routing or account numbers.</p>
<h3>Printing</h3>
<p>Blank check stock, 100% / Actual size, MICR toner/ribbon for magnetic reading.
Style and offsets live in Printing / Settings; use Alignment to calibrate.</p>
<h3>Alignment</h3><p class="hint">Calibration sheet for your blank check stock and MICR band.</p>
<a class="zrc-btn" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=calibration'); ?>">Alignment</a></div>
<div><h3>Printing</h3><p class="hint">Check style, offsets, MICR size, payee and wording.</p>
<a class="zrc-btn" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=settings'); ?>">Printing / Settings</a>
<a class="zrc-btn grey" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=help'); ?>">Help</a></div>
</div></div>
<?php if ($due) { ?>
<div class="zrc-card"><h2>Recurring due now</h2>
<div class="zrc-table-wrap"><table><thead><tr><th>Client</th><th>Payee</th><th>Amount</th><th>Due</th><th></th></tr></thead><tbody>
<?php foreach ($due as $r) { ?><tr><td><?php echo zrc_e($r['client_name']); ?></td>
<td><?php echo zrc_e($r['payee_name']); ?></td><td><?php echo zrc_money($r['amount']); ?></td>
<td><?php echo zrc_e($r['next_due']); ?></td>
<td><a class="zrc-btn good" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=print&recurring_id=' . (int)$r['recurring_id']); ?>">Print</a></td></tr><?php } ?>
</tbody></table></div></div>
<?php } ?>
<?php if ($awaiting) { ?>
<div class="zrc-card"><h2>Awaiting check payment</h2>
<div class="zrc-table-wrap"><table><thead><tr><th>Order</th><th>Customer</th><th>Total</th><th>Draft</th><th></th></tr></thead><tbody>
<?php foreach (array_slice($awaiting, 0, 10) as $o) { ?><tr><td><strong>#<?php echo (int)$o['orders_id']; ?></strong></td>
<td><?php echo zrc_e($o['customers_name']); ?></td><td><?php echo zrc_money($o['order_total']); ?></td>
<td><?php echo !empty($o['draft_id']) ? '<span class="badge b-' . zrc_e($o['draft_status']) . '">#' . (int)$o['draft_number'] . ' ' . zrc_e($o['draft_status']) . '</span>' : '<span class="badge b-await">not printed</span>'; ?></td>
<td><a class="zrc-btn good" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=print&orders_id=' . (int)$o['orders_id']); ?>">Print draft</a></td></tr><?php } ?>
</tbody></table></div></div>
<?php } ?>
<?php } ?>

<?php if ($tab === 'quick') {
    $clients = ZenxRemoteCheckManager::parties('clients');
    $banks = ZenxRemoteCheckManager::parties('banks');
    $payees = ZenxRemoteCheckManager::parties('payees');
?>
<div class="zrc-card"><h2>Quick Check</h2>
<p class="hint">One manual draft, minimum fields. Bank numbers are typed once for this print
and <strong>never saved</strong>. For an order draft use Queue → Print draft (amount and
duplicate guard tie to the order).</p>
<form method="post" class="zrc-autosave-form" action="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=quick'); ?>" autocomplete="off">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="orders_id" value="0">
<input type="hidden" name="saved_id" value="0">
<input type="hidden" name="recurring_id" value="0">
<h3>Client / Payor</h3>
<div class="zrc-grid">
<div><label for="zqClient">Name</label>
<input type="text" id="zqClient" name="customer_name" list="zqClients" required>
<datalist id="zqClients"><?php foreach ($clients as $c) { ?><option value="<?php echo zrc_e($c['name']); ?>"><?php } ?></datalist></div>
<div><label for="zqAddr">Address</label><input type="text" id="zqAddr" name="customer_address"></div>
<div><label for="zqCity">City</label><input type="text" id="zqCity" name="customer_city"></div>
<div><label for="zqState">State</label><input type="text" id="zqState" name="customer_state"></div>
<div><label for="zqZip">ZIP</label><input type="text" id="zqZip" name="customer_postcode"></div>
<div><label for="zqPhone">Phone</label><input type="text" id="zqPhone" name="customer_phone"></div>
</div>
<h3>Bank</h3>
<div class="zrc-grid">
<div><label for="zqBank">Bank name</label>
<input type="text" id="zqBank" name="bank_name" list="zqBanks" autocomplete="off">
<datalist id="zqBanks"><?php foreach ($banks as $c) { ?><option value="<?php echo zrc_e($c['name']); ?>"><?php } ?></datalist></div>
<div><label for="zqBankAddr">Address</label><input type="text" id="zqBankAddr" name="bank_address"></div>
<div><label for="zqBankCity">City</label><input type="text" id="zqBankCity" name="bank_city"></div>
<div><label for="zqBankState">State</label><input type="text" id="zqBankState" name="bank_state"></div>
<div><label for="zqBankZip">ZIP</label><input type="text" id="zqBankZip" name="bank_postcode"></div>
<div><label for="zqBankPhone">Phone</label><input type="text" id="zqBankPhone" name="bank_phone"></div>
<div><label for="zqFraction">Fraction number (e.g. 63-1234/5678)</label>
<input type="text" id="zqFraction" name="fraction_number" autocomplete="off" spellcheck="false" placeholder="Printed top right, never saved"></div>
</div>
<h3>Check</h3>
<div class="zrc-grid">
<div><label for="zqPayee">Payee</label>
<input type="text" id="zqPayee" name="payee_name" list="zqPayees" value="<?php echo zrc_e(ZenxRemoteCheckManager::payeeName($s)); ?>" required>
<datalist id="zqPayees"><?php foreach ($payees as $c) { ?><option value="<?php echo zrc_e($c['name']); ?>"><?php } ?></datalist></div>
<div><label for="zqCheckNumber">Check # (top right of voided check)</label>
<input type="text" id="zqCheckNumber" name="customer_check_number" inputmode="numeric" autocomplete="off" spellcheck="false" placeholder="Printed top right + MICR serial - never saved"></div>
<div><label for="zqDate">Date</label><input type="text" id="zqDate" name="draft_date" value="<?php echo date('m/d/Y'); ?>"></div>
<div><label for="zqAmt">Amount ($)</label><input type="text" id="zqAmt" name="amount" inputmode="decimal" required></div>
<div><label for="zqMemo">Memo</label><input type="text" id="zqMemo" name="memo" value=""></div>
<div><label for="zqRouting">Routing number (9 digits)</label>
<input type="text" id="zqRouting" name="routing_number" inputmode="numeric" autocomplete="off" spellcheck="false" placeholder="Print time only - never saved"></div>
<div><label for="zqAccount">Account number</label>
<input type="password" id="zqAccount" name="account_number" inputmode="numeric" autocomplete="new-password" spellcheck="false" placeholder="Masked - never saved">
<label class="zrc-check"><input type="checkbox" id="zqShow"> Show account number</label></div>
<div><label for="zqSig">Signature line (not required)</label>
<input type="text" id="zqSig" name="signature_text" value="<?php echo zrc_e($s['signature_text']); ?>"></div>
<div><label for="zqInd">Indemnification</label>
<input type="text" id="zqInd" name="indemnification_text" value="<?php echo zrc_e($s['indemnification_text']); ?>"></div>
</div>
<?php if ((string)$s['require_confirmations'] === '1') { ?>
<label class="zrc-check"><input type="checkbox" name="confirm_authorization" value="1" required>
Signed authorization received for this amount/payee</label>
<label class="zrc-check"><input type="checkbox" name="confirm_voided" value="1" required>
Voided check checked; name matches the client</label>
<label class="zrc-check"><input type="checkbox" name="confirm_amount" value="1" required>
Amount matches the authorization</label>
<?php } ?>
<p style="margin-top:14px"><button type="submit" name="zrc_action" value="print_draft" class="good"
 onclick="return confirm('Print this Quick Check draft now? Bank numbers are not saved.');">Print Quick Check PDF</button>
<button type="submit" name="zrc_action" value="preview_draft" class="pill-outline zrc-preview-btn" formnovalidate formtarget="_blank">Preview (VOID)</button>
<button type="submit" name="zrc_action" value="save_paused" class="pill-outline" formnovalidate>Save draft &amp; pause</button> <span class="hint">Preview opens in a new tab — close it and you are right back here. <span class="zrc-autosave-status">Form autosaves as you type (never bank numbers).</span></span></p>
</form></div>
<script>(function(){var c=document.getElementById('zqShow'),a=document.getElementById('zqAccount');
if(c&&a)c.addEventListener('change',function(){a.type=c.checked?'text':'password';});})();</script>
<script>
(function(){var form=document.querySelector('form.zrc-autosave-form');if(!form)return;
var status=form.querySelector('.zrc-autosave-status'),timer=null,dirty=false,saving=false;
var skip={routing_number:1,account_number:1,fraction_number:1,customer_check_number:1,
reprint:1,reprint_reason:1,zrc_action:1};
function buildData(){var fd=new FormData();
form.querySelectorAll('input,select,textarea').forEach(function(el){
if(!el.name||skip[el.name]||el.name.indexOf('confirm_')===0)return;
if((el.type==='checkbox'||el.type==='radio')&&!el.checked)return;
fd.append(el.name,el.value);});
fd.set('zrc_action','autosave_paused');return fd;}
function custName(){var c=form.querySelector('[name="customer_name"]');
return c?c.value.trim():'';}
function save(useBeacon){if(!dirty||!custName())return;
if(useBeacon&&navigator.sendBeacon){navigator.sendBeacon(form.action,buildData());dirty=false;return;}
if(saving)return;saving=true;var fd=buildData();dirty=false;
fetch(form.action,{method:'POST',body:fd,credentials:'same-origin',
headers:{'X-Requested-With':'XMLHttpRequest'}})
.then(function(r){return r.json();})
.then(function(j){saving=false;
if(j&&j.ok){var sid=form.querySelector('[name="saved_id"]');
if(sid)sid.value=j.saved_id;
if(status)status.textContent='Autosaved '+j.saved_at+' — bank numbers NOT saved. Resume from the Queue tab if you get interrupted.';}
else if(status)status.textContent='Autosave paused — use Save draft & pause.';})
.catch(function(){saving=false;dirty=true;
if(status)status.textContent='Autosave could not reach the store — use Save draft & pause.';});}
function queue(){dirty=true;clearTimeout(timer);timer=setTimeout(function(){save(false);},1200);}
form.addEventListener('input',queue);form.addEventListener('change',queue);
var pv=form.querySelector('.zrc-preview-btn');
if(pv)pv.addEventListener('click',function(){clearTimeout(timer);dirty=true;save(false);});
window.addEventListener('pagehide',function(){save(true);});
})();
</script>
<?php } ?>

<?php if ($tab === 'recurring') {
    $list = ZenxRemoteCheckManager::recurringList(false);
    $edit = ZenxRemoteCheckManager::recurring((int)($_GET['edit_id'] ?? 0));
    $clients = ZenxRemoteCheckManager::parties('clients');
    $banks = ZenxRemoteCheckManager::parties('banks');
    $payees = ZenxRemoteCheckManager::parties('payees');
?>
<div class="zrc-card"><h2>Recurring drafts</h2>
<p class="hint">Schedules only — nothing prints or debits automatically. When one is due,
Print opens the Single Check form prefilled; bank numbers are typed then and never stored.
Printing advances the next due date.</p>
<div class="zrc-table-wrap"><table>
<thead><tr><th>Client</th><th>Payee</th><th>Amount</th><th>Frequency</th><th>Next due</th><th>Printed</th><th>Active</th><th></th></tr></thead><tbody>
<?php if (!$list) { ?><tr><td colspan="8" class="zrc-empty">No recurring schedules yet.</td></tr><?php } ?>
<?php foreach ($list as $r) { $isDue = $r['active'] && $r['next_due'] && $r['next_due'] <= date('Y-m-d'); ?>
<tr><td><?php echo zrc_e($r['client_name']); ?></td><td><?php echo zrc_e($r['payee_name']); ?></td>
<td><?php echo zrc_money($r['amount']); ?></td><td><?php echo zrc_e($r['frequency']); ?></td>
<td><?php echo zrc_e($r['next_due'] ?: '—'); ?><?php echo $isDue ? ' <span class="badge b-await">due</span>' : ''; ?></td>
<td><?php echo (int)$r['occurrences_printed']; ?><?php echo $r['last_printed_at'] ? '<br><span class="hint">' . zrc_e($r['last_printed_at']) . '</span>' : ''; ?></td>
<td><?php echo $r['active'] ? 'Yes' : 'No'; ?></td>
<td class="zrc-actions">
<a class="zrc-btn good" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=print&recurring_id=' . (int)$r['recurring_id']); ?>">Print</a>
<a class="zrc-btn" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=recurring&edit_id=' . (int)$r['recurring_id']); ?>">Edit</a>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=recurring'); ?>">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="recurring_id" value="<?php echo (int)$r['recurring_id']; ?>">
<button type="submit" name="zrc_action" value="delete_recurring" class="grey"
 onclick="return confirm('Delete this recurring schedule? Printed drafts stay in Tracking.');">Delete</button></form>
</td></tr><?php } ?>
</tbody></table></div></div>
<div class="zrc-card"><h2><?php echo $edit ? 'Edit recurring schedule' : 'Add recurring schedule'; ?></h2>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=recurring'); ?>" autocomplete="off">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="recurring_id" value="<?php echo $edit ? (int)$edit['recurring_id'] : 0; ?>">
<div class="zrc-grid">
<div><label>Client name</label><input type="text" name="client_name" list="zrClients" value="<?php echo zrc_e($edit['client_name'] ?? ''); ?>" required>
<datalist id="zrClients"><?php foreach ($clients as $c) { ?><option value="<?php echo zrc_e($c['name']); ?>"><?php } ?></datalist></div>
<div><label>Payee</label><input type="text" name="payee_name" list="zrPayees" value="<?php echo zrc_e($edit['payee_name'] ?? ZenxRemoteCheckManager::payeeName($s)); ?>" required>
<datalist id="zrPayees"><?php foreach ($payees as $c) { ?><option value="<?php echo zrc_e($c['name']); ?>"><?php } ?></datalist></div>
<div><label>Amount ($)</label><input type="text" name="amount" inputmode="decimal" value="<?php echo zrc_e($edit['amount'] ?? ''); ?>" required></div>
<div><label>Bank name (name only)</label><input type="text" name="bank_name" list="zrBanks" value="<?php echo zrc_e($edit['bank_name'] ?? ''); ?>">
<datalist id="zrBanks"><?php foreach ($banks as $c) { ?><option value="<?php echo zrc_e($c['name']); ?>"><?php } ?></datalist></div>
<div><label>Frequency</label><select name="frequency">
<?php foreach (ZenxRemoteCheckManager::recurringFrequencyChoices() as $f) { ?>
<option value="<?php echo $f; ?>" <?php echo (($edit['frequency'] ?? ZenxRemoteCheckManager::defaultFrequency()) === $f) ? 'selected' : ''; ?>><?php echo ucfirst($f); ?></option><?php } ?>
</select></div>
<div><label>Next due (YYYY-MM-DD)</label><input type="text" name="next_due" value="<?php echo zrc_e($edit['next_due'] ?? date('Y-m-d')); ?>"></div>
<div><label>End date (optional)</label><input type="text" name="end_date" value="<?php echo zrc_e($edit['end_date'] ?? ''); ?>"></div>
<div><label>Memo</label><input type="text" name="memo" value="<?php echo zrc_e($edit['memo'] ?? ''); ?>"></div>
<div><label>Client address (printed)</label><textarea name="customer_address" rows="2"><?php echo zrc_e($edit['customer_address'] ?? ''); ?></textarea></div>
<div><label>Notes</label><input type="text" name="notes" value="<?php echo zrc_e($edit['notes'] ?? ''); ?>">
<label class="zrc-check"><input type="checkbox" name="active" value="1" <?php echo (!$edit || $edit['active']) ? 'checked' : ''; ?>> Active</label></div>
</div>
<p class="hint">No routing/account fields here on purpose — they are typed at each print and discarded.</p>
<button type="submit" name="zrc_action" value="save_recurring" class="good">Save schedule</button>
<?php if ($edit) { ?><a class="zrc-btn grey" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=recurring'); ?>">Cancel edit</a><?php } ?>
</form></div>
<?php } ?>

<?php if (in_array($tab, ['clients', 'banks', 'payees'], true)) {
    $kind = $tab;
    $fields = ZenxRemoteCheckManager::partyFields($kind);
    $list = ZenxRemoteCheckManager::parties($kind);
    $edit = ZenxRemoteCheckManager::party($kind, (int)($_GET['edit_id'] ?? 0));
    $titles = ['clients' => 'Clients', 'banks' => 'Banks', 'payees' => 'Payees'];
    $labels = ['name' => 'Name', 'company' => 'Company', 'address' => 'Address', 'city' => 'City',
        'state' => 'State', 'postcode' => 'ZIP', 'email' => 'Email', 'phone' => 'Phone',
        'default_memo' => 'Default memo', 'notes' => 'Notes'];
?>
<div class="zrc-card"><h2><?php echo $titles[$kind]; ?></h2>
<?php if ($kind === 'banks') { ?><div class="zrc-note">Bank <strong>name/address/phone only</strong>.
Routing and account numbers are never saved here or anywhere in Check Generator —
they are typed at print time and discarded.</div><?php } ?>
<?php if ($kind === 'clients') { ?><p class="hint">Account holders drafts are drawn on. Name/address only — no bank numbers.</p><?php } ?>
<?php if ($kind === 'payees') { ?><p class="hint">Who drafts are payable to, with an optional default memo.</p><?php } ?>
<div class="zrc-table-wrap"><table><thead><tr>
<?php foreach ($fields as $f) { ?><th><?php echo $labels[$f] ?? $f; ?></th><?php } ?><th></th>
</tr></thead><tbody>
<?php if (!$list) { ?><tr><td colspan="<?php echo count($fields) + 1; ?>" class="zrc-empty">None saved yet.</td></tr><?php } ?>
<?php foreach ($list as $row) { ?><tr>
<?php foreach ($fields as $f) { ?><td><?php echo zrc_e($row[$f] ?? ''); ?></td><?php } ?>
<td class="zrc-actions">
<a class="zrc-btn" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=' . $kind . '&edit_id=' . (int)$row[rtrim($kind, 's') . '_id']); ?>">Edit</a>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=' . $kind); ?>">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="kind" value="<?php echo $kind; ?>">
<input type="hidden" name="party_id" value="<?php echo (int)$row[rtrim($kind, 's') . '_id']; ?>">
<button type="submit" name="zrc_action" value="delete_party" class="grey"
 onclick="return confirm('Delete this <?php echo rtrim($kind, 's'); ?>?');">Delete</button></form>
</td></tr><?php } ?>
</tbody></table></div></div>
<div class="zrc-card"><h2><?php echo $edit ? 'Edit' : 'Add'; ?> <?php echo rtrim($titles[$kind], 's'); ?></h2>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=' . $kind); ?>" autocomplete="off">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="kind" value="<?php echo $kind; ?>">
<input type="hidden" name="party_id" value="<?php echo $edit ? (int)$edit[rtrim($kind, 's') . '_id'] : 0; ?>">
<div class="zrc-grid">
<?php foreach ($fields as $f) { ?>
<div><label><?php echo $labels[$f] ?? $f; ?><?php echo $f === 'name' ? ' *' : ''; ?></label>
<input type="text" name="<?php echo $f; ?>" value="<?php echo zrc_e($edit[$f] ?? ''); ?>" <?php echo $f === 'name' ? 'required' : ''; ?>></div>
<?php } ?>
</div>
<p><button type="submit" name="zrc_action" value="save_party" class="good">Save</button>
<?php if ($edit) { ?><a class="zrc-btn grey" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=' . $kind); ?>">Cancel edit</a><?php } ?></p>
</form></div>
<?php } ?>

<?php if ($tab === 'tracking') {
    $filter = (string)($_GET['filter'] ?? 'open');
    if (!in_array($filter, ['open', 'all', 'printed', 'deposited', 'cleared', 'returned', 'voided'], true)) $filter = 'open';
    $drafts = ZenxRemoteCheckManager::drafts($filter);
?>
<div class="zrc-chips">
<?php foreach (['open' => 'Open (printed/deposited)', 'all' => 'All', 'printed' => 'Printed',
    'deposited' => 'Deposited', 'cleared' => 'Cleared', 'returned' => 'Returned',
    'voided' => 'Voided'] as $k => $label) { ?>
<a class="zrc-chip<?php echo $filter === $k ? ' active' : ''; ?>" href="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=tracking&filter=' . $k); ?>"><?php echo $label; ?></a>
<?php } ?>
</div>
<div class="zrc-card">
<h2>Draft tracking</h2>
<p class="hint">Printed → Deposited → <strong>Cleared</strong> releases the order to <?php echo zrc_e($releaseName); ?>
(if enabled in Settings). Returned moves it back to <?php echo zrc_e($awaitingName); ?>.
No bank numbers are shown here because none are stored.</p>
<div class="zrc-table-wrap"><table>
<thead><tr><th>Draft</th><th>Customer / Payee</th><th>Amount</th><th>Status</th><th>History</th><th>Actions</th></tr></thead>
<tbody>
<?php if (!$drafts) { ?><tr><td colspan="6" class="zrc-empty">No drafts here yet.</td></tr><?php } ?>
<?php foreach ($drafts as $d) { ?>
<tr>
<td><strong>#<?php echo (int)$d['draft_number']; ?></strong>
<?php if ((int)$d['orders_id'] > 0) { ?><br><span class="hint">Order #<?php echo (int)$d['orders_id']; ?></span><?php } ?>
<br><span class="hint"><?php echo zrc_e($d['memo']); ?></span></td>
<td><?php echo zrc_e($d['customer_name']); ?><br><span class="hint">to <?php echo zrc_e($d['payee_name']); ?></span></td>
<td><?php echo zrc_money($d['amount']); ?></td>
<td><span class="badge b-<?php echo zrc_e($d['status']); ?>"><?php echo zrc_e($d['status']); ?></span></td>
<td class="hint">
Printed <?php echo zrc_e($d['printed_at']); ?> by <?php echo zrc_e($d['printed_by']); ?>
<?php if ($d['deposited_at']) { ?><br>Deposited <?php echo zrc_e($d['deposited_at']); ?>
<?php echo $d['deposit_channel'] ? '(' . zrc_e($d['deposit_channel']) . ')' : ''; ?>
<br>Expected clear <?php echo zrc_e($d['expected_clear_date']); ?><?php } ?>
<?php if ($d['cleared_at']) { ?><br>Cleared <?php echo zrc_e($d['cleared_at']); ?> by <?php echo zrc_e($d['cleared_by']); ?><?php } ?>
<?php if ($d['returned_at']) { ?><br>Returned <?php echo zrc_e($d['returned_at']); ?> <?php echo zrc_e($d['return_reason']); ?>
fee <?php echo zrc_money($d['return_fee']); ?><?php } ?>
<?php if ($d['voided_at']) { ?><br>Voided <?php echo zrc_e($d['voided_at']); ?> <?php echo zrc_e($d['void_reason']); ?><?php } ?>
</td>
<td class="zrc-actions">
<?php if ($d['status'] === 'printed') { ?>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=tracking'); ?>">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="draft_id" value="<?php echo (int)$d['draft_id']; ?>">
<?php $depositChannels = ZenxRemoteCheckManager::depositChannels(); if ($depositChannels) { ?>
<select name="channel"><option value="">Deposit channel…</option>
<?php foreach ($depositChannels as $dc) { ?><option value="<?php echo zrc_e($dc); ?>"><?php echo zrc_e($dc); ?></option><?php } ?>
</select>
<?php } else { ?>
<input type="text" name="channel" placeholder="Deposit channel (branch, etc.)">
<?php } ?>
<button type="submit" name="zrc_action" value="deposit">Mark deposited</button></form>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=tracking'); ?>">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="draft_id" value="<?php echo (int)$d['draft_id']; ?>">
<input type="text" name="reason" placeholder="Void reason">
<button type="submit" name="zrc_action" value="void" class="grey"
 onclick="return confirm('Void draft #<?php echo (int)$d['draft_number']; ?>? Destroy the paper draft.');">Void</button></form>
<?php } ?>
<?php if (in_array($d['status'], ['printed', 'deposited'], true)) { ?>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=tracking'); ?>">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="draft_id" value="<?php echo (int)$d['draft_id']; ?>">
<button type="submit" name="zrc_action" value="clear" class="good"
 onclick="return confirm('Funds for draft #<?php echo (int)$d['draft_number']; ?> have CLEARED (not just deposited)? This releases the order.');">Mark cleared</button></form>
<?php } ?>
<?php if (in_array($d['status'], ['deposited', 'cleared'], true)) { ?>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=tracking'); ?>">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<input type="hidden" name="draft_id" value="<?php echo (int)$d['draft_id']; ?>">
<input type="text" name="reason" placeholder="Return reason (NSF, closed…)">
<input type="text" name="fee" value="<?php echo zrc_e($s['returned_fee']); ?>" style="width:80px" title="Returned fee">
<button type="submit" name="zrc_action" value="return" class="danger"
 onclick="return confirm('Mark draft #<?php echo (int)$d['draft_number']; ?> RETURNED by the bank?');">Mark returned</button></form>
<?php } ?>
</td>
</tr>
<?php } ?>
</tbody></table></div>
</div>
<?php } ?>

<?php if ($tab === 'calibration') { ?>
<div class="zrc-card">
<h2>Alignment / calibration</h2>
<p>Print the calibration sheet on plain paper at <strong>100% / Actual size</strong>
(never “Fit to page”), lay it over a blank check from your stock, and check the outlined
face and MICR band line up. Adjust offsets in Settings (hundredths of an inch:
+10 = 0.10″ right/down), then reprint.</p>
<p class="hint">Current: style <strong><?php echo zrc_e($s['check_style']); ?></strong>,
align X <?php echo (int)$s['align_x']; ?>, Y <?php echo (int)$s['align_y']; ?>,
MICR X <?php echo (int)$s['micr_align_x']; ?>, Y <?php echo (int)$s['micr_align_y']; ?>,
MICR size <?php echo (int)$s['micr_font_size']; ?>pt.
Use blank check stock and, for magnetic reading, MICR toner/ribbon.
Confirm your bank accepts remotely created checks through your deposit channel before relying on this for a large order.</p>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=calibration'); ?>">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<button type="submit" name="zrc_action" value="calibration_pdf" class="good">Print calibration sheet (PDF)</button>
</form>
</div>
<?php } ?>

<?php if ($tab === 'settings') {
    $rows = [
        ['enabled', 'Enable Check Generator', 'checkbox', 'Master switch for printing drafts.'],
        ['payee_name', 'Default payee', 'text', 'Blank uses the Check Payment payee, then the store name.'],
        ['indemnification_text', 'Indemnification text', 'textarea', 'Printed in the signature area of every draft.'],
        ['signature_text', 'Signature-area text', 'text', 'Printed above the signature line.'],
        ['check_style', 'Check stock style', 'style', 'Where the check sits on the sheet.'],
        ['align_x', 'Align X (hundredths of an inch)', 'number', 'Whole check face, + moves right.'],
        ['align_y', 'Align Y (hundredths of an inch)', 'number', 'Whole check face, + moves down.'],
        ['micr_align_x', 'MICR align X (hundredths)', 'number', 'MICR line only, extra offset.'],
        ['micr_align_y', 'MICR align Y (hundredths)', 'number', 'MICR line only, extra offset.'],
        ['micr_font_size', 'MICR font size (pt)', 'number', '8–16, default 12.'],
        ['print_customer_address', 'Print customer address', 'checkbox', 'Top-left block under the customer name.'],
        ['print_bank_name', 'Print bank name', 'checkbox', 'Bank name typed on the print form.'],
        ['require_confirmations', 'Require print confirmations', 'checkbox', 'Authorization + voided check + amount ticks before printing.'],
        ['release_on_clear', 'Release order on cleared', 'checkbox', 'Move the awaiting order to the release status when marked cleared.'],
        ['awaiting_status_id', 'Awaiting status ID (0 = auto)', 'number', '0 finds the awaiting status name below. Default: 0.'],
        ['awaiting_status_name', 'Awaiting status name', 'text', 'Order status name for orders waiting on a check. Default: Awaiting Check Payment.'],
        ['release_status_id', 'Release status ID (0 = auto)', 'number', '0 finds the release status name below. Default: 0.'],
        ['release_status_name', 'Release status name', 'text', 'Order status name an order moves to when funds clear. Default: Processing.'],
        ['order_memo_template', 'Order memo template', 'text', 'Memo prefilled on an order draft; {order_id} is replaced with the order number. Default: Order #{order_id}.'],
        ['queue_limit', 'Queue orders shown', 'number', 'Most awaiting orders listed in the Queue. Default: 100.'],
        ['drafts_limit', 'Tracking drafts shown', 'number', 'Most drafts listed in Tracking. Default: 200.'],
        ['audit_limit', 'Audit rows shown', 'number', 'Most audit rows listed. Default: 200.'],
        ['recurring_frequencies', 'Recurring frequencies offered', 'text', 'Comma list from weekly, biweekly, monthly, quarterly, yearly. Default: weekly,biweekly,monthly,quarterly,yearly.'],
        ['recurring_default_frequency', 'Recurring default frequency', 'text', 'Pre-selected frequency for a new schedule; must be in the list above. Default: monthly.'],
        ['deposit_channels', 'Deposit channels', 'text', 'Comma list offered when marking a draft deposited. Blank = free text as before. Default: (blank).'],
        ['expected_clear_days', 'Expected clear days', 'number', 'Shown after deposit; clearance is still confirmed by staff.'],
        ['returned_fee', 'Default returned-check fee', 'text', 'Prefilled on the return form.'],
        ['next_draft_number', 'Next draft number', 'number', 'Never rewinds below numbers already issued.'],
        ['alert_banner_enabled', 'Show awaiting-check banner', 'checkbox', 'Banner at the top of the Orders page. Off = don\'t show the banner at all; the queue still works. Default: on.'],
        ['alert_snooze_days', 'Remind-me-in day choices', 'text', 'Your own snooze choices for the banner, comma list of days (1-365, up to 10). Default: 5,10,15,20,25.'],
    ];
?>
<div class="zrc-card">
<h2>Printing / Settings</h2>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_REMOTE_CHECK, 'tab=settings'); ?>">
<input type="hidden" name="securityToken" value="<?php echo $token; ?>">
<?php foreach ($rows as [$key, $label, $type, $help]) { ?>
<div class="zrc-set-row">
<div class="zrc-set-label"><label for="zrc_<?php echo $key; ?>"><?php echo $label; ?></label>
<span class="help"><?php echo $help; ?></span></div>
<div class="zrc-set-field">
<?php if ($type === 'checkbox') { ?>
<label class="zrc-check"><input type="checkbox" id="zrc_<?php echo $key; ?>" name="<?php echo $key; ?>" value="1"
<?php echo ((string)$s[$key] === '1') ? 'checked' : ''; ?>> Yes</label>
<?php } elseif ($type === 'textarea') { ?>
<textarea id="zrc_<?php echo $key; ?>" name="<?php echo $key; ?>" rows="2"><?php echo zrc_e($s[$key]); ?></textarea>
<?php } elseif ($type === 'style') { ?>
<select id="zrc_<?php echo $key; ?>" name="<?php echo $key; ?>">
<?php foreach (['voucher_top' => 'Voucher — check on top', 'voucher_middle' => 'Voucher — check in middle',
    'voucher_bottom' => 'Voucher — check on bottom', 'three_per_page' => '3-per-page business'] as $v => $l) { ?>
<option value="<?php echo $v; ?>" <?php echo $s[$key] === $v ? 'selected' : ''; ?>><?php echo $l; ?></option>
<?php } ?></select>
<?php } else { ?>
<input type="text" id="zrc_<?php echo $key; ?>" name="<?php echo $key; ?>" value="<?php echo zrc_e($s[$key]); ?>">
<?php } ?>
</div></div>
<?php } ?>
<div class="zrc-savebar"><span class="hint">Bank numbers are never a setting — they are typed per print and discarded.</span>
<button type="submit" name="zrc_action" value="save_settings" class="good">Save settings</button></div>
</form>
</div>
<?php } ?>

<?php if ($tab === 'audit') {
    $rows = [];
    $r = $db->Execute("SELECT * FROM " . ZenxRemoteCheckManager::tables()['audit']
        . " ORDER BY audit_id DESC LIMIT "
        . max(1, min(5000, (int)($s['audit_limit'] ?? 200))));
    while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
?>
<div class="zrc-card"><h2>Audit log</h2>
<p class="hint">Who printed/deposited/cleared/returned/voided what. Bank numbers never appear here.</p>
<div class="zrc-table-wrap"><table>
<thead><tr><th>When</th><th>Admin</th><th>Action</th><th>Order</th><th>Detail</th></tr></thead><tbody>
<?php if (!$rows) { ?><tr><td colspan="5" class="zrc-empty">Nothing yet.</td></tr><?php } ?>
<?php foreach ($rows as $a) { ?>
<tr><td><?php echo zrc_e($a['date_added']); ?></td><td><?php echo zrc_e($a['admin_name']); ?></td>
<td><?php echo zrc_e($a['action']); ?></td>
<td><?php echo (int)$a['orders_id'] > 0 ? '#' . (int)$a['orders_id'] : '—'; ?></td>
<td><?php echo zrc_e($a['detail']); ?></td></tr>
<?php } ?>
</tbody></table></div></div>
<?php } ?>

<?php if ($tab === 'help') { ?>
<div class="zrc-card"><h2>Help</h2>
<h3>What this is</h3>
<p>A remotely created check (demand draft): with the customer's signed authorization and a
voided check, you print a paper draft drawn on the customer's account and deposit it.
It is not ACH and it does not move money by itself — your bank collects it like a check.</p>
<h3>Workflow</h3>
<ol>
<li>Customer checks out with Check Payment; order sits in <strong><?php echo zrc_e($awaitingName); ?></strong> (do not ship).</li>
<li>Signed authorization + voided check come back. Verify the authorization covers creating a draft for that exact amount/payee and the name matches.</li>
<li>Queue → <strong>Print draft</strong>. Type routing/account from the voided check (never saved), tick the confirmations, print on blank check stock at 100%.</li>
<li>Deposit the paper draft through a channel your bank accepts for remotely created checks (some mobile-deposit services exclude them — ask first, especially on a large order).</li>
<li>Tracking → <strong>Mark deposited</strong>. When the bank confirms funds have <strong>cleared</strong> (not just provisionally credited), <strong>Mark cleared</strong> — the order releases to <?php echo zrc_e($releaseName); ?>.</li>
<li>If it comes back, <strong>Mark returned</strong> with the reason/fee; the order goes back to <?php echo zrc_e($awaitingName); ?>.</li>
</ol>
<h3>Security</h3>
<ul>
<li>Routing/account numbers exist only in the one print request. They are not stored in the database (not even last-4), not logged, not in filenames, and not repopulated after an error.</li>
<li>Keep the signed authorization + voided-check copy with the order record (at least two years, or longer if your bank/accountant requires).</li>
<li>One live draft per order: a reprint voids the first draft, needs a reason + destroyed confirmation, and issues a new draft number. Deposited/cleared drafts cannot reprint.</li>
<li>Use blank check stock and MICR toner/ribbon for magnetic reading; run the Calibration tab first and test acceptance with your bank on a small draft before a large one.</li>
</ul>
<h3>Dashboard, Quick Check, Single, Recurring, Clients, Banks, Payees</h3>
<p><strong>Dashboard</strong> is the home screen: counts, due recurring drafts and awaiting
orders. <strong>Quick Check</strong> is the fast manual draft. <strong>Single Check</strong>
is the full form (order drafts, saved-party pickers, preview, reprint).
<strong>Recurring</strong> saves schedules only — each occurrence prints manually and the
next due date advances after printing. <strong>Clients</strong> (name/address),
<strong>Banks</strong> (bank name only) and <strong>Payees</strong> (name/default memo)
fill the print form; none of them store routing or account numbers.</p>
<h3>Printing</h3>
<p>Blank check stock, 100% / Actual size, MICR toner/ribbon for magnetic reading.
Style and offsets live in Printing / Settings; use Alignment to calibrate.</p>
<h3>Alignment</h3>
<p>Calibration tab → print at 100%, overlay on blank stock, adjust Align/MICR offsets in
Settings (hundredths of an inch), reprint. Preview on the print form uses sample bank
numbers and a VOID watermark — it never previews real numbers.</p>
</div>
<?php } ?>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
