<?php
session_start();

// Check if user is logged in and is cashier
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['user_role'] !== 'cashier') {
    header('Location: ../index.php');
    exit();
}

require_once '../config/connect.php';
require_once '../config/auth.php';

$message = $_SESSION['message'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['message'], $_SESSION['error']);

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
    $conn->query("ALTER TABLE branch_expenses ADD INDEX IF NOT EXISTS idx_employee (employee_id)");

    return true;
}

// Get branch expense categories
function getBranchExpenseCategories($allowCashAdvance = true) {
    $categories = [
        'branch_electric' => 'Branch Electric Bill',
        'branch_water' => 'Branch Water Bill',
        'branch_maintenance' => 'Branch Maintenance',
        'motorcycle_maintenance' => 'Motorcycle Maintenance',
        'subd_tickets' => 'Subdivision Tickets',
        'other' => 'Other'
    ];
    
    // Only add cash advance if allowed
    if ($allowCashAdvance) {
        $categories['cash_advance'] = 'Cash Advance';
    }
    
    return $categories;
}

// Check if branch allows cash advance
function isCashAdvanceAllowed($conn, $branchId) {
    // Ensure column exists
    $checkColumn = $conn->query("SHOW COLUMNS FROM branches LIKE 'cash_advance_allowed'");
    if ($checkColumn && $checkColumn->num_rows > 0) {
        $stmt = $conn->prepare("SELECT cash_advance_allowed FROM branches WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param("i", $branchId);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($row = $result->fetch_assoc()) {
                $stmt->close();
                return (int)($row['cash_advance_allowed'] ?? 1) === 1;
            }
            $stmt->close();
        }
    }
    
    // Default to allowed if column doesn't exist or query fails
    return true;
}

// Initialize
if (!ensureBranchExpensesTable($conn)) {
    $error = 'Unable to prepare branch expenses table: ' . $conn->error;
}

$branchId = $_SESSION['user_branch_id'] ?? '';
// Check if branch allows cash advance
$allowCashAdvance = isCashAdvanceAllowed($conn, $branchId);
$categories = getBranchExpenseCategories($allowCashAdvance);

// Get branch name from database if not in session
$branchName = $_SESSION['branch_name'] ?? '';

// Try to get branch from branches table if branch_id is set
if (empty($branchName) && !empty($branchId)) {
    $branchStmt = $conn->prepare("SELECT branch_name FROM branches WHERE id = ?");
    if ($branchStmt) {
        $branchStmt->bind_param("i", $branchId);
        $branchStmt->execute();
        $branchResult = $branchStmt->get_result();
        if ($branchRow = $branchResult->fetch_assoc()) {
            $branchName = $branchRow['branch_name'];
        }
        $branchStmt->close();
    }
}

// If still empty, try to get branch from user record
if (empty($branchName)) {
    $userId = $_SESSION['user_id'] ?? 0;
    if ($userId > 0) {
        $userStmt = $conn->prepare("SELECT b.branch_name FROM users u LEFT JOIN branches b ON u.branch_id = b.id WHERE u.id = ?");
        if ($userStmt) {
            $userStmt->bind_param("i", $userId);
            $userStmt->execute();
            $userResult = $userStmt->get_result();
            if ($userRow = $userResult->fetch_assoc()) {
                $branchName = $userRow['branch_name'] ?? '';
            }
            $userStmt->close();
        }
    }
}

if (empty($branchName)) {
    $branchName = 'Unknown Branch';
}

// Handle Add Branch Expense
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add') {
    $category = $_POST['category'] ?? '';
    $otherCategory = trim($_POST['other_category'] ?? '');
    $employeeId = isset($_POST['employee_id']) ? (int) $_POST['employee_id'] : null;
    $description = trim($_POST['description'] ?? '');
    $amount = floatval($_POST['amount'] ?? 0);
    $expense_date = $_POST['expense_date'] ?? date('Y-m-d');
    $remarks = trim($_POST['remarks'] ?? '');
    
    // If category is "other", use the custom category name
    if ($category === 'other' && !empty($otherCategory)) {
        $category = $otherCategory;
    }
    
    if (!empty($category) && !empty($description) && $amount > 0) {
        if ($category === 'cash_advance' && (!$employeeId || $employeeId <= 0)) {
            $error = 'Please select an employee for Cash Advance.';
        }

        if (!empty($error)) {
            // fall through to render error
        } else {
        // Generate unique expense ID
        $expense_id = 'BRX' . date('Y') . strtoupper(substr(uniqid(), -6));
        
        $stmt = $conn->prepare("INSERT INTO branch_expenses (expense_id, category, employee_id, description, amount, expense_date, branch_id, remarks, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        if ($stmt) {
            $created_by = $_SESSION['user_id'] ?? 0;
            $stmt->bind_param("ssisdissi", $expense_id, $category, $employeeId, $description, $amount, $expense_date, $branchId, $remarks, $created_by);
            
            if ($stmt->execute()) {
                // If cash advance, create employee loan entry
                if ($category === 'cash_advance' && $employeeId > 0) {
                    $loanStmt = $conn->prepare("INSERT INTO employee_loans 
                        (user_id, loan_type, amount, remaining_amount, monthly_deduction, start_date, status) 
                        VALUES (?, 'cash_advance', ?, ?, ?, ?, 'active')");
                    if ($loanStmt) {
                        // For cash advance, we deduct the full amount in the next payroll
                        // monthly_deduction = amount means deduct full amount
                        $monthlyDeduction = $amount; // Full deduction
                        $loanStmt->bind_param("iddss", $employeeId, $amount, $amount, $expense_date, $monthlyDeduction);
                        $loanStmt->execute();
                        $loanStmt->close();
                    }
                }
                
                // Handle receipt upload if provided
                if (isset($_FILES['receipt']) && $_FILES['receipt']['error'] === 0) {
                    $receiptFile = $_FILES['receipt'];
                    $allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'application/pdf'];
                    $maxSize = 5 * 1024 * 1024; // 5MB
                    
                    if (in_array($receiptFile['type'], $allowedTypes) && $receiptFile['size'] <= $maxSize) {
                        $uploadDir = '../uploads/branch_expenses/';
                        if (!is_dir($uploadDir)) {
                            mkdir($uploadDir, 0755, true);
                        }
                        
                        $fileName = 'receipt_' . $expense_id . '_' . time() . '.' . pathinfo($receiptFile['name'], PATHINFO_EXTENSION);
                        if (move_uploaded_file($receiptFile['tmp_name'], $uploadDir . $fileName)) {
                            // Update record with receipt path
                            $updateStmt = $conn->prepare("UPDATE branch_expenses SET receipt_path = ? WHERE expense_id = ?");
                            $receiptPath = 'uploads/branch_expenses/' . $fileName;
                            $updateStmt->bind_param("ss", $receiptPath, $expense_id);
                            $updateStmt->execute();
                        }
                    }
                }
                
                $_SESSION['message'] = 'Branch expense submitted successfully! It is now pending verification.';
                header('Location: branchexpenses.php');
                exit();
            } else {
                $error = 'Failed to submit branch expense: ' . $stmt->error;
            }
            $stmt->close();
        }
        }
    } else {
        $error = 'Please fill in all required fields with valid values.';
    }
}

// Handle AJAX requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
    header('Content-Type: application/json');
    
    $action = $_POST['action'] ?? '';
    
    if ($action === 'get_expense') {
        $expense_id = $_POST['expense_id'] ?? '';
        $stmt = $conn->prepare("SELECT * FROM branch_expenses WHERE expense_id = ? AND branch_id = ?");
        $stmt->bind_param("ss", $expense_id, $branchId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows > 0) {
            echo json_encode(['success' => true, 'data' => $result->fetch_assoc()]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Expense not found']);
        }
        $stmt->close();
        exit();
    }
    
    if ($action === 'delete') {
        $expense_id = $_POST['expense_id'] ?? '';
        
        if (empty($branchId)) {
            echo json_encode(['success' => false, 'message' => 'Branch ID not found in session']);
            exit();
        }
        
        if (empty($expense_id)) {
            echo json_encode(['success' => false, 'message' => 'Expense ID is required']);
            exit();
        }
        
        // First check if expense exists and its status
        $checkStmt = $conn->prepare("SELECT status, branch_id FROM branch_expenses WHERE expense_id = ?");
        $checkStmt->bind_param("s", $expense_id);
        $checkStmt->execute();
        $checkResult = $checkStmt->get_result();
        
        if ($checkResult->num_rows === 0) {
            echo json_encode(['success' => false, 'message' => 'Expense not found']);
            $checkStmt->close();
            exit();
        }
        
        $expense = $checkResult->fetch_assoc();
        $checkStmt->close();
        
        if ($expense['status'] !== 'pending') {
            echo json_encode(['success' => false, 'message' => 'Only pending expenses can be deleted. Current status: ' . $expense['status']]);
            exit();
        }
        
        if ((string)$expense['branch_id'] !== (string)$branchId) {
            echo json_encode(['success' => false, 'message' => 'You can only delete expenses from your own branch']);
            exit();
        }
        
        // If cash advance, also delete the associated loan
        if ($expense['category'] === 'cash_advance' && !empty($expense['employee_id'])) {
            $loanStmt = $conn->prepare("DELETE FROM employee_loans WHERE loan_type = 'cash_advance' AND user_id = ? AND status = 'active' AND DATE(created_at) = ?");
            if ($loanStmt) {
                $expenseDate = $expense['expense_date'];
                $loanStmt->bind_param("is", $expense['employee_id'], $expenseDate);
                $loanStmt->execute();
                $loanStmt->close();
            }
        }
        
        $stmt = $conn->prepare("DELETE FROM branch_expenses WHERE expense_id = ? AND branch_id = ? AND status = 'pending'");
        $stmt->bind_param("ss", $expense_id, $branchId);
        
        if ($stmt->execute()) {
            if ($stmt->affected_rows > 0) {
                echo json_encode(['success' => true, 'message' => 'Expense deleted successfully']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Expense could not be deleted. It may have been already processed.']);
            }
        } else {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $stmt->error]);
        }
        $stmt->close();
        exit();
    }

    if ($action === 'get_branch_timed_in_employees') {
        $expenseDate = $_POST['expense_date'] ?? date('Y-m-d');
        $branchIdInt = (int) $branchId;

        if ($branchIdInt <= 0) {
            echo json_encode(['success' => false, 'message' => 'Branch is not configured for this account.']);
            exit();
        }

        $stmt = $conn->prepare("SELECT DISTINCT u.id, u.first_name, u.last_name, u.role
                                FROM attendance a
                                JOIN users u ON u.id = a.user_id
                                WHERE a.date = ?
                                  AND a.time_in IS NOT NULL
                                  AND a.time_in_branch_id = ?
                                  AND u.is_active = 1
                                ORDER BY u.last_name, u.first_name");
        if (!$stmt) {
            echo json_encode(['success' => false, 'message' => 'Unable to fetch employees.']);
            exit();
        }

        $stmt->bind_param('si', $expenseDate, $branchIdInt);
        $stmt->execute();
        $result = $stmt->get_result();

        $employees = [];
        while ($row = $result->fetch_assoc()) {
            $employees[] = [
                'id' => (int) $row['id'],
                'name' => trim($row['first_name'] . ' ' . $row['last_name']),
                'role' => (string) $row['role'],
            ];
        }
        $stmt->close();

        echo json_encode(['success' => true, 'employees' => $employees]);
        exit();
    }

    if ($action === 'get_all_employees') {
        $stmt = $conn->prepare("SELECT id, first_name, last_name, role
                                FROM users
                                WHERE is_active = 1
                                  AND role != 'admin'
                                ORDER BY last_name, first_name");
        if (!$stmt) {
            echo json_encode(['success' => false, 'message' => 'Unable to fetch employees.']);
            exit();
        }

        $stmt->execute();
        $result = $stmt->get_result();

        $employees = [];
        while ($row = $result->fetch_assoc()) {
            $employees[] = [
                'id' => (int) $row['id'],
                'name' => trim($row['first_name'] . ' ' . $row['last_name']),
                'role' => (string) $row['role'],
            ];
        }
        $stmt->close();

        echo json_encode(['success' => true, 'employees' => $employees]);
        exit();
    }
}

// Fetch branch expenses
$expenses = [];
$stmt = $conn->prepare("SELECT * FROM branch_expenses WHERE branch_id = ? ORDER BY created_at DESC");
if ($stmt) {
    $stmt->bind_param("s", $branchId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $expenses[] = $row;
    }
    $stmt->close();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Branch Expenses - Tin&mig</title>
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
        * { font-family: 'Poppins', sans-serif; }
        .sidebar { transform: translateX(-100%); transition: transform .3s ease-in-out; }
        .sidebar.open { transform: translateX(0); }
        .sidebar-overlay { opacity: 0; visibility: hidden; transition: opacity .3s ease-in-out, visibility .3s ease-in-out; }
        .sidebar-overlay.open { opacity: 1; visibility: visible; }
    </style>
</head>
<body class="bg-gray-50">
    <div id="sidebarOverlay" class="sidebar-overlay fixed inset-0 bg-black/50 z-40"></div>

    <?php $cashierNavActive = 'branchexpenses'; include '../includes/cashiersidebar.php'; ?>

    <div class="min-h-screen">
        <div class="bg-white border-b shadow-sm">
            <div class="p-4 lg:px-6 flex items-center justify-between gap-4">
                <div class="flex items-center gap-3">
                    <button id="menuToggle" class="p-2 hover:bg-gray-100 rounded-lg">
                        <svg class="w-6 h-6 text-gray-700" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path>
                        </svg>
                    </button>
                    <img src="../assets/logo/logo.png" alt="Tin&mig Logo" class="h-10 w-auto">
                    <div>
                        <h1 class="text-xl font-bold text-gray-800">Branch Expenses</h1>
                        <p class="text-xs text-gray-500">Branch: <?php echo htmlspecialchars($branchName !== '' ? $branchName : 'Not Assigned'); ?></p>
                    </div>
                </div>
                <div class="text-sm text-gray-500 hidden sm:block"><span class="font-medium">Cashier:</span> <?php echo htmlspecialchars($_SESSION['user_name'] ?? 'User'); ?></div>
            </div>
        </div>

        <div class="p-4 lg:p-6">

            <!-- Branch Expense Content -->
            <main class="flex-1 overflow-y-auto p-4 bg-gray-50">
                <!-- Success/Error Messages (for JS) -->
                <div id="flashMessage" data-message="<?php echo htmlspecialchars($message ?? ''); ?>" data-type="<?php echo htmlspecialchars($error ? 'error' : 'success'); ?>" class="hidden"></div>
                
                <?php if ($error): ?>
                    <div class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-xl mb-4 fade-in">
                        <?php echo htmlspecialchars($error); ?>
                    </div>
                <?php endif; ?>

                <!-- Add New Expense Button -->
                <div class="bg-white rounded-2xl p-4 shadow-sm mb-6 fade-in">
                    <div class="flex justify-end">
                        <button onclick="openExpenseModal()" class="flex items-center gap-2 px-6 py-2.5 bg-primary text-white rounded-xl text-sm font-medium hover:bg-primaryHover transition-colors">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path>
                            </svg>
                            Submit New Expense
                        </button>
                    </div>
                </div>

                <!-- Expense Modal -->
                <div id="expenseModal" class="fixed inset-0 z-50 hidden">
                    <div class="fixed inset-0 bg-black/50" onclick="closeExpenseModal()"></div>
                    <div class="fixed inset-0 flex items-center justify-center p-4">
                        <div class="bg-white rounded-2xl shadow-xl w-full max-w-2xl max-h-[90vh] overflow-y-auto">
                            <div class="p-6 border-b border-gray-100">
                                <div class="flex items-center justify-between">
                                    <h2 class="text-lg font-semibold text-gray-800">Submit New Expense</h2>
                                    <button onclick="closeExpenseModal()" class="p-2 hover:bg-gray-100 rounded-lg transition-colors">
                                        <svg class="w-5 h-5 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                                        </svg>
                                    </button>
                                </div>
                            </div>
                            <form method="POST" enctype="multipart/form-data" id="expenseForm" class="p-6 space-y-4">
                                <input type="hidden" name="action" value="add">
                                
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Category *</label>
                                    <select name="category" id="categorySelect" required onchange="toggleOtherCategory()" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                        <option value="">Select category</option>
                                        <?php foreach ($categories as $key => $label): ?>
                                            <option value="<?php echo $key; ?>"><?php echo htmlspecialchars($label); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div id="cashAdvanceEmployeeDiv" class="hidden">
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Employee *</label>
                                    <select name="employee_id" id="cashAdvanceEmployeeSelect" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                        <option value="">Select employee</option>
                                    </select>
                                    <p class="text-xs text-gray-500 mt-1">All active employees available for cash advance.</p>
                                </div>
                                
                                <div id="otherCategoryDiv" class="hidden">
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Specify Category *</label>
                                    <input type="text" name="other_category" id="otherCategoryInput" placeholder="Enter category name" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                </div>
                                
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Amount (₱) *</label>
                                    <input type="number" name="amount" step="0.01" min="0" required placeholder="0.00" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                </div>
                                
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Description *</label>
                                    <input type="text" name="description" required placeholder="Enter expense description" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                </div>
                                
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-1">Expense Date</label>
                                        <input type="date" name="expense_date" id="expenseDateInput" value="<?php echo date('Y-m-d'); ?>" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                    </div>
                                    
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-1">Receipt (Optional)</label>
                                        <input type="file" name="receipt" accept="image/*,.pdf" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                    </div>
                                </div>
                                
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Remarks (Optional)</label>
                                    <textarea name="remarks" rows="2" placeholder="Add any additional notes..." class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 resize-none"></textarea>
                                </div>
                                
                                <div class="flex justify-end gap-3 pt-4">
                                    <button type="button" onclick="closeExpenseModal()" class="px-6 py-2.5 border border-gray-200 text-gray-700 rounded-xl text-sm font-medium hover:bg-gray-50 transition-colors">
                                        Cancel
                                    </button>
                                    <button type="submit" class="px-6 py-2.5 bg-primary text-white rounded-xl text-sm font-medium hover:bg-primaryHover transition-colors">
                                        Submit Expense
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- Expenses List -->
                <div class="bg-white rounded-2xl shadow-sm fade-in">
                    <div class="p-6 border-b border-gray-100">
                        <h2 class="text-lg font-semibold text-gray-800">Submitted Expenses</h2>
                    </div>
                    
                    <?php if (empty($expenses)): ?>
                        <div class="p-12 text-center text-gray-500">
                            <svg class="w-16 h-16 mx-auto text-gray-300 mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                            </svg>
                            <p>No expenses submitted yet</p>
                            <p class="text-sm mt-1">Submit your first expense using the form above</p>
                        </div>
                    <?php else: ?>
                        <div class="overflow-x-auto">
                            <table class="w-full">
                                <thead class="bg-gray-50 sticky top-0">
                                    <tr>
                                        <th class="px-4 py-3 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Expense ID</th>
                                        <th class="px-4 py-3 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Category</th>
                                        <th class="px-4 py-3 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Description</th>
                                        <th class="px-4 py-3 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Amount</th>
                                        <th class="px-4 py-3 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Date</th>
                                        <th class="px-4 py-3 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Status</th>
                                        <th class="px-4 py-3 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Actions</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    <?php foreach ($expenses as $expense): ?>
                                    <tr class="hover:bg-blue-50/50 transition-colors">
                                        <td class="px-4 py-3 text-sm font-medium text-gray-800"><?php echo htmlspecialchars($expense['expense_id']); ?></td>
                                        <td class="px-4 py-3 text-sm text-gray-600">
                                            <span class="inline-flex items-center px-2 py-1 text-xs font-medium rounded-full bg-purple-100 text-purple-700">
                                                <?php echo htmlspecialchars($categories[$expense['category']] ?? $expense['category']); ?>
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($expense['description']); ?></td>
                                        <td class="px-4 py-3 text-sm font-semibold text-gray-800">₱<?php echo number_format($expense['amount'], 2); ?></td>
                                        <td class="px-4 py-3 text-sm text-gray-600"><?php echo date('M d, Y', strtotime($expense['expense_date'])); ?></td>
                                        <td class="px-4 py-3 text-sm">
                                            <?php if ($expense['status'] === 'pending'): ?>
                                                <span class="inline-flex items-center px-2 py-1 text-xs font-medium rounded-full bg-yellow-100 text-yellow-700">Pending</span>
                                            <?php elseif ($expense['status'] === 'approved'): ?>
                                                <span class="inline-flex items-center px-2 py-1 text-xs font-medium rounded-full bg-green-100 text-green-700">Approved</span>
                                            <?php else: ?>
                                                <span class="inline-flex items-center px-2 py-1 text-xs font-medium rounded-full bg-red-100 text-red-700">Rejected</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="px-4 py-3 text-sm">
                                            <div class="flex items-center gap-2">
                                                <?php if ($expense['status'] === 'approved'): ?>
                                                    <button onclick="viewExpenseDetails(<?php echo htmlspecialchars(json_encode($expense)); ?>)" class="p-1.5 text-green-600 hover:bg-green-50 rounded transition-colors" title="View Details">
                                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path>
                                                        </svg>
                                                    </button>
                                                <?php endif; ?>
                                                <?php if ($expense['receipt_path']): ?>
                                                    <button onclick="viewReceipt('<?php echo htmlspecialchars($expense['receipt_path']); ?>')" class="p-1.5 text-blue-600 hover:bg-blue-50 rounded transition-colors" title="View Receipt">
                                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                                                        </svg>
                                                    </button>
                                                <?php endif; ?>
                                                <?php if ($expense['status'] === 'pending'): ?>
                                                    <button onclick="deleteExpense('<?php echo htmlspecialchars($expense['expense_id']); ?>')" class="p-1.5 text-red-600 hover:bg-red-50 rounded transition-colors" title="Delete">
                                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path>
                                                        </svg>
                                                    </button>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </main>
        </div>
    </div>

    <script>
        // Show flash message with SweetAlert
        const flashMessage = document.getElementById('flashMessage');
        if (flashMessage && flashMessage.dataset.message) {
            const message = flashMessage.dataset.message;
            const type = flashMessage.dataset.type;
            Swal.fire({
                icon: type === 'error' ? 'error' : 'success',
                title: type === 'error' ? 'Error' : 'Success',
                text: message,
                confirmButtonColor: type === 'error' ? '#dc2626' : '#1877f2',
                customClass: { popup: 'rounded-2xl', confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium' }
            });
        }

        const sidebar = document.getElementById('sidebar');
        const sidebarOverlay = document.getElementById('sidebarOverlay');
        const menuToggle = document.getElementById('menuToggle');
        const closeSidebar = document.getElementById('closeSidebar');

        // Toggle Other Category field
        function toggleOtherCategory() {
            const categorySelect = document.getElementById('categorySelect');
            const otherCategoryDiv = document.getElementById('otherCategoryDiv');
            const otherCategoryInput = document.getElementById('otherCategoryInput');
            const cashAdvanceEmployeeDiv = document.getElementById('cashAdvanceEmployeeDiv');
            const cashAdvanceEmployeeSelect = document.getElementById('cashAdvanceEmployeeSelect');

            if (categorySelect.value === 'other') {
                otherCategoryDiv.classList.remove('hidden');
                otherCategoryInput.required = true;
            } else {
                otherCategoryDiv.classList.add('hidden');
                otherCategoryInput.required = false;
                otherCategoryInput.value = '';
            }

            if (categorySelect.value === 'cash_advance') {
                cashAdvanceEmployeeDiv.classList.remove('hidden');
                cashAdvanceEmployeeSelect.required = true;
                loadCashAdvanceEmployees();
            } else {
                cashAdvanceEmployeeDiv.classList.add('hidden');
                cashAdvanceEmployeeSelect.required = false;
                cashAdvanceEmployeeSelect.value = '';
                cashAdvanceEmployeeSelect.innerHTML = '<option value="">Select employee</option>';
            }
        }

        async function loadCashAdvanceEmployees() {
            const select = document.getElementById('cashAdvanceEmployeeSelect');

            if (!select) {
                return;
            }

            select.innerHTML = '<option value="">Loading...</option>';

            try {
                const formData = new FormData();
                formData.append('action', 'get_all_employees');

                const res = await fetch(window.location.href, {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: formData
                });

                const data = await res.json();
                if (!data.success) {
                    select.innerHTML = '<option value="">No employees found</option>';
                    return;
                }

                if (!Array.isArray(data.employees) || data.employees.length === 0) {
                    select.innerHTML = '<option value="">No employees available</option>';
                    return;
                }

                select.innerHTML = '<option value="">Select employee</option>';
                data.employees.forEach((emp) => {
                    const option = document.createElement('option');
                    option.value = String(emp.id);
                    option.textContent = `${emp.name} (${emp.role})`;
                    select.appendChild(option);
                });
            } catch (e) {
                select.innerHTML = '<option value="">Unable to load employees</option>';
            }
        }

        function toggleSidebar() {
            sidebar.classList.toggle('open');
            sidebarOverlay.classList.toggle('open');
        }

        menuToggle.addEventListener('click', toggleSidebar);
        closeSidebar.addEventListener('click', toggleSidebar);
        sidebarOverlay.addEventListener('click', toggleSidebar);

        // Modal Functions
        function openExpenseModal() {
            document.getElementById('expenseModal').classList.remove('hidden');
            document.body.style.overflow = 'hidden';
        }

        function closeExpenseModal() {
            document.getElementById('expenseModal').classList.add('hidden');
            document.body.style.overflow = '';
        }

        // Close modal on Escape key
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                closeExpenseModal();
            }
        });

        // View Receipt
        function viewReceipt(receiptPath) {
            Swal.fire({
                title: 'Receipt',
                html: `<img src="../${receiptPath}" alt="Receipt" style="max-width: 100%; max-height: 400px; border-radius: 8px;">`,
                icon: 'info',
                confirmButtonColor: '#1877f2'
            });
        }

        // View Expense Details
        function viewExpenseDetails(expense) {
            const categoryLabels = {
                'branch_electric': 'Branch Electric Bill',
                'branch_water': 'Branch Water Bill',
                'branch_maintenance': 'Branch Maintenance',
                'motorcycle_maintenance': 'Motorcycle Maintenance',
                'cash_advance': 'Cash Advance',
                'subd_tickets': 'Subdivision Tickets',
                'other': 'Other'
            };

            const html = `
                <div style="text-align: left;">
                    <div style="margin-bottom: 12px;">
                        <strong style="color: #6b7280;">Expense ID:</strong>
                        <span style="float: right; color: #1877f2;">${expense.expense_id || 'N/A'}</span>
                    </div>
                    <div style="margin-bottom: 12px;">
                        <strong style="color: #6b7280;">Category:</strong>
                        <span style="float: right;">${categoryLabels[expense.category] || expense.category || 'N/A'}</span>
                    </div>
                    <div style="margin-bottom: 12px;">
                        <strong style="color: #6b7280;">Description:</strong>
                        <span style="float: right;">${expense.description || 'N/A'}</span>
                    </div>
                    <div style="margin-bottom: 12px;">
                        <strong style="color: #6b7280;">Amount:</strong>
                        <span style="float: right; font-weight: bold;">₱${parseFloat(expense.amount || 0).toFixed(2)}</span>
                    </div>
                    <div style="margin-bottom: 12px;">
                        <strong style="color: #6b7280;">Expense Date:</strong>
                        <span style="float: right;">${expense.expense_date ? new Date(expense.expense_date).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) : 'N/A'}</span>
                    </div>
                    <div style="margin-bottom: 12px;">
                        <strong style="color: #6b7280;">Status:</strong>
                        <span style="float: right; padding: 4px 12px; border-radius: 20px; font-size: 12px; font-weight: 600;" class="bg-green-100 text-green-800">Approved</span>
                    </div>
                    ${expense.remarks ? `
                    <div style="margin-bottom: 12px;">
                        <strong style="color: #6b7280;">Remarks:</strong>
                        <span style="float: right;">${expense.remarks}</span>
                    </div>
                    ` : ''}
                </div>
            `;

            Swal.fire({
                title: 'Expense Details',
                html: html,
                icon: 'info',
                confirmButtonColor: '#1877f2'
            });
        }

        // Delete Expense
        function deleteExpense(expenseId) {
            Swal.fire({
                title: 'Delete Expense?',
                text: 'This action cannot be undone.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#dc2626',
                cancelButtonColor: '#6b7280',
                confirmButtonText: 'Delete',
                cancelButtonText: 'Cancel',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    fetch(window.location.href, {
                        method: 'POST',
                        headers: { 
                            'Content-Type': 'application/x-www-form-urlencoded',
                            'X-Requested-With': 'XMLHttpRequest'
                        },
                        body: `action=delete&expense_id=${expenseId}`
                    })
                    .then(response => response.text().then(text => {
                        console.log('Raw response:', text);
                        try {
                            return JSON.parse(text);
                        } catch (e) {
                            console.error('JSON parse error:', e);
                            throw new Error('Server returned invalid JSON. Check console for raw response.');
                        }
                    }))
                    .then(data => {
                        if (data.success) {
                            Swal.fire({
                                icon: 'success',
                                title: 'Deleted!',
                                text: data.message,
                                confirmButtonColor: '#1877f2',
                                customClass: { popup: 'rounded-2xl', confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium' }
                            }).then(() => {
                                window.location.reload();
                            });
                        } else {
                            Swal.fire({ icon: 'error', title: 'Error', text: data.message, confirmButtonColor: '#dc2626' });
                        }
                    })
                    .catch(error => {
                        console.error('Delete error:', error);
                        Swal.fire({ 
                            icon: 'error', 
                            title: 'Error', 
                            text: 'Failed to delete expense: ' + error.message,
                            confirmButtonColor: '#dc2626',
                            customClass: { popup: 'rounded-2xl', confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium' }
                        });
                    });
                }
            });
        }

        // Handle form submission
        document.getElementById('expenseForm').addEventListener('submit', function(e) {
            const amount = parseFloat(document.querySelector('input[name="amount"]').value);
            if (amount <= 0) {
                e.preventDefault();
                Swal.fire({
                    icon: 'error',
                    title: 'Invalid Amount',
                    text: 'Amount must be greater than 0',
                    confirmButtonColor: '#dc2626'
                });
                return;
            }
        });
    </script>
</body>
</html>
