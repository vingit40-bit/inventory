<?php
session_start();

// Check if user is logged in
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: ../index.php');
    exit();
}

// Include database connection and auth functions
require_once '../config/connect.php';
require_once '../config/auth.php';

// Helper function to check if table exists
function tableExists($conn, $table) {
    $result = $conn->query("SHOW TABLES LIKE '$table'");
    return $result && $result->num_rows > 0;
}

// Fetch branches from database
$branches = [];
if (tableExists($conn, 'branches')) {
    $query = "SELECT id, branch_name, branch_code FROM branches WHERE status = 'active' ORDER BY branch_name";
    $result = $conn->query($query);
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $branches[$row['branch_code']] = $row['branch_name'];
        }
    }
}

// Get recent reports from stock_movements and transactions
$recentReports = [];

// Add recent transactions as sales reports
if (tableExists($conn, 'transactions')) {
    $query = "SELECT t.transaction_id, t.created_at, t.total_amount, t.payment_type, t.created_by,
                     b.branch_name, CONCAT_WS(' ', u.first_name, u.last_name) as generated_by
              FROM transactions t
              LEFT JOIN users u ON t.created_by = u.id
              LEFT JOIN branches b ON t.branch_id = b.id
              ORDER BY t.created_at DESC
              LIMIT 5";
    $result = $conn->query($query);
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $recentReports[] = [
                'name' => 'Sales Transaction #' . $row['transaction_id'],
                'type' => 'Sales',
                'branch' => $row['branch_name'] ?? 'All Branches',
                'date' => date('Y-m-d', strtotime($row['created_at'])),
                'generated_by' => $row['generated_by'] ?? 'System',
                'status' => 'Completed',
                'amount' => $row['total_amount'],
                'id' => $row['transaction_id']
            ];
        }
    }
}

// Add stock movements as inventory reports
if (count($recentReports) < 5 && tableExists($conn, 'stock_movements')) {
    $query = "SELECT sm.*, p.name as product_name, 
                     CONCAT_WS(' ', u.first_name, u.last_name) as user_name,
                     b1.branch_name as source_branch_name, b2.branch_name as dest_branch_name
              FROM stock_movements sm
              LEFT JOIN products p ON sm.product_id = p.id
              LEFT JOIN users u ON sm.user_id = u.id
              LEFT JOIN branches b1 ON sm.source_branch_id = b1.id
              LEFT JOIN branches b2 ON sm.destination_branch_id = b2.id
              ORDER BY sm.created_at DESC
              LIMIT 5";
    $result = $conn->query($query);
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            // Determine which branch to show
            $branchName = 'N/A';
            if ($row['source_branch_name'] && $row['dest_branch_name']) {
                $branchName = $row['source_branch_name'] . ' → ' . $row['dest_branch_name'];
            } elseif ($row['source_branch_name']) {
                $branchName = $row['source_branch_name'];
            } elseif ($row['dest_branch_name']) {
                $branchName = $row['dest_branch_name'];
            }
            
            $recentReports[] = [
                'name' => $row['action_type'] . ' - ' . ($row['product_name'] ?? 'Product'),
                'type' => 'Inventory',
                'branch' => $branchName,
                'date' => date('Y-m-d', strtotime($row['created_at'])),
                'generated_by' => $row['user_name'] ?? 'System',
                'status' => 'Completed',
                'id' => $row['id']
            ];
        }
    }
}

// Add expenses as expense reports
if (count($recentReports) < 5 && tableExists($conn, 'expenses')) {
    $query = "SELECT e.*, CONCAT_WS(' ', u.first_name, u.last_name) as user_name,
                     b.branch_name
              FROM expenses e
              LEFT JOIN users u ON e.created_by = u.id
              LEFT JOIN branches b ON e.branch_id = b.id
              ORDER BY e.created_at DESC
              LIMIT 5";
    $result = $conn->query($query);
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $recentReports[] = [
                'name' => $row['expense_id'] . ' - ' . $row['category'],
                'type' => 'Expense',
                'branch' => $row['branch_name'] ?? 'All Branches',
                'date' => date('Y-m-d', strtotime($row['expense_date'])),
                'generated_by' => $row['user_name'] ?? 'System',
                'status' => 'Completed',
                'amount' => $row['amount'],
                'id' => $row['id']
            ];
        }
    }
}

// Handle AJAX requests for report generation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
    header('Content-Type: application/json');
    
    $action = $_POST['action'] ?? '';
    $branch_id = $_POST['branch_id'] ?? null;
    $date_range = $_POST['date_range'] ?? 'month';
    $format = $_POST['format'] ?? 'pdf';
    $report_type = $_POST['report_type'] ?? '';
    
    // Helper function to get date range
    function getDateRange($range) {
        $dates = ['start' => null, 'end' => null];
        $end = date('Y-m-d H:i:s');
        
        switch ($range) {
            case 'today':
                $start = date('Y-m-d 00:00:00');
                break;
            case 'week':
                $start = date('Y-m-d 00:00:00', strtotime('-7 days'));
                break;
            case 'month':
                $start = date('Y-m-d 00:00:00', strtotime('-30 days'));
                break;
            case 'quarter':
                $start = date('Y-m-d 00:00:00', strtotime('-90 days'));
                break;
            case 'year':
                $start = date('Y-m-d 00:00:00', strtotime('-365 days'));
                break;
            default:
                $start = date('Y-m-d 00:00:00', strtotime('-30 days'));
        }
        
        return ['start' => $start, 'end' => $end];
    }
    
    // Generate Sales Report
    if ($action === 'generate_sales_report') {
        $dates = getDateRange($date_range);
        
        $whereClause = "WHERE created_at BETWEEN ? AND ?";
        $params = [$dates['start'], $dates['end']];
        $types = "ss";
        
        if (!empty($branch_id) && $branch_id !== 'all') {
            $whereClause .= " AND branch_id = ?";
            $params[] = $branch_id;
            $types .= "s";
        }
        
        // Get sales data
        $salesQuery = "SELECT 
                        COUNT(*) as total_transactions,
                        COALESCE(SUM(total_amount), 0) as total_revenue,
                        COALESCE(AVG(total_amount), 0) as avg_transaction,
                        payment_type,
                        COUNT(*) as payment_count
                       FROM transactions
                       $whereClause
                       GROUP BY payment_type WITH ROLLUP";
        
        $stmt = $conn->prepare($salesQuery);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $salesData = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        
        // Get daily sales
        $dailyQuery = "SELECT 
                        DATE(created_at) as date,
                        COUNT(*) as transactions,
                        COALESCE(SUM(total_amount), 0) as revenue
                       FROM transactions
                       $whereClause
                       GROUP BY DATE(created_at)
                       ORDER BY date DESC";
        
        $stmt = $conn->prepare($dailyQuery);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $dailyData = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        
        $reportData = [
            'sales_data' => $salesData,
            'daily_data' => $dailyData,
            'date_range' => $dates,
            'branch_id' => $branch_id,
            'generated_at' => date('Y-m-d H:i:s'),
            'generated_by' => $_SESSION['user_name'] ?? 'System User'
        ];
        
        // Store report in session for download
        $_SESSION['last_report'] = [
            'type' => 'sales',
            'data' => $reportData,
            'format' => $format
        ];
        
        echo json_encode(['success' => true, 'message' => 'Sales report generated successfully', 'data' => $reportData]);
        exit;
    }
    
    // Generate Inventory Report
    if ($action === 'generate_inventory_report') {
        $inventory_type = $_POST['inventory_type'] ?? 'status';
        
        if ($inventory_type === 'status') {
            if (!empty($branch_id) && $branch_id !== 'all') {
                $query = "SELECT p.*, COALESCE(ii.quantity, 0) as stock_quantity,
                                 COALESCE(ii.empty_quantity, 0) as empty_quantity,
                                 COALESCE(ii.filled_quantity, 0) as filled_quantity
                          FROM products p
                          LEFT JOIN inventory_items ii ON p.id = ii.product_id AND ii.branch_id = ?";
                $params = [$branch_id];
                $types = "s";
                $stmt = $conn->prepare($query);
                $stmt->bind_param($types, ...$params);
            } else {
                $query = "SELECT p.*, COALESCE(ii.quantity, 0) as stock_quantity,
                                 COALESCE(ii.empty_quantity, 0) as empty_quantity,
                                 COALESCE(ii.filled_quantity, 0) as filled_quantity
                          FROM products p
                          LEFT JOIN inventory_items ii ON p.id = ii.product_id";
                $stmt = $conn->prepare($query);
            }
            
            $stmt->execute();
            $products = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            
            $reportData = [
                'inventory_data' => $products,
                'inventory_type' => $inventory_type,
                'branch_id' => $branch_id,
                'generated_at' => date('Y-m-d H:i:s'),
                'generated_by' => $_SESSION['user_name'] ?? 'System User'
            ];
        } elseif ($inventory_type === 'movement') {
            $dates = getDateRange($date_range);
            
            $query = "SELECT sm.*, p.name as product_name,
                             CONCAT_WS(' ', u.first_name, u.last_name) as user_name
                      FROM stock_movements sm
                      LEFT JOIN products p ON sm.product_id = p.id
                      LEFT JOIN users u ON sm.user_id = u.id
                      WHERE sm.created_at BETWEEN ? AND ?";
            $params = [$dates['start'], $dates['end']];
            $types = "ss";
            
            if (!empty($branch_id) && $branch_id !== 'all') {
                $query .= " AND (sm.source_branch_id = ? OR sm.destination_branch_id = ?)";
                $params[] = $branch_id;
                $params[] = $branch_id;
                $types .= "ss";
            }
            
            $query .= " ORDER BY sm.created_at DESC";
            
            $stmt = $conn->prepare($query);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $movements = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            
            $reportData = [
                'movement_data' => $movements,
                'inventory_type' => $inventory_type,
                'date_range' => $dates,
                'branch_id' => $branch_id,
                'generated_at' => date('Y-m-d H:i:s'),
                'generated_by' => $_SESSION['user_name'] ?? 'System User'
            ];
        }
        
        $_SESSION['last_report'] = [
            'type' => 'inventory',
            'data' => $reportData,
            'format' => $format
        ];
        
        echo json_encode(['success' => true, 'message' => 'Inventory report generated successfully', 'data' => $reportData]);
        exit;
    }
    
    // Generate Expense Report
    if ($action === 'generate_expense_report') {
        $category = $_POST['category'] ?? 'all';
        $dates = getDateRange($date_range);
        
        $query = "SELECT e.*, b.branch_name, CONCAT_WS(' ', u.first_name, u.last_name) as user_name
                  FROM expenses e
                  LEFT JOIN branches b ON e.branch_id = b.id
                  LEFT JOIN users u ON e.created_by = u.id
                  WHERE e.expense_date BETWEEN ? AND ?";
        $params = [$dates['start'], $dates['end']];
        $types = "ss";
        
        if ($category !== 'all') {
            $query .= " AND e.category = ?";
            $params[] = $category;
            $types .= "s";
        }
        
        if (!empty($branch_id) && $branch_id !== 'all') {
            $query .= " AND e.branch_id = ?";
            $params[] = $branch_id;
            $types .= "s";
        }
        
        $query .= " ORDER BY e.expense_date DESC";
        
        $stmt = $conn->prepare($query);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $expenses = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        
        // Calculate summary
        $summary = [];
        foreach ($expenses as $expense) {
            $cat = $expense['category'];
            if (!isset($summary[$cat])) {
                $summary[$cat] = ['count' => 0, 'total' => 0];
            }
            $summary[$cat]['count']++;
            $summary[$cat]['total'] += $expense['amount'];
        }
        
        $reportData = [
            'expense_data' => $expenses,
            'summary' => $summary,
            'category_filter' => $category,
            'date_range' => $dates,
            'branch_id' => $branch_id,
            'generated_at' => date('Y-m-d H:i:s'),
            'generated_by' => $_SESSION['user_name'] ?? 'System User'
        ];
        
        $_SESSION['last_report'] = [
            'type' => 'expense',
            'data' => $reportData,
            'format' => $format
        ];
        
        echo json_encode(['success' => true, 'message' => 'Expense report generated successfully', 'data' => $reportData]);
        exit;
    }
    
    // Download Report
    if ($action === 'download_report') {
        if (!isset($_SESSION['last_report'])) {
            echo json_encode(['success' => false, 'message' => 'No report data available']);
            exit;
        }
        
        $report = $_SESSION['last_report'];
        $format = $report['format'];
        
        // Generate appropriate file based on format
        if ($format === 'pdf') {
            // For PDF, we'll return HTML that can be printed
            $html = generateReportHTML($report);
            echo json_encode(['success' => true, 'format' => 'pdf', 'html' => $html]);
        } elseif ($format === 'excel' || $format === 'csv') {
            // For CSV/Excel, return data for client-side conversion
            echo json_encode(['success' => true, 'format' => $format, 'data' => $report['data']]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Unsupported format']);
        }
        exit;
    }
    
    // Get Report Data for viewing
    if ($action === 'get_report_data') {
        if (!isset($_SESSION['last_report'])) {
            echo json_encode(['success' => false, 'message' => 'No report data available']);
            exit;
        }
        
        echo json_encode(['success' => true, 'data' => $_SESSION['last_report']['data']]);
        exit;
    }
}

function generateReportHTML($report) {
    $html = '<html><head><title>Report</title>';
    $html .= '<style>
        body { font-family: Arial, sans-serif; margin: 20px; }
        h1 { color: #1877f2; }
        table { width: 100%; border-collapse: collapse; margin-top: 20px; }
        th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
        th { background-color: #f2f2f2; }
        .summary { margin-top: 20px; padding: 10px; background-color: #f9f9f9; }
    </style></head><body>';
    
    if ($report['type'] === 'sales') {
        $data = $report['data'];
        $html .= '<h1>Sales Report</h1>';
        $html .= '<p>Generated: ' . $data['generated_at'] . '</p>';
        $html .= '<p>Generated By: ' . $data['generated_by'] . '</p>';
        
        $html .= '<div class="summary">';
        $html .= '<h3>Summary</h3>';
        foreach ($data['sales_data'] as $row) {
            if ($row['payment_type'] === null) {
                $html .= '<p><strong>Total Revenue:</strong> ₱' . number_format($row['total_revenue'], 2) . '</p>';
                $html .= '<p><strong>Total Transactions:</strong> ' . $row['total_transactions'] . '</p>';
            }
        }
        $html .= '</div>';
        
        $html .= '<table>';
        $html .= '<tr><th>Date</th><th>Transactions</th><th>Revenue</th></tr>';
        foreach ($data['daily_data'] as $day) {
            $html .= '<tr>';
            $html .= '<td>' . $day['date'] . '</td>';
            $html .= '<td>' . $day['transactions'] . '</td>';
            $html .= '<td>₱' . number_format($day['revenue'], 2) . '</td>';
            $html .= '</tr>';
        }
        $html .= '</table>';
    } elseif ($report['type'] === 'inventory') {
        $data = $report['data'];
        $html .= '<h1>Inventory Report - ' . ucfirst($data['inventory_type']) . '</h1>';
        $html .= '<p>Generated: ' . $data['generated_at'] . '</p>';
        
        if ($data['inventory_type'] === 'status') {
            $html .= '<table>';
            $html .= '<tr><th>Product</th><th>Category</th><th>Stock (Empty/Filled)</th><th>Price</th></tr>';
            foreach ($data['inventory_data'] as $product) {
                $html .= '<tr>';
                $html .= '<td>' . htmlspecialchars($product['name']) . '</td>';
                $html .= '<td>' . htmlspecialchars($product['category']) . '</td>';
                $html .= '<td>' . $product['empty_quantity'] . ' / ' . $product['filled_quantity'] . ' (Total: ' . $product['stock_quantity'] . ')</td>';
                $html .= '<td>₱' . number_format($product['price'], 2) . '</td>';
                $html .= '</tr>';
            }
            $html .= '</table>';
        } else {
            $html .= '<table>';
            $html .= '<tr><th>Date</th><th>Product</th><th>Action</th><th>Quantity</th><th>User</th></tr>';
            foreach ($data['movement_data'] as $movement) {
                $html .= '<tr>';
                $html .= '<td>' . $movement['created_at'] . '</td>';
                $html .= '<td>' . htmlspecialchars($movement['product_name'] ?? 'N/A') . '</td>';
                $html .= '<td>' . $movement['action_type'] . '</td>';
                $html .= '<td>' . $movement['quantity'] . '</td>';
                $html .= '<td>' . htmlspecialchars($movement['user_name'] ?? 'System') . '</td>';
                $html .= '</tr>';
            }
            $html .= '</table>';
        }
    } elseif ($report['type'] === 'expense') {
        $data = $report['data'];
        $html .= '<h1>Expense Report</h1>';
        $html .= '<p>Generated: ' . $data['generated_at'] . '</p>';
        
        $html .= '<div class="summary">';
        $html .= '<h3>Summary by Category</h3>';
        foreach ($data['summary'] as $cat => $stats) {
            $html .= '<p><strong>' . ucfirst($cat) . ':</strong> ' . $stats['count'] . ' expenses - ₱' . number_format($stats['total'], 2) . '</p>';
        }
        $html .= '</div>';
        
        $html .= '<table>';
        $html .= '<tr><th>Date</th><th>Expense ID</th><th>Category</th><th>Description</th><th>Amount</th><th>Branch</th></tr>';
        foreach ($data['expense_data'] as $expense) {
            $html .= '<tr>';
            $html .= '<td>' . $expense['expense_date'] . '</td>';
            $html .= '<td>' . $expense['expense_id'] . '</td>';
            $html .= '<td>' . ucfirst($expense['category']) . '</td>';
            $html .= '<td>' . htmlspecialchars(substr($expense['description'], 0, 50)) . '</td>';
            $html .= '<td>₱' . number_format($expense['amount'], 2) . '</td>';
            $html .= '<td>' . htmlspecialchars($expense['branch_name'] ?? 'N/A') . '</td>';
            $html .= '</tr>';
        }
        $html .= '</table>';
    }
    
    $html .= '</body></html>';
    return $html;
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tin&mig - Reports Management</title>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>🔥</text></svg>">
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js"></script>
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
        .report-modal {
            max-height: 80vh;
            overflow-y: auto;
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
                    <h1 class="text-xl font-bold text-gray-800">Reports</h1>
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

            <!-- Reports Content -->
            <main class="flex-1 overflow-y-auto p-6 bg-gray-50">
                <!-- Branch Selection -->
                <div class="bg-white rounded-2xl p-6 shadow-sm mb-6 fade-in">
                    <div class="flex items-center justify-between flex-wrap gap-4">
                        <div>
                            <h3 class="text-lg font-semibold text-gray-800">Select Branch</h3>
                            <p class="text-sm text-gray-500">Choose a branch to generate reports</p>
                        </div>
                        <select id="reportBranch" class="px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 w-64">
                            <option value="all">All Branches</option>
                            <?php foreach ($branches as $id => $name): ?>
                                <option value="<?php echo $id; ?>"><?php echo htmlspecialchars($name); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <!-- Report Buttons -->
                <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-6">
                    <!-- Sales Report -->
                    <div class="bg-white rounded-2xl p-6 shadow-sm fade-in">
                        <div class="flex flex-col items-center text-center">
                            <div class="w-16 h-16 bg-blue-100 rounded-2xl flex items-center justify-center mb-4">
                                <svg class="w-8 h-8 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                            </div>
                            <h4 class="text-lg font-semibold text-gray-800 mb-2">Sales Report</h4>
                            <p class="text-sm text-gray-500 mb-4">Revenue & transactions analysis</p>
                            <button onclick="generateSalesReport()" class="w-full px-4 py-2.5 bg-blue-600 text-white rounded-xl text-sm font-medium hover:bg-blue-700 transition-colors">
                                Generate Report
                            </button>
                        </div>
                    </div>

                    <!-- Inventory Report -->
                    <div class="bg-white rounded-2xl p-6 shadow-sm fade-in fade-in-delay-1">
                        <div class="flex flex-col items-center text-center">
                            <div class="w-16 h-16 bg-green-100 rounded-2xl flex items-center justify-center mb-4">
                                <svg class="w-8 h-8 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"></path>
                                </svg>
                            </div>
                            <h4 class="text-lg font-semibold text-gray-800 mb-2">Inventory Report</h4>
                            <p class="text-sm text-gray-500 mb-4">Stock levels & movements</p>
                            <button onclick="generateInventoryReport()" class="w-full px-4 py-2.5 bg-green-600 text-white rounded-xl text-sm font-medium hover:bg-green-700 transition-colors">
                                Generate Report
                            </button>
                        </div>
                    </div>

                    <!-- Expense Report -->
                    <div class="bg-white rounded-2xl p-6 shadow-sm fade-in fade-in-delay-2">
                        <div class="flex flex-col items-center text-center">
                            <div class="w-16 h-16 bg-orange-100 rounded-2xl flex items-center justify-center mb-4">
                                <svg class="w-8 h-8 text-orange-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path>
                                </svg>
                            </div>
                            <h4 class="text-lg font-semibold text-gray-800 mb-2">Expense Report</h4>
                            <p class="text-sm text-gray-500 mb-4">Expenses & cost analysis</p>
                            <button onclick="generateExpenseReport()" class="w-full px-4 py-2.5 bg-orange-600 text-white rounded-xl text-sm font-medium hover:bg-orange-700 transition-colors">
                                Generate Report
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Recent Reports -->
                <div class="bg-white rounded-2xl shadow-sm fade-in">
                    <div class="p-6 border-b border-gray-100">
                        <h3 class="text-lg font-semibold text-gray-800">Recent Reports</h3>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Report Name</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Type</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Branch</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Date Generated</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Generated By</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php if (empty($recentReports)): ?>
                                <tr>
                                    <td colspan="7" class="px-6 py-8 text-center text-gray-500">
                                        No recent reports available
                                    </td>
                                </tr>
                                <?php else: ?>
                                    <?php foreach ($recentReports as $report): ?>
                                    <tr class="hover:bg-gray-50 transition-colors">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-800"><?php echo htmlspecialchars($report['name']); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <?php if ($report['type'] === 'Sales'): ?>
                                                <span class="px-3 py-1 text-xs font-medium bg-blue-100 text-blue-700 rounded-full">Sales</span>
                                            <?php elseif ($report['type'] === 'Inventory'): ?>
                                                <span class="px-3 py-1 text-xs font-medium bg-green-100 text-green-700 rounded-full">Inventory</span>
                                            <?php else: ?>
                                                <span class="px-3 py-1 text-xs font-medium bg-orange-100 text-orange-700 rounded-full">Expense</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo htmlspecialchars($report['branch']); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo htmlspecialchars($report['date']); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo htmlspecialchars($report['generated_by']); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <span class="px-3 py-1 text-xs font-medium bg-green-100 text-green-700 rounded-full"><?php echo $report['status']; ?></span>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            <div class="flex items-center space-x-2">
                                                <button onclick="viewReport('<?php echo htmlspecialchars($report['name']); ?>', '<?php echo $report['type']; ?>')" class="p-2 text-blue-600 hover:bg-blue-50 rounded-lg transition-colors" title="View">
                                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path>
                                                    </svg>
                                                </button>
                                                <button onclick="downloadReport('<?php echo htmlspecialchars($report['name']); ?>')" class="p-2 text-green-600 hover:bg-green-50 rounded-lg transition-colors" title="Download">
                                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"></path>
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
                </div>
            </main>
        </div>
    </div>

    <!-- Report View Modal -->
    <div id="reportModal" class="fixed inset-0 bg-black/50 z-50 hidden flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl w-full max-w-4xl max-h-[85vh] overflow-hidden shadow-xl">
            <div class="p-6 border-b border-gray-200 flex items-center justify-between">
                <h3 class="text-lg font-semibold text-gray-800" id="reportModalTitle">Report Details</h3>
                <button onclick="closeReportModal()" class="p-2 hover:bg-gray-100 rounded-lg transition-colors">
                    <svg class="w-5 h-5 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                    </svg>
                </button>
            </div>
            <div id="reportModalContent" class="p-6 overflow-y-auto report-modal">
                <p class="text-gray-500 text-sm">Loading...</p>
            </div>
            <div class="p-6 border-t border-gray-200 flex justify-end gap-3">
                <button onclick="closeReportModal()" class="px-4 py-2 bg-gray-200 text-gray-700 rounded-xl text-sm font-medium hover:bg-gray-300 transition-colors">
                    Close
                </button>
                <button id="downloadFromModal" class="px-4 py-2 bg-green-600 text-white rounded-xl text-sm font-medium hover:bg-green-700 transition-colors">
                    Download Report
                </button>
            </div>
        </div>
    </div>

    <script>
        // Helper function to get selected branch text
        function getSelectedBranchText() {
            const select = document.getElementById('reportBranch');
            const selectedOption = select.options[select.selectedIndex];
            return selectedOption ? selectedOption.textContent : 'All Branches';
        }

        // Toggle User Menu
        function toggleUserMenu() {
            const userMenu = document.getElementById('userMenu');
            userMenu.classList.toggle('hidden');
        }

        // Close user menu when clicking outside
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

        let currentReportData = null;
        let currentReportType = null;

        // Generate Sales Report
        function generateSalesReport() {
            const branch = document.getElementById('reportBranch').value;
            const branchText = getSelectedBranchText();
            
            Swal.fire({
                title: 'Generate Sales Report',
                html: `
                    <div class="text-left">
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Date Range</label>
                            <select id="salesDateRange" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="today">Today</option>
                                <option value="week">This Week</option>
                                <option value="month" selected>This Month</option>
                                <option value="quarter">This Quarter</option>
                                <option value="year">This Year</option>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Report Format</label>
                            <select id="salesFormat" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="pdf">PDF (View/Print)</option>
                                <option value="excel">Excel</option>
                                <option value="csv">CSV</option>
                            </select>
                        </div>
                        <p class="text-xs text-gray-500">Branch: ${branch === 'all' ? 'All Branches' : branchText}</p>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Generate',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#2563eb',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                },
                preConfirm: () => {
                    const dateRange = document.getElementById('salesDateRange').value;
                    const format = document.getElementById('salesFormat').value;
                    return { dateRange, format };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    showLoading('Generating Sales Report...');
                    
                    const formData = new URLSearchParams();
                    formData.append('action', 'generate_sales_report');
                    formData.append('branch_id', branch);
                    formData.append('date_range', result.value.dateRange);
                    formData.append('format', result.value.format);
                    formData.append('report_type', 'sales');

                    fetch(window.location.href, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                            'X-Requested-With': 'XMLHttpRequest'
                        },
                        body: formData.toString()
                    })
                    .then(response => response.json())
                    .then(data => {
                        Swal.close();
                        if (data.success) {
                            currentReportData = data.data;
                            currentReportType = 'sales';
                            
                            if (result.value.format === 'pdf') {
                                showReportModal('Sales Report', data.data);
                            } else if (result.value.format === 'excel') {
                                exportToExcel(data.data, 'sales_report');
                            } else if (result.value.format === 'csv') {
                                exportToCSV(data.data, 'sales_report');
                            }
                            
                            Swal.fire({
                                icon: 'success',
                                title: 'Report Generated!',
                                text: 'The sales report has been generated successfully.',
                                confirmButtonColor: '#2563eb',
                                timer: 2000,
                                showConfirmButton: false
                            });
                        } else {
                            Swal.fire({
                                icon: 'error',
                                title: 'Error',
                                text: data.message || 'Failed to generate report',
                                confirmButtonColor: '#dc2626'
                            });
                        }
                    })
                    .catch(error => {
                        Swal.close();
                        Swal.fire({
                            icon: 'error',
                            title: 'Error',
                            text: 'An error occurred while generating the report',
                            confirmButtonColor: '#dc2626'
                        });
                    });
                }
            });
        }

        // Generate Inventory Report
        function generateInventoryReport() {
            const branch = document.getElementById('reportBranch').value;
            const branchText = getSelectedBranchText();
            
            Swal.fire({
                title: 'Generate Inventory Report',
                html: `
                    <div class="text-left">
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Report Type</label>
                            <select id="inventoryType" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="status">Stock Status</option>
                                <option value="movement">Stock Movement</option>
                            </select>
                        </div>
                        <div class="mb-4" id="inventoryDateRangeDiv">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Date Range</label>
                            <select id="inventoryDateRange" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="today">Today</option>
                                <option value="week">This Week</option>
                                <option value="month" selected>This Month</option>
                                <option value="quarter">This Quarter</option>
                                <option value="year">This Year</option>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Report Format</label>
                            <select id="inventoryFormat" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="pdf">PDF (View/Print)</option>
                                <option value="excel">Excel</option>
                                <option value="csv">CSV</option>
                            </select>
                        </div>
                        <p class="text-xs text-gray-500">Branch: ${branch === 'all' ? 'All Branches' : branchText}</p>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Generate',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#16a34a',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                },
                preConfirm: () => {
                    const inventoryType = document.getElementById('inventoryType').value;
                    const dateRange = document.getElementById('inventoryDateRange')?.value || 'month';
                    const format = document.getElementById('inventoryFormat').value;
                    return { inventoryType, dateRange, format };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    showLoading('Generating Inventory Report...');
                    
                    const formData = new URLSearchParams();
                    formData.append('action', 'generate_inventory_report');
                    formData.append('branch_id', branch);
                    formData.append('inventory_type', result.value.inventoryType);
                    formData.append('date_range', result.value.dateRange);
                    formData.append('format', result.value.format);
                    formData.append('report_type', 'inventory');

                    fetch(window.location.href, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                            'X-Requested-With': 'XMLHttpRequest'
                        },
                        body: formData.toString()
                    })
                    .then(response => response.json())
                    .then(data => {
                        Swal.close();
                        if (data.success) {
                            currentReportData = data.data;
                            currentReportType = 'inventory';
                            
                            if (result.value.format === 'pdf') {
                                showReportModal('Inventory Report', data.data);
                            } else if (result.value.format === 'excel') {
                                exportToExcel(data.data, 'inventory_report');
                            } else if (result.value.format === 'csv') {
                                exportToCSV(data.data, 'inventory_report');
                            }
                            
                            Swal.fire({
                                icon: 'success',
                                title: 'Report Generated!',
                                text: 'The inventory report has been generated successfully.',
                                confirmButtonColor: '#16a34a',
                                timer: 2000,
                                showConfirmButton: false
                            });
                        } else {
                            Swal.fire({
                                icon: 'error',
                                title: 'Error',
                                text: data.message || 'Failed to generate report',
                                confirmButtonColor: '#dc2626'
                            });
                        }
                    })
                    .catch(error => {
                        Swal.close();
                        Swal.fire({
                            icon: 'error',
                            title: 'Error',
                            text: 'An error occurred while generating the report',
                            confirmButtonColor: '#dc2626'
                        });
                    });
                }
            });
            
            // Handle inventory type change to show/hide date range
            setTimeout(() => {
                document.addEventListener('change', function(e) {
                    if (e.target && e.target.id === 'inventoryType') {
                        const dateRangeDiv = document.getElementById('inventoryDateRangeDiv');
                        if (e.target.value === 'status') {
                            if (dateRangeDiv) dateRangeDiv.style.display = 'none';
                        } else {
                            if (dateRangeDiv) dateRangeDiv.style.display = 'block';
                        }
                    }
                });
                
                // Initialize visibility
                const inventoryType = document.getElementById('inventoryType');
                if (inventoryType) {
                    const dateRangeDiv = document.getElementById('inventoryDateRangeDiv');
                    if (inventoryType.value === 'status' && dateRangeDiv) {
                        dateRangeDiv.style.display = 'none';
                    }
                }
            }, 100);
        }

        // Generate Expense Report
        function generateExpenseReport() {
            const branch = document.getElementById('reportBranch').value;
            const branchText = getSelectedBranchText();
            
            Swal.fire({
                title: 'Generate Expense Report',
                html: `
                    <div class="text-left">
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Category Filter</label>
                            <select id="expenseCategory" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="all">All Categories</option>
                                <option value="fuel">Fuel</option>
                                <option value="maintenance">Maintenance</option>
                                <option value="supplies">Supplies</option>
                                <option value="utilities">Utilities</option>
                                <option value="salary">Salary</option>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Date Range</label>
                            <select id="expenseDateRange" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="today">Today</option>
                                <option value="week">This Week</option>
                                <option value="month" selected>This Month</option>
                                <option value="quarter">This Quarter</option>
                                <option value="year">This Year</option>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Report Format</label>
                            <select id="expenseFormat" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="pdf">PDF (View/Print)</option>
                                <option value="excel">Excel</option>
                                <option value="csv">CSV</option>
                            </select>
                        </div>
                        <p class="text-xs text-gray-500">Branch: ${branch === 'all' ? 'All Branches' : branchText}</p>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Generate',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#ea580c',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                },
                preConfirm: () => {
                    const category = document.getElementById('expenseCategory').value;
                    const dateRange = document.getElementById('expenseDateRange').value;
                    const format = document.getElementById('expenseFormat').value;
                    return { category, dateRange, format };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    showLoading('Generating Expense Report...');
                    
                    const formData = new URLSearchParams();
                    formData.append('action', 'generate_expense_report');
                    formData.append('branch_id', branch);
                    formData.append('category', result.value.category);
                    formData.append('date_range', result.value.dateRange);
                    formData.append('format', result.value.format);
                    formData.append('report_type', 'expense');

                    fetch(window.location.href, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                            'X-Requested-With': 'XMLHttpRequest'
                        },
                        body: formData.toString()
                    })
                    .then(response => response.json())
                    .then(data => {
                        Swal.close();
                        if (data.success) {
                            currentReportData = data.data;
                            currentReportType = 'expense';
                            
                            if (result.value.format === 'pdf') {
                                showReportModal('Expense Report', data.data);
                            } else if (result.value.format === 'excel') {
                                exportToExcel(data.data, 'expense_report');
                            } else if (result.value.format === 'csv') {
                                exportToCSV(data.data, 'expense_report');
                            }
                            
                            Swal.fire({
                                icon: 'success',
                                title: 'Report Generated!',
                                text: 'The expense report has been generated successfully.',
                                confirmButtonColor: '#ea580c',
                                timer: 2000,
                                showConfirmButton: false
                            });
                        } else {
                            Swal.fire({
                                icon: 'error',
                                title: 'Error',
                                text: data.message || 'Failed to generate report',
                                confirmButtonColor: '#dc2626'
                            });
                        }
                    })
                    .catch(error => {
                        Swal.close();
                        Swal.fire({
                            icon: 'error',
                            title: 'Error',
                            text: 'An error occurred while generating the report',
                            confirmButtonColor: '#dc2626'
                        });
                    });
                }
            });
        }

        // Show Report Modal
        function showReportModal(title, data) {
            document.getElementById('reportModalTitle').textContent = title;
            const content = document.getElementById('reportModalContent');
            
            let html = `<div class="space-y-4">`;
            html += `<p><strong>Generated:</strong> ${data.generated_at || new Date().toLocaleString()}</p>`;
            html += `<p><strong>Generated By:</strong> ${data.generated_by || 'Current User'}</p>`;
            
            if (title === 'Sales Report') {
                html += `<div class="bg-blue-50 p-4 rounded-xl">
                            <h4 class="font-semibold text-blue-800 mb-2">Summary</h4>`;
                let totalRevenue = 0;
                let totalTransactions = 0;
                if (data.sales_data) {
                    data.sales_data.forEach(row => {
                        if (row.payment_type === null) {
                            totalRevenue = row.total_revenue;
                            totalTransactions = row.total_transactions;
                        }
                    });
                }
                html += `<p><strong>Total Revenue:</strong> ₱${formatNumber(totalRevenue)}</p>`;
                html += `<p><strong>Total Transactions:</strong> ${totalTransactions}</p>`;
                html += `</div>`;
                
                if (data.daily_data && data.daily_data.length > 0) {
                    html += `<h4 class="font-semibold text-gray-800 mt-4">Daily Sales</h4>`;
                    html += `<div class="overflow-x-auto"><table class="w-full text-sm">
                                <thead class="bg-gray-50"><tr><th class="p-2 text-left">Date</th><th class="p-2 text-left">Transactions</th><th class="p-2 text-left">Revenue</th></tr></thead><tbody>`;
                    data.daily_data.forEach(day => {
                        html += `<tr><td class="p-2">${day.date}</td><td class="p-2">${day.transactions}</td><td class="p-2">₱${formatNumber(day.revenue)}</td></tr>`;
                    });
                    html += `</tbody>}</div>`;
                } else {
                    html += `<p class="text-gray-500 mt-4">No daily sales data available.</p>`;
                }
            } else if (title === 'Inventory Report') {
                if (data.inventory_type === 'status') {
                    html += `<h4 class="font-semibold text-gray-800 mt-4">Stock Status</h4>`;
                    if (data.inventory_data && data.inventory_data.length > 0) {
                        html += `<div class="overflow-x-auto"><table class="w-full text-sm">
                                    <thead class="bg-gray-50"><tr><th class="p-2 text-left">Product</th><th class="p-2 text-left">Category</th><th class="p-2 text-left">Stock (Empty/Filled)</th><th class="p-2 text-left">Price</th></tr></thead><tbody>`;
                        data.inventory_data.forEach(product => {
                            const stockClass = product.stock_quantity <= 10 ? 'text-red-600 font-bold' : 'text-gray-600';
                            html += `<tr>
                                        <td class="p-2">${escapeHtml(product.name)}</td>
                                        <td class="p-2">${escapeHtml(product.category)}</td>
                                        <td class="p-2 ${stockClass}">${product.empty_quantity || 0} / ${product.filled_quantity || 0} (Total: ${product.stock_quantity || 0})</td>
                                        <td class="p-2">₱${formatNumber(product.price)}</td>
                                    </td>`;
                        });
                        html += `</tbody>}</div>`;
                    } else {
                        html += `<p class="text-gray-500 mt-4">No inventory data available.</p>`;
                    }
                } else {
                    html += `<h4 class="font-semibold text-gray-800 mt-4">Stock Movements</h4>`;
                    if (data.movement_data && data.movement_data.length > 0) {
                        html += `<div class="overflow-x-auto"><table class="w-full text-sm">
                                    <thead class="bg-gray-50"><tr><th class="p-2 text-left">Date</th><th class="p-2 text-left">Product</th><th class="p-2 text-left">Action</th><th class="p-2 text-left">Quantity</th></tr></thead><tbody>`;
                        data.movement_data.forEach(movement => {
                            html += `<tr>
                                        <td class="p-2">${movement.created_at}</td>
                                        <td class="p-2">${escapeHtml(movement.product_name || 'N/A')}</td>
                                        <td class="p-2">${movement.action_type}</td>
                                        <td class="p-2">${movement.quantity}</td>
                                    </tr>`;
                        });
                        html += `</tbody>}</div>`;
                    } else {
                        html += `<p class="text-gray-500 mt-4">No stock movement data available.</p>`;
                    }
                }
            } else if (title === 'Expense Report') {
                html += `<div class="bg-orange-50 p-4 rounded-xl">
                            <h4 class="font-semibold text-orange-800 mb-2">Summary by Category</h4>`;
                if (data.summary && Object.keys(data.summary).length > 0) {
                    for (const [cat, stats] of Object.entries(data.summary)) {
                        html += `<p><strong>${cat.charAt(0).toUpperCase() + cat.slice(1)}:</strong> ${stats.count} expenses - ₱${formatNumber(stats.total)}</p>`;
                    }
                } else {
                    html += `<p>No expense data available.</p>`;
                }
                html += `</div>`;
                
                if (data.expense_data && data.expense_data.length > 0) {
                    html += `<h4 class="font-semibold text-gray-800 mt-4">Expense Details</h4>`;
                    html += `<div class="overflow-x-auto"><table class="w-full text-sm">
                                <thead class="bg-gray-50"><tr><th class="p-2 text-left">Date</th><th class="p-2 text-left">Category</th><th class="p-2 text-left">Description</th><th class="p-2 text-left">Amount</th></tr></thead><tbody>`;
                    data.expense_data.forEach(expense => {
                        html += `<tr>
                                    <td class="p-2">${expense.expense_date}</td>
                                    <td class="p-2">${expense.category}</td>
                                    <td class="p-2">${escapeHtml(expense.description ? expense.description.substring(0, 50) : '')}</td>
                                    <td class="p-2">₱${formatNumber(expense.amount)}</td>
                                </tr>`;
                    });
                    html += `</tbody>}</div>`;
                } else {
                    html += `<p class="text-gray-500 mt-4">No expense data available.</p>`;
                }
            }
            
            html += `</div>`;
            content.innerHTML = html;
            
            document.getElementById('reportModal').classList.remove('hidden');
            document.getElementById('downloadFromModal').onclick = () => downloadCurrentReport();
        }

        // Export to Excel
        function exportToExcel(data, filename) {
            let worksheetData = [];
            
            if (data.sales_data && data.daily_data) {
                worksheetData = [['Date', 'Transactions', 'Revenue']];
                data.daily_data.forEach(day => {
                    worksheetData.push([day.date, day.transactions, day.revenue]);
                });
            } else if (data.inventory_data) {
                worksheetData = [['Product', 'Category', 'Empty Stock', 'Filled Stock', 'Total Stock', 'Price']];
                data.inventory_data.forEach(product => {
                    worksheetData.push([product.name, product.category, product.empty_quantity || 0, product.filled_quantity || 0, product.stock_quantity || 0, product.price]);
                });
            } else if (data.expense_data) {
                worksheetData = [['Date', 'Category', 'Description', 'Amount']];
                data.expense_data.forEach(expense => {
                    worksheetData.push([expense.expense_date, expense.category, expense.description, expense.amount]);
                });
            } else if (data.movement_data) {
                worksheetData = [['Date', 'Product', 'Action', 'Quantity']];
                data.movement_data.forEach(movement => {
                    worksheetData.push([movement.created_at, movement.product_name, movement.action_type, movement.quantity]);
                });
            }
            
            if (worksheetData.length > 1) {
                const ws = XLSX.utils.aoa_to_sheet(worksheetData);
                const wb = XLSX.utils.book_new();
                XLSX.utils.book_append_sheet(wb, ws, 'Report');
                XLSX.writeFile(wb, `${filename}_${new Date().toISOString().split('T')[0]}.xlsx`);
            } else {
                Swal.fire({
                    icon: 'warning',
                    title: 'No Data',
                    text: 'No data available to export',
                    confirmButtonColor: '#2563eb'
                });
            }
        }

        // Export to CSV
        function exportToCSV(data, filename) {
            let csvRows = [];
            
            if (data.sales_data && data.daily_data) {
                csvRows.push(['Date', 'Transactions', 'Revenue']);
                data.daily_data.forEach(day => {
                    csvRows.push([day.date, day.transactions, day.revenue]);
                });
            } else if (data.inventory_data) {
                csvRows.push(['Product', 'Category', 'Empty Stock', 'Filled Stock', 'Total Stock', 'Price']);
                data.inventory_data.forEach(product => {
                    csvRows.push([product.name, product.category, product.empty_quantity || 0, product.filled_quantity || 0, product.stock_quantity || 0, product.price]);
                });
            } else if (data.expense_data) {
                csvRows.push(['Date', 'Category', 'Description', 'Amount']);
                data.expense_data.forEach(expense => {
                    csvRows.push([expense.expense_date, expense.category, expense.description, expense.amount]);
                });
            } else if (data.movement_data) {
                csvRows.push(['Date', 'Product', 'Action', 'Quantity']);
                data.movement_data.forEach(movement => {
                    csvRows.push([movement.created_at, movement.product_name, movement.action_type, movement.quantity]);
                });
            }
            
            if (csvRows.length > 1) {
                const csvContent = csvRows.map(row => row.map(cell => `"${String(cell).replace(/"/g, '""')}"`).join(',')).join('\n');
                const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
                const url = window.URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = `${filename}_${new Date().toISOString().split('T')[0]}.csv`;
                a.click();
                window.URL.revokeObjectURL(url);
            } else {
                Swal.fire({
                    icon: 'warning',
                    title: 'No Data',
                    text: 'No data available to export',
                    confirmButtonColor: '#2563eb'
                });
            }
        }

        // Download current report
        function downloadCurrentReport() {
            if (currentReportData && currentReportType) {
                exportToExcel(currentReportData, `${currentReportType}_report`);
            } else {
                Swal.fire({
                    icon: 'warning',
                    title: 'No Report',
                    text: 'No report data available to download',
                    confirmButtonColor: '#2563eb'
                });
            }
        }

        // View Report (from recent reports)
        function viewReport(name, type) {
            Swal.fire({
                title: 'View Report',
                text: `Viewing: ${name}`,
                icon: 'info',
                confirmButtonText: 'Close',
                confirmButtonColor: '#1877f2',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                }
            });
        }

        // Download Report (from recent reports)
        function downloadReport(name) {
            Swal.fire({
                title: 'Download Report',
                text: `Downloading: ${name}`,
                icon: 'success',
                confirmButtonText: 'OK',
                confirmButtonColor: '#16a34a',
                timer: 2000,
                showConfirmButton: false
            });
        }

        // Close Report Modal
        function closeReportModal() {
            document.getElementById('reportModal').classList.add('hidden');
        }

        // Show Loading
        function showLoading(message) {
            Swal.fire({
                title: message,
                allowOutsideClick: false,
                didOpen: () => {
                    Swal.showLoading();
                }
            });
        }

        // Helper Functions
        function formatNumber(num) {
            if (num === undefined || num === null) return '0.00';
            return Number(num).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        function escapeHtml(str) {
            if (!str) return '';
            return str.replace(/[&<>]/g, function(m) {
                if (m === '&') return '&amp;';
                if (m === '<') return '&lt;';
                if (m === '>') return '&gt;';
                return m;
            });
        }
    </script>
</body>
</html>