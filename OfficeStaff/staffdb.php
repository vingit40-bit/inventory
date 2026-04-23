<?php
session_start();

// Check if user is logged in and is office staff
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['user_role'] !== 'officestaff') {
    header('Location: ../index.php');
    exit();
}

// Include database connection
require_once '../config/connect.php';

// Helper function to check if table exists
function tableExists($conn, $table) {
    $result = $conn->query("SHOW TABLES LIKE '$table'");
    return $result && $result->num_rows > 0;
}

// Fetch KPI Data
$pendingOrders = 0;
$deliveredToday = 0;
$lowStockAlerts = 0;
$activeCustomers = 0;

if (tableExists($conn, 'transactions')) {
    $r = $conn->query("SELECT COUNT(*) as c FROM transactions WHERE created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)");
    if ($r) $pendingOrders = $r->fetch_assoc()['c'];
    $r = $conn->query("SELECT COUNT(*) as c FROM transactions WHERE DATE(created_at) = CURDATE()");
    if ($r) $deliveredToday = $r->fetch_assoc()['c'];
}

if (tableExists($conn, 'inventory_items')) {
    $r = $conn->query("SELECT COUNT(*) as c FROM inventory_items i JOIN products p ON i.product_id = p.id WHERE i.quantity <= p.min_stock");
    if ($r) $lowStockAlerts = $r->fetch_assoc()['c'];
}

if (tableExists($conn, 'users')) {
    $r = $conn->query("SELECT COUNT(*) as c FROM users WHERE is_active = 1");
    if ($r) $activeCustomers = $r->fetch_assoc()['c'];
}

// Fetch Inventory Data
$inventoryData = [];
if (tableExists($conn, 'branches') && tableExists($conn, 'inventory_items')) {
    $query = "SELECT b.id, b.branch_name, COALESCE(SUM(i.quantity), 0) as total FROM branches b LEFT JOIN inventory_items i ON b.id = i.branch_id WHERE b.status = 'active' GROUP BY b.id, b.branch_name ORDER BY b.branch_name";
    $result = $conn->query($query);
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $status = 'Normal';
            $statusClass = 'bg-green-100 text-green-700';
            if ($row['total'] < 50) { $status = 'Critical'; $statusClass = 'bg-red-100 text-red-700'; }
            elseif ($row['total'] < 100) { $status = 'Low Stock'; $statusClass = 'bg-yellow-100 text-yellow-700'; }
            $row['status'] = $status;
            $row['statusClass'] = $statusClass;
            $row['filled'] = $row['total'];
            $row['empty_count'] = 0;
            $inventoryData[] = $row;
        }
    }
}

// Fetch Recent Orders
$recentOrders = [];
if (tableExists($conn, 'transactions')) {
    $query = "SELECT t.*, b.branch_name FROM transactions t LEFT JOIN branches b ON t.branch_id = b.id ORDER BY t.created_at DESC LIMIT 5";
    $result = $conn->query($query);
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $hoursAgo = (time() - strtotime($row['created_at'])) / 3600;
            if ($hoursAgo < 1) { $row['status'] = 'Pending'; $row['statusClass'] = 'bg-yellow-100 text-yellow-700'; }
            elseif ($hoursAgo < 24) { $row['status'] = 'Processing'; $row['statusClass'] = 'bg-blue-100 text-blue-700'; }
            else { $row['status'] = 'Completed'; $row['statusClass'] = 'bg-green-100 text-green-700'; }
            $itemsResult = $conn->query("SELECT SUM(quantity) as item_count FROM transaction_items WHERE transaction_id = {$row['id']}");
            $itemCount = $itemsResult ? $itemsResult->fetch_assoc()['item_count'] : 0;
            $row['item_count'] = $itemCount ?: 1;
            $recentOrders[] = $row;
        }
    }
}

// Fetch Recent Users
$recentCustomers = [];
if (tableExists($conn, 'users')) {
    $query = "SELECT id, first_name, last_name, phone, email, created_at, role FROM users WHERE is_active = 1 LIMIT 4";
    $result = $conn->query($query);
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $row['initials'] = strtoupper(substr($row['first_name'], 0, 1) . substr($row['last_name'], 0, 1));
            $row['status'] = 'Active';
            $row['phone'] = $row['phone'] ?? 'N/A';
            $recentCustomers[] = $row;
        }
    }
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
                <div class="flex items-center flex-1 min-w-0">
                    <button id="sidebarToggle" class="lg:hidden p-2 rounded-lg hover:bg-gray-100 mr-3 flex-shrink-0">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path>
                        </svg>
                    </button>
                    <div class="relative w-full max-w-xs lg:max-w-md hidden sm:block">
                        <input type="text" placeholder="Search..." class="w-full pl-10 pr-4 py-2.5 bg-gray-100 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 focus:bg-white transition-all">
                        <svg class="w-5 h-5 absolute left-3 top-2.5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                        </svg>
                    </div>
                    <button class="sm:hidden p-2 rounded-lg hover:bg-gray-100 flex-shrink-0">
                        <svg class="w-6 h-6 text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                        </svg>
                    </button>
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
                    <h2 class="text-2xl font-bold text-gray-800">Dashboard</h2>
                    <p class="text-gray-500 text-sm">Welcome back! Here's what's happening today.</p>
                </div>

                <!-- KPI Cards -->
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Pending Orders</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $pendingOrders; ?></p>
                                <p class="text-xs text-gray-500 mt-1">Awaiting processing</p>
                            </div>
                            <div class="w-12 h-12 bg-blue-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-1">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Delivered Today</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $deliveredToday; ?></p>
                                <p class="text-xs text-gray-500 mt-1">Today's transactions</p>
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
                                <p class="text-xs text-gray-500 font-medium">Low Stock Alerts</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $lowStockAlerts; ?></p>
                                <p class="text-xs text-red-500 mt-1">Needs attention</p>
                            </div>
                            <div class="w-12 h-12 bg-red-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-3">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Active Customers</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $activeCustomers; ?></p>
                                <p class="text-xs text-gray-500 mt-1">Total active</p>
                            </div>
                            <div class="w-12 h-12 bg-purple-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-purple-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Inventory Monitoring -->
                <div class="bg-white rounded-2xl shadow-sm mb-6 fade-in">
                    <div class="p-6 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="text-lg font-semibold text-gray-800">Inventory Monitoring</h3>
                        <button class="text-sm text-primary hover:text-primaryHover font-medium">View All</button>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Branch</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Filled</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Empty</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Total</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php if (empty($inventoryData)): ?>
                                    <tr>
                                        <td colspan="6" class="px-6 py-8 text-center text-gray-500">
                                            No inventory data available
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($inventoryData as $inv): ?>
                                        <tr class="hover:bg-gray-50 transition-colors">
                                            <td class="px-4 py-3 whitespace-nowrap text-sm font-medium text-gray-800"><?php echo htmlspecialchars($inv['branch_name']); ?></td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600"><?php echo $inv['filled']; ?></td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600"><?php echo $inv['empty_count']; ?></td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm font-semibold text-gray-800"><?php echo $inv['total']; ?></td>
                                            <td class="px-4 py-3 whitespace-nowrap">
                                                <span class="px-2 py-1 text-xs font-medium <?php echo $inv['statusClass']; ?> rounded-full"><?php echo $inv['status']; ?></span>
                                            </td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm">
                                                <a href="inventorymonitoring.php" class="text-primary hover:text-primaryHover font-medium">Details</a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Back-Office Orders -->
                <div class="bg-white rounded-2xl shadow-sm mb-6 fade-in fade-in-delay-1">
                    <div class="p-6 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="text-lg font-semibold text-gray-800">Back-Office Orders</h3>
                        <button class="px-4 py-2 bg-primary text-white rounded-xl text-sm font-medium hover:bg-primaryHover transition-colors flex items-center">
                            <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path>
                            </svg>
                            New Order
                        </button>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Date & Time</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Customer</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Contact</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Address</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Order Details</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Branch</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php if (empty($recentOrders)): ?>
                                    <tr>
                                        <td colspan="8" class="px-6 py-8 text-center text-gray-500">
                                            No orders found
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($recentOrders as $order): ?>
                                        <tr class="hover:bg-gray-50 transition-colors">
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600"><?php echo date('M d, H:i', strtotime($order['created_at'])); ?></td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm font-medium text-gray-800"><?php echo htmlspecialchars($order['customer_name'] ?? 'Walk-in'); ?></td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600"><?php echo htmlspecialchars($order['customer_phone'] ?? 'N/A'); ?></td>
                                            <td class="px-4 py-3 text-sm text-gray-600 max-w-xs truncate"><?php echo htmlspecialchars($order['delivery_address'] ?? 'N/A'); ?></td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600"><?php echo $order['item_count']; ?> item(s)</td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600"><?php echo htmlspecialchars($order['branch_name'] ?? 'N/A'); ?></td>
                                            <td class="px-4 py-3 whitespace-nowrap">
                                                <span class="px-2 py-1 text-xs font-medium <?php echo $order['statusClass']; ?> rounded-full"><?php echo $order['status']; ?></span>
                                            </td>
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
                            <h3 class="text-lg font-semibold text-gray-800">Reports</h3>
                            <button class="text-sm text-primary hover:text-primaryHover font-medium">View All</button>
                        </div>
                        <div class="space-y-3">
                            <div class="flex items-center justify-between p-3 bg-gray-50 rounded-xl hover:bg-gray-100 transition-colors">
                                <div class="flex items-center">
                                    <div class="w-8 h-8 bg-blue-100 rounded-lg flex items-center justify-center mr-3">
                                        <svg class="w-4 h-4 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                        </svg>
                                    </div>
                                    <div>
                                        <p class="text-sm font-medium text-gray-800">Sales Summary</p>
                                        <p class="text-xs text-gray-500">Daily revenue overview</p>
                                    </div>
                                </div>
                                <span class="text-xs text-gray-500">Today</span>
                            </div>
                            <div class="flex items-center justify-between p-3 bg-gray-50 rounded-xl hover:bg-gray-100 transition-colors">
                                <div class="flex items-center">
                                    <div class="w-8 h-8 bg-green-100 rounded-lg flex items-center justify-center mr-3">
                                        <svg class="w-4 h-4 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"></path>
                                        </svg>
                                    </div>
                                    <div>
                                        <p class="text-sm font-medium text-gray-800">Inventory Movement</p>
                                        <p class="text-xs text-gray-500">Stock transfers summary</p>
                                    </div>
                                </div>
                                <span class="text-xs text-gray-500">Weekly</span>
                            </div>
                            <div class="flex items-center justify-between p-3 bg-gray-50 rounded-xl hover:bg-gray-100 transition-colors">
                                <div class="flex items-center">
                                    <div class="w-8 h-8 bg-purple-100 rounded-lg flex items-center justify-center mr-3">
                                        <svg class="w-4 h-4 text-purple-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                                        </svg>
                                    </div>
                                    <div>
                                        <p class="text-sm font-medium text-gray-800">Order Statistics</p>
                                        <p class="text-xs text-gray-500">Order volume analysis</p>
                                    </div>
                                </div>
                                <span class="text-xs text-gray-500">Monthly</span>
                            </div>
                        </div>
                        <div class="mt-4 pt-4 border-t border-gray-100 flex items-center justify-between">
                            <div class="flex items-center space-x-2">
                                <select class="px-2 py-1 bg-gray-100 rounded-lg text-xs focus:outline-none focus:ring-2 focus:ring-primary/30">
                                    <option>This Week</option>
                                    <option>This Month</option>
                                    <option>This Quarter</option>
                                </select>
                                <select class="px-2 py-1 bg-gray-100 rounded-lg text-xs focus:outline-none focus:ring-2 focus:ring-primary/30">
                                    <option>All Branches</option>
                                    <option>Main Branch</option>
                                    <option>North Branch</option>
                                    <option>South Branch</option>
                                </select>
                            </div>
                            <button class="px-3 py-1 border border-gray-300 rounded-lg text-xs font-medium hover:bg-gray-50 transition-colors">
                                Export
                            </button>
                        </div>
                    </div>

                    <!-- Customer View (Limited CRM) -->
                    <div class="bg-white rounded-2xl shadow-sm p-6 fade-in fade-in-delay-3">
                        <div class="flex items-center justify-between mb-4">
                            <h3 class="text-lg font-semibold text-gray-800">Customers</h3>
                            <button class="text-sm text-primary hover:text-primaryHover font-medium">View All</button>
                        </div>
                        <div class="relative mb-4">
                            <input type="text" placeholder="Search customers..." class="w-full pl-9 pr-4 py-2 bg-gray-100 rounded-xl text-xs focus:outline-none focus:ring-2 focus:ring-primary/30 focus:bg-white transition-all">
                            <svg class="w-4 h-4 absolute left-3 top-2.5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                            </svg>
                        </div>
                        <div class="space-y-2">
                            <?php if (empty($recentCustomers)): ?>
                                <p class="text-sm text-gray-500 text-center py-4">No users found</p>
                            <?php else: ?>
                                <?php foreach ($recentCustomers as $customer): ?>
                                    <div class="flex items-center justify-between p-3 bg-gray-50 rounded-xl hover:bg-gray-100 transition-colors cursor-pointer" onclick="window.location.href='staffcustomers.php'">
                                        <div class="flex items-center">
                                            <div class="w-8 h-8 bg-primary rounded-full flex items-center justify-center text-white font-semibold text-xs mr-3">
                                                <?php echo $customer['initials']; ?>
                                            </div>
                                            <div>
                                                <p class="text-sm font-medium text-gray-800"><?php echo htmlspecialchars($customer['first_name'] . ' ' . $customer['last_name']); ?></p>
                                                <p class="text-xs text-gray-500"><?php echo htmlspecialchars($customer['phone']); ?></p>
                                            </div>
                                        </div>
                                        <span class="px-2 py-1 text-xs font-medium bg-green-100 text-green-700 rounded-full"><?php echo $customer['status']; ?></span>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                                        <p class="text-xs text-gray-500">0912-345-6789</p>
                                    </div>
                                </div>
                                <span class="px-2 py-1 text-xs font-medium bg-green-100 text-green-700 rounded-full">Active</span>
                            </div>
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
            if (!userButton && !userMenu.contains(e.target)) {
                userMenu.classList.add('hidden');
            }
        });

        // Sidebar Toggle for Mobile
        const sidebarToggle = document.getElementById('sidebarToggle');
        const sidebar = document.getElementById('sidebar');
        const sidebarOverlay = document.getElementById('sidebarOverlay');
        
        sidebarToggle.addEventListener('click', () => {
            sidebar.classList.toggle('-translate-x-full');
            sidebarOverlay.classList.toggle('hidden');
        });

        // Close sidebar when clicking on overlay
        sidebarOverlay.addEventListener('click', () => {
            sidebar.classList.add('-translate-x-full');
            sidebarOverlay.classList.add('hidden');
        });

        // Close sidebar when clicking outside on mobile
        document.addEventListener('click', (e) => {
            if (window.innerWidth < 1024) {
                if (!sidebar.contains(e.target) && !sidebarToggle.contains(e.target)) {
                    sidebar.classList.add('-translate-x-full');
                    sidebarOverlay.classList.add('hidden');
                }
            }
        });
    </script>
</body>
</html>