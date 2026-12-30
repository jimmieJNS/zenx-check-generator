<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

class ScriptedInstaller extends ScriptedInstallBase
{
    protected function executeInstall()
    {
        global $db;
        $db->Execute("CREATE TABLE IF NOT EXISTS " . (defined('DB_PREFIX') ? DB_PREFIX : '') . "zenx_check_alert_snoozes (admin_id int NOT NULL, alert_key int NOT NULL, snooze_until date NOT NULL, date_created datetime NOT NULL, PRIMARY KEY (admin_id, alert_key)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        if (!defined('IS_ADMIN_FLAG')) define('IS_ADMIN_FLAG', true);
        require_once dirname(__DIR__) . '/catalog/includes/classes/ZenxRemoteCheckManager.php';
        ZenxRemoteCheckManager::ensureSchema();
        zen_deregister_admin_pages(['toolsZenxRemoteCheck', 'toolsZenxCheckComposer']);
        // v1.0.9 rename: drop the old plugin registration (data tables migrated by ensureSchema)
        $db->Execute("DELETE FROM plugin_control WHERE unique_key = 'ZenxCheckComposer'");
        $db->Execute("DELETE FROM " . TABLE_ADMIN_PAGES_TO_PROFILES . " WHERE page_key = 'toolsZenxCheckComposer'");
        zen_register_admin_page('toolsZenxRemoteCheck', 'BOX_TOOLS_ZENX_REMOTE_CHECK',
            'FILENAME_ZENX_REMOTE_CHECK', '', 'tools', 'Y', 24);
        $db->Execute("INSERT IGNORE INTO " . TABLE_ADMIN_PAGES_TO_PROFILES . " (profile_id, page_key)"
            . " VALUES (1, 'toolsZenxRemoteCheck')");
        parent::executeInstall();
    }
    protected function executeUpgrade($oldVersion = null)
    {
        $this->executeInstall();
        parent::executeUpgrade($oldVersion);
    }
    protected function executeUninstall()
    {
        // Draft/tracking/audit data kept on uninstall (financial records).
        zen_deregister_admin_pages(['toolsZenxRemoteCheck', 'toolsZenxCheckComposer']);
        // v1.0.9 rename: drop the old plugin registration (data tables migrated by ensureSchema)
        $db->Execute("DELETE FROM plugin_control WHERE unique_key = 'ZenxCheckComposer'");
        $db->Execute("DELETE FROM " . TABLE_ADMIN_PAGES_TO_PROFILES . " WHERE page_key = 'toolsZenxCheckComposer'");
        parent::executeUninstall();
    }
}
