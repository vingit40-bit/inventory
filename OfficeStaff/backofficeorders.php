<?php
session_start();

// Check if user is logged in and is office staff
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['user_role'] !== 'officestaff') {
    header('Location: ../index.php');
    exit();
}

require_once '../config/connect.php';

// Get branch information for office staff
$branchId = (int) ($_SESSION['user_branch_id'] ?? 0);
$branchName = trim((string) ($_SESSION['user_branch_name'] ?? ''));

$message = $_SESSION['message'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['message'], $_SESSION['error']);

function tableExists($conn, $table) {
    $result = $conn->query("SHOW TABLES LIKE '$table'");
    return $result && $result->num_rows > 0;
}

function parsePaymentDetails($raw) {
    $details = json_decode((string) $raw, true);
    return is_array($details) ? $details : [];
}

function getCreditStatusData($order) {
    $details = parsePaymentDetails($order['payment_details'] ?? '');
    $totalAmount = (float) ($order['total_amount'] ?? 0);
    $downpayment = isset($details['downpayment']) ? (float) $details['downpayment'] : 0.0;
    $remainingBalance = isset($details['remaining_balance']) ? (float) $details['remaining_balance'] : max(0, $totalAmount - $downpayment);

    $status = 'n/a';
    $label = 'Not Applicable';

    if (($order['payment_type'] ?? '') === 'credit') {
        $status = 'settled';
        $label = 'Settled';
        if ($remainingBalance > 0.009) {
            if ($downpayment > 0) {
                $status = 'partial';
                $label = 'Partially Paid';
            } else {
                $status = 'unpaid';
                $label = 'Unpaid';
            }
        }
    }

    return [
        'downpayment' => $downpayment,
        'remaining_balance' => round($remainingBalance, 2),
        'status' => $status,
        'label' => $label,
        'notes' => trim((string) ($details['notes'] ?? '')),
    ];
}

// Filters
$branchFilter = $_GET['branch'] ?? 'all';
$searchTerm = $_GET['search'] ?? '';
$dateFrom = $_GET['date_from'] ?? '';
$dateTo = $_GET['date_to'] ?? '';

// Pagination
$itemsPerPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 10;
if ($itemsPerPage < 1 || $itemsPerPage > 100) $itemsPerPage = 10;
$currentPage = isset($_GET['page']) ? (int)$_GET['page'] : 1;
if ($currentPage < 1) $currentPage = 1;
$offset = ($currentPage - 1) * $itemsPerPage;

// KPI Data
$pendingOrders = 0;
$processingOrders = 0;
$completedToday = 0;
$returnOrders = 0;

if (tableExists($conn, 'transactions')) {
    $r = $conn->query("SELECT COUNT(*) as c FROM transactions WHERE created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)");
    if ($r) $pendingOrders = $r->fetch_assoc()['c'];
    
    $r = $conn->query("SELECT COUNT(*) as c FROM transactions WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) AND created_at < DATE_SUB(NOW(), INTERVAL 1 HOUR)");
    if ($r) $processingOrders = $r->fetch_assoc()['c'];

    $r = $conn->query("SELECT COUNT(*) as c FROM transactions WHERE DATE(created_at) = CURDATE()");
    if ($r) $completedToday = $r->fetch_assoc()['c'];
    
    // Credit/Utang orders (pending payments)
    $r = $conn->query("SELECT COUNT(*) as c FROM transactions WHERE payment_type = 'credit'");
    if ($r) $returnOrders = $r->fetch_assoc()['c'];
}

// Branches for filter
$branches = [];
if (tableExists($conn, 'branches')) {
    $r = $conn->query("SELECT id, branch_code, branch_name FROM branches ORDER BY branch_name");
    if ($r) while ($row = $r->fetch_assoc()) $branches[$row['id']] = $row['branch_name'];
}

// Get Orders
$orders = [];
$totalFilteredOrders = 0;
if (tableExists($conn, 'transactions')) {
    // Build WHERE clause for both count and data queries
    $whereClause = "WHERE 1=1";
    $params = [];
    $types = '';

    // Note: Removed automatic branch restriction to allow office staff to see all orders
    // Branch filtering is now only applied when manually selected via the branch filter dropdown

    if ($branchFilter !== 'all' && !empty($branchFilter)) {
        $whereClause .= " AND t.branch_id = ?";
        $params[] = $branchFilter;
        $types .= 'i';
    }
    if (!empty($dateFrom)) {
        $whereClause .= " AND DATE(t.created_at) >= ?";
        $params[] = $dateFrom;
        $types .= 's';
    }
    if (!empty($dateTo)) {
        $whereClause .= " AND DATE(t.created_at) <= ?";
        $params[] = $dateTo;
        $types .= 's';
    }
    if (!empty($searchTerm)) {
        $whereClause .= " AND (t.transaction_id LIKE ? OR c.name LIKE ? OR t.order_notes LIKE ?)";
        $p = "%$searchTerm%";
        $params = array_merge($params, [$p, $p, $p]);
        $types .= 'sss';
    }

    // Get total count for pagination
    $countSql = "SELECT COUNT(*) as total FROM transactions t 
                 LEFT JOIN customers c ON t.customer_id = c.id
                 $whereClause";
    $countStmt = $conn->prepare($countSql);
    if ($countStmt) {
        if (!empty($params)) $countStmt->bind_param($types, ...$params);
        $countStmt->execute();
        $countResult = $countStmt->get_result();
        $totalFilteredOrders = $countResult->fetch_assoc()['total'];
        $countStmt->close();
    }

    // Calculate total pages
    $totalPages = ceil($totalFilteredOrders / $itemsPerPage);
    if ($currentPage > $totalPages && $totalPages > 0) {
        $currentPage = $totalPages;
        $offset = ($currentPage - 1) * $itemsPerPage;
    }

    // Get paginated orders
    $sql = "SELECT t.*, 
            b.branch_name, 
            CONCAT_WS(' ', u.first_name, u.last_name) as created_by_name,
            c.name as display_customer_name,
            c.phone as display_customer_phone,
            c.address as display_customer_address,
            c.id as customer_id,
            (SELECT COUNT(*) FROM transaction_items ti WHERE ti.transaction_id = t.id) as item_count
            FROM transactions t
            LEFT JOIN branches b ON t.branch_id = b.id
            LEFT JOIN users u ON t.created_by = u.id
            LEFT JOIN customers c ON t.customer_id = c.id
            $whereClause
            ORDER BY t.created_at DESC
            LIMIT ? OFFSET ?";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $pagParams = array_merge($params, [$itemsPerPage, $offset]);
        $pagTypes = $types . 'ii';
        if (!empty($pagParams)) $stmt->bind_param($pagTypes, ...$pagParams);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $creditData = getCreditStatusData($row);
                $row['credit_downpayment'] = $creditData['downpayment'];
                $row['credit_remaining_balance'] = $creditData['remaining_balance'];
                $row['credit_status'] = $creditData['status'];
                $row['credit_status_label'] = $creditData['label'];
                $row['credit_notes'] = $creditData['notes'];
                $orders[] = $row;
            }
        } else {
            error_log("Error fetching orders result: " . $conn->error);
        }
        $stmt->close();
    } else {
        error_log("Error preparing orders query: " . $conn->error);
    }
}

// Orders by branch statistics
$branchStats = [];
if (tableExists($conn, 'transactions')) {
    $r = $conn->query("SELECT b.branch_name, COUNT(t.id) as order_count 
                       FROM branches b 
                       LEFT JOIN transactions t ON b.id = t.branch_id 
                       GROUP BY b.id, b.branch_name 
                       ORDER BY order_count DESC");
    if ($r) while ($row = $r->fetch_assoc()) $branchStats[] = $row;
}

// Recent activity
$recentActivity = [];
if (tableExists($conn, 'transactions')) {
    $r = $conn->query("SELECT t.transaction_id, t.payment_type, t.total_amount, t.created_at, b.branch_name, c.name as customer_name
                       FROM transactions t LEFT JOIN branches b ON t.branch_id = b.id LEFT JOIN customers c ON t.customer_id = c.id
                       ORDER BY t.created_at DESC LIMIT 5");
    if ($r) while ($row = $r->fetch_assoc()) $recentActivity[] = $row;
}

// Handle AJAX request for order detail
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'get_order_detail') {
    header('Content-Type: application/json');
    $orderId = intval($_POST['order_id'] ?? 0);
    
    if ($orderId <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid order ID']);
        exit;
    }
    
    $order = null;
    $items = [];
    
    if (tableExists($conn, 'transactions')) {
        $stmt = $conn->prepare("SELECT t.*, b.branch_name FROM transactions t LEFT JOIN branches b ON t.branch_id = b.id WHERE t.id = ?");
        $stmt->bind_param("i", $orderId);
        $stmt->execute();
        $result = $stmt->get_result();
        $order = $result->fetch_assoc();
        $stmt->close();
        
        if ($order && tableExists($conn, 'transaction_items')) {
            $stmt = $conn->prepare("SELECT ti.*, p.name as product_name FROM transaction_items ti LEFT JOIN products p ON ti.product_id = p.id WHERE ti.transaction_id = ?");
            $stmt->bind_param("i", $orderId);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $items[] = [
                    'product_id' => $row['product_id'],
                    'name' => $row['product_name'] ?? 'Unknown Product',
                    'quantity' => $row['quantity'],
                    'price' => $row['price'],
                    'subtotal' => $row['subtotal'],
                ];
            }
            $stmt->close();
        }
    }
    
    if ($order) {
        $creditData = getCreditStatusData($order);
        $order['credit_downpayment'] = $creditData['downpayment'];
        $order['credit_remaining_balance'] = $creditData['remaining_balance'];
        $order['credit_status'] = $creditData['status'];
        $order['credit_status_label'] = $creditData['label'];
        $order['credit_notes'] = $creditData['notes'];
        $order['items'] = $items;
        
        // Parse payment_details JSON
        $order['payment_details'] = parsePaymentDetails($order['payment_details'] ?? '');
        
        echo json_encode(['success' => true, 'data' => $order]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Order not found']);
    }
    exit;
}

// Get current user info
$currentUser = $_SESSION['user_name'] ?? ($_SESSION['user_first_name'] ?? 'Office Staff');
$userInitials = 'OS';
if (!empty($_SESSION['user_first_name'])) {
    $userInitials = strtoupper(substr($_SESSION['user_first_name'], 0, 1));
    if (!empty($_SESSION['user_last_name'])) $userInitials .= strtoupper(substr($_SESSION['user_last_name'], 0, 1));
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tin&mig - Back-Office Orders</title>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>🔥</text></svg>">
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        poppins: ['Poppins', 'sans-serif'],
                    },
                    colors: {
                        primary: '#1877f2',
                        primaryHover: '#166fe5',
                    },
                    spacing: {
                        'compact': '0.75rem',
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
        .kpi-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(0, 0, 0, 0.1);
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
    </style>
</head>
<body class="bg-gray-50">
    <!-- Mobile Sidebar Overlay -->
    <div id="sidebarOverlay" class="fixed inset-0 bg-black/50 z-40 hidden lg:hidden"></div>
    
    <div class="flex h-screen overflow-hidden">
        <?php include '../includes/staffsidebar.php'; ?>

        <!-- Main Content -->
        <div class="flex-1 flex flex-col overflow-hidden">
            <!-- Top Navbar -->
            <header class="bg-white shadow-sm px-4 lg:px-6 py-3 lg:py-4 flex items-center justify-between gap-4">
                <div class="flex items-center flex-1 min-w-0 gap-3">
                    <button id="sidebarToggle" class="lg:hidden p-2 rounded-lg hover:bg-gray-100 flex-shrink-0" type="button">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path>
                        </svg>
                    </button>
                    <h1 class="text-xl font-bold text-gray-800">Orders</h1>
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
                                <?php echo $userInitials; ?>
                            </div>
                            <span class="text-sm font-medium text-gray-700 hidden lg:block"><?php echo htmlspecialchars($currentUser); ?></span>
                            <svg class="w-4 h-4 text-gray-500 hidden lg:block" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                            </svg>
                        </button>
                    </div>
                </div>
            </header>

            <!-- Dashboard Content -->
            <main class="flex-1 overflow-y-auto p-6 bg-gray-50">
                <!-- Page Title -->
                <div class="mb-6">
                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                        <div>
                            <h2 class="text-2xl font-bold text-gray-800">Back-Office Orders</h2>
                            <p class="text-gray-500 text-sm">Manage and process customer orders from various channels.</p>
                        </div>
                        <form method="GET" class="relative w-48 flex-shrink-0">
                            <select name="branch" onchange="this.form.submit()" class="w-full pl-3 pr-8 py-2 bg-white border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 focus:border-primary transition-all appearance-none cursor-pointer">
                                <option value="all" <?php echo $branchFilter === 'all' ? 'selected' : ''; ?>>All Branches</option>
                                <?php foreach ($branches as $id => $name): ?>
                                    <option value="<?php echo $id; ?>" <?php echo $branchFilter == $id ? 'selected' : ''; ?>><?php echo htmlspecialchars($name); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <svg class="w-4 h-4 absolute right-3 top-1/2 transform -translate-y-1/2 text-gray-400 pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                            </svg>
                        </form>
                    </div>
                </div>

                <!-- KPI Cards -->
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Processing</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo number_format($processingOrders); ?></p>
                                <p class="text-xs text-blue-500 mt-1">In progress</p>
                            </div>
                            <div class="w-12 h-12 bg-blue-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-2">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Completed Today</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo number_format($completedToday); ?></p>
                                <p class="text-xs text-green-500 mt-1">Today's transactions</p>
                            </div>
                            <div class="w-12 h-12 bg-green-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-2">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Credit/Utang</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo number_format($returnOrders); ?></p>
                                <p class="text-xs text-red-500 mt-1">Pending payments</p>
                            </div>
                            <div class="w-12 h-12 bg-red-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Orders Table -->
                <div class="bg-white rounded-2xl shadow-sm mb-6 fade-in">
                    <div class="p-6 border-b border-gray-200">
                        <form method="GET" class="flex items-center justify-between flex-wrap gap-3">
                            <h3 class="text-lg font-semibold text-gray-800">Recent Orders</h3>
                            <div class="flex items-center space-x-2 flex-wrap gap-2">
                                <input type="hidden" name="page" value="1">
                                <input type="text" name="search" value="<?php echo htmlspecialchars($searchTerm); ?>" placeholder="Search orders..." class="px-3 py-2 bg-gray-100 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 w-64">
                                <input type="hidden" name="branch" value="<?php echo htmlspecialchars($branchFilter); ?>">
                                <button type="submit" class="px-3 py-2 bg-primary text-white rounded-xl text-sm hover:bg-primaryHover">Search</button>
                                <?php if ($searchTerm): ?>
                                    <a href="backofficeorders.php?branch=<?php echo urlencode($branchFilter); ?>" class="px-3 py-2 bg-gray-200 text-gray-700 rounded-xl text-sm hover:bg-gray-300">Clear</a>
                                <?php endif; ?>
                            </div>
                        </form>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Order ID</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Customer</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Contact</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Order Details</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Branch</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Date</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200">
                                <?php if (empty($orders)): ?>
                                <tr>
                                    <td colspan="7" class="px-6 py-8 text-center text-gray-500">
                                        <svg class="w-12 h-12 mx-auto mb-3 text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01"></path>
                                        </svg>
                                        <p>No orders found</p>
                                    </td>
                                </tr>
                                <?php else: ?>
                                    <?php foreach ($orders as $order): ?>
                                    <?php
                                        $customerName = $order['display_customer_name'] ?? 'Walk-in';
                                        $customerPhone = $order['display_customer_phone'] ?? 'N/A';
                                        $customerAddress = $order['display_customer_address'] ?? 'N/A';
                                        $customerId = $order['customer_id'] ?? null;
                                        $itemCount = $order['item_count'] ?? 0;
                                        $branchName = $order['branch_name'] ?? 'No Branch';
                                        $createdAt = $order['created_at'] ?? '';
                                        
                                        // Determine if walk-in
                                        $isWalkIn = ($customerId === null || empty($customerName) || $customerName === 'Walk-in');
                                    ?>
                                    <tr class="hover:bg-gray-50 transition-colors">
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <span class="text-sm font-medium text-primary"><?php echo htmlspecialchars($order['transaction_id']); ?></span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <div class="flex items-center">
                                                <div class="w-8 h-8 bg-primary rounded-full flex items-center justify-center text-white font-semibold text-xs mr-2">
                                                    <?php echo strtoupper(substr($customerName, 0, 1)); ?>
                                                </div>
                                                <div>
                                                    <span class="text-sm text-gray-700"><?php echo htmlspecialchars($customerName); ?></span>
                                                    <?php if ($isWalkIn): ?>
                                                        <span class="ml-2 px-2 py-0.5 text-xs font-medium bg-gray-200 text-gray-600 rounded-full">Walk-in</span>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600">
                                            <div>
                                                <div><?php echo htmlspecialchars($customerPhone); ?></div>
                                                <?php if ($customerAddress && $customerAddress !== 'N/A'): ?>
                                                    <div class="text-xs text-gray-400"><?php echo htmlspecialchars($customerAddress); ?></div>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo $itemCount; ?> item<?php echo $itemCount != 1 ? 's' : ''; ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo htmlspecialchars($branchName); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo date('M d, H:i', strtotime($createdAt)); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            <button onclick="viewOrderDetail(<?php echo $order['id']; ?>)" class="text-primary hover:text-primaryHover font-medium">View</button>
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
                            Showing <?php echo min($currentPage * $itemsPerPage, $totalFilteredOrders); ?> of <?php echo $totalFilteredOrders; ?> entries
                        </div>

                        <?php if ($totalPages > 1): ?>
                        <div class="flex items-center gap-1">
                            <!-- Previous Button -->
                            <a href="?page=<?php echo max(1, $currentPage - 1); ?>&per_page=<?php echo $itemsPerPage; ?>&search=<?php echo htmlspecialchars($searchTerm); ?>&branch=<?php echo $branchFilter; ?>&date_from=<?php echo $dateFrom; ?>&date_to=<?php echo $dateTo; ?>" 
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
                                <a href="?page=1&per_page=<?php echo $itemsPerPage; ?>&search=<?php echo htmlspecialchars($searchTerm); ?>&branch=<?php echo $branchFilter; ?>&date_from=<?php echo $dateFrom; ?>&date_to=<?php echo $dateTo; ?>" class="w-8 h-8 flex items-center justify-center text-sm font-medium text-gray-600 hover:text-blue-600 transition-colors">1</a>
                                <?php if ($startPage > 2): ?>
                                    <span class="w-8 h-8 flex items-center justify-center text-sm text-gray-400">...</span>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
                                <?php if ($i == $currentPage): ?>
                                    <span class="w-8 h-8 flex items-center justify-center text-sm font-medium text-white bg-blue-500 rounded"><?php echo $i; ?></span>
                                <?php else: ?>
                                    <a href="?page=<?php echo $i; ?>&per_page=<?php echo $itemsPerPage; ?>&search=<?php echo htmlspecialchars($searchTerm); ?>&branch=<?php echo $branchFilter; ?>&date_from=<?php echo $dateFrom; ?>&date_to=<?php echo $dateTo; ?>" class="w-8 h-8 flex items-center justify-center text-sm font-medium text-gray-600 hover:text-blue-600 transition-colors"><?php echo $i; ?></a>
                                <?php endif; ?>
                            <?php endfor; ?>

                            <?php if ($endPage < $totalPages): ?>
                                <?php if ($endPage < $totalPages - 1): ?>
                                    <span class="w-8 h-8 flex items-center justify-center text-sm text-gray-400">...</span>
                                <?php endif; ?>
                                <a href="?page=<?php echo $totalPages; ?>&per_page=<?php echo $itemsPerPage; ?>&search=<?php echo htmlspecialchars($searchTerm); ?>&branch=<?php echo $branchFilter; ?>&date_from=<?php echo $dateFrom; ?>&date_to=<?php echo $dateTo; ?>" class="w-8 h-8 flex items-center justify-center text-sm font-medium text-gray-600 hover:text-blue-600 transition-colors"><?php echo $totalPages; ?></a>
                            <?php endif; ?>

                            <!-- Next Button -->
                            <a href="?page=<?php echo min($totalPages, $currentPage + 1); ?>&per_page=<?php echo $itemsPerPage; ?>&search=<?php echo htmlspecialchars($searchTerm); ?>&branch=<?php echo $branchFilter; ?>&date_from=<?php echo $dateFrom; ?>&date_to=<?php echo $dateTo; ?>" 
                               class="w-8 h-8 flex items-center justify-center text-gray-500 hover:text-gray-700 transition-colors <?php echo $currentPage >= $totalPages ? 'opacity-30 pointer-events-none' : ''; ?>">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path>
                                </svg>
                            </a>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Order Statistics -->
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 fade-in fade-in-delay-1">
                    <!-- Orders by Branch -->
                    <div class="bg-white rounded-2xl shadow-sm p-6">
                        <h3 class="text-lg font-semibold text-gray-800 mb-4">Orders by Branch</h3>
                        <div class="space-y-4">
                            <?php 
                            $maxOrders = max(array_column($branchStats, 'order_count'));
                            $colors = ['bg-primary', 'bg-green-500', 'bg-blue-500', 'bg-orange-500', 'bg-purple-500'];
                            $colorIndex = 0;
                            foreach ($branchStats as $index => $branch): 
                                $percentage = $maxOrders > 0 ? ($branch['order_count'] / $maxOrders * 100) : 0;
                                $color = $colors[$colorIndex % count($colors)];
                            ?>
                            <div>
                                <div class="flex items-center justify-between mb-2">
                                    <span class="text-sm text-gray-600"><?php echo htmlspecialchars($branch['branch_name']); ?></span>
                                    <span class="text-sm font-semibold text-gray-800"><?php echo number_format($branch['order_count']); ?></span>
                                </div>
                                <div class="w-full bg-gray-200 rounded-full h-2">
                                    <div class="<?php echo $color; ?> h-2 rounded-full" style="width: <?php echo $percentage; ?>%"></div>
                                </div>
                            </div>
                            <?php 
                            $colorIndex++;
                            endforeach; 
                            ?>
                            <?php if (empty($branchStats)): ?>
                                <p class="text-sm text-gray-500 text-center py-4">No branch data available</p>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Recent Activity -->
                    <div class="bg-white rounded-2xl shadow-sm p-6">
                        <h3 class="text-lg font-semibold text-gray-800 mb-4">Recent Activity</h3>
                        <div class="space-y-3">
                            <?php if (empty($recentActivity)): ?>
                            <p class="text-sm text-gray-500 text-center py-4">No recent activity</p>
                            <?php else: ?>
                                <?php foreach ($recentActivity as $activity):
                                    $pt = $activity['payment_type'] ?? 'cash';
                                    if ($pt === 'cash') {
                                        $actIcon = 'bg-green-100 text-green-600';
                                    } elseif ($pt === 'borrowed') {
                                        $actIcon = 'bg-orange-100 text-orange-600';
                                    } elseif ($pt === 'paid' || $pt === 'partial') {
                                        $actIcon = 'bg-green-100 text-green-600';
                                    } else {
                                        $actIcon = 'bg-blue-100 text-primary';
                                    }
                                    $actBranch = $activity['branch_name'] ?? 'No Branch';
                                    $actCustomer = $activity['customer_name'] ?? 'Walk-in';
                                    $timeAgo = '';
                                    $created = strtotime($activity['created_at']);
                                    $diff = time() - $created;
                                    if ($diff < 60) $timeAgo = 'Just now';
                                    elseif ($diff < 3600) $timeAgo = floor($diff/60) . ' min ago';
                                    elseif ($diff < 86400) $timeAgo = floor($diff/3600) . ' hr ago';
                                    else $timeAgo = date('M d', $created);
                                ?>
                                <div class="flex items-center p-3 bg-gray-50 rounded-xl hover:bg-gray-100 transition-colors">
                                    <div class="w-10 h-10 <?php echo explode(' ', $actIcon)[0]; ?> rounded-lg flex items-center justify-center mr-3 flex-shrink-0">
                                        <svg class="w-5 h-5 <?php echo explode(' ', $actIcon)[1]; ?>" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                        </svg>
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <p class="text-sm font-medium text-gray-800 truncate"><?php echo htmlspecialchars($activity['transaction_id']); ?> • ₱<?php echo number_format($activity['total_amount'], 2); ?></p>
                                        <p class="text-xs text-gray-500"><?php echo htmlspecialchars($actCustomer); ?> • <?php echo htmlspecialchars($actBranch); ?> • <?php echo $timeAgo; ?></p>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <!-- Order Detail Modal -->
    <div id="orderDetailModal" class="fixed inset-0 bg-black/50 z-50 hidden flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl w-full max-w-lg max-h-[85vh] overflow-y-auto shadow-xl">
            <div class="p-6">
                <div class="flex items-center justify-between mb-4">
                    <h3 class="text-lg font-semibold text-gray-800">Order Details</h3>
                    <button onclick="closeOrderModal()" class="p-2 hover:bg-gray-100 rounded-lg transition-colors">
                        <svg class="w-5 h-5 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                        </svg>
                    </button>
                </div>
                <div id="orderDetailContent" class="space-y-4">
                    <p class="text-gray-500 text-sm">Loading...</p>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
        // Sidebar Toggle for Mobile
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
        }

        // SweetAlert messages
        <?php if ($message): ?>
        Swal.fire({ icon: 'success', title: '<?php echo htmlspecialchars($message); ?>', toast: true, position: 'top-end', showConfirmButton: false, timer: 3000, timerProgressBar: true });
        <?php endif; ?>
        <?php if ($error): ?>
        Swal.fire({ icon: 'error', title: '<?php echo htmlspecialchars($error); ?>', toast: true, position: 'top-end', showConfirmButton: false, timer: 3000, timerProgressBar: true });
        <?php endif; ?>

        // Order Detail Modal
        function viewOrderDetail(orderId) {
            const modal = document.getElementById('orderDetailModal');
            const content = document.getElementById('orderDetailContent');
            content.innerHTML = '<p class="text-gray-500 text-sm text-center py-8">Loading order details...</p>';
            modal.classList.remove('hidden');

            // Fetch order details via AJAX
            const formData = new FormData();
            formData.append('action', 'get_order_detail');
            formData.append('order_id', orderId);

            fetch('backofficeorders.php', { method: 'POST', body: formData })
                .then(r => r.json())
                .then(data => {
                    if (data.success) {
                        const d = data.data;
                        const paymentLabels = { cash: 'Cash', ewallet: 'E-Wallet', split: 'Split', credit: 'Credit', borrowed: 'Borrowed', paid: 'Paid', partial: 'Partial' };
                        const paymentColors = { cash: 'bg-green-100 text-green-700', ewallet: 'bg-purple-100 text-purple-700', split: 'bg-blue-100 text-blue-700', credit: 'bg-yellow-100 text-yellow-700', borrowed: 'bg-orange-100 text-orange-700', paid: 'bg-green-100 text-green-700', partial: 'bg-blue-100 text-blue-700' };
                        const creditStatusColors = { unpaid: 'bg-red-100 text-red-700', partial: 'bg-amber-100 text-amber-700', settled: 'bg-emerald-100 text-emerald-700', 'n/a': 'bg-slate-100 text-slate-600' };
                        const pt = d.payment_type || 'cash';
                        let itemsHtml = '';
                        if (d.items && d.items.length > 0) {
                            itemsHtml = `<div class="mt-3"><p class="text-sm font-medium text-gray-700 mb-2">Items:</p><div class="space-y-2">`;
                            d.items.forEach(item => {
                                itemsHtml += `<div class="flex justify-between text-sm bg-gray-50 p-2 rounded-lg">
                                    <span>${item.name || 'Product #' + item.product_id}</span>
                                    <span class="text-gray-600">x${item.quantity} • ₱${parseFloat(item.subtotal).toFixed(2)}</span>
                                </div>`;
                            });
                            itemsHtml += `</div></div>`;
                        }
                        content.innerHTML = `
                            <div class="space-y-3">
                                <div class="flex justify-between"><span class="text-sm text-gray-500">Order ID</span><span class="text-sm font-semibold text-primary">${d.transaction_id}</span></div>
                                <div class="flex justify-between"><span class="text-sm text-gray-500">Customer</span><span class="text-sm font-medium">${d.customer_name || 'Walk-in'}</span></div>
                                <div class="flex justify-between"><span class="text-sm text-gray-500">Contact</span><span class="text-sm">${d.customer_phone || 'N/A'}</span></div>
                                <div class="flex justify-between"><span class="text-sm text-gray-500">Branch</span><span class="text-sm">${d.branch_name || 'No Branch'}</span></div>
                                <div class="flex justify-between"><span class="text-sm text-gray-500">Payment</span><span class="px-2 py-1 text-xs font-medium ${paymentColors[pt] || 'bg-gray-100 text-gray-700'} rounded-full">${paymentLabels[pt] || pt}</span></div>
                                <div class="flex justify-between"><span class="text-sm text-gray-500">Credit Status</span><span class="px-2 py-1 text-xs font-medium ${creditStatusColors[d.credit_status || 'n/a'] || 'bg-slate-100 text-slate-600'} rounded-full">${d.credit_status_label || 'Not Applicable'}</span></div>
                                ${pt === 'credit' ? `<div class="flex justify-between"><span class="text-sm text-gray-500">Amount Paid</span><span class="text-sm text-blue-600 font-medium">₱${parseFloat(d.credit_downpayment || 0).toFixed(2)}</span></div>` : ''}
                                ${pt === 'credit' ? `<div class="flex justify-between"><span class="text-sm text-gray-500">Remaining Balance</span><span class="text-sm text-amber-600 font-semibold">₱${parseFloat(d.credit_remaining_balance || 0).toFixed(2)}</span></div>` : ''}
                                ${(pt === 'borrowed' || pt === 'paid' || pt === 'partial') && d.payment_details ? `<div class="flex justify-between"><span class="text-sm text-gray-500">Payment Amount</span><span class="text-sm text-green-600 font-medium">₱${parseFloat(d.payment_details.payment_amount || 0).toFixed(2)}</span></div>` : ''}
                                ${(pt === 'borrowed' || pt === 'paid' || pt === 'partial') && d.payment_details ? `<div class="flex justify-between"><span class="text-sm text-gray-500">Payment Method</span><span class="text-sm">${d.payment_details.payment_method || 'N/A'}</span></div>` : ''}
                                <div class="flex justify-between"><span class="text-sm text-gray-500">Date</span><span class="text-sm">${d.created_at ? new Date(d.created_at).toLocaleString() : ''}</span></div>
                                <hr>
                                <div class="flex justify-between"><span class="text-sm text-gray-500">Subtotal</span><span class="text-sm">₱${parseFloat(d.subtotal || 0).toFixed(2)}</span></div>
                                <div class="flex justify-between"><span class="text-sm text-gray-500">Discount</span><span class="text-sm text-red-500">-₱${parseFloat(d.discount_amount || 0).toFixed(2)}</span></div>
                                <div class="flex justify-between"><span class="text-sm font-semibold text-gray-700">Total</span><span class="text-sm font-bold text-gray-800">₱${parseFloat(d.total_amount || 0).toFixed(2)}</span></div>
                                ${d.order_notes ? `<div><span class="text-sm text-gray-500">Notes:</span><p class="text-sm text-gray-700 mt-1">${d.order_notes}</p></div>` : ''}
                                ${d.credit_notes ? `<div><span class="text-sm text-gray-500">Credit Notes:</span><p class="text-sm text-gray-700 mt-1">${d.credit_notes}</p></div>` : ''}
                                ${(pt === 'borrowed' || pt === 'paid' || pt === 'partial') && d.payment_details && d.payment_details.payment_notes ? `<div><span class="text-sm text-gray-500">Payment Notes:</span><p class="text-sm text-gray-700 mt-1">${d.payment_details.payment_notes}</p></div>` : ''}
                                ${itemsHtml}
                            </div>`;
                    } else {
                        content.innerHTML = '<p class="text-red-500 text-sm text-center py-4">Could not load order details</p>';
                    }
                })
                .catch(() => {
                    content.innerHTML = '<p class="text-red-500 text-sm text-center py-4">Error loading order details</p>';
                });
        }

        function closeOrderModal() {
            document.getElementById('orderDetailModal').classList.add('hidden');
        }

        // Close modal on outside click or Escape
        const orderModal = document.getElementById('orderDetailModal');
        if (orderModal) {
            orderModal.addEventListener('click', (e) => {
                if (e.target === orderModal) closeOrderModal();
            });
        }
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') closeOrderModal();
        });
    </script>
</body>
</html>
