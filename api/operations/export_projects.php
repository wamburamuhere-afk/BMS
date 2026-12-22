<?php
// api/operations/export_projects.php
require_once __DIR__ . '/../../roots.php';

global $pdo;

$status = $_GET['status'] ?? '';
$search = $_GET['search'] ?? '';

try {
    $where = ["1=1"];
    $params = [];
    if($status){ $where[] = "status = ?"; $params[] = $status; }
    if($search){ $where[] = "(project_name LIKE ? OR project_manager LIKE ?)"; $s = "%$search%"; $params[] = $s; $params[] = $s; }
    
    $where_clause = implode(" AND ", $where) . scopeFilterSqlNullable('project');
    $stmt = $pdo->prepare("SELECT project_name, project_manager, start_date, deadline, budget, progress_percent, status, priority FROM projects WHERE $where_clause ORDER BY start_date DESC");
    $stmt->execute($params);
    $projects = $stmt->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="projects_export_' . date('Ymd') . '.csv"');
    $output = fopen('php://output', 'w');
    fputcsv($output, [t('Project Name'), t('Manager'), t('Start Date'), t('Deadline'), t('Budget'), t('Progress (%)'), t('Status'), t('Priority')], escape: '\\');
    foreach($projects as $p) fputcsv($output, $p, escape: '\\');
    fclose($output);
    exit;
} catch (Exception $e) { die(strtr(t('Error: {0}'), ['{0}' => $e->getMessage()])); }
