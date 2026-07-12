<?php
session_start();

// Check if user is logged in and is office staff
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['user_role'] !== 'officestaff') {
    header('Location: ../index.php');
    exit();
}

// Include database connection
require_once '../config/connect.php';
require_once '../config/auth.php';

// Get branch information for office staff
$branchId = (int) ($_SESSION['user_branch_id'] ?? 0);
$branchName = trim((string) ($_SESSION['user_branch_name'] ?? ''));

// Helper function to check if table exists
function tableExists($conn, $table) {
    $result = $conn->query("SHOW TABLES LIKE '$table'");
    return $result && $result->num_rows > 0;
}

// Helper function to get customer details
function getCustomerDetails($conn, $customerId) {
    $query = "SELECT c.*, 
              COALESCE(COUNT(DISTINCT t.id), 0) as total_orders,
              COALESCE(SUM(t.total_amount), 0) as total_spent
              FROM customers c
              LEFT JOIN transactions t ON c.id = t.customer_id
              WHERE c.id = ?
              GROUP BY c.id";
    $stmt = $conn->prepare($query);
    $stmt->bind_param("i", $customerId);
    $stmt->execute();
    $result = $stmt->get_result();
    return $result->fetch_assoc();
}

// Handle AJAX requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
    header('Content-Type: application/json');
    
    $action = $_POST['action'] ?? '';
    
    // Add Customer
    if ($action === 'add_customer') {
        $name = trim($_POST['name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $customer_type = trim($_POST['customer_type'] ?? 'Residential');
        $branch_id = intval($_POST['branch_id'] ?? 0);
        
        if (empty($name)) {
            echo json_encode(['success' => false, 'message' => 'Customer name is required']);
            exit();
        }
        
        $query = "INSERT INTO customers (name, phone, address, created_at, updated_at, is_active) VALUES (?, ?, ?, NOW(), NOW(), 1)";
        $stmt = $conn->prepare($query);
        $stmt->bind_param("sss", $name, $phone, $address);
        
        if ($stmt->execute()) {
            $customerId = $conn->insert_id;
            
            // Additional details would go to a customer_details table if it existed
            echo json_encode(['success' => true, 'message' => 'Customer added successfully', 'customer_id' => $customerId]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to add customer']);
        }
        exit();
    }
    
    // Edit Customer
    if ($action === 'edit_customer') {
        $customer_id = intval($_POST['customer_id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $is_active = intval($_POST['is_active'] ?? 1);
        
        if ($customer_id <= 0 || empty($name)) {
            echo json_encode(['success' => false, 'message' => 'Invalid customer data']);
            exit();
        }
        
        $query = "UPDATE customers SET name = ?, phone = ?, address = ?, is_active = ?, updated_at = NOW() WHERE id = ?";
        $stmt = $conn->prepare($query);
        $stmt->bind_param("sssii", $name, $phone, $address, $is_active, $customer_id);
        
        if ($stmt->execute()) {
            echo json_encode(['success' => true, 'message' => 'Customer updated successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to update customer']);
        }
        exit();
    }
    
    // Get Customer Details
    if ($action === 'get_customer_details') {
        $customer_id = intval($_POST['customer_id'] ?? 0);
        
        if ($customer_id <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid customer ID']);
            exit();
        }
        
        $query = "SELECT c.*, 
                  COALESCE(COUNT(DISTINCT t.id), 0) as total_orders,
                  COALESCE(SUM(t.total_amount), 0) as total_spent
                  FROM customers c
                  LEFT JOIN transactions t ON c.id = t.customer_id
                  WHERE c.id = ?
                  GROUP BY c.id";
        $stmt = $conn->prepare($query);
        $stmt->bind_param("i", $customer_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $customer = $result->fetch_assoc();
        
        // Get recent transactions
        $transactions_query = "SELECT transaction_id, total_amount, payment_type, created_at 
                               FROM transactions 
                               WHERE customer_id = ? 
                               ORDER BY created_at DESC 
                               LIMIT 10";
        $stmt2 = $conn->prepare($transactions_query);
        $stmt2->bind_param("i", $customer_id);
        $stmt2->execute();
        $transactions = $stmt2->get_result()->fetch_all(MYSQLI_ASSOC);
        
        if ($customer) {
            echo json_encode(['success' => true, 'customer' => $customer, 'transactions' => $transactions]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Customer not found']);
        }
        exit();
    }
    
    // Get Purchase History
    if ($action === 'get_purchase_history') {
        $customer_id = intval($_POST['customer_id'] ?? 0);
        
        if ($customer_id <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid customer ID']);
            exit();
        }
        
        $query = "SELECT t.transaction_id, t.created_at, t.total_amount, t.payment_type,
                         GROUP_CONCAT(CONCAT(p.name, ' x', ti.quantity) SEPARATOR ', ') as items
                  FROM transactions t
                  LEFT JOIN transaction_items ti ON t.id = ti.transaction_id
                  LEFT JOIN products p ON ti.product_id = p.id
                  WHERE t.customer_id = ?
                  GROUP BY t.id
                  ORDER BY t.created_at DESC";
        $stmt = $conn->prepare($query);
        $stmt->bind_param("i", $customer_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $history = $result->fetch_all(MYSQLI_ASSOC);
        
        echo json_encode(['success' => true, 'history' => $history]);
        exit();
    }
    
    // Filter Customers
    if ($action === 'filter_customers') {
        $search = trim($_POST['search'] ?? '');
        
        $query = "SELECT c.*, 
                  COALESCE(COUNT(DISTINCT t.id), 0) as total_orders,
                  COALESCE(SUM(t.total_amount), 0) as total_spent
                  FROM customers c
                  LEFT JOIN transactions t ON c.id = t.customer_id
                  WHERE 1=1";
        
        $params = [];
        $types = "";
        
        if (!empty($search)) {
            $query .= " AND (c.name LIKE ? OR c.phone LIKE ? OR c.address LIKE ?)";
            $searchParam = "%$search%";
            $params[] = $searchParam;
            $params[] = $searchParam;
            $params[] = $searchParam;
            $types .= "sss";
        }
        
        $query .= " GROUP BY c.id ORDER BY c.created_at DESC";
        
        $stmt = $conn->prepare($query);
        if (!empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        $customers = $result->fetch_all(MYSQLI_ASSOC);
        
        echo json_encode(['success' => true, 'customers' => $customers]);
        exit();
    }
}

// Fetch branches
$branches = [];
if (tableExists($conn, 'branches')) {
    $query = "SELECT id, branch_name FROM branches WHERE status = 'active' ORDER BY branch_name";
    $result = $conn->query($query);
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $branches[$row['id']] = $row['branch_name'];
        }
    }
}

// Fetch customers with order statistics
$customers = [];
if (tableExists($conn, 'customers')) {
    // First check if there are any customers at all
    $countQuery = "SELECT COUNT(*) as total FROM customers";
    $countResult = $conn->query($countQuery);
    $totalCustomers = $countResult ? $countResult->fetch_assoc()['total'] : 0;
    
    // Debug: Uncomment to see customer count
    // error_log("Total customers in database: " . $totalCustomers);
    
    // Simplified query - get all customers first, then we can filter by branch in JavaScript if needed
    $query = "SELECT 
                c.id,
                c.name,
                c.phone,
                c.address,
                c.is_active,
                c.created_at,
                COALESCE(COUNT(DISTINCT t.id), 0) as total_orders,
                COALESCE(SUM(t.total_amount), 0) as total_spent
              FROM customers c
              LEFT JOIN transactions t ON c.id = t.customer_id
              GROUP BY c.id, c.name, c.phone, c.address, c.is_active, c.created_at
              ORDER BY c.created_at DESC";
    $result = $conn->query($query);
    
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $customers[] = $row;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tin&mig - Customer Management</title>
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
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .fade-in {
            animation: fadeIn 0.5s ease-out forwards;
        }
        .loading-spinner {
            border: 3px solid #f3f3f3;
            border-top: 3px solid #1877f2;
            border-radius: 50%;
            width: 40px;
            height: 40px;
            animation: spin 1s linear infinite;
        }
        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }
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
                    <h1 class="text-xl font-bold text-gray-800">Customers</h1>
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

            <!-- Customer Content -->
            <main class="flex-1 overflow-y-auto p-6 bg-gray-50">
                <!-- Top Controls -->
                <div class="bg-white rounded-2xl p-6 shadow-sm mb-6 fade-in">
                    <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Select Branch</label>
                            <select id="customerBranch" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                <option value="">All Branches</option>
                                <?php foreach ($branches as $id => $name): ?>
                                    <option value="<?php echo $id; ?>"><?php echo htmlspecialchars($name); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Search / Filter</label>
                            <div class="relative">
                                <input type="text" id="searchCustomer" placeholder="Search customers..." class="w-full pl-10 pr-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                <svg class="w-5 h-5 absolute left-3 top-2.5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                                </svg>
                            </div>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">&nbsp;</label>
                            <button onclick="refreshCustomerList()" class="w-full px-4 py-2.5 bg-blue-600 text-white rounded-xl text-sm font-medium hover:bg-blue-700 transition-colors">
                                Refresh List
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Customer Table -->
                <div class="bg-white rounded-2xl shadow-sm mb-6 fade-in">
                    <div class="p-6 border-b border-gray-100">
                        <h3 class="text-lg font-semibold text-gray-800">Customer List</h3>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Customer</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Contact</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Address</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Total Orders</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Total Spent</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                </tr>
                            </thead>
                            <tbody id="customersTableBody" class="divide-y divide-gray-100">
                                <?php if (empty($customers)): ?>
                                    <tr>
                                        <td colspan="6" class="px-6 py-8 text-center text-gray-500">
                                            No customers found
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($customers as $customer): ?>
                                    <tr class="hover:bg-gray-50 transition-colors" data-customer-id="<?php echo $customer['id']; ?>">
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <div class="flex items-center">
                                                <div class="w-10 h-10 bg-primary rounded-full flex items-center justify-center text-white font-semibold mr-3">
                                                    <?php 
                                                    $nameParts = explode(' ', $customer['name']);
                                                    $initials = strtoupper(substr($nameParts[0], 0, 1));
                                                    if (count($nameParts) > 1) {
                                                        $initials .= strtoupper(substr(end($nameParts), 0, 1));
                                                    }
                                                    echo $initials;
                                                    ?>
                                                </div>
                                                <div>
                                                    <p class="text-sm font-medium text-gray-800"><?php echo htmlspecialchars($customer['name']); ?></p>
                                                    <p class="text-xs text-gray-500">ID: CUST-<?php echo str_pad($customer['id'], 3, '0', STR_PAD_LEFT); ?></p>
                                                </div>
                                            </div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600">
                                            <?php echo htmlspecialchars($customer['phone'] ?: 'No phone'); ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo htmlspecialchars($customer['address'] ?: 'No address'); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo $customer['total_orders']; ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-800">₱<?php echo number_format($customer['total_spent'], 2); ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap">
                                            <?php if ($customer['is_active']): ?>
                                                <span class="px-3 py-1 text-xs font-medium bg-green-100 text-green-700 rounded-full">Active</span>
                                            <?php else: ?>
                                                <span class="px-3 py-1 text-xs font-medium bg-gray-100 text-gray-700 rounded-full">Inactive</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                                            <div class="flex items-center space-x-2">
                                                <button onclick="viewCustomerDetails('<?php echo $customer['id']; ?>')" class="p-2 text-blue-600 hover:bg-blue-50 rounded-lg transition-colors" title="View Details">
                                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path>
                                                    </svg>
                                                </button>
                                                <button onclick="viewPurchaseHistory('<?php echo $customer['id']; ?>')" class="p-2 text-green-600 hover:bg-green-50 rounded-lg transition-colors" title="Purchase History">
                                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"></path>
                                                    </svg>
                                                </button>
                                                <button onclick="editCustomer('<?php echo $customer['id']; ?>')" class="p-2 text-purple-600 hover:bg-purple-50 rounded-lg transition-colors" title="Edit Customer">
                                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path>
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

    <script>
        // Global variables
        let searchTimeout = null;
        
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

        if (sidebarOverlay) {
            sidebarOverlay.addEventListener('click', () => {
                sidebar.classList.add('-translate-x-full');
                sidebarOverlay.classList.add('hidden');
            });
        }

        // Filter customers
        function filterCustomers() {
            const search = document.getElementById('searchCustomer').value;
            const branchId = document.getElementById('customerBranch').value;
            
            if (searchTimeout) {
                clearTimeout(searchTimeout);
            }
            
            searchTimeout = setTimeout(() => {
                showLoading();
                fetch(window.location.href, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: `action=filter_customers&search=${encodeURIComponent(search)}&branch_id=${branchId}`
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        updateCustomerTable(data.customers);
                    }
                    hideLoading();
                })
                .catch(error => {
                    console.error('Error:', error);
                    hideLoading();
                    Swal.fire({
                        icon: 'error',
                        title: 'Error',
                        text: 'Failed to filter customers',
                        confirmButtonColor: '#1877f2'
                    });
                });
            }, 300);
        }
        
        // Refresh customer list
        function refreshCustomerList() {
            document.getElementById('searchCustomer').value = '';
            document.getElementById('customerBranch').value = '';
            filterCustomers();
        }
        
        // Update customer table
        function updateCustomerTable(customers) {
            const tbody = document.getElementById('customersTableBody');
            
            if (!customers || customers.length === 0) {
                tbody.innerHTML = `
                    <tr>
                        <td colspan="6" class="px-6 py-8 text-center text-gray-500">
                            No customers found
                        </td>
                    </tr>
                `;
                return;
            }
            
            tbody.innerHTML = customers.map(customer => {
                const initials = customer.name.split(' ').map(n => n[0]).join('').toUpperCase().substring(0, 2);
                const statusClass = customer.is_active ? 'bg-green-100 text-green-700' : 'bg-gray-100 text-gray-700';
                const statusText = customer.is_active ? 'Active' : 'Inactive';
                const phoneDisplay = customer.phone || 'No phone';
                const phone = customer.phone || 'No phone';
                const address = customer.address || 'No address';
                
                return `
                    <tr class="hover:bg-gray-50 transition-colors" data-customer-id="${customer.id}">
                        <td class="px-6 py-4 whitespace-nowrap">
                            <div class="flex items-center">
                                <div class="w-10 h-10 bg-primary rounded-full flex items-center justify-center text-white font-semibold mr-3">
                                    ${initials}
                                </div>
                                <div>
                                    <p class="text-sm font-medium text-gray-800">${escapeHtml(customer.name)}</p>
                                    <p class="text-xs text-gray-500">ID: CUST-${String(customer.id).padStart(3, '0')}</p>
                                </div>
                            </div>
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600">${escapeHtml(phone)}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600">${escapeHtml(address)}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600">${customer.total_orders || 0}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-800">₱${formatNumber(customer.total_spent || 0, 2)}</td>
                        <td class="px-6 py-4 whitespace-nowrap">
                            <span class="px-3 py-1 text-xs font-medium ${statusClass} rounded-full">${statusText}</span>
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                            <div class="flex items-center space-x-2">
                                <button onclick="viewCustomerDetails('${customer.id}')" class="p-2 text-blue-600 hover:bg-blue-50 rounded-lg transition-colors" title="View Details">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path>
                                    </svg>
                                </button>
                                <button onclick="viewPurchaseHistory('${customer.id}')" class="p-2 text-green-600 hover:bg-green-50 rounded-lg transition-colors" title="Purchase History">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"></path>
                                    </svg>
                                </button>
                                <button onclick="editCustomer('${customer.id}')" class="p-2 text-purple-600 hover:bg-purple-50 rounded-lg transition-colors" title="Edit Customer">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path>
                                    </svg>
                                </button>
                            </div>
                        </td>
                    </tr>
                `;
            }).join('');
        }
        
        // Helper functions
        function escapeHtml(str) {
            if (!str) return '';
            return str.replace(/[&<>]/g, function(m) {
                if (m === '&') return '&amp;';
                if (m === '<') return '&lt;';
                if (m === '>') return '&gt;';
                return m;
            });
        }
        
        function formatNumber(num, decimals = 2) {
            return Number(num).toFixed(decimals).replace(/\B(?=(\d{3})+(?!\d))/g, ",");
        }
        
        function showLoading() {
            const tbody = document.getElementById('customersTableBody');
            if (tbody && tbody.children.length === 1) {
                tbody.innerHTML = `
                    <tr>
                        <td colspan="6" class="px-6 py-8 text-center">
                            <div class="loading-spinner mx-auto"></div>
                            <p class="mt-2 text-gray-500">Loading...</p>
                        </td>
                    </tr>
                `;
            }
        }
        
        function hideLoading() {
            // Loading will be replaced by actual data
        }
        
        // Add Customer Modal
        function openAddCustomerModal() {
            Swal.fire({
                title: 'Add New Customer',
                width: '800px',
                html: `
                    <div class="text-left">
                        <div class="grid grid-cols-2 gap-4">
                            <div class="mb-4">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Full Name *</label>
                                <input type="text" id="customerName" placeholder="Enter full name" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                            </div>
                            <div class="mb-4">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Phone Number</label>
                                <input type="text" id="customerPhone" placeholder="Enter phone number" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                            </div>
                            <div class="mb-4">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Email</label>
                                <input type="email" id="customerEmail" placeholder="Enter email" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                            </div>
                            <div class="mb-4">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Customer Type</label>
                                <select id="customerType" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                    <option value="Residential">Residential</option>
                                    <option value="Commercial">Commercial</option>
                                    <option value="VIP">VIP</option>
                                </select>
                            </div>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Address</label>
                            <textarea id="customerAddress" rows="2" placeholder="Enter address" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30 resize-none"></textarea>
                        </div>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Add Customer',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#16a34a',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                },
                preConfirm: () => {
                    const name = document.getElementById('customerName').value;
                    if (!name) {
                        Swal.showValidationMessage('Please enter customer name');
                        return false;
                    }
                    
                    return {
                        name: name,
                        phone: document.getElementById('customerPhone').value,
                        email: document.getElementById('customerEmail').value,
                        address: document.getElementById('customerAddress').value,
                        customer_type: document.getElementById('customerType').value
                    };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    const formData = new URLSearchParams();
                    formData.append('action', 'add_customer');
                    formData.append('name', result.value.name);
                    formData.append('phone', result.value.phone);
                    formData.append('email', result.value.email);
                    formData.append('address', result.value.address);
                    formData.append('customer_type', result.value.customer_type);
                    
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
                        if (data.success) {
                            Swal.fire({
                                icon: 'success',
                                title: 'Customer Added!',
                                text: data.message,
                                confirmButtonColor: '#16a34a'
                            });
                            refreshCustomerList();
                        } else {
                            Swal.fire({
                                icon: 'error',
                                title: 'Error',
                                text: data.message,
                                confirmButtonColor: '#dc2626'
                            });
                        }
                    })
                    .catch(error => {
                        Swal.fire({
                            icon: 'error',
                            title: 'Error',
                            text: 'Failed to add customer',
                            confirmButtonColor: '#dc2626'
                        });
                    });
                }
            });
        }
        
        // Edit Customer
        function editCustomer(customerId) {
            // First fetch customer details
            const formData = new URLSearchParams();
            formData.append('action', 'get_customer_details');
            formData.append('customer_id', customerId);
            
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
                if (data.success && data.customer) {
                    const customer = data.customer;
                    
                    Swal.fire({
                        title: 'Edit Customer',
                        width: '800px',
                        html: `
                            <div class="text-left">
                                <div class="grid grid-cols-2 gap-4">
                                    <div class="mb-4">
                                        <label class="block text-sm font-medium text-gray-700 mb-2">Full Name *</label>
                                        <input type="text" id="editCustomerName" value="${escapeHtml(customer.name)}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                    </div>
                                    <div class="mb-4">
                                        <label class="block text-sm font-medium text-gray-700 mb-2">Phone Number</label>
                                        <input type="text" id="editCustomerPhone" value="${escapeHtml(customer.phone || '')}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                    </div>
                                </div>
                                <div class="mb-4">
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Address</label>
                                    <textarea id="editCustomerAddress" rows="2" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30 resize-none">${escapeHtml(customer.address || '')}</textarea>
                                </div>
                                <div class="mb-4">
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Status</label>
                                    <select id="editCustomerStatus" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                        <option value="1" ${customer.is_active == 1 ? 'selected' : ''}>Active</option>
                                        <option value="0" ${customer.is_active == 0 ? 'selected' : ''}>Inactive</option>
                                    </select>
                                </div>
                            </div>
                        `,
                        showCancelButton: true,
                        confirmButtonText: 'Update Customer',
                        cancelButtonText: 'Cancel',
                        confirmButtonColor: '#2563eb',
                        cancelButtonColor: '#6b7280',
                        preConfirm: () => {
                            const name = document.getElementById('editCustomerName').value;
                            if (!name) {
                                Swal.showValidationMessage('Please enter customer name');
                                return false;
                            }
                            
                            return {
                                name: name,
                                phone: document.getElementById('editCustomerPhone').value,
                                address: document.getElementById('editCustomerAddress').value,
                                is_active: document.getElementById('editCustomerStatus').value
                            };
                        }
                    }).then((result) => {
                        if (result.isConfirmed) {
                            const updateData = new URLSearchParams();
                            updateData.append('action', 'edit_customer');
                            updateData.append('customer_id', customerId);
                            updateData.append('name', result.value.name);
                            updateData.append('phone', result.value.phone);
                            updateData.append('address', result.value.address);
                            updateData.append('is_active', result.value.is_active);
                            
                            fetch(window.location.href, {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/x-www-form-urlencoded',
                                    'X-Requested-With': 'XMLHttpRequest'
                                },
                                body: updateData.toString()
                            })
                            .then(response => response.json())
                            .then(data => {
                                if (data.success) {
                                    Swal.fire({
                                        icon: 'success',
                                        title: 'Customer Updated!',
                                        text: data.message,
                                        confirmButtonColor: '#2563eb'
                                    });
                                    refreshCustomerList();
                                } else {
                                    Swal.fire({
                                        icon: 'error',
                                        title: 'Error',
                                        text: data.message,
                                        confirmButtonColor: '#dc2626'
                                    });
                                }
                            });
                        }
                    });
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'Error',
                        text: 'Failed to load customer details',
                        confirmButtonColor: '#dc2626'
                    });
                }
            });
        }
        
        // View Customer Details
        function viewCustomerDetails(customerId) {
            const formData = new URLSearchParams();
            formData.append('action', 'get_customer_details');
            formData.append('customer_id', customerId);
            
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
                if (data.success && data.customer) {
                    const customer = data.customer;
                    let transactionsHtml = '';
                    
                    if (data.transactions && data.transactions.length > 0) {
                        transactionsHtml = `
                            <div class="mt-4">
                                <h4 class="text-sm font-semibold text-gray-700 mb-2">Recent Transactions</h4>
                                <div class="space-y-2">
                                    ${data.transactions.map(t => `
                                        <div class="flex justify-between items-center p-2 bg-gray-50 rounded-lg">
                                            <div>
                                                <p class="text-xs font-medium text-gray-800">${escapeHtml(t.transaction_id)}</p>
                                                <p class="text-xs text-gray-500">${new Date(t.created_at).toLocaleDateString()}</p>
                                            </div>
                                            <div class="text-right">
                                                <p class="text-xs font-medium text-gray-800">₱${formatNumber(t.total_amount)}</p>
                                                <p class="text-xs text-gray-500">${escapeHtml(t.payment_type)}</p>
                                            </div>
                                        </div>
                                    `).join('')}
                                </div>
                            </div>
                        `;
                    }
                    
                    Swal.fire({
                        title: 'Customer Details',
                        width: '600px',
                        html: `
                            <div class="text-left">
                                <div class="mb-4">
                                    <p class="text-sm font-medium text-gray-700">Customer ID:</p>
                                    <p class="text-sm text-gray-600">${customer.id}</p>
                                </div>
                                <div class="mb-4">
                                    <p class="text-sm font-medium text-gray-700">Name:</p>
                                    <p class="text-sm text-gray-600">${escapeHtml(customer.name)}</p>
                                </div>
                                <div class="mb-4">
                                    <p class="text-sm font-medium text-gray-700">Phone:</p>
                                    <p class="text-sm text-gray-600">${escapeHtml(customer.phone || 'N/A')}</p>
                                </div>
                                <div class="mb-4">
                                    <p class="text-sm font-medium text-gray-700">Address:</p>
                                    <p class="text-sm text-gray-600">${escapeHtml(customer.address || 'N/A')}</p>
                                </div>
                                <div class="mb-4">
                                    <p class="text-sm font-medium text-gray-700">Total Orders:</p>
                                    <p class="text-sm text-gray-600">${customer.total_orders || 0}</p>
                                </div>
                                <div class="mb-4">
                                    <p class="text-sm font-medium text-gray-700">Total Spent:</p>
                                    <p class="text-sm font-medium text-green-600">₱${formatNumber(customer.total_spent || 0)}</p>
                                </div>
                                <div class="mb-4">
                                    <p class="text-sm font-medium text-gray-700">Status:</p>
                                    <p class="text-sm ${customer.is_active ? 'text-green-600' : 'text-red-600'}">${customer.is_active ? 'Active' : 'Inactive'}</p>
                                </div>
                                ${transactionsHtml}
                            </div>
                        `,
                        confirmButtonText: 'Close',
                        confirmButtonColor: '#1877f2',
                        customClass: {
                            popup: 'rounded-2xl',
                            confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                        }
                    });
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'Error',
                        text: 'Failed to load customer details',
                        confirmButtonColor: '#dc2626'
                    });
                }
            });
        }
        
        // View Purchase History
        function viewPurchaseHistory(customerId) {
            const formData = new URLSearchParams();
            formData.append('action', 'get_purchase_history');
            formData.append('customer_id', customerId);
            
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
                if (data.success && data.history) {
                    let historyHtml = '';
                    
                    if (data.history.length > 0) {
                        historyHtml = `
                            <div class="space-y-3">
                                ${data.history.map(h => `
                                    <div class="flex items-center justify-between p-3 bg-gray-50 rounded-lg">
                                        <div class="flex-1">
                                            <p class="text-sm font-medium text-gray-800">${escapeHtml(h.transaction_id)}</p>
                                            <p class="text-xs text-gray-500">${new Date(h.created_at).toLocaleString()}</p>
                                            <p class="text-xs text-gray-600 mt-1">${escapeHtml(h.items || 'No items')}</p>
                                        </div>
                                        <div class="text-right">
                                            <p class="text-sm font-medium text-gray-800">₱${formatNumber(h.total_amount)}</p>
                                            <p class="text-xs text-gray-500">${escapeHtml(h.payment_type)}</p>
                                        </div>
                                    </div>
                                `).join('')}
                            </div>
                        `;
                    } else {
                        historyHtml = '<p class="text-center text-gray-500 py-4">No purchase history found</p>';
                    }
                    
                    Swal.fire({
                        title: 'Purchase History',
                        width: '600px',
                        html: historyHtml,
                        confirmButtonText: 'Close',
                        confirmButtonColor: '#16a34a',
                        customClass: {
                            popup: 'rounded-2xl',
                            confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                        }
                    });
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'Error',
                        text: 'Failed to load purchase history',
                        confirmButtonColor: '#dc2626'
                    });
                }
            });
        }
        
        // Event listeners
        document.getElementById('searchCustomer').addEventListener('input', filterCustomers);
        document.getElementById('customerBranch').addEventListener('change', filterCustomers);
    </script>
</body>
</html>