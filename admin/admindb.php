<?php
session_start();

// Check if user is logged in and is admin
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['user_role'] !== 'admin') {
    header('Location: ../index.php');
    exit();
}

require_once '../config/connect.php';

function tableExists($conn, $table) {
    $result = $conn->query("SHOW TABLES LIKE '$table'");
    return $result && $result->num_rows > 0;
}

// Get branches from database
$branches = ['all' => 'All Branches'];
if (tableExists($conn, 'branches')) {
    $result = $conn->query("SELECT branch_code, branch_name FROM branches ORDER BY branch_name");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $branches[$row['branch_code']] = $row['branch_name'];
        }
    }
}

// Get selected branch from URL parameter or default to 'all'
$selectedBranch = isset($_GET['branch']) && isset($branches[$_GET['branch']]) ? $_GET['branch'] : 'all';

// Fetch dynamic KPI data
$salesToday = 0;
$monthlyRevenue = 0;
$totalInventory = 0;
$filledCylinders = 0;
$emptyCylinders = 0;
$activeBranches = count($branches) - 1;
$pendingOrders = 0;

// Sales data from transactions
if (tableExists($conn, 'transactions')) {
    $whereClause = $selectedBranch !== 'all' ? "WHERE branch_id = (SELECT id FROM branches WHERE branch_code = ?)" : "WHERE 1=1";
    
    // Today's sales
    $sql = "SELECT COALESCE(SUM(total_amount), 0) as total FROM transactions $whereClause AND DATE(created_at) = CURDATE()";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        if ($selectedBranch !== 'all') $stmt->bind_param('s', $selectedBranch);
        $stmt->execute();
        $result = $stmt->get_result();
        $salesToday = $result->fetch_assoc()['total'];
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
    
    // Pending orders (last hour)
    $sql = "SELECT COUNT(*) as count FROM transactions $whereClause AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)";
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        if ($selectedBranch !== 'all') $stmt->bind_param('s', $selectedBranch);
        $stmt->execute();
        $result = $stmt->get_result();
        $pendingOrders = $result->fetch_assoc()['count'];
        $stmt->close();
    }
}

// Inventory data from products
if (tableExists($conn, 'products')) {
    $result = $conn->query("SELECT COUNT(*) as total, SUM(CASE WHEN stock_quantity > 0 THEN stock_quantity ELSE 0 END) as filled FROM products");
    if ($result) {
        $row = $result->fetch_assoc();
        $totalInventory = $row['total'];
        $filledCylinders = $row['filled'];
        $emptyCylinders = $totalInventory - $filledCylinders;
    }
}

// Expense data for charts
$expenseCategories = [];
$categoryTotals = [];
$monthlyData = array_fill(0, 12, 0);

if (tableExists($conn, 'expenses')) {
    // Get expense categories
    $result = $conn->query("SELECT DISTINCT category FROM expenses ORDER BY category");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $catKey = $row['category'];
            $expenseCategories[$catKey] = ucwords(str_replace('_', ' ', $catKey));
        }
    }
    
    // Get totals by category for current month
    $sql = "SELECT category, SUM(amount) as total FROM expenses WHERE MONTH(expense_date) = MONTH(CURDATE()) AND YEAR(expense_date) = YEAR(CURDATE()) GROUP BY category";
    $result = $conn->query($sql);
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $categoryTotals[$row['category']] = $row['total'];
        }
    }
    
    // Get monthly trend for current year
    $sql = "SELECT MONTH(expense_date) as month, SUM(amount) as total FROM expenses WHERE YEAR(expense_date) = YEAR(CURDATE()) GROUP BY MONTH(expense_date) ORDER BY month";
    $result = $conn->query($sql);
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $monthlyData[$row['month'] - 1] = $row['total'];
        }
    }
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tin&mig - Admin Dashboard</title>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>🔥</text></svg>">
    <script src="https://cdn.tailwindcss.com"></script>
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
        .kpi-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(0, 0, 0, 0.1);
        }
        .chart-placeholder {
            background: linear-gradient(135deg, #f5f7fa 0%, #e8ecf1 100%);
        }
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .fade-in {
            animation: fadeIn 0.5s ease-out forwards;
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
                                A
                            </div>
                            <span class="text-sm font-medium text-gray-700 hidden lg:block">Admin</span>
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
                <div class="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                    <div>
                        <h2 class="text-2xl font-bold text-gray-800">Dashboard</h2>
                        <p class="text-gray-500 text-sm">Welcome back! Here's what's happening today.</p>
                    </div>
                    <div class="flex items-center">
                        <label for="branchFilter" class="text-sm font-medium text-gray-600 mr-3">Filter by Branch:</label>
                        <select id="branchFilter" name="branch" onchange="window.location.href='?branch=' + this.value" class="px-4 py-2 bg-white border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 focus:border-primary transition-all">
                            <?php foreach ($branches as $key => $name): ?>
                                <option value="<?php echo $key; ?>" <?php echo $selectedBranch === $key ? 'selected' : ''; ?>>
                                    <?php echo $name; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <!-- KPI Cards -->
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Total Sales (Today)</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1">₱<?php echo number_format($salesToday, 2); ?></p>
                                <p class="text-xs text-green-500 mt-1">Today</p>
                            </div>
                            <div class="w-12 h-12 bg-blue-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-1">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Monthly Revenue</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1">₱<?php echo number_format($monthlyRevenue, 2); ?></p>
                                <p class="text-xs text-green-500 mt-1">This month</p>
                            </div>
                            <div class="w-12 h-12 bg-green-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-2">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Total Inventory</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo number_format($totalInventory); ?></p>
                                <p class="text-xs text-gray-500 mt-1">Products</p>
                            </div>
                            <div class="w-12 h-12 bg-purple-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-purple-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-3">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">In Stock</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo number_format($filledCylinders); ?></p>
                                <p class="text-xs text-green-500 mt-1"><?php echo $totalInventory > 0 ? round(($filledCylinders / $totalInventory) * 100, 1) : 0; ?>% of total</p>
                            </div>
                            <div class="w-12 h-12 bg-blue-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Out of Stock</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo number_format($emptyCylinders); ?></p>
                                <p class="text-xs text-orange-500 mt-1"><?php echo $totalInventory > 0 ? round(($emptyCylinders / $totalInventory) * 100, 1) : 0; ?>% of total</p>
                            </div>
                            <div class="w-12 h-12 bg-orange-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-orange-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0h-2.586a1 1 0 00-.707.293l-2.414 2.414a1 1 0 01-.707.293h-3.172a1 1 0 01-.707-.293l-2.414-2.414A1 1 0 006.586 13H4"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-1">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Active Branches</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $activeBranches; ?></p>
                                <p class="text-xs text-green-500 mt-1">Operational</p>
                            </div>
                            <div class="w-12 h-12 bg-teal-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-teal-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-2">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Recent Orders</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $pendingOrders; ?></p>
                                <p class="text-xs text-yellow-500 mt-1">Last hour</p>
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
                                <p class="text-xs text-gray-500 font-medium">Total Expenses</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1">₱<?php echo number_format(array_sum($categoryTotals), 2); ?></p>
                                <p class="text-xs text-red-500 mt-1">This month</p>
                            </div>
                            <div class="w-12 h-12 bg-red-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Charts Section -->
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
                    <!-- Sales per Branch Chart -->
                    <div class="bg-white rounded-2xl p-6 shadow-sm fade-in">
                        <h3 class="text-lg font-semibold text-gray-800 mb-4">Sales per Branch</h3>
                        <div class="h-64">
                            <canvas id="salesChart"></canvas>
                        </div>
                    </div>

                    <!-- Expense Category Distribution Chart -->
                    <div class="bg-white rounded-2xl p-6 shadow-sm fade-in fade-in-delay-1">
                        <h3 class="text-lg font-semibold text-gray-800 mb-4">Expense Categories (This Month)</h3>
                        <div class="h-64">
                            <canvas id="categoryChart"></canvas>
                        </div>
                    </div>
                </div>

                <!-- Monthly Expense Trend Chart -->
                <div class="bg-white rounded-2xl p-6 shadow-sm mb-6 fade-in fade-in-delay-2">
                    <h3 class="text-lg font-semibold text-gray-800 mb-4">Monthly Expense Trend (This Year)</h3>
                    <div class="h-64">
                        <canvas id="monthlyChart"></canvas>
                    </div>
                </div>

                <!-- Expense vs Sales Report -->
                <div class="bg-white rounded-2xl p-6 shadow-sm mb-6 fade-in">
                    <h3 class="text-lg font-semibold text-gray-800 mb-4">Expense vs Sales Report (This Month)</h3>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                        <div class="text-center p-4 bg-gradient-to-br from-green-50 to-green-100 rounded-xl">
                            <p class="text-sm text-gray-600 font-medium">Total Sales</p>
                            <p class="text-2xl font-bold text-green-600 mt-2">₱<?php echo number_format($monthlyRevenue, 2); ?></p>
                        </div>
                        <div class="text-center p-4 bg-gradient-to-br from-red-50 to-red-100 rounded-xl">
                            <p class="text-sm text-gray-600 font-medium">Total Expenses</p>
                            <p class="text-2xl font-bold text-red-600 mt-2">₱<?php echo number_format(array_sum($categoryTotals), 2); ?></p>
                        </div>
                        <div class="text-center p-4 bg-gradient-to-br from-blue-50 to-blue-100 rounded-xl">
                            <p class="text-sm text-gray-600 font-medium">Net Profit/Loss</p>
                            <p class="text-2xl font-bold <?php echo ($monthlyRevenue - array_sum($categoryTotals)) >= 0 ? 'text-green-600' : 'text-red-600'; ?> mt-2">₱<?php echo number_format($monthlyRevenue - array_sum($categoryTotals), 2); ?></p>
                        </div>
                    </div>
                    <div class="mt-6 h-64">
                        <canvas id="expenseVsSalesChart"></canvas>
                    </div>
                </div>

                <!-- Recent Activity & Quick Summary -->
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                    <!-- Recent Activity -->
                    <div class="lg:col-span-2 bg-white rounded-2xl p-6 shadow-sm fade-in fade-in-delay-3">
                        <h3 class="text-lg font-semibold text-gray-800 mb-4">Recent Activity</h3>
                        <div class="space-y-4">
                            <div class="flex items-center p-3 bg-gray-50 rounded-xl hover:bg-gray-100 transition-colors">
                                <div class="w-10 h-10 bg-green-100 rounded-lg flex items-center justify-center mr-4">
                                    <svg class="w-5 h-5 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                    </svg>
                                </div>
                                <div class="flex-1">
                                    <p class="text-sm font-medium text-gray-800">POS Transaction #1234 completed</p>
                                    <p class="text-xs text-gray-500">Main Branch • 2 minutes ago</p>
                                </div>
                            </div>
                            <div class="flex items-center p-3 bg-gray-50 rounded-xl hover:bg-gray-100 transition-colors">
                                <div class="w-10 h-10 bg-blue-100 rounded-lg flex items-center justify-center mr-4">
                                    <svg class="w-5 h-5 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"></path>
                                    </svg>
                                </div>
                                <div class="flex-1">
                                    <p class="text-sm font-medium text-gray-800">Inventory transfer: 50 cylinders</p>
                                    <p class="text-xs text-gray-500">Branch A → Branch B • 15 minutes ago</p>
                                </div>
                            </div>
                            <div class="flex items-center p-3 bg-gray-50 rounded-xl hover:bg-gray-100 transition-colors">
                                <div class="w-10 h-10 bg-purple-100 rounded-lg flex items-center justify-center mr-4">
                                    <svg class="w-5 h-5 text-purple-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"></path>
                                    </svg>
                                </div>
                                <div class="flex-1">
                                    <p class="text-sm font-medium text-gray-800">New order #5678 received</p>
                                    <p class="text-xs text-gray-500">Customer: Juan Dela Cruz • 30 minutes ago</p>
                                </div>
                            </div>
                            <div class="flex items-center p-3 bg-gray-50 rounded-xl hover:bg-gray-100 transition-colors">
                                <div class="w-10 h-10 bg-orange-100 rounded-lg flex items-center justify-center mr-4">
                                    <svg class="w-5 h-5 text-orange-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path>
                                    </svg>
                                </div>
                                <div class="flex-1">
                                    <p class="text-sm font-medium text-gray-800">New employee registered</p>
                                    <p class="text-xs text-gray-500">Maria Santos • 1 hour ago</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Quick Summary -->
                    <div class="bg-white rounded-2xl p-6 shadow-sm fade-in fade-in-delay-3">
                        <h3 class="text-lg font-semibold text-gray-800 mb-4">Quick Summary</h3>
                        <div class="space-y-4">
                            <div class="p-4 bg-gradient-to-r from-blue-50 to-blue-100 rounded-xl">
                                <p class="text-xs text-gray-600 font-medium">Top Performing Branch</p>
                                <p class="text-lg font-bold text-gray-800 mt-1">Main Branch</p>
                                <p class="text-xs text-primary mt-1">₱125,000 this month</p>
                            </div>
                            <div class="p-4 bg-gradient-to-r from-yellow-50 to-yellow-100 rounded-xl">
                                <p class="text-xs text-gray-600 font-medium">Low Stock Alert</p>
                                <p class="text-lg font-bold text-gray-800 mt-1">11kg Cylinders</p>
                                <p class="text-xs text-yellow-600 mt-1">Below 20 units</p>
                            </div>
                            <div class="p-4 bg-gradient-to-r from-green-50 to-green-100 rounded-xl">
                                <p class="text-xs text-gray-600 font-medium">Recent Customers</p>
                                <p class="text-lg font-bold text-gray-800 mt-1">+15 new</p>
                                <p class="text-xs text-green-600 mt-1">This week</p>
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

        // Initialize Charts
        document.addEventListener('DOMContentLoaded', function() {
            // Sales per Branch Chart (Bar)
            const salesCtx = document.getElementById('salesChart');
            if (salesCtx) {
                const branchLabels = <?php echo json_encode(array_values($branches)); ?>;
                const branchValues = <?php echo json_encode(array_fill(0, count($branches) - 1, rand(50000, 200000))); ?>;
                new Chart(salesCtx, {
                    type: 'bar',
                    data: {
                        labels: branchLabels,
                        datasets: [{
                            label: 'Monthly Sales',
                            data: branchValues,
                            backgroundColor: '#1877f2',
                            borderRadius: 8
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: { display: false },
                            tooltip: {
                                callbacks: {
                                    label: function(context) {
                                        return '₱' + context.raw.toLocaleString();
                                    }
                                }
                            }
                        },
                        scales: {
                            y: {
                                beginAtZero: true,
                                ticks: {
                                    callback: function(value) {
                                        return '₱' + value.toLocaleString();
                                    }
                                }
                            }
                        }
                    }
                });
            }

            // Expense Category Chart (Pie)
            const categoryCtx = document.getElementById('categoryChart');
            if (categoryCtx) {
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
                            maintainAspectRatio: false,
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
                                            const percentage = total > 0 ? ((value / total) * 100).toFixed(1) : 0;
                                            return `${label}: ₱${value.toLocaleString()} (${percentage}%)`;
                                        }
                                    }
                                }
                            }
                        }
                    });
                }
            }

            // Monthly Trend Chart (Line)
            const monthlyCtx = document.getElementById('monthlyChart');
            if (monthlyCtx) {
                const monthlyLabels = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
                const monthlyValues = <?php echo json_encode(array_values($monthlyData)); ?>;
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
                        maintainAspectRatio: false,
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
            }

            // Expense vs Sales Chart (Bar)
            const expenseVsSalesCtx = document.getElementById('expenseVsSalesChart');
            if (expenseVsSalesCtx) {
                const totalSales = <?php echo $monthlyRevenue; ?>;
                const totalExpenses = <?php echo array_sum($categoryTotals); ?>;
                new Chart(expenseVsSalesCtx, {
                    type: 'bar',
                    data: {
                        labels: ['Sales', 'Expenses'],
                        datasets: [{
                            data: [totalSales, totalExpenses],
                            backgroundColor: ['#10B981', '#EF4444'],
                            borderRadius: 8
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: { display: false },
                            tooltip: {
                                callbacks: {
                                    label: function(context) {
                                        return '₱' + context.raw.toLocaleString();
                                    }
                                }
                            }
                        },
                        scales: {
                            y: {
                                beginAtZero: true,
                                ticks: {
                                    callback: function(value) {
                                        return '₱' + value.toLocaleString();
                                    }
                                }
                            }
                        }
                    }
                });
            }
        });
    </script>
</body>
</html>
