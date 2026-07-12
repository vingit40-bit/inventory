<?php
session_start();
date_default_timezone_set('Asia/Manila');

// Check if user is logged in and is admin
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['user_role'] !== 'admin') {
    header('Location: ../index.php');
    exit();
}

// Include database connection and auth functions
require_once '../config/connect.php';
require_once '../config/auth.php';

function isSystemUserRole($role) {
    return in_array((string) $role, ['cashier', 'officestaff', 'admin'], true);
}

function displayUserEmail($email, $role) {
    if (!isSystemUserRole($role) && str_ends_with(strtolower((string) $email), '@tinmig.local')) {
        return 'No login account';
    }

    return (string) $email;
}

function formatAttendanceLocation($location) {
    $location = trim((string) $location);

    if ($location === '') {
        return '-';
    }

    $parts = array_values(array_filter(array_map('trim', explode(',', $location))));

    if (count($parts) >= 2) {
        $street = $parts[0];
        $barangay = $parts[1];

        $barangay = preg_replace('/\bBarangay\b/i', 'Brgy', $barangay);
        $barangay = preg_replace('/\bBrgy\b\.?\s*/i', 'Brgy ', $barangay);

        return rtrim($street, '.') . ', ' . rtrim($barangay, '.') . '.';
    }

    return $location;
}

function ensureAttendanceLocationColumns() {
    global $conn;

    $queries = [
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_in_latitude DECIMAL(10,8) DEFAULT NULL AFTER time_in",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_in_longitude DECIMAL(11,8) DEFAULT NULL AFTER time_in_latitude",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_in_location_text VARCHAR(255) DEFAULT NULL AFTER time_in_longitude",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_in_branch_id INT DEFAULT NULL AFTER time_in_location_text",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_in_branch_name VARCHAR(255) DEFAULT NULL AFTER time_in_branch_id",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_in_face_image VARCHAR(500) DEFAULT NULL AFTER time_in_branch_name",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_in_qr_scan_timestamp TIMESTAMP NULL AFTER time_in_face_image",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_in_face_capture_timestamp TIMESTAMP NULL AFTER time_in_qr_scan_timestamp",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_out_latitude DECIMAL(10,8) DEFAULT NULL AFTER time_out",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_out_longitude DECIMAL(11,8) DEFAULT NULL AFTER time_out_latitude",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_out_location_text VARCHAR(255) DEFAULT NULL AFTER time_out_longitude",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_out_branch_id INT DEFAULT NULL AFTER time_out_location_text",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_out_branch_name VARCHAR(255) DEFAULT NULL AFTER time_out_branch_id",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_out_face_image VARCHAR(500) DEFAULT NULL AFTER time_out_branch_name",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_out_qr_scan_timestamp TIMESTAMP NULL AFTER time_out_face_image",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_out_face_capture_timestamp TIMESTAMP NULL AFTER time_out_qr_scan_timestamp"
    ];

    foreach ($queries as $sql) {
        if (!mysqli_query($conn, $sql)) {
            return false;
        }
    }

    return true;
}

if (!ensureAttendanceLocationColumns()) {
    die('Unable to prepare attendance location columns.');
}

// Get filter parameters
$filter_date = $_GET['date'] ?? date('Y-m-d');
$filter_role = $_GET['role'] ?? 'all';
$filter_branch = $_GET['branch'] ?? 'all';
$filter_status = $_GET['status'] ?? 'all';

// Get all available roles from database
$available_roles = [];
$roles_query = "SELECT DISTINCT role FROM users WHERE role IS NOT NULL AND role != '' ORDER BY role";
$roles_result = $conn->query($roles_query);
if ($roles_result) {
    while ($row = $roles_result->fetch_assoc()) {
        $available_roles[] = $row['role'];
    }
}

// Get all available branches from database
$available_branches = [];
$branches_query = "SELECT id, branch_name FROM branches WHERE status = 'active' ORDER BY branch_name";
$branches_result = $conn->query($branches_query);
if ($branches_result) {
    while ($row = $branches_result->fetch_assoc()) {
        $available_branches[] = $row;
    }
}

// Build query
$query = "SELECT a.*, u.first_name, u.last_name, u.role, u.email 
          FROM attendance a 
          JOIN users u ON a.user_id = u.id 
          WHERE 1=1";

$params = [];
$types = '';

if (!empty($filter_date)) {
    $query .= " AND a.date = ?";
    $params[] = $filter_date;
    $types .= 's';
}

if ($filter_role !== 'all') {
    $query .= " AND u.role = ?";
    $params[] = $filter_role;
    $types .= 's';
}

if ($filter_branch !== 'all') {
    $query .= " AND a.time_in_branch_id = ?";
    $params[] = $filter_branch;
    $types .= 'i';
}

if ($filter_status !== 'all') {
    if ($filter_status === 'present') {
        $query .= " AND a.time_in IS NOT NULL";
    } elseif ($filter_status === 'undertime') {
        $query .= " AND a.status = 'undertime'";
    } elseif ($filter_status === 'absent') {
        $query .= " AND a.time_in IS NULL";
    }
}

$query .= " ORDER BY a.date DESC, a.time_in ASC";

$stmt = $conn->prepare($query);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$attendance_records = $stmt->get_result();

// Get stats for today
$today = date('Y-m-d');
$stats_query = "SELECT 
    COUNT(DISTINCT u.id) as total_employees,
    COUNT(DISTINCT CASE WHEN a.time_in IS NOT NULL THEN a.user_id END) as present_today,
    COUNT(DISTINCT CASE WHEN a.status = 'undertime' THEN a.user_id END) as undertime_today,
    COUNT(DISTINCT CASE WHEN a.time_in IS NULL THEN u.id END) as absent_today
    FROM users u
    LEFT JOIN attendance a ON u.id = a.user_id AND a.date = ?
    WHERE u.is_active = 1";
$stats_stmt = $conn->prepare($stats_query);
$stats_stmt->bind_param("s", $today);
$stats_stmt->execute();
$stats = $stats_stmt->get_result()->fetch_assoc();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Attendance - Admin</title>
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
    </style>
</head>
<body class="bg-gray-50">
    <!-- Mobile Sidebar Overlay -->
    <div id="sidebarOverlay" class="fixed inset-0 bg-black/50 z-40 hidden lg:hidden"></div>
    
    <div class="flex h-screen overflow-hidden">
        <?php include '../includes/sidebar.php'; ?>

        <!-- Main Content -->
        <div class="flex-1 flex flex-col overflow-hidden">
            <!-- Top Navbar -->
            <header class="bg-white shadow-sm px-4 lg:px-6 py-3 lg:py-4 flex items-center justify-between gap-4">
                <div class="flex items-center flex-1 min-w-0">
                    <button id="sidebarToggle" class="lg:hidden p-2 rounded-lg hover:bg-gray-100 mr-3 flex-shrink-0">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path>
                        </svg>
                    </button>
                    <h1 class="text-xl font-bold text-gray-800">Employee Attendance</h1>
                </div>
                <div class="flex items-center space-x-2 lg:space-x-4 flex-shrink-0">
                    <div class="relative">
                        <button onclick="toggleUserMenu()" class="flex items-center space-x-2 lg:space-x-3 p-2 rounded-lg hover:bg-gray-100 transition-colors">
                            <div class="w-9 h-9 lg:w-10 lg:h-10 bg-primary rounded-full flex items-center justify-center text-white font-semibold text-sm lg:text-base flex-shrink-0">
                                <?php echo strtoupper(substr($_SESSION['user_name'] ?? 'U', 0, 1)); ?>
                            </div>
                            <span class="text-sm font-medium text-gray-700 hidden lg:block"><?php echo $_SESSION['user_name'] ?? 'User'; ?></span>
                            <svg class="w-4 h-4 text-gray-500 hidden lg:block" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                            </svg>
                        </button>
                        <!-- User Dropdown Menu -->
                        <div id="userMenu" class="absolute right-0 mt-2 w-48 bg-white rounded-lg shadow-lg py-2 hidden z-50">
                            <a href="settings.php" class="block px-4 py-2 text-sm text-gray-700 hover:bg-gray-100">Settings</a>
                            <a href="../features/logout.php" class="block px-4 py-2 text-sm text-red-600 hover:bg-gray-100">Logout</a>
                        </div>
                    </div>
                </div>
            </header>

            <!-- Scrollable Content -->
            <main class="flex-1 overflow-y-auto p-4 lg:p-6">
        <!-- Header -->
        <div class="flex flex-col md:flex-row md:items-center md:justify-between mb-8">
            <div>
                <p class="text-gray-600">View and manage employee attendance records</p>
            </div>
            
            <!-- Filter Controls -->
            <form method="GET" class="flex flex-wrap gap-3 mt-4 md:mt-0">
                <div class="relative">
                    <input type="date" name="date" value="<?php echo htmlspecialchars($filter_date); ?>" class="px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                </div>
                <select name="role" class="px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none bg-white">
                    <option value="all" <?php echo $filter_role === 'all' ? 'selected' : ''; ?>>All Roles</option>
                    <?php foreach ($available_roles as $role): ?>
                        <?php if ($role !== 'admin'): ?>
                            <option value="<?php echo htmlspecialchars($role); ?>" <?php echo $filter_role === $role ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars(ucfirst($role)); ?>
                            </option>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
                <select name="branch" class="px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none bg-white">
                    <option value="all" <?php echo $filter_branch === 'all' ? 'selected' : ''; ?>>All Branches</option>
                    <?php foreach ($available_branches as $branch): ?>
                        <option value="<?php echo (int) $branch['id']; ?>" <?php echo $filter_branch == $branch['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($branch['branch_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <select name="status" class="px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none bg-white">
                    <option value="all" <?php echo $filter_status === 'all' ? 'selected' : ''; ?>>All Status</option>
                    <option value="present" <?php echo $filter_status === 'present' ? 'selected' : ''; ?>>Present</option>
                    <option value="undertime" <?php echo $filter_status === 'undertime' ? 'selected' : ''; ?>>Undertime</option>
                    <option value="absent" <?php echo $filter_status === 'absent' ? 'selected' : ''; ?>>Absent</option>
                </select>
                <button type="submit" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition-colors">Filter</button>
                <a href="attendance.php" class="px-4 py-2 bg-gray-200 text-gray-700 rounded-lg hover:bg-gray-300 transition-colors">Reset</a>
            </form>
        </div>

        <!-- Stats Cards -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-8">
            <div class="bg-white rounded-xl shadow-sm p-6">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-gray-500 text-sm">Total Employees</p>
                        <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $stats['total_employees'] ?? 0; ?></p>
                    </div>
                    <div class="w-12 h-12 bg-blue-100 rounded-full flex items-center justify-center">
                        <svg class="w-6 h-6 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path>
                        </svg>
                    </div>
                </div>
            </div>
            <div class="bg-white rounded-xl shadow-sm p-6">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-gray-500 text-sm">Present Today</p>
                        <p class="text-2xl font-bold text-green-600 mt-1"><?php echo $stats['present_today'] ?? 0; ?></p>
                    </div>
                    <div class="w-12 h-12 bg-green-100 rounded-full flex items-center justify-center">
                        <svg class="w-6 h-6 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                    </div>
                </div>
            </div>
            <div class="bg-white rounded-xl shadow-sm p-6">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-gray-500 text-sm">Undertime</p>
                        <p class="text-2xl font-bold text-yellow-600 mt-1"><?php echo $stats['undertime_today'] ?? 0; ?></p>
                    </div>
                    <div class="w-12 h-12 bg-yellow-100 rounded-full flex items-center justify-center">
                        <svg class="w-6 h-6 text-yellow-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                    </div>
                </div>
            </div>
            <div class="bg-white rounded-xl shadow-sm p-6">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-gray-500 text-sm">Absent</p>
                        <p class="text-2xl font-bold text-red-600 mt-1"><?php echo $stats['absent_today'] ?? 0; ?></p>
                    </div>
                    <div class="w-12 h-12 bg-red-100 rounded-full flex items-center justify-center">
                        <svg class="w-6 h-6 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                    </div>
                </div>
            </div>
        </div>

        <!-- Attendance Table -->
        <div class="bg-white rounded-xl shadow-sm overflow-hidden">
            <div class="p-6 border-b border-gray-200">
                <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                    <h2 class="text-lg font-semibold text-gray-800">Today's Attendance</h2>
                    <div class="relative">
                        <input type="text" id="searchInput" placeholder="Search employee..." class="w-full md:w-64 pl-10 pr-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                        <svg class="w-5 h-5 text-gray-400 absolute left-3 top-1/2 transform -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                        </svg>
                    </div>
                </div>
            </div>
            
            <div class="overflow-x-auto">
                <table class="w-full">
                    <thead class="bg-gray-50">
                        <tr>
                            <th class="px-6 py-4 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Employee</th>
                            <th class="px-6 py-4 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Role</th>
                            <th class="px-6 py-4 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Date</th>
                            <th class="px-6 py-4 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Time In</th>
                            <th class="px-6 py-4 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Face Image</th>
                            <th class="px-6 py-4 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Branch</th>
                            <th class="px-6 py-4 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Time Out</th>
                            <th class="px-6 py-4 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Status</th>
                            <th class="px-6 py-4 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Location</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        <?php if ($attendance_records->num_rows > 0): ?>
                            <?php while ($row = $attendance_records->fetch_assoc()): ?>
                                <?php
                                    $name = trim($row['first_name'] . ' ' . $row['last_name']);
                                    $initials = strtoupper(substr($row['first_name'], 0, 1) . substr($row['last_name'], 0, 1));
                                    $role_display = ucfirst($row['role']);
                                    $date_display = date('M d, Y', strtotime($row['date']));
                                    $time_in_display = $row['time_in'] ? date('h:i A', strtotime($row['time_in'])) : '-';
                                    $time_out_display = $row['time_out'] ? date('h:i A', strtotime($row['time_out'])) : '-';
                                    
                                    // Determine status with automatic undertime calculation
                                    if ($row['time_in']) {
                                        $time_in_hour = (int)date('H', strtotime($row['time_in']));
                                        $role = $row['role'];
                                        
                                        // Company policies for different roles
                                        $is_undertime = false;
                                        if (in_array($role, ['cashier', 'rider']) && $time_in_hour > 8) {
                                            // Cashier/Rider: Should start by 8 AM
                                            $is_undertime = true;
                                        } elseif ($role === 'officestaff' && $time_in_hour > 8) {
                                            // Office Staff: Flexible 6-8 AM start, but need 10 hours
                                            $is_undertime = true;
                                        } elseif ($role === 'officestaff' && $time_in_hour >= 6 && $time_in_hour <= 8) {
                                            // Office Staff: Valid start time (6-8 AM)
                                            $is_undertime = false;
                                        } elseif (in_array($role, ['driver', 'pahinante']) && $time_in_hour > 5) {
                                            // Drivers/Pahinante: Should start by 5 AM
                                            $is_undertime = true;
                                        } elseif (in_array($role, ['driver', 'pahinante']) && $time_in_hour >= 5 && $time_in_hour <= 15) {
                                            // Drivers/Pahinante: Valid start time (5 AM - 3 PM)
                                            $is_undertime = false;
                                        } elseif (in_array($role, ['laborer', 'maintenance']) && $time_in_hour > 7) {
                                            // Laborer/Maintenance: Should start by 7 AM
                                            $is_undertime = true;
                                        } elseif (in_array($role, ['laborer', 'maintenance']) && $time_in_hour >= 7 && $time_in_hour <= 17) {
                                            // Laborer/Maintenance: Valid start time (7 AM - 5 PM)
                                            $is_undertime = false;
                                        }
                                        
                                        // Use database status if set, otherwise calculate automatically
                                        if ($row['status'] === 'undertime' || $is_undertime) {
                                            $status = 'Undertime';
                                            $status_class = 'bg-yellow-100 text-yellow-700';
                                        } else {
                                            $status = 'Present';
                                            $status_class = 'bg-green-100 text-green-700';
                                        }
                                    } else {
                                        $status = 'Absent';
                                        $status_class = 'bg-red-100 text-red-700';
                                    }
                                    
                                    // Avatar color based on role
                                    $avatar_colors = [
                                        'admin' => 'bg-orange-500',
                                        'officestaff' => 'bg-purple-500',
                                        'cashier' => 'bg-blue-500'
                                    ];
                                    $avatar_color = $avatar_colors[$row['role']] ?? 'bg-gray-500';
                                ?>
                                <tr class="hover:bg-gray-50 transition-colors">
                                    <td class="px-6 py-4">
                                        <div class="flex items-center gap-3">
                                            <div class="w-10 h-10 <?php echo $avatar_color; ?> rounded-full flex items-center justify-center text-white font-semibold"><?php echo $initials; ?></div>
                                            <div>
                                                <p class="font-medium text-gray-800"><?php echo htmlspecialchars($name); ?></p>
                                                <p class="text-sm text-gray-500"><?php echo htmlspecialchars(displayUserEmail($row['email'], $row['role'])); ?></p>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4 text-gray-600"><?php echo htmlspecialchars($role_display); ?></td>
                                    <td class="px-6 py-4 text-gray-600"><?php echo $date_display; ?></td>
                                    <td class="px-6 py-4 text-gray-600"><?php echo $time_in_display; ?></td>
                                    <td class="px-6 py-4">
                                        <div class="flex gap-2">
                                            <?php 
                                            $time_in_face_path = '';
                                            if (!empty($row['time_in_face_image'])) {
                                                if (strpos($row['time_in_face_image'], 'faces/') === 0) {
                                                    $time_in_face_path = '../assets/uploads/' . $row['time_in_face_image'];
                                                } else {
                                                    $time_in_face_path = '../assets/uploads/faces/' . $row['time_in_face_image'];
                                                }
                                            }
                                            
                                            $time_out_face_path = '';
                                            if (!empty($row['time_out_face_image'])) {
                                                if (strpos($row['time_out_face_image'], 'faces/') === 0) {
                                                    $time_out_face_path = '../assets/uploads/' . $row['time_out_face_image'];
                                                } else {
                                                    $time_out_face_path = '../assets/uploads/faces/' . $row['time_out_face_image'];
                                                }
                                            }
                                            ?>
                                            
                                            <?php if (!empty($time_in_face_path)): ?>
                                                <div class="relative group" title="Time In Face">
                                                    <img src="<?php echo htmlspecialchars($time_in_face_path); ?>" 
                                                         alt="Time In Face" 
                                                         class="w-10 h-10 rounded-full object-cover border-2 border-green-500 cursor-pointer transition-transform group-hover:scale-110"
                                                         onerror="this.src='../assets/images/default-avatar.png'; this.onerror=null;"
                                                         onclick="showFaceModal('<?php echo htmlspecialchars($time_in_face_path); ?>', '<?php echo htmlspecialchars($name); ?>', '<?php echo htmlspecialchars($time_in_display); ?>', 'Time In')">
                                                    <div class="absolute inset-0 rounded-full bg-green-500 opacity-0 group-hover:opacity-20 transition-opacity"></div>
                                                </div>
                                            <?php else: ?>
                                                <div class="w-10 h-10 rounded-full bg-gray-200 flex items-center justify-center" title="No Time In Face">
                                                    <svg class="w-5 h-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path>
                                                    </svg>
                                                </div>
                                            <?php endif; ?>
                                            
                                            <?php if (!empty($time_out_face_path)): ?>
                                                <div class="relative group" title="Time Out Face">
                                                    <img src="<?php echo htmlspecialchars($time_out_face_path); ?>" 
                                                         alt="Time Out Face" 
                                                         class="w-10 h-10 rounded-full object-cover border-2 border-blue-500 cursor-pointer transition-transform group-hover:scale-110"
                                                         onerror="this.src='../assets/images/default-avatar.png'; this.onerror=null;"
                                                         onclick="showFaceModal('<?php echo htmlspecialchars($time_out_face_path); ?>', '<?php echo htmlspecialchars($name); ?>', '<?php echo htmlspecialchars($time_out_display); ?>', 'Time Out')">
                                                    <div class="absolute inset-0 rounded-full bg-blue-500 opacity-0 group-hover:opacity-20 transition-opacity"></div>
                                                </div>
                                            <?php else: ?>
                                                <div class="w-10 h-10 rounded-full bg-gray-200 flex items-center justify-center" title="No Time Out Face">
                                                    <svg class="w-5 h-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"></path>
                                                    </svg>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4 text-gray-600"><?php echo htmlspecialchars($row['time_in_branch_name'] ?? $row['location_barangay'] ?? '-'); ?></td>
                                    <td class="px-6 py-4 text-gray-600"><?php echo $time_out_display; ?></td>
                                    <td class="px-6 py-4">
                                        <span class="px-3 py-1 text-xs font-semibold rounded-full <?php echo $status_class; ?>"><?php echo $status; ?></span>
                                    </td>
                                    <td class="px-6 py-4">
                                        <?php
                                            $timeInLocation = formatAttendanceLocation($row['time_in_location_text'] ?? $row['location_barangay'] ?? '');
                                        ?>
                                        <?php if ($timeInLocation !== '-'): ?>
                                            <span class="text-xs text-gray-600 break-words"><?php echo htmlspecialchars($timeInLocation); ?></span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="9" class="px-6 py-12 text-center text-gray-500">
                                    <svg class="w-12 h-12 mx-auto mb-3 text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                                    </svg>
                                    <p>No attendance records found</p>
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Pagination -->
            <div class="px-6 py-4 border-t border-gray-200 flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                <p class="text-sm text-gray-600">
                    <?php 
                    $total_records = $attendance_records->num_rows;
                    echo $total_records > 0 ? "Showing $total_records " . ($total_records === 1 ? 'entry' : 'entries') : 'No entries';
                    ?>
                </p>
            </div>
        </div>
            </main>
        </div>
    </div>

    <!-- Face Image Modal -->
    <div id="faceModal" class="fixed inset-0 bg-black bg-opacity-50 z-50 hidden flex items-center justify-center p-4">
        <div class="bg-white rounded-xl max-w-2xl w-full max-h-[90vh] overflow-hidden">
            <div class="p-6 border-b border-gray-200">
                <div class="flex items-center justify-between">
                    <h3 class="text-lg font-semibold text-gray-800">Face Capture Details</h3>
                    <button onclick="closeFaceModal()" class="text-gray-400 hover:text-gray-600 transition-colors">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                        </svg>
                    </button>
                </div>
            </div>
            <div class="p-6">
                <div class="text-center mb-4">
                    <img id="modalFaceImage" src="" alt="Face Capture" class="w-48 h-48 rounded-full object-cover border-4 border-green-500 mx-auto mb-4">
                    <div class="space-y-2">
                        <p class="text-sm text-gray-600"><strong>Employee:</strong> <span id="modalEmployeeName"></span></p>
                        <p class="text-sm text-gray-600"><strong>Attendance Type:</strong> <span id="modalAttendanceType" class="font-semibold"></span></p>
                        <p class="text-sm text-gray-600"><strong>Time:</strong> <span id="modalTimeIn"></span></p>
                        <p class="text-sm text-gray-600"><strong>Capture Status:</strong> <span class="text-green-600 font-semibold">✓ Verified</span></p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        // Sidebar Toggle
        const sidebar = document.getElementById('sidebar');
        const sidebarToggle = document.getElementById('sidebarToggle');
        const sidebarOverlay = document.getElementById('sidebarOverlay');
        const closeSidebar = document.getElementById('closeSidebar');

        function toggleSidebar() {
            sidebar.classList.toggle('-translate-x-full');
            sidebarOverlay.classList.toggle('hidden');
        }

        if (sidebarToggle) {
            sidebarToggle.addEventListener('click', toggleSidebar);
        }

        if (sidebarOverlay) {
            sidebarOverlay.addEventListener('click', toggleSidebar);
        }

        if (closeSidebar) {
            closeSidebar.addEventListener('click', toggleSidebar);
        }

        // User Menu Toggle
        function toggleUserMenu() {
            const userMenu = document.getElementById('userMenu');
            userMenu.classList.toggle('hidden');
        }

        // Close user menu when clicking outside
        document.addEventListener('click', function(event) {
            const userMenu = document.getElementById('userMenu');
            const userMenuButton = event.target.closest('button[onclick="toggleUserMenu()"]');
            if (!userMenuButton && !userMenu.contains(event.target)) {
                userMenu.classList.add('hidden');
            }
        });

        // Search functionality
        const searchInput = document.getElementById('searchInput');
        const tableRows = document.querySelectorAll('tbody tr');

        searchInput.addEventListener('input', function() {
            const searchTerm = this.value.toLowerCase();
            
            tableRows.forEach(row => {
                const text = row.textContent.toLowerCase();
                if (text.includes(searchTerm)) {
                    row.style.display = '';
                } else {
                    row.style.display = 'none';
                }
            });

            // Update the count of visible entries
            const visibleRows = Array.from(tableRows).filter(row => row.style.display !== 'none');
            const countElement = document.querySelector('.text-sm.text-gray-600');
            if (countElement) {
                const visibleCount = visibleRows.length;
                if (visibleCount > 0) {
                    countElement.textContent = `Showing ${visibleCount} ${visibleCount === 1 ? 'entry' : 'entries'}`;
                } else {
                    countElement.textContent = 'No entries found';
                }
            }
        });

        // Face Modal Functions
        function showFaceModal(faceImagePath, employeeName, time, attendanceType = 'Time In') {
            const modal = document.getElementById('faceModal');
            const modalImage = document.getElementById('modalFaceImage');
            const modalEmployeeName = document.getElementById('modalEmployeeName');
            const modalTimeIn = document.getElementById('modalTimeIn');
            const modalAttendanceType = document.getElementById('modalAttendanceType');
            
            // Set modal content
            modalImage.src = faceImagePath;
            modalEmployeeName.textContent = employeeName;
            modalTimeIn.textContent = time;
            if (modalAttendanceType) {
                modalAttendanceType.textContent = attendanceType;
            }
            
            // Show modal
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            
            // Prevent body scroll
            document.body.style.overflow = 'hidden';
        }

        function closeFaceModal() {
            const modal = document.getElementById('faceModal');
            
            // Hide modal
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            
            // Restore body scroll
            document.body.style.overflow = 'auto';
        }

        // Close modal on escape key
        document.addEventListener('keydown', function(event) {
            if (event.key === 'Escape') {
                closeFaceModal();
            }
        });

        // Close modal on background click
        document.getElementById('faceModal').addEventListener('click', function(event) {
            if (event.target === this) {
                closeFaceModal();
            }
        });
    </script>
</body>
</html>
