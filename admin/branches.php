<?php
session_start();
require_once '../config/connect.php';
require_once '../config/auth.php';

// Disable error display for AJAX requests to prevent HTML in JSON
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    // Suppress PHP errors/warnings for POST requests
    error_reporting(0);
    ini_set('display_errors', 0);
}

// Check if user is logged in and is admin
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['user_role'] !== 'admin') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
        exit();
    }
    header('Location: ../index.php');
    exit();
}

// Function to ensure branch expenses table exists
function ensureBranchExpensesTable($conn) {
    $sql = "CREATE TABLE IF NOT EXISTS branch_expenses (
        id INT AUTO_INCREMENT PRIMARY KEY,
        expense_id VARCHAR(20) NOT NULL UNIQUE,
        category VARCHAR(50) NOT NULL,
        employee_id INT DEFAULT NULL,
        description TEXT NOT NULL,
        amount DECIMAL(10,2) NOT NULL,
        expense_date DATE NOT NULL,
        branch_id VARCHAR(50) NOT NULL,
        receipt_path VARCHAR(255) DEFAULT NULL,
        remarks TEXT DEFAULT NULL,
        status ENUM('pending', 'approved', 'rejected') DEFAULT 'pending',
        created_by INT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        verified_by INT DEFAULT NULL,
        verified_at TIMESTAMP NULL,
        verification_notes TEXT DEFAULT NULL,
        INDEX idx_category (category),
        INDEX idx_date (expense_date),
        INDEX idx_branch (branch_id),
        INDEX idx_status (status),
        INDEX idx_employee (employee_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

    if ($conn->query($sql) !== true) {
        return false;
    }

    // Backward-compatible schema updates
    $conn->query("ALTER TABLE branch_expenses ADD COLUMN IF NOT EXISTS employee_id INT DEFAULT NULL AFTER category");
    $conn->query("ALTER TABLE branch_expenses ADD COLUMN IF NOT EXISTS branch_id VARCHAR(50) NOT NULL DEFAULT ''");
    $conn->query("ALTER TABLE branch_expenses ADD INDEX IF NOT EXISTS idx_employee (employee_id)");
    $conn->query("ALTER TABLE branch_expenses ADD INDEX IF NOT EXISTS idx_branch (branch_id)");
    return true;
}

// Ensure branch expenses table exists
ensureBranchExpensesTable($conn);

// Pagination variables
$itemsPerPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 10;
if ($itemsPerPage < 1 || $itemsPerPage > 100) $itemsPerPage = 10;
$currentPage = isset($_GET['page']) ? (int)$_GET['page'] : 1;
if ($currentPage < 1) $currentPage = 1;
$offset = ($currentPage - 1) * $itemsPerPage;

// Handle form submissions for add, edit, delete operations
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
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
                case 'toggle_cash_advance':
                    toggleCashAdvance();
                    break;
                default:
                    echo json_encode(['success' => false, 'message' => 'Invalid action']);
                    exit;
            }
        } else {
            echo json_encode(['success' => false, 'message' => 'No action specified']);
            exit;
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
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

function ensureBranchGeofenceColumns() {
    global $conn;
    
    // Check if columns exist first
    $checkLat = mysqli_query($conn, "SHOW COLUMNS FROM branches LIKE 'branch_latitude'");
    $checkLng = mysqli_query($conn, "SHOW COLUMNS FROM branches LIKE 'branch_longitude'");
    
    if (mysqli_num_rows($checkLat) == 0) {
        $sql = "ALTER TABLE branches ADD COLUMN branch_latitude DECIMAL(10,8) DEFAULT NULL";
        if (!mysqli_query($conn, $sql)) {
            return false;
        }
    }
    
    if (mysqli_num_rows($checkLng) == 0) {
        $sql = "ALTER TABLE branches ADD COLUMN branch_longitude DECIMAL(11,8) DEFAULT NULL";
        if (!mysqli_query($conn, $sql)) {
            return false;
        }
    }
    
    return true;
}

function ensureCashAdvanceColumn() {
    global $conn;
    
    // Check if cash_advance_allowed column exists
    $checkColumn = mysqli_query($conn, "SHOW COLUMNS FROM branches LIKE 'cash_advance_allowed'");
    
    if (mysqli_num_rows($checkColumn) == 0) {
        $sql = "ALTER TABLE branches ADD COLUMN cash_advance_allowed TINYINT(1) DEFAULT 1 COMMENT '1=allow cash advance, 0=disable cash advance'";
        if (!mysqli_query($conn, $sql)) {
            return false;
        }
    }
    
    return true;
}

// Add new branch
function addBranch() {
    global $conn;
    
    // Check if required fields are present
    $required_fields = ['branch_name', 'address', 'region', 'city', 'barangay', 'contact', 'manager'];
    foreach ($required_fields as $field) {
        if (!isset($_POST[$field]) || empty($_POST[$field])) {
            echo json_encode(['success' => false, 'message' => "Missing required field: $field"]);
            exit;
        }
    }
    // Province is optional for NCR (National Capital Region) - it has no provinces
    $province_code = isset($_POST['province']) ? mysqli_real_escape_string($conn, trim($_POST['province'])) : '';
    if (empty($province_code) && !empty($_POST['region'])) {
        $region_code_check = trim($_POST['region']);
        // If not NCR (region code doesn't start with '13'), province is required
        if (strpos($region_code_check, '13') !== 0) {
            echo json_encode(['success' => false, 'message' => "Missing required field: province"]);
            exit;
        }
    }
    
    $branch_name = mysqli_real_escape_string($conn, trim($_POST['branch_name']));
    $branch_code = generateBranchCode();
    $street_address = mysqli_real_escape_string($conn, trim($_POST['address']));
    $region_code = mysqli_real_escape_string($conn, trim($_POST['region']));
    $region_name = mysqli_real_escape_string($conn, trim($_POST['region_name'] ?? ''));
    // For NCR, province can be N/A
    if (empty($province_code)) {
        $province_code = 'N/A';
        $province_name = 'N/A';
    } else {
        $province_code = mysqli_real_escape_string($conn, trim($_POST['province']));
        $province_name = mysqli_real_escape_string($conn, trim($_POST['province_name'] ?? ''));
    }
    $city_code = mysqli_real_escape_string($conn, trim($_POST['city']));
    $city_name = mysqli_real_escape_string($conn, trim($_POST['city_name'] ?? ''));
    $barangay_code = mysqli_real_escape_string($conn, trim($_POST['barangay']));
    $barangay_name = mysqli_real_escape_string($conn, trim($_POST['barangay_name'] ?? ''));
    $branch_latitude = isset($_POST['location_latitude']) && $_POST['location_latitude'] !== '' ? (float) $_POST['location_latitude'] : null;
    $branch_longitude = isset($_POST['location_longitude']) && $_POST['location_longitude'] !== '' ? (float) $_POST['location_longitude'] : null;
    $contact_number = mysqli_real_escape_string($conn, trim($_POST['contact']));
    $email = mysqli_real_escape_string($conn, trim($_POST['email'] ?? ''));
    $manager_name = mysqli_real_escape_string($conn, trim($_POST['manager']));
    $status = mysqli_real_escape_string($conn, trim($_POST['status'] ?? 'pending'));
    
    // Validate contact number (allow various formats)
    $contact_clean = preg_replace('/[^0-9]/', '', $contact_number);
    if (strlen($contact_clean) < 10 || strlen($contact_clean) > 13) {
        echo json_encode(['success' => false, 'message' => 'Invalid contact number format']);
        exit;
    }

    if (!ensureBranchGeofenceColumns()) {
        echo json_encode(['success' => false, 'message' => 'Unable to prepare branch location columns.']);
        exit;
    }

    if ($branch_latitude === null || $branch_longitude === null) {
        echo json_encode(['success' => false, 'message' => 'Branch location is required. Use current location or enter an address that can be found on the map.']);
        exit;
    }
    
    $sql = "INSERT INTO branches (branch_code, branch_name, street_address, region_code, region_name, province_code, province_name, city_code, city_name, barangay_code, barangay_name, branch_latitude, branch_longitude, contact_number, email, manager_name, status) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    
    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        echo json_encode(['success' => false, 'message' => 'Database error: ' . mysqli_error($conn)]);
        exit;
    }
    
    mysqli_stmt_bind_param($stmt, "sssssssssssddssss", $branch_code, $branch_name, $street_address, $region_code, $region_name, $province_code, $province_name, $city_code, $city_name, $barangay_code, $barangay_name, $branch_latitude, $branch_longitude, $contact_number, $email, $manager_name, $status);
    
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
    $region_code = mysqli_real_escape_string($conn, trim($_POST['region'] ?? ''));
    $region_name = mysqli_real_escape_string($conn, trim($_POST['region_name'] ?? ''));
    $province_code = mysqli_real_escape_string($conn, trim($_POST['province'] ?? ''));
    $province_name = mysqli_real_escape_string($conn, trim($_POST['province_name'] ?? ''));
    $city_code = mysqli_real_escape_string($conn, trim($_POST['city'] ?? ''));
    $city_name = mysqli_real_escape_string($conn, trim($_POST['city_name'] ?? ''));
    $barangay_code = mysqli_real_escape_string($conn, trim($_POST['barangay'] ?? ''));
    $barangay_name = mysqli_real_escape_string($conn, trim($_POST['barangay_name'] ?? ''));
    $branch_latitude = isset($_POST['location_latitude']) && $_POST['location_latitude'] !== '' ? (float) $_POST['location_latitude'] : null;
    $branch_longitude = isset($_POST['location_longitude']) && $_POST['location_longitude'] !== '' ? (float) $_POST['location_longitude'] : null;
    $contact_number = mysqli_real_escape_string($conn, trim($_POST['contact'] ?? ''));
    $email = mysqli_real_escape_string($conn, trim($_POST['email'] ?? ''));
    $manager_name = mysqli_real_escape_string($conn, trim($_POST['manager'] ?? ''));
    $status = mysqli_real_escape_string($conn, trim($_POST['status'] ?? 'pending'));

    // For NCR, set province to N/A if empty (NCR has no provinces)
    if (empty($province_code) && strpos($region_code, '13') === 0) {
        $province_code = 'N/A';
        $province_name = 'N/A';
    }

    // Validate required fields
    if (empty($branch_name) || empty($street_address) || empty($region_code) || empty($city_code) || empty($barangay_code) || empty($contact_number) || empty($manager_name)) {
        echo json_encode(['success' => false, 'message' => 'All fields are required']);
        exit;
    }
    
    // Province is required except for NCR
    if (empty($province_code) && strpos($region_code, '13') !== 0) {
        echo json_encode(['success' => false, 'message' => 'Province is required']);
        exit;
    }

    // Validate contact number
    $contact_clean = preg_replace('/[^0-9]/', '', $contact_number);
    if (strlen($contact_clean) < 10 || strlen($contact_clean) > 13) {
        echo json_encode(['success' => false, 'message' => 'Invalid contact number format']);
        exit;
    }

    if (!ensureBranchGeofenceColumns()) {
        echo json_encode(['success' => false, 'message' => 'Unable to prepare branch location columns.']);
        exit;
    }

    $sql = "UPDATE branches SET branch_name = ?, street_address = ?, region_code = ?, region_name = ?, province_code = ?, province_name = ?, city_code = ?, city_name = ?, barangay_code = ?, barangay_name = ?, branch_latitude = ?, branch_longitude = ?, contact_number = ?, email = ?, manager_name = ?, status = ? WHERE branch_code = ?";

    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        echo json_encode(['success' => false, 'message' => 'Database error: ' . mysqli_error($conn)]);
        exit;
    }

    mysqli_stmt_bind_param($stmt, "ssssssssssddsssss", $branch_name, $street_address, $region_code, $region_name, $province_code, $province_name, $city_code, $city_name, $barangay_code, $barangay_name, $branch_latitude, $branch_longitude, $contact_number, $email, $manager_name, $status, $original_code);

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

// Toggle cash advance setting for branch
function toggleCashAdvance() {
    global $conn;
    
    if (!isset($_POST['branch_code']) || empty($_POST['branch_code'])) {
        echo json_encode(['success' => false, 'message' => 'Branch code is required']);
        exit;
    }
    
    if (!isset($_POST['allowed'])) {
        echo json_encode(['success' => false, 'message' => 'Allowed status is required']);
        exit;
    }
    
    $branch_code = mysqli_real_escape_string($conn, trim($_POST['branch_code']));
    $allowed = (int) $_POST['allowed'];
    
    // Validate allowed value
    if ($allowed !== 0 && $allowed !== 1) {
        echo json_encode(['success' => false, 'message' => 'Invalid allowed status']);
        exit;
    }
    
    // Ensure column exists
    if (!ensureCashAdvanceColumn()) {
        echo json_encode(['success' => false, 'message' => 'Unable to update cash advance setting']);
        exit;
    }
    
    $sql = "UPDATE branches SET cash_advance_allowed = ? WHERE branch_code = ?";
    $stmt = mysqli_prepare($conn, $sql);
    
    if (!$stmt) {
        echo json_encode(['success' => false, 'message' => 'Database error: ' . mysqli_error($conn)]);
        exit;
    }
    
    mysqli_stmt_bind_param($stmt, "is", $allowed, $branch_code);
    
    if (mysqli_stmt_execute($stmt)) {
        $affected = mysqli_stmt_affected_rows($stmt);
        if ($affected > 0) {
            $statusText = $allowed ? 'enabled' : 'disabled';
            echo json_encode(['success' => true, 'message' => "Cash advance {$statusText} successfully"]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Branch not found']);
        }
    } else {
        echo json_encode(['success' => false, 'message' => 'Error updating cash advance setting: ' . mysqli_error($conn)]);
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

    $branchRow = null;
    $branchStmt = mysqli_prepare($conn, "SELECT id FROM branches WHERE branch_code = ? LIMIT 1");
    if ($branchStmt) {
        mysqli_stmt_bind_param($branchStmt, 's', $branch_code);
        mysqli_stmt_execute($branchStmt);
        $branchResult = mysqli_stmt_get_result($branchStmt);
        $branchRow = $branchResult ? mysqli_fetch_assoc($branchResult) : null;
        mysqli_stmt_close($branchStmt);
    }

    if (!$branchRow) {
        echo json_encode(['success' => false, 'message' => 'Branch not found']);
        exit;
    }

    $branchId = (int) ($branchRow['id'] ?? 0);
    
    // Check if branch has any related records
    // Note: inventory_items table uses branch_id
    $check_sql = "SELECT COUNT(*) as count FROM inventory_items WHERE branch_id = ?";
    $check_stmt = mysqli_prepare($conn, $check_sql);
    if ($check_stmt) {
        mysqli_stmt_bind_param($check_stmt, "i", $branchId);
        mysqli_stmt_execute($check_stmt);
        $result = mysqli_stmt_get_result($check_stmt);
        $count = (int) (mysqli_fetch_assoc($result)['count'] ?? 0);
        mysqli_stmt_close($check_stmt);
        
        if ($count > 0) {
            echo json_encode(['success' => false, 'message' => 'Cannot delete branch with existing inventory items. Please reassign or delete items first.']);
            exit;
        }
    }

    // Check related records that reference branches.id
    $dependencies = [
        'users' => 0,
        'attendance' => 0,
        'branch_expenses' => 0,
    ];

    $userStmt = mysqli_prepare($conn, "SELECT COUNT(*) AS count FROM users WHERE branch_id = ?");
    if ($userStmt) {
        mysqli_stmt_bind_param($userStmt, 'i', $branchId);
        mysqli_stmt_execute($userStmt);
        $res = mysqli_stmt_get_result($userStmt);
        $dependencies['users'] = (int) (mysqli_fetch_assoc($res)['count'] ?? 0);
        mysqli_stmt_close($userStmt);
    }

    $attendanceStmt = mysqli_prepare($conn, "SELECT COUNT(*) AS count FROM attendance WHERE time_in_branch_id = ? OR time_out_branch_id = ?");
    if ($attendanceStmt) {
        mysqli_stmt_bind_param($attendanceStmt, 'ii', $branchId, $branchId);
        mysqli_stmt_execute($attendanceStmt);
        $res = mysqli_stmt_get_result($attendanceStmt);
        $dependencies['attendance'] = (int) (mysqli_fetch_assoc($res)['count'] ?? 0);
        mysqli_stmt_close($attendanceStmt);
    }

    // branch_expenses stores branch_id as VARCHAR in this project; compare using numeric id as string
    $branchExpenseStmt = mysqli_prepare($conn, "SELECT COUNT(*) AS count FROM branch_expenses WHERE branch_id = ?");
    if ($branchExpenseStmt) {
        $branchIdString = (string) $branchId;
        mysqli_stmt_bind_param($branchExpenseStmt, 's', $branchIdString);
        mysqli_stmt_execute($branchExpenseStmt);
        $res = mysqli_stmt_get_result($branchExpenseStmt);
        $dependencies['branch_expenses'] = (int) (mysqli_fetch_assoc($res)['count'] ?? 0);
        mysqli_stmt_close($branchExpenseStmt);
    }

    $totalDeps = $dependencies['users'] + $dependencies['attendance'] + $dependencies['branch_expenses'];
    if ($totalDeps > 0) {
        $parts = [];
        if ($dependencies['users'] > 0) $parts[] = $dependencies['users'] . ' employee(s) assigned';
        if ($dependencies['attendance'] > 0) $parts[] = $dependencies['attendance'] . ' attendance record(s)';
        if ($dependencies['branch_expenses'] > 0) $parts[] = $dependencies['branch_expenses'] . ' branch expense(s)';

        echo json_encode([
            'success' => false,
            'message' => 'Cannot delete branch because it is still being used: ' . implode(', ', $parts) . '. Please reassign/move these records first.'
        ]);
        exit;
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

// Only try to ensure columns if we're not in a POST request
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ensureBranchGeofenceColumns();
    ensureCashAdvanceColumn();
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
                    <h1 class="text-xl font-bold text-gray-800">Branches</h1>
                </div>
                <div class="flex items-center space-x-2 lg:space-x-4 flex-shrink-0">
                    <div class="relative">
                        <button class="flex items-center space-x-2 lg:space-x-3 p-2 rounded-lg hover:bg-gray-100 transition-colors">
                            <div class="w-9 h-9 lg:w-10 lg:h-10 bg-primary rounded-full flex items-center justify-center text-white font-semibold text-sm lg:text-base flex-shrink-0">
                                <?php echo strtoupper(substr($_SESSION['user_name'] ?? ($_SESSION['user_first_name'] ?? 'U'), 0, 1)); ?>
                            </div>
                            <span class="text-sm font-medium text-gray-700 hidden lg:block"><?php echo $_SESSION['user_name'] ?? ($_SESSION['user_first_name'] ?? 'User'); ?></span>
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
                                    <th class="px-4 py-2.5 text-center text-xs font-medium text-gray-500 uppercase tracking-wider">Cash Advance</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                </tr>
                            </thead>
                            <tbody id="branchesTableBody" class="divide-y divide-gray-100">
                                <?php if (empty($branches)): ?>
                                    <tr>
                                        <td colspan="8" class="px-4 py-8 text-center text-gray-500">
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
                                            <td class="px-4 py-3 whitespace-nowrap text-center">
                                                <button class="cash-advance-toggle relative inline-flex h-6 w-11 items-center rounded-full transition-colors focus:outline-none focus:ring-2 focus:ring-primary/30 focus:ring-offset-2"
                                                        data-branch-code="<?php echo htmlspecialchars($branch['branch_code']); ?>"
                                                        data-current-status="<?php echo (int)($branch['cash_advance_allowed'] ?? 1); ?>"
                                                        style="background-color: <?php echo ($branch['cash_advance_allowed'] ?? 1) ? '#10b981' : '#ef4444'; ?>;">
                                                    <span class="inline-block h-4 w-4 transform rounded-full bg-white transition-transform translate-x-1"
                                                          style="transform: translateX(<?php echo ($branch['cash_advance_allowed'] ?? 1) ? '1.25rem' : '0.25rem'; ?>);"></span>
                                                </button>
                                                <span class="ml-2 text-xs text-gray-500"><?php echo ($branch['cash_advance_allowed'] ?? 1) ? 'Allowed' : 'Blocked'; ?></span>
                                            </td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm">
                                                <button class="text-primary hover:text-primaryHover font-medium mr-3 edit-btn"
                                                        data-branch-name="<?php echo htmlspecialchars($branch['branch_name']); ?>"
                                                        data-branch-code="<?php echo htmlspecialchars($branch['branch_code']); ?>"
                                                        data-address="<?php echo htmlspecialchars($branch['street_address']); ?>"
                                                        data-region-code="<?php echo htmlspecialchars($branch['region_code'] ?? ''); ?>"
                                                        data-region-name="<?php echo htmlspecialchars($branch['region_name'] ?? ''); ?>"
                                                        data-province-code="<?php echo htmlspecialchars($branch['province_code'] ?? ''); ?>"
                                                        data-province-name="<?php echo htmlspecialchars($branch['province_name'] ?? ''); ?>"
                                                        data-city-code="<?php echo htmlspecialchars($branch['city_code'] ?? ''); ?>"
                                                        data-city-name="<?php echo htmlspecialchars($branch['city_name'] ?? ''); ?>"
                                                        data-barangay-code="<?php echo htmlspecialchars($branch['barangay_code'] ?? ''); ?>"
                                                        data-barangay-name="<?php echo htmlspecialchars($branch['barangay_name'] ?? ''); ?>"
                                                        data-branch-latitude="<?php echo htmlspecialchars($branch['branch_latitude']); ?>"
                                                        data-branch-longitude="<?php echo htmlspecialchars($branch['branch_longitude']); ?>"
                                                        data-contact="<?php echo htmlspecialchars($branch['contact_number']); ?>"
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

        // Cash advance toggle functionality
        document.addEventListener('click', function(e) {
            if (e.target.classList.contains('cash-advance-toggle') || e.target.closest('.cash-advance-toggle')) {
                const toggle = e.target.classList.contains('cash-advance-toggle') ? e.target : e.target.closest('.cash-advance-toggle');
                const branchCode = toggle.dataset.branchCode;
                const currentStatus = parseInt(toggle.dataset.currentStatus);
                const newStatus = currentStatus === 1 ? 0 : 1;
                
                // Show confirmation dialog
                const actionText = newStatus === 1 ? 'enable' : 'disable';
                Swal.fire({
                    title: `${actionText.charAt(0).toUpperCase() + actionText.slice(1)} Cash Advance?`,
                    text: `Are you sure you want to ${actionText} cash advance for this branch?`,
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonColor: newStatus === 1 ? '#10b981' : '#ef4444',
                    cancelButtonColor: '#6b7280',
                    confirmButtonText: newStatus === 1 ? 'Enable' : 'Disable',
                    cancelButtonText: 'Cancel',
                    customClass: {
                        popup: 'rounded-2xl',
                        confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                        cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                    }
                }).then((result) => {
                    if (result.isConfirmed) {
                        // Send AJAX request to update
                        const formData = new FormData();
                        formData.append('action', 'toggle_cash_advance');
                        formData.append('branch_code', branchCode);
                        formData.append('allowed', newStatus);
                        
                        fetch(window.location.href, {
                            method: 'POST',
                            body: formData
                        })
                        .then(response => response.json())
                        .then(data => {
                            if (data.success) {
                                // Update toggle UI
                                toggle.dataset.currentStatus = newStatus;
                                toggle.style.backgroundColor = newStatus === 1 ? '#10b981' : '#ef4444';
                                const toggleSpan = toggle.querySelector('span');
                                toggleSpan.style.transform = `translateX(${newStatus === 1 ? '1.25rem' : '0.25rem'})`;
                                
                                // Update status text
                                const statusText = toggle.nextElementSibling;
                                if (statusText) {
                                    statusText.textContent = newStatus === 1 ? 'Allowed' : 'Blocked';
                                }
                                
                                // Show success message
                                Swal.fire({
                                    icon: 'success',
                                    title: 'Success',
                                    text: data.message,
                                    confirmButtonColor: '#1877f2',
                                    customClass: {
                                        popup: 'rounded-2xl',
                                        confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                                    },
                                    timer: 2000,
                                    timerProgressBar: true
                                });
                            } else {
                                Swal.fire({
                                    icon: 'error',
                                    title: 'Error',
                                    text: data.message,
                                    confirmButtonColor: '#ef4444',
                                    customClass: {
                                        popup: 'rounded-2xl',
                                        confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                                    }
                                });
                            }
                        })
                        .catch(error => {
                            console.error('Error:', error);
                            Swal.fire({
                                icon: 'error',
                                title: 'Error',
                                text: 'Failed to update cash advance setting',
                                confirmButtonColor: '#ef4444',
                                customClass: {
                                    popup: 'rounded-2xl',
                                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                                }
                            });
                        });
                    }
                });
            }
        });

        const psgcCache = new Map();
        const reverseGeocodeCache = new Map();

        async function fetchJsonCached(url) {
            if (!psgcCache.has(url)) {
                psgcCache.set(url, fetch(url).then((response) => {
                    if (!response.ok) {
                        throw new Error(`Request failed: ${url}`);
                    }

                    return response.json();
                }));
            }

            return psgcCache.get(url);
        }

        function normalizeLocationText(value) {
            return String(value || '')
                .toLowerCase()
                .replace(/\(.*?\)/g, ' ')
                .replace(/\b(city|municipality|province|region|barangay|of|the)\b/g, ' ')
                .replace(/[^a-z0-9]+/g, ' ')
                .replace(/\s+/g, ' ')
                .trim();
        }

        function ensureHiddenInputValue(parentElement, inputId, value) {
            if (!parentElement) {
                return;
            }

            let hiddenInput = document.getElementById(inputId);
            if (!hiddenInput) {
                hiddenInput = document.createElement('input');
                hiddenInput.type = 'hidden';
                hiddenInput.id = inputId;
                parentElement.appendChild(hiddenInput);
            }

            hiddenInput.value = value || '';
        }

        function findOptionByName(selectElement, expectedName) {
            if (!selectElement || !expectedName) {
                return null;
            }

            const normalizedExpected = normalizeLocationText(expectedName);
            if (!normalizedExpected) {
                return null;
            }

            return Array.from(selectElement.options).find((option) => {
                const optionName = option.getAttribute('data-name') || option.textContent || '';
                const normalizedOption = normalizeLocationText(optionName);

                return normalizedOption === normalizedExpected
                    || normalizedOption.includes(normalizedExpected)
                    || normalizedExpected.includes(normalizedOption);
            }) || null;
        }

        async function autoSelectDetectedLocation(reverse) {
            const regionSelect = document.getElementById('region');
            const provinceSelect = document.getElementById('province');
            const citySelect = document.getElementById('city');
            const barangaySelect = document.getElementById('barangay');

            if (!regionSelect || !provinceSelect || !citySelect || !barangaySelect || !reverse) {
                return {
                    matchedRegion: false,
                    matchedProvince: false,
                    matchedCity: false,
                    matchedBarangay: false
                };
            }

            let matchedRegion = false;
            let matchedProvince = false;
            let matchedCity = false;
            let matchedBarangay = false;

            await loadRegions();
            const regionOption = findOptionByName(regionSelect, reverse.regionName);
            if (regionOption) {
                regionSelect.value = regionOption.value;
                ensureHiddenInputValue(regionSelect.parentElement, 'region_name', regionOption.getAttribute('data-name') || regionOption.textContent);
                matchedRegion = true;
                await loadProvinces(regionOption.value);
            }

            const provinceOption = findOptionByName(provinceSelect, reverse.provinceName);
            if (provinceOption) {
                provinceSelect.value = provinceOption.value;
                ensureHiddenInputValue(provinceSelect.parentElement, 'province_name', provinceOption.getAttribute('data-name') || provinceOption.textContent);
                matchedProvince = true;
                await loadCities(provinceOption.value);
            }

            const cityOption = findOptionByName(citySelect, reverse.cityName);
            if (cityOption) {
                citySelect.value = cityOption.value;
                ensureHiddenInputValue(citySelect.parentElement, 'city_name', cityOption.getAttribute('data-name') || cityOption.textContent);
                matchedCity = true;
                await loadBarangays(cityOption.value);
            }

            const barangayOption = findOptionByName(barangaySelect, reverse.barangayName);
            if (barangayOption) {
                barangaySelect.value = barangayOption.value;
                ensureHiddenInputValue(barangaySelect.parentElement, 'barangay_name', barangayOption.getAttribute('data-name') || barangayOption.textContent);
                matchedBarangay = true;
            }

            return { matchedRegion, matchedProvince, matchedCity, matchedBarangay };
        }

        async function requestCurrentPosition(options) {
            if (!navigator.geolocation) {
                return null;
            }

            return new Promise((resolve) => {
                navigator.geolocation.getCurrentPosition(
                    (position) => resolve({
                        lat: Number(position.coords.latitude),
                        lng: Number(position.coords.longitude),
                        accuracy: Number(position.coords.accuracy) || null
                    }),
                    () => resolve(null),
                    options
                );
            });
        }

        // SLPC API Functions
        async function loadRegions() {
            const regionSelect = document.getElementById('region');
            if (!regionSelect) return;
            
            regionSelect.innerHTML = '<option value="">Loading regions...</option>';
            
            try {
                const data = await fetchJsonCached('https://psgc.gitlab.io/api/regions/');
                
                regionSelect.innerHTML = '<option value="">Select Region</option>';
                data.forEach(region => {
                    const option = document.createElement('option');
                    option.value = region.code;
                    option.textContent = region.name;
                    option.setAttribute('data-name', region.name);
                    regionSelect.appendChild(option);
                });
                return data;
            } catch (error) {
                console.error('Error loading regions:', error);
                regionSelect.innerHTML = '<option value="">Error loading regions</option>';
                return [];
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
            
            // Check if NCR (National Capital Region) - code starts with '13'
            if (regionCode.startsWith('13')) {
                provinceSelect.innerHTML = '<option value="N/A">N/A (NCR has no provinces)</option>';
                provinceSelect.disabled = true;
                // Set hidden province name
                let hiddenProvinceName = document.getElementById('province_name');
                if (!hiddenProvinceName) {
                    hiddenProvinceName = document.createElement('input');
                    hiddenProvinceName.type = 'hidden';
                    hiddenProvinceName.id = 'province_name';
                    provinceSelect.parentElement.appendChild(hiddenProvinceName);
                }
                hiddenProvinceName.value = 'N/A';
                // Load cities directly from region for NCR
                await loadCitiesFromRegion(regionCode);
                return [];
            }
            
            provinceSelect.innerHTML = '<option value="">Loading provinces...</option>';
            provinceSelect.disabled = false;
            
            try {
                const data = await fetchJsonCached(`https://psgc.gitlab.io/api/regions/${regionCode}/provinces/`);
                
                provinceSelect.innerHTML = '<option value="">Select Province</option>';
                data.forEach(province => {
                    const option = document.createElement('option');
                    option.value = province.code;
                    option.textContent = province.name;
                    option.setAttribute('data-name', province.name);
                    provinceSelect.appendChild(option);
                });
                return data;
            } catch (error) {
                console.error('Error loading provinces:', error);
                provinceSelect.innerHTML = '<option value="">Error loading provinces</option>';
                return [];
            }
        }

        async function loadCitiesFromRegion(regionCode) {
            const citySelect = document.getElementById('city');
            const barangaySelect = document.getElementById('barangay');
            
            if (!citySelect) return;
            
            citySelect.innerHTML = '<option value="">Select City</option>';
            if (barangaySelect) barangaySelect.innerHTML = '<option value="">Select Barangay</option>';
            
            citySelect.disabled = true;
            if (barangaySelect) barangaySelect.disabled = true;
            
            if (!regionCode) return;
            
            citySelect.innerHTML = '<option value="">Loading cities...</option>';
            citySelect.disabled = false;
            
            try {
                const data = await fetchJsonCached(`https://psgc.gitlab.io/api/regions/${regionCode}/cities-municipalities/`);
                
                citySelect.innerHTML = '<option value="">Select City</option>';
                data.forEach(city => {
                    const option = document.createElement('option');
                    option.value = city.code;
                    option.textContent = city.name;
                    option.setAttribute('data-name', city.name);
                    citySelect.appendChild(option);
                });
                return data;
            } catch (error) {
                console.error('Error loading cities from region:', error);
                citySelect.innerHTML = '<option value="">Error loading cities</option>';
                return [];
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
                const data = await fetchJsonCached(`https://psgc.gitlab.io/api/provinces/${provinceCode}/cities-municipalities/`);
                
                citySelect.innerHTML = '<option value="">Select City</option>';
                data.forEach(city => {
                    const option = document.createElement('option');
                    option.value = city.code;
                    option.textContent = city.name;
                    option.setAttribute('data-name', city.name);
                    citySelect.appendChild(option);
                });
                return data;
            } catch (error) {
                console.error('Error loading cities:', error);
                citySelect.innerHTML = '<option value="">Error loading cities</option>';
                return [];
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
                const data = await fetchJsonCached(`https://psgc.gitlab.io/api/cities-municipalities/${cityCode}/barangays/`);
                
                barangaySelect.innerHTML = '<option value="">Select Barangay</option>';
                data.forEach(barangay => {
                    const option = document.createElement('option');
                    option.value = barangay.code;
                    option.textContent = barangay.name;
                    option.setAttribute('data-name', barangay.name);
                    barangaySelect.appendChild(option);
                });
                return data;
            } catch (error) {
                console.error('Error loading barangays:', error);
                barangaySelect.innerHTML = '<option value="">Error loading barangays</option>';
                return [];
            }
        }

        // Helper functions for Edit Modal location dropdowns
        async function loadRegionsForEdit() {
            const regionSelect = document.getElementById('edit_region');
            if (!regionSelect) return;

            regionSelect.innerHTML = '<option value="">Loading regions...</option>';

            try {
                const data = await fetchJsonCached('https://psgc.gitlab.io/api/regions/');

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

        async function loadProvincesForEdit(regionCode) {
            const provinceSelect = document.getElementById('edit_province');
            const citySelect = document.getElementById('edit_city');
            const barangaySelect = document.getElementById('edit_barangay');

            if (!provinceSelect) return;

            provinceSelect.innerHTML = '<option value="">Select Province</option>';
            if (citySelect) citySelect.innerHTML = '<option value="">Select City</option>';
            if (barangaySelect) barangaySelect.innerHTML = '<option value="">Select Barangay</option>';

            if (!regionCode) return;

            // Check if NCR (National Capital Region) - code starts with '13'
            if (regionCode.startsWith('13')) {
                provinceSelect.innerHTML = '<option value="N/A">N/A (NCR has no provinces)</option>';
                provinceSelect.disabled = true;
                // Set hidden province name
                let hiddenProvinceName = document.getElementById('edit_province_name');
                if (!hiddenProvinceName) {
                    hiddenProvinceName = document.createElement('input');
                    hiddenProvinceName.type = 'hidden';
                    hiddenProvinceName.id = 'edit_province_name';
                    provinceSelect.parentElement.appendChild(hiddenProvinceName);
                }
                hiddenProvinceName.value = 'N/A';
                // Load cities directly from region for NCR
                await loadCitiesForEditFromRegion(regionCode);
                return;
            }

            provinceSelect.innerHTML = '<option value="">Loading provinces...</option>';
            provinceSelect.disabled = false;

            try {
                const data = await fetchJsonCached(`https://psgc.gitlab.io/api/regions/${regionCode}/provinces/`);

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

        async function loadCitiesForEditFromRegion(regionCode) {
            const citySelect = document.getElementById('edit_city');
            const barangaySelect = document.getElementById('edit_barangay');

            if (!citySelect) return;

            citySelect.innerHTML = '<option value="">Select City</option>';
            if (barangaySelect) barangaySelect.innerHTML = '<option value="">Select Barangay</option>';

            if (!regionCode) return;

            citySelect.innerHTML = '<option value="">Loading cities...</option>';

            try {
                const data = await fetchJsonCached(`https://psgc.gitlab.io/api/regions/${regionCode}/cities-municipalities/`);

                citySelect.innerHTML = '<option value="">Select City</option>';
                data.forEach(city => {
                    const option = document.createElement('option');
                    option.value = city.code;
                    option.textContent = city.name;
                    option.setAttribute('data-name', city.name);
                    citySelect.appendChild(option);
                });
            } catch (error) {
                console.error('Error loading cities from region:', error);
                citySelect.innerHTML = '<option value="">Error loading cities</option>';
            }
        }

        async function loadCitiesForEdit(provinceCode) {
            const citySelect = document.getElementById('edit_city');
            const barangaySelect = document.getElementById('edit_barangay');

            if (!citySelect) return;

            citySelect.innerHTML = '<option value="">Select City</option>';
            if (barangaySelect) barangaySelect.innerHTML = '<option value="">Select Barangay</option>';

            if (!provinceCode) return;

            citySelect.innerHTML = '<option value="">Loading cities...</option>';

            try {
                const data = await fetchJsonCached(`https://psgc.gitlab.io/api/provinces/${provinceCode}/cities-municipalities/`);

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

        async function loadBarangaysForEdit(cityCode) {
            const barangaySelect = document.getElementById('edit_barangay');

            if (!barangaySelect) return;

            barangaySelect.innerHTML = '<option value="">Select Barangay</option>';

            if (!cityCode) return;

            barangaySelect.innerHTML = '<option value="">Loading barangays...</option>';

            try {
                const data = await fetchJsonCached(`https://psgc.gitlab.io/api/cities-municipalities/${cityCode}/barangays/`);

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

        async function autoSelectLocationForEdit(reverse) {
            const regionSelect = document.getElementById('edit_region');
            const provinceSelect = document.getElementById('edit_province');
            const citySelect = document.getElementById('edit_city');
            const barangaySelect = document.getElementById('edit_barangay');

            if (!regionSelect || !provinceSelect || !citySelect || !barangaySelect) return;

            // First, ensure regions are loaded
            await loadRegionsForEdit();

            // Try to find and select matching region by name
            const regionNameLower = reverse.regionName?.toLowerCase();
            if (regionNameLower) {
                const regionOptions = Array.from(regionSelect.options);
                const matchedRegion = regionOptions.find(opt =>
                    opt.textContent.toLowerCase().includes(regionNameLower) ||
                    regionNameLower.includes(opt.textContent.toLowerCase())
                );
                if (matchedRegion) {
                    regionSelect.value = matchedRegion.value;
                    // Update hidden region name
                    let hiddenRegionName = document.getElementById('edit_region_name');
                    if (!hiddenRegionName) {
                        hiddenRegionName = document.createElement('input');
                        hiddenRegionName.type = 'hidden';
                        hiddenRegionName.id = 'edit_region_name';
                        regionSelect.parentElement.appendChild(hiddenRegionName);
                    }
                    hiddenRegionName.value = matchedRegion.getAttribute('data-name') || '';
                    await loadProvincesForEdit(matchedRegion.value);
                }
            }

            // Try to find and select matching province
            const provinceNameLower = reverse.provinceName?.toLowerCase();
            if (provinceNameLower && provinceSelect.options.length > 1) {
                const provinceOptions = Array.from(provinceSelect.options);
                const matchedProvince = provinceOptions.find(opt =>
                    opt.textContent.toLowerCase().includes(provinceNameLower) ||
                    provinceNameLower.includes(opt.textContent.toLowerCase())
                );
                if (matchedProvince) {
                    provinceSelect.value = matchedProvince.value;
                    let hiddenProvinceName = document.getElementById('edit_province_name');
                    if (!hiddenProvinceName) {
                        hiddenProvinceName = document.createElement('input');
                        hiddenProvinceName.type = 'hidden';
                        hiddenProvinceName.id = 'edit_province_name';
                        provinceSelect.parentElement.appendChild(hiddenProvinceName);
                    }
                    hiddenProvinceName.value = matchedProvince.getAttribute('data-name') || '';
                    await loadCitiesForEdit(matchedProvince.value);
                }
            }

            // Try to find and select matching city
            const cityNameLower = reverse.cityName?.toLowerCase();
            if (cityNameLower && citySelect.options.length > 1) {
                const cityOptions = Array.from(citySelect.options);
                const matchedCity = cityOptions.find(opt =>
                    opt.textContent.toLowerCase().includes(cityNameLower) ||
                    cityNameLower.includes(opt.textContent.toLowerCase())
                );
                if (matchedCity) {
                    citySelect.value = matchedCity.value;
                    let hiddenCityName = document.getElementById('edit_city_name');
                    if (!hiddenCityName) {
                        hiddenCityName = document.createElement('input');
                        hiddenCityName.type = 'hidden';
                        hiddenCityName.id = 'edit_city_name';
                        citySelect.parentElement.appendChild(hiddenCityName);
                    }
                    hiddenCityName.value = matchedCity.getAttribute('data-name') || '';
                    await loadBarangaysForEdit(matchedCity.value);
                }
            }

            // Try to find and select matching barangay
            const barangayNameLower = reverse.barangayName?.toLowerCase();
            if (barangayNameLower && barangaySelect.options.length > 1) {
                const barangayOptions = Array.from(barangaySelect.options);
                const matchedBarangay = barangayOptions.find(opt =>
                    opt.textContent.toLowerCase().includes(barangayNameLower) ||
                    barangayNameLower.includes(opt.textContent.toLowerCase())
                );
                if (matchedBarangay) {
                    barangaySelect.value = matchedBarangay.value;
                    let hiddenBarangayName = document.getElementById('edit_barangay_name');
                    if (!hiddenBarangayName) {
                        hiddenBarangayName = document.createElement('input');
                        hiddenBarangayName.type = 'hidden';
                        hiddenBarangayName.id = 'edit_barangay_name';
                        barangaySelect.parentElement.appendChild(hiddenBarangayName);
                    }
                    hiddenBarangayName.value = matchedBarangay.getAttribute('data-name') || '';
                }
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
        function showSuccess(message) {
            Swal.fire({
                title: 'Success!',
                text: message,
                icon: 'success',
                confirmButtonColor: '#1877f2'
            }).then(() => {
                // Reload the page to reflect changes
                setTimeout(() => {
                    window.location.reload();
                }, 500);
            });
        }

        function buildGeocodeDisplayLabel(result) {
            if (!result) {
                return '';
            }

            const address = result.address || {};
            const streetName = address.road || address.pedestrian || address.residential || address.footway || address.path || address.cycleway || address.service || '';
            const houseNumber = address.house_number || '';
            const buildingName = address.building || address.amenity || '';
            const streetLabel = [houseNumber, streetName, buildingName].filter(Boolean).join(' ').trim();

            if (streetLabel) {
                return streetLabel;
            }

            const areaLabel = [
                address.suburb || address.neighbourhood || address.quarter || address.village || address.hamlet || address.barangay,
                address.city || address.town || address.municipality,
                address.state || address.province,
                address.region
            ].filter(Boolean).join(', ');

            return areaLabel || result.display_name || '';
        }

        async function getCurrentDeviceLocation() {
            if (!navigator.geolocation) {
                return null;
            }

            const quickReading = await requestCurrentPosition({
                enableHighAccuracy: false,
                timeout: 3500,
                maximumAge: 300000
            });

            if (quickReading) {
                return quickReading;
            }

            return requestCurrentPosition({
                enableHighAccuracy: true,
                timeout: 8000,
                maximumAge: 30000
            });
        }

        async function reverseGeocodeCoordinates(lat, lng) {
            try {
                const cacheKey = `${Number(lat).toFixed(5)},${Number(lng).toFixed(5)}`;
                if (reverseGeocodeCache.has(cacheKey)) {
                    return reverseGeocodeCache.get(cacheKey);
                }

                const response = await fetch(`https://nominatim.openstreetmap.org/reverse?format=jsonv2&lat=${encodeURIComponent(lat)}&lon=${encodeURIComponent(lng)}&zoom=18&addressdetails=1`);
                if (!response.ok) {
                    return null;
                }

                const data = await response.json();
                const address = data.address || {};
                const streetParts = [
                    address.house_number,
                    address.road || address.pedestrian || address.residential || address.footway || address.path || address.cycleway || address.service
                ].filter(Boolean);

                const reverseResult = {
                    fullAddress: data.display_name || '',
                    streetAddress: streetParts.join(' ').trim(),
                    barangayName: address.suburb || address.neighbourhood || address.quarter || address.village || address.hamlet || address.city_district || '',
                    cityName: address.city || address.town || address.municipality || address.county || '',
                    provinceName: address.state || address.province || '',
                    regionName: address.region || address.state_district || ''
                };
                reverseGeocodeCache.set(cacheKey, reverseResult);
                return reverseResult;
            } catch (error) {
                console.error('Reverse geocoding error:', error);
                return null;
            }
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
                            <div class="mt-2 flex flex-wrap gap-2">
                                <button type="button" id="useCurrentLocationBtn" class="px-3 py-2 bg-emerald-600 text-white rounded-lg text-xs font-medium hover:bg-emerald-700 transition-colors">Use Current Location</button>
                                <span id="currentLocationStatus" class="text-xs text-gray-500 self-center">Capture this branch directly from your device GPS.</span>
                            </div>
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
                    const useCurrentLocationBtn = document.getElementById('useCurrentLocationBtn');
                    const currentLocationStatus = document.getElementById('currentLocationStatus');
                    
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
                        provinceSelect.addEventListener('change', async function() {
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
                            // If NCR (province value is N/A), load cities from region instead
                            if (this.value === 'N/A') {
                                const regionCode = document.getElementById('region')?.value;
                                if (regionCode) {
                                    await loadCitiesFromRegion(regionCode);
                                }
                            } else {
                                await loadCities(this.value);
                            }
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

                    if (useCurrentLocationBtn) {
                        useCurrentLocationBtn.addEventListener('click', async () => {
                            useCurrentLocationBtn.disabled = true;
                            if (currentLocationStatus) {
                                currentLocationStatus.textContent = 'Detecting your current location...';
                            }

                            const location = await getCurrentDeviceLocation();
                            if (!location) {
                                if (currentLocationStatus) {
                                    currentLocationStatus.textContent = 'Could not read your current location.';
                                }
                                useCurrentLocationBtn.disabled = false;
                                Swal.fire('Location Unavailable', 'Please allow location access and try again.', 'warning');
                                return;
                            }

                            const reverse = await reverseGeocodeCoordinates(location.lat, location.lng);
                            if (!reverse) {
                                if (currentLocationStatus) {
                                    currentLocationStatus.textContent = 'Location found, but address lookup failed.';
                                }
                                useCurrentLocationBtn.disabled = false;
                                Swal.fire('Address Lookup Failed', 'We got the GPS point, but could not resolve the branch address details.', 'warning');
                                return;
                            }

                            const addressInput = document.getElementById('address');
                            if (addressInput) {
                                addressInput.value = reverse.streetAddress || reverse.fullAddress || '';
                            }

                            const matchedLocation = await autoSelectDetectedLocation(reverse);

                            let hiddenLocationLatitude = document.getElementById('location_latitude');
                            if (!hiddenLocationLatitude) {
                                hiddenLocationLatitude = document.createElement('input');
                                hiddenLocationLatitude.type = 'hidden';
                                hiddenLocationLatitude.id = 'location_latitude';
                                document.getElementById('branchForm')?.appendChild(hiddenLocationLatitude);
                            }
                            hiddenLocationLatitude.value = String(location.lat);

                            let hiddenLocationLongitude = document.getElementById('location_longitude');
                            if (!hiddenLocationLongitude) {
                                hiddenLocationLongitude = document.createElement('input');
                                hiddenLocationLongitude.type = 'hidden';
                                hiddenLocationLongitude.id = 'location_longitude';
                                document.getElementById('branchForm')?.appendChild(hiddenLocationLongitude);
                            }
                            hiddenLocationLongitude.value = String(location.lng);

                            if (currentLocationStatus) {
                                const locationSummary = [reverse.barangayName, reverse.cityName, reverse.provinceName].filter(Boolean).join(', ');
                                const accuracyText = location.accuracy ? ` Accuracy about ${Math.round(location.accuracy)} m.` : '';
                                const autoFillText = matchedLocation.matchedBarangay
                                    ? ' Region, province, city, and barangay were auto-filled.'
                                    : matchedLocation.matchedCity
                                        ? ' Region, province, and city were auto-filled. Please confirm barangay.'
                                        : matchedLocation.matchedRegion
                                            ? ' Part of the address was auto-filled. Please review the remaining fields.'
                                            : ' Please review the detected address before saving.';
                                currentLocationStatus.textContent = `Current location saved.${accuracyText} ${locationSummary}${autoFillText}`;
                            }

                            useCurrentLocationBtn.disabled = false;
                        });
                    }
                },
                preConfirm: async () => {
                    const branchName = document.getElementById('branch_name')?.value.trim();
                    const address = document.getElementById('address')?.value.trim();
                    const region = document.getElementById('region')?.value;
                    const province = document.getElementById('province')?.value;
                    const city = document.getElementById('city')?.value;
                    const barangay = document.getElementById('barangay')?.value;
                    const contact = document.getElementById('contact')?.value.trim();
                    const manager = document.getElementById('manager')?.value.trim();
                    const status = document.getElementById('status')?.value;
                    
                    const regionName = document.getElementById('region_name')?.value || '';
                    const provinceName = document.getElementById('province_name')?.value || '';
                    const cityName = document.getElementById('city_name')?.value || '';
                    const barangayName = document.getElementById('barangay_name')?.value || '';
                    const locationLatitudeFromDevice = document.getElementById('location_latitude')?.value || '';
                    const locationLongitudeFromDevice = document.getElementById('location_longitude')?.value || '';
                    
                    if (!branchName || !address || !region || !province || !city || !barangay || !contact || !manager) {
                        Swal.showValidationMessage('Please fill in all required fields');
                        return false;
                    }
                    
                    const contactClean = contact.replace(/\D/g, '');
                    if (contactClean.length < 10 || contactClean.length > 13) {
                        Swal.showValidationMessage('Please enter a valid contact number (10-13 digits)');
                        return false;
                    }
                    
                    let resolvedLatitude = locationLatitudeFromDevice;
                    let resolvedLongitude = locationLongitudeFromDevice;

                    if (!resolvedLatitude || !resolvedLongitude) {
                        const fullAddress = [address, barangayName, cityName, provinceName, regionName, 'Philippines']
                            .filter(Boolean)
                            .join(', ');
                        Swal.showLoading();
                        const geocodeResult = await geocodeAddressFull(fullAddress);
                        if (!geocodeResult) {
                            Swal.showValidationMessage('We could not locate this branch yet. Use Current Location or enter a more specific street/building address.');
                            return false;
                        }

                        resolvedLatitude = geocodeResult.lat;
                        resolvedLongitude = geocodeResult.lng;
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
                        locationLatitude: resolvedLatitude,
                        locationLongitude: resolvedLongitude,
                        contact: contactClean,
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
                    formData.append('location_latitude', String(result.value.locationLatitude));
                    formData.append('location_longitude', String(result.value.locationLongitude));
                    formData.append('contact', result.value.contact);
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
                    <form id="editBranchForm" class="text-left" style="max-height: 60vh; overflow-y: auto; padding-right: 10px;">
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
                            <div class="mt-2 flex flex-wrap gap-2">
                                <button type="button" id="editUseCurrentLocationBtn" class="px-3 py-2 bg-emerald-600 text-white rounded-lg text-xs font-medium hover:bg-emerald-700 transition-colors">Use Current Location</button>
                                <span id="editCurrentLocationStatus" class="text-xs text-gray-500 self-center">Update this branch from your current device location.</span>
                            </div>
                        </div>
                        <div class="grid grid-cols-2 gap-4 mb-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Region *</label>
                                <select id="edit_region" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" required>
                                    <option value="">Select Region</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Province *</label>
                                <select id="edit_province" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" required>
                                    <option value="">Select Province</option>
                                </select>
                            </div>
                        </div>
                        <div class="grid grid-cols-2 gap-4 mb-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">City *</label>
                                <select id="edit_city" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" required>
                                    <option value="">Select City</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Barangay *</label>
                                <select id="edit_barangay" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" required>
                                    <option value="">Select Barangay</option>
                                </select>
                            </div>
                        </div>
                        <div class="grid grid-cols-2 gap-4 mb-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Contact Number *</label>
                                <input type="tel" id="edit_contact" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" value="${escapeHtml(branchData.contact)}" required>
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
                width: '700px',
                showCancelButton: true,
                confirmButtonText: 'Update Branch',
                confirmButtonColor: '#1877f2',
                cancelButtonColor: '#6b7280',
                didOpen: async () => {
                    const regionSelect = document.getElementById('edit_region');
                    const provinceSelect = document.getElementById('edit_province');
                    const citySelect = document.getElementById('edit_city');
                    const barangaySelect = document.getElementById('edit_barangay');
                    const useCurrentLocationBtn = document.getElementById('editUseCurrentLocationBtn');
                    const currentLocationStatus = document.getElementById('editCurrentLocationStatus');

                    // Load regions first
                    await loadRegionsForEdit();

                    // Pre-select existing region if available
                    if (branchData.regionCode && regionSelect) {
                        regionSelect.value = branchData.regionCode;
                        // Create hidden input for region name
                        let hiddenRegionName = document.getElementById('edit_region_name');
                        if (!hiddenRegionName) {
                            hiddenRegionName = document.createElement('input');
                            hiddenRegionName.type = 'hidden';
                            hiddenRegionName.id = 'edit_region_name';
                            regionSelect.parentElement.appendChild(hiddenRegionName);
                        }
                        hiddenRegionName.value = branchData.regionName || '';
                        // Load provinces for this region
                        await loadProvincesForEdit(branchData.regionCode);
                    }

                    // Pre-select existing province if available
                    if (branchData.provinceCode && provinceSelect) {
                        provinceSelect.value = branchData.provinceCode;
                        let hiddenProvinceName = document.getElementById('edit_province_name');
                        if (!hiddenProvinceName) {
                            hiddenProvinceName = document.createElement('input');
                            hiddenProvinceName.type = 'hidden';
                            hiddenProvinceName.id = 'edit_province_name';
                            provinceSelect.parentElement.appendChild(hiddenProvinceName);
                        }
                        hiddenProvinceName.value = branchData.provinceName || '';
                        // Load cities - from region if NCR (N/A province), otherwise from province
                        if (branchData.provinceCode === 'N/A' && branchData.regionCode) {
                            await loadCitiesForEditFromRegion(branchData.regionCode);
                        } else {
                            await loadCitiesForEdit(branchData.provinceCode);
                        }
                    }

                    // Pre-select existing city if available
                    if (branchData.cityCode && citySelect) {
                        citySelect.value = branchData.cityCode;
                        let hiddenCityName = document.getElementById('edit_city_name');
                        if (!hiddenCityName) {
                            hiddenCityName = document.createElement('input');
                            hiddenCityName.type = 'hidden';
                            hiddenCityName.id = 'edit_city_name';
                            citySelect.parentElement.appendChild(hiddenCityName);
                        }
                        hiddenCityName.value = branchData.cityName || '';
                        // Load barangays for this city
                        await loadBarangaysForEdit(branchData.cityCode);
                    }

                    // Pre-select existing barangay if available
                    if (branchData.barangayCode && barangaySelect) {
                        barangaySelect.value = branchData.barangayCode;
                        let hiddenBarangayName = document.getElementById('edit_barangay_name');
                        if (!hiddenBarangayName) {
                            hiddenBarangayName = document.createElement('input');
                            hiddenBarangayName.type = 'hidden';
                            hiddenBarangayName.id = 'edit_barangay_name';
                            barangaySelect.parentElement.appendChild(hiddenBarangayName);
                        }
                        hiddenBarangayName.value = branchData.barangayName || '';
                    }

                    // Set up cascading dropdown behavior
                    if (regionSelect) {
                        regionSelect.addEventListener('change', async function() {
                            const selectedOption = this.options[this.selectedIndex];
                            const regionName = selectedOption.getAttribute('data-name') || '';
                            let hiddenRegionName = document.getElementById('edit_region_name');
                            if (!hiddenRegionName) {
                                hiddenRegionName = document.createElement('input');
                                hiddenRegionName.type = 'hidden';
                                hiddenRegionName.id = 'edit_region_name';
                                this.parentElement.appendChild(hiddenRegionName);
                            }
                            hiddenRegionName.value = regionName;
                            await loadProvincesForEdit(this.value);
                            // Clear dependent fields
                            if (citySelect) citySelect.innerHTML = '<option value="">Select City</option>';
                            if (barangaySelect) barangaySelect.innerHTML = '<option value="">Select Barangay</option>';
                        });
                    }

                    if (provinceSelect) {
                        provinceSelect.addEventListener('change', async function() {
                            const selectedOption = this.options[this.selectedIndex];
                            const provinceName = selectedOption.getAttribute('data-name') || '';
                            let hiddenProvinceName = document.getElementById('edit_province_name');
                            if (!hiddenProvinceName) {
                                hiddenProvinceName = document.createElement('input');
                                hiddenProvinceName.type = 'hidden';
                                hiddenProvinceName.id = 'edit_province_name';
                                this.parentElement.appendChild(hiddenProvinceName);
                            }
                            hiddenProvinceName.value = provinceName;
                            // If NCR (province value is N/A), load cities from region instead
                            if (this.value === 'N/A') {
                                const regionCode = regionSelect?.value;
                                if (regionCode) {
                                    await loadCitiesForEditFromRegion(regionCode);
                                }
                            } else {
                                await loadCitiesForEdit(this.value);
                            }
                            if (barangaySelect) barangaySelect.innerHTML = '<option value="">Select Barangay</option>';
                        });
                    }

                    if (citySelect) {
                        citySelect.addEventListener('change', async function() {
                            const selectedOption = this.options[this.selectedIndex];
                            const cityName = selectedOption.getAttribute('data-name') || '';
                            let hiddenCityName = document.getElementById('edit_city_name');
                            if (!hiddenCityName) {
                                hiddenCityName = document.createElement('input');
                                hiddenCityName.type = 'hidden';
                                hiddenCityName.id = 'edit_city_name';
                                this.parentElement.appendChild(hiddenCityName);
                            }
                            hiddenCityName.value = cityName;
                            await loadBarangaysForEdit(this.value);
                        });
                    }

                    if (barangaySelect) {
                        barangaySelect.addEventListener('change', function() {
                            const selectedOption = this.options[this.selectedIndex];
                            const barangayName = selectedOption.getAttribute('data-name') || '';
                            let hiddenBarangayName = document.getElementById('edit_barangay_name');
                            if (!hiddenBarangayName) {
                                hiddenBarangayName = document.createElement('input');
                                hiddenBarangayName.type = 'hidden';
                                hiddenBarangayName.id = 'edit_barangay_name';
                                this.parentElement.appendChild(hiddenBarangayName);
                            }
                            hiddenBarangayName.value = barangayName;
                        });
                    }

                    // Use Current Location button handler
                    if (useCurrentLocationBtn) {
                        useCurrentLocationBtn.addEventListener('click', async () => {
                            useCurrentLocationBtn.disabled = true;
                            if (currentLocationStatus) {
                                currentLocationStatus.textContent = 'Getting your precise branch location...';
                            }

                            const location = await getCurrentDeviceLocation();
                            if (!location) {
                                if (currentLocationStatus) {
                                    currentLocationStatus.textContent = 'Could not read your current location.';
                                }
                                useCurrentLocationBtn.disabled = false;
                                Swal.fire('Location Unavailable', 'Please allow location access and try again.', 'warning');
                                return;
                            }

                            const reverse = await reverseGeocodeCoordinates(location.lat, location.lng);
                            if (!reverse) {
                                if (currentLocationStatus) {
                                    currentLocationStatus.textContent = 'Location found, but address lookup failed.';
                                }
                                useCurrentLocationBtn.disabled = false;
                                Swal.fire('Address Lookup Failed', 'We got the GPS point, but could not resolve the branch address details.', 'warning');
                                return;
                            }

                            const addressInput = document.getElementById('edit_address');
                            if (addressInput) {
                                addressInput.value = reverse.streetAddress || reverse.fullAddress || '';
                            }

                            // Auto-select location from GPS
                            await autoSelectLocationForEdit(reverse);

                            let hiddenLocationLatitude = document.getElementById('edit_location_latitude');
                            if (!hiddenLocationLatitude) {
                                hiddenLocationLatitude = document.createElement('input');
                                hiddenLocationLatitude.type = 'hidden';
                                hiddenLocationLatitude.id = 'edit_location_latitude';
                                document.getElementById('editBranchForm')?.appendChild(hiddenLocationLatitude);
                            }
                            hiddenLocationLatitude.value = String(location.lat);

                            let hiddenLocationLongitude = document.getElementById('edit_location_longitude');
                            if (!hiddenLocationLongitude) {
                                hiddenLocationLongitude = document.createElement('input');
                                hiddenLocationLongitude.type = 'hidden';
                                hiddenLocationLongitude.id = 'edit_location_longitude';
                                document.getElementById('editBranchForm')?.appendChild(hiddenLocationLongitude);
                            }
                            hiddenLocationLongitude.value = String(location.lng);

                            if (currentLocationStatus) {
                                const locationSummary = [reverse.barangayName, reverse.cityName, reverse.provinceName].filter(Boolean).join(', ');
                                const accuracyText = location.accuracy ? ` Accuracy about ${Math.round(location.accuracy)} m.` : '';
                                currentLocationStatus.textContent = `Current location saved.${accuracyText} ${locationSummary}`;
                            }

                            useCurrentLocationBtn.disabled = false;
                        });
                    }
                },
                preConfirm: async () => {
                    const branchName = document.getElementById('edit_branch_name')?.value.trim();
                    const address = document.getElementById('edit_address')?.value.trim();
                    const regionCode = document.getElementById('edit_region')?.value;
                    const regionName = document.getElementById('edit_region_name')?.value || branchData.regionName || '';
                    const provinceCode = document.getElementById('edit_province')?.value;
                    const provinceName = document.getElementById('edit_province_name')?.value || branchData.provinceName || '';
                    const cityCode = document.getElementById('edit_city')?.value;
                    const cityName = document.getElementById('edit_city_name')?.value || branchData.cityName || '';
                    const barangayCode = document.getElementById('edit_barangay')?.value;
                    const barangayName = document.getElementById('edit_barangay_name')?.value || branchData.barangayName || '';
                    const locationLatitudeFromDevice = document.getElementById('edit_location_latitude')?.value || '';
                    const locationLongitudeFromDevice = document.getElementById('edit_location_longitude')?.value || '';
                    const contact = document.getElementById('edit_contact')?.value.trim();
                    const manager = document.getElementById('edit_manager')?.value.trim();
                    const status = document.getElementById('edit_status')?.value;

                    if (!branchName || !address || !regionCode || !provinceCode || !cityCode || !barangayCode || !contact || !manager) {
                        Swal.showValidationMessage('Please fill in all required fields');
                        return false;
                    }

                    const contactClean = contact.replace(/\D/g, '');
                    if (contactClean.length < 10 || contactClean.length > 13) {
                        Swal.showValidationMessage('Please enter a valid contact number (10-13 digits)');
                        return false;
                    }

                    // Use existing coordinates if not updated via GPS
                    let resolvedLatitude = locationLatitudeFromDevice || branchData.latitude || '';
                    let resolvedLongitude = locationLongitudeFromDevice || branchData.longitude || '';

                    // If no coordinates available, try to geocode the address
                    if (!resolvedLatitude || !resolvedLongitude) {
                        const fullAddress = [address, barangayName, cityName, provinceName, regionName, 'Philippines'].filter(Boolean).join(', ');
                        Swal.showLoading();
                        const geocodeResult = await geocodeAddressFull(fullAddress);
                        if (!geocodeResult) {
                            Swal.showValidationMessage('We could not locate this branch. Please enter a more specific address or use Current Location.');
                            return false;
                        }
                        resolvedLatitude = geocodeResult.lat;
                        resolvedLongitude = geocodeResult.lng;
                    }

                    return {
                        originalCode: branchData.code,
                        branchName,
                        address,
                        regionCode,
                        regionName,
                        provinceCode,
                        provinceName,
                        cityCode,
                        cityName,
                        barangayCode,
                        barangayName,
                        locationLatitude: resolvedLatitude,
                        locationLongitude: resolvedLongitude,
                        contact: contactClean,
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
                    formData.append('region', result.value.regionCode);
                    formData.append('region_name', result.value.regionName);
                    formData.append('province', result.value.provinceCode);
                    formData.append('province_name', result.value.provinceName);
                    formData.append('city', result.value.cityCode);
                    formData.append('city_name', result.value.cityName);
                    formData.append('barangay', result.value.barangayCode);
                    formData.append('barangay_name', result.value.barangayName);
                    formData.append('location_latitude', String(result.value.locationLatitude));
                    formData.append('location_longitude', String(result.value.locationLongitude));
                    formData.append('contact', result.value.contact);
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
                    code: btn.dataset.branchCode,
                    name: btn.dataset.branchName,
                    address: btn.dataset.address,
                    regionCode: btn.dataset.regionCode,
                    regionName: btn.dataset.regionName,
                    provinceCode: btn.dataset.provinceCode,
                    provinceName: btn.dataset.provinceName,
                    cityCode: btn.dataset.cityCode,
                    cityName: btn.dataset.cityName,
                    barangayCode: btn.dataset.barangayCode,
                    barangayName: btn.dataset.barangayName,
                    latitude: btn.dataset.branchLatitude || '',
                    longitude: btn.dataset.branchLongitude || '',
                    contact: btn.dataset.contact,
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
        async function geocodeAddressFull(address) {
            try {
                const response = await fetch(`https://nominatim.openstreetmap.org/search?format=jsonv2&addressdetails=1&limit=1&countrycodes=ph&q=${encodeURIComponent(address)}`);
                const data = await response.json();
                if (data && data.length > 0) {
                    return {
                        lat: parseFloat(data[0].lat),
                        lng: parseFloat(data[0].lon),
                        displayLabel: buildGeocodeDisplayLabel(data[0]),
                        raw: data[0]
                    };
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

                if (branch.branch_latitude && branch.branch_longitude) {
                    addBranchMarker(branch, {
                        lat: Number(branch.branch_latitude),
                        lng: Number(branch.branch_longitude)
                    });
                    continue;
                }
                
                // Build address for geocoding using region, province, city, barangay
                const addressParts = [];
                if (branch.street_address) addressParts.push(branch.street_address);
                if (branch.barangay_name) addressParts.push(branch.barangay_name);
                if (branch.city_name) addressParts.push(branch.city_name);
                if (branch.province_name) addressParts.push(branch.province_name);
                if (branch.region_name) addressParts.push(branch.region_name);
                
                const fullAddress = addressParts.join(', ') + ', Philippines';

                // Delay requests to avoid rate limiting
                await new Promise(resolve => setTimeout(resolve, 800));
                
                const coords = await geocodeAddressFull(fullAddress);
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