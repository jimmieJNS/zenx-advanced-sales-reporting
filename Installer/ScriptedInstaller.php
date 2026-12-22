<?php
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX Advanced Sales Reporting installer (v1.2.5).
 * Creates Configuration > zenX Advanced Sales Reporting settings and the
 * Reports > zenX Advanced Sales Reporting admin page. No tables: reporting
 * is read-only. Uninstall deregisters the page and settings.
 */
class ScriptedInstaller extends ScriptedInstallBase
{
    private function installSettings(): void
    {
        $groupId = $this->addConfigurationGroup([
            'configuration_group_title' => 'zenX Advanced Sales Reporting',
            'configuration_group_description' => 'Sales, profit, cashier and tender reporting settings',
            'visible' => 1,
        ]);
        $bool = "zen_cfg_select_option(['true', 'false'], ";
        $settings = [
            'ZENX_SALES_REPORT_ENABLED' => ['Advanced Sales Reporting Enabled', 'true', 'Enable zenX Advanced Sales Reporting.', $bool],
            'ZENX_SALES_REPORT_TIMEZONE' => ['Store Timezone', '',
                'Timezone for trend graph ranges (e.g. America/New_York). Blank uses the server timezone. Set this if hourly/daily graphs show the wrong day.', null],
            'ZENX_SALES_REPORT_EXCLUDED_STATUSES' => ['Excluded Order Status IDs', '8,9,12',
                'Comma-separated order status IDs left out of reports by default (8 Cancelled, 9 Refunded, 12 Quote Only on a standard install).', null],
            'ZENX_SALES_REPORT_LOW_MARGIN' => ['Low Margin Highlight %', '10',
                'Product/category/manufacturer rows with margin under this percent are highlighted.', null],
            'ZENX_SALES_REPORT_ACCT_GRANULARITY' => ['Accounting Journal Granularity', 'daily',
                'Accounting export journal entries: daily (one per day) or period (one for the whole range).',
                "zen_cfg_select_option(['daily', 'period'], "],
            'ZENX_SALES_REPORT_ACCT_XERO_TAX_RATE' => ['Xero Tax Rate Name', 'Tax Exempt',
                'Tax rate name written into the Xero manual-journal export; must match a tax rate in Xero.', null],
            'ZENX_SALES_REPORT_ACCT_CLEARING' => ['Accounting Account: Clearing', 'Undeposited Funds|1000',
                'Name|Code for the clearing/undeposited-funds account debited in accounting exports.', null],
            'ZENX_SALES_REPORT_ACCT_SALES' => ['Accounting Account: Merchandise Sales', 'Merchandise Sales|4000',
                'Name|Code for merchandise sales income.', null],
            'ZENX_SALES_REPORT_ACCT_LABOR' => ['Accounting Account: Labor Income', 'Labor Income|4100',
                'Name|Code for labor/service income.', null],
            'ZENX_SALES_REPORT_ACCT_SHIPPING' => ['Accounting Account: Shipping Income', 'Shipping Income|4200',
                'Name|Code for shipping charged to customers.', null],
            'ZENX_SALES_REPORT_ACCT_TAX' => ['Accounting Account: Sales Tax Payable', 'Sales Tax Payable|2200',
                'Name|Code for sales tax collected, owed to the state.', null],
            'ZENX_SALES_REPORT_ACCT_DISCOUNTS' => ['Accounting Account: Discounts Given', 'Discounts Given|4900',
                'Name|Code for coupons, discounts and store credit given.', null],
            'ZENX_SALES_REPORT_ACCT_FEES' => ['Accounting Account: Fees & Surcharges', 'Fees & Surcharges|4300',
                'Name|Code for card surcharges and other order fees charged.', null],
            'ZENX_SALES_REPORT_ACCT_OTHER' => ['Accounting Account: Other Income', 'Other Income|4400',
                'Name|Code for other order-total adjustments and rounding.', null],
        ];
        $sort = 1;
        foreach ($settings as $key => [$title, $default, $description, $setFunction]) {
            $properties = [
                'configuration_title' => $title,
                'configuration_value' => $default,
                'configuration_description' => $description,
                'configuration_group_id' => $groupId,
                'sort_order' => $sort++,
            ];
            if ($setFunction !== null) $properties['set_function'] = $setFunction;
            $this->addConfigurationKey($key, $properties);
        }
    }

    private function registerAdminPage(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        if (function_exists('zen_register_admin_page') && function_exists('zen_page_key_exists')) {
            if (!zen_page_key_exists('zenxSalesReport')) {
                zen_register_admin_page('zenxSalesReport', 'BOX_ZENX_SALES_REPORT', 'FILENAME_ZENX_SALES_REPORT', '', 'reports', 'Y', 30);
            }
        } else {
            $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages"
                . " (page_key, language_key, main_page, page_params, menu_key, display_on_menu, sort_order)"
                . " VALUES ('zenxSalesReport','BOX_ZENX_SALES_REPORT','FILENAME_ZENX_SALES_REPORT','','reports','Y',30)");
        }
        $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages_to_profiles (profile_id, page_key) VALUES (1, 'zenxSalesReport')");
        $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages_to_profiles (profile_id, page_key) VALUES (2, 'zenxSalesReport')");
    }

    protected function executeInstall()
    {
        $this->installSettings();
        $this->registerAdminPage();
        parent::executeInstall();
    }
    protected function executeUpgrade($oldVersion = null)
    {
        $this->installSettings();
        $this->registerAdminPage();
        parent::executeUpgrade($oldVersion);
    }
    protected function executeUninstall()
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        if (function_exists('zen_deregister_admin_pages')) {
            zen_deregister_admin_pages(['zenxSalesReport']);
        } else {
            $db->Execute("DELETE FROM " . $p . "admin_pages WHERE page_key = 'zenxSalesReport'");
        }
        $db->Execute("DELETE FROM " . $p . "admin_pages_to_profiles WHERE page_key = 'zenxSalesReport'");
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION : $p . 'configuration';
        $groupTable = defined('TABLE_CONFIGURATION_GROUP') ? TABLE_CONFIGURATION_GROUP : $p . 'configuration_group';
        $db->Execute("DELETE FROM " . $configTable . " WHERE configuration_key LIKE 'ZENX_SALES_REPORT_%'");
        $db->Execute("DELETE FROM " . $groupTable . " WHERE configuration_group_title IN ('zenX Advanced Sales Reporting', 'zenX Sales Report')");
        parent::executeUninstall();
    }
}
