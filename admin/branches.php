<?php
require_once '../config/connect.php';
require_once '../config/auth.php';

// Set JSON header for AJAX requests
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
}

// Check if user is logged in and is admin
checkAuthRedirect();

// Pagination variables
$itemsPerPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 10;
if ($itemsPerPage < 1 || $itemsPerPage > 100) $itemsPerPage = 10;
$currentPage = isset($_GET['page']) ? (int)$_GET['page'] : 1;
if ($currentPage < 1) $currentPage = 1;
$offset = ($currentPage - 1) * $itemsPerPage;

// Handle form submissions for add, edit, delete operations
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action'])) {
        switch ($_POST['action']) {
            case 'add':
                addBranch();
                break;
            case 'edit':
                editBranch();
                break;
            case 'delete':
                deleteBranch();
                break;
            default:
                echo json_encode(['success' => false, 'message' => 'Invalid action']);
                exit;
        }
    } else {
        echo json_encode(['success' => false, 'message' => 'No action specified']);
        exit;
    }
}

// Get all branches from database with pagination
function getBranches($limit = null, $offset = 0) {
    global $conn;
    $sql = "SELECT * FROM branches ORDER BY created_at DESC";
    if ($limit !== null) {
        $sql .= " LIMIT " . (int)$limit . " OFFSET " . (int)$offset;
    }
    $result = mysqli_query($conn, $sql);
    $branches = [];
    
    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $branches[] = $row;
        }
    }
    
    return $branches;
}

// Get total branches count for pagination
function getBranchesCount() {
    global $conn;
    $result = mysqli_query($conn, "SELECT COUNT(*) as total FROM branches");
    if ($result) {
        return mysqli_fetch_assoc($result)['total'];
    }
    return 0;
}

// Get branch statistics
function getBranchStats() {
    global $conn;
    $stats = [
        'total' => 0,
        'active' => 0,
        'pending' => 0,
        'inactive' => 0
    ];
    
    // Total branches
    $result = mysqli_query($conn, "SELECT COUNT(*) as total FROM branches");
    if ($result) {
        $stats['total'] = mysqli_fetch_assoc($result)['total'];
    }
    
    // Active branches
    $result = mysqli_query($conn, "SELECT COUNT(*) as active FROM branches WHERE status = 'active'");
    if ($result) {
        $stats['active'] = mysqli_fetch_assoc($result)['active'];
    }
    
    // Pending branches
    $result = mysqli_query($conn, "SELECT COUNT(*) as pending FROM branches WHERE status = 'pending'");
    if ($result) {
        $stats['pending'] = mysqli_fetch_assoc($result)['pending'];
    }
    
    // Inactive branches
    $result = mysqli_query($conn, "SELECT COUNT(*) as inactive FROM branches WHERE status = 'inactive'");
    if ($result) {
        $stats['inactive'] = mysqli_fetch_assoc($result)['inactive'];
    }
    
    return $stats;
}

// Add new branch
function addBranch() {
    global $conn;
    
    // Check if required fields are present
    $required_fields = ['branch_name', 'address', 'region', 'province', 'city', 'barangay', 'contact', 'email', 'manager'];
    foreach ($required_fields as $field) {
        if (!isset($_POST[$field]) || empty($_POST[$field])) {
            echo json_encode(['success' => false, 'message' => "Missing required field: $field"]);
            exit;
        }
    }
    
    $branch_name = mysqli_real_escape_string($conn, trim($_POST['branch_name']));
    $branch_code = generateBranchCode();
    $street_address = mysqli_real_escape_string($conn, trim($_POST['address']));
    $region_code = mysqli_real_escape_string($conn, trim($_POST['region']));
    $region_name = mysqli_real_escape_string($conn, trim($_POST['region_name'] ?? ''));
    $province_code = mysqli_real_escape_string($conn, trim($_POST['province']));
    $province_name = mysqli_real_escape_string($conn, trim($_POST['province_name'] ?? ''));
    $city_code = mysqli_real_escape_string($conn, trim($_POST['city']));
    $city_name = mysqli_real_escape_string($conn, trim($_POST['city_name'] ?? ''));
    $barangay_code = mysqli_real_escape_string($conn, trim($_POST['barangay']));
    $barangay_name = mysqli_real_escape_string($conn, trim($_POST['barangay_name'] ?? ''));
    $contact_number = mysqli_real_escape_string($conn, trim($_POST['contact']));
    $email = mysqli_real_escape_string($conn, trim($_POST['email']));
    $manager_name = mysqli_real_escape_string($conn, trim($_POST['manager']));
    $status = mysqli_real_escape_string($conn, trim($_POST['status'] ?? 'pending'));
    
    // Validate email
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['success' => false, 'message' => 'Invalid email format']);
        exit;
    }
    
    // Validate contact number (allow various formats)
    $contact_clean = preg_replace('/[^0-9]/', '', $contact_number);
    if (strlen($contact_clean) < 10 || strlen($contact_clean) > 13) {
        echo json_encode(['success' => false, 'message' => 'Invalid contact number format']);
        exit;
    }
    
    $sql = "INSERT INTO branches (branch_code, branch_name, street_address, region_code, region_name, province_code, province_name, city_code, city_name, barangay_code, barangay_name, contact_number, email, manager_name, status) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    
    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        echo json_encode(['success' => false, 'message' => 'Database error: ' . mysqli_error($conn)]);
        exit;
    }
    
    mysqli_stmt_bind_param($stmt, "sssssssssssssss", $branch_code, $branch_name, $street_address, $region_code, $region_name, $province_code, $province_name, $city_code, $city_name, $barangay_code, $barangay_name, $contact_number, $email, $manager_name, $status);
    
    if (mysqli_stmt_execute($stmt)) {
        echo json_encode(['success' => true, 'message' => 'Branch added successfully']);
    } else {
        echo json_encode(['success' => false, 'message' => 'Error adding branch: ' . mysqli_error($conn)]);
    }
    mysqli_stmt_close($stmt);
    exit;
}

// Edit existing branch
function editBranch() {
    global $conn;
    
    // Check if required fields are present
    if (!isset($_POST['original_code']) || empty($_POST['original_code'])) {
        echo json_encode(['success' => false, 'message' => 'Branch code is required']);
        exit;
    }
    
    $original_code = mysqli_real_escape_string($conn, trim($_POST['original_code']));
    $branch_name = mysqli_real_escape_string($conn, trim($_POST['branch_name'] ?? ''));
    $street_address = mysqli_real_escape_string($conn, trim($_POST['address'] ?? ''));
    $contact_number = mysqli_real_escape_string($conn, trim($_POST['contact'] ?? ''));
    $email = mysqli_real_escape_string($conn, trim($_POST['email'] ?? ''));
    $manager_name = mysqli_real_escape_string($conn, trim($_POST['manager'] ?? ''));
    $status = mysqli_real_escape_string($conn, trim($_POST['status'] ?? 'pending'));
    
    // Validate required fields
    if (empty($branch_name) || empty($street_address) || empty($contact_number) || empty($email) || empty($manager_name)) {
        echo json_encode(['success' => false, 'message' => 'All fields are required']);
        exit;
    }
    
    // Validate email
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['success' => false, 'message' => 'Invalid email format']);
        exit;
    }
    
    // Validate contact number
    $contact_clean = preg_replace('/[^0-9]/', '', $contact_number);
    if (strlen($contact_clean) < 10 || strlen($contact_clean) > 13) {
        echo json_encode(['success' => false, 'message' => 'Invalid contact number format']);
        exit;
    }
    
    $sql = "UPDATE branches SET branch_name = ?, street_address = ?, contact_number = ?, email = ?, manager_name = ?, status = ? WHERE branch_code = ?";
    
    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        echo json_encode(['success' => false, 'message' => 'Database error: ' . mysqli_error($conn)]);
        exit;
    }
    
    mysqli_stmt_bind_param($stmt, "sssssss", $branch_name, $street_address, $contact_number, $email, $manager_name, $status, $original_code);
    
    if (mysqli_stmt_execute($stmt)) {
        $affected = mysqli_stmt_affected_rows($stmt);
        if ($affected > 0) {
            echo json_encode(['success' => true, 'message' => 'Branch updated successfully']);
        } else if ($affected === 0) {
            // Check if branch exists
            $check_sql = "SELECT branch_code FROM branches WHERE branch_code = ?";
            $check_stmt = mysqli_prepare($conn, $check_sql);
            if ($check_stmt) {
                mysqli_stmt_bind_param($check_stmt, "s", $original_code);
                mysqli_stmt_execute($check_stmt);
                $result = mysqli_stmt_get_result($check_stmt);
                if (mysqli_num_rows($result) > 0) {
                    echo json_encode(['success' => true, 'message' => 'Branch updated successfully (no changes made)']);
                } else {
                    echo json_encode(['success' => false, 'message' => 'Branch not found']);
                }
                mysqli_stmt_close($check_stmt);
            } else {
                echo json_encode(['success' => true, 'message' => 'Branch updated successfully']);
            }
        } else {
            echo json_encode(['success' => false, 'message' => 'Error updating branch']);
        }
    } else {
        echo json_encode(['success' => false, 'message' => 'Error updating branch: ' . mysqli_error($conn)]);
    }
    mysqli_stmt_close($stmt);
    exit;
}

// Delete branch
function deleteBranch() {
    global $conn;
    
    if (!isset($_POST['branch_code']) || empty($_POST['branch_code'])) {
        echo json_encode(['success' => false, 'message' => 'Branch code is required']);
        exit;
    }
    
    $branch_code = mysqli_real_escape_string($conn, trim($_POST['branch_code']));
    
    // Check if branch has any related records
    $check_sql = "SELECT COUNT(*) as count FROM products WHERE branch_code = ?";
    $check_stmt = mysqli_prepare($conn, $check_sql);
    if ($check_stmt) {
        mysqli_stmt_bind_param($check_stmt, "s", $branch_code);
        mysqli_stmt_execute($check_stmt);
        $result = mysqli_stmt_get_result($check_stmt);
        $count = mysqli_fetch_assoc($result)['count'];
        mysqli_stmt_close($check_stmt);
        
        if ($count > 0) {
            echo json_encode(['success' => false, 'message' => 'Cannot delete branch with existing products. Please reassign or delete products first.']);
            exit;
        }
    }
    
    $sql = "DELETE FROM branches WHERE branch_code = ?";
    
    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        echo json_encode(['success' => false, 'message' => 'Database error: ' . mysqli_error($conn)]);
        exit;
    }
    
    mysqli_stmt_bind_param($stmt, "s", $branch_code);
    
    if (mysqli_stmt_execute($stmt)) {
        if (mysqli_stmt_affected_rows($stmt) > 0) {
            echo json_encode(['success' => true, 'message' => 'Branch deleted successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Branch not found']);
        }
    } else {
        echo json_encode(['success' => false, 'message' => 'Error deleting branch: ' . mysqli_error($conn)]);
    }
    mysqli_stmt_close($stmt);
    exit;
}

// Generate unique branch code
function generateBranchCode() {
    global $conn;
    
    $sql = "SELECT branch_code FROM branches ORDER BY branch_code DESC LIMIT 1";
    $result = mysqli_query($conn, $sql);
    
    if ($result && mysqli_num_rows($result) > 0) {
        $last_code = mysqli_fetch_assoc($result)['branch_code'];
        preg_match('/BR-(\d+)/', $last_code, $matches);
        $next_number = isset($matches[1]) ? intval($matches[1]) + 1 : 1;
    } else {
        $next_number = 1;
    }
    
    return 'BR-' . str_pad($next_number, 3, '0', STR_PAD_LEFT);
}

// Get data for the page
$totalBranches = getBranchesCount();
$totalPages = ceil($totalBranches / $itemsPerPage);
if ($currentPage > $totalPages && $totalPages > 0) {
    $currentPage = $totalPages;
    $offset = ($currentPage - 1) * $itemsPerPage;
}
$branches = getBranches($itemsPerPage, $offset);
$stats = getBranchStats();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tin&mig - Branches</title>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>🔥</text></svg>">
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <!-- Leaflet CSS -->
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <!-- Leaflet JS -->
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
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
                    },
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
            from { opacity: 0; transform: translateY(8px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .fade-in {
            animation: fadeIn 0.4s ease-out forwards;
        }
        .fade-in-delay-1 { animation-delay: 0.1s; }
        .fade-in-delay-2 { animation-delay: 0.2s; }
        .fade-in-delay-3 { animation-delay: 0.3s; }
        #map {
            border-radius: 0.75rem;
        }
        .leaflet-container {
            font-family: 'Poppins', sans-serif;
        }
        .custom-marker {
            filter: drop-shadow(0 2px 8px rgba(0,0,0,0.3));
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
                    <h2 class="text-xl lg:text-2xl font-bold text-gray-800 truncate">Branch Management</h2>
                </div>
                <div class="flex items-center space-x-2 lg:space-x-4 flex-shrink-0">
                    <button class="p-2 rounded-lg hover:bg-gray-100 relative" title="Notifications">
                        <svg class="w-6 h-6 text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"></path>
                        </svg>
                        <span class="absolute top-1 right-1 w-2.5 h-2.5 bg-red-500 rounded-full border-2 border-white"></span>
                    </button>
                    <div class="relative">
                        <button class="flex items-center space-x-2 lg:space-x-3 p-2 rounded-lg hover:bg-gray-100 transition-colors">
                            <div class="w-9 h-9 lg:w-10 lg:h-10 bg-primary rounded-full flex items-center justify-center text-white font-semibold text-sm lg:text-base flex-shrink-0">
                                AD
                            </div>
                            <span class="text-sm font-medium text-gray-700 hidden lg:block">Admin</span>
                            <svg class="w-4 h-4 text-gray-500 hidden lg:block" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                            </svg>
                        </button>
                    </div>
                </div>
            </header>

            <!-- Dashboard Content -->
            <main class="flex-1 overflow-y-auto p-6 bg-gray-50">
                <!-- KPI Cards -->
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
                    <div class="bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in hover:shadow-md">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Total Branches</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $stats['total']; ?></p>
                                <p class="text-xs text-gray-500 mt-1">All locations</p>
                            </div>
                            <div class="w-12 h-12 bg-blue-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"></path>
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-1 hover:shadow-md">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Active Branches</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $stats['active']; ?></p>
                                <p class="text-xs text-green-500 mt-1">Operating</p>
                            </div>
                            <div class="w-12 h-12 bg-green-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-2 hover:shadow-md">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Pending</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $stats['pending']; ?></p>
                                <p class="text-xs text-yellow-500 mt-1">Awaiting approval</p>
                            </div>
                            <div class="w-12 h-12 bg-yellow-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-yellow-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-3 hover:shadow-md">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Inactive</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $stats['inactive']; ?></p>
                                <p class="text-xs text-red-500 mt-1">Closed</p>
                            </div>
                            <div class="w-12 h-12 bg-red-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636"></path>
                                </svg>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Map Section -->
                <div class="bg-white rounded-2xl shadow-sm mb-6 fade-in fade-in-delay-1">
                    <div class="p-6 border-b border-gray-100 flex items-center justify-between flex-wrap gap-4">
                        <h3 class="text-lg font-semibold text-gray-800">Branch Locations Map</h3>
                        <div class="flex items-center space-x-4">
                            <div class="flex items-center space-x-2">
                                <div class="w-3 h-3 bg-green-500 rounded-full"></div>
                                <span class="text-sm text-gray-600">Active</span>
                            </div>
                            <div class="flex items-center space-x-2">
                                <div class="w-3 h-3 bg-yellow-500 rounded-full"></div>
                                <span class="text-sm text-gray-600">Pending</span>
                            </div>
                            <div class="flex items-center space-x-2">
                                <div class="w-3 h-3 bg-red-500 rounded-full"></div>
                                <span class="text-sm text-gray-600">Inactive</span>
                            </div>
                        </div>
                    </div>
                    <div class="p-6">
                        <div id="map" class="w-full h-96 rounded-xl"></div>
                    </div>
                </div>

                <!-- Add Branch Button -->
                <div class="bg-white rounded-2xl shadow-sm mb-6 fade-in">
                    <div class="p-6 border-b border-gray-100 flex items-center justify-between flex-wrap gap-4">
                        <div>
                            <h3 class="text-lg font-semibold text-gray-800">Branch Management</h3>
                            <p class="text-sm text-gray-500 mt-1">Manage all branch locations and information</p>
                        </div>
                        <button id="addBranchBtn" class="px-6 py-2.5 bg-primary text-white rounded-xl text-sm font-medium hover:bg-primaryHover transition-colors flex items-center space-x-2">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6"></path>
                            </svg>
                            <span>Add New Branch</span>
                        </button>
                    </div>
                </div>

                <!-- Branches Table -->
                <div class="bg-white rounded-2xl shadow-sm fade-in fade-in-delay-1">
                    <div class="p-6 border-b border-gray-100 flex items-center justify-between flex-wrap gap-4">
                        <div class="flex items-center space-x-3">
                            <h3 class="text-lg font-semibold text-gray-800">Branch Locations</h3>
                            <span class="text-sm text-gray-500">(<?php echo $totalBranches; ?> total)</span>
                        </div>
                        <div class="flex items-center space-x-3">
                            <select id="perPage" onchange="window.location.href='?page=1&per_page=' + this.value" class="px-3 py-2 bg-gray-100 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                <option value="10" <?php echo $itemsPerPage == 10 ? 'selected' : ''; ?>>10 per page</option>
                                <option value="25" <?php echo $itemsPerPage == 25 ? 'selected' : ''; ?>>25 per page</option>
                                <option value="50" <?php echo $itemsPerPage == 50 ? 'selected' : ''; ?>>50 per page</option>
                                <option value="100" <?php echo $itemsPerPage == 100 ? 'selected' : ''; ?>>100 per page</option>
                            </select>
                            <select id="statusFilter" class="px-3 py-2 bg-gray-100 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                <option value="all">All Status</option>
                                <option value="active">Active</option>
                                <option value="pending">Pending</option>
                                <option value="inactive">Inactive</option>
                            </select>
                        </div>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Branch Name</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Code</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Location</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Contact</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Manager</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                </tr>
                            </thead>
                            <tbody id="branchesTableBody" class="divide-y divide-gray-100">
                                <?php if (empty($branches)): ?>
                                    <tr>
                                        <td colspan="7" class="px-4 py-8 text-center text-gray-500">
                                            <div class="flex flex-col items-center">
                                                <svg class="w-12 h-12 text-gray-400 mb-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"></path>
                                                </svg>
                                                <p class="text-lg font-medium">No branches found</p>
                                                <p class="text-sm text-gray-400 mt-1">Start by adding your first branch</p>
                                            </div>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($branches as $branch): ?>
                                        <?php 
                                        $initials = strtoupper(substr($branch['branch_name'], 0, 2));
                                        if (strpos($branch['branch_name'], ' ') !== false) {
                                            $words = explode(' ', $branch['branch_name']);
                                            $initials = strtoupper(substr($words[0], 0, 1) . substr($words[1] ?? '', 0, 1));
                                        }
                                        
                                        $statusColors = [
                                            'active' => ['bg' => 'bg-green-100', 'text' => 'text-green-700'],
                                            'pending' => ['bg' => 'bg-yellow-100', 'text' => 'text-yellow-700'],
                                            'inactive' => ['bg' => 'bg-red-100', 'text' => 'text-red-700']
                                        ];
                                        $statusColor = $statusColors[$branch['status']] ?? $statusColors['pending'];
                                        
                                        $avatarColors = ['bg-blue-500', 'bg-green-500', 'bg-purple-500', 'bg-orange-500', 'bg-yellow-500', 'bg-red-500', 'bg-indigo-500', 'bg-pink-500'];
                                        $avatarColor = $avatarColors[abs(crc32($branch['branch_code'])) % count($avatarColors)];
                                        
                                        $location = trim($branch['city_name'] . ', ' . $branch['province_name']);
                                        if (empty($location) || $location == ', ') {
                                            $location = $branch['street_address'];
                                        }
                                        ?>
                                        <tr class="hover:bg-gray-50 transition-colors" data-status="<?php echo $branch['status']; ?>">
                                            <td class="px-4 py-3 whitespace-nowrap">
                                                <div class="flex items-center">
                                                    <div class="w-8 h-8 <?php echo $avatarColor; ?> rounded-lg flex items-center justify-center text-white font-semibold text-xs mr-3"><?php echo htmlspecialchars($initials); ?></div>
                                                    <div>
                                                        <p class="text-sm font-medium text-gray-800"><?php echo htmlspecialchars($branch['branch_name']); ?></p>
                                                        <p class="text-xs text-gray-500">Branch Office</p>
                                                    </div>
                                                </div>
                                            </td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600"><?php echo htmlspecialchars($branch['branch_code']); ?></td>
                                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($location); ?></td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600"><?php echo htmlspecialchars($branch['contact_number']); ?></td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600"><?php echo htmlspecialchars($branch['manager_name']); ?></td>
                                            <td class="px-4 py-3 whitespace-nowrap">
                                                <span class="px-2 py-1 text-xs font-medium <?php echo $statusColor['bg']; ?> <?php echo $statusColor['text']; ?> rounded-full"><?php echo ucfirst($branch['status']); ?></span>
                                            </td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm">
                                                <button class="text-primary hover:text-primaryHover font-medium mr-3 edit-btn" 
                                                        data-branch-name="<?php echo htmlspecialchars($branch['branch_name']); ?>" 
                                                        data-branch-code="<?php echo htmlspecialchars($branch['branch_code']); ?>" 
                                                        data-address="<?php echo htmlspecialchars($branch['street_address']); ?>" 
                                                        data-contact="<?php echo htmlspecialchars($branch['contact_number']); ?>" 
                                                        data-email="<?php echo htmlspecialchars($branch['email']); ?>" 
                                                        data-manager="<?php echo htmlspecialchars($branch['manager_name']); ?>" 
                                                        data-status="<?php echo htmlspecialchars($branch['status']); ?>">Edit</button>
                                                <button class="text-red-600 hover:text-red-700 font-medium delete-btn" 
                                                        data-branch-name="<?php echo htmlspecialchars($branch['branch_name']); ?>" 
                                                        data-branch-code="<?php echo htmlspecialchars($branch['branch_code']); ?>">Delete</button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    
                    <!-- Pagination -->
                    <?php if ($totalPages > 1): ?>
                    <div class="px-6 py-4 border-t border-gray-100 flex flex-col sm:flex-row items-center justify-between gap-4">
                        <div class="text-sm text-gray-500">
                            Showing <?php echo (($currentPage - 1) * $itemsPerPage) + 1; ?> - <?php echo min($currentPage * $itemsPerPage, $totalBranches); ?> of <?php echo $totalBranches; ?> entries
                        </div>
                        <div class="flex items-center space-x-2">
                            <!-- Previous Button -->
                            <a href="?page=<?php echo max(1, $currentPage - 1); ?>&per_page=<?php echo $itemsPerPage; ?>" 
                               class="w-8 h-8 flex items-center justify-center text-gray-500 hover:text-gray-700 transition-colors <?php echo $currentPage <= 1 ? 'opacity-30 pointer-events-none' : ''; ?>">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path>
                                </svg>
                            </a>
                            
                            <!-- Page Numbers -->
                            <?php 
                            $startPage = max(1, $currentPage - 2);
                            $endPage = min($totalPages, $currentPage + 2);
                            
                            if ($startPage > 1): 
                            ?>
                                <a href="?page=1&per_page=<?php echo $itemsPerPage; ?>" class="w-8 h-8 flex items-center justify-center text-sm font-medium text-gray-600 hover:text-blue-600 transition-colors">1</a>
                                <?php if ($startPage > 2): ?>
                                    <span class="w-8 h-8 flex items-center justify-center text-sm text-gray-400">...</span>
                                <?php endif; ?>
                            <?php endif; ?>
                            
                            <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
                                <?php if ($i == $currentPage): ?>
                                    <span class="w-8 h-8 flex items-center justify-center text-sm font-medium text-white bg-primary rounded-lg"><?php echo $i; ?></span>
                                <?php else: ?>
                                    <a href="?page=<?php echo $i; ?>&per_page=<?php echo $itemsPerPage; ?>" class="w-8 h-8 flex items-center justify-center text-sm font-medium text-gray-600 hover:text-blue-600 transition-colors"><?php echo $i; ?></a>
                                <?php endif; ?>
                            <?php endfor; ?>
                            
                            <?php if ($endPage < $totalPages): ?>
                                <?php if ($endPage < $totalPages - 1): ?>
                                    <span class="w-8 h-8 flex items-center justify-center text-sm text-gray-400">...</span>
                                <?php endif; ?>
                                <a href="?page=<?php echo $totalPages; ?>&per_page=<?php echo $itemsPerPage; ?>" class="w-8 h-8 flex items-center justify-center text-sm font-medium text-gray-600 hover:text-blue-600 transition-colors"><?php echo $totalPages; ?></a>
                            <?php endif; ?>
                            
                            <!-- Next Button -->
                            <a href="?page=<?php echo min($totalPages, $currentPage + 1); ?>&per_page=<?php echo $itemsPerPage; ?>" 
                               class="w-8 h-8 flex items-center justify-center text-gray-500 hover:text-gray-700 transition-colors <?php echo $currentPage >= $totalPages ? 'opacity-30 pointer-events-none' : ''; ?>">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path>
                                </svg>
                            </a>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </main>
        </div>
    </div>

    <script>
        // Sidebar Toggle for Mobile
        const sidebarToggle = document.getElementById('sidebarToggle');
        const sidebar = document.getElementById('sidebar');
        const sidebarOverlay = document.getElementById('sidebarOverlay');
        
        if (sidebarToggle) {
            sidebarToggle.addEventListener('click', () => {
                sidebar.classList.toggle('-translate-x-full');
                sidebarOverlay.classList.toggle('hidden');
            });
        }

        if (sidebarOverlay) {
            sidebarOverlay.addEventListener('click', () => {
                sidebar.classList.add('-translate-x-full');
                sidebarOverlay.classList.add('hidden');
            });
        }

        // Filter functionality
        const statusFilter = document.getElementById('statusFilter');
        if (statusFilter) {
            statusFilter.addEventListener('change', function() {
                const filterValue = this.value;
                const rows = document.querySelectorAll('#branchesTableBody tr');
                
                rows.forEach(row => {
                    if (filterValue === 'all') {
                        row.style.display = '';
                    } else {
                        const status = row.getAttribute('data-status');
                        if (status === filterValue) {
                            row.style.display = '';
                        } else {
                            row.style.display = 'none';
                        }
                    }
                });
            });
        }

        // SLPC API Functions
        async function loadRegions() {
            const regionSelect = document.getElementById('region');
            if (!regionSelect) return;
            
            regionSelect.innerHTML = '<option value="">Loading regions...</option>';
            
            try {
                const response = await fetch('https://psgc.gitlab.io/api/regions/');
                if (!response.ok) throw new Error('Failed to load regions');
                const data = await response.json();
                
                regionSelect.innerHTML = '<option value="">Select Region</option>';
                data.forEach(region => {
                    const option = document.createElement('option');
                    option.value = region.code;
                    option.textContent = region.name;
                    option.setAttribute('data-name', region.name);
                    regionSelect.appendChild(option);
                });
            } catch (error) {
                console.error('Error loading regions:', error);
                regionSelect.innerHTML = '<option value="">Error loading regions</option>';
            }
        }

        async function loadProvinces(regionCode) {
            const provinceSelect = document.getElementById('province');
            const citySelect = document.getElementById('city');
            const barangaySelect = document.getElementById('barangay');
            
            if (!provinceSelect) return;
            
            provinceSelect.innerHTML = '<option value="">Select Province</option>';
            if (citySelect) citySelect.innerHTML = '<option value="">Select City</option>';
            if (barangaySelect) barangaySelect.innerHTML = '<option value="">Select Barangay</option>';
            
            provinceSelect.disabled = true;
            if (citySelect) citySelect.disabled = true;
            if (barangaySelect) barangaySelect.disabled = true;
            
            if (!regionCode) return;
            
            provinceSelect.innerHTML = '<option value="">Loading provinces...</option>';
            provinceSelect.disabled = false;
            
            try {
                const response = await fetch(`https://psgc.gitlab.io/api/regions/${regionCode}/provinces/`);
                if (!response.ok) throw new Error('Failed to load provinces');
                const data = await response.json();
                
                provinceSelect.innerHTML = '<option value="">Select Province</option>';
                data.forEach(province => {
                    const option = document.createElement('option');
                    option.value = province.code;
                    option.textContent = province.name;
                    option.setAttribute('data-name', province.name);
                    provinceSelect.appendChild(option);
                });
            } catch (error) {
                console.error('Error loading provinces:', error);
                provinceSelect.innerHTML = '<option value="">Error loading provinces</option>';
            }
        }

        async function loadCities(provinceCode) {
            const citySelect = document.getElementById('city');
            const barangaySelect = document.getElementById('barangay');
            
            if (!citySelect) return;
            
            citySelect.innerHTML = '<option value="">Select City</option>';
            if (barangaySelect) barangaySelect.innerHTML = '<option value="">Select Barangay</option>';
            
            citySelect.disabled = true;
            if (barangaySelect) barangaySelect.disabled = true;
            
            if (!provinceCode) return;
            
            citySelect.innerHTML = '<option value="">Loading cities...</option>';
            citySelect.disabled = false;
            
            try {
                const response = await fetch(`https://psgc.gitlab.io/api/provinces/${provinceCode}/cities-municipalities/`);
                if (!response.ok) throw new Error('Failed to load cities');
                const data = await response.json();
                
                citySelect.innerHTML = '<option value="">Select City</option>';
                data.forEach(city => {
                    const option = document.createElement('option');
                    option.value = city.code;
                    option.textContent = city.name;
                    option.setAttribute('data-name', city.name);
                    citySelect.appendChild(option);
                });
            } catch (error) {
                console.error('Error loading cities:', error);
                citySelect.innerHTML = '<option value="">Error loading cities</option>';
            }
        }

        async function loadBarangays(cityCode) {
            const barangaySelect = document.getElementById('barangay');
            
            if (!barangaySelect) return;
            
            barangaySelect.innerHTML = '<option value="">Select Barangay</option>';
            barangaySelect.disabled = true;
            
            if (!cityCode) return;
            
            barangaySelect.innerHTML = '<option value="">Loading barangays...</option>';
            barangaySelect.disabled = false;
            
            try {
                const response = await fetch(`https://psgc.gitlab.io/api/cities-municipalities/${cityCode}/barangays/`);
                if (!response.ok) throw new Error('Failed to load barangays');
                const data = await response.json();
                
                barangaySelect.innerHTML = '<option value="">Select Barangay</option>';
                data.forEach(barangay => {
                    const option = document.createElement('option');
                    option.value = barangay.code;
                    option.textContent = barangay.name;
                    option.setAttribute('data-name', barangay.name);
                    barangaySelect.appendChild(option);
                });
            } catch (error) {
                console.error('Error loading barangays:', error);
                barangaySelect.innerHTML = '<option value="">Error loading barangays</option>';
            }
        }

        // Helper function to show error messages
        function showError(message) {
            Swal.fire({
                title: 'Error!',
                text: message,
                icon: 'error',
                confirmButtonColor: '#1877f2'
            });
        }

        // Helper function to show success messages
        function showSuccess(message, callback) {
            Swal.fire({
                title: 'Success!',
                text: message,
                icon: 'success',
                confirmButtonColor: '#1877f2'
            }).then(() => {
                if (callback) callback();
                else {
                    const urlParams = new URLSearchParams(window.location.search);
                    const page = urlParams.get('page') || '1';
                    const perPage = urlParams.get('per_page') || '10';
                    window.location.href = `branches.php?page=${page}&per_page=${perPage}`;
                }
            });
        }

        // Add Branch Modal
        document.getElementById('addBranchBtn').addEventListener('click', function() {
            Swal.fire({
                title: 'Add New Branch',
                html: `
                    <form id="branchForm" class="text-left" style="max-height: 60vh; overflow-y: auto; padding-right: 10px;">
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Branch Name *</label>
                            <input type="text" id="branch_name" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" placeholder="e.g., Main Branch" required>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Street Address *</label>
                            <input type="text" id="address" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" placeholder="House/Building No., Street Name" required>
                        </div>
                        <div class="grid grid-cols-2 gap-4 mb-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Region *</label>
                                <select id="region" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" required>
                                    <option value="">Select Region</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Province *</label>
                                <select id="province" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" required disabled>
                                    <option value="">Select Province</option>
                                </select>
                            </div>
                        </div>
                        <div class="grid grid-cols-2 gap-4 mb-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">City *</label>
                                <select id="city" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" required disabled>
                                    <option value="">Select City</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Barangay *</label>
                                <select id="barangay" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" required disabled>
                                    <option value="">Select Barangay</option>
                                </select>
                            </div>
                        </div>
                        <div class="grid grid-cols-2 gap-4 mb-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Contact Number *</label>
                                <input type="tel" id="contact" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" placeholder="09171234567" required>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Email *</label>
                                <input type="email" id="email" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" placeholder="branch@tinmig.com" required>
                            </div>
                        </div>
                        <div class="grid grid-cols-2 gap-4 mb-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Manager Name *</label>
                                <input type="text" id="manager" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" placeholder="Branch manager name" required>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Status *</label>
                                <select id="status" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" required>
                                    <option value="active">Active</option>
                                    <option value="pending" selected>Pending</option>
                                    <option value="inactive">Inactive</option>
                                </select>
                            </div>
                        </div>
                    </form>
                `,
                width: '700px',
                showCancelButton: true,
                confirmButtonText: 'Add Branch',
                confirmButtonColor: '#1877f2',
                cancelButtonColor: '#6b7280',
                didOpen: () => {
                    loadRegions();
                    
                    const regionSelect = document.getElementById('region');
                    const provinceSelect = document.getElementById('province');
                    const citySelect = document.getElementById('city');
                    const barangaySelect = document.getElementById('barangay');
                    
                    if (regionSelect) {
                        regionSelect.addEventListener('change', function() {
                            const selectedOption = this.options[this.selectedIndex];
                            const regionName = selectedOption.getAttribute('data-name') || '';
                            let hiddenRegionName = document.getElementById('region_name');
                            if (!hiddenRegionName) {
                                hiddenRegionName = document.createElement('input');
                                hiddenRegionName.type = 'hidden';
                                hiddenRegionName.id = 'region_name';
                                this.parentElement.appendChild(hiddenRegionName);
                            }
                            hiddenRegionName.value = regionName;
                            loadProvinces(this.value);
                        });
                    }
                    
                    if (provinceSelect) {
                        provinceSelect.addEventListener('change', function() {
                            const selectedOption = this.options[this.selectedIndex];
                            const provinceName = selectedOption.getAttribute('data-name') || '';
                            let hiddenProvinceName = document.getElementById('province_name');
                            if (!hiddenProvinceName) {
                                hiddenProvinceName = document.createElement('input');
                                hiddenProvinceName.type = 'hidden';
                                hiddenProvinceName.id = 'province_name';
                                this.parentElement.appendChild(hiddenProvinceName);
                            }
                            hiddenProvinceName.value = provinceName;
                            loadCities(this.value);
                        });
                    }
                    
                    if (citySelect) {
                        citySelect.addEventListener('change', function() {
                            const selectedOption = this.options[this.selectedIndex];
                            const cityName = selectedOption.getAttribute('data-name') || '';
                            let hiddenCityName = document.getElementById('city_name');
                            if (!hiddenCityName) {
                                hiddenCityName = document.createElement('input');
                                hiddenCityName.type = 'hidden';
                                hiddenCityName.id = 'city_name';
                                this.parentElement.appendChild(hiddenCityName);
                            }
                            hiddenCityName.value = cityName;
                            loadBarangays(this.value);
                        });
                    }
                    
                    if (barangaySelect) {
                        barangaySelect.addEventListener('change', function() {
                            const selectedOption = this.options[this.selectedIndex];
                            const barangayName = selectedOption.getAttribute('data-name') || '';
                            let hiddenBarangayName = document.getElementById('barangay_name');
                            if (!hiddenBarangayName) {
                                hiddenBarangayName = document.createElement('input');
                                hiddenBarangayName.type = 'hidden';
                                hiddenBarangayName.id = 'barangay_name';
                                this.parentElement.appendChild(hiddenBarangayName);
                            }
                            hiddenBarangayName.value = barangayName;
                        });
                    }
                },
                preConfirm: () => {
                    const branchName = document.getElementById('branch_name')?.value.trim();
                    const address = document.getElementById('address')?.value.trim();
                    const region = document.getElementById('region')?.value;
                    const province = document.getElementById('province')?.value;
                    const city = document.getElementById('city')?.value;
                    const barangay = document.getElementById('barangay')?.value;
                    const contact = document.getElementById('contact')?.value.trim();
                    const email = document.getElementById('email')?.value.trim();
                    const manager = document.getElementById('manager')?.value.trim();
                    const status = document.getElementById('status')?.value;
                    
                    const regionName = document.getElementById('region_name')?.value || '';
                    const provinceName = document.getElementById('province_name')?.value || '';
                    const cityName = document.getElementById('city_name')?.value || '';
                    const barangayName = document.getElementById('barangay_name')?.value || '';
                    
                    if (!branchName || !address || !region || !province || !city || !barangay || !contact || !email || !manager) {
                        Swal.showValidationMessage('Please fill in all required fields');
                        return false;
                    }
                    
                    const contactClean = contact.replace(/\D/g, '');
                    if (contactClean.length < 10 || contactClean.length > 13) {
                        Swal.showValidationMessage('Please enter a valid contact number (10-13 digits)');
                        return false;
                    }
                    
                    const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
                    if (!emailRegex.test(email)) {
                        Swal.showValidationMessage('Please enter a valid email address');
                        return false;
                    }
                    
                    return {
                        branchName,
                        address,
                        region,
                        regionName,
                        province,
                        provinceName,
                        city,
                        cityName,
                        barangay,
                        barangayName,
                        contact: contactClean,
                        email,
                        manager,
                        status
                    };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    const formData = new FormData();
                    formData.append('action', 'add');
                    formData.append('branch_name', result.value.branchName);
                    formData.append('address', result.value.address);
                    formData.append('region', result.value.region);
                    formData.append('region_name', result.value.regionName);
                    formData.append('province', result.value.province);
                    formData.append('province_name', result.value.provinceName);
                    formData.append('city', result.value.city);
                    formData.append('city_name', result.value.cityName);
                    formData.append('barangay', result.value.barangay);
                    formData.append('barangay_name', result.value.barangayName);
                    formData.append('contact', result.value.contact);
                    formData.append('email', result.value.email);
                    formData.append('manager', result.value.manager);
                    formData.append('status', result.value.status);
                    
                    fetch(window.location.href, {
                        method: 'POST',
                        body: formData
                    })
                    .then(async response => {
                        const text = await response.text();
                        try {
                            return JSON.parse(text);
                        } catch (e) {
                            console.error('Invalid JSON:', text);
                            throw new Error('Server returned invalid response');
                        }
                    })
                    .then(data => {
                        if (data.success) {
                            showSuccess(data.message);
                        } else {
                            showError(data.message);
                        }
                    })
                    .catch(error => {
                        console.error('Error:', error);
                        showError('An error occurred while adding the branch. Please try again.');
                    });
                }
            });
        });

        // Edit Branch Modal
        function openEditModal(branchData) {
            Swal.fire({
                title: 'Edit Branch',
                html: `
                    <form id="editBranchForm" class="text-left">
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Branch Name *</label>
                            <input type="text" id="edit_branch_name" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" value="${escapeHtml(branchData.name)}" required>
                            <div class="mt-2 text-xs text-gray-500">
                                Branch code: <strong>${branchData.code}</strong> (cannot be changed)
                            </div>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Street Address *</label>
                            <input type="text" id="edit_address" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" value="${escapeHtml(branchData.address)}" required>
                        </div>
                        <div class="grid grid-cols-2 gap-4 mb-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Contact Number *</label>
                                <input type="tel" id="edit_contact" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" value="${escapeHtml(branchData.contact)}" required>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Email *</label>
                                <input type="email" id="edit_email" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" value="${escapeHtml(branchData.email || '')}" required>
                            </div>
                        </div>
                        <div class="grid grid-cols-2 gap-4 mb-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Manager Name *</label>
                                <input type="text" id="edit_manager" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" value="${escapeHtml(branchData.manager)}" required>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Status *</label>
                                <select id="edit_status" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" required>
                                    <option value="active" ${branchData.status === 'active' ? 'selected' : ''}>Active</option>
                                    <option value="pending" ${branchData.status === 'pending' ? 'selected' : ''}>Pending</option>
                                    <option value="inactive" ${branchData.status === 'inactive' ? 'selected' : ''}>Inactive</option>
                                </select>
                            </div>
                        </div>
                    </form>
                `,
                width: '600px',
                showCancelButton: true,
                confirmButtonText: 'Update Branch',
                confirmButtonColor: '#1877f2',
                cancelButtonColor: '#6b7280',
                preConfirm: () => {
                    const branchName = document.getElementById('edit_branch_name')?.value.trim();
                    const address = document.getElementById('edit_address')?.value.trim();
                    const contact = document.getElementById('edit_contact')?.value.trim();
                    const email = document.getElementById('edit_email')?.value.trim();
                    const manager = document.getElementById('edit_manager')?.value.trim();
                    const status = document.getElementById('edit_status')?.value;
                    
                    if (!branchName || !address || !contact || !email || !manager) {
                        Swal.showValidationMessage('Please fill in all required fields');
                        return false;
                    }
                    
                    const contactClean = contact.replace(/\D/g, '');
                    if (contactClean.length < 10 || contactClean.length > 13) {
                        Swal.showValidationMessage('Please enter a valid contact number (10-13 digits)');
                        return false;
                    }
                    
                    const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
                    if (!emailRegex.test(email)) {
                        Swal.showValidationMessage('Please enter a valid email address');
                        return false;
                    }
                    
                    return {
                        originalCode: branchData.code,
                        branchName,
                        address,
                        contact: contactClean,
                        email,
                        manager,
                        status
                    };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    const formData = new FormData();
                    formData.append('action', 'edit');
                    formData.append('original_code', result.value.originalCode);
                    formData.append('branch_name', result.value.branchName);
                    formData.append('address', result.value.address);
                    formData.append('contact', result.value.contact);
                    formData.append('email', result.value.email);
                    formData.append('manager', result.value.manager);
                    formData.append('status', result.value.status);
                    
                    fetch(window.location.href, {
                        method: 'POST',
                        body: formData
                    })
                    .then(async response => {
                        const text = await response.text();
                        try {
                            return JSON.parse(text);
                        } catch (e) {
                            console.error('Invalid JSON:', text);
                            throw new Error('Server returned invalid response');
                        }
                    })
                    .then(data => {
                        if (data.success) {
                            showSuccess(data.message);
                        } else {
                            showError(data.message);
                        }
                    })
                    .catch(error => {
                        console.error('Error:', error);
                        showError('An error occurred while updating the branch. Please try again.');
                    });
                }
            });
        }

        // Delete Branch Modal
        function openDeleteModal(branchName, branchCode) {
            Swal.fire({
                title: 'Delete Branch',
                html: `
                    <div class="text-left">
                        <p class="text-gray-700 mb-4">Are you sure you want to delete this branch?</p>
                        <div class="bg-red-50 border border-red-200 rounded-lg p-4">
                            <p class="font-semibold text-red-800">${escapeHtml(branchName)}</p>
                            <p class="text-sm text-red-600">Code: ${branchCode}</p>
                        </div>
                        <p class="text-sm text-gray-500 mt-4">This action cannot be undone.</p>
                    </div>
                `,
                icon: 'warning',
                width: '450px',
                showCancelButton: true,
                confirmButtonText: 'Delete',
                confirmButtonColor: '#dc3545',
                cancelButtonColor: '#6b7280'
            }).then((result) => {
                if (result.isConfirmed) {
                    const formData = new FormData();
                    formData.append('action', 'delete');
                    formData.append('branch_code', branchCode);
                    
                    fetch(window.location.href, {
                        method: 'POST',
                        body: formData
                    })
                    .then(async response => {
                        const text = await response.text();
                        try {
                            return JSON.parse(text);
                        } catch (e) {
                            console.error('Invalid JSON:', text);
                            throw new Error('Server returned invalid response');
                        }
                    })
                    .then(data => {
                        if (data.success) {
                            showSuccess(data.message);
                        } else {
                            showError(data.message);
                        }
                    })
                    .catch(error => {
                        console.error('Error:', error);
                        showError('An error occurred while deleting the branch. Please try again.');
                    });
                }
            });
        }

        // Edit and Delete Button Event Listeners
        document.addEventListener('click', function(e) {
            if (e.target.classList.contains('edit-btn')) {
                e.preventDefault();
                const btn = e.target;
                const branchData = {
                    name: btn.dataset.branchName,
                    code: btn.dataset.branchCode,
                    address: btn.dataset.address,
                    contact: btn.dataset.contact,
                    email: btn.dataset.email || '',
                    manager: btn.dataset.manager,
                    status: btn.dataset.status
                };
                openEditModal(branchData);
            }
            
            if (e.target.classList.contains('delete-btn')) {
                e.preventDefault();
                const btn = e.target;
                const branchName = btn.dataset.branchName;
                const branchCode = btn.dataset.branchCode;
                openDeleteModal(branchName, branchCode);
            }
        });

        // Helper function to escape HTML
        function escapeHtml(str) {
            if (!str) return '';
            const div = document.createElement('div');
            div.textContent = str;
            return div.innerHTML;
        }

        // Initialize Leaflet Map with Branch Data
        let map;
        const branchesData = <?php echo json_encode($branches); ?>;
        let branchMarkers = {};

        // Geocode using Nominatim API
        async function geocodeAddress(address) {
            try {
                const response = await fetch(`https://nominatim.openstreetmap.org/search?format=json&q=${encodeURIComponent(address)}`);
                const data = await response.json();
                if (data && data.length > 0) {
                    return { lat: parseFloat(data[0].lat), lng: parseFloat(data[0].lon) };
                }
                return null;
            } catch (error) {
                console.error('Geocoding error:', error);
                return null;
            }
        }

        // Initialize map centered on Manila
        function initializeMap() {
            map = L.map('map').setView([14.5995, 120.9842], 11);
            
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
                maxZoom: 19
            }).addTo(map);

            loadBranchMarkers();
        }

        // Load and display branch markers
        async function loadBranchMarkers() {
            for (let i = 0; i < branchesData.length; i++) {
                const branch = branchesData[i];
                
                // Build address for geocoding using region, province, city, barangay
                const addressParts = [];
                if (branch.barangay_name) addressParts.push(branch.barangay_name);
                if (branch.city_name) addressParts.push(branch.city_name);
                if (branch.province_name) addressParts.push(branch.province_name);
                if (branch.region_name) addressParts.push(branch.region_name);
                
                const fullAddress = addressParts.join(', ') + ', Philippines';

                // Delay requests to avoid rate limiting
                await new Promise(resolve => setTimeout(resolve, 800));
                
                const coords = await geocodeAddress(fullAddress);
                if (coords) {
                    addBranchMarker(branch, coords);
                } else {
                    console.warn('Could not geocode:', branch.branch_name, fullAddress);
                }
            }
        }

        // Add marker to map
        function addBranchMarker(branch, coords) {
            const statusColors = {
                'active': { color: '#22c55e' },
                'pending': { color: '#eab308' },
                'inactive': { color: '#ef4444' }
            };
            
            const statusInfo = statusColors[branch.status] || statusColors['pending'];
            
            // Create circular marker icon (matching static UI style)
            const markerIcon = L.divIcon({
                className: 'custom-marker',
                html: `<div style="background-color: ${statusInfo.color}; width: 30px; height: 30px; border-radius: 50%; border: 3px solid white; box-shadow: 0 2px 8px rgba(0,0,0,0.3);"></div>`,
                iconSize: [30, 30],
                iconAnchor: [15, 15]
            });

            const marker = L.marker([coords.lat, coords.lng], { icon: markerIcon }).addTo(map);
            
            // Build popup content (matching static UI style)
            const popupContent = `
                <div style="font-family: 'Poppins', sans-serif; min-width: 200px;">
                    <h4 style="font-weight: 600; font-size: 14px; margin: 0 0 6px 0; color: #1c1e21;">${escapeHtml(branch.branch_name)}</h4>
                    <p style="font-size: 12px; color: #606770; margin: 4px 0;"><strong>Manager:</strong> ${escapeHtml(branch.manager_name)}</p>
                    <p style="font-size: 12px; color: #606770; margin: 4px 0;"><strong>Contact:</strong> ${escapeHtml(branch.contact_number)}</p>
                    <p style="font-size: 12px; color: #606770; margin: 4px 0;"><strong>Email:</strong> ${escapeHtml(branch.email)}</p>
                    <p style="font-size: 12px; color: #606770; margin: 4px 0;"><strong>Location:</strong> ${escapeHtml(branch.city_name + ', ' + branch.province_name)}</p>
                    <span style="display: inline-block; padding: 4px 8px; border-radius: 12px; font-size: 11px; font-weight: 600; background-color: ${statusInfo.color}; color: white; margin-top: 6px;">${branch.status.charAt(0).toUpperCase() + branch.status.slice(1)}</span>
                </div>
            `;
            
            marker.bindPopup(popupContent, {
                maxWidth: 250,
                className: 'branch-popup'
            });

            branchMarkers[branch.branch_code] = marker;
        }

        // Initialize map when document is ready
        document.addEventListener('DOMContentLoaded', function() {
            initializeMap();
        });
    </script>
</body>
</html>
