<?php

namespace App\Services\ReportAutomation;

use RuntimeException;

class WorkbookQcHtmlReport
{
    public function write(array $result, array $types, int $maxWellNameLength, bool $includeMissing): string
    {
        $directory = storage_path('app/report-qc/reports');
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException("Cannot create the QC report directory: {$directory}");
        }

        $path = $directory.'/workbook-data-qc-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3)).'.html';
        if (file_put_contents($path, $this->render($result, $types, $maxWellNameLength, $includeMissing), LOCK_EX) === false) {
            throw new RuntimeException("Cannot write the QC HTML report: {$path}");
        }

        return $path;
    }

    private function render(array $result, array $types, int $maxWellNameLength, bool $includeMissing): string
    {
        $findings = $result['findings'];
        $filters = $result['finding_code_filters'] ?? ['only' => [], 'excluded' => []];
        $beforeFilters = $result['all_findings_count'] ?? count($findings);
        $onlyText = $filters['only'] === [] ? 'all' : implode(', ', $filters['only']);
        $excludedText = $filters['excluded'] === [] ? 'none' : implode(', ', $filters['excluded']);
        $counts = array_count_values(array_column($findings, 'code'));
        ksort($counts);
        $totalRows = array_sum($result['rows']);
        $missingWells = 0;
        $missingFields = 0;
        foreach ($result['missing_counts'] as $countsByType) {
            $missingWells += $countsByType['well_name'] ?? 0;
            $missingFields += $countsByType['field_name'] ?? 0;
        }
        $checks = $result['checks'];
        $basicEnabled = in_array('basic', $checks, true);
        $groupCounts = array_count_values(array_column($findings, 'group'));
        $groupRows = '';
        $groupOptions = '<option value="">All check groups</option>';
        foreach ($checks as $group) {
            $groupRows .= '<tr><td>'.$this->escape(ucfirst($group)).'</td><td class="number">'
                .($groupCounts[$group] ?? 0).'</td></tr>';
            $groupOptions .= '<option value="'.$this->escape($group).'">'
                .$this->escape(ucfirst($group)).'</option>';
        }

        $summaryRows = '';
        $codeOptions = '<option value="">All findings</option>';
        foreach ($counts as $code => $count) {
            $summaryRows .= '<tr><td><span class="code">'.$this->escape($code).'</span></td>'
                .'<td class="number">'.$count.'</td></tr>';
            $codeOptions .= '<option value="'.$this->escape($code).'">'.$this->escape($code).'</option>';
        }
        if ($summaryRows === '') {
            $summaryRows = '<tr><td colspan="2" class="empty">No QC findings</td></tr>';
        }

        $lengthRows = '';
        $missingRows = '';
        foreach ($result['rows'] as $type => $rowCount) {
            $label = strtoupper($type);
            $bands = $result['length_bands'][$type] ?? [];
            $missing = $result['missing_counts'][$type] ?? [];
            $lengthRows .= '<tr><td>'.$this->escape($label).'</td><td class="number">'
                .($bands['within_limit'] ?? 0).'</td><td class="number">'
                .($bands['over_limit'] ?? 0).'</td></tr>';
            $missingRows .= '<tr><td>'.$this->escape($label).'</td><td class="number">'
                .($missing['well_name'] ?? 0).'</td><td class="number">'
                .($missing['field_name'] ?? 0).'</td></tr>';
        }
        if (!$basicEnabled) {
            $lengthRows = '<tr><td colspan="3" class="empty">Basic checks not selected</td></tr>';
            $missingRows = '<tr><td colspan="3" class="empty">Basic checks not selected</td></tr>';
        }

        $findingRows = '';
        foreach ($findings as $finding) {
            $group = $this->escape($finding['group']);
            $severity = $this->escape($finding['severity']);
            $code = $this->escape($finding['code']);
            $findingRows .= '<tr data-code="'.$code.'" data-group="'.$group.'" data-severity="'.$severity.'">'
                .'<td>'.$this->escape(ucfirst($finding['group'])).'</td>'
                .'<td><span class="severity '.$severity.'">'.$severity.'</span></td>'
                .'<td><span class="code">'.$code.'</span></td>'
                .'<td>'.$this->escape($finding['workbook']).'</td>'
                .'<td class="cell">'.$this->escape($finding['cell']).'</td>'
                .'<td>'.$this->escape($finding['value']).'</td>'
                .'<td class="detail">'.$this->escape($finding['detail']).'</td>'
                .'</tr>';
        }
        if ($findingRows === '') {
            $findingRows = '<tr id="no-findings"><td colspan="7" class="empty">No findings match the selected checks and code filters.</td></tr>';
        }

        $scope = implode(' and ', array_map('strtoupper', $types));
        $generated = gmdate('M j, Y H:i').' UTC';
        $missingNote = !$basicEnabled ? 'Basic name and cell-type checks were not selected.'
            : ($includeMissing
                ? 'Missing-name records are included below as informational findings.'
                : 'Missing-name records are counted here, but excluded from findings. Use --include-missing to see their cells.');
        $activeChecks = implode(', ', $checks);
        $scopeNote = $result['scope_description'] ?? null;

        return '<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Workbook data QC</title>
<style>
:root{font-family:Segoe UI,Arial,sans-serif;color:#172536;background:#f3f6fa}
*{box-sizing:border-box}body{margin:0}main{max-width:1380px;margin:0 auto;padding:28px 32px 70px}
header{background:#123252;color:#fff;padding:38px 32px;border-radius:18px;margin-bottom:22px}
header p{margin:0 0 8px;color:#a8d8e9;font-size:13px;letter-spacing:.11em;text-transform:uppercase;font-weight:700}
h1{margin:0 0 10px;font-size:30px;letter-spacing:-.03em}header small{color:#d4e5ee;font-size:14px}
.cards{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:22px}
.card,.panel{background:#fff;border:1px solid #dce4eb;box-shadow:0 5px 20px rgba(18,50,82,.04);border-radius:14px}
.card{padding:20px}.card .label{font-size:12px;color:#607386;text-transform:uppercase;letter-spacing:.07em;font-weight:700}
.card .value{font-size:28px;font-weight:750;margin-top:7px;color:#123252}
.panel{padding:23px;margin-bottom:20px}h2{font-size:19px;margin:0 0 8px}p.note{margin:0 0 17px;color:#607386;font-size:14px;line-height:1.5}
.overview{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:20px}
.table-wrap{overflow-x:auto}table{border-collapse:collapse;width:100%;font-size:13px}th{text-align:left;color:#53697e;background:#f4f7fa;font-size:11px;letter-spacing:.06em;text-transform:uppercase}
th,td{padding:11px 12px;border-bottom:1px solid #e8edf2;vertical-align:top}tbody tr:hover{background:#f7fafc}
.number{text-align:right;font-variant-numeric:tabular-nums}.code,.cell{font-family:Consolas,monospace;white-space:nowrap}
.code{color:#265b7f;font-size:12px}.severity{display:inline-block;padding:4px 8px;border-radius:7px;font-size:11px;font-weight:700;text-transform:uppercase}
.severity.error{color:#a0252f;background:#fdebed}.severity.warning{color:#8a5b0a;background:#fff3d6}.severity.info{color:#205d78;background:#e8f5fb}
.toolbar{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin:16px 0}
input,select{border:1px solid #c8d5e0;border-radius:8px;padding:10px 12px;background:#fff;color:#172536;font:inherit;font-size:13px}
input{min-width:260px;flex:1}#visible-count{margin-left:auto;color:#607386;font-size:13px}
.detail{min-width:340px;line-height:1.45;overflow-wrap:anywhere}.empty{text-align:center;color:#718396;padding:23px}
.rule{background:#e8f4f8;border-left:4px solid #2b8da6;padding:13px 16px;border-radius:7px;color:#244b60;font-size:13px;line-height:1.5}
footer{font-size:12px;color:#718396;margin-top:24px}
@media(max-width:850px){main{padding:14px}.cards,.overview{grid-template-columns:1fr 1fr}header{padding:28px 22px}}
@media(max-width:580px){.cards,.overview{grid-template-columns:1fr}input{min-width:100%}#visible-count{margin-left:0}}
@media print{body{background:#fff}main{padding:0}.panel,.card,header{box-shadow:none;break-inside:avoid}.toolbar{display:none}}
</style>
</head>
<body>
<main>
<header><p>Report automation / Quality control</p><h1>Workbook data QC</h1><small>'
            .$this->escape($scope).' · Generated '.$this->escape($generated).' · Source workbooks unchanged<br>Checks: '
            .$this->escape($activeChecks).'<br>Finding codes: include '.$this->escape($onlyText)
            .' · exclude '.$this->escape($excludedText)
            .($scopeNote === null ? '' : '<br>'.$this->escape($scopeNote)).'</small></header>
<section class="cards">
<div class="card"><div class="label">Data rows checked</div><div class="value">'.number_format($totalRows).'</div></div>
<div class="card"><div class="label">QC findings shown</div><div class="value">'.number_format(count($findings)).'</div></div>
<div class="card"><div class="label">Missing well names</div><div class="value">'.($basicEnabled ? number_format($missingWells) : '—').'</div></div>
<div class="card"><div class="label">Missing field names</div><div class="value">'.($basicEnabled ? number_format($missingFields) : '—').'</div></div>
</section>
<section class="panel"><h2>Review rules</h2><p class="note">This report shows '
            .number_format(count($findings)).' of '.number_format($beforeFilters)
            .' detected findings after code filters. It does not edit any workbook.</p>
<div class="rule">Well names have no minimum length and do not need digits. Names longer than '
            .$maxWellNameLength.' characters are flagged. Blank well and field names are counted separately. '
            .$this->escape($missingNote).'<br>Duplicates compare full row values and same-company/well/day keys. '
            .'Integrity checks headers, table coverage and blank rows inside the table. '
            .'History and cost/depth trends compare nearby reports of the same well (up to 30 days apart); '
            .'changed spud/start dates stop trend comparison. Footage is compared only for adjacent report days, '
            .'with a tolerance of the greater of 100 ft or 50% of reported footage. Cost drops greater than '
            .'the greater of 1 unit or 1% are flagged. Short summaries are under 20 characters; repeated '
            .'summaries require at least 40 characters on adjacent days. Findings are review candidates, '
            .'not automatic corrections.</div></section>
<section class="overview">
<div class="panel"><h2>Findings by code</h2><div class="table-wrap"><table><thead><tr><th>Code</th><th class="number">Count</th></tr></thead><tbody>'
            .$summaryRows.'</tbody></table></div></div>
<div class="panel"><h2>Check groups</h2><p class="note">Selected groups and finding counts after code filters.</p>
<div class="table-wrap"><table><thead><tr><th>Group</th><th class="number">Findings</th></tr></thead><tbody>'
            .$groupRows.'</tbody></table></div></div>
<div class="panel"><h2>Well-name lengths</h2><p class="note">Distribution of nonblank names against the selected maximum.</p>
<div class="table-wrap"><table><thead><tr><th>Workbook</th><th class="number">≤'.$maxWellNameLength.'</th><th class="number">>'.$maxWellNameLength.'</th></tr></thead><tbody>'
            .$lengthRows.'</tbody></table></div></div>
<div class="panel"><h2>Missing-name counts</h2><p class="note">Counts are informational, not QC errors.</p>
<div class="table-wrap"><table><thead><tr><th>Workbook</th><th class="number">Well</th><th class="number">Field</th></tr></thead><tbody>'
            .$missingRows.'</tbody></table></div></div>
</section>
<section class="panel" id="findings"><h2>Findings</h2><p class="note">Each cell points to its location in DDR or DWR. Grouped duplicate findings list their row numbers.</p>
<div class="toolbar"><input id="search" type="search" placeholder="Search codes, names, cells, details…">
<select id="group-filter">'.$groupOptions.'</select>
<select id="code-filter">'.$codeOptions.'</select>
<select id="severity-filter"><option value="">All severities</option><option value="error">Errors</option><option value="warning">Warnings</option><option value="info">Info</option></select>
<span id="visible-count"></span></div>
<div class="table-wrap"><table id="findings-table"><thead><tr><th>Group</th><th>Severity</th><th>Code</th><th>Workbook</th><th>Cell</th><th>Value</th><th>Detail</th></tr></thead><tbody>'
            .$findingRows.'</tbody></table></div></section>
<footer>Generated from temporary local workbook copies. Only this HTML report is retained.</footer>
</main>
<script>
const rows=[...document.querySelectorAll("#findings-table tbody tr[data-code]")];
const search=document.getElementById("search");
const group=document.getElementById("group-filter");
const code=document.getElementById("code-filter");
const severity=document.getElementById("severity-filter");
const count=document.getElementById("visible-count");
function applyFilters(){
  const query=search.value.trim().toLowerCase();
  let shown=0;
  for(const row of rows){
    const visible=(!query||row.textContent.toLowerCase().includes(query))
      &&(!group.value||row.dataset.group===group.value)
      &&(!code.value||row.dataset.code===code.value)
      &&(!severity.value||row.dataset.severity===severity.value);
    row.hidden=!visible;
    if(visible)shown++;
  }
  count.textContent=shown.toLocaleString()+" of "+rows.length.toLocaleString()+" findings";
}
for(const control of [search,group,code,severity])control.addEventListener("input",applyFilters);
applyFilters();
</script>
</body></html>';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
