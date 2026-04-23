<?php
session_start();

// Check if user is logged in
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: ../index.php');
    exit();
}

// Branch data
$branches = [
    'main' => 'Main Branch',
    'branch_a' => 'Branch A',
    'branch_b' => 'Branch B',
    'branch_c' => 'Branch C',
    'branch_d' => 'Branch D',
];

// Sample customer data
$customers = [
    [
        'id' => 'CUST-001',
        'name' => 'John Doe',
        'email' => 'john.doe@email.com',
        'phone' => '09123456789',
        'branch' => 'Main Branch',
        'type' => 'Residential',
        'total_orders' => 45,
        'total_spent' => 12450,
        'status' => 'Active',
        'credit_status' => 'None',
        'credit_amount' => 0,
        'borrowed_cylinders' => 0,
    ],
    [
        'id' => 'CUST-002',
        'name' => 'Sarah Martinez',
        'email' => 'sarah.m@email.com',
        'phone' => '09123456790',
        'branch' => 'Branch C',
        'type' => 'Commercial',
        'total_orders' => 128,
        'total_spent' => 45890,
        'status' => 'Active',
        'credit_status' => 'Pending',
        'credit_amount' => 5000,
        'borrowed_cylinders' => 2,
    ],
    [
        'id' => 'CUST-003',
        'name' => 'Robert Johnson',
        'email' => 'r.johnson@email.com',
        'phone' => '09123456791',
        'branch' => 'Main Branch',
        'type' => 'VIP',
        'total_orders' => 256,
        'total_spent' => 89340,
        'status' => 'Active',
        'credit_status' => 'Approved',
        'credit_amount' => 15000,
        'borrowed_cylinders' => 5,
    ],
    [
        'id' => 'CUST-004',
        'name' => 'Emily Wilson',
        'email' => 'emily.w@email.com',
        'phone' => '09123456792',
        'branch' => 'Branch A',
        'type' => 'Residential',
        'total_orders' => 32,
        'total_spent' => 8760,
        'status' => 'Active',
        'credit_status' => 'None',
        'credit_amount' => 0,
        'borrowed_cylinders' => 1,
    ],
    [
        'id' => 'CUST-005',
        'name' => 'Michael Brown',
        'email' => 'm.brown@email.com',
        'phone' => '09123456793',
        'branch' => 'Branch B',
        'type' => 'Commercial',
        'total_orders' => 67,
        'total_spent' => 23450,
        'status' => 'Pending',
        'credit_status' => 'Pending',
        'credit_amount' => 8000,
        'borrowed_cylinders' => 0,
    ],
];

// Sample purchase history data
$purchaseHistory = [
    [
        'id' => 'ORD-001',
        'date' => '2024-01-15',
        'items' => '11kg LPG Cylinder x2',
        'amount' => 1700,
        'status' => 'Completed',
    ],
    [
        'id' => 'ORD-002',
        'date' => '2024-01-10',
        'items' => '22kg LPG Cylinder x1',
        'amount' => 1200,
        'status' => 'Completed',
    ],
    [
        'id' => 'ORD-003',
        'date' => '2024-01-05',
        'items' => 'Gas Regulator x1',
        'amount' => 450,
        'status' => 'Completed',
    ],
];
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
                    <div class="flex items-center gap-2">
                        <h2 class="text-xl font-bold text-gray-800">Customer Management</h2>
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

            <!-- Customer Content -->
            <main class="flex-1 overflow-y-auto p-6 bg-gray-50">
                <!-- Top Controls -->
                <div class="bg-white rounded-2xl p-6 shadow-sm mb-6 fade-in">
                    <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Select Branch</label>
                            <select id="customerBranch" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                <option value="">All Branches</option>
                                <?php foreach ($branches as $key => $name): ?>
                                    <option value="<?php echo $key; ?>"><?php echo $name; ?></option>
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
                            <button onclick="openAddCustomerModal()" class="w-full px-4 py-2.5 bg-green-600 text-white rounded-xl text-sm font-medium hover:bg-green-700 transition-colors">
                                + Add Customer
                            </button>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">&nbsp;</label>
                            <button onclick="openEditCustomerModal()" class="w-full px-4 py-2.5 bg-blue-600 text-white rounded-xl text-sm font-medium hover:bg-blue-700 transition-colors">
                                Edit Customer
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
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Type</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Branch</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Total Orders</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Total Spent</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Credit Status</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Borrowed</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php foreach ($customers as $customer): ?>
                                <tr class="hover:bg-gray-50 transition-colors">
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="flex items-center">
                                            <div class="w-10 h-10 bg-primary rounded-full flex items-center justify-center text-white font-semibold mr-3">
                                                <?php echo strtoupper(substr($customer['name'], 0, 1)) . strtoupper(substr($customer['name'], strpos($customer['name'], ' ') + 1, 1)); ?>
                                            </div>
                                            <div>
                                                <p class="text-sm font-medium text-gray-800"><?php echo $customer['name']; ?></p>
                                                <p class="text-xs text-gray-500"><?php echo $customer['email']; ?></p>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <?php if ($customer['type'] === 'Residential'): ?>
                                            <span class="px-3 py-1 text-xs font-medium bg-blue-100 text-blue-700 rounded-full">Residential</span>
                                        <?php elseif ($customer['type'] === 'Commercial'): ?>
                                            <span class="px-3 py-1 text-xs font-medium bg-purple-100 text-purple-700 rounded-full">Commercial</span>
                                        <?php else: ?>
                                            <span class="px-3 py-1 text-xs font-medium bg-yellow-100 text-yellow-700 rounded-full">VIP</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo $customer['branch']; ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo $customer['total_orders']; ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-800">₱<?php echo number_format($customer['total_spent']); ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <?php if ($customer['credit_status'] === 'Approved'): ?>
                                            <span class="px-3 py-1 text-xs font-medium bg-green-100 text-green-700 rounded-full">Approved</span>
                                        <?php elseif ($customer['credit_status'] === 'Pending'): ?>
                                            <span class="px-3 py-1 text-xs font-medium bg-yellow-100 text-yellow-700 rounded-full">Pending</span>
                                        <?php else: ?>
                                            <span class="px-3 py-1 text-xs font-medium bg-gray-100 text-gray-700 rounded-full">None</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-medium <?php echo $customer['borrowed_cylinders'] > 0 ? 'text-orange-600' : 'text-gray-600'; ?>">
                                        <?php echo $customer['borrowed_cylinders']; ?> cylinders
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <?php if ($customer['status'] === 'Active'): ?>
                                            <span class="px-3 py-1 text-xs font-medium bg-green-100 text-green-700 rounded-full">Active</span>
                                        <?php elseif ($customer['status'] === 'Pending'): ?>
                                            <span class="px-3 py-1 text-xs font-medium bg-yellow-100 text-yellow-700 rounded-full">Pending</span>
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
                                            <button onclick="manageCredit('<?php echo $customer['id']; ?>')" class="p-2 text-purple-600 hover:bg-purple-50 rounded-lg transition-colors" title="Manage Credit">
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"></path>
                                                </svg>
                                            </button>
                                            <button onclick="viewBorrowedCylinders('<?php echo $customer['id']; ?>')" class="p-2 text-orange-600 hover:bg-orange-50 rounded-lg transition-colors" title="Borrowed Cylinders">
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"></path>
                                                </svg>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Credit/Utang Management Section -->
                <div class="bg-white rounded-2xl shadow-sm mb-6 fade-in">
                    <div class="p-6 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="text-lg font-semibold text-gray-800">Credit / Utang Management</h3>
                        <span class="text-sm text-orange-600 font-medium">Pending Approvals: 2</span>
                    </div>
                    <div class="p-6">
                        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                            <div class="border border-yellow-200 rounded-xl p-4 bg-yellow-50">
                                <div class="flex items-center justify-between mb-2">
                                    <span class="text-sm font-medium text-yellow-800">Sarah Martinez</span>
                                    <span class="text-xs bg-yellow-200 text-yellow-700 px-2 py-1 rounded-full">Pending</span>
                                </div>
                                <p class="text-xs text-yellow-600">₱5,000 credit request</p>
                                <div class="flex items-center space-x-2 mt-3">
                                    <button onclick="approveCredit('CUST-002')" class="flex-1 px-3 py-1.5 bg-green-600 text-white text-xs font-medium rounded-lg hover:bg-green-700 transition-colors">
                                        Approve
                                    </button>
                                    <button onclick="rejectCredit('CUST-002')" class="flex-1 px-3 py-1.5 bg-red-600 text-white text-xs font-medium rounded-lg hover:bg-red-700 transition-colors">
                                        Reject
                                    </button>
                                </div>
                            </div>
                            <div class="border border-yellow-200 rounded-xl p-4 bg-yellow-50">
                                <div class="flex items-center justify-between mb-2">
                                    <span class="text-sm font-medium text-yellow-800">Michael Brown</span>
                                    <span class="text-xs bg-yellow-200 text-yellow-700 px-2 py-1 rounded-full">Pending</span>
                                </div>
                                <p class="text-xs text-yellow-600">₱8,000 credit request</p>
                                <div class="flex items-center space-x-2 mt-3">
                                    <button onclick="approveCredit('CUST-005')" class="flex-1 px-3 py-1.5 bg-green-600 text-white text-xs font-medium rounded-lg hover:bg-green-700 transition-colors">
                                        Approve
                                    </button>
                                    <button onclick="rejectCredit('CUST-005')" class="flex-1 px-3 py-1.5 bg-red-600 text-white text-xs font-medium rounded-lg hover:bg-red-700 transition-colors">
                                        Reject
                                    </button>
                                </div>
                            </div>
                            <div class="border border-green-200 rounded-xl p-4 bg-green-50">
                                <div class="flex items-center justify-between mb-2">
                                    <span class="text-sm font-medium text-green-800">Robert Johnson</span>
                                    <span class="text-xs bg-green-200 text-green-700 px-2 py-1 rounded-full">Approved</span>
                                </div>
                                <p class="text-xs text-green-600">₱15,000 credit limit</p>
                                <p class="text-xs text-green-500 mt-1">Remaining: ₱12,500</p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Borrowed Cylinders Section -->
                <div class="bg-white rounded-2xl shadow-sm fade-in">
                    <div class="p-6 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="text-lg font-semibold text-gray-800">Borrowed Cylinders</h3>
                        <span class="text-sm text-orange-600 font-medium">Total Borrowed: 8</span>
                    </div>
                    <div class="p-6">
                        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                            <div class="border border-orange-200 rounded-xl p-4 bg-orange-50">
                                <div class="flex items-center justify-between mb-2">
                                    <span class="text-sm font-medium text-orange-800">Sarah Martinez</span>
                                    <span class="text-xs bg-orange-200 text-orange-700 px-2 py-1 rounded-full">2 cylinders</span>
                                </div>
                                <p class="text-xs text-orange-600">11kg LPG Cylinder x2</p>
                                <p class="text-xs text-orange-500 mt-1">Borrowed: Jan 10, 2024</p>
                                <button onclick="returnCylinder('CUST-002')" class="mt-3 w-full px-3 py-1.5 bg-orange-600 text-white text-xs font-medium rounded-lg hover:bg-orange-700 transition-colors">
                                    Mark Returned
                                </button>
                            </div>
                            <div class="border border-orange-200 rounded-xl p-4 bg-orange-50">
                                <div class="flex items-center justify-between mb-2">
                                    <span class="text-sm font-medium text-orange-800">Robert Johnson</span>
                                    <span class="text-xs bg-orange-200 text-orange-700 px-2 py-1 rounded-full">5 cylinders</span>
                                </div>
                                <p class="text-xs text-orange-600">Mixed sizes (11kg, 22kg)</p>
                                <p class="text-xs text-orange-500 mt-1">Borrowed: Jan 5, 2024</p>
                                <button onclick="returnCylinder('CUST-003')" class="mt-3 w-full px-3 py-1.5 bg-orange-600 text-white text-xs font-medium rounded-lg hover:bg-orange-700 transition-colors">
                                    Mark Returned
                                </button>
                            </div>
                            <div class="border border-orange-200 rounded-xl p-4 bg-orange-50">
                                <div class="flex items-center justify-between mb-2">
                                    <span class="text-sm font-medium text-orange-800">Emily Wilson</span>
                                    <span class="text-xs bg-orange-200 text-orange-700 px-2 py-1 rounded-full">1 cylinder</span>
                                </div>
                                <p class="text-xs text-orange-600">11kg LPG Cylinder x1</p>
                                <p class="text-xs text-orange-500 mt-1">Borrowed: Jan 12, 2024</p>
                                <button onclick="returnCylinder('CUST-004')" class="mt-3 w-full px-3 py-1.5 bg-orange-600 text-white text-xs font-medium rounded-lg hover:bg-orange-700 transition-colors">
                                    Mark Returned
                                </button>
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

        // Add Customer Modal
        function openAddCustomerModal() {
            Swal.fire({
                title: 'Add New Customer',
                width: '800px',
                html: `
                    <div class="text-left">
                        <div class="grid grid-cols-2 gap-4">
                            <div class="mb-4">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Full Name</label>
                                <input type="text" id="customerName" placeholder="Enter full name" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                            </div>
                            <div class="mb-4">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Email</label>
                                <input type="email" id="customerEmail" placeholder="Enter email" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                            </div>
                            <div class="mb-4">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Phone Number</label>
                                <input type="text" id="customerPhone" placeholder="Enter phone number" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                            </div>
                            <div class="mb-4">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Branch</label>
                                <select id="customerBranchAdd" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                    <option value="">Select branch</option>
                                    <option value="main">Main Branch</option>
                                    <option value="branch_a">Branch A</option>
                                    <option value="branch_b">Branch B</option>
                                    <option value="branch_c">Branch C</option>
                                    <option value="branch_d">Branch D</option>
                                </select>
                            </div>
                            <div class="mb-4">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Customer Type</label>
                                <select id="customerType" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                    <option value="">Select type</option>
                                    <option value="residential">Residential</option>
                                    <option value="commercial">Commercial</option>
                                    <option value="vip">VIP</option>
                                </select>
                            </div>
                            <div class="mb-4">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Status</label>
                                <select id="customerStatus" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                    <option value="active">Active</option>
                                    <option value="pending">Pending</option>
                                    <option value="inactive">Inactive</option>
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
                    const email = document.getElementById('customerEmail').value;
                    const phone = document.getElementById('customerPhone').value;
                    const branch = document.getElementById('customerBranchAdd').value;
                    const type = document.getElementById('customerType').value;

                    if (!name || !email || !phone || !branch || !type) {
                        Swal.showValidationMessage('Please fill in all required fields');
                        return false;
                    }

                    return { name, email, phone, branch, type };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Customer Added!',
                        text: 'The customer has been added successfully.',
                        confirmButtonColor: '#16a34a',
                        customClass: {
                            popup: 'rounded-2xl',
                            confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                        }
                    });
                }
            });
        }

        // Edit Customer Modal
        function openEditCustomerModal() {
            Swal.fire({
                title: 'Edit Customer',
                html: `
                    <div class="text-left">
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Select Customer</label>
                            <select id="editCustomerSelect" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="">Select customer</option>
                                <option value="CUST-001">John Doe</option>
                                <option value="CUST-002">Sarah Martinez</option>
                                <option value="CUST-003">Robert Johnson</option>
                                <option value="CUST-004">Emily Wilson</option>
                                <option value="CUST-005">Michael Brown</option>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Full Name</label>
                            <input type="text" id="editCustomerName" placeholder="Enter full name" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Email</label>
                            <input type="email" id="editCustomerEmail" placeholder="Enter email" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Phone Number</label>
                            <input type="text" id="editCustomerPhone" placeholder="Enter phone number" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Status</label>
                            <select id="editCustomerStatus" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="active">Active</option>
                                <option value="pending">Pending</option>
                                <option value="inactive">Inactive</option>
                            </select>
                        </div>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Update Customer',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#2563eb',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                },
                preConfirm: () => {
                    const customer = document.getElementById('editCustomerSelect').value;
                    const name = document.getElementById('editCustomerName').value;
                    const email = document.getElementById('editCustomerEmail').value;
                    const phone = document.getElementById('editCustomerPhone').value;
                    const status = document.getElementById('editCustomerStatus').value;

                    if (!customer || !name || !email || !phone) {
                        Swal.showValidationMessage('Please fill in all required fields');
                        return false;
                    }

                    return { customer, name, email, phone, status };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Customer Updated!',
                        text: 'The customer has been updated successfully.',
                        confirmButtonColor: '#2563eb',
                        customClass: {
                            popup: 'rounded-2xl',
                            confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                        }
                    });
                }
            });
        }

        // View Customer Details
        function viewCustomerDetails(id) {
            Swal.fire({
                title: 'Customer Details',
                html: `
                    <div class="text-left">
                        <div class="mb-4">
                            <p class="text-sm font-medium text-gray-700">Customer ID:</p>
                            <p class="text-sm text-gray-600">${id}</p>
                        </div>
                        <div class="mb-4">
                            <p class="text-sm font-medium text-gray-700">Name:</p>
                            <p class="text-sm text-gray-600">John Doe</p>
                        </div>
                        <div class="mb-4">
                            <p class="text-sm font-medium text-gray-700">Email:</p>
                            <p class="text-sm text-gray-600">john.doe@email.com</p>
                        </div>
                        <div class="mb-4">
                            <p class="text-sm font-medium text-gray-700">Phone:</p>
                            <p class="text-sm text-gray-600">09123456789</p>
                        </div>
                    </div>
                `,
                confirmButtonText: 'Close',
                confirmButtonColor: '#1877f2',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                }
            });
        }

        // View Purchase History
        function viewPurchaseHistory(id) {
            Swal.fire({
                title: 'Purchase History',
                html: `
                    <div class="text-left">
                        <div class="space-y-3">
                            <div class="flex items-center justify-between p-3 bg-gray-50 rounded-lg">
                                <div>
                                    <p class="text-sm font-medium text-gray-800">ORD-001</p>
                                    <p class="text-xs text-gray-500">2024-01-15</p>
                                </div>
                                <div class="text-right">
                                    <p class="text-sm text-gray-600">11kg LPG Cylinder x2</p>
                                    <p class="text-xs font-medium text-gray-800">₱1,700</p>
                                </div>
                            </div>
                            <div class="flex items-center justify-between p-3 bg-gray-50 rounded-lg">
                                <div>
                                    <p class="text-sm font-medium text-gray-800">ORD-002</p>
                                    <p class="text-xs text-gray-500">2024-01-10</p>
                                </div>
                                <div class="text-right">
                                    <p class="text-sm text-gray-600">22kg LPG Cylinder x1</p>
                                    <p class="text-xs font-medium text-gray-800">₱1,200</p>
                                </div>
                            </div>
                            <div class="flex items-center justify-between p-3 bg-gray-50 rounded-lg">
                                <div>
                                    <p class="text-sm font-medium text-gray-800">ORD-003</p>
                                    <p class="text-xs text-gray-500">2024-01-05</p>
                                </div>
                                <div class="text-right">
                                    <p class="text-sm text-gray-600">Gas Regulator x1</p>
                                    <p class="text-xs font-medium text-gray-800">₱450</p>
                                </div>
                            </div>
                        </div>
                    </div>
                `,
                confirmButtonText: 'Close',
                confirmButtonColor: '#16a34a',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                }
            });
        }

        // Manage Credit
        function manageCredit(id) {
            Swal.fire({
                title: 'Manage Credit / Utang',
                html: `
                    <div class="text-left">
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Credit Status</label>
                            <select id="creditStatus" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="none">None</option>
                                <option value="pending">Pending</option>
                                <option value="approved">Approved</option>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Credit Limit (₱)</label>
                            <input type="number" id="creditLimit" placeholder="Enter credit limit" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Current Balance (₱)</label>
                            <input type="number" id="creditBalance" placeholder="Enter current balance" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Remarks</label>
                            <textarea id="creditRemarks" rows="2" placeholder="Optional remarks..." class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30 resize-none"></textarea>
                        </div>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Update Credit',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#9333ea',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                },
                preConfirm: () => {
                    const status = document.getElementById('creditStatus').value;
                    const limit = document.getElementById('creditLimit').value;
                    const balance = document.getElementById('creditBalance').value;

                    if (!status || !limit || !balance) {
                        Swal.showValidationMessage('Please fill in all required fields');
                        return false;
                    }

                    return { status, limit, balance };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Credit Updated!',
                        text: 'Credit information has been updated.',
                        confirmButtonColor: '#9333ea',
                        customClass: {
                            popup: 'rounded-2xl',
                            confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                        }
                    });
                }
            });
        }

        // View Borrowed Cylinders
        function viewBorrowedCylinders(id) {
            Swal.fire({
                title: 'Borrowed Cylinders',
                html: `
                    <div class="text-left">
                        <div class="space-y-3">
                            <div class="flex items-center justify-between p-3 bg-orange-50 rounded-lg border border-orange-200">
                                <div>
                                    <p class="text-sm font-medium text-orange-800">11kg LPG Cylinder</p>
                                    <p class="text-xs text-orange-600">Borrowed: Jan 10, 2024</p>
                                </div>
                                <span class="text-xs bg-orange-200 text-orange-700 px-2 py-1 rounded-full">Pending Return</span>
                            </div>
                            <div class="flex items-center justify-between p-3 bg-orange-50 rounded-lg border border-orange-200">
                                <div>
                                    <p class="text-sm font-medium text-orange-800">22kg LPG Cylinder</p>
                                    <p class="text-xs text-orange-600">Borrowed: Jan 5, 2024</p>
                                </div>
                                <span class="text-xs bg-orange-200 text-orange-700 px-2 py-1 rounded-full">Pending Return</span>
                            </div>
                        </div>
                    </div>
                `,
                confirmButtonText: 'Close',
                confirmButtonColor: '#ea580c',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                }
            });
        }

        // Approve Credit
        function approveCredit(id) {
            Swal.fire({
                title: 'Approve Credit',
                text: 'Are you sure you want to approve this credit request?',
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: 'Yes, Approve',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#16a34a',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Credit Approved!',
                        text: 'The credit request has been approved.',
                        confirmButtonColor: '#16a34a',
                        customClass: {
                            popup: 'rounded-2xl',
                            confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                        }
                    });
                }
            });
        }

        // Reject Credit
        function rejectCredit(id) {
            Swal.fire({
                title: 'Reject Credit',
                text: 'Are you sure you want to reject this credit request?',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Yes, Reject',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#dc2626',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Credit Rejected',
                        text: 'The credit request has been rejected.',
                        confirmButtonColor: '#dc2626',
                        customClass: {
                            popup: 'rounded-2xl',
                            confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                        }
                    });
                }
            });
        }

        // Return Cylinder
        function returnCylinder(id) {
            Swal.fire({
                title: 'Mark Cylinder Returned',
                text: 'Are you sure you want to mark this cylinder as returned?',
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: 'Yes, Mark Returned',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#ea580c',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Cylinder Returned!',
                        text: 'The cylinder has been marked as returned.',
                        confirmButtonColor: '#ea580c',
                        customClass: {
                            popup: 'rounded-2xl',
                            confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                        }
                    });
                }
            });
        }
    </script>
</body>
</html>
