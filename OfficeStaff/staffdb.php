<?php
session_start();

// Check if user is logged in and is office staff
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['user_role'] !== 'officestaff') {
    header('Location: ../index.php');
    exit();
}

// Include database connection
require_once '../config/connect.php';

// Get branch information for office staff
$branchId = (int) ($_SESSION['user_branch_id'] ?? 0);
$branchName = trim((string) ($_SESSION['user_branch_name'] ?? ''));

// Get branches from database (like admin version)
$branches = ['all' => 'All Branches'];
if (tableExists($conn, 'branches')) {
    $result = $conn->query("SELECT branch_code, branch_name FROM branches WHERE status = 'active' AND branch_code != 'all' ORDER BY branch_name");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            // Skip any branch that might have 'all' as code to avoid duplication
            if ($row['branch_code'] !== 'all') {
                $branches[$row['branch_code']] = $row['branch_name'];
            }
        }
    }
}

// Get selected branch from URL parameter or default to 'all' (like admin version)
$selectedBranch = isset($_GET['branch']) && isset($branches[$_GET['branch']]) ? $_GET['branch'] : 'all';

// Helper function to check if table exists
function tableExists($conn, $table) {
    $result = $conn->query("SHOW TABLES LIKE '$table'");
    return $result && $result->num_rows > 0;
}

// Ensure inventory quantity columns exist (from inventorymonitoring.php)
function ensureInventoryQuantityColumns($conn): bool {
    if (!tableExists($conn, 'inventory_items')) {
        return false;
    }

    $columnDefinitions = [
        'filled_quantity' => "ALTER TABLE inventory_items ADD COLUMN filled_quantity INT NOT NULL DEFAULT 0 AFTER quantity",
        'empty_quantity' => "ALTER TABLE inventory_items ADD COLUMN empty_quantity INT NOT NULL DEFAULT 0 AFTER filled_quantity",
    ];

    foreach ($columnDefinitions as $columnName => $sql) {
        $result = $conn->query("SHOW COLUMNS FROM inventory_items LIKE '{$columnName}'");
        if (!$result || $result->num_rows === 0) {
            if ($conn->query($sql) !== true) {
                return false;
            }
        }
    }

    $conn->query("
        UPDATE inventory_items ii
        INNER JOIN products p ON p.id = ii.product_id
        SET
            ii.filled_quantity = CASE
                WHEN LOWER(p.category) LIKE '%refill%' OR LOWER(p.category) LIKE '%filled%' THEN ii.quantity
                ELSE 0
            END,
            ii.empty_quantity = CASE
                WHEN LOWER(p.category) LIKE '%cylinder%' OR LOWER(p.category) LIKE '%empty%' THEN ii.quantity
                ELSE 0
            END
        WHERE ii.quantity > 0
          AND ii.filled_quantity = 0
          AND ii.empty_quantity = 0
    ");

    return true;
}

// Fetch dynamic KPI data (like admin/admindb.php)
$deliveredToday = 0;
$lowStockAlerts = 0;
$activeCustomers = 0;
$totalRevenueToday = 0;
$monthlyRevenue = 0;
$totalInventory = 0;
$filledCylinders = 0;
$emptyCylinders = 0;

// Dynamic sales data from transactions (like admin version)
if (tableExists($conn, 'transactions')) {
    $whereClause = $selectedBranch !== 'all' ? "WHERE branch_id = (SELECT id FROM branches WHERE branch_code = ?)" : "WHERE 1=1";
    
    // Delivered today
    $sql = "SELECT COUNT(*) as count FROM transactions $whereClause AND DATE(created_at) = CURDATE()";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        if ($selectedBranch !== 'all') $stmt->bind_param('s', $selectedBranch);
        $stmt->execute();
        $result = $stmt->get_result();
        $deliveredToday = $result->fetch_assoc()['count'];
        $stmt->close();
    }
    
    // Today's revenue
    $sql = "SELECT COALESCE(SUM(total_amount), 0) as total FROM transactions $whereClause AND DATE(created_at) = CURDATE()";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        if ($selectedBranch !== 'all') $stmt->bind_param('s', $selectedBranch);
        $stmt->execute();
        $result = $stmt->get_result();
        $totalRevenueToday = $result->fetch_assoc()['total'];
        $stmt->close();
    }
    
    // Monthly revenue
    $sql = "SELECT COALESCE(SUM(total_amount), 0) as total FROM transactions $whereClause AND MONTH(created_at) = MONTH(CURDATE()) AND YEAR(created_at) = YEAR(CURDATE())";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        if ($selectedBranch !== 'all') $stmt->bind_param('s', $selectedBranch);
        $stmt->execute();
        $result = $stmt->get_result();
        $monthlyRevenue = $result->fetch_assoc()['total'];
        $stmt->close();
    }
}

// Dynamic inventory data
if (tableExists($conn, 'products')) {
    $result = $conn->query("SELECT COUNT(*) as total, SUM(CASE WHEN stock_quantity > 0 THEN stock_quantity ELSE 0 END) as filled FROM products");
    if ($result) {
        $row = $result->fetch_assoc();
        $totalInventory = $row['total'];
        $filledCylinders = $row['filled'];
        $emptyCylinders = $totalInventory - $filledCylinders;
    }
}

// Dynamic active customers
if (tableExists($conn, 'customers')) {
    $result = $conn->query("SELECT COUNT(*) as count FROM customers WHERE is_active = 1");
    if ($result) {
        $activeCustomers = $result->fetch_assoc()['count'];
    }
}

// Low stock alerts
if (tableExists($conn, 'inventory_items') && tableExists($conn, 'products')) {
    if ($selectedBranch > 0) {
        $stmt = $conn->prepare("SELECT COUNT(*) as c FROM inventory_items WHERE quantity = 0 AND branch_id = ?");
        $stmt->bind_param('i', $selectedBranch);
        $stmt->execute();
        $r = $stmt->get_result();
        if ($r && $row = $r->fetch_assoc()) $lowStockAlerts = $row['c'];
        $stmt->close();
    } else {
        $r = $conn->query("SELECT COUNT(*) as c FROM inventory_items WHERE quantity = 0");
        if ($r && $row = $r->fetch_assoc()) $lowStockAlerts = $row['c'];
    }
}

// Active customers (active users)
if (tableExists($conn, 'users')) {
    $r = $conn->query("SELECT COUNT(*) as c FROM users WHERE is_active = 1");
    if ($r && $row = $r->fetch_assoc()) $activeCustomers = $row['c'];
}

// Ensure inventory columns are correct before querying
ensureInventoryQuantityColumns($conn);

// Fetch Inventory Data with both filled and empty counts
$inventoryData = [];
if (tableExists($conn, 'branches') && tableExists($conn, 'inventory_items') && tableExists($conn, 'products')) {
    if ($selectedBranch > 0) {
        $query = "SELECT b.id, b.branch_name,
                         SUM(CASE
                             WHEN COALESCE(i.filled_quantity, 0) = 0 AND COALESCE(i.empty_quantity, 0) = 0
                                 THEN COALESCE(p.filled_stock_quantity, 0)
                             ELSE COALESCE(i.filled_quantity, 0)
                         END) as filled,
                         SUM(CASE
                             WHEN COALESCE(i.filled_quantity, 0) = 0 AND COALESCE(i.empty_quantity, 0) = 0
                                 THEN COALESCE(p.empty_stock_quantity, 0)
                             ELSE COALESCE(i.empty_quantity, 0)
                         END) as empty_count,
                         SUM(CASE
                             WHEN COALESCE(i.filled_quantity, 0) = 0 AND COALESCE(i.empty_quantity, 0) = 0
                                 THEN COALESCE(p.filled_stock_quantity, 0) + COALESCE(p.empty_stock_quantity, 0)
                             ELSE COALESCE(i.filled_quantity, 0) + COALESCE(i.empty_quantity, 0)
                         END) as total
                  FROM branches b
                  LEFT JOIN inventory_items i ON b.id = i.branch_id
                  LEFT JOIN products p ON p.id = i.product_id
                  WHERE b.status = 'active' AND b.id = ?
                  GROUP BY b.id, b.branch_name
                  ORDER BY b.branch_name";
        $stmt = $conn->prepare($query);
        $stmt->bind_param('i', $selectedBranch);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $status = 'Normal';
                $statusClass = 'bg-green-100 text-green-700';
                if ($row['total'] < 50) { $status = 'Critical'; $statusClass = 'bg-red-100 text-red-700'; }
                elseif ($row['total'] < 100) { $status = 'Low Stock'; $statusClass = 'bg-yellow-100 text-yellow-700'; }
                $row['status'] = $status;
                $row['statusClass'] = $statusClass;
                $inventoryData[] = $row;
            }
        }
        $stmt->close();
    } else {
        $query = "SELECT b.id, b.branch_name,
                         SUM(CASE
                             WHEN COALESCE(i.filled_quantity, 0) = 0 AND COALESCE(i.empty_quantity, 0) = 0
                                 THEN COALESCE(p.filled_stock_quantity, 0)
                             ELSE COALESCE(i.filled_quantity, 0)
                         END) as filled,
                         SUM(CASE
                             WHEN COALESCE(i.filled_quantity, 0) = 0 AND COALESCE(i.empty_quantity, 0) = 0
                                 THEN COALESCE(p.empty_stock_quantity, 0)
                             ELSE COALESCE(i.empty_quantity, 0)
                         END) as empty_count,
                         SUM(CASE
                             WHEN COALESCE(i.filled_quantity, 0) = 0 AND COALESCE(i.empty_quantity, 0) = 0
                                 THEN COALESCE(p.filled_stock_quantity, 0) + COALESCE(p.empty_stock_quantity, 0)
                             ELSE COALESCE(i.filled_quantity, 0) + COALESCE(i.empty_quantity, 0)
                         END) as total
                  FROM branches b
                  LEFT JOIN inventory_items i ON b.id = i.branch_id
                  LEFT JOIN products p ON p.id = i.product_id
                  WHERE b.status = 'active'
                  GROUP BY b.id, b.branch_name
                  ORDER BY b.branch_name";
        $result = $conn->query($query);
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $status = 'Normal';
                $statusClass = 'bg-green-100 text-green-700';
                if ($row['total'] < 50) { $status = 'Critical'; $statusClass = 'bg-red-100 text-red-700'; }
                elseif ($row['total'] < 100) { $status = 'Low Stock'; $statusClass = 'bg-yellow-100 text-yellow-700'; }
                $row['status'] = $status;
                $row['statusClass'] = $statusClass;
                $inventoryData[] = $row;
            }
        }
    }
}

// Fetch Recent Orders with customer details
$recentOrders = [];
if (tableExists($conn, 'transactions')) {
    // Note: Removed automatic branch restriction to allow office staff to see all orders
    // This matches the behavior in backofficeorders.php
    $query = "SELECT t.*, b.branch_name, 
                     COALESCE(c.name, 'Walk-in Customer') as customer_name,
                     COALESCE(c.phone, 'N/A') as customer_phone,
                     t.order_notes as delivery_address
              FROM transactions t 
              LEFT JOIN branches b ON t.branch_id = b.id 
              LEFT JOIN customers c ON t.customer_id = c.id 
              ORDER BY t.created_at DESC LIMIT 5";
    $result = $conn->query($query);
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $hoursAgo = (time() - strtotime($row['created_at'])) / 3600;
            if ($hoursAgo < 1) { $row['order_status'] = 'Pending'; $row['statusClass'] = 'bg-yellow-100 text-yellow-700'; }
            elseif ($hoursAgo < 24) { $row['order_status'] = 'Processing'; $row['statusClass'] = 'bg-blue-100 text-blue-700'; }
            else { $row['order_status'] = 'Completed'; $row['statusClass'] = 'bg-green-100 text-green-700'; }
            
            $itemsResult = $conn->query("SELECT SUM(quantity) as item_count FROM transaction_items WHERE transaction_id = " . (int)$row['id']);
            $itemCount = $itemsResult ? $itemsResult->fetch_assoc()['item_count'] : 0;
            $row['item_count'] = $itemCount ?: 1;
            $recentOrders[] = $row;
        }
    }
}

// Fetch Recent Users/Customers
$recentCustomers = [];
if (tableExists($conn, 'users')) {
    $query = "SELECT id, first_name, last_name, phone, email, created_at, role, is_active 
              FROM users 
              WHERE is_active = 1 
              ORDER BY created_at DESC LIMIT 4";
    $result = $conn->query($query);
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $row['initials'] = strtoupper(substr($row['first_name'], 0, 1) . substr($row['last_name'], 0, 1));
            $row['status'] = $row['is_active'] ? 'Active' : 'Inactive';
            $row['phone'] = $row['phone'] ?? 'N/A';
            $recentCustomers[] = $row;
        }
    }
}

// Fetch Sales Data for Reports (using branch_code approach like other queries)
$salesData = [
    'today_total' => $totalRevenueToday,
    'week_total' => 0,
    'month_total' => $monthlyRevenue,
    'today_count' => $deliveredToday,
    'week_count' => 0,
    'month_count' => 0
];

if (tableExists($conn, 'transactions')) {
    $whereClause = $selectedBranch !== 'all' ? "WHERE branch_id = (SELECT id FROM branches WHERE branch_code = ?)" : "WHERE 1=1";
    
    // Weekly sales
    $sql = "SELECT COALESCE(SUM(total_amount), 0) as total, COUNT(*) as count FROM transactions $whereClause AND YEARWEEK(created_at) = YEARWEEK(NOW())";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        if ($selectedBranch !== 'all') $stmt->bind_param('s', $selectedBranch);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result && $row = $result->fetch_assoc()) {
            $salesData['week_total'] = $row['total'];
            $salesData['week_count'] = $row['count'];
        }
        $stmt->close();
    }
    
    // Monthly sales count
    $sql = "SELECT COUNT(*) as count FROM transactions $whereClause AND MONTH(created_at) = MONTH(CURDATE()) AND YEAR(created_at) = YEAR(CURDATE())";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        if ($selectedBranch !== 'all') $stmt->bind_param('s', $selectedBranch);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result && $row = $result->fetch_assoc()) {
            $salesData['month_count'] = $row['count'];
        }
        $stmt->close();
    }
}

// Fetch comprehensive inventory data (like inventorymonitoring.php)
$inventoryStats = [
    'total_products' => 0,
    'low_stock_products' => 0,
    'out_of_stock_products' => 0,
    'total_quantity' => 0,
    'filled_quantity' => 0,
    'empty_quantity' => 0,
    'active_branches' => 0,
    'categories' => []
];

if (tableExists($conn, 'branches') && tableExists($conn, 'inventory_items') && tableExists($conn, 'products')) {
    ensureInventoryQuantityColumns($conn);
    
    $inventoryQuery = "
        SELECT
            b.id AS branch_id,
            b.branch_name,
            p.id AS product_id,
            p.name AS product_name,
            p.category AS product_category,
            CASE
                WHEN COALESCE(ii.empty_quantity, 0) = 0 AND COALESCE(ii.filled_quantity, 0) = 0
                    THEN COALESCE(p.empty_stock_quantity, 0)
                ELSE COALESCE(ii.empty_quantity, 0)
            END AS empty_quantity,
            CASE
                WHEN COALESCE(ii.empty_quantity, 0) = 0 AND COALESCE(ii.filled_quantity, 0) = 0
                    THEN COALESCE(p.filled_stock_quantity, 0)
                ELSE COALESCE(ii.filled_quantity, 0)
            END AS filled_quantity,
            COALESCE(ii.quantity, 0) AS quantity
        FROM branches b
        LEFT JOIN inventory_items ii ON ii.branch_id = b.id
        LEFT JOIN products p ON p.id = ii.product_id
        WHERE b.status = 'active'
    ";
    
    // Apply branch filtering if needed
    if ($selectedBranch !== 'all') {
        $inventoryQuery .= " AND b.id = (SELECT id FROM branches WHERE branch_code = ?)";
    }
    
    $stmt = $conn->prepare($inventoryQuery);
    if ($stmt) {
        if ($selectedBranch !== 'all') $stmt->bind_param('s', $selectedBranch);
        $stmt->execute();
        $result = $stmt->get_result();
        
        $branchIds = [];
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $branchId = (int) ($row['branch_id'] ?? 0);
                $productId = (int) ($row['product_id'] ?? 0);
                
                if ($branchId > 0 && $productId > 0) {
                    $quantity = (int) ($row['quantity'] ?? 0);
                    $filledQty = (int) ($row['filled_quantity'] ?? 0);
                    $emptyQty = (int) ($row['empty_quantity'] ?? 0);
                    $category = trim((string) ($row['product_category'] ?? ''));
                    
                    // Track branches
                    if (!in_array($branchId, $branchIds)) {
                        $branchIds[] = $branchId;
                    }
                    
                    // Count products
                    $inventoryStats['total_products']++;
                    $inventoryStats['total_quantity'] += $quantity;
                    $inventoryStats['filled_quantity'] += $filledQty;
                    $inventoryStats['empty_quantity'] += $emptyQty;
                    
                    // Count stock issues
                    if ($quantity === 0) {
                        $inventoryStats['out_of_stock_products']++;
                    } elseif ($quantity < 10) {
                        $inventoryStats['low_stock_products']++;
                    }
                    
                    // Category breakdown
                    if ($category !== '') {
                        if (!isset($inventoryStats['categories'][$category])) {
                            $inventoryStats['categories'][$category] = 0;
                        }
                        $inventoryStats['categories'][$category] += $quantity;
                    }
                }
            }
        }
        $stmt->close();
        
        $inventoryStats['active_branches'] = count($branchIds);
    }
}

// Fetch inventory movement summary
$inventoryMovement = [
    'stock_in' => 0,
    'stock_out' => 0,
    'transfers' => 0
];

if (tableExists($conn, 'stock_movements')) {
    if ($selectedBranch > 0) {
        $stmt = $conn->prepare("SELECT action_type, COUNT(*) as count, COALESCE(SUM(quantity), 0) as total_qty FROM stock_movements WHERE (source_branch_id = ? OR destination_branch_id = ?) AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) GROUP BY action_type");
        $stmt->bind_param('ii', $selectedBranch, $selectedBranch);
        $stmt->execute();
        $r = $stmt->get_result();
    } else {
        $r = $conn->query("SELECT action_type, COUNT(*) as count, COALESCE(SUM(quantity), 0) as total_qty FROM stock_movements WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) GROUP BY action_type");
    }
    
    if ($r) {
        while ($row = $r->fetch_assoc()) {
            switch ($row['action_type']) {
                case 'Stock In':
                    $inventoryMovement['stock_in'] = $row['total_qty'];
                    break;
                case 'Stock Out':
                    $inventoryMovement['stock_out'] = $row['total_qty'];
                    break;
                case 'Transfer':
                    $inventoryMovement['transfers'] = $row['count'];
                    break;
            }
        }
    }
    if (isset($stmt)) $stmt->close();
}

// Get current user info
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
    <title>Tin&mig - Office Staff Dashboard</title>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>🔥</text></svg>">
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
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
        .fade-in-delay-4 { animation-delay: 0.4s; }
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
                    <h1 class="text-xl font-bold text-gray-800">Dashboard</h1>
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
                                <?php echo $userInitials; ?>
                            </div>
                            <span class="text-sm font-medium text-gray-700 hidden lg:block"><?php echo htmlspecialchars($currentUser); ?></span>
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

            <!-- Dashboard Content -->
            <main class="flex-1 overflow-y-auto p-6 bg-gray-50">
                <!-- Page Title -->
                <div class="mb-6">
                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                        <div>
                            <h2 class="text-2xl font-bold text-gray-800">Dashboard</h2>
                            <p class="text-gray-500 text-sm">Welcome back! Here's what's happening today.</p>
                        </div>
                        <div class="relative w-48 flex-shrink-0">
                            <select name="branch" onchange="window.location.href='?branch=' + this.value" class="w-full pl-3 pr-8 py-2 bg-white border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 focus:border-primary transition-all appearance-none cursor-pointer">
                                <?php foreach ($branches as $code => $name): ?>
                                    <option value="<?php echo $code; ?>" <?php echo $selectedBranch === $code ? 'selected' : ''; ?>><?php echo htmlspecialchars($name); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <svg class="w-4 h-4 absolute right-3 top-1/2 transform -translate-y-1/2 text-gray-400 pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                            </svg>
                        </div>
                    </div>
                </div>

                <!-- KPI Cards -->
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-5 gap-4 mb-6">
                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-1">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Today's Orders</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $deliveredToday; ?></p>
                                <p class="text-xs text-gray-500 mt-1">Transactions today</p>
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
                                <p class="text-xs text-gray-500 font-medium">Today's Revenue</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1">₱<?php echo number_format($totalRevenueToday, 2); ?></p>
                                <p class="text-xs text-green-500 mt-1">Total sales</p>
                            </div>
                            <div class="w-12 h-12 bg-emerald-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-3">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Monthly Revenue</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1">₱<?php echo number_format($monthlyRevenue, 2); ?></p>
                                <p class="text-xs text-blue-500 mt-1"><?php echo date('F Y'); ?></p>
                            </div>
                            <div class="w-12 h-12 bg-indigo-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-4">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Low Stock Alerts</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $lowStockAlerts; ?></p>
                                <p class="text-xs <?php echo $lowStockAlerts > 0 ? 'text-red-500' : 'text-green-500'; ?> mt-1"><?php echo $lowStockAlerts > 0 ? 'Needs attention' : 'All good'; ?></p>
                            </div>
                            <div class="w-12 h-12 bg-red-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 15.5c-.77.833.192 2.5 1.732 2.5z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-5">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Active Customers</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $activeCustomers; ?></p>
                                <p class="text-xs text-gray-500 mt-1">Total active</p>
                            </div>
                            <div class="w-12 h-12 bg-purple-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-purple-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.0 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Inventory Monitoring -->
                <div class="bg-white rounded-2xl shadow-sm mb-6 fade-in">
                    <div class="p-6 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="text-lg font-semibold text-gray-800">Inventory Overview</h3>
                        <button onclick="window.location.href='inventorymonitoring.php'" class="text-sm text-primary hover:text-primaryHover font-medium">View All</button>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Metric</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Count</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Details</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr class="hover:bg-gray-50 transition-colors">
                                    <td class="px-4 py-3 whitespace-nowrap text-sm font-medium text-gray-800">Total Products</td>
                                    <td class="px-4 py-3 whitespace-nowrap text-sm font-semibold text-gray-800"><?php echo number_format($inventoryStats['total_products']); ?></td>
                                    <td class="px-4 py-3 whitespace-nowrap">
                                        <span class="px-2 py-1 text-xs font-medium <?php echo $inventoryStats['total_products'] > 0 ? 'bg-blue-100 text-blue-700' : 'bg-gray-100 text-gray-700'; ?> rounded-full">
                                            <?php echo $inventoryStats['total_products'] > 0 ? 'Active' : 'None'; ?>
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600">
                                        <?php 
                                        if ($inventoryStats['total_products'] == 0) {
                                            echo 'No products tracked';
                                        } elseif ($inventoryStats['total_products'] < 10) {
                                            echo 'Limited product range (' . $inventoryStats['total_products'] . ' items)';
                                        } else {
                                            echo 'Comprehensive inventory (' . $inventoryStats['total_products'] . ' items)';
                                        }
                                        ?>
                                    </td>
                                </tr>
                                <tr class="hover:bg-gray-50 transition-colors">
                                    <td class="px-4 py-3 whitespace-nowrap text-sm font-medium text-gray-800">Total Quantity</td>
                                    <td class="px-4 py-3 whitespace-nowrap text-sm font-semibold text-gray-800"><?php echo number_format($inventoryStats['total_quantity']); ?></td>
                                    <td class="px-4 py-3 whitespace-nowrap">
                                        <?php
                                        $totalStatus = 'Available';
                                        $totalClass = 'bg-green-100 text-green-700';
                                        if ($inventoryStats['total_quantity'] == 0) {
                                            $totalStatus = 'Empty';
                                            $totalClass = 'bg-red-100 text-red-700';
                                        } elseif ($inventoryStats['total_quantity'] < 50) {
                                            $totalStatus = 'Low';
                                            $totalClass = 'bg-yellow-100 text-yellow-700';
                                        } elseif ($inventoryStats['total_quantity'] > 1000) {
                                            $totalStatus = 'High';
                                            $totalClass = 'bg-emerald-100 text-emerald-700';
                                        }
                                        ?>
                                        <span class="px-2 py-1 text-xs font-medium <?php echo $totalClass; ?> rounded-full"><?php echo $totalStatus; ?></span>
                                    </td>
                                    <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600">
                                        <?php
                                        if ($inventoryStats['total_quantity'] == 0) {
                                            echo 'No inventory available';
                                        } elseif ($inventoryStats['total_quantity'] < 100) {
                                            echo 'Low stock levels (' . $inventoryStats['total_quantity'] . ' units)';
                                        } else {
                                            echo 'Adequate stock (' . $inventoryStats['total_quantity'] . ' units total)';
                                        }
                                        ?>
                                    </td>
                                </tr>
                                <tr class="hover:bg-gray-50 transition-colors">
                                    <td class="px-4 py-3 whitespace-nowrap text-sm font-medium text-gray-800">Filled Cylinders</td>
                                    <td class="px-4 py-3 whitespace-nowrap text-sm font-semibold text-gray-800"><?php echo number_format($inventoryStats['filled_quantity']); ?></td>
                                    <td class="px-4 py-3 whitespace-nowrap">
                                        <?php
                                        $filledStatus = 'Ready';
                                        $filledClass = 'bg-emerald-100 text-emerald-700';
                                        if ($inventoryStats['filled_quantity'] == 0) {
                                            $filledStatus = 'None';
                                            $filledClass = 'bg-red-100 text-red-700';
                                        } elseif ($inventoryStats['filled_quantity'] < 20) {
                                            $filledStatus = 'Limited';
                                            $filledClass = 'bg-yellow-100 text-yellow-700';
                                        }
                                        ?>
                                        <span class="px-2 py-1 text-xs font-medium <?php echo $filledClass; ?> rounded-full"><?php echo $filledStatus; ?></span>
                                    </td>
                                    <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600">
                                        <?php
                                        if ($inventoryStats['filled_quantity'] == 0) {
                                            echo 'No filled cylinders available';
                                        } elseif ($inventoryStats['filled_quantity'] < $inventoryStats['total_quantity'] * 0.3) {
                                            echo 'Low filled inventory (' . round(($inventoryStats['filled_quantity'] / $inventoryStats['total_quantity']) * 100) . '% of total)';
                                        } else {
                                            echo 'Ready for sale (' . $inventoryStats['filled_quantity'] . ' cylinders)';
                                        }
                                        ?>
                                    </td>
                                </tr>
                                <tr class="hover:bg-gray-50 transition-colors">
                                    <td class="px-4 py-3 whitespace-nowrap text-sm font-medium text-gray-800">Empty Cylinders</td>
                                    <td class="px-4 py-3 whitespace-nowrap text-sm font-semibold text-gray-800"><?php echo number_format($inventoryStats['empty_quantity']); ?></td>
                                    <td class="px-4 py-3 whitespace-nowrap">
                                        <?php
                                        $emptyStatus = 'For Refill';
                                        $emptyClass = 'bg-orange-100 text-orange-700';
                                        if ($inventoryStats['empty_quantity'] == 0) {
                                            $emptyStatus = 'None';
                                            $emptyClass = 'bg-green-100 text-green-700';
                                        } elseif ($inventoryStats['empty_quantity'] > 100) {
                                            $emptyStatus = 'High';
                                            $emptyClass = 'bg-red-100 text-red-700';
                                        }
                                        ?>
                                        <span class="px-2 py-1 text-xs font-medium <?php echo $emptyClass; ?> rounded-full"><?php echo $emptyStatus; ?></span>
                                    </td>
                                    <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600">
                                        <?php
                                        if ($inventoryStats['empty_quantity'] == 0) {
                                            echo 'No cylinders need refilling';
                                        } elseif ($inventoryStats['empty_quantity'] > $inventoryStats['filled_quantity']) {
                                            echo 'Refill backlog (' . $inventoryStats['empty_quantity'] . ' cylinders waiting)';
                                        } else {
                                            echo 'Refill queue (' . $inventoryStats['empty_quantity'] . ' cylinders)';
                                        }
                                        ?>
                                    </td>
                                </tr>
                                <tr class="hover:bg-gray-50 transition-colors">
                                    <td class="px-4 py-3 whitespace-nowrap text-sm font-medium text-gray-800">Low Stock Items</td>
                                    <td class="px-4 py-3 whitespace-nowrap text-sm font-semibold text-gray-800"><?php echo number_format($inventoryStats['low_stock_products']); ?></td>
                                    <td class="px-4 py-3 whitespace-nowrap">
                                        <span class="px-2 py-1 text-xs font-medium <?php echo $inventoryStats['low_stock_products'] > 0 ? 'bg-yellow-100 text-yellow-700' : 'bg-green-100 text-green-700'; ?> rounded-full">
                                            <?php echo $inventoryStats['low_stock_products'] > 0 ? 'Attention' : 'Good'; ?>
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600">Items with less than 10 units</td>
                                </tr>
                                <tr class="hover:bg-gray-50 transition-colors">
                                    <td class="px-4 py-3 whitespace-nowrap text-sm font-medium text-gray-800">Out of Stock</td>
                                    <td class="px-4 py-3 whitespace-nowrap text-sm font-semibold text-gray-800"><?php echo number_format($inventoryStats['out_of_stock_products']); ?></td>
                                    <td class="px-4 py-3 whitespace-nowrap">
                                        <span class="px-2 py-1 text-xs font-medium <?php echo $inventoryStats['out_of_stock_products'] > 0 ? 'bg-red-100 text-red-700' : 'bg-green-100 text-green-700'; ?> rounded-full">
                                            <?php echo $inventoryStats['out_of_stock_products'] > 0 ? 'Critical' : 'None'; ?>
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600">Items with zero quantity</td>
                                </tr>
                                <tr class="hover:bg-gray-50 transition-colors">
                                    <td class="px-4 py-3 whitespace-nowrap text-sm font-medium text-gray-800">Active Branches</td>
                                    <td class="px-4 py-3 whitespace-nowrap text-sm font-semibold text-gray-800"><?php echo number_format($inventoryStats['active_branches']); ?></td>
                                    <td class="px-4 py-3 whitespace-nowrap">
                                        <?php
                                        $branchStatus = 'Coverage';
                                        $branchClass = 'bg-purple-100 text-purple-700';
                                        if ($inventoryStats['active_branches'] == 0) {
                                            $branchStatus = 'None';
                                            $branchClass = 'bg-red-100 text-red-700';
                                        } elseif ($inventoryStats['active_branches'] == 1) {
                                            $branchStatus = 'Single';
                                            $branchClass = 'bg-blue-100 text-blue-700';
                                        } elseif ($inventoryStats['active_branches'] >= 5) {
                                            $branchStatus = 'Wide';
                                            $branchClass = 'bg-emerald-100 text-emerald-700';
                                        }
                                        ?>
                                        <span class="px-2 py-1 text-xs font-medium <?php echo $branchClass; ?> rounded-full"><?php echo $branchStatus; ?></span>
                                    </td>
                                    <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600">
                                        <?php
                                        if ($inventoryStats['active_branches'] == 0) {
                                            echo 'No branches have inventory data';
                                        } elseif ($inventoryStats['active_branches'] == 1) {
                                            echo 'Single branch operation (' . $inventoryStats['active_branches'] . ' branch active)';
                                        } elseif ($inventoryStats['active_branches'] < 3) {
                                            echo 'Limited coverage (' . $inventoryStats['active_branches'] . ' branches active)';
                                        } else {
                                            echo 'Multi-branch coverage (' . $inventoryStats['active_branches'] . ' branches active)';
                                        }
                                        ?>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Back-Office Orders -->
                <div class="bg-white rounded-2xl shadow-sm mb-6 fade-in fade-in-delay-1">
                    <div class="p-6 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="text-lg font-semibold text-gray-800">Recent Orders</h3>
                        <button onclick="window.location.href='backofficeorders.php'" class="text-sm text-primary hover:text-primaryHover font-medium">View All</button>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Date & Time</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Customer</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Contact</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Order Details</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Amount</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Branch</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php if (empty($recentOrders)): ?>
                                    <tr>
                                        <td colspan="7" class="px-6 py-8 text-center text-gray-500">
                                            No orders found
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($recentOrders as $order): ?>
                                        <tr class="hover:bg-gray-50 transition-colors">
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600"><?php echo date('M d, H:i', strtotime($order['created_at'])); ?></td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm font-medium text-gray-800"><?php echo htmlspecialchars($order['customer_name']); ?></td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600"><?php echo htmlspecialchars($order['customer_phone']); ?></td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600"><?php echo $order['item_count']; ?> item(s)</td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm font-semibold text-gray-800">₱<?php echo number_format($order['total_amount'], 2); ?></td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600"><?php echo htmlspecialchars($order['branch_name'] ?? 'N/A'); ?></td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm">
                                                <a href="backofficeorders.php" class="text-primary hover:text-primaryHover font-medium">View</a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Reports Preview & Customer View -->
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <!-- Reports Section -->
                    <div class="bg-white rounded-2xl shadow-sm p-6 fade-in fade-in-delay-2">
                        <div class="flex items-center justify-between mb-4">
                            <h3 class="text-lg font-semibold text-gray-800">Reports & Analytics</h3>
                            <button onclick="window.location.href='staffreports.php'" class="text-sm text-primary hover:text-primaryHover font-medium">View All</button>
                        </div>
                        <div class="space-y-3">
                            <div class="flex items-center justify-between p-3 bg-gray-50 rounded-xl hover:bg-gray-100 transition-colors cursor-pointer" onclick="window.location.href='staffreports.php?report=sales'">
                                <div class="flex items-center flex-1 min-w-0">
                                    <div class="w-8 h-8 bg-blue-100 rounded-lg flex items-center justify-center mr-3 flex-shrink-0">
                                        <svg class="w-4 h-4 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                        </svg>
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <p class="text-sm font-medium text-gray-800">Sales Summary</p>
                                        <p class="text-xs text-gray-500 truncate">Daily revenue overview</p>
                                    </div>
                                </div>
                                <div class="text-right ml-3">
                                    <p class="text-sm font-semibold text-gray-800">₱<?php echo number_format($salesData['today_total'], 2); ?></p>
                                    <p class="text-xs text-gray-500">Today</p>
                                </div>
                            </div>
                            <div class="flex items-center justify-between p-3 bg-gray-50 rounded-xl hover:bg-gray-100 transition-colors cursor-pointer" onclick="window.location.href='staffreports.php?report=inventory'">
                                <div class="flex items-center flex-1 min-w-0">
                                    <div class="w-8 h-8 bg-green-100 rounded-lg flex items-center justify-center mr-3 flex-shrink-0">
                                        <svg class="w-4 h-4 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"></path>
                                        </svg>
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <p class="text-sm font-medium text-gray-800">Inventory Status</p>
                                        <p class="text-xs text-gray-500 truncate"><?php echo $inventoryStats['total_products']; ?> products tracked</p>
                                    </div>
                                </div>
                                <div class="text-right ml-3">
                                    <p class="text-sm text-gray-700"><?php echo $inventoryStats['filled_quantity']; ?> / <?php echo $inventoryStats['empty_quantity']; ?></p>
                                    <p class="text-xs text-gray-500">Filled / Empty</p>
                                </div>
                            </div>
                            <div class="flex items-center justify-between p-3 bg-gray-50 rounded-xl hover:bg-gray-100 transition-colors cursor-pointer" onclick="window.location.href='staffreports.php?report=orders'">
                                <div class="flex items-center flex-1 min-w-0">
                                    <div class="w-8 h-8 bg-purple-100 rounded-lg flex items-center justify-center mr-3 flex-shrink-0">
                                        <svg class="w-4 h-4 text-purple-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                                        </svg>
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <p class="text-sm font-medium text-gray-800">Stock Alerts</p>
                                        <p class="text-xs text-gray-500 truncate">Low stock & out of stock items</p>
                                    </div>
                                </div>
                                <div class="text-right ml-3">
                                    <p class="text-sm text-gray-700"><?php echo $inventoryStats['low_stock_products']; ?> / <?php echo $inventoryStats['out_of_stock_products']; ?></p>
                                    <p class="text-xs text-gray-500">Low / Out of stock</p>
                                </div>
                            </div>
                            <div class="flex items-center justify-between p-3 bg-gray-50 rounded-xl hover:bg-gray-100 transition-colors cursor-pointer" onclick="window.location.href='staffreports.php?report=branches'">
                                <div class="flex items-center flex-1 min-w-0">
                                    <div class="w-8 h-8 bg-orange-100 rounded-lg flex items-center justify-center mr-3 flex-shrink-0">
                                        <svg class="w-4 h-4 text-orange-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"></path>
                                        </svg>
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <p class="text-sm font-medium text-gray-800">Branch Coverage</p>
                                        <p class="text-xs text-gray-500 truncate">Active branches with inventory</p>
                                    </div>
                                </div>
                                <div class="text-right ml-3">
                                    <p class="text-sm text-gray-700"><?php echo $inventoryStats['active_branches']; ?></p>
                                    <p class="text-xs text-gray-500">Branches active</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Customer View (Limited CRM) -->
                    <div class="bg-white rounded-2xl shadow-sm p-6 fade-in fade-in-delay-3">
                        <div class="flex items-center justify-between mb-4">
                            <h3 class="text-lg font-semibold text-gray-800">Recent Staff Members</h3>
                            <button onclick="window.location.href='staffcustomers.php'" class="text-sm text-primary hover:text-primaryHover font-medium">View All</button>
                        </div>
                        <div class="relative mb-4">
                            <input type="text" id="customerSearch" placeholder="Search staff..." class="w-full pl-9 pr-4 py-2 bg-gray-100 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 focus:bg-white transition-all">
                            <svg class="w-4 h-4 absolute left-3 top-2.5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                            </svg>
                        </div>
                        <div id="customerList" class="space-y-2">
                            <?php if (empty($recentCustomers)): ?>
                                <p class="text-sm text-gray-500 text-center py-4">No staff members found</p>
                            <?php else: ?>
                                <?php foreach ($recentCustomers as $customer): ?>
                                    <div class="customer-item flex items-center justify-between p-3 bg-gray-50 rounded-xl hover:bg-gray-100 transition-colors cursor-pointer" data-name="<?php echo strtolower(htmlspecialchars($customer['first_name'] . ' ' . $customer['last_name'])); ?>" data-phone="<?php echo htmlspecialchars($customer['phone']); ?>" onclick="window.location.href='staffcustomers.php'">
                                        <div class="flex items-center flex-1 min-w-0">
                                            <div class="w-8 h-8 bg-primary rounded-full flex items-center justify-center text-white font-semibold text-xs mr-3 flex-shrink-0">
                                                <?php echo $customer['initials']; ?>
                                            </div>
                                            <div class="flex-1 min-w-0">
                                                <p class="text-sm font-medium text-gray-800 truncate"><?php echo htmlspecialchars($customer['first_name'] . ' ' . $customer['last_name']); ?></p>
                                                <p class="text-xs text-gray-500 truncate"><?php echo htmlspecialchars($customer['phone']); ?></p>
                                            </div>
                                        </div>
                                        <span class="px-2 py-1 text-xs font-medium <?php echo $customer['status'] == 'Active' ? 'bg-green-100 text-green-700' : 'bg-red-100 text-red-700'; ?> rounded-full flex-shrink-0 ml-2"><?php echo $customer['status']; ?></span>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <script>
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
        
        if (sidebarToggle) {
            sidebarToggle.addEventListener('click', () => {
                sidebar.classList.toggle('-translate-x-full');
                sidebarOverlay.classList.toggle('hidden');
            });
        }

        // Close sidebar when clicking on overlay
        if (sidebarOverlay) {
            sidebarOverlay.addEventListener('click', () => {
                sidebar.classList.add('-translate-x-full');
                sidebarOverlay.classList.add('hidden');
            });
        }

        // Close sidebar when clicking outside on mobile
        document.addEventListener('click', (e) => {
            if (window.innerWidth < 1024 && sidebar && sidebarToggle) {
                if (!sidebar.contains(e.target) && !sidebarToggle.contains(e.target)) {
                    sidebar.classList.add('-translate-x-full');
                    if (sidebarOverlay) sidebarOverlay.classList.add('hidden');
                }
            }
        });

        // Customer search functionality
        const searchInput = document.getElementById('customerSearch');
        if (searchInput) {
            searchInput.addEventListener('keyup', function() {
                const searchValue = this.value.toLowerCase();
                const customerItems = document.querySelectorAll('.customer-item');
                
                customerItems.forEach(item => {
                    const name = item.getAttribute('data-name') || '';
                    const phone = item.getAttribute('data-phone') || '';
                    if (name.includes(searchValue) || phone.includes(searchValue)) {
                        item.style.display = 'flex';
                    } else {
                        item.style.display = 'none';
                    }
                });
            });
        }
    </script>
</body>
</html>