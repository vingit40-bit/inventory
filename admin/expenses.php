<?php
session_start();

// Enable error reporting for debugging (remove in production)
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Check if user is logged in and is admin
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['user_role'] !== 'admin') {
    header('Location: ../index.php');
    exit();
}

// Database connection
require_once '../config/connect.php';

// Check if connection is successful
if (!$conn || $conn->connect_error) {
    die("Database connection failed: " . ($conn->connect_error ?? 'Unknown error'));
}

// Function to ensure expenses table exists
function ensureExpensesTable($conn) {
    static $done = false;
    if ($done) return true;
    $done = true;

    // First, try to drop the foreign key constraint if it exists (migration from old schema)
    $conn->query("ALTER TABLE expenses DROP FOREIGN KEY IF EXISTS fk_expense_branch");
    $conn->query("ALTER TABLE expenses DROP FOREIGN KEY IF EXISTS fk_expense_creator");
    
    // Modify branch_id column to VARCHAR if it was INT (to store branch_code)
    $conn->query("ALTER TABLE expenses MODIFY COLUMN branch_id VARCHAR(50) DEFAULT NULL");

    $sql = "CREATE TABLE IF NOT EXISTS expenses (
        id INT AUTO_INCREMENT PRIMARY KEY,
        expense_id VARCHAR(20) NOT NULL UNIQUE,
        category VARCHAR(50) NOT NULL,
        description TEXT NOT NULL,
        amount DECIMAL(10,2) NOT NULL,
        expense_date DATE NOT NULL,
        branch_id VARCHAR(50) DEFAULT NULL,
        receipt_path VARCHAR(255) DEFAULT NULL,
        remarks TEXT DEFAULT NULL,
        created_by INT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_category (category),
        INDEX idx_date (expense_date),
        INDEX idx_branch (branch_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

    return $conn->query($sql) === true;
}

// Function to dynamically get expense categories - always includes defaults plus any from database
function getExpenseCategories($conn) {
    // Start with all default categories
    $categories = [
        'fuel' => 'Fuel',
        'motorcycle_repair' => 'Motorcycle Repair',
        'vehicle_maintenance' => 'Vehicle Maintenance',
        'utilities' => 'Utilities',
        'salaries' => 'Salaries',
        'rent' => 'Rent',
        'supplies' => 'Supplies',
        'marketing' => 'Marketing',
        'other' => 'Other',
    ];
    
    // Add any additional categories from database
    $sql = "SELECT DISTINCT category FROM expenses ORDER BY category";
    $result = $conn->query($sql);
    if ($result && $result->num_rows > 0) {
        while ($row = $result->fetch_assoc()) {
            $categoryKey = $row['category'];
            if (!isset($categories[$categoryKey])) {
                $categories[$categoryKey] = ucwords(str_replace('_', ' ', $categoryKey));
            }
        }
    }
    
    return $categories;
}

// Function to get expenses from database with dynamic filters
function getExpenses($conn, $categoryFilter = 'all', $branchFilter = 'all', $dateFrom = null, $dateTo = null, $searchTerm = '', $limit = null, $offset = 0) {
    $expenses = [];

    // Check if branches and users tables exist
    $branchesExists = tableExists($conn, 'branches');
    $usersExists = tableExists($conn, 'users');

    // Build the base query with LEFT JOIN to branches to get branch names
    // Note: Using COLLATE to handle collation mismatch between tables
    if ($branchesExists) {
        $sql = "SELECT e.*, b.branch_name 
                FROM expenses e 
                LEFT JOIN branches b ON e.branch_id COLLATE utf8mb4_unicode_ci = b.branch_code COLLATE utf8mb4_unicode_ci 
                WHERE 1=1";
    } else {
        $sql = "SELECT * FROM expenses WHERE 1=1";
    }

    $params = [];
    $types = '';

    // Category filter - FIXED: Only filter if not 'all' and category exists
    if ($categoryFilter !== 'all' && !empty($categoryFilter)) {
        $sql .= " AND category = ?";
        $params[] = $categoryFilter;
        $types .= 's';
    }

    // Branch filter - FIXED: Handle 'all' and empty values properly
    // Note: branch_id in expenses table stores branch_code (string), not integer
    if ($branchFilter !== 'all' && !empty($branchFilter) && $branchFilter !== '') {
        $sql .= " AND branch_id = ?";
        $params[] = $branchFilter; // branch_code is string, not int
        $types .= 's';
    }

    // Date from filter
    if (!empty($dateFrom)) {
        $sql .= " AND expense_date >= ?";
        $params[] = $dateFrom;
        $types .= 's';
    }

    // Date to filter
    if (!empty($dateTo)) {
        $sql .= " AND expense_date <= ?";
        $params[] = $dateTo;
        $types .= 's';
    }

    // Search term filter
    if (!empty($searchTerm)) {
        $sql .= " AND (description LIKE ? OR remarks LIKE ? OR expense_id LIKE ?)";
        $searchPattern = "%$searchTerm%";
        $params[] = $searchPattern;
        $params[] = $searchPattern;
        $params[] = $searchPattern;
        $types .= 'sss';
    }

    $sql .= " ORDER BY expense_date DESC, created_at DESC";
    
    if ($limit !== null) {
        $sql .= " LIMIT ? OFFSET ?";
        $params[] = $limit;
        $params[] = $offset;
        $types .= 'ii';
    }

    // Debug: Log the SQL query
    error_log("Expense SQL: " . $sql);
    error_log("Params: " . print_r($params, true));

    $stmt = $conn->prepare($sql);
    if ($stmt === false) {
        error_log("SQL Prepare Error in getExpenses: " . $conn->error);
        // Show error on page for debugging
        echo '<div style="background:#fee2e2;border:1px solid #ef4444;color:#dc2626;padding:10px;margin:10px 0;font-family:sans-serif;font-size:12px;"><strong>SQL Prepare Error:</strong> ' . htmlspecialchars($conn->error) . '<br><strong>SQL:</strong> ' . htmlspecialchars(substr($sql, 0, 200)) . '...</div>';
        return [];
    }
    
    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    
    if (!$stmt->execute()) {
        error_log("SQL Execute Error in getExpenses: " . $stmt->error);
        return [];
    }
    
    $result = $stmt->get_result();
    
    // Debug: Log number of rows found
    error_log("Number of rows found: " . $result->num_rows);
    
    $categories = getExpenseCategories($conn);

    while ($row = $result->fetch_assoc()) {
        $expenses[] = [
            'id' => $row['expense_id'],
            'db_id' => $row['id'],
            'category_key' => $row['category'],
            'category' => $categories[$row['category']] ?? ucwords(str_replace('_', ' ', $row['category'])),
            'description' => $row['description'],
            'amount' => $row['amount'],
            'amount_formatted' => '₱' . number_format($row['amount'], 2),
            'date' => $row['expense_date'],
            'branch' => $row['branch_name'] ?? 'No Branch',
            'branch_id' => $row['branch_id'],
            'receipt' => !empty($row['receipt_path']),
            'receipt_path' => $row['receipt_path'],
            'remarks' => $row['remarks'] ?? '',
            'created_by' => $row['created_by_name'] ?? 'System',
            'created_at' => $row['created_at'],
        ];
    }
    
    $stmt->close();

    // If still no expenses, try a simple query to verify data exists
    if (empty($expenses)) {
        $simpleCheck = $conn->query("SELECT COUNT(*) as total FROM expenses");
        if ($simpleCheck) {
            $total = $simpleCheck->fetch_assoc()['total'];
            if ($total > 0) {
                error_log("WARNING: getExpenses() returned empty but table has $total records. Filters: category=$categoryFilter, branch=$branchFilter, dateFrom=$dateFrom, dateTo=$dateTo");
                
                // Try to get first expense directly to see what's wrong
                $testQuery = "SELECT * FROM expenses LIMIT 1";
                $testResult = $conn->query($testQuery);
                if ($testResult && $testRow = $testResult->fetch_assoc()) {
                    error_log("Sample expense data: " . print_r($testRow, true));
                }
            }
        }
    }

    return $expenses;
}

// Function to get total expense count with filters
function getExpensesCount($conn, $categoryFilter = 'all', $branchFilter = 'all', $dateFrom = null, $dateTo = null, $searchTerm = '') {
    $branchesExists = tableExists($conn, 'branches');
    
    if ($branchesExists) {
        $sql = "SELECT COUNT(*) as total FROM expenses e WHERE 1=1";
    } else {
        $sql = "SELECT COUNT(*) as total FROM expenses WHERE 1=1";
    }
    
    $params = [];
    $types = '';
    
    if ($categoryFilter !== 'all' && !empty($categoryFilter)) {
        $sql .= " AND category = ?";
        $params[] = $categoryFilter;
        $types .= 's';
    }
    
    if ($branchFilter !== 'all' && !empty($branchFilter) && $branchFilter !== '') {
        $sql .= " AND branch_id = ?";
        $params[] = $branchFilter;
        $types .= 's';
    }
    
    if (!empty($dateFrom)) {
        $sql .= " AND expense_date >= ?";
        $params[] = $dateFrom;
        $types .= 's';
    }
    
    if (!empty($dateTo)) {
        $sql .= " AND expense_date <= ?";
        $params[] = $dateTo;
        $types .= 's';
    }
    
    if (!empty($searchTerm)) {
        $sql .= " AND (description LIKE ? OR remarks LIKE ? OR expense_id LIKE ?)";
        $searchPattern = "%$searchTerm%";
        $params[] = $searchPattern;
        $params[] = $searchPattern;
        $params[] = $searchPattern;
        $types .= 'sss';
    }
    
    $stmt = $conn->prepare($sql);
    if ($stmt && !empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    if ($stmt) $stmt->execute();
    $result = $stmt ? $stmt->get_result() : null;
    $total = $result ? $result->fetch_assoc()['total'] : 0;
    if ($stmt) $stmt->close();
    
    return $total;
}

// Function to check if table exists
function tableExists($conn, $table) {
    $result = $conn->query("SHOW TABLES LIKE '$table'");
    return $result && $result->num_rows > 0;
}

// Function to get expense totals for KPI cards with dynamic date range
function getExpenseTotals($conn, $month = null, $year = null) {
    $month = $month ?? date('m');
    $year = $year ?? date('Y');
    
    $totals = [
        'total_expenses' => 0,
        'total_sales' => 0,
        'net_profit' => 0,
        'expense_percentage' => 0,
    ];

    // Get total expenses for selected month/year
    $sql = "SELECT COALESCE(SUM(amount), 0) as total FROM expenses 
            WHERE MONTH(expense_date) = ? AND YEAR(expense_date) = ?";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->bind_param('ii', $month, $year);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result && $row = $result->fetch_assoc()) {
            $totals['total_expenses'] = $row['total'];
        }
        $stmt->close();
    }

    // Check if orders table exists
    if (tableExists($conn, 'orders')) {
        $sql = "SELECT COALESCE(SUM(total_amount), 0) as total FROM orders 
                WHERE MONTH(created_at) = ? AND YEAR(created_at) = ?";
        $stmt = $conn->prepare($sql);
        if ($stmt) {
            $stmt->bind_param('ii', $month, $year);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result && $row = $result->fetch_assoc()) {
                $totals['total_sales'] = $row['total'];
            }
            $stmt->close();
        }
    }

    $totals['net_profit'] = $totals['total_sales'] - $totals['total_expenses'];

    if ($totals['total_sales'] > 0) {
        $totals['expense_percentage'] = round(($totals['total_expenses'] / $totals['total_sales']) * 100, 2);
    }

    return [
        'total_sales' => '₱' . number_format($totals['total_sales'], 0),
        'total_expenses' => '₱' . number_format($totals['total_expenses'], 0),
        'net_profit' => '₱' . number_format($totals['net_profit'], 0),
        'expense_percentage' => $totals['expense_percentage'] . '%',
    ];
}

// Function to get expenses by category for the chart
function getExpensesByCategory($conn, $month = null, $year = null) {
    $month = $month ?? date('m');
    $year = $year ?? date('Y');
    
    $categories = [];
    $sql = "SELECT category, COALESCE(SUM(amount), 0) as total 
            FROM expenses 
            WHERE MONTH(expense_date) = ? AND YEAR(expense_date) = ?
            GROUP BY category";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->bind_param('ii', $month, $year);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $categories[$row['category']] = $row['total'];
        }
        $stmt->close();
    }
    return $categories;
}

// Function to get branches for dropdown dynamically
function getBranches($conn) {
    $branches = ['all' => 'All Branches'];
    if (!tableExists($conn, 'branches')) {
        return $branches;
    }
    $sql = "SELECT branch_code, branch_name FROM branches ORDER BY branch_name";
    $result = $conn->query($sql);
    if ($result === false) {
        return $branches;
    }
    while ($row = $result->fetch_assoc()) {
        $branches[$row['branch_code']] = $row['branch_name'];
    }
    return $branches;
}

// Function to get monthly expense data for chart
function getMonthlyExpenseData($conn, $year = null) {
    $year = $year ?? date('Y');
    $monthlyData = [];
    
    for ($i = 1; $i <= 12; $i++) {
        $sql = "SELECT COALESCE(SUM(amount), 0) as total FROM expenses 
                WHERE MONTH(expense_date) = ? AND YEAR(expense_date) = ?";
        $stmt = $conn->prepare($sql);
        if ($stmt) {
            $stmt->bind_param('ii', $i, $year);
            $stmt->execute();
            $result = $stmt->get_result();
            $row = $result->fetch_assoc();
            $monthlyData[$i] = $row['total'] ?? 0;
            $stmt->close();
        } else {
            $monthlyData[$i] = 0;
        }
    }
    
    return $monthlyData;
}

// Ensure table exists
if (!tableExists($conn, 'expenses')) {
    ensureExpensesTable($conn);
}

// Pagination
$itemsPerPage = isset($_POST['per_page']) ? (int)$_POST['per_page'] : (isset($_GET['per_page']) ? (int)$_GET['per_page'] : 10);
if ($itemsPerPage < 1 || $itemsPerPage > 100) $itemsPerPage = 10;
$currentPage = isset($_POST['page']) ? (int)$_POST['page'] : (isset($_GET['page']) ? (int)$_GET['page'] : 1);
if ($currentPage < 1) $currentPage = 1;
$offset = ($currentPage - 1) * $itemsPerPage;

// Handle POST requests for CRUD operations
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    
    // Add expense
    if ($action === 'add_expense') {
        $category = $_POST['category'] ?? '';
        $description = $_POST['description'] ?? '';
        $amount = floatval($_POST['amount'] ?? 0);
        $branchId = !empty($_POST['branch']) && $_POST['branch'] !== 'all' ? $_POST['branch'] : null;
        $expenseDate = $_POST['expense_date'] ?? date('Y-m-d');
        $remarks = $_POST['remarks'] ?? '';
        
        if (!$category || !$description || $amount <= 0) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Missing required fields']);
            exit;
        }
        
        if (!tableExists($conn, 'expenses')) {
            ensureExpensesTable($conn);
        }
        
        // Generate unique expense ID
        $expenseId = 'EXP-' . date('Ymd') . '-' . rand(100, 999);
        while (true) {
            $checkSql = "SELECT id FROM expenses WHERE expense_id = ?";
            $checkStmt = $conn->prepare($checkSql);
            $checkStmt->bind_param('s', $expenseId);
            $checkStmt->execute();
            $checkResult = $checkStmt->get_result();
            if ($checkResult->num_rows === 0) break;
            $expenseId = 'EXP-' . date('Ymd') . '-' . rand(100, 999);
        }
        
        $sql = "INSERT INTO expenses (expense_id, category, description, amount, expense_date, branch_id, remarks, created_by) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $conn->prepare($sql);
        
        if ($stmt === false) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'SQL prepare failed: ' . $conn->error]);
            exit;
        }
        
        $createdBy = $_SESSION['user_id'] ?? null;
        $stmt->bind_param('sssdsssi', $expenseId, $category, $description, $amount, $expenseDate, $branchId, $remarks, $createdBy);
        
        if ($stmt->execute()) {
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'message' => 'Expense added successfully', 'expense_id' => $expenseId]);
        } else {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'SQL error: ' . $stmt->error]);
        }
        exit;
    }
    
    // Add expense with receipt
    if ($action === 'add_expense_with_receipt') {
        $category = $_POST['category'] ?? '';
        $description = $_POST['description'] ?? '';
        $amount = floatval($_POST['amount'] ?? 0);
        $branchId = !empty($_POST['branch']) && $_POST['branch'] !== 'all' ? $_POST['branch'] : null;
        $expenseDate = $_POST['expense_date'] ?? date('Y-m-d');
        $remarks = $_POST['remarks'] ?? '';
        
        if (!$category || !$description || $amount <= 0) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Missing required fields']);
            exit;
        }
        
        if (!tableExists($conn, 'expenses')) {
            ensureExpensesTable($conn);
        }
        
        // Handle receipt upload
        $receiptPath = null;
        if (isset($_FILES['receipt']) && $_FILES['receipt']['error'] === 0) {
            $uploadDir = '../assets/uploads/receipts/';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0777, true);
            }
            $fileExt = pathinfo($_FILES['receipt']['name'], PATHINFO_EXTENSION);
            $fileName = uniqid() . '_' . time() . '.' . $fileExt;
            $filePath = $uploadDir . $fileName;
            if (move_uploaded_file($_FILES['receipt']['tmp_name'], $filePath)) {
                $receiptPath = 'assets/uploads/receipts/' . $fileName;
            }
        }
        
        // Generate unique expense ID
        $expenseId = 'EXP-' . date('Ymd') . '-' . rand(100, 999);
        while (true) {
            $checkSql = "SELECT id FROM expenses WHERE expense_id = ?";
            $checkStmt = $conn->prepare($checkSql);
            $checkStmt->bind_param('s', $expenseId);
            $checkStmt->execute();
            $checkResult = $checkStmt->get_result();
            if ($checkResult->num_rows === 0) break;
            $expenseId = 'EXP-' . date('Ymd') . '-' . rand(100, 999);
        }
        
        $sql = "INSERT INTO expenses (expense_id, category, description, amount, expense_date, branch_id, receipt_path, remarks, created_by) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $conn->prepare($sql);
        
        if ($stmt === false) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'SQL prepare failed: ' . $conn->error]);
            exit;
        }
        
        $createdBy = $_SESSION['user_id'] ?? null;
        $stmt->bind_param('sssdssssi', $expenseId, $category, $description, $amount, $expenseDate, $branchId, $receiptPath, $remarks, $createdBy);
        
        if ($stmt->execute()) {
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'message' => 'Expense added successfully', 'expense_id' => $expenseId]);
        } else {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'SQL error: ' . $stmt->error]);
        }
        exit;
    }
    
    // Update expense
    if ($action === 'update_expense') {
        $dbId = intval($_POST['db_id'] ?? 0);
        $category = $_POST['category'] ?? '';
        $description = $_POST['description'] ?? '';
        $amount = floatval($_POST['amount'] ?? 0);
        $branchId = !empty($_POST['branch']) && $_POST['branch'] !== 'all' ? $_POST['branch'] : null;
        $expenseDate = $_POST['expense_date'] ?? date('Y-m-d');
        $remarks = $_POST['remarks'] ?? '';
        
        if (!$dbId || !$category || !$description || $amount <= 0) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Missing required fields']);
            exit;
        }
        
        $sql = "UPDATE expenses SET category = ?, description = ?, amount = ?, expense_date = ?, branch_id = ?, remarks = ? WHERE id = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param('ssdsssi', $category, $description, $amount, $expenseDate, $branchId, $remarks, $dbId);
        
        if ($stmt->execute()) {
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'message' => 'Expense updated successfully']);
        } else {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Failed to update expense']);
        }
        exit;
    }
    
    // Delete expense
    if ($action === 'delete_expense') {
        $dbId = intval($_POST['db_id'] ?? 0);
        
        if (!$dbId) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Invalid expense ID']);
            exit;
        }
        
        // Get receipt path to delete file
        $sql = "SELECT receipt_path FROM expenses WHERE id = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param('i', $dbId);
        $stmt->execute();
        $result = $stmt->get_result();
        $expense = $result->fetch_assoc();
        
        if ($expense && !empty($expense['receipt_path'])) {
            $filePath = '../' . $expense['receipt_path'];
            if (file_exists($filePath)) {
                unlink($filePath);
            }
        }
        
        $sql = "DELETE FROM expenses WHERE id = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param('i', $dbId);
        
        if ($stmt->execute()) {
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'message' => 'Expense deleted successfully']);
        } else {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Failed to delete expense']);
        }
        exit;
    }
    
    // Get single expense for editing
    if ($action === 'get_expense') {
        $dbId = intval($_POST['db_id'] ?? 0);
        
        $sql = "SELECT * FROM expenses WHERE id = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param('i', $dbId);
        $stmt->execute();
        $result = $stmt->get_result();
        $expense = $result->fetch_assoc();
        
        if ($expense) {
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'data' => $expense]);
        } else {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Expense not found']);
        }
        exit;
    }
    
    // Upload receipt for existing expense
    if ($action === 'upload_receipt') {
        $dbId = intval($_POST['db_id'] ?? 0);
        
        if (isset($_FILES['receipt']) && $_FILES['receipt']['error'] === 0 && $dbId) {
            $uploadDir = '../assets/uploads/receipts/';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0777, true);
            }
            
            $fileExt = pathinfo($_FILES['receipt']['name'], PATHINFO_EXTENSION);
            $fileName = uniqid() . '_' . time() . '.' . $fileExt;
            $filePath = $uploadDir . $fileName;
            
            if (move_uploaded_file($_FILES['receipt']['tmp_name'], $filePath)) {
                $relativePath = 'assets/uploads/receipts/' . $fileName;
                $sql = "UPDATE expenses SET receipt_path = ? WHERE id = ?";
                $stmt = $conn->prepare($sql);
                $stmt->bind_param('si', $relativePath, $dbId);
                $stmt->execute();
                
                header('Content-Type: application/json');
                echo json_encode(['success' => true, 'message' => 'Receipt uploaded successfully']);
            } else {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => 'Failed to upload receipt']);
            }
            exit;
        }
    }
}

// Get filter parameters
$categoryFilter = $_GET['category'] ?? 'all';
$branchFilter = $_GET['branch'] ?? 'all';
$dateFrom = $_GET['date_from'] ?? null;
$dateTo = $_GET['date_to'] ?? null;
$searchTerm = $_GET['search'] ?? '';

// Get data from database
$expenseCategories = getExpenseCategories($conn);
$totalExpenses = getExpensesCount($conn, $categoryFilter, $branchFilter, $dateFrom, $dateTo, $searchTerm);
$totalPages = ceil($totalExpenses / $itemsPerPage);
if ($currentPage > $totalPages && $totalPages > 0) {
    $currentPage = $totalPages;
    $offset = ($currentPage - 1) * $itemsPerPage;
}
$expenses = getExpenses($conn, $categoryFilter, $branchFilter, $dateFrom, $dateTo, $searchTerm, $itemsPerPage, $offset);
$salesData = getExpenseTotals($conn);
$branches = getBranches($conn);
$categoryTotals = getExpensesByCategory($conn);
$monthlyData = getMonthlyExpenseData($conn);

// Debug: Check if expenses exist in database
$debugCheck = $conn->query("SELECT COUNT(*) as total FROM expenses");
if ($debugCheck) {
    $dbTotalExpenses = $debugCheck->fetch_assoc()['total'];
    if ($dbTotalExpenses > 0 && empty($expenses)) {
        // Log warning if there are expenses but none returned
        error_log("WARNING: $dbTotalExpenses expenses found in database but getExpenses() returned empty array");
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tin&mig - Expense Management</title>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>🔥</text></svg>">
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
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
        @media (max-width: 768px) {
            .expense-actions {
                flex-direction: column;
                gap: 0.5rem !important;
            }
            .expense-actions button {
                width: 100%;
                justify-content: center;
                height: 48px;
                padding: 0 16px;
                box-sizing: border-box;
            }
            .expense-filters {
                flex-direction: column;
                gap: 0.5rem !important;
            }
            .expense-filters select, .expense-filters input {
                width: 100%;
            }
        }
        @media (max-width: 640px) {
            table {
                font-size: 12px;
            }
            .px-6 {
                padding-left: 0.75rem !important;
                padding-right: 0.75rem !important;
            }
            .py-3 {
                padding-top: 0.5rem !important;
                padding-bottom: 0.5rem !important;
            }
            .py-4 {
                padding-top: 0.5rem !important;
                padding-bottom: 0.5rem !important;
            }
        }
    </style>
</head>
<body class="bg-gray-50" style="zoom: 95%;">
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
                    <div class="flex items-center gap-2">
                        <h2 class="text-xl font-bold text-gray-800">Expenses Management</h2>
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
                                <?php echo strtoupper(substr($_SESSION['user_name'] ?? 'U', 0, 1)); ?>
                            </div>
                            <span class="text-sm font-medium text-gray-700 hidden lg:block"><?php echo $_SESSION['user_name'] ?? 'User'; ?></span>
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

            <!-- Expense Content -->
            <main class="flex-1 overflow-y-auto p-6 bg-gray-50">
                <div class="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                    <div>
               <!-- Filters -->
                <div class="bg-white rounded-2xl p-4 shadow-sm mb-6 fade-in">
                    <form method="GET" action="" class="expense-filters grid grid-cols-1 md:grid-cols-4 gap-4">
                        <input type="hidden" name="page" value="1">
                        <div>
                            <label class="block text-xs font-medium text-gray-500 mb-1">Category</label>
                            <select name="category" class="w-full px-4 py-2 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30" onchange="this.form.submit()">
                                <option value="all" <?php echo $categoryFilter === 'all' ? 'selected' : ''; ?>>All Categories</option>
                                <?php foreach ($expenseCategories as $key => $name): ?>
                                    <option value="<?php echo $key; ?>" <?php echo $categoryFilter === $key ? 'selected' : ''; ?>><?php echo $name; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-500 mb-1">Branch</label>
                            <select name="branch" class="w-full px-4 py-2 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30" onchange="this.form.submit()">
                                <?php foreach ($branches as $id => $name): ?>
                                    <option value="<?php echo $id; ?>" <?php echo $branchFilter == $id ? 'selected' : ''; ?>><?php echo $name; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-500 mb-1">Date From</label>
                            <input type="date" name="date_from" value="<?php echo $dateFrom; ?>" class="w-full px-4 py-2 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30" onchange="this.form.submit()">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-500 mb-1">Date To</label>
                            <input type="date" name="date_to" value="<?php echo $dateTo; ?>" class="w-full px-4 py-2 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30" onchange="this.form.submit()">
                        </div>
                    </form>
                </div>

                <!-- KPI Cards -->
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
                    <div class="bg-white rounded-2xl p-5 shadow-sm fade-in">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Total Expenses</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $salesData['total_expenses']; ?></p>
                                <p class="text-xs text-gray-500 mt-1">This month</p>
                            </div>
                            <div class="w-12 h-12 bg-red-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="bg-white rounded-2xl p-5 shadow-sm fade-in">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Total Sales</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $salesData['total_sales']; ?></p>
                                <p class="text-xs text-gray-500 mt-1">This month</p>
                            </div>
                            <div class="w-12 h-12 bg-green-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="bg-white rounded-2xl p-5 shadow-sm fade-in">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Net Profit</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $salesData['net_profit']; ?></p>
                                <p class="text-xs text-green-500 mt-1">After expenses</p>
                            </div>
                            <div class="w-12 h-12 bg-blue-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="bg-white rounded-2xl p-5 shadow-sm fade-in">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Expense Ratio</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $salesData['expense_percentage']; ?></p>
                                <p class="text-xs text-yellow-500 mt-1">Of total sales</p>
                            </div>
                            <div class="w-12 h-12 bg-yellow-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-yellow-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>
                </div>

               
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
                    <!-- Category Distribution Chart -->
                    <!-- <div class="bg-white rounded-2xl p-5 shadow-sm fade-in">
                        <h3 class="text-lg font-semibold text-gray-800 mb-4">Expenses by Category</h3>
                        <canvas id="categoryChart" height="250"></canvas>
                    </div> -->
                    
                    <!-- Monthly Trend Chart -->
                    <!-- <div class="bg-white rounded-2xl p-5 shadow-sm fade-in">
                        <h3 class="text-lg font-semibold text-gray-800 mb-4">Monthly Expense Trend</h3>
                        <canvas id="monthlyChart" height="250"></canvas>
                    </div> -->
                </div>

                <!-- Expenses Table -->
                <div class="bg-white rounded-2xl shadow-sm fade-in">
                    <div class="p-6 border-b border-gray-100 flex items-center justify-between flex-wrap gap-4">
                        <h3 class="text-lg font-semibold text-gray-800">Expense List</h3>
                        <div class="flex items-center gap-3">
                            <div class="text-sm text-gray-500">
                                <?php echo $totalExpenses; ?> total
                            </div>
                            <select onchange="window.location.href='?per_page='+this.value+'&page=1&category=<?php echo $categoryFilter; ?>&branch=<?php echo $branchFilter; ?>&date_from=<?php echo $dateFrom; ?>&date_to=<?php echo $dateTo; ?>&search=<?php echo $searchTerm; ?>'" class="px-3 py-1.5 bg-gray-100 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                <option value="10" <?php echo $itemsPerPage == 10 ? 'selected' : ''; ?>>10 per page</option>
                                <option value="25" <?php echo $itemsPerPage == 25 ? 'selected' : ''; ?>>25 per page</option>
                                <option value="50" <?php echo $itemsPerPage == 50 ? 'selected' : ''; ?>>50 per page</option>
                                <option value="100" <?php echo $itemsPerPage == 100 ? 'selected' : ''; ?>>100 per page</option>
                            </select>
                            <button onclick="openAddExpenseModal()" class="flex items-center px-4 py-2 bg-primary text-white rounded-xl text-sm font-medium hover:bg-primaryHover transition-colors">
                                <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path>
                                </svg>
                                Add Expense
                            </button>
                        </div>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Expense ID</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Category</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Description</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Amount</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Branch</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Date</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Receipt</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Remarks</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php if (empty($expenses)): ?>
                                    <tr>
                                        <td colspan="9" class="px-6 py-12 text-center text-gray-500">
                                            <svg class="w-16 h-16 mx-auto text-gray-300 mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                                            </svg>
                                            <p>No expenses found</p>
                                            <p class="text-sm mt-1">Click "Add Expense" to get started</p>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($expenses as $expense): ?>
                                    <tr class="hover:bg-gray-50 transition-colors" data-expense-id="<?php echo $expense['db_id']; ?>">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-800"><?php echo htmlspecialchars($expense['id']); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <span class="px-3 py-1 text-xs font-medium rounded-full bg-purple-100 text-purple-700">
                                                <?php echo htmlspecialchars($expense['category']); ?>
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 text-sm text-gray-600 max-w-xs truncate" title="<?php echo htmlspecialchars($expense['description']); ?>">
                                            <?php echo htmlspecialchars(substr($expense['description'], 0, 50)) . (strlen($expense['description']) > 50 ? '...' : ''); ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-800"><?php echo $expense['amount_formatted']; ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo htmlspecialchars($expense['branch']); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo date('M d, Y', strtotime($expense['date'])); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            <?php if ($expense['receipt']): ?>
                                                <button onclick="viewReceipt('<?php echo $expense['receipt_path']; ?>')" class="text-green-600 hover:text-green-700 flex items-center">
                                                    <svg class="w-4 h-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path>
                                                    </svg>
                                                    View
                                                </button>
                                            <?php else: ?>
                                                <button onclick="uploadReceipt(<?php echo $expense['db_id']; ?>)" class="text-gray-500 hover:text-gray-700 flex items-center">
                                                    <svg class="w-4 h-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"></path>
                                                    </svg>
                                                    Upload
                                                </button>
                                            <?php endif; ?>
                                        </td>
                                        <td class="px-6 py-4 text-sm text-gray-600 max-w-xs truncate" title="<?php echo htmlspecialchars($expense['remarks']); ?>">
                                            <?php echo htmlspecialchars($expense['remarks'] ?: '-'); ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            <div class="flex items-center space-x-2">
                                                <button onclick="viewExpense(<?php echo $expense['db_id']; ?>)" class="p-2 text-gray-600 hover:bg-gray-100 rounded-lg transition-colors" title="View Details">
                                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path>
                                                    </svg>
                                                </button>
                                                <button onclick="editExpense(<?php echo $expense['db_id']; ?>)" class="p-2 text-blue-600 hover:bg-blue-50 rounded-lg transition-colors" title="Edit">
                                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path>
                                                    </svg>
                                                </button>
                                                <button onclick="deleteExpense(<?php echo $expense['db_id']; ?>)" class="p-2 text-red-600 hover:bg-red-50 rounded-lg transition-colors" title="Delete">
                                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path>
                                                    </svg>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Pagination -->
                    <div class="p-6 border-t border-gray-100 flex flex-col sm:flex-row items-center justify-between gap-4">
                        <div class="text-sm text-gray-600">
                            Showing <?php echo min($currentPage * $itemsPerPage, $totalExpenses); ?> of <?php echo $totalExpenses; ?> entries
                        </div>

                        <?php if ($totalPages > 1): ?>
                        <div class="flex items-center gap-1">
                            <!-- Previous Button -->
                            <a href="?page=<?php echo max(1, $currentPage - 1); ?>&per_page=<?php echo $itemsPerPage; ?>&category=<?php echo $categoryFilter; ?>&branch=<?php echo $branchFilter; ?>&date_from=<?php echo $dateFrom; ?>&date_to=<?php echo $dateTo; ?>&search=<?php echo $searchTerm; ?>" 
                               class="w-8 h-8 flex items-center justify-center text-gray-500 hover:text-gray-700 transition-colors <?php echo $currentPage <= 1 ? 'opacity-30 pointer-events-none' : ''; ?>">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path>
                                </svg>
                            </a>

                            <!-- Page Numbers -->
                            <?php
                            $startPage = max(1, $currentPage - 2);
                            $endPage = min($totalPages, $currentPage + 2);
                            
                            if ($startPage > 1): ?>
                                <a href="?page=1&per_page=<?php echo $itemsPerPage; ?>&category=<?php echo $categoryFilter; ?>&branch=<?php echo $branchFilter; ?>&date_from=<?php echo $dateFrom; ?>&date_to=<?php echo $dateTo; ?>&search=<?php echo $searchTerm; ?>" class="w-8 h-8 flex items-center justify-center text-sm font-medium text-gray-600 hover:text-blue-600 transition-colors">1</a>
                                <?php if ($startPage > 2): ?>
                                    <span class="w-8 h-8 flex items-center justify-center text-sm text-gray-400">...</span>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
                                <?php if ($i == $currentPage): ?>
                                    <span class="w-8 h-8 flex items-center justify-center text-sm font-medium text-white bg-blue-500 rounded"><?php echo $i; ?></span>
                                <?php else: ?>
                                    <a href="?page=<?php echo $i; ?>&per_page=<?php echo $itemsPerPage; ?>&category=<?php echo $categoryFilter; ?>&branch=<?php echo $branchFilter; ?>&date_from=<?php echo $dateFrom; ?>&date_to=<?php echo $dateTo; ?>&search=<?php echo $searchTerm; ?>" class="w-8 h-8 flex items-center justify-center text-sm font-medium text-gray-600 hover:text-blue-600 transition-colors"><?php echo $i; ?></a>
                                <?php endif; ?>
                            <?php endfor; ?>

                            <?php if ($endPage < $totalPages): ?>
                                <?php if ($endPage < $totalPages - 1): ?>
                                    <span class="w-8 h-8 flex items-center justify-center text-sm text-gray-400">...</span>
                                <?php endif; ?>
                                <a href="?page=<?php echo $totalPages; ?>&per_page=<?php echo $itemsPerPage; ?>&category=<?php echo $categoryFilter; ?>&branch=<?php echo $branchFilter; ?>&date_from=<?php echo $dateFrom; ?>&date_to=<?php echo $dateTo; ?>&search=<?php echo $searchTerm; ?>" class="w-8 h-8 flex items-center justify-center text-sm font-medium text-gray-600 hover:text-blue-600 transition-colors"><?php echo $totalPages; ?></a>
                            <?php endif; ?>

                            <!-- Next Button -->
                            <a href="?page=<?php echo min($totalPages, $currentPage + 1); ?>&per_page=<?php echo $itemsPerPage; ?>&category=<?php echo $categoryFilter; ?>&branch=<?php echo $branchFilter; ?>&date_from=<?php echo $dateFrom; ?>&date_to=<?php echo $dateTo; ?>&search=<?php echo $searchTerm; ?>" 
                               class="w-8 h-8 flex items-center justify-center text-gray-500 hover:text-gray-700 transition-colors <?php echo $currentPage >= $totalPages ? 'opacity-30 pointer-events-none' : ''; ?>">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path>
                                </svg>
                            </a>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <script>
        // Chart data
        const categoryLabels = <?php 
            $labels = [];
            $values = [];
            foreach ($categoryTotals as $cat => $total) {
                $labels[] = $expenseCategories[$cat] ?? ucwords(str_replace('_', ' ', $cat));
                $values[] = $total;
            }
            echo json_encode($labels);
        ?>;
        const categoryValues = <?php echo json_encode($values); ?>;
        
        const monthlyLabels = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        const monthlyValues = <?php echo json_encode(array_values($monthlyData)); ?>;

        // Initialize Charts
        document.addEventListener('DOMContentLoaded', function() {
            // Category Chart (Pie)
            const categoryCtx = document.getElementById('categoryChart').getContext('2d');
            if (categoryLabels.length > 0 && categoryValues.length > 0) {
                new Chart(categoryCtx, {
                    type: 'pie',
                    data: {
                        labels: categoryLabels,
                        datasets: [{
                            data: categoryValues,
                            backgroundColor: [
                                '#FF6384', '#36A2EB', '#FFCE56', '#4BC0C0', '#9966FF',
                                '#FF9F40', '#FF6384', '#C9CBCF', '#7C9EB2', '#E7E9ED'
                            ],
                            borderWidth: 0
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: true,
                        plugins: {
                            legend: {
                                position: 'bottom',
                                labels: { font: { size: 11 } }
                            },
                            tooltip: {
                                callbacks: {
                                    label: function(context) {
                                        const label = context.label || '';
                                        const value = context.raw || 0;
                                        const total = context.dataset.data.reduce((a, b) => a + b, 0);
                                        const percentage = ((value / total) * 100).toFixed(1);
                                        return `${label}: ₱${value.toLocaleString()} (${percentage}%)`;
                                    }
                                }
                            }
                        }
                    }
                });
            }

            // Monthly Trend Chart (Line)
            const monthlyCtx = document.getElementById('monthlyChart').getContext('2d');
            new Chart(monthlyCtx, {
                type: 'line',
                data: {
                    labels: monthlyLabels,
                    datasets: [{
                        label: 'Expenses',
                        data: monthlyValues,
                        borderColor: '#1877f2',
                        backgroundColor: 'rgba(24, 119, 242, 0.1)',
                        borderWidth: 2,
                        fill: true,
                        tension: 0.4,
                        pointBackgroundColor: '#1877f2',
                        pointBorderColor: '#fff',
                        pointBorderWidth: 2,
                        pointRadius: 4,
                        pointHoverRadius: 6
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: true,
                    scales: {
                        y: {
                            beginAtZero: true,
                            ticks: {
                                callback: function(value) {
                                    return '₱' + value.toLocaleString();
                                }
                            }
                        }
                    },
                    plugins: {
                        tooltip: {
                            callbacks: {
                                label: function(context) {
                                    return `Expenses: ₱${context.raw.toLocaleString()}`;
                                }
                            }
                        }
                    }
                }
            });
        });

        // Toggle User Menu
        function toggleUserMenu() {
            const userMenu = document.getElementById('userMenu');
            userMenu.classList.toggle('hidden');
        }

        document.addEventListener('click', (e) => {
            const userMenu = document.getElementById('userMenu');
            const userButton = e.target.closest('button[onclick="toggleUserMenu()"]');
            if (!userButton && userMenu && !userMenu.contains(e.target)) {
                userMenu.classList.add('hidden');
            }
        });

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

        // CRUD Functions
        function openAddExpenseModal() {
            const isMobile = window.innerWidth < 768;
            const categories = <?php echo json_encode($expenseCategories); ?>;
            const branches = <?php echo json_encode(array_filter($branches, function($key) { return $key !== 'all'; }, ARRAY_FILTER_USE_KEY)); ?>;
            
            let categoryOptions = '<option value="">Select category</option>';
            for (const [key, label] of Object.entries(categories)) {
                categoryOptions += `<option value="${key}">${label}</option>`;
            }
            
            let branchOptions = '<option value="">No Branch</option>';
            if (Object.keys(branches).length > 0) {
                for (const [id, name] of Object.entries(branches)) {
                    branchOptions += `<option value="${id}">${name}</option>`;
                }
            }
            
            Swal.fire({
                title: 'Add New Expense',
                width: isMobile ? '95%' : '650px',
                html: `
                    <div class="text-left max-h-[70vh] overflow-y-auto px-2">
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Category *</label>
                            <select id="expenseCategory" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                ${categoryOptions}
                            </select>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Description *</label>
                            <input type="text" id="expenseDesc" placeholder="Enter expense description" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Amount *</label>
                            <input type="number" id="expenseAmount" placeholder="0.00" min="0" step="0.01" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Branch</label>
                            <select id="expenseBranch" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                ${branchOptions}
                            </select>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Expense Date</label>
                            <input type="date" id="expenseDate" value="${new Date().toISOString().split('T')[0]}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Remarks (Optional)</label>
                            <textarea id="expenseRemarks" rows="2" placeholder="Add any additional notes..." class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30 resize-none"></textarea>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Receipt (Optional)</label>
                            <input type="file" id="expenseReceipt" accept="image/*,.pdf" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Add Expense',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#1877f2',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                },
                preConfirm: () => {
                    const category = document.getElementById('expenseCategory').value;
                    const desc = document.getElementById('expenseDesc').value;
                    const amount = document.getElementById('expenseAmount').value;
                    const branch = document.getElementById('expenseBranch').value;
                    const expenseDate = document.getElementById('expenseDate').value;
                    const remarks = document.getElementById('expenseRemarks').value;
                    const receipt = document.getElementById('expenseReceipt').files[0];

                    if (!category || !desc || !amount) {
                        Swal.showValidationMessage('Please fill in all required fields');
                        return false;
                    }
                    if (parseFloat(amount) <= 0) {
                        Swal.showValidationMessage('Amount must be greater than 0');
                        return false;
                    }

                    return { category, desc, amount, branch, expenseDate, remarks, receipt };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    const formData = new FormData();
                    formData.append('action', 'add_expense_with_receipt');
                    formData.append('category', result.value.category);
                    formData.append('description', result.value.desc);
                    formData.append('amount', result.value.amount);
                    formData.append('branch', result.value.branch);
                    formData.append('expense_date', result.value.expenseDate);
                    formData.append('remarks', result.value.remarks);
                    if (result.value.receipt) {
                        formData.append('receipt', result.value.receipt);
                    }

                    Swal.fire({
                        title: 'Processing...',
                        text: 'Please wait',
                        allowOutsideClick: false,
                        didOpen: () => {
                            Swal.showLoading();
                        }
                    });

                    fetch(window.location.href, {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            Swal.fire({
                                icon: 'success',
                                title: 'Expense Added!',
                                text: data.message,
                                confirmButtonColor: '#1877f2',
                                customClass: { popup: 'rounded-2xl', confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium' }
                            }).then(() => {
                                const urlParams = new URLSearchParams(window.location.search);
                                const page = urlParams.get('page') || '1';
                                const perPage = urlParams.get('per_page') || '10';
                                window.location.href = `?page=${page}&per_page=${perPage}`;
                            });
                        } else {
                            Swal.fire({ icon: 'error', title: 'Error', text: data.message, confirmButtonColor: '#dc2626' });
                        }
                    })
                    .catch(error => {
                        Swal.fire({ icon: 'error', title: 'Error', text: 'Failed to add expense. Please try again.', confirmButtonColor: '#dc2626' });
                    });
                }
            });
        }

        function editExpense(dbId) {
            const isMobile = window.innerWidth < 768;
            const categories = <?php echo json_encode($expenseCategories); ?>;
            const branches = <?php echo json_encode(array_filter($branches, function($key) { return $key !== 'all'; }, ARRAY_FILTER_USE_KEY)); ?>;
            
            // Fetch expense data first
            fetch(window.location.href, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `action=get_expense&db_id=${dbId}`
            })
            .then(response => response.json())
            .then(expenseData => {
                if (!expenseData.success) {
                    Swal.fire({ icon: 'error', title: 'Error', text: 'Failed to load expense data' });
                    return;
                }
                
                const expense = expenseData.data;
                
                let categoryOptions = '';
                for (const [key, label] of Object.entries(categories)) {
                    categoryOptions += `<option value="${key}" ${expense.category === key ? 'selected' : ''}>${label}</option>`;
                }
                
                let branchOptions = '<option value="">Select branch</option>';
                for (const [id, name] of Object.entries(branches)) {
                    branchOptions += `<option value="${id}" ${expense.branch_id == id ? 'selected' : ''}>${name}</option>`;
                }
                
                Swal.fire({
                    title: 'Edit Expense',
                    width: isMobile ? '95%' : '650px',
                    html: `
                        <div class="text-left max-h-[70vh] overflow-y-auto px-2">
                            <input type="hidden" id="editDbId" value="${expense.id}">
                            <div class="mb-4">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Category *</label>
                                <select id="editCategory" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                    ${categoryOptions}
                                </select>
                            </div>
                            <div class="mb-4">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Description *</label>
                                <input type="text" id="editDesc" value="${escapeHtml(expense.description)}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                            </div>
                            <div class="mb-4">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Amount *</label>
                                <input type="number" id="editAmount" value="${expense.amount}" min="0" step="0.01" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                            </div>
                            <div class="mb-4">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Branch</label>
                                <select id="editBranch" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                    ${branchOptions}
                                </select>
                            </div>
                            <div class="mb-4">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Expense Date</label>
                                <input type="date" id="editDate" value="${expense.expense_date}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                            </div>
                            <div class="mb-4">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Remarks</label>
                                <textarea id="editRemarks" rows="2" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30 resize-none">${escapeHtml(expense.remarks || '')}</textarea>
                            </div>
                        </div>
                    `,
                    showCancelButton: true,
                    confirmButtonText: 'Save Changes',
                    cancelButtonText: 'Cancel',
                    confirmButtonColor: '#1877f2',
                    cancelButtonColor: '#6b7280',
                    customClass: {
                        popup: 'rounded-2xl',
                        confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                        cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                    },
                    preConfirm: () => {
                        const category = document.getElementById('editCategory').value;
                        const desc = document.getElementById('editDesc').value;
                        const amount = document.getElementById('editAmount').value;
                        const branch = document.getElementById('editBranch').value;
                        const expenseDate = document.getElementById('editDate').value;
                        const remarks = document.getElementById('editRemarks').value;

                        if (!category || !desc || !amount) {
                            Swal.showValidationMessage('Please fill in all required fields');
                            return false;
                        }
                        if (parseFloat(amount) <= 0) {
                            Swal.showValidationMessage('Amount must be greater than 0');
                            return false;
                        }

                        return { dbId: expense.id, category, desc, amount, branch, expenseDate, remarks };
                    }
                }).then((result) => {
                    if (result.isConfirmed) {
                        const formData = new FormData();
                        formData.append('action', 'update_expense');
                        formData.append('db_id', result.value.dbId);
                        formData.append('category', result.value.category);
                        formData.append('description', result.value.desc);
                        formData.append('amount', result.value.amount);
                        formData.append('branch', result.value.branch);
                        formData.append('expense_date', result.value.expenseDate);
                        formData.append('remarks', result.value.remarks);

                        Swal.fire({ title: 'Saving...', text: 'Please wait', allowOutsideClick: false, didOpen: () => { Swal.showLoading(); } });

                        fetch(window.location.href, {
                            method: 'POST',
                            body: formData
                        })
                        .then(response => response.json())
                        .then(data => {
                            if (data.success) {
                                const urlParams = new URLSearchParams(window.location.search);
                                const page = urlParams.get('page') || '1';
                                const perPage = urlParams.get('per_page') || '10';
                                window.location.href = `?page=${page}&per_page=${perPage}`;
                            } else {
                                Swal.fire({ icon: 'error', title: 'Error', text: data.message, confirmButtonColor: '#dc2626' });
                            }
                        });
                    }
                });
            });
        }

        function deleteExpense(dbId) {
            Swal.fire({
                title: 'Delete Expense',
                text: 'Are you sure you want to delete this expense? This action cannot be undone.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Yes, delete it',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#ef4444',
                cancelButtonColor: '#6b7280',
                customClass: { popup: 'rounded-2xl', confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium', cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium' }
            }).then((result) => {
                if (result.isConfirmed) {
                    const formData = new FormData();
                    formData.append('action', 'delete_expense');
                    formData.append('db_id', dbId);

                    Swal.fire({ title: 'Deleting...', text: 'Please wait', allowOutsideClick: false, didOpen: () => { Swal.showLoading(); } });

                    fetch(window.location.href, {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            const urlParams = new URLSearchParams(window.location.search);
                            const page = urlParams.get('page') || '1';
                            const perPage = urlParams.get('per_page') || '10';
                            window.location.href = `?page=${page}&per_page=${perPage}`;
                        } else {
                            Swal.fire({ icon: 'error', title: 'Error', text: data.message, confirmButtonColor: '#dc2626' });
                        }
                    });
                }
            });
        }

        function viewExpense(dbId) {
            fetch(window.location.href, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `action=get_expense&db_id=${dbId}`
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    const expense = data.data;
                    const isMobile = window.innerWidth < 768;
                    Swal.fire({
                        title: 'Expense Details',
                        width: isMobile ? '95%' : '550px',
                        html: `
                            <div class="text-left">
                                <div class="bg-gray-50 rounded-xl p-4 mb-3">
                                    <p class="text-xs text-gray-500">Expense ID</p>
                                    <p class="font-medium">${escapeHtml(expense.expense_id)}</p>
                                </div>
                                <div class="bg-gray-50 rounded-xl p-4 mb-3">
                                    <p class="text-xs text-gray-500">Category</p>
                                    <p class="font-medium">${escapeHtml(expense.category)}</p>
                                </div>
                                <div class="bg-gray-50 rounded-xl p-4 mb-3">
                                    <p class="text-xs text-gray-500">Description</p>
                                    <p class="font-medium">${escapeHtml(expense.description)}</p>
                                </div>
                                <div class="bg-gray-50 rounded-xl p-4 mb-3">
                                    <p class="text-xs text-gray-500">Amount</p>
                                    <p class="font-medium text-lg text-red-600">₱${parseFloat(expense.amount).toLocaleString()}</p>
                                </div>
                                <div class="bg-gray-50 rounded-xl p-4 mb-3">
                                    <p class="text-xs text-gray-500">Date</p>
                                    <p class="font-medium">${expense.expense_date}</p>
                                </div>
                                ${expense.remarks ? `<div class="bg-gray-50 rounded-xl p-4 mb-3">
                                    <p class="text-xs text-gray-500">Remarks</p>
                                    <p class="font-medium">${escapeHtml(expense.remarks)}</p>
                                </div>` : ''}
                                ${expense.receipt_path ? `<div class="bg-gray-50 rounded-xl p-4">
                                    <p class="text-xs text-gray-500">Receipt</p>
                                    <button onclick="viewReceipt('${expense.receipt_path}')" class="mt-1 text-primary hover:underline">View Receipt</button>
                                </div>` : ''}
                            </div>
                        `,
                        confirmButtonText: 'Close',
                        confirmButtonColor: '#1877f2',
                        customClass: { popup: 'rounded-2xl', confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium' }
                    });
                }
            });
        }

        function uploadReceipt(dbId) {
            const isMobile = window.innerWidth < 768;
            Swal.fire({
                title: 'Upload Receipt',
                width: isMobile ? '95%' : '500px',
                html: `
                    <div class="text-left">
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Receipt Image/PDF</label>
                            <input type="file" id="receiptFile" accept="image/*,.pdf" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Upload',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#1877f2',
                cancelButtonColor: '#6b7280',
                preConfirm: () => {
                    const file = document.getElementById('receiptFile').files[0];
                    if (!file) {
                        Swal.showValidationMessage('Please select a file');
                        return false;
                    }
                    return { file };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    const formData = new FormData();
                    formData.append('action', 'upload_receipt');
                    formData.append('db_id', dbId);
                    formData.append('receipt', result.value.file);

                    Swal.fire({ title: 'Uploading...', text: 'Please wait', allowOutsideClick: false, didOpen: () => { Swal.showLoading(); } });

                    fetch(window.location.href, {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            const urlParams = new URLSearchParams(window.location.search);
                            const page = urlParams.get('page') || '1';
                            const perPage = urlParams.get('per_page') || '10';
                            window.location.href = `?page=${page}&per_page=${perPage}`;
                        } else {
                            Swal.fire({ icon: 'error', title: 'Error', text: data.message, confirmButtonColor: '#dc2626' });
                        }
                    });
                }
            });
        }

        function viewReceipt(path) {
            window.open('../' + path, '_blank');
        }

        function escapeHtml(text) {
            if (!text) return '';
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }
    </script>
</body>
</html>
