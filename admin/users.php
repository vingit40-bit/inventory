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

// Fix collation issue by setting the connection collation
$conn->set_charset("utf8mb4");
$conn->query("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");

$roles = [
    'admin' => 'Admin',
    'officestaff' => 'Office Staff',
    'cashier' => 'Cashier',
];

$rolePermissions = [
    'admin' => ['Full access to all modules', 'Manage users and roles', 'View reports', 'Configure settings'],
    'officestaff' => ['Manage inventory', 'View sales reports', 'Manage customers', 'Process transfers'],
    'cashier' => ['Process POS transactions', 'View daily sales', 'Manage customer orders'],
];

// Fetch branches for dropdown
$branchesResult = $conn->query("SELECT id, branch_name FROM branches ORDER BY branch_name");
$branches = [];
if ($branchesResult) {
    while ($row = $branchesResult->fetch_assoc()) {
        $branches[] = $row;
    }
}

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
        $password = (string) ($_POST['password'] ?? '');
        $role = trim($_POST['role'] ?? '');
        $branchId = (int) ($_POST['branch_id'] ?? 0);

        if ($firstName === '' || $lastName === '' || $email === '' || $password === '' || $role === '') {
            respondJson(false, 'Please fill in all required fields.');
        }

        if (!isset($roles[$role])) {
            respondJson(false, 'Invalid role selected.');
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            respondJson(false, 'Please enter a valid email address.');
        }

        if (strlen($password) < 6) {
            respondJson(false, 'Password must be at least 6 characters long.');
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

        // Include branch_id if selected
        if ($branchId > 0) {
            $stmt = $conn->prepare("INSERT INTO users (email, password, role, first_name, last_name, phone, branch_id, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, 1)");
            $stmt->bind_param('ssssssi', $email, $hashedPassword, $role, $firstName, $lastName, $phone, $branchId);
        } else {
            $stmt = $conn->prepare("INSERT INTO users (email, password, role, first_name, last_name, phone, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)");
            $stmt->bind_param('ssssss', $email, $hashedPassword, $role, $firstName, $lastName, $phone);
        }

        if ($stmt->execute()) {
            $stmt->close();
            respondJson(true, 'User added successfully.');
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
        $isActive = isset($_POST['is_active']) && (string) $_POST['is_active'] === '0' ? 0 : 1;
        $branchId = (int) ($_POST['branch_id'] ?? 0);

        if ($userId <= 0 || $firstName === '' || $lastName === '' || $email === '') {
            respondJson(false, 'Please fill in all required fields.');
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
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

        $checkStmt = $conn->prepare("SELECT id FROM users WHERE email = ? AND id <> ?");
        $checkStmt->bind_param('si', $email, $userId);
        $checkStmt->execute();
        $existingResult = $checkStmt->get_result();

        if ($existingResult->num_rows > 0) {
            $checkStmt->close();
            respondJson(false, 'Another user already uses that email.');
        }

        $checkStmt->close();

        $stmt = $conn->prepare("UPDATE users SET first_name = ?, last_name = ?, email = ?, phone = ?, is_active = ?, branch_id = ? WHERE id = ?");
        $stmt->bind_param('ssssiii', $firstName, $lastName, $email, $phone, $isActive, $branchId, $userId);

        if ($stmt->execute()) {
            $stmt->close();
            respondJson(true, 'User updated successfully.');
        }

        $error = $stmt->error;
        $stmt->close();
        respondJson(false, 'Unable to update user: ' . $error);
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
        u.created_at,
        u.updated_at,
        u.is_active,
        u.branch_id,
        COALESCE(b.branch_name, 'Unassigned') AS branch_name
    FROM users u
    LEFT JOIN branches b ON b.id = u.branch_id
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
            'phone' => $row['phone'] ?: '',
            'role' => $row['role'],
            'role_label' => $roles[$row['role']] ?? formatRoleLabel($row['role']),
            'branch' => $row['branch_name'],
            'branch_id' => (int) $row['branch_id'],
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
                    <div class="relative w-full max-w-xs lg:max-w-md">
                        <input id="userSearch" type="text" placeholder="Search users..." class="w-full pl-10 pr-4 py-2.5 bg-gray-100 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 focus:bg-white transition-all">
                        <svg class="w-5 h-5 absolute left-3 top-2.5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                        </svg>
                    </div>
                </div>
                <div class="flex items-center space-x-2 lg:space-x-4 flex-shrink-0">
                    <button class="p-2 rounded-lg hover:bg-gray-100 relative" title="Notifications">
                        <svg class="w-6 h-6 text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"></path>
                        </svg>
                        <span class="absolute top-1 right-1 w-2.5 h-2.5 bg-red-500 rounded-full border-2 border-white"></span>
                    </button>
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
                    <div class="p-6 border-b border-gray-100">
                        <h3 class="text-lg font-semibold text-gray-800">Role Permissions</h3>
                    </div>
                    <div class="p-6">
                        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                            <?php foreach ($roles as $key => $role): ?>
                            <div class="bg-gray-50 rounded-xl p-4 border border-gray-200">
                                <div class="flex items-center mb-3">
                                    <div class="w-10 h-10 bg-primary rounded-full flex items-center justify-center text-white font-semibold text-sm mr-3">
                                        <?php echo h(strtoupper(substr($role, 0, 1))); ?>
                                    </div>
                                    <h4 class="font-semibold text-gray-800"><?php echo h($role); ?></h4>
                                </div>
                                <ul class="space-y-1">
                                    <?php foreach ($rolePermissions[$key] as $permission): ?>
                                    <li class="text-xs text-gray-600 flex items-start">
                                        <svg class="w-3 h-3 mr-2 mt-0.5 text-green-500 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                        </svg>
                                        <?php echo h($permission); ?>
                                    </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <div class="bg-white rounded-2xl shadow-sm mb-6 fade-in">
                    <div class="p-6 border-b border-gray-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                        <h3 class="text-lg font-semibold text-gray-800">System Employee</h3>
                        <select id="roleFilter" class="px-4 py-2 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                            <option value="all">All Roles</option>
                            <?php foreach ($roles as $key => $role): ?>
                                <option value="<?php echo h($key); ?>"><?php echo h($role); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Name</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Email</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Role</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Branch</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Updated</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                </tr>
                            </thead>
                            <tbody id="usersTableBody" class="divide-y divide-gray-100">
                                <?php if (!empty($users)): ?>
                                    <?php foreach ($users as $user): ?>
                                    <tr
                                        class="hover:bg-gray-50 transition-colors user-row"
                                        data-role="<?php echo h($user['role']); ?>"
                                        data-search="<?php echo h(strtolower($user['user_code'] . ' ' . $user['name'] . ' ' . $user['email'] . ' ' . $user['branch'] . ' ' . $user['role_label'])); ?>"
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
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo h($user['email']); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo h($user['role_label']); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo h($user['branch']); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <span class="px-3 py-1 text-xs font-medium rounded-full <?php echo $user['is_active'] === 1 ? 'bg-green-100 text-green-700' : 'bg-yellow-100 text-yellow-700'; ?>">
                                                <?php echo h($user['status']); ?>
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo h(formatDateTimeValue($user['updated_at'])); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <div class="flex items-center space-x-2">
                                                <button onclick="editUser(<?php echo (int) $user['id']; ?>)" class="p-2 text-blue-600 hover:bg-blue-50 rounded-lg transition-colors" title="Edit User">
                                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path>
                                                    </svg>
                                                </button>
                                                <button onclick="assignRole(<?php echo (int) $user['id']; ?>)" class="p-2 text-purple-600 hover:bg-purple-50 rounded-lg transition-colors" title="Assign Role">
                                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path>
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
                                        <td colspan="8" class="px-6 py-10 text-center text-sm text-gray-500">No users found.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="bg-white rounded-2xl shadow-sm fade-in">
                    <div class="p-6 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="text-lg font-semibold text-gray-800">Activity Logs</h3>
                        <span class="text-sm text-gray-500">Based on user record changes</span>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Log ID</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">User</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Action</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Details</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Timestamp</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Source</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php if (!empty($activityLogs)): ?>
                                    <?php foreach ($activityLogs as $log): ?>
                                    <tr class="hover:bg-gray-50 transition-colors">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-800"><?php echo h($log['id']); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo h($log['user']); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <span class="px-3 py-1 text-xs font-medium rounded-full <?php echo $log['action'] === 'Created user' ? 'bg-green-100 text-green-700' : 'bg-blue-100 text-blue-700'; ?>">
                                                <?php echo h($log['action']); ?>
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 text-sm text-gray-600"><?php echo h($log['details']); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo h(formatDateTimeValue($log['timestamp'])); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo h($log['ip_address']); ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="6" class="px-6 py-10 text-center text-sm text-gray-500">No activity available yet.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <script>
        const users = <?php echo $usersJson ?: '[]'; ?>;
        const userMap = Object.fromEntries(users.map((user) => [String(user.id), user]));
        const roles = <?php echo json_encode($roles, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;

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

        function buildRoleOptions(selectedRole = '') {
            return Object.entries(roles).map(([value, label]) =>
                `<option value="${escapeHtml(value)}" ${value === selectedRole ? 'selected' : ''}>${escapeHtml(label)}</option>`
            ).join('');
        }

        const branches = <?php echo json_encode($branches); ?>;

        function buildBranchOptions(selectedBranch = '') {
            return branches.map(branch =>
                `<option value="${escapeHtml(branch.id.toString())}" ${branch.id.toString() === selectedBranch ? 'selected' : ''}>${escapeHtml(branch.branch_name)}</option>`
            ).join('');
        }

        function openAddUserModal() {
            Swal.fire({
                title: 'Add User',
                html: `
                    <div class="text-left">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div class="mb-4 sm:mb-0">
                                <label class="block text-sm font-medium text-gray-700 mb-2">First Name</label>
                                <input type="text" id="userFirstName" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                            </div>
                            <div class="mb-4 sm:mb-0">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Last Name</label>
                                <input type="text" id="userLastName" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                            </div>
                        </div>
                        <div class="mb-4 mt-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Email</label>
                            <input type="email" id="userEmail" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Phone</label>
                            <input type="text" id="userPhone" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Password</label>
                            <input type="password" id="userPassword" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Role</label>
                            <select id="userRole" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="">Select role</option>
                                ${buildRoleOptions()}
                            </select>
                        </div>
                        <div class="mb-1">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Branch</label>
                            <select id="userBranch" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="">Select branch</option>
                                ${buildBranchOptions()}
                            </select>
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
                preConfirm: async () => {
                    const firstName = document.getElementById('userFirstName').value.trim();
                    const lastName = document.getElementById('userLastName').value.trim();
                    const email = document.getElementById('userEmail').value.trim();
                    const phone = document.getElementById('userPhone').value.trim();
                    const password = document.getElementById('userPassword').value;
                    const role = document.getElementById('userRole').value;
                    const branchId = document.getElementById('userBranch').value;

                    if (!firstName || !lastName || !email || !password || !role) {
                        Swal.showValidationMessage('Please fill in all required fields.');
                        return false;
                    }

                    const formData = new FormData();
                    formData.append('action', 'add_user');
                    formData.append('first_name', firstName);
                    formData.append('last_name', lastName);
                    formData.append('email', email);
                    formData.append('phone', phone);
                    formData.append('password', password);
                    formData.append('role', role);
                    formData.append('branch_id', branchId);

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

        function editUser(id) {
            const user = userMap[String(id)];
            if (!user) {
                showError('User not found.');
                return;
            }

            Swal.fire({
                title: 'Edit User',
                html: `
                    <div class="text-left">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div class="mb-4 sm:mb-0">
                                <label class="block text-sm font-medium text-gray-700 mb-2">First Name</label>
                                <input type="text" id="editUserFirstName" value="${escapeHtml(user.first_name)}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                            </div>
                            <div class="mb-4 sm:mb-0">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Last Name</label>
                                <input type="text" id="editUserLastName" value="${escapeHtml(user.last_name)}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                            </div>
                        </div>
                        <div class="mb-4 mt-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Email</label>
                            <input type="email" id="editUserEmail" value="${escapeHtml(user.email)}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Phone</label>
                            <input type="text" id="editUserPhone" value="${escapeHtml(user.phone || '')}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Status</label>
                            <select id="editUserStatus" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="1" ${user.is_active === 1 ? 'selected' : ''}>Active</option>
                                <option value="0" ${user.is_active === 0 ? 'selected' : ''}>Inactive</option>
                            </select>
                        </div>
                        <div class="mb-1">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Branch</label>
                            <select id="editUserBranch" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="">Select branch</option>
                                ${buildBranchOptions(user.branch_id?.toString() || '')}
                            </select>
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
                preConfirm: async () => {
                    const firstName = document.getElementById('editUserFirstName').value.trim();
                    const lastName = document.getElementById('editUserLastName').value.trim();
                    const email = document.getElementById('editUserEmail').value.trim();
                    const phone = document.getElementById('editUserPhone').value.trim();
                    const isActive = document.getElementById('editUserStatus').value;
                    const branchId = document.getElementById('editUserBranch').value;

                    if (!firstName || !lastName || !email) {
                        Swal.showValidationMessage('Please fill in all required fields.');
                        return false;
                    }

                    const formData = new FormData();
                    formData.append('action', 'edit_user');
                    formData.append('user_id', String(id));
                    formData.append('first_name', firstName);
                    formData.append('last_name', lastName);
                    formData.append('email', email);
                    formData.append('phone', phone);
                    formData.append('is_active', isActive);
                    formData.append('branch_id', branchId);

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
                    emptyRow.innerHTML = '<td colspan="8" class="px-6 py-10 text-center text-sm text-gray-500">No users match the current filters.</td>';
                    document.getElementById('usersTableBody').appendChild(emptyRow);
                }
            } else if (emptyRow) {
                emptyRow.remove();
            }
        }

        document.getElementById('userSearch')?.addEventListener('input', filterUsers);
        document.getElementById('roleFilter')?.addEventListener('change', filterUsers);
    </script>
</body>
</html> 