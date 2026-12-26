<?php
// scope-audit: skip — tender workflow API; tenders reference customers, not project-scoped; deferred to Phase G-2
header('Content-Type: application/json');
require_once __DIR__ . '/../roots.php';
require_once __DIR__ . '/../core/tender_fee.php';

if (!isAuthenticated()) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

if (!canEdit('tenders') && !canCreate('tenders')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => t('Access Denied: you do not have permission to use tender workflow')]);
    exit;
}

global $pdo;
$user_id = $_SESSION['user_id'];
$action = $_REQUEST['action'] ?? '';
$tender_id = $_REQUEST['tender_id'] ?? 0;

// Some actions don't require a tender_id (e.g., getting staff list or adding a new global employee)
$no_tender_actions = ['GET_STAFF_LIST', 'ADD_EMPLOYEE'];

if (!$tender_id && !in_array($action, $no_tender_actions)) {
    echo json_encode(['success' => false, 'message' => t('Invalid Tender ID')]);
    exit;
}

try {
    switch ($action) {
        case 'UPDATE_STATUS':
            $new_status = $_POST['status'] ?? '';
            $stmt = $pdo->prepare("UPDATE tenders SET status = ?, updated_at = NOW() WHERE tender_id = ?");
            $stmt->execute([$new_status, $tender_id]);
            
            logActivity($pdo, $user_id, 'UPDATE', "[Tender Status Update] Changed tender #$tender_id status to $new_status");
            
            echo json_encode(['success' => true, 'message' => strtr(t('Status updated to {0}'), ['{0}' => $new_status])]);
            break;

        case 'APPROVE_TENDER':
            $stmt = $pdo->prepare("UPDATE tenders SET status = 'APPROVED', updated_at = NOW() WHERE tender_id = ?");
            $stmt->execute([$tender_id]);
            logActivity($pdo, $user_id, 'UPDATE', "[Tender Approval] Approved tender #$tender_id. Moved to APPROVED status.");
            echo json_encode(['success' => true, 'message' => t('Tender approved successfully!')]);
            break;

        case 'RECORD_FEE':
            $result = payTenderParticipationFee($pdo, (int)$tender_id, (int)$user_id, [
                'fee_amount'         => $_POST['fee_amount'] ?? 0,
                'bank_account_id'    => $_POST['bank_account_id'] ?? null,
                'expense_account_id' => $_POST['expense_account_id'] ?? null,
            ]);

            if ($result['success']) {
                $feeAmount = $result['fee_amount'] ?? 0;
                $logMsg = $feeAmount > 0
                    ? "[Tender Fee Paid] Paid & posted participation fee of $feeAmount for tender #$tender_id (txn #{$result['transaction_id']}). Moved to INVITATION status."
                    : "[Tender Fee Recorded] No participation fee payable for tender #$tender_id. Moved to INVITATION status.";
                logActivity($pdo, $user_id, 'UPDATE', $logMsg);
            }

            echo json_encode($result);
            break;

        case 'SUBMISSION_PROCESS':
            $currency_choice = $_POST['sub_currency_choice'] ?? t('Tshs');
            $amount_tzs = ($currency_choice === 'Tshs' || $currency_choice === 'Both') ? ($_POST['sub_amount_tzs'] ?? 0) : null;
            $amount_usd = ($currency_choice === 'USD' || $currency_choice === 'Both') ? ($_POST['sub_amount_usd'] ?? 0) : null;
            
            $doc_tzs = null;
            $doc_usd = null;

            $upload_dir = ROOT_DIR . '/uploads/tenders/submissions/';
            if (!is_dir($upload_dir)) mkdir($upload_dir, 0777, true);

            if (isset($_FILES['sub_doc_tzs']) && $_FILES['sub_doc_tzs']['error'] === UPLOAD_ERR_OK) {
                $fname = 'tzs_' . bin2hex(random_bytes(8)) . '_' . bmsUploadReadableName($_FILES['sub_doc_tzs']['name']);
                assertUploadWithinQuota($pdo, (int)$_FILES['sub_doc_tzs']['size']);
                move_uploaded_file($_FILES['sub_doc_tzs']['tmp_name'], $upload_dir . $fname);
                $doc_tzs = 'uploads/tenders/submissions/' . $fname;
                registerFileInLibrary($pdo, $doc_tzs, $_FILES['sub_doc_tzs']['name'], $_FILES['sub_doc_tzs']['size'], 'Tender Submission (TZS) - Tender #' . $tender_id, 'tender,submission,tzs', $user_id);
            }

            if (isset($_FILES['sub_doc_usd']) && $_FILES['sub_doc_usd']['error'] === UPLOAD_ERR_OK) {
                $fname = 'usd_' . bin2hex(random_bytes(8)) . '_' . bmsUploadReadableName($_FILES['sub_doc_usd']['name']);
                assertUploadWithinQuota($pdo, (int)$_FILES['sub_doc_usd']['size']);
                move_uploaded_file($_FILES['sub_doc_usd']['tmp_name'], $upload_dir . $fname);
                $doc_usd = 'uploads/tenders/submissions/' . $fname;
                registerFileInLibrary($pdo, $doc_usd, $_FILES['sub_doc_usd']['name'], $_FILES['sub_doc_usd']['size'], 'Tender Submission (USD) - Tender #' . $tender_id, 'tender,submission,usd', $user_id);
            }

            $stmt = $pdo->prepare("UPDATE tenders SET 
                status = 'SUBMISSION', 
                currency = ?, 
                tender_amount_tzs = ?, 
                tender_amount_usd = ?, 
                submission_document_tzs = COALESCE(?, submission_document_tzs),
                submission_document_usd = COALESCE(?, submission_document_usd),
                updated_at = NOW() 
                WHERE tender_id = ?");
            
            $stmt->execute([
                $currency_choice === 'Both' ? t('Tshs & USD') : $currency_choice,
                $amount_tzs,
                $amount_usd,
                $doc_tzs,
                $doc_usd,
                $tender_id
            ]);

            // Track Assigned Staff (Technical Submission)
            if (!empty($_POST['staff_ids']) && is_array($_POST['staff_ids'])) {
                $pdo->prepare("DELETE FROM tender_staff WHERE tender_id = ?")->execute([$tender_id]);
                $staff_ids = $_POST['staff_ids'];
                $staff_roles = $_POST['staff_roles'] ?? [];
                
                $staff_stmt = $pdo->prepare("INSERT INTO tender_staff (tender_id, employee_id, role_position) VALUES (?, ?, ?)");
                foreach ($staff_ids as $idx => $emp_id) {
                    $role = $staff_roles[$idx] ?? t('Staff');
                    $staff_stmt->execute([$tender_id, $emp_id, $role]);
                }
            }

            logActivity($pdo, $user_id, 'UPDATE', "[Tender Submission] Recorded financial & technical submission for tender #$tender_id ($currency_choice).");
            echo json_encode(['success' => true, 'message' => t('Financial & Technical submission recorded successfully! Status moved to SUBMISSION.')]);
            break;

        case 'OPENING':
            // Data already stored during registration. Just move status to OPENING.
            $stmt = $pdo->prepare("UPDATE tenders SET status = 'OPENING', updated_at = NOW() WHERE tender_id = ?");
            $stmt->execute([$tender_id]);

            logActivity($pdo, $user_id, 'UPDATE', "[Tender Opening Confirmed] Confirmed opening for tender #$tender_id. Status moved to OPENING.");

            echo json_encode(['success' => true, 'message' => t('Tender opening confirmed. Status updated to OPENING.')]);
            break;

        case 'EVALUATION_PROCESS':
            // Data already stored during registration. Just move status to EVALUATION.
            $stmt = $pdo->prepare("UPDATE tenders SET status = 'EVALUATION', updated_at = NOW() WHERE tender_id = ?");
            $stmt->execute([$tender_id]);

            logActivity($pdo, $user_id, 'UPDATE', "[Tender Evaluation Confirmed] Confirmed evaluation for tender #$tender_id. Status moved to EVALUATION.");

            echo json_encode(['success' => true, 'message' => t('Tender evaluation confirmed. Status updated to EVALUATION.')]);
            break;

        case 'POST_QUALIFICATION_PROCESS':
            $file_path = null;
            if (isset($_FILES['post_qual_document']) && $_FILES['post_qual_document']['error'] === UPLOAD_ERR_OK) {
                $upload_dir = ROOT_DIR . '/uploads/tenders/evaluation/';
                if (!is_dir($upload_dir)) mkdir($upload_dir, 0777, true);
                $file_name = 'postqual_' . bin2hex(random_bytes(8)) . '_' . bmsUploadReadableName($_FILES['post_qual_document']['name']);
                assertUploadWithinQuota($pdo, (int)$_FILES['post_qual_document']['size']);
                move_uploaded_file($_FILES['post_qual_document']['tmp_name'], $upload_dir . $file_name);
                $file_path = 'uploads/tenders/evaluation/' . $file_name;
                registerFileInLibrary($pdo, $file_path, $_FILES['post_qual_document']['name'], $_FILES['post_qual_document']['size'], 'Post-Qualification Document - Tender #' . $tender_id, 'tender,post-qualification', $user_id);
            }

            // Ensure our column exists (safe guard)
            try {
                $pdo->exec("ALTER TABLE tenders ADD COLUMN post_qualification_document VARCHAR(500) DEFAULT NULL AFTER evaluation_document");
            } catch (Exception $e) { /* ignore if already exists */ }

            if ($file_path) {
                $stmt = $pdo->prepare("UPDATE tenders SET status = 'POST-QUALIFICATION', post_qualification_document = ?, updated_at = NOW() WHERE tender_id = ?");
                $stmt->execute([$file_path, $tender_id]);
            } else {
                $stmt = $pdo->prepare("UPDATE tenders SET status = 'POST-QUALIFICATION', updated_at = NOW() WHERE tender_id = ?");
                $stmt->execute([$tender_id]);
            }

            logActivity($pdo, $user_id, 'UPDATE', "[Post-Qualification Confirmed] Tender #$tender_id moved to POST-QUALIFICATION." . ($file_path ? " Document uploaded." : ""));

            echo json_encode(['success' => true, 'message' => t('Tender moved to POST-QUALIFICATION successfully.')]);
            break;

        case 'NEGOTIATION_CONFIRM':
            $confirmed_sum = $_POST['confirmed_tender_sum'] ?? 0;
            $confirmed_currency = $_POST['confirmed_currency'] ?? t('Tshs');
            $notes = $_POST['negotiation_notes'] ?? '';

            $stmt = $pdo->prepare("UPDATE tenders SET status = 'NEGOTIATION', tender_sum = ?, currency = ?, negotiation_notes = ?, updated_at = NOW() WHERE tender_id = ?");
            $stmt->execute([$confirmed_sum, $confirmed_currency, $notes, $tender_id]);

            logActivity($pdo, $user_id, 'UPDATE', "[Tender Negotiation] Tender #$tender_id moved to NEGOTIATION. Confirmed Amount: $confirmed_currency $confirmed_sum");

            echo json_encode(['success' => true, 'message' => t('Tender moved to NEGOTIATION stage successfully')]);
            break;

        case 'DECISION':
            $status = $_POST['status'] ?? '';
            $loss_reason = $_POST['loss_reason'] ?? null;
            $tender_sum = $_POST['tender_sum'] ?? null;

            if ($status === 'LOSS') {
                $stmt = $pdo->prepare("UPDATE tenders SET status = 'END TENDER', loss_reason = ?, updated_at = NOW() WHERE tender_id = ?");
                $stmt->execute([$loss_reason, $tender_id]);

                logActivity($pdo, $user_id, 'UPDATE', "[Tender Decision] Tender #$tender_id marked LOSS.");
                echo json_encode(['success' => true, 'message' => t('Decision recorded.')]);
                break;
            }

            // Optional Award Letter upload — kept here (file-upload specific,
            // not part of the reusable award logic in core/tender_award.php).
            $award_letter = null;
            if (isset($_FILES['award_letter_document']) && $_FILES['award_letter_document']['error'] === UPLOAD_ERR_OK) {
                $upload_dir = __DIR__ . '/../uploads/tenders/awards/';
                if (!is_dir($upload_dir)) mkdir($upload_dir, 0777, true);

                $file_ext = strtolower(pathinfo($_FILES['award_letter_document']['name'], PATHINFO_EXTENSION));
                $file_name = 'award_' . $tender_id . '_' . bin2hex(random_bytes(12)) . '.' . $file_ext;
                $award_letter = 'uploads/tenders/awards/' . $file_name;
                assertUploadWithinQuota($pdo, (int)$_FILES['award_letter_document']['size']);
                move_uploaded_file($_FILES['award_letter_document']['tmp_name'], $upload_dir . $file_name);
                registerFileInLibrary($pdo, $award_letter, $_FILES['award_letter_document']['name'], $_FILES['award_letter_document']['size'], 'Award Letter - Tender #' . $tender_id, 'tender,award-letter', $user_id);
            }

            require_once __DIR__ . '/../core/tender_award.php';
            $result = awardTenderToProject($pdo, (int)$tender_id, (int)$user_id, [
                'tender_sum' => $tender_sum,
                'award_letter_document' => $award_letter,
            ]);

            if (!$result['success']) {
                echo json_encode(['success' => false, 'message' => $result['message']]);
                break;
            }

            logActivity($pdo, $user_id, 'UPDATE', "[Tender Decision] Tender #$tender_id AWARDED. Created project #{$result['project_id']} ({$result['project_name']}).");

            echo json_encode([
                'success' => true,
                'message' => strtr(t('Tender awarded and moved to Projects: {0}'), ['{0}' => $result['project_name']]),
                'project_id' => $result['project_id'],
                'project_name' => $result['project_name'],
            ]);
            break;

        case 'AWARD_RECORDS':


        case 'DELETE':
            // A paid+posted participation fee left real marks on the books
            // (accrual + outflow + bank register row) — deleting the tender
            // must reverse all three first, or the GL keeps a dangling entry
            // pointing at a source that no longer exists (post_principle.md q6).
            $pdo->beginTransaction();
            try {
                reverseTenderParticipationFee($pdo, (int)$tender_id, (int)$user_id);

                $stmt = $pdo->prepare("DELETE FROM tenders WHERE tender_id = ?");
                $stmt->execute([$tender_id]);

                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                echo json_encode(['success' => false, 'message' => strtr(t('Error deleting tender: {0}'), ['{0}' => $e->getMessage()])]);
                break;
            }

            logActivity($pdo, $user_id, 'DELETE', "[Tender Deletion] Deleted tender #$tender_id");

            echo json_encode(['success' => true, 'message' => t('Tender deleted successfully')]);
            break;

        case 'GET_STAFF_LIST':
            $stmt = $pdo->query("SELECT e.employee_id, e.first_name, e.last_name, e.employee_number, d.designation_name 
                                 FROM employees e 
                                 LEFT JOIN designations d ON e.designation_id = d.designation_id 
                                 WHERE e.status = 'active' ORDER BY e.first_name ASC");
            echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
            exit;

        case 'ADD_EMPLOYEE':
            $first_name = $_POST['first_name'] ?? '';
            $middle_name = $_POST['middle_name'] ?? '';
            $last_name = $_POST['last_name'] ?? '';
            $emp_no = $_POST['employee_number'] ?? '';
            $gender = $_POST['gender'] ?? '';
            $email = $_POST['email'] ?? '';
            $phone = $_POST['phone'] ?? '';
            $hire_date = !empty($_POST['hire_date']) ? $_POST['hire_date'] : date('Y-m-d');
            $dep_id = !empty($_POST['department_id']) ? $_POST['department_id'] : null;
            $des_id = !empty($_POST['designation_id']) ? $_POST['designation_id'] : null;
            $type_id = !empty($_POST['employment_type_id']) ? $_POST['employment_type_id'] : null;

            if (!$first_name || !$last_name || !$emp_no) {
                echo json_encode(['success' => false, 'message' => t('Required fields missing (Name or Employee ID)')]);
                exit;
            }

            try {
                $stmt = $pdo->prepare("INSERT INTO employees (first_name, middle_name, last_name, employee_number, gender, email, phone, hire_date, department_id, designation_id, employment_type_id, employment_status, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', 'active', NOW())");
                $stmt->execute([$first_name, $middle_name, $last_name, $emp_no, $gender, $email, $phone, $hire_date, $dep_id, $des_id, $type_id]);
                
                $new_id = $pdo->lastInsertId();
                logActivity($pdo, $user_id, 'CREATE', "[Employee Full Add] Created employee $first_name $last_name ($emp_no) during tender submission.");
                
                echo json_encode(['success' => true, 'message' => strtr(t('Employee {0} registered successfully!'), ['{0}' => $first_name]), 'employee_id' => $new_id]);
            } catch (PDOException $e) {
                echo json_encode(['success' => false, 'message' => strtr(t('Registration Failed: {0}'), ['{0}' => $e->getMessage()])]);
            }
            exit;

        default:
            // Check if it's the specific decision form submit from my modal (which might use a different action name by default or I missed it)
            if (isset($_POST['status']) && !isset($action)) {
                 // handle as decision
            }
            echo json_encode(['success' => false, 'message' => strtr(t('Unknown action: {0}'), ['{0}' => $action])]);
            break;
    }
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => strtr(t('Error: {0}'), ['{0}' => $e->getMessage()])]);
}
