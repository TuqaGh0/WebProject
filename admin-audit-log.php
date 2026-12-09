<?php
require_once __DIR__ . '/config/admin-tools.php';
function auditLabel($value): string { return ucwords(str_replace('_', ' ', (string)$value)); }
function auditValue($key, $value): string {
    if ($value === null || $value === '') return 'Not set';
    if (in_array($key, ['is_active','registration_open'], true)) return $value ? ($key === 'is_active' ? 'Active' : 'Open') : ($key === 'is_active' ? 'Inactive' : 'Closed');
    if (is_bool($value)) return $value ? 'Yes' : 'No';
    return is_array($value) ? implode(', ', array_map(fn($v) => auditValue('', $v), $value)) : (string)$value;
}
function auditDecode($value): array {
    if ($value === null || $value === '') return [];
    $decoded = json_decode($value, true);
    return is_array($decoded) ? $decoded : ['value' => $value];
}
function auditClass($action): string {
    return in_array($action,['create','activate'],true) ? 'audit-green' : (in_array($action,['delete','remove','deactivate'],true) ? 'audit-red' : 'audit-blue');
}
$filters = [];
foreach (['entity','action','admin_name','from','to'] as $key) $filters[$key] = trim(filter_input(INPUT_GET,$key) ?? '');
$id = filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT) ?: 0;
$columns = 'id, admin_name, action, entity, record_id, previous_value, updated_value, reason, created_at';
$choices = [];
foreach (['entity','action','admin_name'] as $key) $choices[$key] = $pdo->query("SELECT DISTINCT $key FROM admin_audit_log ORDER BY $key")->fetchAll(PDO::FETCH_COLUMN);
$where = []; $params = []; $error = '';
foreach (['entity','action','admin_name'] as $key) if ($filters[$key] !== '') { $where[] = "$key = ?"; $params[] = $filters[$key]; }
foreach (['from','to'] as $key) if ($filters[$key] !== '') {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d',$filters[$key]);
    if (!$date || $date->format('Y-m-d') !== $filters[$key]) $error = 'Enter valid dates.';
    else { $where[] = $key === 'from' ? 'created_at >= ?' : 'created_at < DATE_ADD(?, INTERVAL 1 DAY)'; $params[] = $filters[$key]; }
}
if ($filters['from'] && $filters['to'] && $filters['from'] > $filters['to']) $error = 'Start date must not be after end date.';
$query = $where ? ' WHERE '.implode(' AND ',$where) : '';
$entries = (!$id && !$error) ? adminQuery($pdo,"SELECT $columns FROM admin_audit_log$query ORDER BY id DESC LIMIT 100",$params)->fetchAll(PDO::FETCH_ASSOC) : [];
$entry = $id ? adminQuery($pdo,"SELECT $columns FROM admin_audit_log WHERE id = ?",[$id])->fetch(PDO::FETCH_ASSOC) : null;
$back = 'admin-audit-log.php?'.http_build_query(array_filter($filters,fn($v)=>$v!==''));
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Audit Log - Smart University</title><link rel="stylesheet" href="css/style.css"><link rel="stylesheet" href="css/admin.css">
<style>
.audit-heading,.audit-title{display:flex;align-items:center;gap:14px;flex-wrap:wrap}.audit-heading{justify-content:space-between;width:100%}.audit-title h1{margin:0}.audit-icon{display:grid;place-items:center;width:65px;height:65px;border-radius:18px;background:#ffffff33;color:white}.audit-label{display:block;color:white!important;font-size:12px;letter-spacing:1.5px;margin-bottom:6px}.audit-back{color:white!important;border:1px solid #ffffff99;padding:10px 16px;border-radius:8px;text-decoration:none}.audit-green,.audit-red,.audit-blue{font-weight:700;white-space:nowrap}.audit-green{color:#15803d}.audit-red{color:#b91c1c}.audit-blue{color:#245a94}.audit-meta{display:flex;gap:24px;flex-wrap:wrap;margin:16px 0}.audit-meta div{min-width:120px}.audit-meta strong{display:block;margin-bottom:5px}.audit-values td{white-space:normal!important;overflow-wrap:anywhere;vertical-align:top}.audit-values{width:100%;table-layout:fixed}.audit-values th:first-child{width:28%}.audit-reason{overflow-wrap:anywhere}.audit-empty{color:#64748b}
</style></head><body class="dashboard-page admin-portal">
<?php require __DIR__ . '/config/admin-navbar.php'; ?>
<main class="student-dashboard"><section class="student-welcome admin-page-heading"><div class="student-welcome-content audit-heading"><div class="audit-title"><span class="audit-icon" aria-hidden="true"><svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="5" y="4" width="14" height="18" rx="2"/><rect x="9" y="2" width="6" height="4" rx="1"/><path d="M9 10h6M9 14h6M9 18h6"/></svg></span><div><span class="audit-label">ADMIN PORTAL</span><h1>Audit Log</h1></div></div><?php if ($id): ?><a class="audit-back" href="<?= adminEscape($back) ?>">&#8592; Back to Audit Log</a><?php endif ?></div></section>
<?php if ($id): ?><section class="admin-panel">
<?php if (!$entry): ?><p>No matching entry.</p><?php else: ?>
<h2>Operation details</h2><div class="audit-meta">
<?php foreach (['admin_name'=>'Administrator','action'=>'Action','entity'=>'Entity','record_id'=>'Record ID','created_at'=>'Date and time'] as $key=>$label): ?><div><strong><?= adminEscape($label) ?></strong><span class="<?= $key==='action'?auditClass($entry['action']):'' ?>"><?= adminEscape(in_array($key,['action','entity'],true)?auditLabel($entry[$key]):(string)$entry[$key]) ?></span></div><?php endforeach ?></div>
<?php if (!empty($entry['reason'])): ?><p class="audit-reason"><strong>Reason:</strong> <?= adminEscape($entry['reason']) ?></p><?php endif ?>
<?php $before=auditDecode($entry['previous_value']); $after=auditDecode($entry['updated_value']); $changes=[];
foreach (array_unique(array_merge(array_keys($before),array_keys($after))) as $key) {
    if (preg_match('/password|token|secret/i',(string)$key)) continue;
    if (array_key_exists($key,$before) && array_key_exists($key,$after) && $before[$key] === $after[$key]) continue;
    $changes[]=$key;
} ?>
<h3><?= $entry['action']==='create'?'Created values':($entry['action']==='delete'?'Deleted values':'Changed fields') ?></h3>
<?php if (!$changes): ?><p class="audit-empty">No changed fields recorded.</p><?php else: ?><div class="admin-table"><table class="audit-values"><thead><tr><th>Field</th><th>Previous value</th><th>Updated value</th></tr></thead><tbody>
<?php foreach ($changes as $key): ?><tr><td><?= adminEscape(auditLabel($key)) ?></td><td><?= adminEscape(array_key_exists($key,$before)?auditValue($key,$before[$key]):'—') ?></td><td><?= adminEscape(array_key_exists($key,$after)?auditValue($key,$after[$key]):'—') ?></td></tr><?php endforeach ?></tbody></table></div><?php endif ?>
<?php endif ?></section><?php else: ?><section class="admin-panel"><h2>Activity records</h2><form method="get">
<?php foreach (['entity'=>'Entity','action'=>'Action','admin_name'=>'Administrator'] as $key=>$label): ?><label><?= adminEscape($label) ?><select name="<?= $key ?>"><option value="">All</option><?php foreach ($choices[$key] as $option): ?><option value="<?= adminEscape($option) ?>" <?= $filters[$key]===$option?'selected':'' ?>><?= adminEscape($key==='admin_name'?$option:auditLabel($option)) ?></option><?php endforeach ?></select></label><?php endforeach ?>
<label>From <input type="date" name="from" value="<?= adminEscape($filters['from']) ?>"></label><label>To <input type="date" name="to" value="<?= adminEscape($filters['to']) ?>"></label><button class="admin-button" type="submit">Filter</button><a href="admin-audit-log.php">Clear filters</a></form>
<?php if ($error): ?><p role="alert"><?= adminEscape($error) ?></p><?php endif ?><p>Displayed entries: <?= count($entries) ?> (latest 100 matching entries)</p>
<?php if (!$entries): ?><p>No matching entries.</p><?php else: ?><div class="admin-table"><table><thead><tr><th>Administrator</th><th>Action</th><th>Entity</th><th>Record ID</th><th>Date and time</th><th>Details</th></tr></thead><tbody>
<?php foreach ($entries as $row): ?><tr><td><?= adminEscape($row['admin_name']) ?></td><td class="<?= auditClass($row['action']) ?>"><?= adminEscape(auditLabel($row['action'])) ?></td><td><?= adminEscape(auditLabel($row['entity'])) ?></td><td><?= (int)$row['record_id'] ?></td><td><?= adminEscape($row['created_at']) ?></td><td><a href="<?= adminEscape($back.'&id='.(int)$row['id']) ?>">View details</a></td></tr><?php endforeach ?></tbody></table></div><?php endif ?></section><?php endif ?></main></body></html>
