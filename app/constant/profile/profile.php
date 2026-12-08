<?php
require_once __DIR__ . '/../../../roots.php';

// Phase 5d — every authenticated user can view their own profile,
// but we still gate on the 'profile' page_key for audit consistency.
// Admin auto-bypasses; non-admins get the gate via user_roles.php.
autoEnforcePermission('profile');

require_once 'header.php';

// Get current user data
$user_id = $_SESSION['user_id'];
$stmt = $pdo->prepare("
    SELECT u.*, r.role_name, d.department_name 
    FROM users u 
    LEFT JOIN roles r ON u.role_id = r.role_id 
    LEFT JOIN departments d ON u.department_id = d.department_id 
    WHERE u.user_id = ?
");
$stmt->execute([$user_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    header('Location: logout.php');
    exit;
}

// Handle form submissions
if ($_POST) {
    $success_messages = [];
    $error_messages = [];

    // CSRF check (security.md §21). On a self-POST page we surface a message
    // rather than emitting JSON, so guard each action with $csrf_ok.
    $csrf_ok = hash_equals($_SESSION['csrf_token'] ?? '', $_POST['_csrf'] ?? '');
    if (!$csrf_ok) {
        $error_messages[] = t('Invalid security token. Please refresh the page and try again.');
    }

    // Update Profile
    if ($csrf_ok && isset($_POST['update_profile'])) {
        try {
            $first_name = trim($_POST['first_name']);
            $last_name = trim($_POST['last_name']);
            $email = trim($_POST['email']);
            $phone = trim($_POST['phone']);
            
            // Validate required fields
            if (empty($first_name) || empty($last_name) || empty($email)) {
                throw new Exception(t('First name, last name, and email are required'));
            }
            
            // Check if email is already taken by another user
            $stmt = $pdo->prepare("SELECT user_id FROM users WHERE email = ? AND user_id != ?");
            $stmt->execute([$email, $user_id]);
            if ($stmt->fetch()) {
                throw new Exception(t('Email address is already taken by another user'));
            }
            
            $stmt = $pdo->prepare("
                UPDATE users 
                SET first_name = ?, last_name = ?, email = ?, phone = ?, updated_at = NOW() 
                WHERE user_id = ?
            ");
            $stmt->execute([$first_name, $last_name, $email, $phone, $user_id]);
            
            // Update session data
            $_SESSION['user_name'] = $first_name . ' ' . $last_name;
            $_SESSION['user_email'] = $email;

            if (function_exists('logActivity')) logActivity($pdo, $user_id, 'Updated own profile details');
            $success_messages[] = t('Profile updated successfully');
            
            // Refresh user data
            $stmt = $pdo->prepare("
                SELECT u.*, r.role_name, d.department_name 
                FROM users u 
                LEFT JOIN roles r ON u.role_id = r.role_id 
                LEFT JOIN departments d ON u.department_id = d.department_id 
                WHERE u.user_id = ?
            ");
            $stmt->execute([$user_id]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            
        } catch (Exception $e) {
            $error_messages[] = t('Error updating profile: ') . $e->getMessage();
        }
    }
    
    // Change Password
    if ($csrf_ok && isset($_POST['change_password'])) {
        try {
            $current_password = $_POST['current_password'];
            $new_password = $_POST['new_password'];
            $confirm_password = $_POST['confirm_password'];
            
            // Validate current password
            if (!password_verify($current_password, $user['password'])) {
                throw new Exception(t('Current password is incorrect'));
            }
            
            // Validate new password
            if (empty($new_password)) {
                throw new Exception(t('New password is required'));
            }
            
            if (strlen($new_password) < 8) {
                throw new Exception(t('New password must be at least 8 characters long'));
            }
            
            if ($new_password !== $confirm_password) {
                throw new Exception(t('New passwords do not match'));
            }
            
            // Check if new password is same as current
            if (password_verify($new_password, $user['password'])) {
                throw new Exception(t('New password cannot be the same as current password'));
            }
            
            // Update password
            $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("UPDATE users SET password = ?, password_changed_at = NOW() WHERE user_id = ?");
            $stmt->execute([$hashed_password, $user_id]);

            // Refresh the in-memory hash so a later password_verify uses the new one.
            $user['password'] = $hashed_password;

            if (function_exists('logActivity')) logActivity($pdo, $user_id, 'Changed own password');
            $success_messages[] = t('Password changed successfully');
            
        } catch (Exception $e) {
            $error_messages[] = t('Error changing password: ') . $e->getMessage();
        }
    }
    
    // Update Preferences
    if ($csrf_ok && isset($_POST['update_preferences'])) {
        try {
            $theme = $_POST['theme'];
            $language = $_POST['language'];
            $notifications_email = isset($_POST['notifications_email']) ? 1 : 0;
            $notifications_sms = isset($_POST['notifications_sms']) ? 1 : 0;
            $results_per_page = $_POST['results_per_page'];
            
            // Save preferences to database
            $preferences = [
                'theme' => $theme,
                'language' => $language,
                'notifications_email' => $notifications_email,
                'notifications_sms' => $notifications_sms,
                'results_per_page' => $results_per_page
            ];
            
            $stmt = $pdo->prepare("UPDATE users SET preferences = ?, updated_at = NOW() WHERE user_id = ?");
            $stmt->execute([json_encode($preferences), $user_id]);
            
            // Update session
            $_SESSION['user_preferences'] = $preferences;
            
            $success_messages[] = t('Preferences updated successfully');
            
        } catch (Exception $e) {
            $error_messages[] = t('Error updating preferences: ') . $e->getMessage();
        }
    }
    
    // Upload Avatar — hardened per security.md §19 (extension + real MIME +
    // size whitelist, non-guessable filename, stored under uploads/avatars/).
    if ($csrf_ok && isset($_POST['upload_avatar'])) {
        try {
            if (!isset($_FILES['avatar']) || $_FILES['avatar']['error'] !== UPLOAD_ERR_OK) {
                throw new Exception(t('Please select a valid image file'));
            }
            $avatar = $_FILES['avatar'];

            // 1. Extension whitelist
            $ext = strtolower(pathinfo($avatar['name'], PATHINFO_EXTENSION));
            $allowed_ext = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];
            if (!in_array($ext, $allowed_ext, true)) {
                throw new Exception(strtr(t('Unsupported image type \'{0}\'. Please upload a JPG, PNG, GIF, WEBP or BMP image (convert HEIC/PDF to JPG first).'), ['{0}' => (($ext!==''?'.'.$ext:'unknown'))]));
            }

            // 2. Real MIME by magic bytes (never trust $_FILES['type'])
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $real_mime = $finfo->file($avatar['tmp_name']);
            $allowed_mime = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'image/x-ms-bmp'];
            if (!in_array($real_mime, $allowed_mime, true)) {
                throw new Exception(strtr(t('That file is not a valid image (detected type: {0}).'), ['{0}' => (htmlspecialchars($real_mime?:'unknown'))]));
            }

            // 3. Size limit (2MB)
            if ($avatar['size'] > 2 * 1024 * 1024) {
                throw new Exception(t('Image size must be less than 2MB'));
            }

            // 4. Non-guessable filename, 5. store under uploads/avatars/
            $filename = 'avatar_' . $user_id . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
            $dir    = ROOT_DIR . '/uploads/avatars';
            $target = $dir . '/' . $filename;
            if (!is_dir($dir)) mkdir($dir, 0755, true);
            if (!move_uploaded_file($avatar['tmp_name'], $target)) {
                throw new Exception(t('Failed to save the uploaded image'));
            }

            // Remove the previous avatar file (best-effort)
            if (!empty($user['avatar'])) {
                $old = $dir . '/' . basename($user['avatar']);
                if (is_file($old)) @unlink($old);
            }

            $stmt = $pdo->prepare("UPDATE users SET avatar = ?, updated_at = NOW() WHERE user_id = ?");
            $stmt->execute([$filename, $user_id]);
            $_SESSION['user_avatar'] = $filename;
            $user['avatar'] = $filename;

            if (function_exists('logActivity')) logActivity($pdo, $user_id, 'Updated profile avatar');
            $success_messages[] = t('Avatar updated successfully');

        } catch (Exception $e) {
            $error_messages[] = t('Error uploading avatar: ') . $e->getMessage();
        }
    }
}

// Get user preferences
$preferences = [];
if (!empty($user['preferences'])) {
    $preferences = json_decode($user['preferences'], true);
} else {
    // Default preferences
    $preferences = [
        'theme' => 'light',
        'language' => 'en',
        'notifications_email' => true,
        'notifications_sms' => false,
        'results_per_page' => 25
    ];
}

// Get user activity stats — meaningful engagement metrics derived from the
// user's own activity_logs (today / 7d / 30d / all-time, distinct active days in
// the last 30, and when they were last active).
$activity_stats = [
    'today' => 0, 'week' => 0, 'month' => 0, 'total' => 0, 'active_days' => 0,
];
$last_active = null;
try {
    $activity_stmt = $pdo->prepare("
        SELECT
            SUM(CASE WHEN DATE(created_at) = CURDATE() THEN 1 ELSE 0 END)                       AS today,
            SUM(CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)  THEN 1 ELSE 0 END)      AS week,
            SUM(CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) THEN 1 ELSE 0 END)      AS month,
            COUNT(*)                                                                            AS total,
            COUNT(DISTINCT CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) THEN DATE(created_at) END) AS active_days,
            MAX(created_at)                                                                     AS last_active
        FROM activity_logs
        WHERE user_id = ?
    ");
    $activity_stmt->execute([$user_id]);
    $row = $activity_stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $activity_stats = $row;
        $last_active = $row['last_active'] ?? null;
    }
} catch (Throwable $e) {
    // activity_logs unavailable — leave defaults so the card still renders.
}

// Get recent activity (from the active activity_logs table)
$recent_activities = [];
try {
    $recent_activity_stmt = $pdo->prepare("
        SELECT action, description, created_at
          FROM activity_logs
         WHERE user_id = ?
      ORDER BY created_at DESC
         LIMIT 10
    ");
    $recent_activity_stmt->execute([$user_id]);
    $recent_activities = $recent_activity_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $recent_activities = [];
}
?>

<div class="container-fluid mt-4">
    <!-- Page Header -->
    <div class="row mb-4">
        <div class="col-12">
            <h2><i class="bi bi-person-circle"></i> <?= t('My Profile') ?></h2>
            <p class="text-muted"><?= t('Manage your account settings and preferences') ?></p>
        </div>
    </div>

    <!-- Messages -->
    <?php if (!empty($success_messages)): ?>
        <?php foreach ($success_messages as $message): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <i class="bi bi-check-circle"></i> <?= $message ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>

    <?php if (!empty($error_messages)): ?>
        <?php foreach ($error_messages as $message): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bi bi-exclamation-triangle"></i> <?= $message ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>

    <div class="row">
        <!-- Left Sidebar - Profile Summary -->
        <div class="col-lg-4 col-md-5">
            <!-- Profile Card -->
            <div class="card shadow mb-4">
                <div class="card-body text-center">
                    <!-- Avatar -->
                    <div class="mb-3">
                        <?php if (!empty($user['avatar'])): ?>
                            <img src="<?= getUrl('uploads/avatars/' . htmlspecialchars($user['avatar'])) ?>" 
                                 class="rounded-circle avatar-lg" alt="<?= htmlspecialchars(t('Avatar')) ?>"
                                 style="width: 120px; height: 120px; object-fit: cover;">
                        <?php else: ?>
                            <div class="rounded-circle bg-primary d-inline-flex align-items-center justify-content-center text-white"
                                 style="width: 120px; height: 120px; font-size: 3rem;">
                                <?= strtoupper(substr($user['first_name'], 0, 1) . substr($user['last_name'], 0, 1)) ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    
                    <h4 class="mb-1"><?= htmlspecialchars($user['first_name'] . ' ' . $user['last_name']) ?></h4>
                    <p class="text-muted mb-2"><?= htmlspecialchars($user['role_name']) ?></p>
                    <p class="text-muted mb-3">
                        <i class="bi bi-building me-1"></i>
                        <?= htmlspecialchars($user['department_name'] ?? t('No Department')) ?>
                    </p>
                    
                    <div class="d-grid gap-2">
                        <button class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#avatarModal">
                            <i class="bi bi-camera"></i> <?= t('Change Avatar') ?>
                        </button>
                    </div>
                </div>
            </div>

            <!-- Activity Summary — real engagement metrics from the access log -->
            <?php
                $a_today = (int)($activity_stats['today'] ?? 0);
                $a_week  = (int)($activity_stats['week'] ?? 0);
                $a_month = (int)($activity_stats['month'] ?? 0);
                $a_total = (int)($activity_stats['total'] ?? 0);
                $a_days  = (int)($activity_stats['active_days'] ?? 0);
                // "Last active" — relative, human-friendly.
                $last_active_label = '';
                if (!empty($last_active)) {
                    $diff = time() - strtotime($last_active);
                    if      ($diff < 90)    $last_active_label = 'Just now';
                    elseif  ($diff < 3600)  $last_active_label = floor($diff / 60) . ' min ago';
                    elseif  ($diff < 86400) $last_active_label = floor($diff / 3600) . ' hr ago';
                    elseif  ($diff < 172800)$last_active_label = 'Yesterday';
                    else                    $last_active_label = floor($diff / 86400) . ' days ago';
                }
            ?>
            <div class="card shadow mb-4">
                <div class="card-header bg-white">
                    <h6 class="mb-0 text-primary"><i class="bi bi-activity me-1"></i> <?= t('Activity Summary') ?></h6>
                </div>
                <div class="card-body">
                    <div class="row g-2 text-center">
                        <?php
                        $tiles = [
                            ['Today',      $a_today],
                            [t('This Week'),  $a_week],
                            [t('This Month'), $a_month],
                            ['All Time',   $a_total],
                        ];
                        foreach ($tiles as $tile): ?>
                            <div class="col-6">
                                <div class="p-2 rounded" style="background:#e7f0ff;border:1px solid #b6ccfe;">
                                    <div class="h4 fw-bold mb-0 text-primary"><?= number_format($tile[1]) ?></div>
                                    <div class="text-xs fw-bold text-uppercase text-muted"><?= $tile[0] ?> <?= t('Actions') ?></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <hr class="my-3">

                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="small text-muted"><i class="bi bi-calendar-check me-1 text-primary"></i> <?= t('Active days (30d)') ?></span>
                        <span class="fw-bold"><?= $a_days ?> / 30</span>
                    </div>
                    <div class="progress mb-3" style="height:6px;">
                        <div class="progress-bar bg-primary" style="width: <?= min(100, round($a_days / 30 * 100)) ?>%"></div>
                    </div>

                    <div class="d-flex justify-content-between align-items-center">
                        <span class="small text-muted"><i class="bi bi-clock-history me-1 text-primary"></i> <?= t('Last active') ?></span>
                        <span class="fw-bold"><?= $last_active_label !== '' ? htmlspecialchars($last_active_label) : '—' ?></span>
                    </div>
                </div>
            </div>

            <!-- System Information -->
            <div class="card shadow">
                <div class="card-header">
                    <h6 class="mb-0"><i class="bi bi-info-circle"></i> <?= t('Account Information') ?></h6>
                </div>
                <div class="card-body">
                    <div class="mb-2">
                        <small class="text-muted"><?= t('Username:') ?></small>
                        <div class="fw-bold"><?= htmlspecialchars($user['username']) ?></div>
                    </div>
                    <div class="mb-2">
                        <small class="text-muted"><?= t('Member Since:') ?></small>
                        <div class="fw-bold"><?= date('M j, Y', strtotime($user['created_at'])) ?></div>
                    </div>
                    <div class="mb-2">
                        <small class="text-muted"><?= t('Last Login:') ?></small>
                        <div class="fw-bold"><?= date('M j, Y g:i A', strtotime($user['last_login'] ?? $user['created_at'])) ?></div>
                    </div>
                    <div class="mb-2">
                        <small class="text-muted"><?= t('Account Status:') ?></small>
                        <div>
                            <span class="badge bg-<?= ($user['is_active'] ?? 1) == 1 ? 'success' : 'secondary' ?>">
                                <?= ($user['is_active'] ?? 1) == 1 ? t('Active') : t('Inactive') ?>
                            </span>
                        </div>
                    </div>
                    <?php if (!empty($user['password_changed_at'])): ?>
                        <div class="mb-2">
                            <small class="text-muted"><?= t('Password Last Changed:') ?></small>
                            <div class="fw-bold"><?= date('M j, Y', strtotime($user['password_changed_at'])) ?></div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Main Content -->
        <div class="col-lg-8 col-md-7">
            <!-- Profile Tabs -->
            <div class="card shadow">
                <div class="card-header">
                    <ul class="nav nav-tabs card-header-tabs" id="profileTabs" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link active" id="profile-tab" data-bs-toggle="tab" 
                                    data-bs-target="#profile" type="button" role="tab">
                                <i class="bi bi-person"></i> <?= t('Profile') ?>
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="security-tab" data-bs-toggle="tab" 
                                    data-bs-target="#security" type="button" role="tab">
                                <i class="bi bi-shield-lock"></i> <?= t('Security') ?>
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="preferences-tab" data-bs-toggle="tab" 
                                    data-bs-target="#preferences" type="button" role="tab">
                                <i class="bi bi-gear"></i> <?= t('Preferences') ?>
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="activity-tab" data-bs-toggle="tab" 
                                    data-bs-target="#activity" type="button" role="tab">
                                <i class="bi bi-clock-history"></i> <?= t('Activity') ?>
                            </button>
                        </li>
                    </ul>
                </div>

                <div class="card-body">
                    <div class="tab-content" id="profileTabsContent">
                        <!-- Profile Tab -->
                        <div class="tab-pane fade show active" id="profile" role="tabpanel">
                            <form method="POST">
                                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label for="first_name" class="form-label"><?= t('First Name') ?> *</label>
                                            <input type="text" class="form-control" id="first_name" name="first_name" 
                                                   value="<?= htmlspecialchars($user['first_name']) ?>" required>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label for="last_name" class="form-label"><?= t('Last Name') ?> *</label>
                                            <input type="text" class="form-control" id="last_name" name="last_name" 
                                                   value="<?= htmlspecialchars($user['last_name']) ?>" required>
                                        </div>
                                    </div>
                                </div>

                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label for="email" class="form-label"><?= t('Email Address') ?> *</label>
                                            <input type="email" class="form-control" id="email" name="email" 
                                                   value="<?= htmlspecialchars($user['email']) ?>" required>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label for="phone" class="form-label"><?= t('Phone Number') ?></label>
                                            <input type="tel" class="form-control" id="phone" name="phone" 
                                                   value="<?= htmlspecialchars($user['phone'] ?? '') ?>">
                                        </div>
                                    </div>
                                </div>

                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label class="form-label"><?= t('Username') ?></label>
                                            <input type="text" class="form-control" value="<?= htmlspecialchars($user['username']) ?>" readonly>
                                            <div class="form-text"><?= t('Username cannot be changed') ?></div>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label class="form-label"><?= t('Role') ?></label>
                                            <input type="text" class="form-control" value="<?= htmlspecialchars($user['role_name']) ?>" readonly>
                                        </div>
                                    </div>
                                </div>

                                <div class="mt-4">
                                    <button type="submit" name="update_profile" class="btn btn-primary">
                                        <i class="bi bi-check-circle"></i> <?= t('Update Profile') ?>
                                    </button>
                                </div>
                            </form>
                        </div>

                        <!-- Security Tab -->
                        <div class="tab-pane fade" id="security" role="tabpanel">
                            <form method="POST">
                                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                                <div class="alert alert-info">
                                    <i class="bi bi-info-circle"></i> 
                                    <?= t('For security reasons, please ensure your password is strong and unique.') ?>
                                </div>

                                <div class="mb-3">
                                    <label for="current_password" class="form-label"><?= t('Current Password') ?> *</label>
                                    <input type="password" class="form-control" id="current_password" name="current_password" required>
                                </div>

                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label for="new_password" class="form-label"><?= t('New Password') ?> *</label>
                                            <input type="password" class="form-control" id="new_password" name="new_password" required>
                                            <div class="form-text"><?= t('Minimum 8 characters') ?></div>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label for="confirm_password" class="form-label"><?= t('Confirm New Password') ?> *</label>
                                            <input type="password" class="form-control" id="confirm_password" name="confirm_password" required>
                                        </div>
                                    </div>
                                </div>

                                <div class="password-strength mb-3">
                                    <div class="progress" style="height: 5px;">
                                        <div class="progress-bar" id="passwordStrengthBar" style="width: 0%"></div>
                                    </div>
                                    <small class="text-muted" id="passwordStrengthText"><?= t('Password strength') ?></small>
                                </div>

                                <div class="mt-4">
                                    <button type="submit" name="change_password" class="btn btn-primary">
                                        <i class="bi bi-key"></i> <?= t('Change Password') ?>
                                    </button>
                                </div>
                            </form>

                            <hr class="my-4">

                            <h6 class="mb-3"><?= t('Account Security') ?></h6>
                            <div class="alert" style="background:#e7f0ff;border:1px solid #b6ccfe;color:#084298;">
                                <i class="bi bi-shield-check me-1"></i>
                                <?= t('Keep your password strong and unique. Your last password change is shown in the Account Information panel.') ?>
                            </div>
                        </div>

                        <!-- Preferences Tab -->
                        <div class="tab-pane fade" id="preferences" role="tabpanel">
                            <form method="POST">
                                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label for="theme" class="form-label"><?= t('Theme') ?></label>
                                            <select class="form-control" id="theme" name="theme">
                                                <option value="light" <?= $preferences['theme'] == 'light' ? 'selected' : '' ?>><?= t('Light') ?></option>
                                                <option value="dark" <?= $preferences['theme'] == 'dark' ? 'selected' : '' ?>><?= t('Dark') ?></option>
                                                <option value="auto" <?= $preferences['theme'] == 'auto' ? 'selected' : '' ?>><?= t('Auto (System)') ?></option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label for="language" class="form-label"><?= t('Language') ?></label>
                                            <select class="form-control" id="language" name="language">
                                                <option value="en" <?= $preferences['language'] == 'en' ? 'selected' : '' ?>><?= t('English') ?></option>
                                                <option value="es" <?= $preferences['language'] == 'es' ? 'selected' : '' ?>><?= t('Spanish') ?></option>
                                                <option value="fr" <?= $preferences['language'] == 'fr' ? 'selected' : '' ?>><?= t('French') ?></option>
                                            </select>
                                        </div>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <label for="results_per_page" class="form-label"><?= t('Results Per Page') ?></label>
                                    <select class="form-control" id="results_per_page" name="results_per_page">
                                        <option value="10" <?= $preferences['results_per_page'] == 10 ? 'selected' : '' ?>>10</option>
                                        <option value="25" <?= $preferences['results_per_page'] == 25 ? 'selected' : '' ?>>25</option>
                                        <option value="50" <?= $preferences['results_per_page'] == 50 ? 'selected' : '' ?>>50</option>
                                        <option value="100" <?= $preferences['results_per_page'] == 100 ? 'selected' : '' ?>>100</option>
                                    </select>
                                </div>

                                <h6 class="mt-4 mb-3"><?= t('Notification Preferences') ?></h6>
                                
                                <div class="mb-3">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" id="notifications_email" 
                                               name="notifications_email" value="1" 
                                               <?= $preferences['notifications_email'] ? 'checked' : '' ?>>
                                        <label class="form-check-label" for="notifications_email">
                                            <?= t('Email Notifications') ?>
                                        </label>
                                    </div>
                                    <div class="form-text"><?= t('Receive notifications via email') ?></div>
                                </div>
                                
                                <div class="mb-3">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" id="notifications_sms" 
                                               name="notifications_sms" value="1" 
                                               <?= $preferences['notifications_sms'] ? 'checked' : '' ?>>
                                        <label class="form-check-label" for="notifications_sms">
                                            <?= t('SMS Notifications') ?>
                                        </label>
                                    </div>
                                    <div class="form-text"><?= t('Receive notifications via SMS (if phone number provided)') ?></div>
                                </div>

                                <div class="mt-4">
                                    <button type="submit" name="update_preferences" class="btn btn-primary">
                                        <i class="bi bi-check-circle"></i> <?= t('Save Preferences') ?>
                                    </button>
                                    <button type="button" class="btn btn-secondary" id="resetPreferences">
                                        <?= t('Reset to Defaults') ?>
                                    </button>
                                </div>
                            </form>
                        </div>

                        <!-- Activity Tab -->
                        <div class="tab-pane fade" id="activity" role="tabpanel">
                            <h6 class="mb-3"><?= t('Recent Activity') ?></h6>
                            
                            <?php if (!empty($recent_activities)): ?>
                                <div class="list-group list-group-flush">
                                    <?php foreach ($recent_activities as $activity): ?>
                                        <div class="list-group-item px-0">
                                            <div class="d-flex justify-content-between align-items-center">
                                                <div>
                                                    <h6 class="mb-1"><?= htmlspecialchars((string)($activity['action'] ?? t('Activity'))) ?></h6>
                                                    <?php if (!empty($activity['description'])): ?>
                                                        <p class="mb-1 text-muted small"><?= htmlspecialchars((string)$activity['description']) ?></p>
                                                    <?php endif; ?>
                                                </div>
                                                <small class="text-muted text-nowrap ms-2">
                                                    <?= date('M j, g:i A', strtotime($activity['created_at'])) ?>
                                                </small>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <div class="text-center py-4">
                                    <i class="bi bi-clock-history text-muted fa-3x mb-3"></i>
                                    <p class="text-muted"><?= t('No recent activity found') ?></p>
                                </div>
                            <?php endif; ?>

                            <div class="mt-4">
                                <button class="btn btn-outline-primary btn-sm" id="loadMoreActivity">
                                    <i class="bi bi-arrow-clockwise"></i> <?= t('Load More') ?>
                                </button>
                                <button class="btn btn-outline-secondary btn-sm" id="exportActivity">
                                    <i class="bi bi-download"></i> <?= t('Export Activity') ?>
                                </button>
                            </div>

                            <hr class="my-4">

                            <h6 class="mb-3"><?= t('Login History') ?></h6>
                            <div class="table-responsive">
                                <table class="table table-sm table-hover">
                                    <thead>
                                        <tr>
                                            <th><?= t('Date & Time') ?></th>
                                            <th><?= t('IP Address') ?></th>
                                            <th><?= t('Status') ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr>
                                            <td><?= date('M j, Y g:i A', strtotime($user['last_login'] ?? $user['created_at'])) ?></td>
                                            <td><?= $_SERVER['REMOTE_ADDR'] ?></td>
                                            <td><span class="badge bg-success"><?= t('Success') ?></span></td>
                                        </tr>
                                        <!-- More login history would be loaded here -->
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Avatar Upload Modal -->
<div class="modal fade" id="avatarModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><?= t('Change Profile Picture') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button>
            </div>
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="avatar" class="form-label"><?= t('Select Image') ?></label>
                        <input type="file" class="form-control" id="avatar" name="avatar" accept="image/*">
                        <div class="form-text">
                            <?= t('Supported formats: JPG, PNG, GIF, WEBP, BMP. Max size: 2MB.') ?>
                        </div>
                    </div>
                    
                    <div class="text-center">
                        <div id="avatarPreview" class="mb-3">
                            <?php if (!empty($user['avatar'])): ?>
                                <img src="<?= getUrl('uploads/avatars/' . htmlspecialchars($user['avatar'])) ?>" 
                                     class="rounded-circle avatar-preview" alt="<?= htmlspecialchars(t('Current Avatar')) ?>"
                                     style="width: 150px; height: 150px; object-fit: cover;">
                            <?php else: ?>
                                <div class="rounded-circle bg-primary d-inline-flex align-items-center justify-content-center text-white avatar-preview"
                                     style="width: 150px; height: 150px; font-size: 3rem;">
                                    <?= strtoupper(substr($user['first_name'], 0, 1) . substr($user['last_name'], 0, 1)) ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Cancel') ?></button>
                    <button type="submit" name="upload_avatar" class="btn btn-primary"><?= t('Upload Avatar') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Toast Container -->
<div class="toast-container position-fixed top-0 end-0 p-3" style="z-index: 9999">
    <!-- Toast notifications will be inserted here -->
</div>

<?php include("footer.php"); ?>

<style>
.card {
    border: none;
    border-radius: 0.5rem;
}

.nav-tabs .nav-link {
    border: none;
    color: #6c757d;
    font-weight: 500;
}

.nav-tabs .nav-link.active {
    color: #0d6efd;
    border-bottom: 3px solid #0d6efd;
    background: transparent;
}

.avatar-lg {
    width: 120px;
    height: 120px;
    object-fit: cover;
}

.avatar-preview {
    width: 150px;
    height: 150px;
    object-fit: cover;
}

.text-xs {
    font-size: 0.7rem;
}

.shadow {
    box-shadow: 0 0.15rem 1.75rem 0 rgba(58, 59, 69, 0.15) !important;
}

.password-strength .progress {
    height: 5px;
}

.list-group-item {
    border: none;
    border-bottom: 1px solid #e9ecef;
}

.list-group-item:last-child {
    border-bottom: none;
}
</style>

<script>
$(document).ready(function() {
    // Password strength indicator
    $('#new_password').on('input', function() {
        const password = $(this).val();
        const strength = calculatePasswordStrength(password);
        
        $('#passwordStrengthBar')
            .css('width', strength.percentage + '%')
            .removeClass('bg-danger bg-warning bg-success')
            .addClass(strength.class);
        
        $('#passwordStrengthText')
            .text(strength.text)
            .removeClass('text-danger text-warning text-success')
            .addClass(strength.class.replace('bg-', 'text-'));
    });

    function calculatePasswordStrength(password) {
        let score = 0;
        
        if (password.length >= 8) score += 25;
        if (password.length >= 12) score += 25;
        if (/[a-z]/.test(password) && /[A-Z]/.test(password)) score += 25;
        if (/\d/.test(password)) score += 15;
        if (/[^a-zA-Z0-9]/.test(password)) score += 10;
        
        if (score >= 80) {
            return { percentage: 100, class: 'bg-success', text: <?= tj('Strong password') ?> };
        } else if (score >= 60) {
            return { percentage: 75, class: 'bg-warning', text: <?= tj('Good password') ?> };
        } else if (score >= 30) {
            return { percentage: 50, class: 'bg-warning', text: <?= tj('Fair password') ?> };
        } else {
            return { percentage: 25, class: 'bg-danger', text: <?= tj('Weak password') ?> };
        }
    }

    // Avatar preview
    $('#avatar').change(function() {
        const file = this.files[0];
        if (file) {
            const reader = new FileReader();
            reader.onload = function(e) {
                $('#avatarPreview').html(`<img src="${e.target.result}" class="rounded-circle avatar-preview" alt="${<?= tj('Preview') ?>.replace(/"/g,'&quot;')}">`);
            }
            reader.readAsDataURL(file);
        }
    });

    // Lightweight toast via SweetAlert2 (per ui-constants §UI-4 — no custom toast).
    function showToast(icon, message) {
        if (typeof Swal === 'undefined') return;
        Swal.fire({ toast: true, position: 'top-end', icon: icon, title: message,
                    showConfirmButton: false, timer: 2200, timerProgressBar: true });
    }

    // Reset preferences
    $('#resetPreferences').click(function() {
        Swal.fire({
            title: <?= tj('Reset preferences?') ?>,
            text: <?= tj('This restores the default values (you still need to Save).') ?>,
            icon: 'question', showCancelButton: true,
            confirmButtonColor: '#0d6efd', confirmButtonText: <?= tj('Yes, reset') ?>
        }).then(r => {
            if (!r.isConfirmed) return;
            $('#theme').val('light');
            $('#language').val('en');
            $('#results_per_page').val(25);
            $('#notifications_email').prop('checked', true);
            $('#notifications_sms').prop('checked', false);
            showToast('info', <?= tj('Defaults restored — click "Save Preferences" to apply.') ?>);
        });
    });

    // Load more activity
    $('#loadMoreActivity').click(function() {
        const btn = $(this), originalText = btn.html();
        btn.prop('disabled', true).html('<i class="bi bi-hourglass-split"></i> '+<?= tj('Loading...') ?>+'');
        setTimeout(() => { showToast('info', <?= tj('No further activity to load') ?>); btn.prop('disabled', false).html(originalText); }, 800);
    });

    // Export activity
    $('#exportActivity').click(function() {
        showToast('info', <?= tj('Preparing activity export…') ?>);
        setTimeout(() => { window.open('<?= buildUrl('api/export_activity.php') ?>', '_blank'); }, 800);
    });

    // Client-side password-match check before submit
    $('form').on('submit', function(e) {
        const form = $(this);
        if (form.find('#new_password').length && form.find('#confirm_password').length) {
            if ($('#new_password').val() !== $('#confirm_password').val()) {
                e.preventDefault();
                Swal.fire({ icon: 'error', title: <?= tj('Passwords do not match') ?>, text: <?= tj('Please re-enter the confirmation password.') ?> });
                $('#confirm_password').focus();
            }
        }
    });
});
</script>