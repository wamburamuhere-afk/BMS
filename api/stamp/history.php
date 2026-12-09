<?php
/**
 * api/stamp/history.php — Stamped Documents history and "Check a copy"
 * (digital_stamp_plan.md §7.4).
 *
 * GET  action=list     DataTables (server side): reference, document, stamps, pages, who, when
 *                      filters: period (all|today|7d|30d|month|custom) + from/to, stamp_id, user_id
 * GET  action=filters  stamps (and people, for those who see everyone's history) for the filters
 * GET  action=details&id=N  one record: its placements and fingerprints
 * POST action=verify   file [+ id] → is this exactly the stamped copy on record? (Check a copy right)
 *
 * Everyone with the Digital Stamp view right sees their own records;
 * digital_stamp_manage view sees everyone's. "Check a copy" needs
 * digital_stamp_verify. Module switch and rights are checked on every request.
 */
require_once __DIR__ . '/../../roots.php';
require_once ROOT_DIR . '/core/digital_stamp.php';

function dshJson(array $body, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body);
    exit;
}

if (!isAuthenticated()) dshJson(['success' => false, 'message' => t('Unauthorized')], 401);
$_SESSION['user_lang'] = $_SESSION['user_lang'] ?? get_setting('user_language_' . (int)$_SESSION['user_id'], 'en');
loadLanguage($_SESSION['user_lang']);

$action = (string)($_REQUEST['action'] ?? '');
$me     = (int)$_SESSION['user_id'];
$all    = dstCanSeeAllHistory();
if (!($action === 'verify' ? (dstCanOpen() && dstCanVerify()) : dstCanOpen())) dshJson(['success' => false, 'message' => t('Permission denied')], 403);

/** "First Last", else the username. */
const DSH_NAME_SQL = "COALESCE(NULLIF(TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))),''), u.username, CONCAT('#', d.stamped_by))";

function dshWhen(?string $dt): string { return $dt ? date('d M Y, H:i', strtotime($dt)) : ''; }

/** One record the user may see, or null. */
function dshRecord(PDO $pdo, int $id, int $me, bool $all): ?array
{
    $q = $pdo->prepare("SELECT d.*, " . DSH_NAME_SQL . " AS by_name FROM stamped_documents d LEFT JOIN users u ON u.user_id = d.stamped_by WHERE d.stamped_id = ?");
    $q->execute([$id]);
    $d = $q->fetch(PDO::FETCH_ASSOC);
    if (!$d || ((int)$d['stamped_by'] !== $me && !$all)) return null;
    return $d;
}

function dshDownloadUrl(int $id, bool $original = false): string
{
    return buildUrl('api/stamp/stamp.php') . '?action=download&id=' . $id . ($original ? '&file=original' : '');
}

try {
    switch ($action) {
        case 'list': {
            $where = []; $args = [];
            if (!$all) { $where[] = 'd.stamped_by = ?'; $args[] = $me; }
            $total = (int)(function () use ($pdo, $where, $args) {
                $q = $pdo->prepare("SELECT COUNT(*) FROM stamped_documents d" . ($where ? ' WHERE ' . implode(' AND ', $where) : ''));
                $q->execute($args);
                return $q->fetchColumn();
            })();

            $period = (string)($_GET['period'] ?? 'all');
            $today = date('Y-m-d');
            $from = $to = null;
            if ($period === 'today') { $from = $to = $today; }
            elseif ($period === '7d') { $from = date('Y-m-d', strtotime('-6 days')); $to = $today; }
            elseif ($period === '30d') { $from = date('Y-m-d', strtotime('-29 days')); $to = $today; }
            elseif ($period === 'month') { $from = date('Y-m-01'); $to = $today; }
            elseif ($period === 'custom') {
                $ok = static fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4));
                $from = $ok($_GET['from'] ?? null) ? $_GET['from'] : null;
                $to   = $ok($_GET['to'] ?? null) ? $_GET['to'] : null;
            }
            if ($from) { $where[] = 'd.stamped_at >= ?'; $args[] = $from . ' 00:00:00'; }
            if ($to)   { $where[] = 'd.stamped_at <= ?'; $args[] = $to . ' 23:59:59'; }
            if (($sid = (int)($_GET['stamp_id'] ?? 0)) > 0) {
                $where[] = 'EXISTS (SELECT 1 FROM stamped_document_marks m WHERE m.stamped_id = d.stamped_id AND m.stamp_id = ?)'; $args[] = $sid;
            }
            if ($all && ($uid = (int)($_GET['user_id'] ?? 0)) > 0) { $where[] = 'd.stamped_by = ?'; $args[] = $uid; }
            $search = trim((string)($_GET['search']['value'] ?? ''));
            if ($search !== '') {
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($search, 0, 100)) . '%';
                $where[] = "(d.reference LIKE ? OR d.title LIKE ? OR " . DSH_NAME_SQL . " LIKE ?
                             OR EXISTS (SELECT 1 FROM stamped_document_marks m JOIN company_stamps s ON s.stamp_id = m.stamp_id WHERE m.stamped_id = d.stamped_id AND s.name LIKE ?))";
                array_push($args, $like, $like, $like, $like);
            }
            $sqlWhere = $where ? ' WHERE ' . implode(' AND ', $where) : '';
            $q = $pdo->prepare("SELECT COUNT(*) FROM stamped_documents d LEFT JOIN users u ON u.user_id = d.stamped_by" . $sqlWhere);
            $q->execute($args);
            $filtered = (int)$q->fetchColumn();

            $cols = [1 => 'd.reference', 2 => 'd.title', 4 => 'd.page_count', 5 => 'by_name', 6 => 'd.stamped_at'];
            $oc = (int)($_GET['order'][0]['column'] ?? 6);
            $od = strtolower((string)($_GET['order'][0]['dir'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';
            $orderBy = ($cols[$oc] ?? 'd.stamped_at') . ' ' . $od . ', d.stamped_id ' . $od;
            $start = max(0, (int)($_GET['start'] ?? 0));
            $len = (int)($_GET['length'] ?? 25);
            $len = $len < 1 || $len > 100 ? 25 : $len;

            $q = $pdo->prepare("
                SELECT d.stamped_id, d.reference, d.title, d.page_count, d.stamped_at, d.stamped_by, d.original_path,
                       " . DSH_NAME_SQL . " AS by_name,
                       (SELECT GROUP_CONCAT(DISTINCT s.name ORDER BY s.name SEPARATOR ', ')
                          FROM stamped_document_marks m JOIN company_stamps s ON s.stamp_id = m.stamp_id
                         WHERE m.stamped_id = d.stamped_id) AS stamps,
                       (SELECT COUNT(*) FROM stamped_document_marks m WHERE m.stamped_id = d.stamped_id) AS marks
                  FROM stamped_documents d LEFT JOIN users u ON u.user_id = d.stamped_by
                $sqlWhere
              ORDER BY $orderBy
                 LIMIT $start, $len
            ");
            $q->execute($args);
            $rows = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $id = (int)$r['stamped_id'];
                $rows[] = [
                    'id' => $id, 'reference' => $r['reference'], 'title' => $r['title'], 'stamps' => (string)$r['stamps'],
                    'marks' => (int)$r['marks'], 'pages' => (int)$r['page_count'], 'by' => $r['by_name'], 'mine' => (int)$r['stamped_by'] === $me,
                    'at' => dshWhen($r['stamped_at']), 'at_iso' => $r['stamped_at'],
                    'original_kind' => strtoupper(pathinfo((string)$r['original_path'], PATHINFO_EXTENSION)),
                    'download_url' => dshDownloadUrl($id), 'original_url' => dshDownloadUrl($id, true),
                ];
            }
            dshJson(['draw' => (int)($_GET['draw'] ?? 0), 'recordsTotal' => $total, 'recordsFiltered' => $filtered, 'data' => $rows]);
        }

        case 'filters': {
            $stamps = $pdo->query("
                SELECT DISTINCT s.stamp_id AS id, s.name, s.status FROM company_stamps s
                 WHERE s.status = 'active' OR EXISTS (SELECT 1 FROM stamped_document_marks m WHERE m.stamp_id = s.stamp_id)
              ORDER BY s.name")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($stamps as &$s) { $s['id'] = (int)$s['id']; if ($s['status'] !== 'active') $s['name'] .= ' (' . t('archived') . ')'; unset($s['status']); }
            unset($s);
            $people = [];
            if ($all) {
                $people = $pdo->query("
                    SELECT DISTINCT d.stamped_by AS id, " . DSH_NAME_SQL . " AS name
                      FROM stamped_documents d LEFT JOIN users u ON u.user_id = d.stamped_by
                  ORDER BY name LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($people as &$p) $p['id'] = (int)$p['id'];
                unset($p);
            }
            dshJson(['success' => true, 'stamps' => $stamps, 'people' => $people]);
        }

        case 'details': {
            $d = dshRecord($pdo, (int)($_GET['id'] ?? 0), $me, $all);
            if (!$d) dshJson(['success' => false, 'message' => t('Not found')], 404);
            $q = $pdo->prepare("
                SELECT m.page_no, m.x_mm, m.y_mm, m.width_mm, m.height_mm, m.rotation_deg, m.opacity, m.date_text, m.signature_id,
                       COALESCE(s.name, CONCAT('#', m.stamp_id)) AS stamp
                  FROM stamped_document_marks m LEFT JOIN company_stamps s ON s.stamp_id = m.stamp_id
                 WHERE m.stamped_id = ? ORDER BY m.page_no, m.mark_id");
            $q->execute([(int)$d['stamped_id']]);
            $marks = array_map(static fn($m) => [
                'page' => (int)$m['page_no'], 'stamp' => $m['stamp'],
                'size' => rtrim(rtrim(number_format((float)$m['width_mm'], 1, '.', ''), '0'), '.') . ' × ' . rtrim(rtrim(number_format((float)$m['height_mm'], 1, '.', ''), '0'), '.') . ' mm',
                'tilt' => (float)$m['rotation_deg'], 'ink' => (int)$m['opacity'],
                'date' => $m['date_text'], 'signature' => $m['signature_id'] !== null,
            ], $q->fetchAll(PDO::FETCH_ASSOC));
            $mb = static fn($b) => $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : max(1, (int)round($b / 1024)) . ' KB';
            dshJson(['success' => true, 'record' => [
                'id' => (int)$d['stamped_id'], 'reference' => $d['reference'], 'title' => $d['title'], 'pages' => (int)$d['page_count'],
                'by' => $d['by_name'], 'at' => dshWhen($d['stamped_at']),
                'stamped_hash' => $d['stamped_hash'], 'original_hash' => $d['original_hash'],
                'stamped_size' => $mb((int)$d['stamped_size']), 'original_size' => $mb((int)$d['original_size']),
                'original_kind' => strtoupper(pathinfo((string)$d['original_path'], PATHINFO_EXTENSION)),
                'stamped_on_disk' => dstAbsPath((string)$d['stamped_path']) !== null,
                'original_on_disk' => dstAbsPath((string)$d['original_path']) !== null,
                'download_url' => dshDownloadUrl((int)$d['stamped_id']), 'original_url' => dshDownloadUrl((int)$d['stamped_id'], true),
                'marks' => $marks,
            ]]);
        }

        case 'verify': {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') dshJson(['success' => false, 'message' => t('Method not allowed')], 405);
            if (!$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) dshJson(['success' => false, 'message' => t('The file is larger than 30 MB.')], 413);
            csrf_check();
            $f = $_FILES['file'] ?? null;
            if (!$f || (int)($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($f['tmp_name']) || !is_file($f['tmp_name'])) {
                dshJson(['success' => false, 'message' => t('Choose the file to check.')], 422);
            }
            if (filesize($f['tmp_name']) > 30 * 1048576) dshJson(['success' => false, 'message' => t('The file is larger than 30 MB.')], 413);
            // Only the fingerprint is used: the file itself is never kept.
            $hash = hash_file('sha256', $f['tmp_name']);
            @unlink($f['tmp_name']);

            $one = (int)($_POST['id'] ?? 0);
            if ($one > 0) {
                // A chosen record: only one this user may see in the history.
                $d = dshRecord($pdo, $one, $me, $all);
                if (!$d) dshJson(['success' => false, 'message' => t('Not found')], 404);
            } else {
                // Any record: details are shown only when the file matches (whoever holds it already has it).
                $q = $pdo->prepare("SELECT d.*, " . DSH_NAME_SQL . " AS by_name FROM stamped_documents d LEFT JOIN users u ON u.user_id = d.stamped_by
                                     WHERE d.stamped_hash = ? OR d.original_hash = ? ORDER BY d.stamped_hash = ? DESC, d.stamped_id DESC LIMIT 1");
                $q->execute([$hash, $hash, $hash]);
                $d = $q->fetch(PDO::FETCH_ASSOC) ?: null;
            }

            $result = 'different';
            if ($d && hash_equals((string)$d['stamped_hash'], $hash)) $result = 'stamped';
            elseif ($d && hash_equals((string)$d['original_hash'], $hash)) $result = 'original';
            $mayOpen = $d && ((int)$d['stamped_by'] === $me || $all);
            $out = ['success' => true, 'result' => $result, 'fingerprint' => $hash];
            if ($d && ($result !== 'different' || $one > 0)) {
                $out['record'] = [
                    'id' => (int)$d['stamped_id'], 'reference' => $d['reference'], 'title' => $d['title'],
                    'by' => $d['by_name'], 'at' => dshWhen($d['stamped_at']), 'pages' => (int)$d['page_count'],
                    'stamped_hash' => $d['stamped_hash'],
                    'download_url' => $mayOpen ? dshDownloadUrl((int)$d['stamped_id']) : null,
                ];
            }
            logActivity($pdo, $me, 'Digital Stamp', 'Checked a copy' . ($d ? ' against ' . $d['reference'] : '') . ': ' . $result);
            dshJson($out);
        }

        default:
            dshJson(['success' => false, 'message' => t('Unknown action')], 400);
    }
} catch (Throwable $e) {
    error_log('[digital_stamp] history api: ' . $e->getMessage());
    dshJson(['success' => false, 'message' => t('Something went wrong. Please try again.')], 500);
}
