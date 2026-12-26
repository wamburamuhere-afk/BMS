<?php
/**
 * api/ai/ask_quick.php — quick questions of "Ask Smart POS / Ask Smart BMS" (core/ai_quick.php).
 *
 * POST + CSRF, signed-in users with the AI Assistant module and permission. No AI call is made.
 *   action=list    page_key?   → { items: [{key, q}] }   only what this person may ask right now
 *   action=answer  key         → { answer }              access is checked again here
 *   action=match   q           → { answer | null }       a typed question, when AI cannot answer
 */
require_once __DIR__ . '/../../roots.php';
require_once __DIR__ . '/../../core/permissions.php';
require_once __DIR__ . '/../../core/ai_quick.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (isset($_SESSION['user_lang'])) loadLanguage($_SESSION['user_lang']);

if (!isAuthenticated()) { http_response_code(401); echo json_encode(['success' => false, 'message' => 'Unauthorized']); exit; }
if (!canView('ai_assistant')) { http_response_code(403); echo json_encode(['success' => false, 'message' => t('You do not have access to the AI Assistant')]); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['success' => false, 'message' => t('Method not allowed')]); exit; }
csrf_check();

$str = fn(string $k, int $max) => is_string($_POST[$k] ?? null) ? trim(mb_substr($_POST[$k], 0, $max)) : '';

switch ($str('action', 20)) {
    case 'list':
        echo json_encode(['success' => true, 'items' => aiQuickList($str('page_key', 60) ?: null)]);
        break;
    case 'match':
    case 'answer':
        $r = $str('action', 20) === 'answer' ? aiQuickAnswer($str('key', 40)) + ['key' => $str('key', 40)] : aiQuickTyped($str('q', 500));
        if ($r === null) { echo json_encode(['success' => true, 'answer' => null]); break; }
        if ($r['ok']) logActivity($pdo, (int)$_SESSION['user_id'], 'Quick question: ' . $r['key']);
        elseif (in_array($r['reason'] ?? '', ['module_off', 'no_permission'], true)) http_response_code(403);
        echo json_encode($r['ok'] ? ['success' => true, 'answer' => $r['text']] : ['success' => false, 'message' => $r['text'], 'reason' => $r['reason'] ?? 'error']);
        break;
    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => t('Unknown action')]);
}
