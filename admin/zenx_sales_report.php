<?php
if (!defined('IS_ADMIN_FLAG') && !is_file('includes/application_top.php')) { die('Illegal Access'); }
/**
 * zenX Advanced Sales Reporting — admin.
 * Overview with profit/margin, trend, products, categories,
 * manufacturers, customers, cashiers, tenders, orders, CSV
 * export and print. Original code; read-only reporting.
 */
require 'includes/application_top.php';
require_once __DIR__ . '/includes/classes/ZenxSalesReportManager.php';

// Never let a browser or proxy serve a stale copy of this page.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

function zsr_e($v) { return ZenxSalesReportManager::e($v); }
function zsr_m($v) { return ZenxSalesReportManager::money($v); }

function zsr_money_short($v): string
{
    $v = (float)$v;
    $sign = $v < 0 ? '-' : '';
    $a = abs($v);
    if ($a >= 1000000) return $sign . '$' . number_format($a / 1000000, 1) . 'M';
    if ($a >= 1000) return $sign . '$' . number_format($a / 1000, 1) . 'k';
    return $sign . '$' . number_format($a, 0);
}

/** Sales trend column chart (gross bars + orders line), self-contained SVG. */
function zsr_chart_trend(array $trend, string $group): string
{
    if (empty($trend)) return '<p class="zsr-note">No sales in this period to graph.</p>';
    $w = 960; $h = 340; $l = 72; $r = 52; $top = 28; $bottom = 58;
    $cw = $w - $l - $r; $ch = $h - $top - $bottom;
    $maxGross = max(1.0, ...array_map(fn($row) => (float)$row['gross'], $trend));
    $maxOrders = max(1, ...array_map(fn($row) => (int)$row['orders'], $trend));
    $n = count($trend);
    $slot = $cw / max(1, $n);
    $barW = max(2.0, min(46.0, $slot * 0.62));
    $labelEvery = max(1, (int)ceil($n / 12));
    $groupLabel = ['hour' => 'hour (today)', 'day' => 'day (last 30 days)', 'week' => 'week (last 52 weeks)',
        'month' => 'month (all months)', 'year' => 'year (all years)', 'ytd' => 'month (year to date)'][$group] ?? $group;
    $out = '<div class="zsr-chart"><div class="zsr-chart-title">Gross sales by ' . zsr_e($groupLabel)
        . ' <span class="zsr-legend"><i style="background:#1f6f43"></i>Gross'
        . ' <i style="background:#e07b24"></i>Orders</span></div>';
    $out .= '<svg viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="Gross sales trend chart" preserveAspectRatio="xMidYMid meet">';
    for ($i = 0; $i <= 4; $i++) {
        $y = $top + $ch - ($ch * $i / 4);
        $out .= '<line x1="' . $l . '" y1="' . $y . '" x2="' . ($w - $r) . '" y2="' . $y . '" class="zsr-grid"/>'
            . '<text x="' . ($l - 8) . '" y="' . ($y + 4) . '" text-anchor="end" class="zsr-axis">'
            . zsr_e(zsr_money_short($maxGross * $i / 4)) . '</text>';
    }
    $points = [];
    foreach ($trend as $i => $row) {
        $cx = $l + $slot * $i + $slot / 2;
        $bh = $ch * max(0.0, (float)$row['gross']) / $maxGross;
        $tip = ($row['label'] ?? $row['bucket']) . ' — ' . zsr_m($row['gross']) . ' gross, ' . $row['orders'] . ' orders';
        $out .= '<rect class="zsr-tip" data-tip="' . zsr_e($tip) . '" x="' . round($cx - $barW / 2, 1) . '" y="' . round($top + $ch - $bh, 1)
            . '" width="' . round($barW, 1) . '" height="' . round($bh, 1) . '" rx="2" fill="#1f6f43">'
            . '<title>' . zsr_e($tip) . '</title></rect>';
        $oy = $top + $ch - ($ch * (int)$row['orders'] / $maxOrders);
        $points[] = round($cx, 1) . ',' . round($oy, 1);
        if ($i % $labelEvery === 0 || $i === $n - 1) {
            $out .= '<text x="' . round($cx, 1) . '" y="' . ($h - 34) . '" text-anchor="middle" class="zsr-axis">'
                . zsr_e($row['label'] ?? $row['bucket']) . '</text>';
        }
    }
    if ($n > 1) {
        $out .= '<polyline points="' . implode(' ', $points) . '" fill="none" stroke="#e07b24" stroke-width="2.5"/>';
    }
    foreach ($trend as $i => $row) {
        $cx = $l + $slot * $i + $slot / 2;
        $oy = $top + $ch - ($ch * (int)$row['orders'] / $maxOrders);
        $tip = ($row['label'] ?? $row['bucket']) . ' — ' . zsr_m($row['gross']) . ' gross, ' . $row['orders'] . ' orders';
        // Big invisible hit area so the dot is easy to hover/tap; tooltip shows price + orders.
        $out .= '<circle class="zsr-tip zsr-dot-hit" data-tip="' . zsr_e($tip) . '" cx="' . round($cx, 1)
            . '" cy="' . round($oy, 1) . '" r="14" fill="transparent"><title>' . zsr_e($tip) . '</title></circle>'
            . '<circle class="zsr-dot" cx="' . round($cx, 1) . '" cy="' . round($oy, 1)
            . '" r="4.5" fill="#e07b24" stroke="#fff" stroke-width="1.5" pointer-events="none"/>';
    }
    $out .= '<text x="' . ($w - $r + 8) . '" y="' . ($top + 4) . '" class="zsr-axis">' . $maxOrders . '</text>'
        . '<text x="' . ($w - $r + 8) . '" y="' . ($top + $ch) . '" class="zsr-axis">0</text>';
    return $out . '</svg></div>';
}

/**
 * Horizontal bar chart. $series = [[key, label, color], ...].
 * Top $limit rows shown; the rest are combined as Other.
 */
function zsr_chart_bars(string $title, array $rows, string $labelKey, array $series, int $limit = 10, bool $share = false): string
{
    $rows = array_values(array_filter($rows, fn($row) => trim((string)($row[$labelKey] ?? '')) !== ''));
    if (empty($rows)) return '';
    if (count($rows) > $limit) {
        $other = [$labelKey => 'Other (' . (count($rows) - $limit) . ')'];
        foreach ($series as [$key]) {
            $other[$key] = array_sum(array_map(fn($row) => (float)($row[$key] ?? 0), array_slice($rows, $limit)));
        }
        $rows = array_merge(array_slice($rows, 0, $limit), [$other]);
    }
    $max = 1.0;
    foreach ($rows as $row) foreach ($series as [$key]) $max = max($max, abs((float)($row[$key] ?? 0)));
    $total = 0.0;
    if ($share) foreach ($rows as $row) $total += max(0.0, (float)($row[$series[0][0]] ?? 0));
    $legend = '';
    if (count($series) > 1) {
        $legend = ' <span class="zsr-legend">';
        foreach ($series as [, $label, $color]) $legend .= '<i style="background:' . zsr_e($color) . '"></i>' . zsr_e($label) . ' ';
        $legend .= '</span>';
    }
    $out = '<div class="zsr-chart"><div class="zsr-chart-title">' . zsr_e($title) . $legend . '</div>';
    foreach ($rows as $row) {
        $out .= '<div class="zsr-chart-row"><div class="zsr-chart-label" title="' . zsr_e($row[$labelKey]) . '">'
            . zsr_e($row[$labelKey]) . '</div><div class="zsr-chart-bars">';
        foreach ($series as [$key, $label, $color]) {
            $value = (float)($row[$key] ?? 0);
            $pct = min(100.0, 100.0 * abs($value) / $max);
            $shareText = ($share && $total > 0) ? ' (' . number_format(100.0 * max(0.0, $value) / $total, 1) . '%)' : '';
            $out .= '<div class="zsr-chart-line"><div class="zsr-chart-track">'
                . '<div class="zsr-chart-fill" style="width:' . round($pct, 2) . '%;background:'
                . zsr_e($value < 0 ? '#b00020' : $color) . '"></div></div>'
                . '<div class="zsr-chart-value">' . zsr_e(zsr_m($value) . $shareText) . '</div></div>';
        }
        $out .= '</div></div>';
    }
    return $out . '</div>';
}

$f = ZenxSalesReportManager::filters($_GET);
$tab = (string)($_GET['tab'] ?? 'overview');
$tabs = ['overview' => 'Overview', 'products' => 'Products', 'categories' => 'Categories',
    'manufacturers' => 'Manufacturers', 'customers' => 'Customers', 'cashiers' => 'Cashiers',
    'tenders' => 'Tenders', 'orders' => 'Orders', 'settings' => 'Settings'];
if (!isset($tabs[$tab])) $tab = 'overview';

if (($_GET['action'] ?? '') === 'export') {
    $report = (string)($_GET['report'] ?? 'overview');
    $rows = ZenxSalesReportManager::exportRows($report, $f);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="zenx-sales-' . preg_replace('/[^a-z_]/', '', $report)
        . '-' . $f['from'] . '-to-' . $f['to'] . '.csv"');
    $out = fopen('php://output', 'w');
    if (!empty($rows)) {
        fputcsv($out, array_keys($rows[0]));
        foreach ($rows as $row) fputcsv($out, $row);
    } else {
        fputcsv($out, ['no rows']);
    }
    fclose($out);
    exit;
}

if (($_GET['action'] ?? '') === 'accounting') {
    $format = (string)($_GET['format'] ?? 'generic');
    if (!in_array($format, ['quickbooks_iif', 'quickbooks_csv', 'xero', 'wave', 'freshbooks', 'sage', 'generic'], true)) {
        $format = 'generic';
    }
    $entries = ZenxSalesReportManager::accountingJournal($f);
    [$ext, $contentType, $contents] = ZenxSalesReportManager::formatAccounting($format, $entries, $f);
    header('Content-Type: ' . $contentType);
    header('Content-Disposition: attachment; filename="zenx-sales-' . $format
        . '-' . $f['from'] . '-to-' . $f['to'] . '.' . $ext . '"');
    echo $contents;
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'settings') {
    if (empty($_POST['securityToken']) || !isset($_SESSION['securityToken'])
        || $_POST['securityToken'] !== $_SESSION['securityToken']) {
        $messageStack->add_session('Security token mismatch', 'error');
    } else {
        $boolKeys = ['ZENX_SALES_REPORT_ENABLED'];
        foreach ($boolKeys as $key) {
            $val = (($_POST[$key] ?? '') === 'true') ? 'true' : 'false';
            $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value='$val', last_modified=NOW()"
                . " WHERE configuration_key='$key'");
        }
        $excluded = preg_replace('/[^0-9,]/', '', (string)($_POST['ZENX_SALES_REPORT_EXCLUDED_STATUSES'] ?? ''));
        $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value='" . zen_db_input($excluded)
            . "', last_modified=NOW() WHERE configuration_key='ZENX_SALES_REPORT_EXCLUDED_STATUSES'");
        $low = max(0, min(100, (float)($_POST['ZENX_SALES_REPORT_LOW_MARGIN'] ?? 10)));
        $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value='" . $low
            . "', last_modified=NOW() WHERE configuration_key='ZENX_SALES_REPORT_LOW_MARGIN'");
        $granularity = (($_POST['ZENX_SALES_REPORT_ACCT_GRANULARITY'] ?? 'daily') === 'period') ? 'period' : 'daily';
        $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value='$granularity'"
            . ", last_modified=NOW() WHERE configuration_key='ZENX_SALES_REPORT_ACCT_GRANULARITY'");
        $xeroTax = trim((string)($_POST['ZENX_SALES_REPORT_ACCT_XERO_TAX_RATE'] ?? 'Tax Exempt'));
        $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value='" . zen_db_input($xeroTax)
            . "', last_modified=NOW() WHERE configuration_key='ZENX_SALES_REPORT_ACCT_XERO_TAX_RATE'");
        foreach (ZenxSalesReportManager::accountingAccountDefaults() as $key => $def) {
            $name = trim((string)($_POST['acct_name_' . $key] ?? ''));
            $code = trim((string)($_POST['acct_code_' . $key] ?? ''));
            if ($name === '') $name = $def[1];
            if ($code === '') $code = $def[2];
            $configKey = 'ZENX_SALES_REPORT_ACCT_' . strtoupper($key);
            $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value='"
                . zen_db_input($name . '|' . $code) . "', last_modified=NOW()"
                . " WHERE configuration_key='$configKey'");
        }
        $messageStack->add_session('zenX Advanced Sales Reporting settings saved', 'success');
    }
    zen_redirect(zen_href_link(FILENAME_ZENX_SALES_REPORT, 'tab=settings'));
}

function zsr_query(array $f, array $extra = []): string
{
    $q = ['preset' => $f['preset'], 'from' => $f['from'], 'to' => $f['to'],
        'channel' => $f['channel'], 'group' => $f['group'],
        'manufacturer_id' => $f['manufacturer_id'], 'category_id' => $f['category_id'],
        'search' => $f['search']];
    foreach ($f['statuses'] as $s) $q['statuses'][] = $s;
    return http_build_query(array_merge($q, $extra));
}

$lowMargin = (float)ZenxSalesReportManager::setting('ZENX_SALES_REPORT_LOW_MARGIN', '10');
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
/* v1.2.5 layout only: sectioned cards, labels left / fields right,
   settings search + expand/collapse, sticky save bar with unsaved
   warning. Same fields, handlers, values and calculations as v1.2.4.
   Explicit text colours on every light surface, plus body.zenx-dark
   overrides, so nothing is white-on-white in either theme. */
.zsr-admin{color:#212529}
.zsr-admin h1{margin-bottom:4px}
.zsr-version{display:inline-block;padding:1px 9px;border-radius:10px;background:#e8eef5;color:#1b3a5c;font-size:13px;font-weight:700;vertical-align:6px;margin-left:8px}
.zsr-subtitle{color:#555;font-size:14px;margin:0 0 12px}
.zsr-badge{display:inline-block;padding:1px 9px;border-radius:10px;background:#e8eef5;color:#1b3a5c;font-size:12px;font-weight:700;vertical-align:2px;margin-left:8px}
.zsr-badge-low{background:#fde8d7;color:#8a4b00}
.zsr-tabs{display:flex;flex-wrap:wrap;gap:6px;margin:12px 0;padding:10px;background:#fff;border:1px solid #dbe4ef;border-radius:10px}
.zsr-tabs a{display:inline-block;padding:9px 15px;border:1px solid #b9c9dc;border-radius:8px;text-decoration:none;font-size:15px;font-weight:600;color:#1b3a5c;background:#fff}
.zsr-tabs a:hover{background:#e8eef5;color:#1b3a5c;text-decoration:none}
.zsr-tabs a.on{background:#1f6f43;color:#fff;border-color:#1f6f43}
.zsr-section{border:1px solid #dbe4ef;border-radius:10px;background:#fff;color:#212529;padding:14px 16px;margin:0 0 14px}
.zsr-section>h2{font-size:18px;font-weight:700;margin:0 0 4px;color:#212529}
.zsr-section-help{color:#64748b;font-size:13px;margin:0 0 12px}
.zsr-row{display:grid;grid-template-columns:minmax(220px,340px) 1fr;gap:8px 22px;padding:11px 0;border-bottom:1px solid #e8eef5;align-items:start}
.zsr-row:last-child{border-bottom:0}
.zsr-row-label label{margin:6px 0 2px;font-weight:600;color:#212529}
.zsr-help{display:block;color:#64748b;font-size:13px}
.zsr-row-field input,.zsr-row-field select{padding:7px;font-size:14px;background:#fff;color:#212529;border:1px solid #999;border-radius:4px;color-scheme:light;max-width:420px;width:100%}
.zsr-row-field input::placeholder{color:#6c757d}
.zsr-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:12px}
.zsr-details{border:1px solid #dbe4ef;border-radius:10px;margin:0 0 14px;background:#fff;color:#212529}
.zsr-details>summary{cursor:pointer;padding:14px 16px;list-style:none}
.zsr-details>summary::-webkit-details-marker{display:none}
.zsr-details>summary:before{content:"\25B8";display:inline-block;margin-right:8px;color:#2b6cb0;font-weight:700}
.zsr-details[open]>summary:before{content:"\25BE"}
.zsr-details-title{font-size:17px;font-weight:700;color:#212529}
.zsr-details-help{display:block;margin:4px 0 0 22px;color:#64748b;font-size:13px}
.zsr-details-body{padding:2px 16px 14px}
.zsr-cards{display:flex;flex-wrap:wrap;gap:10px;margin-bottom:14px}
.zsr-card{border:1px solid #dbe4ef;border-radius:10px;padding:12px 16px;min-width:160px;flex:1 1 160px;background:#fff;color:#212529}
.zsr-card .v{font-size:24px;font-weight:700;color:#212529}.zsr-card .k{font-size:13px;color:#555}
.zsr-card .d{font-size:12px}.up{color:#1f6f43}.down{color:#b00020}
.zsr-tablewrap{overflow-x:auto}
table.zsr{border-collapse:collapse;width:100%;margin-bottom:8px;background:#fff;color:#212529}
table.zsr th,table.zsr td{border:1px solid #ddd;padding:7px 9px;text-align:right;font-size:14px;color:#212529;background:transparent}
table.zsr th{background:#eef2f7;color:#212529}table.zsr td:first-child,table.zsr th:first-child{text-align:left}
tr.low td{background:#fff3e0}.zsr-bar{background:#1f6f43;height:14px;min-width:2px}
.zsr-note{color:#555;font-size:13px;margin:8px 0}
.zsr-chart{border:1px solid #dbe4ef;border-radius:10px;background:#fff;color:#212529;padding:14px 16px;margin:0 0 14px}
.zsr-chart-title{font-size:16px;font-weight:700;margin-bottom:10px;color:#212529}
.zsr-chart svg{width:100%;height:auto;display:block}
.zsr-grid{stroke:#e2e2e2;stroke-width:1}.zsr-axis{font-size:12px;fill:#555}
.zsr-legend{font-size:13px;font-weight:400;color:#555;margin-left:10px}
.zsr-legend i{display:inline-block;width:12px;height:12px;border-radius:2px;margin:0 4px 0 8px;vertical-align:-1px}
.zsr-chart-row{display:flex;gap:12px;align-items:flex-start;margin:7px 0}
.zsr-chart-label{flex:0 0 230px;max-width:230px;font-size:13px;line-height:1.25;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;padding-top:1px}
.zsr-chart-bars{flex:1;min-width:0}
.zsr-chart-line{display:flex;gap:10px;align-items:center;margin:2px 0}
.zsr-chart-track{flex:1;height:15px;background:#eef1ee;border-radius:3px;overflow:hidden}
.zsr-chart-fill{height:100%;min-width:2px;border-radius:3px}
.zsr-chart-value{flex:0 0 150px;font-size:13px;font-weight:600}
@media(max-width:760px){.zsr-chart-label{flex-basis:118px;max-width:118px}.zsr-chart-value{flex-basis:104px;font-size:12px}}
.zsr-tip{cursor:pointer}.zsr-dot-hit:hover+.zsr-dot{r:7}
#zsr-tooltip{position:fixed;z-index:9999;display:none;pointer-events:none;background:#222;color:#fff;
font-size:14px;font-weight:600;padding:7px 11px;border-radius:6px;box-shadow:0 2px 8px rgba(0,0,0,.35);white-space:nowrap}
/* Settings toolbar + sticky save bar */
.zsr-set-toolbar{display:flex;gap:14px;flex-wrap:wrap;align-items:end;margin:6px 0 14px}
.zsr-set-search{flex:1 1 280px}
.zsr-set-search label{font-weight:700;margin-bottom:4px;color:#212529}
.zsr-set-search input{padding:7px;font-size:14px;background:#fff;color:#212529;border:1px solid #999;border-radius:4px;color-scheme:light;width:100%}
.zsr-set-tools{display:flex;gap:8px}
.zsr-set-btn{background:#fff;color:#1b3a5c;border:1px solid #b9c9dc;font-weight:600}
.zsr-set-btn:hover{background:#e8eef5;color:#1b3a5c}
.zsr-set-count{flex-basis:100%;margin:0;color:#64748b}
.zsr-set-savebar{position:sticky;bottom:0;z-index:20;display:flex;gap:14px;align-items:center;justify-content:space-between;flex-wrap:wrap;background:#fff;border-top:2px solid #dbe4ef;padding:12px 4px;margin-top:14px}
.zsr-set-dirty{color:#64748b;font-weight:600}
.zsr-set-savebar.zsr-set-dirty-on{border-top-color:#d97706}
.zsr-set-savebar.zsr-set-dirty-on .zsr-set-dirty{color:#b45309}
.zsr-acct-fields{display:flex;gap:10px;flex-wrap:wrap}
.zsr-acct-fields label{font-size:13px;font-weight:600;color:#212529}
.zsr-acct-fields input{margin-top:3px}
@media(max-width:700px){
 .zsr-row{grid-template-columns:1fr;gap:2px}
 .zsr-details-help{margin-left:0}
 .zsr-details-body{padding:2px 10px 12px}
 .zsr-details>summary{padding:12px 10px}
 .zsr-section{padding:12px 10px}
}
/* Dark mode: zenX Admin skin palette, light text on dark surfaces. */
body.zenx-admin-skin.zenx-dark .zsr-admin,body.zenx-dark .zsr-admin{color:#e8eef6}
body.zenx-admin-skin.zenx-dark .zsr-version,body.zenx-dark .zsr-version,
body.zenx-admin-skin.zenx-dark .zsr-badge,body.zenx-dark .zsr-badge{background:#2c3846;color:#c7d5e4}
body.zenx-admin-skin.zenx-dark .zsr-badge-low,body.zenx-dark .zsr-badge-low{background:#4a3520;color:#fbbf24}
body.zenx-admin-skin.zenx-dark .zsr-subtitle,body.zenx-dark .zsr-subtitle{color:#b6c2d2}
body.zenx-admin-skin.zenx-dark .zsr-tabs,body.zenx-dark .zsr-tabs{background:#1e242e;border-color:#333c48}
body.zenx-admin-skin.zenx-dark .zsr-tabs a,body.zenx-dark .zsr-tabs a{background:#232b36;color:#e8eef6;border-color:#3a4452}
body.zenx-admin-skin.zenx-dark .zsr-tabs a:hover,body.zenx-dark .zsr-tabs a:hover{background:#2c3846;color:#fff}
body.zenx-admin-skin.zenx-dark .zsr-tabs a.on,body.zenx-dark .zsr-tabs a.on{background:#1f6f43;color:#fff;border-color:#1f6f43}
body.zenx-admin-skin.zenx-dark .zsr-section,body.zenx-dark .zsr-section,
body.zenx-admin-skin.zenx-dark .zsr-details,body.zenx-dark .zsr-details{background:#232b36;border-color:#333c48;color:#e8eef6}
body.zenx-admin-skin.zenx-dark .zsr-section>h2,body.zenx-dark .zsr-section>h2,
body.zenx-admin-skin.zenx-dark .zsr-details-title,body.zenx-dark .zsr-details-title,
body.zenx-admin-skin.zenx-dark .zsr-row-label label,body.zenx-dark .zsr-row-label label,
body.zenx-admin-skin.zenx-dark .zsr-set-search label,body.zenx-dark .zsr-set-search label,
body.zenx-admin-skin.zenx-dark .zsr-acct-fields label,body.zenx-dark .zsr-acct-fields label{color:#f2f6fb}
body.zenx-admin-skin.zenx-dark .zsr-section-help,body.zenx-dark .zsr-section-help,
body.zenx-admin-skin.zenx-dark .zsr-details-help,body.zenx-dark .zsr-details-help,
body.zenx-admin-skin.zenx-dark .zsr-help,body.zenx-dark .zsr-help,
body.zenx-admin-skin.zenx-dark .zsr-set-count,body.zenx-dark .zsr-set-count{color:#9aa7b5}
body.zenx-admin-skin.zenx-dark .zsr-row,body.zenx-dark .zsr-row{border-color:#333c48}
body.zenx-admin-skin.zenx-dark .zsr-row-field input,body.zenx-dark .zsr-row-field input,
body.zenx-admin-skin.zenx-dark .zsr-row-field select,body.zenx-dark .zsr-row-field select,
body.zenx-admin-skin.zenx-dark .zsr-set-search input,body.zenx-dark .zsr-set-search input{background:#232b36;color:#f1f5f9;border-color:#3a4452;color-scheme:dark}
body.zenx-admin-skin.zenx-dark .zsr-row-field input::placeholder,body.zenx-dark .zsr-row-field input::placeholder{color:#93a3b5}
body.zenx-admin-skin.zenx-dark .zsr-card,body.zenx-dark .zsr-card{background:#1e242e;color:#e8eef6;border-color:#333c48}
body.zenx-admin-skin.zenx-dark .zsr-card .v,body.zenx-dark .zsr-card .v{color:#f2f6fb}
body.zenx-admin-skin.zenx-dark .zsr-card .k,body.zenx-dark .zsr-card .k{color:#9aa7b5}
body.zenx-admin-skin.zenx-dark .up,body.zenx-dark .up{color:#4cc38a}
body.zenx-admin-skin.zenx-dark .down,body.zenx-dark .down{color:#ff7b72}
body.zenx-admin-skin.zenx-dark table.zsr,body.zenx-dark table.zsr{background:#1e242e;color:#e8eef6}
body.zenx-admin-skin.zenx-dark table.zsr th,body.zenx-dark table.zsr th{background:#2a333f;color:#f2f6fb;border-color:#333c48}
body.zenx-admin-skin.zenx-dark table.zsr td,body.zenx-dark table.zsr td{color:#e8eef6;border-color:#333c48}
body.zenx-admin-skin.zenx-dark tr.low td,body.zenx-dark tr.low td{background:#4a3520}
body.zenx-admin-skin.zenx-dark .zsr-note,body.zenx-dark .zsr-note{color:#b6c2d2}
body.zenx-admin-skin.zenx-dark .zsr-chart,body.zenx-dark .zsr-chart{background:#1e242e;color:#e8eef6;border-color:#333c48}
body.zenx-admin-skin.zenx-dark .zsr-chart-title,body.zenx-dark .zsr-chart-title{color:#f2f6fb}
body.zenx-admin-skin.zenx-dark .zsr-grid,body.zenx-dark .zsr-grid{stroke:#333c48}
body.zenx-admin-skin.zenx-dark .zsr-axis,body.zenx-dark .zsr-axis{fill:#9aa7b5}
body.zenx-admin-skin.zenx-dark .zsr-legend,body.zenx-dark .zsr-legend{color:#b6c2d2}
body.zenx-admin-skin.zenx-dark .zsr-chart-track,body.zenx-dark .zsr-chart-track{background:#2a333f}
body.zenx-admin-skin.zenx-dark .zsr-set-btn,body.zenx-dark .zsr-set-btn{background:#2c3846;color:#e6edf5;border-color:#46566b}
body.zenx-admin-skin.zenx-dark .zsr-set-btn:hover,body.zenx-dark .zsr-set-btn:hover{background:#37465a;color:#fff}
body.zenx-admin-skin.zenx-dark .zsr-set-savebar,body.zenx-dark .zsr-set-savebar{background:#1e242e;border-color:#333c48}
body.zenx-admin-skin.zenx-dark .zsr-set-dirty,body.zenx-dark .zsr-set-dirty{color:#9aa7b5}
body.zenx-admin-skin.zenx-dark .zsr-set-savebar.zsr-set-dirty-on .zsr-set-dirty,body.zenx-dark .zsr-set-savebar.zsr-set-dirty-on .zsr-set-dirty{color:#fbbf24}
@media print{.zsr-chart{break-inside:avoid}#zsr-tooltip{display:none!important}}
@media print{.zsr-tabs,.zsr-noprint,.zsr-set-toolbar,.zsr-set-savebar{display:none}
body.zenx-dark .zsr-card,body.zenx-dark .zsr-chart,body.zenx-dark table.zsr,
body.zenx-dark .zsr-section,body.zenx-dark .zsr-details{background:#fff;color:#212529}
body.zenx-dark .zsr-card .v,body.zenx-dark .zsr-chart-title,body.zenx-dark .zsr-section>h2,
body.zenx-dark .zsr-details-title{color:#212529}
body.zenx-dark table.zsr th{background:#eee;color:#212529}
body.zenx-dark table.zsr td{color:#212529}
body.zenx-dark .zsr-note,body.zenx-dark .zsr-subtitle{color:#555}}
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid zsr-admin">
<h1>zenX Advanced Sales Reporting<span class="zsr-version">v1.2.7</span></h1>
<p class="zsr-subtitle">Sales, profit and margin for the dates you pick — every tab uses the same
filters below.<span class="zsr-badge"><?php echo zsr_e($f['from']); ?> to <?php echo zsr_e($f['to']); ?></span><span
class="zsr-badge"><?php echo zsr_e($tabs[$tab]); ?></span></p>
<nav class="zsr-tabs" aria-label="Sales report tabs">
<?php foreach ($tabs as $key => $label): ?>
<a class="<?php echo $key === $tab ? 'on' : ''; ?>"<?php echo $key === $tab ? ' aria-current="page"' : ''; ?>
   href="<?php echo zen_href_link(FILENAME_ZENX_SALES_REPORT, zsr_query($f, ['tab' => $key])); ?>"><?php echo zsr_e($label); ?></a>
<?php endforeach; ?>
</nav>

<form class="zsr-section zsr-noprint" method="get" action="<?php echo zen_href_link(FILENAME_ZENX_SALES_REPORT); ?>">
<h2>Report filters</h2>
<p class="zsr-section-help">Pick a period, or type From / To dates (Period switches to Custom by
itself), then press <strong>Run report</strong>. The same filters drive every tab, the Report CSV
and the accounting export.</p>
<input type="hidden" name="cmd" value="zenx_sales_report">
<input type="hidden" name="tab" value="<?php echo zsr_e($tab); ?>">
<div class="zsr-row">
  <div class="zsr-row-label"><label for="zsr-preset">Period</label>
    <span class="zsr-help">Quick date range. Picking one fills From / To for you.</span></div>
  <div class="zsr-row-field"><select name="preset" id="zsr-preset">
<?php foreach (['today' => 'Today', 'yesterday' => 'Yesterday', 'week' => 'This week', 'lastweek' => 'Last week',
    'month' => 'This month', 'lastmonth' => 'Last month', 'year' => 'This year', 'all' => 'All time',
    'custom' => 'Custom'] as $k => $label): ?>
<option value="<?php echo $k; ?>"<?php echo $f['preset'] === $k ? ' selected' : ''; ?>><?php echo $label; ?></option>
<?php endforeach; ?></select></div>
</div>
<div class="zsr-row">
  <div class="zsr-row-label"><label for="zsr-from">From</label>
    <span class="zsr-help">First day included. Typing a date switches Period to Custom.</span></div>
  <div class="zsr-row-field"><input type="date" name="from" id="zsr-from" value="<?php echo zsr_e($f['from']); ?>"></div>
</div>
<div class="zsr-row">
  <div class="zsr-row-label"><label for="zsr-to">To</label>
    <span class="zsr-help">Last day included.</span></div>
  <div class="zsr-row-field"><input type="date" name="to" id="zsr-to" value="<?php echo zsr_e($f['to']); ?>"></div>
</div>
<script>
(function () {
    var preset = document.getElementById('zsr-preset');
    var from = document.getElementById('zsr-from');
    var to = document.getElementById('zsr-to');
    if (!preset || !from || !to) return;
    var ranges = <?php echo json_encode(ZenxSalesReportManager::presetRanges()); ?>;
    // Picking a period fills From/To with that period's dates.
    preset.addEventListener('change', function () {
        if (ranges[preset.value]) {
            from.value = ranges[preset.value][0];
            to.value = ranges[preset.value][1];
        }
    });
    // Editing From/To by hand switches Period to Custom, so the
    // typed dates are what Run report uses.
    [from, to].forEach(function (el) {
        el.addEventListener('change', function () { preset.value = 'custom'; });
        el.addEventListener('input', function () { preset.value = 'custom'; });
    });
})();
</script>
<div class="zsr-row">
  <div class="zsr-row-label"><label for="zsr-channel">Channel</label>
    <span class="zsr-help">Online, zenX POS, legacy POS, or all of them together.</span></div>
  <div class="zsr-row-field"><select name="channel" id="zsr-channel">
<?php foreach (['all' => 'All channels', 'online' => 'Online', 'zenx_pos' => 'zenX POS',
    'legacy_pos' => 'Legacy POS'] as $k => $label): ?>
<option value="<?php echo $k; ?>"<?php echo $f['channel'] === $k ? ' selected' : ''; ?>><?php echo $label; ?></option>
<?php endforeach; ?></select></div>
</div>
<div class="zsr-row">
  <div class="zsr-row-label"><label for="zsr-manufacturer">Manufacturer</label>
    <span class="zsr-help">Only sales of one manufacturer's products, or All.</span></div>
  <div class="zsr-row-field"><select name="manufacturer_id" id="zsr-manufacturer"><option value="0">All</option>
<?php foreach (ZenxSalesReportManager::manufacturers() as $id => $name): ?>
<option value="<?php echo $id; ?>"<?php echo $f['manufacturer_id'] === $id ? ' selected' : ''; ?>><?php echo zsr_e($name); ?></option>
<?php endforeach; ?></select></div>
</div>
<div class="zsr-row">
  <div class="zsr-row-label"><label for="zsr-search">Search</label>
    <span class="zsr-help">Narrow to one order number, customer name or email.</span></div>
  <div class="zsr-row-field"><input type="text" name="search" id="zsr-search" value="<?php echo zsr_e($f['search']); ?>" placeholder="order #, name, email"></div>
</div>
<input type="hidden" name="group" value="<?php echo zsr_e($f['group']); ?>">
<div class="zsr-actions">
<button type="submit" class="btn btn-primary">Run report</button>
<a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ZENX_SALES_REPORT, zsr_query($f, ['action' => 'export', 'report' => $tab === 'settings' ? 'overview' : $tab])); ?>">Report CSV</a>
<button type="button" class="btn btn-default" onclick="window.print()">Print</button>
</div>
<p class="zsr-note"><?php echo zsr_e($f['from']); ?> to <?php echo zsr_e($f['to']); ?>.
Excluded by default: <?php echo zsr_e(implode(', ', array_map(fn($s) => ZenxSalesReportManager::statuses()[$s] ?? $s, $f['excluded']))); ?>.
Profit uses current product cost; lines without cost are excluded from COGS and shown as cost coverage. Labor/virtual revenue is separate from merchandise profit.</p>
</form>

<details class="zsr-details zsr-noprint">
<summary><span class="zsr-details-title">Accounting export</span><span
  class="zsr-badge"><?php echo ZenxSalesReportManager::setting('ZENX_SALES_REPORT_ACCT_GRANULARITY', 'daily') === 'period' ? 'one entry for the period' : 'one entry per day'; ?></span><span
  class="zsr-details-help">Balanced <?php echo ZenxSalesReportManager::setting('ZENX_SALES_REPORT_ACCT_GRANULARITY', 'daily') === 'period' ? 'period' : 'daily'; ?>
journal for the dates above; account names/codes are set on the Settings tab. Open this section
only when you are ready to hand a file to your accounting program.</span></summary>
<div class="zsr-details-body">
<div class="zsr-actions" style="margin-top:4px">
<?php foreach (['quickbooks_iif' => 'QuickBooks Desktop (IIF)', 'quickbooks_csv' => 'QuickBooks Online (CSV)',
    'xero' => 'Xero', 'wave' => 'Wave', 'freshbooks' => 'FreshBooks', 'sage' => 'Sage',
    'generic' => 'Accounting CSV'] as $fmt => $label): ?>
<a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ZENX_SALES_REPORT, zsr_query($f, ['action' => 'accounting', 'format' => $fmt])); ?>"><?php echo zsr_e($label); ?></a>
<?php endforeach; ?>
</div>
<div class="zsr-note">Import each period once only, and back up the accounting file first.
Sales tax lands in the Sales Tax Payable account. Wave and FreshBooks have no journal-entry
CSV import in their own screens — those files are for Wave Connect / an accountant or importer.</div>
</div>
</details>

<?php if ($tab === 'overview'):
    $o = ZenxSalesReportManager::overview($f);
    $prev = ZenxSalesReportManager::previousOverview($f);
    $delta = function ($now, $before) {
        if ($before == 0) return '';
        $pct = 100 * ($now - $before) / abs($before);
        return '<div class="d ' . ($pct >= 0 ? 'up' : 'down') . '">' . ($pct >= 0 ? '▲' : '▼')
            . ' ' . number_format(abs($pct), 1) . '% vs previous period</div>';
    };
    $cards = [
        ['Gross sales', zsr_m($o['gross']), $delta($o['gross'], $prev['data']['gross'])],
        ['Orders', number_format($o['orders']), $delta($o['orders'], $prev['data']['orders'])],
        ['Average order', zsr_m($o['avg_order']), $delta($o['avg_order'], $prev['data']['avg_order'])],
        ['Merchandise revenue', zsr_m($o['merch_revenue']), ''],
        ['Labor / virtual revenue', zsr_m($o['labor_revenue']), ''],
        ['COGS (known cost)', zsr_m($o['merch_cogs']), ''],
        ['Gross profit (merch)', zsr_m($o['gross_profit']), $delta($o['gross_profit'], $prev['data']['gross_profit'])],
        ['Margin', number_format($o['margin'], 1) . '%', ''],
        ['Cost coverage', number_format($o['cost_coverage'], 1) . '%', ''],
        ['Discounts', zsr_m($o['discounts']), ''],
        ['Shipping charged', zsr_m($o['shipping']), ''],
        ['Tax collected', zsr_m($o['tax']), ''],
        ['Fees / surcharges', zsr_m($o['fees']), ''],
        ['Items sold', number_format($o['items'], 2), ''],
        ['Customers', number_format($o['customers']), ''],
    ]; ?>
<section class="zsr-section">
<h2>Overview</h2>
<p class="zsr-section-help">The headline numbers for the dates above. Watch <strong>cost
coverage</strong>: below 100% means some sold lines have no cost on the product, so profit only
covers the lines that do. Previous period: <?php echo zsr_e($prev['from']); ?> to <?php echo zsr_e($prev['to']); ?>.</p>
<div class="zsr-cards">
<?php foreach ($cards as [$k, $v, $d]): ?>
<div class="zsr-card"><div class="k"><?php echo zsr_e($k); ?></div><div class="v"><?php echo zsr_e($v); ?></div><?php echo $d; ?></div>
<?php endforeach; ?>
</div>
</section>
<section class="zsr-section">
<h2>Trend — <?php echo zsr_e(ZenxSalesReportManager::trendRange($f['group'])[3]); ?></h2>
<p class="zsr-section-help">The trend graph uses its own range and ignores the Period / From / To
dates above (those still drive the cards). Pick Hourly, Daily, Weekly, Monthly, Yearly or Year
to date and it reloads by itself.</p>
<form method="get" action="<?php echo zen_href_link(FILENAME_ZENX_SALES_REPORT); ?>" class="zsr-noprint">
<input type="hidden" name="cmd" value="zenx_sales_report">
<input type="hidden" name="tab" value="overview">
<input type="hidden" name="preset" value="<?php echo zsr_e($f['preset']); ?>">
<input type="hidden" name="from" value="<?php echo zsr_e($f['from']); ?>">
<input type="hidden" name="to" value="<?php echo zsr_e($f['to']); ?>">
<input type="hidden" name="channel" value="<?php echo zsr_e($f['channel']); ?>">
<input type="hidden" name="manufacturer_id" value="<?php echo (int)$f['manufacturer_id']; ?>">
<input type="hidden" name="search" value="<?php echo zsr_e($f['search']); ?>">
<div class="zsr-row">
  <div class="zsr-row-label"><label for="zsr-group">Trend graph</label>
    <span class="zsr-help">Hourly is today, Daily the last 30 days, Weekly the last 52 weeks,
    Monthly all months, Yearly all years.</span></div>
  <div class="zsr-row-field"><select name="group" id="zsr-group" onchange="this.form.submit()">
<?php foreach (['hour' => 'Hourly (today)', 'day' => 'Daily (last 30 days)',
    'week' => 'Weekly (last 52 weeks)', 'month' => 'Monthly (all months)',
    'year' => 'Yearly (all years)', 'ytd' => 'Year to date'] as $g => $glabel): ?>
<option value="<?php echo $g; ?>"<?php echo $f['group'] === $g ? ' selected' : ''; ?>><?php echo $glabel; ?></option>
<?php endforeach; ?></select></div>
</div>
</form>
<?php $trend = ZenxSalesReportManager::trend($f);
      $max = max(1, ...array_map(fn($r) => $r['gross'], $trend ?: [['gross' => 1]]));
      echo zsr_chart_trend($trend, $f['group']); ?>
<div class="zsr-tablewrap"><table class="zsr"><tr><th>Period</th><th>Orders</th><th>Gross</th><th style="width:35%"></th></tr>
<?php foreach ($trend as $row): ?>
<tr><td><?php echo zsr_e($row['label'] ?? $row['bucket']); ?></td><td><?php echo $row['orders']; ?></td>
<td><?php echo zsr_m($row['gross']); ?></td>
<td><div class="zsr-bar" style="width:<?php echo max(1, 100 * $row['gross'] / $max); ?>%"></div></td></tr>
<?php endforeach; ?></table></div>
</section>

<?php elseif (in_array($tab, ['products', 'categories', 'manufacturers'], true)):
    $rows = $tab === 'products' ? ZenxSalesReportManager::byProduct($f)
        : ($tab === 'categories' ? ZenxSalesReportManager::byCategory($f)
        : ZenxSalesReportManager::byManufacturer($f)); ?>
<section class="zsr-section">
<h2><?php echo zsr_e($tabs[$tab]); ?><span class="zsr-badge"><?php echo count($rows); ?> row<?php echo count($rows) === 1 ? '' : 's'; ?></span></h2>
<p class="zsr-section-help">Revenue, cost, profit and margin per <?php echo zsr_e(strtolower(rtrim($tab, 's'))); ?>
for the dates above. Rows are highlighted when margin is under <?php echo zsr_e($lowMargin); ?>%
(Settings tab). Cost coverage shows how much of the revenue had a product cost behind it.</p>
<?php echo zsr_chart_bars('Top ' . $tab . ' — revenue vs profit', $rows, 'label',
        [['revenue', 'Revenue', '#1f6f43'], ['profit', 'Profit', '#2f6fb2']]); ?>
<div class="zsr-tablewrap"><table class="zsr"><tr><th><?php echo ucfirst(rtrim($tab, 's')); ?></th><th>Orders</th><th>Qty</th>
<th>Revenue</th><th>COGS</th><th>Profit</th><th>Margin</th><th>Cost coverage</th></tr>
<?php foreach ($rows as $row): $low = $row['margin'] !== null && $row['margin'] < $lowMargin; ?>
<tr<?php echo $low ? ' class="low"' : ''; ?>><td><?php echo zsr_e($row['label']); ?></td>
<td><?php echo $row['orders']; ?></td><td><?php echo number_format($row['qty'], 2); ?></td>
<td><?php echo zsr_m($row['revenue']); ?></td><td><?php echo zsr_m($row['cogs']); ?></td>
<td><?php echo zsr_m($row['profit']); ?></td>
<td><?php echo $row['margin'] === null ? '—' : number_format($row['margin'], 1) . '%'; ?><?php echo $low ? '<span class="zsr-badge zsr-badge-low">low</span>' : ''; ?></td>
<td><?php echo number_format($row['coverage'], 0); ?>%</td></tr>
<?php endforeach; ?></table></div>
<p class="zsr-note">Rows highlighted when margin is under <?php echo zsr_e($lowMargin); ?>% (Settings).</p>
</section>

<?php elseif ($tab === 'customers'):
    $rows = ZenxSalesReportManager::byCustomer($f); ?>
<section class="zsr-section">
<h2>Customers<span class="zsr-badge"><?php echo count($rows); ?> row<?php echo count($rows) === 1 ? '' : 's'; ?></span></h2>
<p class="zsr-section-help">Top customers by gross sales for the dates above.</p>
<div class="zsr-tablewrap"><table class="zsr"><tr><th>Customer</th><th>Company</th><th>Email</th><th>Orders</th><th>Gross</th></tr>
<?php foreach ($rows as $row): ?>
<tr><td><?php echo zsr_e($row['name']); ?></td><td><?php echo zsr_e($row['company']); ?></td>
<td><?php echo zsr_e($row['email']); ?></td><td><?php echo $row['orders']; ?></td>
<td><?php echo zsr_m($row['gross']); ?></td></tr>
<?php endforeach; ?></table></div>
</section>

<?php elseif ($tab === 'cashiers'):
    $rows = ZenxSalesReportManager::byCashier($f); ?>
<section class="zsr-section">
<h2>Cashiers<span class="zsr-badge"><?php echo count($rows); ?> row<?php echo count($rows) === 1 ? '' : 's'; ?></span></h2>
<p class="zsr-section-help">zenX POS sales by cashier and register, including voided sales.
Legacy POS and online sales appear under Tenders by payment method.</p>
<?php if (empty($rows)): ?><p class="zsr-note">No zenX POS transactions in this period. Cashier reporting comes from zenX POS sign-in; legacy POS sales appear under Tenders by payment method.</p><?php endif; ?>
<div class="zsr-tablewrap"><table class="zsr"><tr><th>Cashier</th><th>Register</th><th>Status</th><th>Sales</th><th>Subtotal</th>
<th>Discount</th><th>Tax</th><th>Total</th></tr>
<?php foreach ($rows as $row): ?>
<tr><td><?php echo zsr_e($row['cashier']); ?></td><td><?php echo zsr_e($row['register']); ?></td>
<td><span class="zsr-badge" style="margin-left:0"><?php echo zsr_e($row['status']); ?></span></td><td><?php echo $row['sales']; ?></td>
<td><?php echo zsr_m($row['subtotal']); ?></td><td><?php echo zsr_m($row['discount']); ?></td>
<td><?php echo zsr_m($row['tax']); ?></td><td><?php echo zsr_m($row['total']); ?></td></tr>
<?php endforeach; ?></table></div>
</section>

<?php elseif ($tab === 'tenders'):
    $t = ZenxSalesReportManager::byTender($f); ?>
<section class="zsr-section">
<h2>By payment method<span class="zsr-badge"><?php echo count($t['methods']); ?> method<?php echo count($t['methods']) === 1 ? '' : 's'; ?></span></h2>
<p class="zsr-section-help">Gross sales grouped by the payment method on each order, for the
dates above.</p>
<?php echo zsr_chart_bars('Payment method share', $t['methods'], 'method',
    [['gross', 'Gross', '#1f6f43']], 10, true); ?>
<div class="zsr-tablewrap"><table class="zsr"><tr><th>Method</th><th>Code</th><th>Orders</th><th>Gross</th></tr>
<?php foreach ($t['methods'] as $row): ?>
<tr><td><?php echo zsr_e($row['method']); ?></td><td><?php echo zsr_e($row['code']); ?></td>
<td><?php echo $row['orders']; ?></td><td><?php echo zsr_m($row['gross']); ?></td></tr>
<?php endforeach; ?></table></div>
</section>
<section class="zsr-section">
<h2>zenX POS tenders (net of change)<span class="zsr-badge"><?php echo count($t['pos_tenders']); ?> tender<?php echo count($t['pos_tenders']) === 1 ? '' : 's'; ?></span></h2>
<p class="zsr-section-help">Cash, card, check, store credit and other tenders taken at the
register, with change given taken back out.</p>
<?php echo zsr_chart_bars('zenX POS tender share', array_map(
    fn($row) => ['method' => ucfirst($row['method']), 'amount' => $row['amount']], $t['pos_tenders']),
    'method', [['amount', 'Amount', '#2f6fb2']], 10, true); ?>
<?php if (empty($t['pos_tenders'])): ?><p class="zsr-note">No zenX POS tender split in this period yet.</p><?php endif; ?>
<div class="zsr-tablewrap"><table class="zsr"><tr><th>Tender</th><th>Payments</th><th>Amount</th></tr>
<?php foreach ($t['pos_tenders'] as $row): ?>
<tr><td><?php echo zsr_e(ucfirst($row['method'])); ?></td><td><?php echo $row['count']; ?></td>
<td><?php echo zsr_m($row['amount']); ?></td></tr>
<?php endforeach; ?></table></div>
</section>

<?php elseif ($tab === 'orders'):
    $rows = ZenxSalesReportManager::ordersList($f); ?>
<section class="zsr-section">
<h2>Orders<span class="zsr-badge"><?php echo count($rows); ?> order<?php echo count($rows) === 1 ? '' : 's'; ?></span></h2>
<p class="zsr-section-help">Every order behind the numbers above. Tap an order number to open
it in the order editor.</p>
<div class="zsr-tablewrap"><table class="zsr"><tr><th>Order</th><th>Date</th><th>Customer</th><th>Status</th><th>Payment</th><th>Total</th></tr>
<?php foreach ($rows as $row): ?>
<tr><td><a href="<?php echo zen_href_link(FILENAME_ORDERS, 'oID=' . (int)$row['orders_id'] . '&action=edit'); ?>">#<?php echo (int)$row['orders_id']; ?></a></td>
<td><?php echo zsr_e($row['date_purchased']); ?></td>
<td><?php echo zsr_e(trim($row['customers_name'] . ' ' . $row['customers_company'])); ?></td>
<td><span class="zsr-badge" style="margin-left:0"><?php echo zsr_e($row['orders_status_name']); ?></span></td>
<td><?php echo zsr_e($row['payment_method']); ?></td>
<td><?php echo zsr_m($row['order_total']); ?></td></tr>
<?php endforeach; ?></table></div>
</section>

<?php elseif ($tab === 'settings'):
    $accounts = ZenxSalesReportManager::accountingAccounts(); ?>
<section class="zsr-section">
<h2>Settings</h2>
<p class="zsr-section-help">Start at the top and work down. Open a section to change it, or type
in the search box to jump straight to a setting. Nothing changes until you press
<strong>Save settings</strong>.</p>
<div class="zsr-set-toolbar">
  <div class="zsr-set-search">
    <label for="zsrSettingsSearch">Search settings</label>
    <input type="search" id="zsrSettingsSearch"
      placeholder="Try: margin, excluded, xero, clearing…" autocomplete="off">
  </div>
  <div class="zsr-set-tools">
    <button type="button" class="btn btn-default btn-sm zsr-set-btn" id="zsrSettingsExpand">Expand all</button>
    <button type="button" class="btn btn-default btn-sm zsr-set-btn" id="zsrSettingsCollapse">Collapse all</button>
  </div>
  <p class="zsr-set-count" id="zsrSettingsCount" aria-live="polite"></p>
</div>
<p id="zsrSettingsNoResults" class="zsr-note" hidden>No settings match that search. Clear the search box to see everything again.</p>
<form class="zsr-settings" id="zsrSettingsForm" method="post" action="<?php echo zen_href_link(FILENAME_ZENX_SALES_REPORT, 'tab=settings&action=settings'); ?>">
<input type="hidden" name="securityToken" value="<?php echo zsr_e($_SESSION['securityToken'] ?? ''); ?>">

<details class="zsr-details" open>
<summary><span class="zsr-details-title">General</span><span class="zsr-badge">3 settings</span><span
  class="zsr-details-help">Turn reporting on or off, choose which order statuses stay out of the
  reports, and set when a margin counts as low.</span></summary>
<div class="zsr-details-body">
<div class="zsr-row" data-search="general enabled zenx_sales_report_enabled on off">
  <div class="zsr-row-label"><label for="ZENX_SALES_REPORT_ENABLED">Enabled</label>
    <span class="zsr-help">Master switch for zenX Advanced Sales Reporting.</span></div>
  <div class="zsr-row-field"><select name="ZENX_SALES_REPORT_ENABLED" id="ZENX_SALES_REPORT_ENABLED">
<option value="true"<?php echo ZenxSalesReportManager::setting('ZENX_SALES_REPORT_ENABLED', 'true') === 'true' ? ' selected' : ''; ?>>true</option>
<option value="false"<?php echo ZenxSalesReportManager::setting('ZENX_SALES_REPORT_ENABLED', 'true') === 'false' ? ' selected' : ''; ?>>false</option>
</select></div>
</div>
<div class="zsr-row" data-search="general excluded order status ids cancelled refunded quote only zenx_sales_report_excluded_statuses">
  <div class="zsr-row-label"><label for="ZENX_SALES_REPORT_EXCLUDED_STATUSES">Excluded order status IDs (comma separated)</label>
    <span class="zsr-help">Orders in these statuses are left out of every report by default.
    <?php foreach (ZenxSalesReportManager::statuses() as $id => $name) echo $id . ' = ' . zsr_e($name) . ' &nbsp; '; ?></span></div>
  <div class="zsr-row-field"><input type="text" name="ZENX_SALES_REPORT_EXCLUDED_STATUSES" id="ZENX_SALES_REPORT_EXCLUDED_STATUSES" size="30"
value="<?php echo zsr_e(ZenxSalesReportManager::setting('ZENX_SALES_REPORT_EXCLUDED_STATUSES', '8,9,12')); ?>"></div>
</div>
<div class="zsr-row" data-search="general low-margin highlight margin percent products categories manufacturers zenx_sales_report_low_margin">
  <div class="zsr-row-label"><label for="ZENX_SALES_REPORT_LOW_MARGIN">Low-margin highlight under %</label>
    <span class="zsr-help">Product, category and manufacturer rows with margin under this
    percent are highlighted.</span></div>
  <div class="zsr-row-field"><input type="number" step="0.1" min="0" max="100" name="ZENX_SALES_REPORT_LOW_MARGIN" id="ZENX_SALES_REPORT_LOW_MARGIN"
value="<?php echo zsr_e($lowMargin); ?>"></div>
</div>
</div>
</details>

<details class="zsr-details">
<summary><span class="zsr-details-title">Accounting export</span><span
  class="zsr-badge"><?php echo 2 + count($accounts); ?> settings</span><span
  class="zsr-details-help">Account names are used by QuickBooks, Wave and FreshBooks; account
  codes by Xero and Sage. Match these to the chart of accounts in the accounting program (ask
  your accountant for theirs), then the export imports without re-typing.</span></summary>
<div class="zsr-details-body">
<div class="zsr-row" data-search="accounting journal entries daily period granularity zenx_sales_report_acct_granularity">
  <div class="zsr-row-label"><label for="ZENX_SALES_REPORT_ACCT_GRANULARITY">Journal entries</label>
    <span class="zsr-help">One balanced entry per day, or one for the whole period picked in
    the filters.</span></div>
  <div class="zsr-row-field"><select name="ZENX_SALES_REPORT_ACCT_GRANULARITY" id="ZENX_SALES_REPORT_ACCT_GRANULARITY">
<option value="daily"<?php echo ZenxSalesReportManager::setting('ZENX_SALES_REPORT_ACCT_GRANULARITY', 'daily') !== 'period' ? ' selected' : ''; ?>>One per day</option>
<option value="period"<?php echo ZenxSalesReportManager::setting('ZENX_SALES_REPORT_ACCT_GRANULARITY', 'daily') === 'period' ? ' selected' : ''; ?>>One for the whole period</option>
</select></div>
</div>
<div class="zsr-row" data-search="accounting xero tax rate name zenx_sales_report_acct_xero_tax_rate">
  <div class="zsr-row-label"><label for="ZENX_SALES_REPORT_ACCT_XERO_TAX_RATE">Xero tax rate name</label>
    <span class="zsr-help">Tax rate name written into the Xero manual-journal export; it must
    match a tax rate in Xero.</span></div>
  <div class="zsr-row-field"><input type="text" name="ZENX_SALES_REPORT_ACCT_XERO_TAX_RATE" id="ZENX_SALES_REPORT_ACCT_XERO_TAX_RATE" size="20"
value="<?php echo zsr_e(ZenxSalesReportManager::setting('ZENX_SALES_REPORT_ACCT_XERO_TAX_RATE', 'Tax Exempt')); ?>"></div>
</div>
<?php foreach ($accounts as $key => $acct): ?>
<div class="zsr-row" data-search="accounting account <?php echo zsr_e(strtolower($acct['label'] . ' ' . $key)); ?> name code">
  <div class="zsr-row-label"><label for="acct_name_<?php echo zsr_e($key); ?>"><?php echo zsr_e($acct['label']); ?></label>
    <span class="zsr-help">Name for QuickBooks / Wave / FreshBooks, code for Xero / Sage.</span></div>
  <div class="zsr-row-field"><div class="zsr-acct-fields">
    <label>Name<br><input type="text" name="acct_name_<?php echo zsr_e($key); ?>" id="acct_name_<?php echo zsr_e($key); ?>" size="32" value="<?php echo zsr_e($acct['name']); ?>"></label>
    <label>Code<br><input type="text" name="acct_code_<?php echo zsr_e($key); ?>" id="acct_code_<?php echo zsr_e($key); ?>" size="10" value="<?php echo zsr_e($acct['code']); ?>"></label>
  </div></div>
</div>
<?php endforeach; ?>
</div>
</details>

<div class="zsr-set-savebar" id="zsrSettingsSavebar">
  <span class="zsr-set-dirty" id="zsrSettingsDirty">No unsaved changes</span>
  <button type="submit" class="btn btn-primary">Save settings</button>
</div>
</form>
</section>
<script>
(function () {
  var form = document.getElementById('zsrSettingsForm');
  if (!form) return;
  var search = document.getElementById('zsrSettingsSearch');
  var count = document.getElementById('zsrSettingsCount');
  var noResults = document.getElementById('zsrSettingsNoResults');
  var sections = Array.prototype.slice.call(form.querySelectorAll('.zsr-details'));
  var initialOpen = sections.map(function (s) { return s.open; });
  function applySearch() {
    var q = (search.value || '').trim().toLowerCase();
    var terms = q === '' ? [] : q.split(/\s+/);
    var matches = 0;
    sections.forEach(function (section, i) {
      var sectionMatches = 0;
      section.querySelectorAll('.zsr-row').forEach(function (row) {
        var hay = row.getAttribute('data-search') || '';
        var show = terms.every(function (t) { return hay.indexOf(t) !== -1; });
        row.style.display = show ? '' : 'none';
        if (show) { sectionMatches++; matches++; }
      });
      section.style.display = sectionMatches > 0 ? '' : 'none';
      section.open = terms.length > 0 ? sectionMatches > 0 : initialOpen[i];
    });
    count.textContent = terms.length === 0 ? '' :
      matches + (matches === 1 ? ' setting matches' : ' settings match');
    noResults.hidden = !(terms.length > 0 && matches === 0);
  }
  if (search) {
    search.addEventListener('input', applySearch);
    search.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') e.preventDefault();
    });
  }
  var expand = document.getElementById('zsrSettingsExpand');
  var collapse = document.getElementById('zsrSettingsCollapse');
  if (expand) expand.addEventListener('click', function () {
    sections.forEach(function (s) { s.open = true; });
  });
  if (collapse) collapse.addEventListener('click', function () {
    sections.forEach(function (s) { s.open = false; });
  });
  var saveBar = document.getElementById('zsrSettingsSavebar');
  var dirtyLabel = document.getElementById('zsrSettingsDirty');
  var inputs = Array.prototype.slice.call(
    form.querySelectorAll('[name^="ZENX_SALES_REPORT_"], [name^="acct_name_"], [name^="acct_code_"]'));
  var initial = inputs.map(function (el) { return el.value; });
  var submitting = false;
  function isDirty() {
    return inputs.some(function (el, i) { return el.value !== initial[i]; });
  }
  function refreshDirty() {
    var dirty = isDirty();
    dirtyLabel.textContent = dirty ? 'Unsaved changes — press Save settings' : 'No unsaved changes';
    saveBar.classList.toggle('zsr-set-dirty-on', dirty);
  }
  inputs.forEach(function (el) {
    el.addEventListener('input', refreshDirty);
    el.addEventListener('change', refreshDirty);
  });
  form.addEventListener('submit', function () { submitting = true; });
  window.addEventListener('beforeunload', function (e) {
    if (!submitting && isDirty()) {
      e.preventDefault();
      e.returnValue = '';
    }
  });
  refreshDirty();
})();
</script>
<?php endif; ?>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
<div id="zsr-tooltip" role="tooltip"></div>
<script>
(function(){
  var tip=document.getElementById('zsr-tooltip');
  function show(el,x,y){tip.textContent=el.getAttribute('data-tip');tip.style.display='block';move(x,y);}
  function move(x,y){var w=tip.offsetWidth;tip.style.left=Math.min(x+14,window.innerWidth-w-8)+'px';tip.style.top=(y-42)+'px';}
  function hide(){tip.style.display='none';}
  document.querySelectorAll('.zsr-tip').forEach(function(el){
    el.addEventListener('mouseenter',function(e){show(el,e.clientX,e.clientY);});
    el.addEventListener('mousemove',function(e){move(e.clientX,e.clientY);});
    el.addEventListener('mouseleave',hide);
    el.addEventListener('click',function(e){show(el,e.clientX,e.clientY);});
    el.addEventListener('touchstart',function(e){var t=e.touches[0];show(el,t.clientX,t.clientY);},{passive:true});
  });
  document.addEventListener('touchstart',function(e){if(!e.target.classList||!e.target.classList.contains('zsr-tip'))hide();},{passive:true});
})();
</script>
</body></html>
