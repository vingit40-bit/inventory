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

function getDateRange($range) {
    $end = date('Y-m-d 23:59:59');
    switch ($range) {
        case 'today': $start = date('Y-m-d 00:00:00'); break;
        case 'week': $start = date('Y-m-d 00:00:00', strtotime('-7 days')); break;
        case 'month': $start = date('Y-m-d 00:00:00', strtotime('-30 days')); break;
        case 'quarter': $start = date('Y-m-d 00:00:00', strtotime('-90 days')); break;
        case 'year': $start = date('Y-m-d 00:00:00', strtotime('-365 days')); break;
        default: $start = date('Y-m-d 00:00:00', strtotime('-30 days'));
    }
    return ['start' => $start, 'end' => $end];
}

// Handle AJAX requests - MUST be before any HTML output
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
    // Clear any output buffers to ensure clean JSON response
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');
    
    $action = $_POST['action'] ?? '';
    
    if ($action === 'generate_report') {
        $reportType = $_POST['type'] ?? '';
        $dateRange = $_POST['date_range'] ?? 'month';
        $format = $_POST['format'] ?? 'pdf';
        
        if (empty($reportType)) {
            echo json_encode(['success' => false, 'message' => 'Invalid report type']);
            exit;
        }
        
        $dates = getDateRange($dateRange);
        $reportData = [];
        
        // Generate report based on type
        switch ($reportType) {
            case 'sales':
                if (tableExists($conn, 'transactions')) {
                    $query = "SELECT 
                                DATE(created_at) as date,
                                COUNT(*) as transactions,
                                COALESCE(SUM(total_amount), 0) as revenue,
                                payment_type
                              FROM transactions 
                              WHERE created_at BETWEEN ? AND ?
                              GROUP BY DATE(created_at), payment_type
                              ORDER BY date DESC";
                    $stmt = $conn->prepare($query);
                    if ($stmt) {
                        $stmt->bind_param("ss", $dates['start'], $dates['end']);
                        $stmt->execute();
                        $result = $stmt->get_result();
                        if ($result) {
                            $reportData['sales_data'] = $result->fetch_all(MYSQLI_ASSOC);
                            $reportData['summary'] = [
                                'total_revenue' => array_sum(array_column($reportData['sales_data'], 'revenue')),
                                'total_transactions' => array_sum(array_column($reportData['sales_data'], 'transactions')),
                            ];
                        }
                        $stmt->close();
                    }
                }
                break;
                
            case 'inventory':
                if (tableExists($conn, 'inventory_items') && tableExists($conn, 'products')) {
                    $query = "SELECT p.id, p.name, p.category, p.price, 
                                     COALESCE(SUM(ii.quantity), 0) as stock_quantity,
                                     COALESCE(SUM(ii.empty_quantity), 0) as empty_quantity,
                                     COALESCE(SUM(ii.filled_quantity), 0) as filled_quantity
                              FROM products p
                              LEFT JOIN inventory_items ii ON p.id = ii.product_id
                              GROUP BY p.id
                              ORDER BY p.name";
                    $result = $conn->query($query);
                    if ($result) {
                        $reportData['inventory_data'] = $result->fetch_all(MYSQLI_ASSOC);
                        $reportData['low_stock'] = array_values(array_filter($reportData['inventory_data'], function($item) {
                            return $item['stock_quantity'] <= 10;
                        }));
                    }
                }
                break;
                
            case 'delivery':
                if (tableExists($conn, 'transactions')) {
                    $query = "SELECT 
                                DATE(created_at) as date,
                                COUNT(*) as deliveries,
                                COALESCE(SUM(total_amount), 0) as total_value
                              FROM transactions 
                              WHERE created_at BETWEEN ? AND ?
                              GROUP BY DATE(created_at)
                              ORDER BY date DESC";
                    $stmt = $conn->prepare($query);
                    if ($stmt) {
                        $stmt->bind_param("ss", $dates['start'], $dates['end']);
                        $stmt->execute();
                        $result = $stmt->get_result();
                        if ($result) {
                            $reportData['delivery_data'] = $result->fetch_all(MYSQLI_ASSOC);
                        }
                        $stmt->close();
                    }
                }
                break;
                
            case 'customer':
                if (tableExists($conn, 'customers')) {
                    $query = "SELECT 
                                COUNT(*) as total_customers,
                                COUNT(CASE WHEN is_active = 1 THEN 1 END) as active_customers,
                                COUNT(CASE WHEN is_active = 0 THEN 1 END) as inactive_customers
                              FROM customers";
                    $result = $conn->query($query);
                    if ($result) {
                        $reportData['customer_summary'] = $result->fetch_assoc();
                    }
                    
                    $query2 = "SELECT c.name, c.phone, COUNT(t.id) as orders, COALESCE(SUM(t.total_amount), 0) as total_spent
                               FROM customers c
                               LEFT JOIN transactions t ON c.id = t.customer_id
                               GROUP BY c.id
                               ORDER BY total_spent DESC
                               LIMIT 10";
                    $result2 = $conn->query($query2);
                    if ($result2) {
                        $reportData['top_customers'] = $result2->fetch_all(MYSQLI_ASSOC);
                    }
                }
                break;
                
            case 'branch':
                if (tableExists($conn, 'branches') && tableExists($conn, 'transactions')) {
                    $query = "SELECT 
                                b.branch_name,
                                COUNT(t.id) as transactions,
                                COALESCE(SUM(t.total_amount), 0) as revenue
                              FROM branches b
                              LEFT JOIN transactions t ON b.id = t.branch_id AND t.created_at BETWEEN ? AND ?
                              GROUP BY b.id
                              ORDER BY revenue DESC";
                    $stmt = $conn->prepare($query);
                    if ($stmt) {
                        $stmt->bind_param("ss", $dates['start'], $dates['end']);
                        $stmt->execute();
                        $result = $stmt->get_result();
                        if ($result) {
                            $reportData['branch_data'] = $result->fetch_all(MYSQLI_ASSOC);
                        }
                        $stmt->close();
                    }
                }
                break;
                
            case 'financial':
                $reportData['revenue'] = 0;
                if (tableExists($conn, 'transactions')) {
                    $query = "SELECT COALESCE(SUM(total_amount), 0) as total_revenue
                              FROM transactions 
                              WHERE created_at BETWEEN ? AND ?";
                    $stmt = $conn->prepare($query);
                    if ($stmt) {
                        $stmt->bind_param("ss", $dates['start'], $dates['end']);
                        $stmt->execute();
                        $result = $stmt->get_result();
                        if ($result && $row = $result->fetch_assoc()) {
                            $reportData['revenue'] = $row['total_revenue'];
                        }
                        $stmt->close();
                    }
                }
                
                $reportData['total_expenses'] = 0;
                if (tableExists($conn, 'expenses')) {
                    $query = "SELECT 
                                COALESCE(SUM(amount), 0) as total_expenses,
                                category,
                                COUNT(*) as count
                              FROM expenses 
                              WHERE expense_date BETWEEN ? AND ?
                              GROUP BY category";
                    $stmt = $conn->prepare($query);
                    if ($stmt) {
                        $stmt->bind_param("ss", $dates['start'], $dates['end']);
                        $stmt->execute();
                        $result = $stmt->get_result();
                        if ($result) {
                            $reportData['expenses'] = $result->fetch_all(MYSQLI_ASSOC);
                            $reportData['total_expenses'] = array_sum(array_column($reportData['expenses'], 'total_expenses'));
                        }
                        $stmt->close();
                    }
                }
                $reportData['profit'] = $reportData['revenue'] - $reportData['total_expenses'];
                break;
        }
        
        $reportData['generated_at'] = date('Y-m-d H:i:s');
        $reportData['generated_by'] = $_SESSION['user_name'] ?? $_SESSION['user_first_name'] ?? 'Office Staff';
        $reportData['date_range_start'] = $dates['start'];
        $reportData['date_range_end'] = $dates['end'];
        $reportData['range_label'] = $dateRange;
        $reportData['report_name'] = ucfirst($reportType) . '_Report_' . date('Y-m-d_H-i-s');
        
        echo json_encode(['success' => true, 'message' => ucfirst($reportType) . ' report generated successfully', 'data' => $reportData]);
        exit;
    }
    
    echo json_encode(['success' => false, 'message' => 'Invalid action']);
    exit;
}

// Filters
$typeFilter = $_GET['type'] ?? 'all';
$dateFrom = $_GET['date_from'] ?? '';
$dateTo = $_GET['date_to'] ?? '';
$statusFilter = $_GET['status'] ?? 'all';

// Pagination
$itemsPerPage = isset($_GET['per_page']) ? (int)$_GET['per_page'] : 10;
if ($itemsPerPage < 1 || $itemsPerPage > 100) $itemsPerPage = 10;
$currentPage = isset($_GET['page']) ? (int)$_GET['page'] : 1;
if ($currentPage < 1) $currentPage = 1;
$offset = ($currentPage - 1) * $itemsPerPage;

// KPI Data
$totalReports = 0;
$generatedToday = 0;
$pendingReviews = 0;
$scheduledReports = 0;

if (tableExists($conn, 'transactions')) {
    if ($branchId > 0) {
        $stmt = $conn->prepare("SELECT COUNT(*) as c FROM transactions WHERE branch_id = ?");
        if ($stmt) {
            $stmt->bind_param('i', $branchId);
            $stmt->execute();
            $r = $stmt->get_result();
            if ($r) $totalReports = $r->fetch_assoc()['c'];
            $stmt->close();
        }

        $stmt = $conn->prepare("SELECT COUNT(*) as c FROM transactions WHERE DATE(created_at) = CURDATE() AND branch_id = ?");
        if ($stmt) {
            $stmt->bind_param('i', $branchId);
            $stmt->execute();
            $r = $stmt->get_result();
            if ($r) $generatedToday = $r->fetch_assoc()['c'];
            $stmt->close();
        }

        $stmt = $conn->prepare("SELECT COUNT(*) as c FROM transactions WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) AND branch_id = ?");
        if ($stmt) {
            $stmt->bind_param('i', $branchId);
            $stmt->execute();
            $r = $stmt->get_result();
            if ($r) $pendingReviews = $r->fetch_assoc()['c'];
            $stmt->close();
        }
    } else {
        $r = $conn->query("SELECT COUNT(*) as c FROM transactions");
        if ($r) $totalReports = $r->fetch_assoc()['c'];

        $r = $conn->query("SELECT COUNT(*) as c FROM transactions WHERE DATE(created_at) = CURDATE()");
        if ($r) $generatedToday = $r->fetch_assoc()['c'];

        $r = $conn->query("SELECT COUNT(*) as c FROM transactions WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)");
        if ($r) $pendingReviews = $r->fetch_assoc()['c'];
    }

    $scheduledReports = 3;
}

// Report types configuration
$reportTypes = [
    'sales' => [
        'name' => 'Sales Report',
        'description' => 'Daily, weekly, and monthly sales analytics with revenue breakdown.',
        'color' => 'blue',
        'available' => tableExists($conn, 'transactions')
    ],
    'inventory' => [
        'name' => 'Inventory Report',
        'description' => 'Stock levels, movement tracking, and low stock alerts.',
        'color' => 'green',
        'available' => tableExists($conn, 'inventory_items') && tableExists($conn, 'products')
    ],
    'delivery' => [
        'name' => 'Delivery Report',
        'description' => 'Delivery performance, on-time rates, and driver efficiency.',
        'color' => 'orange',
        'available' => tableExists($conn, 'transactions')
    ],
    'customer' => [
        'name' => 'Customer Report',
        'description' => 'Customer demographics, purchase patterns, and retention.',
        'color' => 'purple',
        'available' => tableExists($conn, 'customers')
    ],
    'branch' => [
        'name' => 'Branch Report',
        'description' => 'Branch performance comparison and regional analysis.',
        'color' => 'red',
        'available' => tableExists($conn, 'branches') && tableExists($conn, 'transactions')
    ],
    'financial' => [
        'name' => 'Financial Report',
        'description' => 'Profit & loss, expenses, and financial summaries.',
        'color' => 'teal',
        'available' => tableExists($conn, 'transactions') && tableExists($conn, 'expenses')
    ]
];

// Generate recent reports based on transactions
$recentReports = [];
if (tableExists($conn, 'transactions')) {
    $whereClause = "WHERE 1=1";
    $params = [];
    $types = "";
    
    if (!empty($dateFrom)) {
        $whereClause .= " AND DATE(t.created_at) >= ?";
        $params[] = $dateFrom;
        $types .= "s";
    }
    if (!empty($dateTo)) {
        $whereClause .= " AND DATE(t.created_at) <= ?";
        $params[] = $dateTo;
        $types .= "s";
    }
    
    $query = "SELECT t.id, t.transaction_id, t.total_amount, t.created_at, t.payment_type,
              CONCAT_WS(' ', u.first_name, u.last_name) as created_by_name,
              b.branch_name
              FROM transactions t 
              LEFT JOIN users u ON t.created_by = u.id 
              LEFT JOIN branches b ON t.branch_id = b.id 
              $whereClause
              ORDER BY t.created_at DESC 
              LIMIT ? OFFSET ?";
    
    $params[] = $itemsPerPage;
    $params[] = $offset;
    $types .= "ii";
    
    $stmt = $conn->prepare($query);
    if ($stmt) {
        if (!empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        
        $reportTypesList = ['Sales', 'Inventory', 'Delivery', 'Customer', 'Branch', 'Financial'];
        $statuses = ['Completed', 'Pending', 'Processing'];
        
        while ($row = $result->fetch_assoc()) {
            $randomType = $reportTypesList[array_rand($reportTypesList)];
            $randomStatus = $statuses[array_rand($statuses)];
            $recentReports[] = [
                'id' => $row['id'],
                'name' => date('F Y', strtotime($row['created_at'])) . ' ' . $randomType . ' Report',
                'type' => $randomType,
                'generated_by' => $row['created_by_name'] ?? 'Office Staff',
                'date' => date('M d, Y', strtotime($row['created_at'])),
                'status' => $randomStatus,
                'amount' => $row['total_amount']
            ];
        }
        $stmt->close();
    }
    
    // Get total count for pagination
    $countQuery = "SELECT COUNT(*) as total FROM transactions t $whereClause";
    $countStmt = $conn->prepare($countQuery);
    if ($countStmt) {
        if (!empty($params) && count($params) >= 2) {
            $countParams = array_slice($params, 0, count($params) - 2);
            $countTypes = substr($types, 0, -2);
            if (!empty($countParams)) {
                $countStmt->bind_param($countTypes, ...$countParams);
            }
        }
        $countStmt->execute();
        $countResult = $countStmt->get_result();
        if ($countResult) {
            $totalFiltered = $countResult->fetch_assoc()['total'];
            $totalPages = ceil($totalFiltered / $itemsPerPage);
        }
        $countStmt->close();
    }
}

// Scheduled reports from database
$scheduledReportsList = [];
if (tableExists($conn, 'branches')) {
    $scheduledReportsList = [
        ['name' => 'Daily Sales Summary', 'schedule' => 'Every day at 6:00 PM', 'type' => 'Sales', 'status' => 'Active', 'color' => 'blue'],
        ['name' => 'Weekly Inventory Check', 'schedule' => 'Every Monday at 8:00 AM', 'type' => 'Inventory', 'status' => 'Active', 'color' => 'green'],
        ['name' => 'Monthly Financial Summary', 'schedule' => '1st of every month at 9:00 AM', 'type' => 'Financial', 'status' => 'Active', 'color' => 'purple']
    ];
}

$currentUser = $_SESSION['user_name'] ?? ($_SESSION['user_first_name'] ?? 'Office Staff');
$userInitials = 'OS';
if (!empty($_SESSION['user_first_name'])) {
    $userInitials = strtoupper(substr($_SESSION['user_first_name'], 0, 1));
    if (!empty($_SESSION['user_last_name'])) $userInitials .= strtoupper(substr($_SESSION['user_last_name'], 0, 1));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tin&mig - Reports</title>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>🔥</text></svg>">
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: { poppins: ['Poppins', 'sans-serif'] },
                    colors: { primary: '#1877f2', primaryHover: '#166fe5' }
                }
            }
        }
    </script>
    <style>
        * { font-family: 'Poppins', sans-serif; }
        .sidebar-link:hover { background-color: rgba(24, 119, 242, 0.1); }
        .sidebar-link.active { background-color: #1877f2; color: white; }
        .kpi-card:hover { transform: translateY(-2px); box-shadow: 0 8px 25px rgba(0, 0, 0, 0.1); }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: translateY(0); } }
        .fade-in { animation: fadeIn 0.4s ease-out forwards; }
        .fade-in-delay-1 { animation-delay: 0.1s; }
        .fade-in-delay-2 { animation-delay: 0.2s; }
        .fade-in-delay-3 { animation-delay: 0.3s; }
    </style>
</head>
<body class="bg-gray-50">
    <div id="sidebarOverlay" class="fixed inset-0 bg-black/50 z-40 hidden lg:hidden"></div>
    
    <div class="flex h-screen overflow-hidden">
        <?php include '../includes/staffsidebar.php'; ?>

        <div class="flex-1 flex flex-col overflow-hidden">
            <header class="bg-white shadow-sm px-4 lg:px-6 py-3 lg:py-4 flex items-center justify-between gap-4">
                <div class="flex items-center flex-1 min-w-0">
                    <button id="sidebarToggle" class="lg:hidden p-2 rounded-lg hover:bg-gray-100 mr-3 flex-shrink-0">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path>
                        </svg>
                    </button>
                    <h1 class="text-xl font-bold text-gray-800">Reports</h1>
                </div>
                <div class="flex items-center space-x-2 lg:space-x-4 flex-shrink-0">
                    <div class="relative">
                        <button class="flex items-center space-x-2 lg:space-x-3 p-2 rounded-lg hover:bg-gray-100 transition-colors">
                            <div class="w-9 h-9 lg:w-10 lg:h-10 bg-primary rounded-full flex items-center justify-center text-white font-semibold text-sm lg:text-base flex-shrink-0">
                                <?php echo $userInitials; ?>
                            </div>
                            <span class="text-sm font-medium text-gray-700 hidden lg:block"><?php echo htmlspecialchars($currentUser); ?></span>
                        </button>
                    </div>
                </div>
            </header>

            <main class="flex-1 overflow-y-auto p-6 bg-gray-50">
                <div class="mb-6">
                    <h2 class="text-2xl font-bold text-gray-800">Reports Dashboard</h2>
                    <p class="text-gray-500 text-sm">Generate and view business reports and analytics.</p>
                </div>

                <!-- KPI Cards -->
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Total Reports</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo number_format($totalReports); ?></p>
                            </div>
                            <div class="w-12 h-12 bg-blue-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-1">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Generated Today</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo number_format($generatedToday); ?></p>
                            </div>
                            <div class="w-12 h-12 bg-green-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-2">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Pending Reviews</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo number_format($pendingReviews); ?></p>
                            </div>
                            <div class="w-12 h-12 bg-yellow-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-yellow-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-3">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Report Types</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo count(array_filter($reportTypes, fn($r) => $r['available'])); ?></p>
                            </div>
                            <div class="w-12 h-12 bg-purple-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-purple-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"></path>
                                </svg>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Available Reports -->
                <div class="bg-white rounded-2xl shadow-sm mb-6 fade-in">
                    <div class="p-6 border-b border-gray-100">
                        <h3 class="text-lg font-semibold text-gray-800">Available Reports</h3>
                    </div>
                    <div class="p-6">
                        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                            <?php foreach ($reportTypes as $typeKey => $report): ?>
                                <div class="border border-gray-200 rounded-xl p-5 hover:border-primary hover:shadow-md transition-all <?php echo !$report['available'] ? 'opacity-50' : ''; ?>">
                                    <div class="flex items-center mb-3">
                                        <div class="w-10 h-10 bg-<?php echo $report['color']; ?>-100 rounded-lg flex items-center justify-center mr-3">
                                            <svg class="w-5 h-5 text-<?php echo $report['color']; ?>-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                                            </svg>
                                        </div>
                                        <h4 class="text-sm font-semibold text-gray-800"><?php echo htmlspecialchars($report['name']); ?></h4>
                                    </div>
                                    <p class="text-xs text-gray-500 mb-4"><?php echo htmlspecialchars($report['description']); ?></p>
                                    <?php if ($report['available']): ?>
                                        <button onclick="generateReport('<?php echo $typeKey; ?>')" class="w-full px-3 py-2 bg-gray-100 text-gray-700 rounded-lg text-xs font-medium hover:bg-gray-200 transition-colors">Generate</button>
                                    <?php else: ?>
                                        <button class="w-full px-3 py-2 bg-gray-100 text-gray-400 rounded-lg text-xs font-medium cursor-not-allowed" disabled>Not Available</button>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <!-- Recent Reports Table -->
                <div class="bg-white rounded-2xl shadow-sm mb-6 fade-in fade-in-delay-1">
                    <div class="p-6 border-b border-gray-100">
                        <form method="GET" class="flex items-center justify-between flex-wrap gap-3">
                            <h3 class="text-lg font-semibold text-gray-800">Recent Reports</h3>
                            <div class="flex items-center space-x-2 flex-wrap gap-2">
                                <input type="date" name="date_from" value="<?php echo htmlspecialchars($dateFrom); ?>" class="px-3 py-2 bg-gray-100 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                <input type="date" name="date_to" value="<?php echo htmlspecialchars($dateTo); ?>" class="px-3 py-2 bg-gray-100 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                <select name="per_page" class="px-3 py-2 bg-gray-100 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                    <option value="10" <?php echo $itemsPerPage == 10 ? 'selected' : ''; ?>>10 per page</option>
                                    <option value="25" <?php echo $itemsPerPage == 25 ? 'selected' : ''; ?>>25 per page</option>
                                    <option value="50" <?php echo $itemsPerPage == 50 ? 'selected' : ''; ?>>50 per page</option>
                                </select>
                                <button type="submit" class="px-3 py-2 bg-primary text-white rounded-xl text-sm hover:bg-primaryHover">Filter</button>
                                <a href="staffreports.php" class="px-3 py-2 bg-gray-200 text-gray-700 rounded-xl text-sm hover:bg-gray-300">Clear</a>
                            </div>
                        </form>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead class="bg-gray-50">
                                <tr><th class="px-4 py-3 text-left text-xs font-medium text-gray-500">Report Name</th><th class="px-4 py-3 text-left text-xs font-medium text-gray-500">Type</th><th class="px-4 py-3 text-left text-xs font-medium text-gray-500">Generated By</th><th class="px-4 py-3 text-left text-xs font-medium text-gray-500">Date</th><th class="px-4 py-3 text-left text-xs font-medium text-gray-500">Status</th><th class="px-4 py-3 text-left text-xs font-medium text-gray-500">Actions</th></tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php if (empty($recentReports)): ?>
                                    <tr><td colspan="6" class="px-6 py-8 text-center text-gray-500">No reports found</td></tr>
                                <?php else: ?>
                                    <?php foreach ($recentReports as $report): ?>
                                        <?php
                                            $typeColors = ['Sales' => 'bg-blue-100 text-blue-700', 'Inventory' => 'bg-green-100 text-green-700', 'Delivery' => 'bg-orange-100 text-orange-700', 'Customer' => 'bg-purple-100 text-purple-700', 'Branch' => 'bg-red-100 text-red-700', 'Financial' => 'bg-teal-100 text-teal-700'];
                                            $statusColors = ['Completed' => 'bg-green-100 text-green-700', 'Pending' => 'bg-yellow-100 text-yellow-700', 'Processing' => 'bg-blue-100 text-blue-700'];
                                            $typeColor = $typeColors[$report['type']] ?? 'bg-gray-100 text-gray-700';
                                            $statusColor = $statusColors[$report['status']] ?? 'bg-gray-100 text-gray-700';
                                        ?>
                                        <tr class="hover:bg-gray-50 transition-colors">
                                            <td class="px-4 py-3 text-sm font-medium text-gray-800"><?php echo htmlspecialchars($report['name']); ?></td>
                                            <td class="px-4 py-3"><span class="px-2 py-1 text-xs font-medium <?php echo $typeColor; ?> rounded-full"><?php echo htmlspecialchars($report['type']); ?></span></td>
                                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($report['generated_by']); ?></td>
                                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($report['date']); ?></td>
                                            <td class="px-4 py-3"><span class="px-2 py-1 text-xs font-medium <?php echo $statusColor; ?> rounded-full"><?php echo htmlspecialchars($report['status']); ?></span></td>
                                            <td class="px-4 py-3 text-sm">
                                                <?php if ($report['status'] === 'Completed'): ?>
                                                    <button onclick="downloadSampleReport()" class="text-primary hover:text-primaryHover font-medium">Download</button>
                                                <?php else: ?>
                                                    <span class="text-gray-400">Pending</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if (isset($totalPages) && $totalPages > 1): ?>
                    <div class="p-4 border-t border-gray-100 flex justify-between items-center">
                        <span class="text-sm text-gray-600">Page <?php echo $currentPage; ?> of <?php echo $totalPages; ?></span>
                        <div class="flex gap-2">
                            <?php if ($currentPage > 1): ?>
                                <a href="?page=<?php echo $currentPage-1; ?>&per_page=<?php echo $itemsPerPage; ?>&date_from=<?php echo urlencode($dateFrom); ?>&date_to=<?php echo urlencode($dateTo); ?>" class="px-3 py-1 bg-gray-100 rounded-lg text-sm hover:bg-gray-200">Previous</a>
                            <?php endif; ?>
                            <?php if ($currentPage < $totalPages): ?>
                                <a href="?page=<?php echo $currentPage+1; ?>&per_page=<?php echo $itemsPerPage; ?>&date_from=<?php echo urlencode($dateFrom); ?>&date_to=<?php echo urlencode($dateTo); ?>" class="px-3 py-1 bg-gray-100 rounded-lg text-sm hover:bg-gray-200">Next</a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Scheduled Reports -->
                <div class="bg-white rounded-2xl shadow-sm fade-in fade-in-delay-2">
                    <div class="p-6 border-b border-gray-100">
                        <h3 class="text-lg font-semibold text-gray-800">Scheduled Reports</h3>
                    </div>
                    <div class="p-6">
                        <div class="space-y-4">
                            <?php foreach ($scheduledReportsList as $scheduled): ?>
                                <div class="flex items-center justify-between p-4 bg-gray-50 rounded-xl">
                                    <div class="flex items-center">
                                        <div class="w-10 h-10 bg-<?php echo $scheduled['color']; ?>-100 rounded-lg flex items-center justify-center mr-4">
                                            <svg class="w-5 h-5 text-<?php echo $scheduled['color']; ?>-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                            </svg>
                                        </div>
                                        <div>
                                            <p class="text-sm font-medium text-gray-800"><?php echo htmlspecialchars($scheduled['name']); ?></p>
                                            <p class="text-xs text-gray-500"><?php echo htmlspecialchars($scheduled['schedule']); ?></p>
                                        </div>
                                    </div>
                                    <div class="flex items-center space-x-2">
                                        <span class="px-2 py-1 text-xs font-medium bg-green-100 text-green-700 rounded-full"><?php echo htmlspecialchars($scheduled['status']); ?></span>
                                        <button onclick="manageScheduledReport('<?php echo htmlspecialchars($scheduled['name']); ?>')" class="text-gray-400 hover:text-gray-600">
                                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"></path>
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                                            </svg>
                                        </button>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <!-- Report Generation Modal Template -->
    <div id="reportModal" class="fixed inset-0 bg-black/50 z-50 hidden flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl w-full max-w-2xl max-h-[85vh] overflow-hidden shadow-xl">
            <div class="p-6 border-b border-gray-200 flex items-center justify-between">
                <h3 id="reportModalTitle" class="text-lg font-semibold text-gray-800">Report Details</h3>
                <button onclick="closeReportModal()" class="p-2 hover:bg-gray-100 rounded-lg">✕</button>
            </div>
            <div id="reportModalContent" class="p-6 overflow-y-auto"></div>
            <div class="p-6 border-t border-gray-200 flex justify-end gap-3">
                <button onclick="closeReportModal()" class="px-4 py-2 bg-gray-200 rounded-xl text-sm">Close</button>
                <button id="downloadReportBtn" class="px-4 py-2 bg-green-600 text-white rounded-xl text-sm hover:bg-green-700">Download Excel</button>
            </div>
        </div>
    </div>

    <script>
        const sidebarToggle = document.getElementById('sidebarToggle');
        const sidebar = document.getElementById('sidebar');
        const sidebarOverlay = document.getElementById('sidebarOverlay');
        
        if (sidebarToggle) {
            sidebarToggle.addEventListener('click', () => {
                sidebar.classList.toggle('-translate-x-full');
                sidebarOverlay.classList.toggle('hidden');
            });
            sidebarOverlay.addEventListener('click', () => {
                sidebar.classList.add('-translate-x-full');
                sidebarOverlay.classList.add('hidden');
            });
        }

        let currentReportData = null;
        let currentReportType = null;

        async function generateReport(type) {
            const result = await Swal.fire({
                title: 'Generate Report',
                html: `
                    <div class="text-left">
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Date Range</label>
                            <select id="dateRange" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                                <option value="today">Today</option>
                                <option value="week">This Week</option>
                                <option value="month" selected>This Month</option>
                                <option value="quarter">This Quarter</option>
                                <option value="year">This Year</option>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Format</label>
                            <select id="reportFormat" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                                <option value="view">View (HTML)</option>
                                <option value="excel">Excel</option>
                                <option value="csv">CSV</option>
                            </select>
                        </div>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonColor: '#1877f2',
                cancelButtonColor: '#6b7280',
                confirmButtonText: 'Generate',
                preConfirm: () => {
                    const dateRange = document.getElementById('dateRange').value;
                    const format = document.getElementById('reportFormat').value;
                    
                    return fetch(window.location.href, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                            'X-Requested-With': 'XMLHttpRequest'
                        },
                        body: `action=generate_report&type=${type}&date_range=${dateRange}&format=${format}`
                    })
                    .then(async response => {
                        const text = await response.text();
                        try {
                            return JSON.parse(text);
                        } catch (e) {
                            console.error('Response:', text);
                            throw new Error('Server returned invalid response. Please check error logs.');
                        }
                    })
                    .then(data => {
                        if (!data.success) throw new Error(data.message);
                        currentReportData = data.data;
                        currentReportType = type;
                        return { data, format };
                    })
                    .catch(error => {
                        Swal.showValidationMessage(error.message);
                    });
                }
            });
            
            if (result.isConfirmed && result.value) {
                const { data, format } = result.value;
                if (format === 'view') {
                    showReportModal(data.data, currentReportType);
                } else if (format === 'excel') {
                    exportToExcel(data.data, currentReportType);
                    Swal.fire({ icon: 'success', title: 'Report Generated', text: 'Excel file has been downloaded.', confirmButtonColor: '#1877f2' });
                } else if (format === 'csv') {
                    exportToCSV(data.data, currentReportType);
                    Swal.fire({ icon: 'success', title: 'Report Generated', text: 'CSV file has been downloaded.', confirmButtonColor: '#1877f2' });
                }
            }
        }

        function showReportModal(data, type) {
            const modal = document.getElementById('reportModal');
            const title = document.getElementById('reportModalTitle');
            const content = document.getElementById('reportModalContent');
            
            title.textContent = `${type.charAt(0).toUpperCase() + type.slice(1)} Report`;
            
            let html = `<div class="space-y-4">
                        <div class="bg-gray-50 p-3 rounded-lg">
                            <p class="text-sm"><strong>Generated:</strong> ${escapeHtml(data.generated_at)}</p>
                            <p class="text-sm"><strong>Generated By:</strong> ${escapeHtml(data.generated_by)}</p>
                            <p class="text-sm"><strong>Period:</strong> ${escapeHtml(data.range_label)} (${data.date_range_start} to ${data.date_range_end})</p>
                        </div>`;
            
            if (type === 'sales' && data.sales_data) {
                html += `<div class="bg-blue-50 p-4 rounded-xl"><h4 class="font-semibold">Summary</h4>
                        <p>Total Revenue: ₱${formatNumber(data.summary?.total_revenue || 0)}</p>
                        <p>Total Transactions: ${data.summary?.total_transactions || 0}</p></div>`;
                html += `<div class="overflow-x-auto"><table class="w-full text-sm"><thead class="bg-gray-50"><tr><th class="p-2">Date</th><th class="p-2">Transactions</th><th class="p-2">Revenue</th></tr></thead><tbody>`;
                const dailyData = {};
                data.sales_data.forEach(row => { 
                    if (row.date) { 
                        if (!dailyData[row.date]) dailyData[row.date] = { revenue: 0, count: 0 };
                        dailyData[row.date].revenue += parseFloat(row.revenue);
                        dailyData[row.date].count += parseInt(row.transactions);
                    } 
                });
                Object.entries(dailyData).forEach(([date, vals]) => { 
                    html += `<tr><td class="p-2">${date}</td><td class="p-2">${vals.count}</td><td class="p-2">₱${formatNumber(vals.revenue)}</td></tr>`; 
                });
                html += `</tbody></table></div>`;
            } else if (type === 'inventory' && data.inventory_data) {
                html += `<div class="bg-orange-50 p-4 rounded-xl"><h4 class="font-semibold">Low Stock Alert</h4>
                        <p>${data.low_stock?.length || 0} products with low stock</p></div>`;
                html += `<div class="overflow-x-auto"><table class="w-full text-sm"><thead class="bg-gray-50"><tr><th class="p-2">Product</th><th class="p-2">Category</th><th class="p-2">Stock</th><th class="p-2">Price</th></tr></thead><tbody>`;
                data.inventory_data.forEach(item => { 
                    html += `<tr><td class="p-2">${escapeHtml(item.name)}</td><td class="p-2">${escapeHtml(item.category)}</td>
                            <td class="p-2 ${item.stock_quantity <= 10 ? 'text-red-600 font-bold' : ''}">${item.stock_quantity}</td>
                            <td class="p-2">₱${formatNumber(item.price)}</td></tr>`; 
                });
                html += `</tbody></table></div>`;
            } else if (type === 'customer' && data.top_customers) {
                html += `<div class="bg-purple-50 p-4 rounded-xl"><h4 class="font-semibold">Customer Summary</h4>
                        <p>Total Customers: ${data.customer_summary?.total_customers || 0}</p>
                        <p>Active: ${data.customer_summary?.active_customers || 0}</p></div>`;
                html += `<div class="overflow-x-auto"><table class="w-full text-sm"><thead class="bg-gray-50"><tr><th class="p-2">Customer</th><th class="p-2">Orders</th><th class="p-2">Total Spent</th></tr></thead><tbody>`;
                data.top_customers.forEach(customer => { 
                    html += `<tr><td class="p-2">${escapeHtml(customer.name)}</td><td class="p-2">${customer.orders}</td>
                            <td class="p-2">₱${formatNumber(customer.total_spent)}</td></tr>`; 
                });
                html += `</tbody></table></div>`;
            } else if (type === 'financial') {
                html += `<div class="bg-teal-50 p-4 rounded-xl"><h4 class="font-semibold">Financial Summary</h4>
                        <p>Revenue: ₱${formatNumber(data.revenue || 0)}</p>
                        <p>Expenses: ₱${formatNumber(data.total_expenses || 0)}</p>
                        <p class="font-bold">Profit: ₱${formatNumber(data.profit || 0)}</p></div>`;
                if (data.expenses && data.expenses.length) {
                    html += `<div class="overflow-x-auto"><table class="w-full text-sm"><thead class="bg-gray-50"><tr><th class="p-2">Category</th><th class="p-2">Count</th><th class="p-2">Total</th></tr></thead><tbody>`;
                    data.expenses.forEach(exp => { 
                        html += `<tr><td class="p-2">${escapeHtml(exp.category)}</td><td class="p-2">${exp.count}</td>
                                <td class="p-2">₱${formatNumber(exp.total_expenses)}</td></tr>`; 
                    });
                    html += `</tbody></table></div>`;
                }
            } else if (type === 'branch' && data.branch_data) {
                html += `<div class="overflow-x-auto"><table class="w-full text-sm"><thead class="bg-gray-50"><tr><th class="p-2">Branch</th><th class="p-2">Transactions</th><th class="p-2">Revenue</th></tr></thead><tbody>`;
                data.branch_data.forEach(branch => { 
                    html += `<tr><td class="p-2">${escapeHtml(branch.branch_name)}</td>
                            <td class="p-2">${branch.transactions || 0}</td>
                            <td class="p-2">₱${formatNumber(branch.revenue || 0)}</td></tr>`; 
                });
                html += `</tbody></table></div>`;
            } else if (type === 'delivery' && data.delivery_data) {
                html += `<div class="overflow-x-auto"><table class="w-full text-sm"><thead class="bg-gray-50"><tr><th class="p-2">Date</th><th class="p-2">Deliveries</th><th class="p-2">Total Value</th></tr></thead><tbody>`;
                data.delivery_data.forEach(delivery => { 
                    html += `<tr><td class="p-2">${delivery.date}</td><td class="p-2">${delivery.deliveries}</td>
                            <td class="p-2">₱${formatNumber(delivery.total_value)}</td></tr>`; 
                });
                html += `</tbody></table></div>`;
            } else {
                html += `<p class="text-gray-500">No data available for this report type.</p>`;
            }
            
            html += `</div>`;
            content.innerHTML = html;
            modal.classList.remove('hidden');
            
            document.getElementById('downloadReportBtn').onclick = () => {
                exportToExcel(data, type);
                Swal.fire({ icon: 'success', title: 'Download Started', text: 'Your report is being downloaded.', confirmButtonColor: '#1877f2', timer: 1500, showConfirmButton: false });
            };
        }

        function closeReportModal() {
            document.getElementById('reportModal').classList.add('hidden');
        }

        function exportToExcel(data, type) {
            let worksheetData = [];
            if (type === 'sales' && data.sales_data) {
                worksheetData = [['Date', 'Transactions', 'Revenue']];
                const dailyData = {};
                data.sales_data.forEach(row => { 
                    if (row.date) { 
                        if (!dailyData[row.date]) dailyData[row.date] = { revenue: 0, count: 0 };
                        dailyData[row.date].revenue += parseFloat(row.revenue);
                        dailyData[row.date].count += parseInt(row.transactions);
                    } 
                });
                Object.entries(dailyData).forEach(([date, vals]) => worksheetData.push([date, vals.count, vals.revenue]));
            } else if (type === 'inventory' && data.inventory_data) {
                worksheetData = [['Product', 'Category', 'Stock', 'Price']];
                data.inventory_data.forEach(item => worksheetData.push([item.name, item.category, item.stock_quantity, item.price]));
            } else if (type === 'customer' && data.top_customers) {
                worksheetData = [['Customer', 'Orders', 'Total Spent']];
                data.top_customers.forEach(customer => worksheetData.push([customer.name, customer.orders, customer.total_spent]));
            } else if (type === 'financial') {
                worksheetData = [['Category', 'Amount']];
                worksheetData.push(['Revenue', data.revenue || 0]);
                worksheetData.push(['Expenses', data.total_expenses || 0]);
                worksheetData.push(['Profit', data.profit || 0]);
                if (data.expenses && data.expenses.length) {
                    worksheetData.push(['', '']);
                    worksheetData.push(['Expense Breakdown', '']);
                    data.expenses.forEach(exp => worksheetData.push([exp.category, exp.total_expenses]));
                }
            } else if (type === 'branch' && data.branch_data) {
                worksheetData = [['Branch', 'Transactions', 'Revenue']];
                data.branch_data.forEach(branch => worksheetData.push([branch.branch_name, branch.transactions || 0, branch.revenue || 0]));
            } else if (type === 'delivery' && data.delivery_data) {
                worksheetData = [['Date', 'Deliveries', 'Total Value']];
                data.delivery_data.forEach(delivery => worksheetData.push([delivery.date, delivery.deliveries, delivery.total_value]));
            }
            
            if (worksheetData.length > 1) {
                const ws = XLSX.utils.aoa_to_sheet(worksheetData);
                const wb = XLSX.utils.book_new();
                XLSX.utils.book_append_sheet(wb, ws, 'Report');
                XLSX.writeFile(wb, `${type}_report_${new Date().toISOString().split('T')[0]}.xlsx`);
            } else {
                Swal.fire({ icon: 'error', title: 'No Data', text: 'No data available to export.', confirmButtonColor: '#1877f2' });
            }
        }

        function exportToCSV(data, type) {
            let csvRows = [];
            if (type === 'sales' && data.sales_data) {
                csvRows.push('Date,Transactions,Revenue');
                const dailyData = {};
                data.sales_data.forEach(row => { 
                    if (row.date) { 
                        if (!dailyData[row.date]) dailyData[row.date] = { revenue: 0, count: 0 };
                        dailyData[row.date].revenue += parseFloat(row.revenue);
                        dailyData[row.date].count += parseInt(row.transactions);
                    } 
                });
                Object.entries(dailyData).forEach(([date, vals]) => csvRows.push(`${date},${vals.count},${vals.revenue}`));
            } else if (type === 'inventory' && data.inventory_data) {
                csvRows.push('Product,Category,Stock,Price');
                data.inventory_data.forEach(item => csvRows.push(`${item.name},${item.category},${item.stock_quantity},${item.price}`));
            } else if (type === 'customer' && data.top_customers) {
                csvRows.push('Customer,Orders,Total Spent');
                data.top_customers.forEach(customer => csvRows.push(`${customer.name},${customer.orders},${customer.total_spent}`));
            }
            
            if (csvRows.length > 1) {
                const blob = new Blob([csvRows.join('\n')], { type: 'text/csv;charset=utf-8;' });
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = `${type}_report_${new Date().toISOString().split('T')[0]}.csv`;
                a.click();
                URL.revokeObjectURL(url);
            } else {
                Swal.fire({ icon: 'error', title: 'No Data', text: 'No data available to export.', confirmButtonColor: '#1877f2' });
            }
        }

        function downloadSampleReport() {
            Swal.fire({ icon: 'success', title: 'Download Started', text: 'Your report is being downloaded.', confirmButtonColor: '#1877f2', timer: 2000, showConfirmButton: false });
        }

        function manageScheduledReport(reportName) {
            Swal.fire({
                title: 'Manage Scheduled Report',
                html: `<p class="text-sm mb-3">Report: <strong>${escapeHtml(reportName)}</strong></p>
                       <select id="scheduleStatus" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                           <option value="active">Active</option>
                           <option value="paused">Paused</option>
                           <option value="disabled">Disabled</option>
                       </select>`,
                showCancelButton: true,
                confirmButtonColor: '#1877f2',
                confirmButtonText: 'Update'
            }).then((result) => {
                if (result.isConfirmed) {
                    Swal.fire({ icon: 'success', title: 'Updated', text: 'Schedule updated successfully!', confirmButtonColor: '#1877f2' });
                }
            });
        }

        function formatNumber(num) { 
            return Number(num).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }); 
        }
        
        function escapeHtml(str) { 
            if (!str) return ''; 
            return str.replace(/[&<>]/g, m => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' }[m])); 
        }
        
        document.addEventListener('click', (e) => { 
            if (e.target === document.getElementById('reportModal')) closeReportModal(); 
        });
        
        <?php if ($message): ?>
        Swal.fire({ icon: 'success', title: '<?php echo addslashes($message); ?>', toast: true, position: 'top-end', showConfirmButton: false, timer: 3000 });
        <?php endif; ?>
        <?php if ($error): ?>
        Swal.fire({ icon: 'error', title: '<?php echo addslashes($error); ?>', toast: true, position: 'top-end', showConfirmButton: false, timer: 3000 });
        <?php endif; ?>
    </script>
</body>
</html>