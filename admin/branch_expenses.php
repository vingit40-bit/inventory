<?php

session_start();



// Check if user is logged in and is admin

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['user_role'] !== 'admin') {

    header('Location: ../index.php');

    exit();

}



// Include database connection

require_once '../config/connect.php';



// Function to check if table exists

function tableExists($conn, $table) {

    $result = $conn->query("SHOW TABLES LIKE '$table'");

    return $result && $result->num_rows > 0;

}



// Get filter parameters

$statusFilter = $_GET['status'] ?? 'all';

$branchFilter = $_GET['branch'] ?? 'all';

$categoryFilter = $_GET['category'] ?? 'all';

$dateFrom = $_GET['date_from'] ?? null;

$dateTo = $_GET['date_to'] ?? null;

// Pagination parameters
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$limit = isset($_GET['limit']) ? max(1, intval($_GET['limit'])) : 10;
$offset = ($page - 1) * $limit;



// Build query for branch expenses

$whereConditions = ['1=1'];

$params = [];

$types = '';



if ($statusFilter !== 'all') {

    $whereConditions[] = 'be.status = ?';

    $params[] = $statusFilter;

    $types .= 's';

}



if ($branchFilter !== 'all' && !empty($branchFilter)) {

    $whereConditions[] = 'be.branch_id = ?';

    $params[] = $branchFilter;

    $types .= 'i';

}



if ($categoryFilter !== 'all' && !empty($categoryFilter)) {

    $whereConditions[] = 'be.category = ?';

    $params[] = $categoryFilter;

    $types .= 's';

}



if ($dateFrom) {

    $whereConditions[] = 'be.expense_date >= ?';

    $params[] = $dateFrom;

    $types .= 's';

}



if ($dateTo) {

    $whereConditions[] = 'be.expense_date <= ?';

    $params[] = $dateTo;

    $types .= 's';

}



$whereClause = implode(' AND ', $whereConditions);

// Get total count for pagination
$countSql = "SELECT COUNT(*) as total FROM branch_expenses be WHERE $whereClause";
$countStmt = $conn->prepare($countSql);
if ($countStmt && !empty($params)) {
    $countStmt->bind_param($types, ...$params);
}
$totalRecords = 0;
if ($countStmt) {
    $countStmt->execute();
    $countResult = $countStmt->get_result();
    if ($countResult) {
        $totalRecords = $countResult->fetch_assoc()['total'];
    }
    $countStmt->close();
}
$totalPages = ceil($totalRecords / $limit);
$page = min($page, max(1, $totalPages));
$offset = ($page - 1) * $limit;

// Fetch branch expenses with pagination
$sql = "SELECT * FROM branch_expenses be WHERE $whereClause ORDER BY be.created_at DESC LIMIT ? OFFSET ?";
$params[] = $limit;
$params[] = $offset;
$types .= 'ii';



$stmt = $conn->prepare($sql);

if ($stmt && !empty($params)) {

    $stmt->bind_param($types, ...$params);

}

if ($stmt) $stmt->execute();

$result = $stmt ? $stmt->get_result() : null;



$branchExpenses = [];

if ($result) {

    while ($row = $result->fetch_assoc()) {

        $branchExpenses[] = $row;

    }

}

if ($stmt) $stmt->close();

// Get user names for cashiers
$userNames = [];
$userIds = [];
foreach ($branchExpenses as $expense) {
    if (isset($expense['submitted_by']) && !isset($userNames[$expense['submitted_by']])) {
        $userIds[] = $expense['submitted_by'];
    }
    if (isset($expense['created_by']) && !isset($userNames[$expense['created_by']])) {
        $userIds[] = $expense['created_by'];
    }
}
if (!empty($userIds)) {
    $userIds = array_unique($userIds);
    $placeholders = implode(',', array_fill(0, count($userIds), '?'));
    $userSql = "SELECT id, first_name, last_name FROM users WHERE id IN ($placeholders)";
    $userStmt = $conn->prepare($userSql);
    if ($userStmt) {
        $userStmt->bind_param(str_repeat('i', count($userIds)), ...$userIds);
        $userStmt->execute();
        $userResult = $userStmt->get_result();
        while ($userRow = $userResult->fetch_assoc()) {
            $userNames[$userRow['id']] = $userRow['first_name'] . ' ' . $userRow['last_name'];
        }
        $userStmt->close();
    }
}



// Get branches for filter dropdown

$branches = ['all' => 'All Branches'];

if (tableExists($conn, 'branches')) {

    $sql = "SELECT id, branch_name FROM branches ORDER BY branch_name";

    $result = $conn->query($sql);

    if ($result) {

        while ($row = $result->fetch_assoc()) {

            $branches[$row['id']] = $row['branch_name'];

        }

    }

}



// Get expense categories

$categories = [

    'branch_electric' => 'Branch Electric Bill',

    'branch_water' => 'Branch Water Bill', 

    'branch_maintenance' => 'Branch Maintenance',

    'motorcycle_maintenance' => 'Motorcycle Maintenance',

    'cash_advance' => 'Cash Advance',

    'subd_tickets' => 'Subdivision Tickets',

    'other' => 'Other'

];

// Handle AJAX request for expense detail
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'get_expense_detail') {
    header('Content-Type: application/json');
    $expenseId = intval($_POST['expense_id'] ?? 0);
    
    if ($expenseId <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid expense ID']);
        exit;
    }
    
    $expense = null;
    
    if (tableExists($conn, 'branch_expenses')) {
        $stmt = $conn->prepare("SELECT be.*, 
            CASE WHEN be.category = 'cash_advance' AND be.employee_id IS NOT NULL 
                THEN CONCAT(u.first_name, ' ', u.last_name) 
                ELSE NULL 
            END as employee_name
            FROM branch_expenses be 
            LEFT JOIN users u ON be.employee_id = u.id 
            WHERE be.id = ?");
        $stmt->bind_param("i", $expenseId);
        $stmt->execute();
        $result = $stmt->get_result();
        $expense = $result->fetch_assoc();
        $stmt->close();
    }
    
    if ($expense) {
        echo json_encode(['success' => true, 'data' => $expense]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Expense not found']);
    }
    exit;
}

// Handle AJAX request for updating expense status
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_expense_status') {
    header('Content-Type: application/json');

    try {
        $expenseId = intval($_POST['expense_id'] ?? 0);
        $status = $_POST['status'] ?? '';

        if ($expenseId <= 0) {
            throw new RuntimeException('Invalid expense ID');
        }

        if (!in_array($status, ['approve', 'reject'], true)) {
            throw new RuntimeException('Invalid status');
        }

        $newStatus = $status === 'approve' ? 'approved' : 'rejected';

        // Get expense details first
        $getExpense = $conn->prepare("SELECT branch_id, amount, expense_date FROM branch_expenses WHERE id = ?");
        if (!$getExpense) {
            throw new RuntimeException('Unable to load expense: ' . $conn->error);
        }

        $getExpense->bind_param("i", $expenseId);
        $getExpense->execute();
        $expenseResult = $getExpense->get_result();
        $expenseData = $expenseResult ? $expenseResult->fetch_assoc() : null;
        $getExpense->close();

        if (!$expenseData) {
            throw new RuntimeException('Expense not found');
        }

        $stmt = $conn->prepare("UPDATE branch_expenses SET status = ? WHERE id = ?");
        if (!$stmt) {
            throw new RuntimeException('Unable to update expense: ' . $conn->error);
        }

        $stmt->bind_param("si", $newStatus, $expenseId);

        if (!$stmt->execute()) {
            $error = $stmt->error;
            $stmt->close();
            throw new RuntimeException('Failed to update expense: ' . $error);
        }

        $stmt->close();

        // If approved, deduct from branch's daily revenue
        if ($status === 'approve' && $expenseData['branch_id'] && $expenseData['amount'] > 0 && tableExists($conn, 'transactions')) {
            $expenseDate = $expenseData['expense_date'] ?: date('Y-m-d');
            $branchId = (int) $expenseData['branch_id'];
            $expenseAmount = floatval($expenseData['amount']);

            // Check if there's a transaction record for this branch on this date
            $checkTrans = $conn->prepare("SELECT id, total_amount FROM transactions WHERE branch_id = ? AND DATE(created_at) = ?");
            if (!$checkTrans) {
                throw new RuntimeException('Unable to check branch revenue: ' . $conn->error);
            }

            $checkTrans->bind_param("is", $branchId, $expenseDate);
            $checkTrans->execute();
            $transResult = $checkTrans->get_result();

            if ($transResult && $transResult->num_rows > 0) {
                // Update existing transaction - subtract expense
                $transRow = $transResult->fetch_assoc();
                $newTotal = (float) $transRow['total_amount'] - $expenseAmount;
                if ($newTotal < 0) {
                    $newTotal = 0;
                }

                $updateTrans = $conn->prepare("UPDATE transactions SET total_amount = ? WHERE id = ?");
                if (!$updateTrans) {
                    throw new RuntimeException('Unable to update branch revenue: ' . $conn->error);
                }

                $updateTrans->bind_param("di", $newTotal, $transRow['id']);
                if (!$updateTrans->execute()) {
                    $error = $updateTrans->error;
                    $updateTrans->close();
                    throw new RuntimeException('Unable to update branch revenue: ' . $error);
                }
                $updateTrans->close();
            } else {
                // Create a negative transaction record for the expense.
                $insertTrans = $conn->prepare("INSERT INTO transactions (transaction_id, branch_id, total_amount, created_at) VALUES (?, ?, ?, ?)");
                if (!$insertTrans) {
                    throw new RuntimeException('Unable to record expense deduction: ' . $conn->error);
                }

                $transactionId = 'BRX-EXP-' . $expenseId . '-' . date('YmdHis');
                $negativeAmount = -$expenseAmount;
                $createdAt = $expenseDate . ' 00:00:00';
                $insertTrans->bind_param("sids", $transactionId, $branchId, $negativeAmount, $createdAt);
                if (!$insertTrans->execute()) {
                    $error = $insertTrans->error;
                    $insertTrans->close();
                    throw new RuntimeException('Unable to record expense deduction: ' . $error);
                }
                $insertTrans->close();
            }
            $checkTrans->close();
        }

        echo json_encode(['success' => true, 'message' => 'Expense updated successfully']);
    } catch (Throwable $exception) {
        http_response_code(200);
        echo json_encode(['success' => false, 'message' => $exception->getMessage()]);
    }
    exit;
}

?>

<!DOCTYPE html>

<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Tin&mig - Branch Expenses Verification</title>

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

                    <h1 class="text-xl font-bold text-gray-800">Branch Expenses Verification</h1>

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

            <!-- Summary Cards -->

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-8">

                <div class="bg-white rounded-xl shadow-sm p-6">

                    <div class="flex items-center justify-between">

                        <div>

                            <p class="text-gray-500 text-sm">Pending Verification</p>

                            <p class="text-2xl font-bold text-yellow-600 mt-1">

                                <?php 

                                $pendingCount = 0;

                                foreach ($branchExpenses as $expense) {

                                    if ($expense['status'] === 'pending') $pendingCount++;

                                }

                                echo $pendingCount; 

                                ?>

                            </p>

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

                            <p class="text-gray-500 text-sm">Approved Today</p>

                            <p class="text-2xl font-bold text-green-600 mt-1">

                                <?php 

                                $approvedToday = 0;

                                $today = date('Y-m-d');

                                foreach ($branchExpenses as $expense) {

                                    if ($expense['status'] === 'approved' && $expense['verified_at'] && date('Y-m-d', strtotime($expense['verified_at'])) === $today) {

                                        $approvedToday++;

                                    }

                                }

                                echo $approvedToday; 

                                ?>

                            </p>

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

                            <p class="text-gray-500 text-sm">Rejected Today</p>

                            <p class="text-2xl font-bold text-red-600 mt-1">

                                <?php 

                                $rejectedToday = 0;

                                foreach ($branchExpenses as $expense) {

                                    if ($expense['status'] === 'rejected' && $expense['verified_at'] && date('Y-m-d', strtotime($expense['verified_at'])) === $today) {

                                        $rejectedToday++;

                                    }

                                }

                                echo $rejectedToday; 

                                ?>

                            </p>

                        </div>

                        <div class="w-12 h-12 bg-red-100 rounded-full flex items-center justify-center">

                            <svg class="w-6 h-6 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">

                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z"></path>

                            </svg>

                        </div>

                    </div>

                </div>

                <div class="bg-white rounded-xl shadow-sm p-6">

                    <div class="flex items-center justify-between">

                        <div>

                            <p class="text-gray-500 text-sm">Total Expenses</p>

                            <p class="text-2xl font-bold text-blue-600 mt-1"><?php echo count($branchExpenses); ?></p>

                        </div>

                        <div class="w-12 h-12 bg-blue-100 rounded-full flex items-center justify-center">

                            <svg class="w-6 h-6 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">

                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>

                            </svg>

                        </div>

                    </div>

                </div>

            </div>



            <!-- Branch Expenses Table -->

            <div class="bg-white rounded-xl shadow-sm overflow-hidden">

            <div class="p-6 border-b border-gray-200">

                <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                    <h2 class="text-lg font-semibold text-gray-800">Branch Expenses</h2>
                    <div class="flex flex-col sm:flex-row items-start sm:items-center gap-3">
                        <form method="GET" class="flex flex-wrap items-center gap-3">
                            <select name="status" onchange="this.form.submit()" class="px-4 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none bg-white">
                                <option value="all" <?php echo $statusFilter === 'all' ? 'selected' : ''; ?>>All Status</option>
                                <option value="pending" <?php echo $statusFilter === 'pending' ? 'selected' : ''; ?>>Pending</option>
                                <option value="approved" <?php echo $statusFilter === 'approved' ? 'selected' : ''; ?>>Approved</option>
                                <option value="rejected" <?php echo $statusFilter === 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                            </select>
                            <select name="branch" onchange="this.form.submit()" class="px-4 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none bg-white">
                                <?php foreach ($branches as $key => $name): ?>
                                    <option value="<?php echo $key; ?>" <?php echo $branchFilter === $key ? 'selected' : ''; ?>><?php echo $name; ?></option>
                                <?php endforeach; ?>
                            </select>
                            <select name="category" onchange="this.form.submit()" class="px-4 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none bg-white">
                                <option value="all" <?php echo $categoryFilter === 'all' ? 'selected' : ''; ?>>All Categories</option>
                                <?php foreach ($categories as $key => $name): ?>
                                    <option value="<?php echo $key; ?>" <?php echo $categoryFilter === $key ? 'selected' : ''; ?>><?php echo $name; ?></option>
                                <?php endforeach; ?>
                            </select>
                            <input type="hidden" name="page" value="1">
                            <input type="hidden" name="limit" value="<?php echo $limit; ?>">
                            <?php if ($dateFrom): ?><input type="hidden" name="date_from" value="<?php echo $dateFrom; ?>"><?php endif; ?>
                            <?php if ($dateTo): ?><input type="hidden" name="date_to" value="<?php echo $dateTo; ?>"><?php endif; ?>
                        </form>
                        <div class="relative">
                            <input type="text" id="searchInput" placeholder="Search expenses..." class="w-full sm:w-48 pl-10 pr-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                            <svg class="w-5 h-5 text-gray-400 absolute left-3 top-1/2 transform -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                            </svg>
                        </div>
                    </div>
                </div>

            </div>

                

                <?php if (empty($branchExpenses)): ?>

                    <div class="px-6 py-12 text-center text-gray-500">

                        <svg class="w-12 h-12 mx-auto mb-3 text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">

                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>

                        </svg>

                        <p>No branch expenses found</p>

                    </div>

                <?php else: ?>

                    <div class="overflow-x-auto">

                        <table class="w-full">

                            <thead class="bg-gray-50">

                                <tr>

                                    <th class="px-6 py-4 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Branch</th>

                                    <th class="px-6 py-4 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Category</th>

                                    <th class="px-6 py-4 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Cashier</th>

                                    <th class="px-6 py-4 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Amount</th>

                                    <th class="px-6 py-4 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Date</th>

                                    <th class="px-6 py-4 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Status</th>

                                    <th class="px-6 py-4 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Actions</th>

                                </tr>

                            </thead>

                            <tbody class="divide-y divide-gray-200">

                                <?php foreach ($branchExpenses as $expense): ?>

                                <tr class="hover:bg-gray-50 transition-colors">

                                    <td class="px-6 py-4 text-sm text-gray-800">
                                        <?php 
                                        // Get branch name from branch_id if available
                                        if (isset($expense['branch_id']) && isset($branches[$expense['branch_id']])) {
                                            echo htmlspecialchars($branches[$expense['branch_id']]);
                                        } else {
                                            echo 'N/A';
                                        }
                                        ?>
                                    </td>

                                    <td class="px-6 py-4 text-sm text-gray-600">

                                        <?php echo htmlspecialchars($categories[$expense['category']] ?? $expense['category']); ?>

                                    </td>

                                    <td class="px-6 py-4 text-sm text-gray-600">
                                        <?php 
                                        // Display cashier name from userNames array
                                        $cashierId = $expense['submitted_by'] ?? $expense['created_by'] ?? null;
                                        if ($cashierId && isset($userNames[$cashierId])) {
                                            echo htmlspecialchars($userNames[$cashierId]);
                                        } elseif ($cashierId) {
                                            echo htmlspecialchars($cashierId);
                                        } else {
                                            echo 'N/A';
                                        }
                                        ?>
                                    </td>

                                    <td class="px-6 py-4 text-sm font-semibold text-gray-800">₱<?php echo number_format($expense['amount'], 2); ?></td>

                                    <td class="px-6 py-4 text-sm text-gray-600"><?php echo date('M d, Y', strtotime($expense['expense_date'])); ?></td>

                                    <td class="px-6 py-4 text-sm">

                                        <?php if ($expense['status'] === 'pending'): ?>

                                            <span class="px-3 py-1 text-xs font-semibold rounded-full bg-yellow-100 text-yellow-800">Pending</span>

                                        <?php elseif ($expense['status'] === 'approved'): ?>

                                            <span class="px-3 py-1 text-xs font-semibold rounded-full bg-green-100 text-green-800">Approved</span>

                                        <?php else: ?>

                                            <span class="px-3 py-1 text-xs font-semibold rounded-full bg-red-100 text-red-800">Rejected</span>

                                        <?php endif; ?>

                                    </td>

                                    <td class="px-6 py-4 text-sm">

                                        <div class="flex items-center gap-1">

                                            <button onclick="viewExpenseDetails(<?php echo $expense['id']; ?>)" class="p-2 text-blue-600 hover:bg-blue-50 rounded-lg transition-colors" title="View Details">

                                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">

                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>

                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path>

                                                </svg>

                                            </button>

                                            <?php if ($expense['status'] === 'pending'): ?>

                                                <button onclick="verifyExpense(<?php echo $expense['id']; ?>, 'approve')" class="p-2 text-green-600 hover:bg-green-50 rounded-lg transition-colors" title="Approve">

                                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">

                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>

                                                    </svg>

                                                </button>

                                                <button onclick="verifyExpense(<?php echo $expense['id']; ?>, 'reject')" class="p-2 text-red-600 hover:bg-red-50 rounded-lg transition-colors" title="Reject">

                                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">

                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>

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



            <!-- Pagination -->
            <div class="px-6 py-4 border-t border-gray-200 flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                <div class="flex items-center gap-4">
                    <p class="text-sm text-gray-600">
                        Showing <?php echo $totalRecords > 0 ? (($page - 1) * $limit + 1) : 0; ?> - <?php echo min($page * $limit, $totalRecords); ?> of <?php echo $totalRecords; ?> entries
                    </p>
                    <select id="limitSelect" onchange="changeLimit(this.value)" class="text-sm border border-gray-300 rounded-lg px-3 py-1 focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                        <option value="10" <?php echo $limit == 10 ? 'selected' : ''; ?>>10 per page</option>
                        <option value="25" <?php echo $limit == 25 ? 'selected' : ''; ?>>25 per page</option>
                        <option value="50" <?php echo $limit == 50 ? 'selected' : ''; ?>>50 per page</option>
                        <option value="100" <?php echo $limit == 100 ? 'selected' : ''; ?>>100 per page</option>
                    </select>
                </div>
                <?php if ($totalPages > 1): ?>
                <div class="flex items-center gap-2">
                    <?php
                    // Build query string for pagination links (preserve filters)
                    $queryParams = [];
                    if ($statusFilter !== 'all') $queryParams['status'] = $statusFilter;
                    if ($branchFilter !== 'all') $queryParams['branch'] = $branchFilter;
                    if ($categoryFilter !== 'all') $queryParams['category'] = $categoryFilter;
                    if ($dateFrom) $queryParams['date_from'] = $dateFrom;
                    if ($dateTo) $queryParams['date_to'] = $dateTo;
                    $queryParams['limit'] = $limit;
                    
                    $baseQuery = !empty($queryParams) ? http_build_query($queryParams) . '&' : '';
                    
                    // Previous button
                    if ($page > 1): ?>
                        <a href="?<?php echo $baseQuery; ?>page=<?php echo $page - 1; ?>" class="px-3 py-1 text-sm border border-gray-300 rounded-lg hover:bg-gray-100 text-gray-700 transition-colors">
                            Previous
                        </a>
                    <?php else: ?>
                        <span class="px-3 py-1 text-sm border border-gray-200 rounded-lg text-gray-400 cursor-not-allowed">Previous</span>
                    <?php endif; ?>
                    
                    <?php
                    // Page numbers
                    $startPage = max(1, $page - 2);
                    $endPage = min($totalPages, $page + 2);
                    
                    if ($startPage > 1): ?>
                        <a href="?<?php echo $baseQuery; ?>page=1" class="px-3 py-1 text-sm border border-gray-300 rounded-lg hover:bg-gray-100 text-gray-700 transition-colors">1</a>
                        <?php if ($startPage > 2): ?>
                            <span class="px-2 text-gray-500">...</span>
                        <?php endif; ?>
                    <?php endif; ?>
                    
                    <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
                        <?php if ($i == $page): ?>
                            <span class="px-3 py-1 text-sm bg-blue-600 text-white rounded-lg font-medium"><?php echo $i; ?></span>
                        <?php else: ?>
                            <a href="?<?php echo $baseQuery; ?>page=<?php echo $i; ?>" class="px-3 py-1 text-sm border border-gray-300 rounded-lg hover:bg-gray-100 text-gray-700 transition-colors"><?php echo $i; ?></a>
                        <?php endif; ?>
                    <?php endfor; ?>
                    
                    <?php if ($endPage < $totalPages): ?>
                        <?php if ($endPage < $totalPages - 1): ?>
                            <span class="px-2 text-gray-500">...</span>
                        <?php endif; ?>
                        <a href="?<?php echo $baseQuery; ?>page=<?php echo $totalPages; ?>" class="px-3 py-1 text-sm border border-gray-300 rounded-lg hover:bg-gray-100 text-gray-700 transition-colors"><?php echo $totalPages; ?></a>
                    <?php endif; ?>
                    
                    <?php // Next button
                    if ($page < $totalPages): ?>
                        <a href="?<?php echo $baseQuery; ?>page=<?php echo $page + 1; ?>" class="px-3 py-1 text-sm border border-gray-300 rounded-lg hover:bg-gray-100 text-gray-700 transition-colors">
                            Next
                        </a>
                    <?php else: ?>
                        <span class="px-3 py-1 text-sm border border-gray-200 rounded-lg text-gray-400 cursor-not-allowed">Next</span>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>

                <?php endif; ?>

            </div>

            </main>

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



        // Change items per page
        function changeLimit(newLimit) {
            const url = new URL(window.location.href);
            url.searchParams.set('limit', newLimit);
            url.searchParams.set('page', 1);
            window.location.href = url.toString();
        }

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



        // View Expense Details

        function viewExpenseDetails(expenseId) {
            // Show loading state
            Swal.fire({
                title: 'Loading...',
                text: 'Fetching expense details',
                allowOutsideClick: false,
                didOpen: () => {
                    Swal.showLoading();
                }
            });

            // Fetch expense details via AJAX
            const formData = new FormData();
            formData.append('action', 'get_expense_detail');
            formData.append('expense_id', expenseId);

            fetch('branch_expenses.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success && data.data) {
                    const expense = data.data;
                    const categoryLabels = {
                        'branch_electric': 'Branch Electric Bill',
                        'branch_water': 'Branch Water Bill',
                        'branch_maintenance': 'Branch Maintenance',
                        'motorcycle_maintenance': 'Motorcycle Maintenance',
                        'cash_advance': 'Cash Advance',
                        'subd_tickets': 'Subdivision Tickets',
                        'other': 'Other'
                    };
                    
                    const statusLabels = {
                        'pending': 'Pending',
                        'approved': 'Approved',
                        'rejected': 'Rejected'
                    };
                    
                    const statusColors = {
                        'pending': 'bg-yellow-100 text-yellow-800',
                        'approved': 'bg-green-100 text-green-800',
                        'rejected': 'bg-red-100 text-red-800'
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
                            ${expense.category === 'cash_advance' && expense.employee_name ? `
                            <div style="margin-bottom: 12px;">
                                <strong style="color: #6b7280;">Employee:</strong>
                                <span style="float: right; font-weight: 600; color: #059669;">${expense.employee_name}</span>
                            </div>
                            ` : ''}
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
                                <span style="float: right; padding: 4px 12px; border-radius: 20px; font-size: 12px; font-weight: 600;" class="${statusColors[expense.status] || 'bg-gray-100 text-gray-800'}">${statusLabels[expense.status] || expense.status || 'N/A'}</span>
                            </div>
                            ${expense.receipt_image ? `
                            <div style="margin-bottom: 12px;">
                                <strong style="color: #6b7280;">Receipt:</strong>
                                <div style="margin-top: 8px; text-align: center;">
                                    <img src="../assets/uploads/paymentproof/${expense.receipt_image}" alt="Receipt" style="max-width: 100%; max-height: 200px; border-radius: 8px;">
                                </div>
                            </div>
                            ` : ''}
                            ${expense.notes ? `
                            <div style="margin-bottom: 12px;">
                                <strong style="color: #6b7280;">Notes:</strong>
                                <div style="margin-top: 4px; background: #f9fafb; padding: 8px; border-radius: 6px; font-size: 14px;">${expense.notes}</div>
                            </div>
                            ` : ''}
                            <div style="margin-bottom: 12px;">
                                <strong style="color: #6b7280;">Submitted:</strong>
                                <span style="float: right;">${expense.created_at ? new Date(expense.created_at).toLocaleString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : 'N/A'}</span>
                            </div>
                            ${expense.verified_at ? `
                            <div style="margin-bottom: 12px;">
                                <strong style="color: #6b7280;">Verified:</strong>
                                <span style="float: right;">${new Date(expense.verified_at).toLocaleString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' })}</span>
                            </div>
                            ` : ''}
                        </div>
                    `;

                    Swal.fire({
                        title: 'Branch Expense Details',
                        html: html,
                        width: '500px',
                        confirmButtonText: 'Close',
                        confirmButtonColor: '#1877f2'
                    });
                } else {
                    Swal.fire({
                        title: 'Error',
                        text: data.message || 'Failed to fetch expense details',
                        icon: 'error',
                        confirmButtonText: 'Close',
                        confirmButtonColor: '#ef4444'
                    });
                }
            })
            .catch(error => {
                console.error('Error:', error);
                Swal.fire({
                    title: 'Error',
                    text: 'Failed to fetch expense details. Please try again.',
                    icon: 'error',
                    confirmButtonText: 'Close',
                    confirmButtonColor: '#ef4444'
                });
            });
        }



        // Verify Expense

        function verifyExpense(expenseId, action) {

            Swal.fire({

                title: action === 'approve' ? 'Approve Expense?' : 'Reject Expense?',

                text: `This expense will be ${action}d.`,

                icon: 'question',

                showCancelButton: true,

                confirmButtonColor: action === 'approve' ? '#10b981' : '#ef4444',

                cancelButtonColor: '#6b7280',

                confirmButtonText: action === 'approve' ? 'Approve' : 'Reject'

            }).then((result) => {

                if (result.isConfirmed) {

                    const formData = new FormData();
                    formData.append('action', 'update_expense_status');
                    formData.append('expense_id', expenseId);
                    formData.append('status', action);

                    fetch('branch_expenses.php', {
                        method: 'POST',
                        body: formData
                    })
                    .then(async response => {
                        const text = await response.text();
                        try {
                            return JSON.parse(text);
                        } catch (error) {
                            console.error('Server response:', text);
                            throw new Error('Server returned an invalid response.');
                        }
                    })
                    .then(data => {
                        if (data.success) {
                            Swal.fire({
                                icon: 'success',
                                title: 'Success',
                                text: `Expense ${action}d successfully!`,
                                confirmButtonColor: '#10b981'
                            }).then(() => {
                                window.location.reload();
                            });
                        } else {
                            Swal.fire({
                                icon: 'error',
                                title: 'Error',
                                text: data.message || 'Failed to update expense',
                                confirmButtonColor: '#dc2626'
                            });
                        }
                    })
                    .catch(error => {
                        Swal.fire({
                            icon: 'error',
                            title: 'Error',
                            text: error.message || 'Failed to update expense',
                            confirmButtonColor: '#dc2626'
                        });
                    });
                }

            });

        }

    </script>

</body>

</html>

