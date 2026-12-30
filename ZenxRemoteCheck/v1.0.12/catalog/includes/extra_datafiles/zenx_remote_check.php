<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/** zenX Check Generator: filenames + tables. */
if (!defined('FILENAME_ZENX_REMOTE_CHECK')) define('FILENAME_ZENX_REMOTE_CHECK', 'zenx_remote_check');
if (!defined('TABLE_ZENX_CHECK_DRAFTS')) define('TABLE_ZENX_CHECK_DRAFTS', DB_PREFIX . 'zenx_check_drafts');
if (!defined('TABLE_ZENX_REMOTE_CHECK_SETTINGS')) define('TABLE_ZENX_REMOTE_CHECK_SETTINGS', DB_PREFIX . 'zenx_remote_check_settings');
if (!defined('TABLE_ZENX_REMOTE_CHECK_AUDIT')) define('TABLE_ZENX_REMOTE_CHECK_AUDIT', DB_PREFIX . 'zenx_remote_check_audit');
