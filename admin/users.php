<?php
// Disable error display for clean JSON responses
error_reporting(0);
ini_set('display_errors', 0);

session_start();

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || ($_SESSION['user_role'] ?? '') !== 'admin') {
    header('Location: ../index.php');
    exit();
}

require_once '../config/connect.php';
require_once '../config/auth.php';

// Fix collation issue by setting the connection collation
$conn->set_charset("utf8mb4");
$conn->query("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
$conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS allowance DECIMAL(10,2) DEFAULT 0.00 AFTER salary");

const DEFAULT_DAILY_RATE = 695.00;

$roles = [
    'admin' => 'Admin',
    'officestaff' => 'Office Staff',
    'cashier' => 'Cashier',
    'it' => 'IT',
    'rider' => 'Rider',
    'driver' => 'Driver',
    'helper' => 'Helper',
    'maintenance' => 'Maintenance',
];

$addEmployeeRoles = array_filter(
    $roles,
    static fn($label, $key) => $key !== 'admin',
    ARRAY_FILTER_USE_BOTH
);

$rolePermissions = [
    'admin' => ['Full access to all modules', 'Manage users and roles', 'View reports', 'Configure settings'],
    'officestaff' => ['Manage inventory', 'View sales reports', 'Manage customers', 'Process transfers'],
    'cashier' => ['Process POS transactions', 'View daily sales', 'Manage customer orders'],
    'it' => ['Manage system settings', 'Technical support', 'System maintenance', 'User access management'],
    'rider' => ['View delivery assignments', 'Update delivery status', 'Manage delivery routes'],
    'driver' => ['View delivery assignments', 'Update delivery status', 'Manage vehicle logs'],
    'helper' => ['Assist with inventory', 'Support warehouse operations', 'Load/unload deliveries'],
    'maintenance' => ['Manage equipment maintenance', 'Track repair requests', 'Schedule maintenance tasks'],
];

function h($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function respondJson($success, $message, $extra = []) {
    header('Content-Type: application/json');
    echo json_encode(array_merge([
        'success' => $success,
        'message' => $message,
    ], $extra));
    exit();
}

function formatRoleLabel($role) {
    return ucwords(str_replace('_', ' ', (string) $role));
}

function formatDateTimeValue($value) {
    if (empty($value) || $value === '0000-00-00 00:00:00') {
        return 'Not available';
    }

    $timestamp = strtotime($value);
    return $timestamp ? date('M d, Y g:i A', $timestamp) : 'Not available';
}

function userInitials($firstName, $lastName) {
    $initials = '';

    if ($firstName !== '') {
        $initials .= strtoupper(substr($firstName, 0, 1));
    }

    if ($lastName !== '') {
        $initials .= strtoupper(substr($lastName, 0, 1));
    }

    return $initials !== '' ? $initials : 'U';
}

function roleRequiresCredentials($role) {
    return in_array((string) $role, ['cashier', 'officestaff'], true);
}

function normalizeQrNamePart($value) {
    $normalized = preg_replace('/[^A-Za-z0-9]+/', '-', trim((string) $value));
    $normalized = trim((string) $normalized, '-');
    return strtoupper($normalized);
}

function generateUserQrCode($firstName, $lastName) {
    $namePart = trim(normalizeQrNamePart($firstName) . '-' . normalizeQrNamePart($lastName), '-');

    if ($namePart === '') {
        $namePart = 'EMPLOYEE';
    }

    return 'EMP-' . $namePart . '-' . strtoupper(bin2hex(random_bytes(3)));
}

function generateInternalEmail($conn, $firstName, $lastName, $role, $excludeUserId = null) {
    $baseLocalPart = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '.', $firstName . '.' . $lastName . '.' . $role), '.'));
    if ($baseLocalPart === '') {
        $baseLocalPart = 'employee';
    }

    $suffix = 1;

    while (true) {
        $candidate = $baseLocalPart . ($suffix > 1 ? '.' . $suffix : '') . '@tinmig.local';
        $sql = "SELECT id FROM users WHERE email = ?";

        if ($excludeUserId !== null) {
            $sql .= " AND id <> ?";
        }

        $stmt = $conn->prepare($sql);
        if ($excludeUserId !== null) {
            $stmt->bind_param('si', $candidate, $excludeUserId);
        } else {
            $stmt->bind_param('s', $candidate);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        $exists = $result->num_rows > 0;
        $stmt->close();

        if (!$exists) {
            return $candidate;
        }

        $suffix++;
    }
}

function isSystemUserRole($role) {
    return in_array((string) $role, ['cashier', 'officestaff', 'admin'], true);
}

function displayUserEmail($email, $role) {
    if (!isSystemUserRole($role) && str_ends_with(strtolower((string) $email), '@tinmig.local')) {
        return 'No login account';
    }

    return (string) $email;
}

function activeAdminCount($conn, $excludeUserId = null) {
    $sql = "SELECT COUNT(*) AS total FROM users WHERE role = 'admin' AND is_active = 1";

    if ($excludeUserId !== null) {
        $sql .= " AND id <> ?";
    }

    $stmt = $conn->prepare($sql);

    if ($excludeUserId !== null) {
        $stmt->bind_param('i', $excludeUserId);
    }

    $stmt->execute();
    $result = $stmt->get_result();
    $count = (int) (($result->fetch_assoc()['total'] ?? 0));
    $stmt->close();

    return $count;
}

function normalizeDailyRate($value) {
    $dailyRate = (float) $value;
    return $dailyRate > 0 ? $dailyRate : DEFAULT_DAILY_RATE;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === '') {
        respondJson(false, 'No action specified.');
    }

    if ($action === 'add_user') {
        $firstName = trim($_POST['first_name'] ?? '');
        $lastName = trim($_POST['last_name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $dailyRate = normalizeDailyRate($_POST['daily_rate'] ?? $_POST['salary'] ?? DEFAULT_DAILY_RATE);
        $allowance = (float) ($_POST['allowance'] ?? 0);
        $password = (string) ($_POST['password'] ?? '');
        $role = trim($_POST['role'] ?? '');
        $requiresCredentials = roleRequiresCredentials($role);

        if ($firstName === '' || $lastName === '' || $role === '') {
            respondJson(false, 'Please fill in all required fields.');
        }

        if (!isset($addEmployeeRoles[$role])) {
            respondJson(false, 'Invalid role selected.');
        }

        if ($requiresCredentials) {
            if ($email === '' || $password === '') {
                respondJson(false, 'Email and password are required for cashier and office staff.');
            }

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                respondJson(false, 'Please enter a valid email address.');
            }

            if (strlen($password) < 6) {
                respondJson(false, 'Password must be at least 6 characters long.');
            }
        } else {
            $email = generateInternalEmail($conn, $firstName, $lastName, $role);
            $password = bin2hex(random_bytes(8));
        }

        $checkStmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
        $checkStmt->bind_param('s', $email);
        $checkStmt->execute();
        $existingResult = $checkStmt->get_result();

        if ($existingResult->num_rows > 0) {
            $checkStmt->close();
            respondJson(false, 'A user with that email already exists.');
        }
        $checkStmt->close();

        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
        $qrCode = generateUserQrCode($firstName, $lastName);
        $stmt = $conn->prepare("INSERT INTO users (email, password, role, first_name, last_name, phone, salary, allowance, qr_code, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)");
        $stmt->bind_param('ssssssdds', $email, $hashedPassword, $role, $firstName, $lastName, $phone, $dailyRate, $allowance, $qrCode);

        if ($stmt->execute()) {
            $newUserId = $conn->insert_id;
            $stmt->close();
            respondJson(true, 'User added successfully.', ['user_id' => $newUserId, 'qr_code' => $qrCode]);
        }

        $error = $stmt->error;
        $stmt->close();
        respondJson(false, 'Unable to add user: ' . $error);
    }

    if ($action === 'edit_user') {
        $userId = (int) ($_POST['user_id'] ?? 0);
        $firstName = trim($_POST['first_name'] ?? '');
        $lastName = trim($_POST['last_name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $dailyRate = normalizeDailyRate($_POST['daily_rate'] ?? $_POST['salary'] ?? DEFAULT_DAILY_RATE);
        $allowance = (float) ($_POST['allowance'] ?? 0);
        $isActive = isset($_POST['is_active']) && (string) $_POST['is_active'] === '0' ? 0 : 1;
        $role = trim($_POST['role'] ?? '');
        $password = trim($_POST['password'] ?? '');
        $allowedRoles = array_keys($roles);
        if (!in_array($role, $allowedRoles, true)) {
            respondJson(false, 'Invalid role selected.');
        }

        if ($userId <= 0 || $firstName === '' || $lastName === '') {
            respondJson(false, 'Please fill in all required fields.');
        }

        // Only require email for roles that need credentials
        $needsCredentials = in_array($role, ['cashier', 'officestaff'], true);
        if ($needsCredentials && $email === '') {
            respondJson(false, 'Email is required for cashier and office staff roles.');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            respondJson(false, 'Please enter a valid email address.');
        }

        $currentStmt = $conn->prepare("SELECT id, role, is_active FROM users WHERE id = ?");
        $currentStmt->bind_param('i', $userId);
        $currentStmt->execute();
        $currentResult = $currentStmt->get_result();
        $currentUser = $currentResult->fetch_assoc();
        $currentStmt->close();

        if (!$currentUser) {
            respondJson(false, 'User not found.');
        }

        if ($currentUser['role'] === 'admin' && (int) $currentUser['is_active'] === 1 && $isActive === 0 && activeAdminCount($conn, $userId) === 0) {
            respondJson(false, 'You cannot deactivate the last active admin.');
        }

        // Check email uniqueness only if email is provided
        if ($email !== '') {
            $checkStmt = $conn->prepare("SELECT id FROM users WHERE email = ? AND id <> ?");
            $checkStmt->bind_param('si', $email, $userId);
            $checkStmt->execute();
            $existingResult = $checkStmt->get_result();

            if ($existingResult->num_rows > 0) {
                $checkStmt->close();
                respondJson(false, 'Another user already uses that email.');
            }
            $checkStmt->close();
        }

        $updatedQrCode = generateUserQrCode($firstName, $lastName);
        
        // Update user data (without password)
        $stmt = $conn->prepare("UPDATE users SET first_name = ?, last_name = ?, email = ?, phone = ?, salary = ?, allowance = ?, is_active = ?, role = ?, qr_code = ? WHERE id = ?");
        $stmt->bind_param('ssssddsssi', $firstName, $lastName, $email, $phone, $dailyRate, $allowance, $isActive, $role, $updatedQrCode, $userId);

        if (!$stmt->execute()) {
            $error = $stmt->error;
            $stmt->close();
            respondJson(false, 'Unable to update user: ' . $error);
        }
        $stmt->close();
        
        // Update password if provided
        if ($password !== '') {
            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
            $passStmt = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
            $passStmt->bind_param('si', $hashedPassword, $userId);
            $passStmt->execute();
            $passStmt->close();
        }
        
        respondJson(true, 'User updated successfully.');
    }

    if ($action === 'assign_role') {
        $userId = (int) ($_POST['user_id'] ?? 0);
        $role = trim($_POST['role'] ?? '');

        if ($userId <= 0 || !isset($roles[$role])) {
            respondJson(false, 'Please select a valid user and role.');
        }

        $currentStmt = $conn->prepare("SELECT role FROM users WHERE id = ?");
        $currentStmt->bind_param('i', $userId);
        $currentStmt->execute();
        $currentResult = $currentStmt->get_result();
        $currentUser = $currentResult->fetch_assoc();
        $currentStmt->close();

        if (!$currentUser) {
            respondJson(false, 'User not found.');
        }

        if ($currentUser['role'] === 'admin' && $role !== 'admin' && activeAdminCount($conn, $userId) === 0) {
            respondJson(false, 'You cannot remove the last active admin role.');
        }

        $stmt = $conn->prepare("UPDATE users SET role = ? WHERE id = ?");
        $stmt->bind_param('si', $role, $userId);

        if ($stmt->execute()) {
            $stmt->close();
            respondJson(true, 'Role updated successfully.');
        }

        $error = $stmt->error;
        $stmt->close();
        respondJson(false, 'Unable to update role: ' . $error);
    }

    if ($action === 'delete_user') {
        $userId = (int) ($_POST['user_id'] ?? 0);

        if ($userId <= 0) {
            respondJson(false, 'Invalid user selected.');
        }

        if ((int) ($_SESSION['user_id'] ?? 0) === $userId) {
            respondJson(false, 'You cannot delete your own account.');
        }

        $currentStmt = $conn->prepare("SELECT role, is_active FROM users WHERE id = ?");
        $currentStmt->bind_param('i', $userId);
        $currentStmt->execute();
        $currentResult = $currentStmt->get_result();
        $currentUser = $currentResult->fetch_assoc();
        $currentStmt->close();

        if (!$currentUser) {
            respondJson(false, 'User not found.');
        }

        if ($currentUser['role'] === 'admin' && (int) $currentUser['is_active'] === 1 && activeAdminCount($conn, $userId) === 0) {
            respondJson(false, 'You cannot delete the last active admin.');
        }

        $stmt = $conn->prepare("DELETE FROM users WHERE id = ?");
        $stmt->bind_param('i', $userId);

        if ($stmt->execute()) {
            $stmt->close();
            respondJson(true, 'User deleted successfully.');
        }

        $error = $stmt->error;
        $stmt->close();
        respondJson(false, 'Unable to delete user: ' . $error);
    }

    respondJson(false, 'Invalid action.');
}

$errors = [];
$users = [];
$activityLogs = [];

// Fixed SQL query with explicit COLLATE to resolve collation mismatch
$usersSql = "
    SELECT
        u.id,
        u.email,
        u.role,
        u.first_name,
        u.last_name,
        u.phone,
        u.salary,
        u.allowance,
        u.qr_code,
        u.created_at,
        u.updated_at,
        u.is_active
    FROM users u
    WHERE u.role != 'admin'
    ORDER BY u.created_at DESC, u.id DESC
";

$usersResult = $conn->query($usersSql);

if ($usersResult) {
    while ($row = $usersResult->fetch_assoc()) {
        $fullName = trim($row['first_name'] . ' ' . $row['last_name']);

        $users[] = [
            'id' => (int) $row['id'],
            'user_code' => 'USR-' . str_pad((string) $row['id'], 3, '0', STR_PAD_LEFT),
            'first_name' => $row['first_name'],
            'last_name' => $row['last_name'],
            'name' => $fullName,
            'email' => $row['email'],
            'display_email' => displayUserEmail($row['email'], $row['role']),
            'phone' => $row['phone'] ?: '',
            'salary' => (float) ($row['salary'] ?? 0),
            'allowance' => (float) ($row['allowance'] ?? 0),
            'qr_code' => $row['qr_code'] ?? '',
            'role' => $row['role'],
            'role_label' => $roles[$row['role']] ?? formatRoleLabel($row['role']),
            'status' => ((int) $row['is_active'] === 1 ? 'Active' : 'Inactive'),
            'is_active' => (int) $row['is_active'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
            'last_login' => 'Not tracked',
            'initials' => userInitials($row['first_name'], $row['last_name']),
        ];

        $activityLogs[] = [
            'id' => 'LOG-' . str_pad((string) $row['id'], 3, '0', STR_PAD_LEFT),
            'user' => $fullName !== '' ? $fullName : $row['email'],
            'action' => ($row['updated_at'] !== $row['created_at']) ? 'Updated user' : 'Created user',
            'details' => ($row['updated_at'] !== $row['created_at'])
                ? ('Updated account details for ' . $fullName)
                : ('Created account for ' . $fullName . ' (' . ($roles[$row['role']] ?? formatRoleLabel($row['role'])) . ')'),
            'timestamp' => $row['updated_at'],
            'ip_address' => 'System',
        ];
    }
} else {
    $errors[] = 'Unable to load users: ' . $conn->error;
}

usort($activityLogs, static function ($a, $b) {
    return strtotime($b['timestamp']) <=> strtotime($a['timestamp']);
});
$activityLogs = array_slice($activityLogs, 0, 8);

$totalUsers = count($users);
$activeUsers = count(array_filter($users, static fn($user) => $user['is_active'] === 1));
$inactiveUsers = $totalUsers - $activeUsers;
$adminUsers = count(array_filter($users, static fn($user) => $user['role'] === 'admin'));
$currentUserName = trim(($_SESSION['user_first_name'] ?? '') . ' ' . ($_SESSION['user_last_name'] ?? ''));
$currentUserName = $currentUserName !== '' ? $currentUserName : ($_SESSION['user_name'] ?? 'Admin');
$usersJson = json_encode($users, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tin&mig - User Management</title>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>🔥</text></svg>">
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <script>
        window.tailwind = window.tailwind || {};
        window.tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        poppins: ['Poppins', 'sans-serif'],
                    },
                    colors: {
                        primary: '#1877f2',
                        primaryHover: '#166fe5',
                    }
                }
            }
        }
    </script>
    <style>
        * {
            font-family: 'Poppins', sans-serif;
        }
        .sidebar-link:hover {
            background-color: rgba(24, 119, 242, 0.1);
        }
        .sidebar-link.active {
            background-color: #1877f2;
            color: white;
        }
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .fade-in {
            animation: fadeIn 0.5s ease-out forwards;
        }
        .qr-code-preview img,
        .qr-code-preview canvas {
            margin: 0 auto;
        }
        @media (max-width: 640px) {
            .swal2-popup.user-qr-popup {
                width: calc(100vw - 2rem) !important;
                max-width: calc(100vw - 2rem) !important;
                padding-left: 1rem;
                padding-right: 1rem;
            }
            .user-qr-image {
                width: min(100%, 340px);
                height: auto;
            }
            .user-qr-code-text {
                overflow-wrap: anywhere;
            }
        }
    </style>
</head>
<body class="bg-gray-50">
    <div id="sidebarOverlay" class="fixed inset-0 bg-black/50 z-40 hidden lg:hidden"></div>

    <div class="flex h-screen overflow-hidden">
        <?php include '../includes/sidebar.php'; ?>

        <div class="flex-1 flex flex-col overflow-hidden">
            <header class="bg-white shadow-sm px-4 lg:px-6 py-3 lg:py-4 flex items-center justify-between gap-4">
                <div class="flex items-center flex-1 min-w-0">
                    <button id="sidebarToggle" class="lg:hidden p-2 rounded-lg hover:bg-gray-100 mr-3 flex-shrink-0">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path>
                        </svg>
                    </button>
                    <h1 class="text-xl font-bold text-gray-800">Users</h1>
                </div>
                <div class="flex items-center space-x-2 lg:space-x-4 flex-shrink-0">
                    <div class="relative">
                        <button onclick="toggleUserMenu()" class="flex items-center space-x-2 lg:space-x-3 p-2 rounded-lg hover:bg-gray-100 transition-colors">
                            <div class="w-9 h-9 lg:w-10 lg:h-10 bg-primary rounded-full flex items-center justify-center text-white font-semibold text-sm lg:text-base flex-shrink-0">
                                <?php echo h(strtoupper(substr($currentUserName, 0, 1))); ?>
                            </div>
                            <span class="text-sm font-medium text-gray-700 hidden lg:block"><?php echo h($currentUserName); ?></span>
                            <svg class="w-4 h-4 text-gray-500 hidden lg:block" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                            </svg>
                        </button>
                        <div id="userMenu" class="hidden absolute right-0 mt-2 w-48 bg-white rounded-xl shadow-lg border border-gray-100 py-2 z-50">
                            <a href="../features/logout.php" class="flex items-center px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 transition-colors">
                                <svg class="w-4 h-4 mr-3 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"></path>
                                </svg>
                                Logout
                            </a>
                        </div>
                    </div>
                </div>
            </header>

            <main class="flex-1 overflow-y-auto p-6 bg-gray-50">
                <?php if (!empty($errors)): ?>
                    <div class="mb-6 rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
                        <?php foreach ($errors as $error): ?>
                            <p><?php echo h($error); ?></p>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <div class="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                    <div>
                        <h2 class="text-2xl font-bold text-gray-800">Employee Management</h2>
                        <p class="text-gray-500 text-sm">Manage system users and permissions</p>
                    </div>
                    <div class="flex items-center gap-3">
                        <button onclick="openAddUserModal()" class="flex items-center px-4 py-2 bg-primary text-white rounded-xl text-sm font-medium hover:bg-primaryHover transition-colors">
                            <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path>
                            </svg>
                            Add Employee
                        </button>
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
                    <div class="bg-white rounded-2xl p-5 shadow-sm fade-in">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Total Users</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $totalUsers; ?></p>
                                <p class="text-xs text-gray-500 mt-1">Live records</p>
                            </div>
                            <div class="w-12 h-12 bg-blue-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="bg-white rounded-2xl p-5 shadow-sm fade-in">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Active Users</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $activeUsers; ?></p>
                                <p class="text-xs text-green-500 mt-1">Account enabled</p>
                            </div>
                            <div class="w-12 h-12 bg-green-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="bg-white rounded-2xl p-5 shadow-sm fade-in">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Inactive Users</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $inactiveUsers; ?></p>
                                <p class="text-xs text-yellow-500 mt-1">Disabled accounts</p>
                            </div>
                            <div class="w-12 h-12 bg-yellow-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-yellow-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 9v6m4-6v6m7-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="bg-white rounded-2xl p-5 shadow-sm fade-in">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Admins</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $adminUsers; ?></p>
                                <p class="text-xs text-purple-500 mt-1">Admin accounts</p>
                            </div>
                            <div class="w-12 h-12 bg-purple-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-purple-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="bg-white rounded-2xl shadow-sm mb-6 fade-in">
                    <div class="p-6 border-b border-gray-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                        <h3 class="text-lg font-semibold text-gray-800">System Employee</h3>
                        <div class="flex items-center gap-3">
                            <div class="relative">
                                <input type="text" id="userSearch" placeholder="Search users..." class="pl-10 pr-4 py-2 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 w-64">
                                <svg class="w-5 h-5 text-gray-400 absolute left-3 top-1/2 transform -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                                </svg>
                            </div>
                            <select id="roleFilter" class="px-4 py-2 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                <option value="all">All Roles</option>
                            <?php foreach ($roles as $key => $role): ?>
                                <?php if ($key !== 'admin'): ?>
                                    <option value="<?php echo h($key); ?>"><?php echo h($role); ?></option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Name</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Email</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Role</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">QR Code</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                </tr>
                            </thead>
                            <tbody id="usersTableBody" class="divide-y divide-gray-100">
                                <?php if (!empty($users)): ?>
                                    <?php foreach ($users as $user): ?>
                                    <tr
                                        class="hover:bg-gray-50 transition-colors user-row"
                                        data-role="<?php echo h($user['role']); ?>"
                                        data-search="<?php echo h(strtolower($user['user_code'] . ' ' . $user['name'] . ' ' . $user['display_email'] . ' ' . $user['role_label'])); ?>"
                                    >
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <div class="flex items-center">
                                                <div class="w-10 h-10 bg-primary rounded-full flex items-center justify-center text-white font-semibold mr-3">
                                                    <?php echo h($user['initials']); ?>
                                                </div>
                                                <div>
                                                    <p class="text-sm font-medium text-gray-800"><?php echo h($user['name']); ?></p>
                                                    <p class="text-xs text-gray-500"><?php echo h($user['phone'] !== '' ? $user['phone'] : 'No phone'); ?></p>
                                                </div>
                                            </div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo h($user['display_email']); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo h($user['role_label']); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <span class="px-3 py-1 text-xs font-medium rounded-full <?php echo $user['is_active'] === 1 ? 'bg-green-100 text-green-700' : 'bg-yellow-100 text-yellow-700'; ?>">
                                                <?php echo h($user['status']); ?>
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <button onclick="openUserQRCode(<?php echo (int) $user['id']; ?>)" class="p-2 text-gray-600 hover:bg-gray-100 rounded-lg transition-colors" title="View QR Code">
                                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v1m6 11h2m-6 0h-2v4m0-11v3m0 0h.01M12 12h4.01M16 20h4M4 12h4m12 0h.01M5 8h2a1 1 0 001-1V5a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1zm12 0h2a1 1 0 001-1V5a1 1 0 00-1-1h-2a1 1 0 00-1 1v2a1 1 0 001 1zM5 20h2a1 1 0 001-1v-2a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1z"></path>
                                                </svg>
                                            </button>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <div class="flex items-center space-x-2">
                                                <button onclick="editUser(<?php echo (int) $user['id']; ?>)" class="p-2 text-blue-600 hover:bg-blue-50 rounded-lg transition-colors" title="Edit User">
                                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path>
                                                    </svg>
                                                </button>
                                                <button onclick="deleteUser(<?php echo (int) $user['id']; ?>)" class="p-2 text-red-600 hover:bg-red-50 rounded-lg transition-colors" title="Delete User">
                                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path>
                                                    </svg>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr id="emptyUsersState">
                                        <td colspan="6" class="px-6 py-10 text-center text-sm text-gray-500">No users found.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <!-- Pagination Controls -->
                    <div id="paginationContainer" class="px-6 py-4 border-t border-gray-100 flex flex-col sm:flex-row items-center justify-between gap-4">
                        <div class="flex items-center gap-2 text-sm text-gray-600">
                            <span>Show</span>
                            <select id="itemsPerPage" class="px-2 py-1 bg-gray-50 border border-gray-200 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                <option value="10">10</option>
                                <option value="25">25</option>
                                <option value="50">50</option>
                                <option value="100">100</option>
                            </select>
                            <span>entries per page</span>
                        </div>
                        <div class="flex items-center gap-2">
                            <span id="paginationInfo" class="text-sm text-gray-600">Showing 1-10 of 0 entries</span>
                            <div class="flex items-center gap-1">
                                <button id="firstPageBtn" class="px-3 py-1.5 text-sm font-medium text-gray-600 bg-gray-50 border border-gray-200 rounded-lg hover:bg-gray-100 disabled:opacity-50 disabled:cursor-not-allowed" title="First Page">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 19l-7-7 7-7m8 14l-7-7 7-7"></path>
                                    </svg>
                                </button>
                                <button id="prevPageBtn" class="px-3 py-1.5 text-sm font-medium text-gray-600 bg-gray-50 border border-gray-200 rounded-lg hover:bg-gray-100 disabled:opacity-50 disabled:cursor-not-allowed" title="Previous Page">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path>
                                    </svg>
                                </button>
                                <div id="pageNumbers" class="flex items-center gap-1"></div>
                                <button id="nextPageBtn" class="px-3 py-1.5 text-sm font-medium text-gray-600 bg-gray-50 border border-gray-200 rounded-lg hover:bg-gray-100 disabled:opacity-50 disabled:cursor-not-allowed" title="Next Page">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path>
                                    </svg>
                                </button>
                                <button id="lastPageBtn" class="px-3 py-1.5 text-sm font-medium text-gray-600 bg-gray-50 border border-gray-200 rounded-lg hover:bg-gray-100 disabled:opacity-50 disabled:cursor-not-allowed" title="Last Page">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 5l7 7-7 7M5 5l7 7-7 7"></path>
                                    </svg>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <script>
        const users = <?php echo $usersJson ?: '[]'; ?>;
        const userMap = Object.fromEntries(users.map((user) => [String(user.id), user]));
        const roles = <?php echo json_encode($roles, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
        const addEmployeeRoles = <?php echo json_encode($addEmployeeRoles, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;

        function toggleUserMenu() {
            document.getElementById('userMenu').classList.toggle('hidden');
        }

        document.addEventListener('click', (e) => {
            const userMenu = document.getElementById('userMenu');
            const userButton = e.target.closest('button[onclick="toggleUserMenu()"]');
            if (!userButton && userMenu && !userMenu.contains(e.target)) {
                userMenu.classList.add('hidden');
            }
        });

        const sidebarToggle = document.getElementById('sidebarToggle');
        const sidebar = document.getElementById('sidebar');
        const sidebarOverlay = document.getElementById('sidebarOverlay');

        if (sidebarToggle && sidebar && sidebarOverlay) {
            sidebarToggle.addEventListener('click', () => {
                sidebar.classList.toggle('-translate-x-full');
                sidebarOverlay.classList.toggle('hidden');
            });

            sidebarOverlay.addEventListener('click', () => {
                sidebar.classList.add('-translate-x-full');
                sidebarOverlay.classList.add('hidden');
            });

            document.addEventListener('click', (e) => {
                if (window.innerWidth < 1024 && !sidebar.contains(e.target) && !sidebarToggle.contains(e.target)) {
                    sidebar.classList.add('-translate-x-full');
                    sidebarOverlay.classList.add('hidden');
                }
            });
        }

        function escapeHtml(value) {
            const div = document.createElement('div');
            div.textContent = value ?? '';
            return div.innerHTML;
        }

        function reloadPage() {
            window.location.reload();
        }

        function renderQrToDataUrl(qrData, size = 300) {
            return new Promise((resolve, reject) => {
                if (!qrData || typeof QRCode === 'undefined') {
                    reject(new Error('QR code library is not available.'));
                    return;
                }

                const tempDiv = document.createElement('div');
                tempDiv.className = 'qr-code-preview';
                tempDiv.style.position = 'fixed';
                tempDiv.style.left = '-10000px';
                tempDiv.style.top = '0';
                tempDiv.style.width = `${size}px`;
                tempDiv.style.height = `${size}px`;
                tempDiv.style.pointerEvents = 'none';
                document.body.appendChild(tempDiv);

                const cleanup = () => {
                    if (tempDiv.parentNode) {
                        tempDiv.parentNode.removeChild(tempDiv);
                    }
                };

                const finishFromElement = () => {
                    const canvas = tempDiv.querySelector('canvas');
                    if (canvas) {
                        try {
                            const dataUrl = canvas.toDataURL('image/png');
                            cleanup();
                            resolve(dataUrl);
                            return true;
                        } catch (error) {
                            cleanup();
                            reject(error);
                            return true;
                        }
                    }

                    const img = tempDiv.querySelector('img');
                    if (img && img.src) {
                        if (img.complete) {
                            cleanup();
                            resolve(img.src);
                            return true;
                        }

                        img.onload = () => {
                            cleanup();
                            resolve(img.src);
                        };
                        img.onerror = () => {
                            cleanup();
                            reject(new Error('Generated QR image could not be loaded.'));
                        };
                        return true;
                    }

                    return false;
                };

                try {
                    new QRCode(tempDiv, {
                        text: qrData,
                        width: size,
                        height: size,
                        colorDark: "#000000",
                        colorLight: "#ffffff",
                        correctLevel: QRCode.CorrectLevel.H
                    });
                } catch (error) {
                    cleanup();
                    reject(error);
                    return;
                }

                let attempts = 0;
                const waitForQr = () => {
                    if (finishFromElement()) {
                        return;
                    }

                    attempts += 1;
                    if (attempts > 30) {
                        cleanup();
                        reject(new Error('Timed out while generating QR code.'));
                        return;
                    }

                    window.requestAnimationFrame(waitForQr);
                };

                waitForQr();
            });
        }

        function openUserQRCode(userId) {
            const user = userMap[String(userId)];
            if (!user) {
                showError('User not found.');
                return;
            }

            showQRCode(user.id, user.email, user.name, user.qr_code || '');
        }

        async function showQRCode(userId, userEmail, userName, qrCode = null) {
            const qrData = qrCode || buildQrPayload(...String(userName || '').split(/\s+/).filter(Boolean));

            try {
                const qrImageUrl = await renderQrToDataUrl(qrData, 300);
                const qrImage = new Image();
                qrImage.src = qrImageUrl;

                await new Promise((resolve, reject) => {
                    if (qrImage.complete) {
                        resolve();
                        return;
                    }
                    qrImage.onload = resolve;
                    qrImage.onerror = reject;
                });

                const canvas = document.createElement('canvas');
                const ctx = canvas.getContext('2d');
                const qrSize = 300;
                const padding = 20;
                const textHeight = 60;
                canvas.width = qrSize + (padding * 2);
                canvas.height = qrSize + textHeight + (padding * 2);

                ctx.fillStyle = '#ffffff';
                ctx.fillRect(0, 0, canvas.width, canvas.height);
                ctx.drawImage(qrImage, padding, padding, qrSize, qrSize);
                ctx.fillStyle = '#000000';
                ctx.font = 'bold 24px Arial';
                ctx.textAlign = 'center';
                ctx.textBaseline = 'middle';
                ctx.fillText(String(userName || 'User'), canvas.width / 2, qrSize + padding + (textHeight / 2));

                const compositeImageUrl = canvas.toDataURL('image/png');

                Swal.fire({
                    title: `${escapeHtml(userName)} - QR Code`,
                    html: `
                        <div class="text-center">
                            <img id="qrCodeImage" src="${compositeImageUrl}" alt="QR Code" class="user-qr-image mx-auto mb-4 border-2 border-gray-200 rounded-lg p-2">
                            <h3 class="text-lg font-semibold text-gray-800 mb-2">${escapeHtml(userName)}</h3>
                            <p class="user-qr-code-text text-sm text-gray-600 mb-2">QR Code: ${escapeHtml(qrData)}</p>
                            <p class="text-sm text-gray-600 mb-2">User ID: ${escapeHtml(userId)}</p>
                            <p class="user-qr-code-text text-sm text-gray-600">Email: ${escapeHtml(userEmail)}</p>
                        </div>
                    `,
                    width: '450px',
                    confirmButtonText: 'Download',
                    cancelButtonText: 'Close',
                    showCancelButton: true,
                    confirmButtonColor: '#1877f2',
                    cancelButtonColor: '#6b7280',
                    customClass: {
                        popup: 'user-qr-popup rounded-2xl',
                        confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                        cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                    },
                    preConfirm: () => {
                        const qrImg = document.getElementById('qrCodeImage');
                        if (qrImg) {
                            const safeName = String(userName || 'User').replace(/[^\w.-]+/g, '_');
                            const link = document.createElement('a');
                            link.download = `QR_${safeName}.png`;
                            link.href = qrImg.src;
                            link.click();
                        }
                        return false;
                    }
                });
            } catch (error) {
                console.error(error);
                Swal.fire({
                    icon: 'error',
                    title: 'Error',
                    text: 'Failed to generate QR code',
                    confirmButtonColor: '#1877f2'
                });
            }
        }

        async function submitAction(formData) {
            const response = await fetch(window.location.href, {
                method: 'POST',
                body: formData,
            });

            const text = await response.text();
            let data;

            try {
                data = JSON.parse(text);
            } catch (error) {
                console.error('Server response:', text);
                throw new Error('Server returned an invalid response. Check console for details.');
            }

            if (!data.success) {
                throw new Error(data.message || 'Request failed.');
            }

            return data;
        }

        function showSuccess(message) {
            Swal.fire({
                icon: 'success',
                title: 'Success',
                text: message,
                confirmButtonColor: '#1877f2',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                }
            }).then(reloadPage);
        }

        function showError(message) {
            Swal.fire({
                icon: 'error',
                title: 'Unable to continue',
                text: message,
                confirmButtonColor: '#ef4444',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                }
            });
        }

        function buildRoleOptions(selectedRole = '', sourceRoles = roles) {
            return Object.entries(sourceRoles).map(([value, label]) =>
                `<option value="${escapeHtml(value)}" ${value === selectedRole ? 'selected' : ''}>${escapeHtml(label)}</option>`
            ).join('');
        }

        function roleRequiresCredentials(role) {
            return role === 'cashier' || role === 'officestaff';
        }

        function buildQrPayload(firstName, lastName) {
            const fullName = `${firstName || ''} ${lastName || ''}`.trim();
            return fullName ? `EMPLOYEE:${fullName.toUpperCase()}` : '';
        }

        function openAddUserModal() {
            Swal.fire({
                title: 'Add User',
                width: '800px',
                html: `
                    <div class="text-left">
                        <div class="grid grid-cols-3 gap-4">
                            <div class="col-span-2">
                                <div class="grid grid-cols-2 gap-4">
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-2">First Name</label>
                                        <input type="text" id="userFirstName" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                    </div>
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-2">Last Name</label>
                                        <input type="text" id="userLastName" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                    </div>
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-2">Phone</label>
                                        <input type="text" id="userPhone" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                    </div>
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-2">Daily Rate</label>
                                        <input type="number" id="userDailyRate" step="0.01" value="<?php echo number_format(DEFAULT_DAILY_RATE, 2, '.', ''); ?>" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                    </div>
                                     <div>
                                         <label class="block text-sm font-medium text-gray-700 mb-2">Role</label>
                                         <select id="userRole" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                             <option value="">Select role</option>
                                             ${buildRoleOptions('', addEmployeeRoles)}
                                         </select>
                                     </div>
                                     <div id="userCredentialsSection" class="col-span-2 hidden">
                                        <div class="grid grid-cols-2 gap-4">
                                            <div>
                                                <label class="block text-sm font-medium text-gray-700 mb-2">Email</label>
                                                <input type="email" id="userEmail" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                            </div>
                                            <div>
                                                <label class="block text-sm font-medium text-gray-700 mb-2">Password</label>
                                                <input type="password" id="userPassword" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                            </div>
                                        </div>
                                        <p class="mt-2 text-xs text-gray-500">Email and password are only needed for cashier and office staff accounts.</p>
                                    </div>
                                </div>
                            </div>
                            <div class="flex flex-col items-center justify-center bg-gray-50 rounded-xl p-4 border border-gray-200">
                                <p class="text-sm font-medium text-gray-700 mb-3">QR Code Preview</p>
                                <div id="liveQRCode" class="mb-3"></div>
                                <p class="text-xs text-gray-500 text-center">Updates as you type</p>
                            </div>
                        </div>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Add User',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#1877f2',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                },
                didOpen: () => {
                    const qrContainer = document.getElementById('liveQRCode');
                    const firstNameInput = document.getElementById('userFirstName');
                    const lastNameInput = document.getElementById('userLastName');
                    const roleSelect = document.getElementById('userRole');
                    const credentialsSection = document.getElementById('userCredentialsSection');
                    const emailInput = document.getElementById('userEmail');
                    const passwordInput = document.getElementById('userPassword');
                    
                    if (!qrContainer || !firstNameInput || !lastNameInput || !roleSelect || !credentialsSection || !emailInput || !passwordInput) {
                        return;
                    }
                    
                    qrContainer.innerHTML = '<p class="text-xs text-gray-400">Enter details to see QR</p>';

                    const toggleCredentialFields = () => {
                        const needsCredentials = roleRequiresCredentials(roleSelect.value);
                        credentialsSection.classList.toggle('hidden', !needsCredentials);
                        emailInput.required = needsCredentials;
                        passwordInput.required = needsCredentials;

                        if (!needsCredentials) {
                            emailInput.value = '';
                            passwordInput.value = '';
                        }
                    };
                    
                    const updateQR = () => {
                        const firstName = firstNameInput.value.trim();
                        const lastName = lastNameInput.value.trim();
                        const qrData = buildQrPayload(firstName, lastName);
                        
                        if (qrData && typeof QRCode !== 'undefined') {
                            qrContainer.innerHTML = '';
                            new QRCode(qrContainer, {
                                text: qrData,
                                width: 120,
                                height: 120,
                                colorDark: "#000000",
                                colorLight: "#ffffff",
                                correctLevel: QRCode.CorrectLevel.H
                            });
                        } else {
                            qrContainer.innerHTML = '<p class="text-xs text-gray-400">Enter details to see QR</p>';
                        }
                    };
                    
                    roleSelect.addEventListener('change', toggleCredentialFields);
                    firstNameInput.addEventListener('input', updateQR);
                    lastNameInput.addEventListener('input', updateQR);
                    toggleCredentialFields();
                    setTimeout(updateQR, 300);
                },
                preConfirm: async () => {
                    const firstName = document.getElementById('userFirstName').value.trim();
                    const lastName = document.getElementById('userLastName').value.trim();
                    const email = document.getElementById('userEmail').value.trim();
                    const phone = document.getElementById('userPhone').value.trim();
                    const dailyRate = document.getElementById('userDailyRate').value || '<?php echo number_format(DEFAULT_DAILY_RATE, 2, '.', ''); ?>';
                    const password = document.getElementById('userPassword').value;
                    const role = document.getElementById('userRole').value;
                    const needsCredentials = roleRequiresCredentials(role);

                    if (!firstName || !lastName || !role) {
                        Swal.showValidationMessage('Please fill in all required fields.');
                        return false;
                    }

                    if (needsCredentials && (!email || !password)) {
                        Swal.showValidationMessage('Email and password are required for cashier and office staff.');
                        return false;
                    }

                    const formData = new FormData();
                    formData.append('action', 'add_user');
                    formData.append('first_name', firstName);
                    formData.append('last_name', lastName);
                    formData.append('email', email);
                    formData.append('phone', phone);
                    formData.append('daily_rate', dailyRate);
                    formData.append('password', password);
                    formData.append('role', role);

                    try {
                        return await submitAction(formData);
                    } catch (error) {
                        Swal.showValidationMessage(error.message);
                        return false;
                    }
                }
            }).then((result) => {
                if (result.isConfirmed && result.value) {
                    const { user_id, qr_code } = result.value;
                    const fullName = document.getElementById('userFirstName').value.trim() + ' ' + document.getElementById('userLastName').value.trim();
                    const email = document.getElementById('userEmail').value.trim();
                    
                    showQRCode(user_id, email, fullName, qr_code);
                }
            });
        }

        function editUser(id) {
            const user = userMap[String(id)];
            if (!user) {
                showError('User not found.');
                return;
            }

            Swal.fire({
                title: 'Edit User',
                width: '800px',
                html: `
                    <div class="text-left">
                        <div class="grid grid-cols-3 gap-4">
                            <div class="col-span-2">
                                <div class="grid grid-cols-2 gap-4">
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-2">First Name</label>
                                        <input type="text" id="editUserFirstName" value="${escapeHtml(user.first_name)}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                    </div>
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-2">Last Name</label>
                                        <input type="text" id="editUserLastName" value="${escapeHtml(user.last_name)}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                    </div>
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-2">Phone</label>
                                        <input type="text" id="editUserPhone" value="${escapeHtml(user.phone || '')}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                    </div>
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-2">Daily Rate</label>
                                        <input type="number" id="editUserDailyRate" step="0.01" value="${escapeHtml(user.salary || '<?php echo number_format(DEFAULT_DAILY_RATE, 2, '.', ''); ?>')}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                    </div>
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-2">Status</label>
                                        <select id="editUserStatus" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                            <option value="1" ${user.is_active === 1 ? 'selected' : ''}>Active</option>
                                            <option value="0" ${user.is_active === 0 ? 'selected' : ''}>Inactive</option>
                                        </select>
                                    </div>
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-2">Role</label>
                                        <select id="editUserRole" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                            ${buildRoleOptions(user.role, roles)}
                                        </select>
                                    </div>
                                    <div id="editUserCredentialsSection" class="col-span-2 ${(user.role === 'cashier' || user.role === 'officestaff') ? '' : 'hidden'}">
                                        <div class="grid grid-cols-2 gap-4">
                                            <div>
                                                <label class="block text-sm font-medium text-gray-700 mb-2">Email</label>
                                                <input type="email" id="editUserEmail" value="${escapeHtml(user.email)}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                            </div>
                                            <div>
                                                <label class="block text-sm font-medium text-gray-700 mb-2">New Password (leave blank to keep current)</label>
                                                <input type="password" id="editUserPassword" placeholder="Enter new password" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                            </div>
                                        </div>
                                        <p class="mt-2 text-xs text-gray-500">Email and password are only for cashier and office staff accounts.</p>
                                    </div>
                                </div>
                            </div>
                            <div class="flex flex-col items-center justify-center bg-gray-50 rounded-xl p-4 border border-gray-200">
                                <p class="text-sm font-medium text-gray-700 mb-3">User QR Code</p>
                                <div id="editUserQRCode" class="mb-3"></div>
                                <button type="button" onclick="openUserQRCode(${user.id})" class="text-xs text-blue-600 hover:text-blue-800 font-medium">View / Download</button>
                            </div>
                        </div>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Update User',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#1877f2',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                },
                didOpen: () => {
                    const qrData = user.qr_code || buildQrPayload(user.first_name, user.last_name);
                    const qrContainer = document.getElementById('editUserQRCode');
                    const roleSelect = document.getElementById('editUserRole');
                    const credentialsSection = document.getElementById('editUserCredentialsSection');
                    
                    if (qrContainer && typeof QRCode !== 'undefined') {
                        new QRCode(qrContainer, {
                            text: qrData,
                            width: 120,
                            height: 120,
                            colorDark: "#000000",
                            colorLight: "#ffffff",
                            correctLevel: QRCode.CorrectLevel.H
                        });
                    }
                    
                    // Show/hide credentials section based on role
                    if (roleSelect && credentialsSection) {
                        roleSelect.addEventListener('change', function() {
                            const needsCredentials = ['cashier', 'officestaff'].includes(this.value);
                            if (needsCredentials) {
                                credentialsSection.classList.remove('hidden');
                            } else {
                                credentialsSection.classList.add('hidden');
                            }
                        });
                    }
                },
                preConfirm: async () => {
                    const firstName = document.getElementById('editUserFirstName').value.trim();
                    const lastName = document.getElementById('editUserLastName').value.trim();
                    const phone = document.getElementById('editUserPhone').value.trim();
                    const dailyRate = document.getElementById('editUserDailyRate').value || '<?php echo number_format(DEFAULT_DAILY_RATE, 2, '.', ''); ?>';
                    const isActive = document.getElementById('editUserStatus').value;
                    const role = document.getElementById('editUserRole').value;
                    
                    // Only require email for roles that need credentials
                    const needsCredentials = ['cashier', 'officestaff'].includes(role);
                    const email = document.getElementById('editUserEmail')?.value?.trim() || '';
                    const password = document.getElementById('editUserPassword')?.value || '';
                    
                    if (!firstName || !lastName) {
                        Swal.showValidationMessage('Please fill in all required fields.');
                        return false;
                    }
                    
                    if (needsCredentials && !email) {
                        Swal.showValidationMessage('Email is required for cashier and office staff roles.');
                        return false;
                    }

                    const formData = new FormData();
                    formData.append('action', 'edit_user');
                    formData.append('user_id', String(id));
                    formData.append('first_name', firstName);
                    formData.append('last_name', lastName);
                    formData.append('email', email);
                    formData.append('phone', phone);
                    formData.append('daily_rate', dailyRate);
                    formData.append('is_active', isActive);
                    formData.append('role', role);
                    if (password) {
                        formData.append('password', password);
                    }

                    try {
                        return await submitAction(formData);
                    } catch (error) {
                        Swal.showValidationMessage(error.message);
                        return false;
                    }
                }
            }).then((result) => {
                if (result.isConfirmed && result.value) {
                    showSuccess(result.value.message);
                }
            });
        }

        function assignRole(id) {
            const user = userMap[String(id)];
            if (!user) {
                showError('User not found.');
                return;
            }

            Swal.fire({
                title: 'Assign Role',
                width: '450px',
                html: `
                    <div class="text-left">
                        <div class="mb-4">
                            <p class="text-sm text-gray-500 mb-3">${escapeHtml(user.name)} (${escapeHtml(user.email)})</p>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Select Role</label>
                            <select id="assignRole" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                ${buildRoleOptions(user.role)}
                            </select>
                        </div>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Assign Role',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#9333ea',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                },
                preConfirm: async () => {
                    const role = document.getElementById('assignRole').value;

                    if (!role) {
                        Swal.showValidationMessage('Please select a role.');
                        return false;
                    }

                    const formData = new FormData();
                    formData.append('action', 'assign_role');
                    formData.append('user_id', String(id));
                    formData.append('role', role);

                    try {
                        return await submitAction(formData);
                    } catch (error) {
                        Swal.showValidationMessage(error.message);
                        return false;
                    }
                }
            }).then((result) => {
                if (result.isConfirmed && result.value) {
                    showSuccess(result.value.message);
                }
            });
        }

        function deleteUser(id) {
            const user = userMap[String(id)];
            if (!user) {
                showError('User not found.');
                return;
            }

            Swal.fire({
                title: 'Delete User',
                html: `
                    <div class="text-left">
                        <p class="text-gray-700 mb-4">Are you sure you want to delete this user?</p>
                        <div class="bg-red-50 border border-red-200 rounded-lg p-4">
                            <p class="font-semibold text-red-800">${escapeHtml(user.name)}</p>
                            <p class="text-sm text-red-600">${escapeHtml(user.email)}</p>
                        </div>
                        <p class="text-sm text-gray-500 mt-4">This action cannot be undone.</p>
                    </div>
                `,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Yes, delete it',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#ef4444',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                }
            }).then(async (result) => {
                if (!result.isConfirmed) {
                    return;
                }

                const formData = new FormData();
                formData.append('action', 'delete_user');
                formData.append('user_id', String(id));

                try {
                    const data = await submitAction(formData);
                    showSuccess(data.message);
                } catch (error) {
                    showError(error.message);
                }
            });
        }

        function filterUsers() {
            const searchValue = (document.getElementById('userSearch')?.value || '').trim().toLowerCase();
            const roleValue = document.getElementById('roleFilter')?.value || 'all';
            const rows = document.querySelectorAll('.user-row');
            let visibleRows = 0;

            rows.forEach((row) => {
                const matchesRole = roleValue === 'all' || row.dataset.role === roleValue;
                const matchesSearch = searchValue === '' || (row.dataset.search || '').includes(searchValue);
                const shouldShow = matchesRole && matchesSearch;
                row.classList.toggle('hidden', !shouldShow);

                if (shouldShow) {
                    visibleRows += 1;
                }
            });

            let emptyRow = document.getElementById('emptyFilterState');

            if (visibleRows === 0 && rows.length > 0) {
                if (!emptyRow) {
                    emptyRow = document.createElement('tr');
                    emptyRow.id = 'emptyFilterState';
                    emptyRow.innerHTML = '<td colspan="7" class="px-6 py-10 text-center text-sm text-gray-500">No users match the current filters.</td>';
                    document.getElementById('usersTableBody').appendChild(emptyRow);
                }
            } else if (emptyRow) {
                emptyRow.remove();
            }
        }

        document.getElementById('userSearch')?.addEventListener('input', filterUsers);
        document.getElementById('roleFilter')?.addEventListener('change', filterUsers);

        // Pagination functionality
        let currentPage = 1;
        let itemsPerPage = 10;
        let filteredUserIds = [];

        function initPagination() {
            const itemsPerPageSelect = document.getElementById('itemsPerPage');
            if (itemsPerPageSelect) {
                itemsPerPageSelect.addEventListener('change', function() {
                    itemsPerPage = parseInt(this.value, 10);
                    currentPage = 1;
                    applyFiltersAndPagination();
                });
            }

            document.getElementById('firstPageBtn')?.addEventListener('click', () => goToPage(1));
            document.getElementById('prevPageBtn')?.addEventListener('click', () => goToPage(currentPage - 1));
            document.getElementById('nextPageBtn')?.addEventListener('click', () => goToPage(currentPage + 1));
            document.getElementById('lastPageBtn')?.addEventListener('click', () => goToPage(getTotalPages()));

            applyFiltersAndPagination();
        }

        function getTotalPages() {
            return Math.ceil(filteredUserIds.length / itemsPerPage) || 1;
        }

        function goToPage(page) {
            const totalPages = getTotalPages();
            if (page < 1 || page > totalPages) return;
            currentPage = page;
            applyPagination();
        }

        function getFilteredUserIds() {
            const searchValue = (document.getElementById('userSearch')?.value || '').trim().toLowerCase();
            const roleValue = document.getElementById('roleFilter')?.value || 'all';

            return users
                .filter(user => {
                    const matchesRole = roleValue === 'all' || user.role === roleValue;
                    const searchText = (user.user_code + ' ' + user.name + ' ' + user.display_email + ' ' + user.role_label).toLowerCase();
                    const matchesSearch = searchValue === '' || searchText.includes(searchValue);
                    return matchesRole && matchesSearch;
                })
                .map(user => user.id);
        }

        function applyFiltersAndPagination() {
            filteredUserIds = getFilteredUserIds();
            const totalPages = getTotalPages();

            if (currentPage > totalPages) {
                currentPage = totalPages;
            }

            // Update row visibility based on filters
            const rows = document.querySelectorAll('.user-row');
            const searchValue = (document.getElementById('userSearch')?.value || '').trim().toLowerCase();
            const roleValue = document.getElementById('roleFilter')?.value || 'all';

            rows.forEach(row => {
                const matchesRole = roleValue === 'all' || row.dataset.role === roleValue;
                const matchesSearch = searchValue === '' || (row.dataset.search || '').includes(searchValue);
                row.dataset.filtered = matchesRole && matchesSearch ? 'true' : 'false';
            });

            applyPagination();
            updateEmptyState();
        }

        function applyPagination() {
            const rows = document.querySelectorAll('.user-row');
            const visibleRows = Array.from(rows).filter(row => row.dataset.filtered === 'true');
            const totalItems = visibleRows.length;
            const totalPages = getTotalPages();
            const startIndex = (currentPage - 1) * itemsPerPage;
            const endIndex = Math.min(startIndex + itemsPerPage, totalItems);

            // Hide all rows first
            rows.forEach(row => row.classList.add('hidden'));

            // Show only paginated rows
            visibleRows.forEach((row, index) => {
                if (index >= startIndex && index < endIndex) {
                    row.classList.remove('hidden');
                }
            });

            updatePaginationInfo(totalItems, startIndex + 1, endIndex);
            updatePaginationButtons(totalPages);
            renderPageNumbers(totalPages);
        }

        function updatePaginationInfo(total, start, end) {
            const info = document.getElementById('paginationInfo');
            if (info) {
                if (total === 0) {
                    info.textContent = 'Showing 0 entries';
                } else {
                    info.textContent = `Showing ${start}-${end} of ${total} entries`;
                }
            }
        }

        function updatePaginationButtons(totalPages) {
            const firstBtn = document.getElementById('firstPageBtn');
            const prevBtn = document.getElementById('prevPageBtn');
            const nextBtn = document.getElementById('nextPageBtn');
            const lastBtn = document.getElementById('lastPageBtn');

            if (firstBtn) firstBtn.disabled = currentPage === 1;
            if (prevBtn) prevBtn.disabled = currentPage === 1;
            if (nextBtn) nextBtn.disabled = currentPage === totalPages || totalPages === 0;
            if (lastBtn) lastBtn.disabled = currentPage === totalPages || totalPages === 0;
        }

        function renderPageNumbers(totalPages) {
            const container = document.getElementById('pageNumbers');
            if (!container) return;

            container.innerHTML = '';

            if (totalPages <= 1) return;

            const maxVisiblePages = 5;
            let startPage = Math.max(1, currentPage - Math.floor(maxVisiblePages / 2));
            let endPage = Math.min(totalPages, startPage + maxVisiblePages - 1);

            if (endPage - startPage < maxVisiblePages - 1) {
                startPage = Math.max(1, endPage - maxVisiblePages + 1);
            }

            for (let i = startPage; i <= endPage; i++) {
                const btn = document.createElement('button');
                btn.className = `px-3 py-1.5 text-sm font-medium rounded-lg transition-colors ${
                    i === currentPage
                        ? 'bg-primary text-white'
                        : 'text-gray-600 bg-gray-50 border border-gray-200 hover:bg-gray-100'
                }`;
                btn.textContent = i;
                btn.addEventListener('click', () => goToPage(i));
                container.appendChild(btn);
            }
        }

        function updateEmptyState() {
            const rows = document.querySelectorAll('.user-row');
            const visibleRows = Array.from(rows).filter(row => row.dataset.filtered === 'true');
            const tbody = document.getElementById('usersTableBody');

            let emptyRow = document.getElementById('emptyFilterState');

            if (visibleRows.length === 0 && rows.length > 0) {
                if (!emptyRow) {
                    emptyRow = document.createElement('tr');
                    emptyRow.id = 'emptyFilterState';
                    emptyRow.innerHTML = '<td colspan="6" class="px-6 py-10 text-center text-sm text-gray-500">No users match the current filters.</td>';
                    tbody.appendChild(emptyRow);
                }
            } else if (emptyRow) {
                emptyRow.remove();
            }
        }

        // Override the original filterUsers to work with pagination
        function filterUsers() {
            currentPage = 1;
            applyFiltersAndPagination();
        }

        // Initialize pagination on page load
        document.addEventListener('DOMContentLoaded', initPagination);
    </script>
</body>
</html> 
