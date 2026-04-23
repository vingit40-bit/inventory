<?php
session_start();

// Check if user is logged in and is cashier
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['user_role'] !== 'cashier') {
    header('Location: ../index.php');
    exit();
}

// Include database connection
require_once '../config/connect.php';

// Get current user and branch information
$current_user = $_SESSION['user_id'] ?? null;
$current_branch_id = $_SESSION['user_branch_id'] ?? null;
$branch_info = null;

if ($current_branch_id) {
    $branch_query = "SELECT branch_name, branch_code FROM branches WHERE id = ?";
    $branch_stmt = $conn->prepare($branch_query);
    $branch_stmt->bind_param("i", $current_branch_id);
    $branch_stmt->execute();
    $branch_result = $branch_stmt->get_result();
    $branch_info = $branch_result->fetch_assoc();
}

// Fetch products from database
function getProducts($conn, $branch_id = null) {
    $products = [];
    
    if ($branch_id) {
        // Get products with inventory for current branch
        $query = "SELECT p.*, ii.quantity as stock_quantity 
                  FROM products p 
                  LEFT JOIN inventory_items ii ON p.id = ii.product_id AND ii.branch_id = ? 
                  ORDER BY p.name";
        $stmt = $conn->prepare($query);
        $stmt->bind_param("i", $branch_id);
    } else {
        // Get all products
        $query = "SELECT p.*, p.stock_quantity as stock_quantity 
                  FROM products p 
                  ORDER BY p.name";
        $stmt = $conn->prepare($query);
    }
    
    $stmt->execute();
    $result = $stmt->get_result();
    
    while ($row = $result->fetch_assoc()) {
        $products[] = [
            'id' => (int)$row['id'],
            'name' => $row['name'],
            'price' => (float)$row['price'],
            'category' => strtolower(str_replace(' ', '_', $row['category'])),
            'stock' => (int)($row['stock_quantity'] ?? 0),
            'image' => $row['image'] ?? 'https://via.placeholder.com/150x150/3b82f6/ffffff?text=Product',
            'brand' => $row['brand'],
            'size' => $row['size'],
            'type' => $row['type']
        ];
    }
    
    return $products;
}

// Fetch customers from database
function getCustomers($conn) {
    $customers = [];
    // For now, return empty array since there's no customer table
    // In a real implementation, you would have a customers table
    // or add customers to the users table with a 'customer' role
    
    // Example query when customers table exists:
    // $query = "SELECT id, name, phone, email FROM customers ORDER BY name";
    // $result = $conn->query($query);
    // 
    // while ($row = $result->fetch_assoc()) {
    //     $customers[] = [
    //         'id' => $row['id'],
    //         'name' => $row['name'],
    //         'phone' => $row['phone'],
    //         'email' => $row['email']
    //     ];
    // }
    
    return $customers;
}

// Fetch active discounts from database
function getDiscounts($conn) {
    $discounts = [];
    $query = "SELECT id, discount_name, discount_type, discount_value, description, requires_id, id_type_required FROM discounts WHERE is_active = 1 ORDER BY discount_name";
    $result = $conn->query($query);
    
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $discounts[] = [
                'id' => $row['id'],
                'name' => $row['discount_name'],
                'type' => $row['discount_type'],
                'value' => (float)$row['discount_value'],
                'description' => $row['description'],
                'requires_id' => (bool)$row['requires_id'],
                'id_type_required' => $row['id_type_required']
            ];
        }
    }
    
    return $discounts;
}

// Get dynamic data
$products = getProducts($conn, $current_branch_id);
$customers = getCustomers($conn);
$discounts = getDiscounts($conn);

function generateTransactionId() {
    return 'TXN-' . date('Ymd') . '-' . str_pad((string) mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);
}

// Process transaction if submitted
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'complete_transaction') {
    // Clear any previous output
    ob_clean();
    
    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => ''];
    
    try {
        // Validate required data
        if (!isset($_POST['cart']) || empty($_POST['cart'])) {
            throw new Exception('Cart is empty');
        }
        
        $conn->begin_transaction();
        
        // Get transaction data
        $cart_data = json_decode($_POST['cart'] ?? '[]', true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception('Invalid cart data format');
        }
        
        $customer_id = !empty($_POST['customer_id']) && is_numeric($_POST['customer_id']) ? (int)$_POST['customer_id'] : null;
        $customer_name = trim($_POST['customer_name'] ?? '');
        if ($customer_id === null && $customer_name === '') {
            throw new Exception('Please select a customer or choose Walk-in Customer');
        }
        $subtotal = floatval($_POST['subtotal'] ?? 0);
        $discount_amount = floatval($_POST['discount_amount'] ?? 0);
        $total_amount = floatval($_POST['total_amount'] ?? 0);
        $payment_type = $_POST['payment_type'] ?? 'cash';
        $payment_details = json_decode($_POST['payment_details'] ?? '{}', true);
        if (!is_array($payment_details)) {
            $payment_details = [];
        }
        $order_notes = $_POST['order_notes'] ?? '';
        $discount_reason = $_POST['discount_reason'] ?? '';
        
        // Generate transaction ID
        $transaction_id = generateTransactionId();
        
        // Handle file uploads
        $payment_proof_path = null;
        $discount_id_path = null;
        
        // Upload payment proof
        if (isset($_FILES['payment_proof']) && $_FILES['payment_proof']['error'] === UPLOAD_ERR_OK) {
            $upload_dir = '../assets/uploads/paymentproof/';
            $saved_path_prefix = '../assets/uploads/paymentproof/';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }
            
            $file_extension = pathinfo($_FILES['payment_proof']['name'], PATHINFO_EXTENSION);
            $allowed_extensions = ['jpg', 'jpeg', 'png', 'pdf'];
            
            if (in_array(strtolower($file_extension), $allowed_extensions)) {
                $file_name = 'payment_' . $transaction_id . '_' . time() . '.' . $file_extension;
                $file_path = $upload_dir . $file_name;
                
                if (move_uploaded_file($_FILES['payment_proof']['tmp_name'], $file_path)) {
                    $payment_proof_path = $saved_path_prefix . $file_name;
                }
            }
        }
        
        // Upload discount ID
        if (isset($_FILES['discount_id']) && $_FILES['discount_id']['error'] === UPLOAD_ERR_OK) {
            $upload_dir = '../assets/uploads/discount_ids/';
            $saved_path_prefix = '../assets/uploads/discount_ids/';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }
            
            $file_extension = pathinfo($_FILES['discount_id']['name'], PATHINFO_EXTENSION);
            $allowed_extensions = ['jpg', 'jpeg', 'png', 'pdf'];
            
            if (in_array(strtolower($file_extension), $allowed_extensions)) {
                $file_name = 'discount_' . $transaction_id . '_' . time() . '.' . $file_extension;
                $file_path = $upload_dir . $file_name;
                
                if (move_uploaded_file($_FILES['discount_id']['tmp_name'], $file_path)) {
                    $discount_id_path = $saved_path_prefix . $file_name;
                }
            }
        }
        
        // Check if transactions table exists and has the correct structure
        $table_check = $conn->query("SHOW TABLES LIKE 'transactions'");
        if ($table_check->num_rows === 0) {
            // Create transactions table if it doesn't exist
            $create_table = "CREATE TABLE IF NOT EXISTS transactions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                transaction_id VARCHAR(50) UNIQUE NOT NULL,
                customer_id INT NULL,
                customer_name VARCHAR(255),
                subtotal DECIMAL(10,2) DEFAULT 0,
                discount_amount DECIMAL(10,2) DEFAULT 0,
                total_amount DECIMAL(10,2) DEFAULT 0,
                payment_type VARCHAR(50),
                payment_details TEXT,
                order_notes TEXT,
                discount_reason VARCHAR(255),
                branch_id INT,
                created_by INT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )";
            $conn->query($create_table);
        }
        
        // Insert transaction record
        $trans_query = "INSERT INTO transactions (transaction_id, customer_id, customer_name, subtotal, discount_amount, total_amount, payment_type, payment_details, order_notes, discount_reason, payment_proof_path, discount_id_path, branch_id, created_by, created_at) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";
        $trans_stmt = $conn->prepare($trans_query);
        $payment_details_json = json_encode($payment_details);
        $trans_stmt->bind_param("sisdddssssssii", $transaction_id, $customer_id, $customer_name, $subtotal, $discount_amount, $total_amount, $payment_type, $payment_details_json, $order_notes, $discount_reason, $payment_proof_path, $discount_id_path, $current_branch_id, $current_user);
        $trans_stmt->execute();
        $transaction_db_id = $conn->insert_id;
        
        // Check if transaction_items table exists
        $table_check = $conn->query("SHOW TABLES LIKE 'transaction_items'");
        if ($table_check->num_rows === 0) {
            $create_table = "CREATE TABLE IF NOT EXISTS transaction_items (
                id INT AUTO_INCREMENT PRIMARY KEY,
                transaction_id INT NOT NULL,
                product_id INT NOT NULL,
                quantity INT NOT NULL,
                price DECIMAL(10,2) NOT NULL,
                subtotal DECIMAL(10,2) NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )";
            $conn->query($create_table);
        }
        
        // Insert transaction items and update inventory
        foreach ($cart_data as $item) {
            $product_id = (int)$item['id'];
            $quantity = (int)$item['quantity'];
            $price = (float)$item['price'];
            
            // Insert transaction item
            $item_query = "INSERT INTO transaction_items (transaction_id, product_id, quantity, price, subtotal) VALUES (?, ?, ?, ?, ?)";
            $item_stmt = $conn->prepare($item_query);
            $item_subtotal = $price * $quantity;
            $item_stmt->bind_param("iiddd", $transaction_db_id, $product_id, $quantity, $price, $item_subtotal);
            $item_stmt->execute();
            
            // Update inventory (stock out)
            if ($current_branch_id) {
                // Check if inventory_items table exists
                $table_check = $conn->query("SHOW TABLES LIKE 'inventory_items'");
                if ($table_check->num_rows > 0) {
                    $update_inv_query = "UPDATE inventory_items SET quantity = quantity - ? WHERE product_id = ? AND branch_id = ?";
                    $update_stmt = $conn->prepare($update_inv_query);
                    $update_stmt->bind_param("iii", $quantity, $product_id, $current_branch_id);
                    $update_stmt->execute();
                }
                
                // Check if stock_movements table exists
                $table_check = $conn->query("SHOW TABLES LIKE 'stock_movements'");
                if ($table_check->num_rows > 0) {
                    // Add stock movement record
                    $movement_query = "INSERT INTO stock_movements (action_type, product_id, source_branch_id, quantity, remarks, user_id, user_name, created_at) 
                                      VALUES ('Stock Out', ?, ?, ?, ?, ?, ?, NOW())";
                    $movement_stmt = $conn->prepare($movement_query);
                    $user_name = ($_SESSION['user_first_name'] ?? '') . ' ' . ($_SESSION['user_last_name'] ?? '');
                    $movement_remarks = "POS Transaction #{$transaction_id}";
                    $movement_stmt->bind_param("siisis", $product_id, $current_branch_id, $quantity, $movement_remarks, $current_user, $user_name);
                    $movement_stmt->execute();
                }
            }
        }
        
        $conn->commit();
        $response['success'] = true;
        $response['message'] = 'Transaction completed successfully!';
        $response['transaction_id'] = $transaction_id;
        
    } catch (Exception $e) {
        $conn->rollback();
        $response['message'] = 'Error processing transaction: ' . $e->getMessage();
    }
    
    echo json_encode($response);
    exit();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tin&mig - POS System</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        poppins: ['Poppins', 'sans-serif'],
                    },
                    colors: {
                        primary: {
                            50: '#eff6ff',
                            100: '#dbeafe',
                            200: '#bfdbfe',
                            300: '#93c5fd',
                            400: '#60a5fa',
                            500: '#3b82f6',
                            600: '#2563eb',
                            700: '#1d4ed8',
                            800: '#1e40af',
                            900: '#1e3a8a',
                        }
                    }
                }
            }
        }
    </script>
    <style>
        * {
            font-family: 'Poppins', sans-serif;
        }
        body {
            font-size: 90%;
        }
        .scrollbar-thin::-webkit-scrollbar {
            width: 6px;
        }
        .scrollbar-thin::-webkit-scrollbar-track {
            background: #f1f5f9;
            border-radius: 3px;
        }
        .scrollbar-thin::-webkit-scrollbar-thumb {
            background: #cbd5e1;
            border-radius: 3px;
        }
        .scrollbar-thin::-webkit-scrollbar-thumb:hover {
            background: #94a3b8;
        }
        /* Mobile Cart Bottom Sheet */
        .cart-bottom-sheet {
            transform: translateY(100%);
            transition: transform 0.3s ease-in-out;
        }
        @media (min-width: 1024px) {
            .cart-bottom-sheet {
                transform: translateY(0);
            }
        }
        .cart-bottom-sheet.open {
            transform: translateY(0);
        }
        .cart-overlay {
            opacity: 0;
            visibility: hidden;
            transition: opacity 0.3s ease-in-out, visibility 0.3s ease-in-out;
        }
        .cart-overlay.open {
            opacity: 1;
            visibility: visible;
        }
        /* Sidebar */
        .sidebar {
            transform: translateX(-100%);
            transition: transform 0.3s ease-in-out;
        }
        .sidebar.open {
            transform: translateX(0);
        }
        .sidebar-overlay {
            opacity: 0;
            visibility: hidden;
            transition: opacity 0.3s ease-in-out, visibility 0.3s ease-in-out;
        }
        .sidebar-overlay.open {
            opacity: 1;
            visibility: visible;
        }
        /* Receipt Modal */
        .receipt-modal {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0,0,0,0.5);
            display: flex;
            align-items: center;
            justify-content: center;
            z-index: 1000;
            padding: 20px;
        }
        .receipt-container {
            background: white;
            max-width: 80mm;
            width: 100%;
            max-height: 90vh;
            overflow-y: auto;
            border-radius: 8px;
            padding: 16px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.3);
            font-family: 'Courier New', monospace;
            font-size: 12px;
        }
        .receipt-header {
            text-align: center;
            border-bottom: 1px dashed #000;
            padding-bottom: 8px;
            margin-bottom: 8px;
        }
        .receipt-header h2 {
            font-size: 18px;
            font-weight: bold;
            margin-bottom: 2px;
            color: #000;
        }
        .receipt-header p {
            color: #000;
            font-size: 11px;
        }
        .receipt-order {
            font-weight: bold;
            color: #000 !important;
            margin-top: 4px;
        }
        .receipt-date {
            font-size: 10px !important;
            margin-top: 2px;
        }
        .receipt-customer {
            margin-bottom: 8px;
            font-size: 11px;
        }
        .receipt-items {
            border-bottom: 1px dashed #000;
            padding-bottom: 8px;
            margin-bottom: 8px;
        }
        .receipt-item {
            display: flex;
            justify-content: space-between;
            margin-bottom: 4px;
            font-size: 11px;
        }
        .item-name {
            flex: 1;
            color: #000;
        }
        .item-price {
            font-weight: normal;
            color: #000;
        }
        .receipt-totals {
            margin-bottom: 8px;
        }
        .total-line {
            display: flex;
            justify-content: space-between;
            margin-bottom: 4px;
            font-size: 11px;
        }
        .total-line.discount {
            color: #000;
        }
        .total-line.grand-total {
            font-size: 12px;
            border-top: 1px dashed #000;
            padding-top: 4px;
            margin-top: 4px;
            font-weight: bold;
        }
        .receipt-payment {
            background: #fff;
            padding: 8px;
            border-radius: 0;
            margin-bottom: 8px;
            font-size: 11px;
            border: 1px dashed #000;
        }
        .receipt-payment p {
            margin-bottom: 2px;
        }
        .receipt-footer {
            text-align: center;
            font-size: 10px;
            color: #000;
            border-top: 1px dashed #000;
            padding-top: 8px;
        }
        .receipt-actions {
            display: flex;
            gap: 12px;
            margin-top: 20px;
        }
        .receipt-actions button {
            flex: 1;
            padding: 12px 16px;
            border-radius: 8px;
            font-weight: 500;
            cursor: pointer;
            transition: all 0.2s;
            border: none;
        }
        .btn-close {
            background: #f3f4f6;
            color: #374151;
        }
        .btn-close:hover {
            background: #e5e7eb;
        }
        .btn-print {
            background: #2563eb;
            color: white;
        }
        .btn-print:hover {
            background: #1d4ed8;
        }
        @media print {
            @page {
                margin: 0;
                size: 80mm auto;
            }
            body * {
                visibility: hidden;
            }
            .receipt-modal, .receipt-modal * {
                visibility: visible;
            }
            .receipt-modal {
                position: absolute;
                left: 0;
                top: 0;
                width: 100%;
                background: white;
                padding: 0;
            }
            .receipt-container {
                box-shadow: none;
                max-height: none;
                margin: 0;
                padding: 8px;
                width: 80mm;
                font-family: 'Courier New', monospace;
                font-size: 12px;
            }
            .receipt-actions {
                display: none !important;
            }
        }
    </style>
</head>
<body class="bg-gray-100 min-h-screen overflow-x-hidden">
    <!-- Mobile Cart Overlay -->
    <div id="cartOverlay" class="cart-overlay fixed inset-0 bg-black/50 z-40 lg:hidden"></div>
    
    <!-- Sidebar Overlay -->
    <div id="sidebarOverlay" class="sidebar-overlay fixed inset-0 bg-black/50 z-50"></div>
    
    <?php $cashierNavActive = 'pos'; include '../includes/cashiersidebar.php'; ?>
    
    <!-- Main Container -->
    <div class="flex min-h-screen flex-col lg:h-screen lg:flex-row lg:overflow-hidden">
        
        <!-- LEFT SIDE - PRODUCT PANEL -->
        <div class="flex w-full min-h-0 flex-col bg-white lg:w-[70%]">
            
            <!-- Header -->
            <div class="border-b border-gray-200 bg-white p-3 lg:p-4">
                <div class="flex flex-wrap items-center justify-between gap-2 lg:flex-nowrap">
                    <div class="flex min-w-0 items-center gap-2 lg:gap-3">
                        <button id="menuToggle" class="p-2 hover:bg-gray-100 rounded-lg transition-all">
                            <svg class="w-6 h-6 text-gray-700" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path>
                            </svg>
                        </button>
                        <img src="../assets/logo/logo.png" alt="Tin&mig Logo" class="h-8 lg:h-10 w-auto">
                        <h1 class="truncate text-base font-bold text-gray-800 sm:text-lg lg:text-xl">POS System</h1>
                    </div>
                    <div class="ml-auto flex flex-wrap items-center justify-end gap-2 lg:gap-4">
                        <div class="flex flex-wrap items-center justify-end gap-2 sm:gap-3 lg:gap-4">
                            <div class="hidden text-xs text-gray-500 sm:block lg:text-sm">
                                <span class="font-medium">Branch:</span> <?php echo htmlspecialchars($branch_info['branch_name'] ?? 'Not Assigned'); ?>
                            </div>
                            <button id="logoutButton" class="flex items-center gap-1 whitespace-nowrap text-xs font-medium text-red-500 transition-colors hover:text-red-700 lg:text-sm">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"></path>
                                </svg>
                                Logout
                            </button>
                        </div>
                        <!-- Mobile Cart Toggle Button -->
                        <button id="mobileCartToggle" class="lg:hidden relative p-2 bg-primary-600 text-white rounded-xl shadow-md hover:bg-primary-700 transition-all">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z"></path>
                            </svg>
                            <span id="mobileCartCount" class="absolute -top-1 -right-1 bg-red-500 text-white text-xs font-bold w-5 h-5 rounded-full flex items-center justify-center">0</span>
                        </button>
                    </div>
                </div>
            </div>

            <!-- Search Bar -->
            <div class="p-3 lg:p-4 bg-white border-b border-gray-200">
                <div class="relative">
                    <input type="text" id="searchInput" placeholder="Search products..." 
                        class="w-full pl-9 pr-4 py-2.5 lg:py-3 border border-gray-300 rounded-2xl focus:outline-none focus:ring-2 focus:ring-primary-500 focus:border-transparent text-sm">
                    <svg class="absolute left-3 top-1/2 transform -translate-y-1/2 w-4 h-4 lg:w-5 lg:h-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                    </svg>
                </div>
            </div>

            <!-- Category Filters -->
            <div class="p-3 lg:p-4 bg-white border-b border-gray-200">
                <div class="flex gap-2 flex-wrap overflow-x-auto pb-1 lg:pb-0">
                    <button class="category-btn active px-3 py-1.5 lg:px-4 lg:py-2 rounded-xl text-xs lg:text-sm font-medium transition-all bg-primary-600 text-white whitespace-nowrap" data-category="all">
                        All Products
                    </button>
                    <?php
                    // Get unique categories from products
                    $categories = [];
                    foreach ($products as $product) {
                        $category_name = ucwords(str_replace('_', ' ', $product['category']));
                        $categories[$product['category']] = $category_name;
                    }
                    foreach ($categories as $category_key => $category_name):
                    ?>
                        <button class="category-btn px-3 py-1.5 lg:px-4 lg:py-2 rounded-xl text-xs lg:text-sm font-medium transition-all bg-gray-100 text-gray-700 hover:bg-gray-200 whitespace-nowrap" data-category="<?php echo htmlspecialchars($category_key); ?>">
                            <?php echo htmlspecialchars($category_name); ?>
                        </button>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Product Grid -->
            <div class="flex-1 overflow-y-auto bg-gray-50 p-3 scrollbar-thin lg:p-4">
                <div id="productGrid" class="grid grid-cols-2 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-3 lg:gap-4">
                    <!-- Products will be dynamically loaded here -->
                </div>
            </div>
        </div>

        <!-- RIGHT SIDE - CART PANEL -->
        <div id="cartPanel" class="cart-bottom-sheet fixed bottom-0 left-0 right-0 z-50 flex max-h-[88dvh] min-h-0 flex-col overflow-hidden rounded-t-3xl border-t border-gray-200 bg-white shadow-2xl lg:relative lg:bottom-auto lg:left-auto lg:right-auto lg:z-auto lg:h-full lg:max-h-none lg:w-[30%] lg:rounded-none lg:border-l lg:shadow-lg">
            
            <!-- Cart Header -->
            <div class="shrink-0 p-3 lg:p-4 border-b border-gray-200 bg-primary-600 text-white rounded-t-3xl lg:rounded-none">
                <div class="flex items-center justify-between">
                    <h2 class="text-base lg:text-lg font-semibold flex items-center gap-2">
                        <svg class="w-4 h-4 lg:w-5 lg:h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z"></path>
                        </svg>
                        Shopping Cart
                    </h2>
                    <div class="flex items-center gap-3">
                        <span id="cartCount" class="bg-white text-primary-600 text-xs font-bold px-2 py-1 rounded-full">0</span>
                        <!-- Mobile Close Button -->
                        <button id="closeCart" class="lg:hidden p-1 hover:bg-primary-700 rounded-lg transition-all">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                            </svg>
                        </button>
                    </div>
                </div>
            </div>

            <!-- Customer Selection -->
            <div class="shrink-0 px-3 lg:px-4 py-2 border-b border-gray-200 bg-gray-50">
                <label class="block text-xs font-medium text-gray-700 mb-1">Customer</label>
                <div class="relative">
                    <select id="customerSelect" class="w-full px-3 py-2 pr-10 border border-gray-300 rounded-xl text-xs lg:text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 appearance-none bg-white">
                        <option value="">Select Customer</option>
                        <option value="new">+ Add New Customer</option>
                        <option value="walkin">Walk-in Customer</option>
                        <?php foreach ($customers as $customer): ?>
                            <option value="<?php echo htmlspecialchars($customer['id']); ?>" data-name="<?php echo htmlspecialchars($customer['name']); ?>" data-phone="<?php echo htmlspecialchars($customer['phone'] ?? ''); ?>">
                                <?php echo htmlspecialchars($customer['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <span class="absolute right-3 top-1/2 transform -translate-y-1/2 text-gray-400 pointer-events-none">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                        </svg>
                    </span>
                </div>
            </div>

            <!-- Cart Items -->
            <div class="min-h-[150px] flex-1 overflow-y-auto p-3 scrollbar-thin lg:p-4">
                <div id="cartItems" class="space-y-3">
                    <!-- Cart items will be dynamically loaded here -->
                    <div class="text-center text-gray-400 py-8">
                        <svg class="w-16 h-16 mx-auto mb-3 text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z"></path>
                        </svg>
                        <p class="text-sm">Your cart is empty</p>
                    </div>
                </div>
            </div>

            <!-- Payment Summary -->
            <div class="max-h-[40vh] shrink-0 overflow-y-auto rounded-b-3xl border-t border-gray-200 bg-gray-50 p-3 lg:max-h-[45vh] lg:rounded-none lg:p-4">
                <div class="space-y-3 mb-4">
                    <div class="flex justify-between text-xs lg:text-sm">
                        <span class="text-gray-600">Subtotal</span>
                        <span id="subtotal" class="font-medium">₱0.00</span>
                    </div>
                    
                    <!-- Discount Section -->
                    <div class="bg-white p-3 rounded-xl border border-gray-200">
                        <div class="flex items-center gap-2 mb-2">
                            <input type="checkbox" id="enableDiscount" class="w-4 h-4 text-primary-600 rounded">
                            <label for="enableDiscount" class="text-xs lg:text-sm font-medium text-gray-700">Apply Discount</label>
                        </div>
                        <div id="discountSection" class="hidden space-y-2">
                            <!-- Select Discount from Admin-defined -->
                            <select id="discountSelect" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-xs lg:text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 bg-white">
                                <option value="">Select Discount Type</option>
                                <option value="custom">Custom Discount</option>
                                <?php foreach ($discounts as $discount): ?>
                                <option value="<?php echo $discount['id']; ?>" 
                                        data-type="<?php echo $discount['type']; ?>"
                                        data-value="<?php echo $discount['value']; ?>"
                                        data-requires-id="<?php echo $discount['requires_id'] ? '1' : '0'; ?>"
                                        data-id-type="<?php echo $discount['id_type_required']; ?>">
                                    <?php echo htmlspecialchars($discount['name']); ?> 
                                    (<?php echo $discount['type'] == 'percentage' ? $discount['value'] . '%' : '₱' . number_format($discount['value'], 2); ?>)
                                    <?php echo $discount['requires_id'] ? '- Requires ' . $discount['id_type_required'] . ' ID' : ''; ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                            
                            <!-- Custom Discount Input (shown when Custom is selected) -->
                            <div id="customDiscountInput" class="hidden space-y-2">
                                <div class="flex gap-2">
                                    <button type="button" class="discount-type-btn active flex-1 py-1 px-2 text-xs rounded-lg bg-primary-100 text-primary-700 font-medium" data-type="percentage">%</button>
                                    <button type="button" class="discount-type-btn flex-1 py-1 px-2 text-xs rounded-lg bg-gray-100 text-gray-600 font-medium" data-type="fixed">₱</button>
                                </div>
                                <div class="relative">
                                    <input type="number" id="customDiscountValue" placeholder="Discount Amount" min="0" step="0.01"
                                        class="w-full pl-8 pr-4 py-2 border border-gray-300 rounded-xl text-xs lg:text-sm focus:outline-none focus:ring-2 focus:ring-primary-500">
                                    <span class="absolute left-3 top-1/2 transform -translate-y-1/2 text-gray-400 text-xs" id="customDiscountPrefix">%</span>
                                </div>
                            </div>
                            
                            <!-- Discount Details (Reason & ID Upload) -->
                            <input type="text" id="discountReason" placeholder="Reason / Remarks (optional)" 
                                class="w-full px-3 py-2 border border-gray-300 rounded-xl text-xs lg:text-sm focus:outline-none focus:ring-2 focus:ring-primary-500">
                            
                            <!-- ID Upload (shown when required) -->
                            <div id="idUploadSection" class="hidden pt-1">
                                <label class="block text-xs font-medium text-gray-600 mb-1" id="idUploadLabel">Upload ID</label>
                                <input type="file" id="discountIdUpload" accept="image/*" 
                                    class="w-full text-xs text-gray-500 file:mr-2 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-medium file:bg-blue-50 file:text-blue-700 hover:file:bg-blue-100">
                            </div>
                        </div>
                    </div>
                    
                    <div class="flex justify-between text-xs lg:text-sm text-green-600">
                        <span>Discount</span>
                        <span id="discountAmount">-₱0.00</span>
                    </div>
                    
                    <div class="flex justify-between text-base lg:text-lg font-bold text-gray-800 pt-2 border-t border-gray-200">
                        <span>Total</span>
                        <span id="totalAmount" class="text-primary-600">₱0.00</span>
                    </div>
                </div>

                <!-- Payment Methods -->
                <div class="space-y-3 mb-3 lg:mb-4">
                    <label class="block text-xs font-medium text-gray-700">Payment Method</label>
                    
                    <!-- Payment Type Buttons -->
                    <div class="grid grid-cols-2 gap-2">
                        <button type="button" class="payment-type-btn active px-3 py-2 rounded-xl text-xs font-medium transition-all bg-primary-600 text-white border-2 border-primary-600" data-type="cash">
                            Cash
                        </button>
                        <button type="button" class="payment-type-btn px-3 py-2 rounded-xl text-xs font-medium transition-all bg-white text-gray-700 border-2 border-gray-200 hover:border-primary-400" data-type="ewallet">
                            E-Wallet
                        </button>
                        <button type="button" class="payment-type-btn px-3 py-2 rounded-xl text-xs font-medium transition-all bg-white text-gray-700 border-2 border-gray-200 hover:border-primary-400" data-type="split">
                            Split Payment
                        </button>
                        <button type="button" class="payment-type-btn px-3 py-2 rounded-xl text-xs font-medium transition-all bg-white text-gray-700 border-2 border-gray-200 hover:border-primary-400" data-type="credit">
                            Credit / Utang
                        </button>
                    </div>

                    <!-- Cash Payment Input -->
                    <div id="cashPaymentSection" class="payment-section">
                        <div class="relative">
                            <input type="number" id="cashPayment" placeholder="Enter cash amount" 
                                class="w-full pl-10 pr-4 py-2.5 border border-gray-300 rounded-xl text-xs lg:text-sm focus:outline-none focus:ring-2 focus:ring-primary-500">
                            <span class="absolute left-3 top-1/2 transform -translate-y-1/2 text-gray-400 text-xs lg:text-sm">₱</span>
                        </div>
                    </div>

                    <!-- E-Wallet Payment Input -->
                    <div id="ewalletPaymentSection" class="payment-section hidden">
                        <div class="space-y-2">
                            <select id="ewalletProvider" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-xs lg:text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 bg-white">
                                <option value="">Select E-Wallet</option>
                                <option value="gcash">GCash</option>
                                <option value="maya">Maya</option>
                                <option value="grabpay">GrabPay</option>
                                <option value="shopeepay">ShopeePay</option>
                            </select>
                            <div class="relative">
                                <input type="number" id="ewalletAmount" placeholder="Enter amount" 
                                    class="w-full pl-8 pr-4 py-2 border border-gray-300 rounded-xl text-xs lg:text-sm focus:outline-none focus:ring-2 focus:ring-primary-500">
                                <span class="absolute left-3 top-1/2 transform -translate-y-1/2 text-gray-400 text-xs">₱</span>
                            </div>
                            <input type="text" id="ewalletReference" placeholder="Reference Number (optional)" 
                                class="w-full px-3 py-2 border border-gray-300 rounded-xl text-xs lg:text-sm focus:outline-none focus:ring-2 focus:ring-primary-500">
                        </div>
                    </div>

                    <!-- Split Payment Input -->
                    <div id="splitPaymentSection" class="payment-section hidden">
                        <div class="space-y-2">
                            <div class="relative">
                                <input type="number" id="splitCash" placeholder="Cash Amount" 
                                    class="w-full pl-8 pr-4 py-2 border border-gray-300 rounded-xl text-xs lg:text-sm focus:outline-none focus:ring-2 focus:ring-primary-500">
                                <span class="absolute left-3 top-1/2 transform -translate-y-1/2 text-gray-400 text-xs">₱</span>
                            </div>
                            <div class="relative">
                                <input type="number" id="splitEwallet" placeholder="E-Wallet Amount" 
                                    class="w-full pl-8 pr-4 py-2 border border-gray-300 rounded-xl text-xs lg:text-sm focus:outline-none focus:ring-2 focus:ring-primary-500">
                                <span class="absolute left-3 top-1/2 transform -translate-y-1/2 text-gray-400 text-xs">₱</span>
                            </div>
                            <input type="text" id="splitEwalletRef" placeholder="E-Wallet Reference (optional)" 
                                class="w-full px-3 py-2 border border-gray-300 rounded-xl text-xs lg:text-sm focus:outline-none focus:ring-2 focus:ring-primary-500">
                        </div>
                    </div>

                    <!-- Credit / Utang Payment Input -->
                    <div id="creditPaymentSection" class="payment-section hidden">
                        <div class="space-y-2">
                            <div class="p-3 bg-amber-50 rounded-xl border border-amber-200">
                                <p class="text-xs text-amber-700 font-medium mb-2">Credit / Utang Payment</p>
                                <div class="relative mb-2">
                                    <input type="number" id="creditDownpayment" placeholder="Downpayment Amount (optional)" 
                                        class="w-full pl-8 pr-4 py-2 border border-gray-300 rounded-xl text-xs lg:text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 bg-white">
                                    <span class="absolute left-3 top-1/2 transform -translate-y-1/2 text-gray-400 text-xs">₱</span>
                                </div>
                                <input type="text" id="creditCustomerName" placeholder="Customer Name (for credit record)" 
                                    class="w-full px-3 py-2 border border-gray-300 rounded-xl text-xs lg:text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 bg-white mb-2">
                                <textarea id="creditNotes" placeholder="Credit notes / terms (optional)" rows="2"
                                    class="w-full px-3 py-2 border border-gray-300 rounded-xl text-xs lg:text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 resize-none bg-white"></textarea>
                            </div>
                            <div id="creditRemainingSection" class="hidden">
                                <div class="flex justify-between text-xs">
                                    <span class="text-gray-600">Remaining Balance:</span>
                                    <span id="creditRemaining" class="font-bold text-amber-600">₱0.00</span>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Notes -->
                    <textarea id="orderNotes" placeholder="Order notes (optional)" rows="2"
                        class="w-full px-3 py-2 border border-gray-300 rounded-xl text-xs lg:text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 resize-none"></textarea>
                </div>

                <!-- Extras Section -->
                <div class="space-y-2 mb-3 lg:mb-4 p-3 bg-gray-100 rounded-xl">
                    <label class="block text-xs font-medium text-gray-700">Extras</label>
                    <input type="text" id="paymentReference" placeholder="Payment Reference Number (optional)" 
                        class="w-full px-3 py-2 border border-gray-300 rounded-xl text-xs lg:text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 bg-white">
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1">Upload Proof (for E-Wallet)</label>
                        <input type="file" id="paymentProofUpload" accept="image/*" 
                            class="w-full text-xs text-gray-500 file:mr-2 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-medium file:bg-green-50 file:text-green-700 hover:file:bg-green-100">
                    </div>
                </div>

                <!-- Change Display -->
                <div id="changeSection" class="hidden mb-3 lg:mb-4 p-3 bg-green-50 rounded-xl border border-green-200">
                    <div class="flex justify-between text-xs lg:text-sm">
                        <span class="text-green-700 font-medium">Change</span>
                        <span id="changeAmount" class="text-green-700 font-bold">₱0.00</span>
                    </div>
                </div>

                <!-- Action Buttons -->
                <div class="space-y-2">
                    <button id="completeTransaction" class="w-full py-2.5 lg:py-3 bg-primary-600 hover:bg-primary-700 text-white font-semibold rounded-xl transition-all shadow-md hover:shadow-lg flex items-center justify-center gap-2 text-sm lg:text-base">
                        <svg class="w-4 h-4 lg:w-5 lg:h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                        </svg>
                        Complete Transaction
                    </button>
                </div>
            </div>
        </div>
    </div>

    <script>
        // Dynamic Product Data from Database
        const products = <?php echo json_encode($products); ?>;

        // Cart State
        let cart = [];
        let currentCategory = 'all';
        let discountType = 'percentage';
        let discountEnabled = false;

        // DOM Elements
        const productGrid = document.getElementById('productGrid');
        const cartItems = document.getElementById('cartItems');
        const cartCount = document.getElementById('cartCount');
        const subtotal = document.getElementById('subtotal');
        const discountAmount = document.getElementById('discountAmount');
        const totalAmount = document.getElementById('totalAmount');
        const searchInput = document.getElementById('searchInput');
        const categoryBtns = document.querySelectorAll('.category-btn');
        const enableDiscount = document.getElementById('enableDiscount');
        const discountSection = document.getElementById('discountSection');
        const discountTypeBtns = document.querySelectorAll('.discount-type-btn');
        const paymentTypeBtns = document.querySelectorAll('.payment-type-btn');
        const cashPayment = document.getElementById('cashPayment');
        const ewalletProvider = document.getElementById('ewalletProvider');
        const ewalletAmount = document.getElementById('ewalletAmount');
        const ewalletReference = document.getElementById('ewalletReference');
        const splitCash = document.getElementById('splitCash');
        const splitEwallet = document.getElementById('splitEwallet');
        const splitEwalletRef = document.getElementById('splitEwalletRef');
        const creditDownpayment = document.getElementById('creditDownpayment');
        const creditCustomerName = document.getElementById('creditCustomerName');
        const creditNotes = document.getElementById('creditNotes');
        const creditRemainingSection = document.getElementById('creditRemainingSection');
        const creditRemaining = document.getElementById('creditRemaining');
        const changeSection = document.getElementById('changeSection');
        const changeAmount = document.getElementById('changeAmount');
        const completeTransaction = document.getElementById('completeTransaction');
        const mobileCartToggle = document.getElementById('mobileCartToggle');
        const mobileCartCount = document.getElementById('mobileCartCount');
        const cartPanel = document.getElementById('cartPanel');
        const cartOverlay = document.getElementById('cartOverlay');
        const closeCart = document.getElementById('closeCart');
        const logoutButton = document.getElementById('logoutButton');
        const menuToggle = document.getElementById('menuToggle');
        const sidebar = document.getElementById('sidebar');
        const sidebarOverlay = document.getElementById('sidebarOverlay');
        const closeSidebar = document.getElementById('closeSidebar');
        const customerSelect = document.getElementById('customerSelect');
        const discountSelect = document.getElementById('discountSelect');
        const customDiscountInput = document.getElementById('customDiscountInput');
        const customDiscountValue = document.getElementById('customDiscountValue');
        const customDiscountPrefix = document.getElementById('customDiscountPrefix');
        const discountReason = document.getElementById('discountReason');
        const discountIdUpload = document.getElementById('discountIdUpload');
        const idUploadSection = document.getElementById('idUploadSection');
        const idUploadLabel = document.getElementById('idUploadLabel');
        const paymentReference = document.getElementById('paymentReference');
        const paymentProofUpload = document.getElementById('paymentProofUpload');
        const orderNotes = document.getElementById('orderNotes');

        function formatPeso(value) {
            return `₱${Number(value || 0).toLocaleString()}`;
        }

        function getCartTotal() {
            const subtotalValue = cart.reduce((sum, item) => sum + (item.price * item.quantity), 0);
            let discountValue = 0;

            if (discountEnabled && discountSelect.value) {
                if (discountSelect.value === 'custom') {
                    // Custom discount
                    if (customDiscountValue.value) {
                        const discount = parseFloat(customDiscountValue.value) || 0;
                        discountValue = customDiscountType === 'percentage'
                            ? (subtotalValue * discount) / 100
                            : discount;
                    }
                } else {
                    // Admin-defined discount
                    const selectedOption = discountSelect.options[discountSelect.selectedIndex];
                    const type = selectedOption.dataset.type;
                    const value = parseFloat(selectedOption.dataset.value) || 0;
                    discountValue = type === 'percentage'
                        ? (subtotalValue * value) / 100
                        : value;
                }
            }

            return {
                subtotalValue,
                discountValue,
                total: Math.max(0, subtotalValue - discountValue)
            };
        }

        function resetCheckoutForm() {
            cashPayment.value = '';
            ewalletProvider.value = '';
            ewalletAmount.value = '';
            ewalletReference.value = '';
            splitCash.value = '';
            splitEwallet.value = '';
            splitEwalletRef.value = '';
            creditDownpayment.value = '';
            creditCustomerName.value = '';
            creditNotes.value = '';
            orderNotes.value = '';
            discountReason.value = '';
            discountSelect.value = '';
            customDiscountValue.value = '';
            discountIdUpload.value = '';
            paymentReference.value = '';
            paymentProofUpload.value = '';
            enableDiscount.checked = false;
            discountEnabled = false;
            discountSection.classList.add('hidden');
            customDiscountInput.classList.add('hidden');
            idUploadSection.classList.add('hidden');
            customDiscountType = 'percentage';
            discountTypeBtns.forEach(btn => {
                const isDefaultType = btn.dataset.type === 'percentage';
                btn.classList.toggle('bg-primary-100', isDefaultType);
                btn.classList.toggle('text-primary-700', isDefaultType);
                btn.classList.toggle('bg-gray-100', !isDefaultType);
                btn.classList.toggle('text-gray-600', !isDefaultType);
            });
            customDiscountPrefix.textContent = '%';
            customerSelect.value = '';
            switchPaymentType('cash');
            updateTotals();
        }

        function generateReceiptContent(transactionId) {
            const { subtotalValue, discountValue, total } = getCartTotal();
            const paymentLabel = {
                cash: 'Cash',
                ewallet: `E-Wallet${ewalletProvider.value ? ` (${ewalletProvider.value})` : ''}`,
                split: 'Split Payment',
                credit: 'Credit / Utang'
            }[currentPaymentType] || 'Cash';
            const customerName = customerSelect.value === 'walkin'
                ? 'Walk-in Customer'
                : (customerSelect.value && customerSelect.value !== 'new' 
                    ? (customerSelect.options[customerSelect.selectedIndex]?.text || creditCustomerName.value || 'Not specified')
                    : (creditCustomerName.value || 'Not specified'));
            const paidAmount = currentPaymentType === 'cash'
                ? (parseFloat(cashPayment.value) || 0)
                : currentPaymentType === 'ewallet'
                    ? (parseFloat(ewalletAmount.value) || 0)
                    : currentPaymentType === 'split'
                        ? (parseFloat(splitCash.value) || 0) + (parseFloat(splitEwallet.value) || 0)
                        : (parseFloat(creditDownpayment.value) || 0);

            return `
                <div class="receipt-modal" id="receiptModal">
                    <div class="receipt-container">
                        <div class="receipt-header">
                            <h2>Tin&mig</h2>
                            <p>Point of Sale Receipt</p>
                            <p class="receipt-order">${transactionId}</p>
                            <p class="receipt-date">${new Date().toLocaleString()}</p>
                        </div>
                        <div class="receipt-customer"><strong>Customer:</strong> ${customerName}</div>
                        <div class="receipt-items">
                            ${cart.map(item => `
                                <div class="receipt-item">
                                    <span class="item-name">${item.name} x${item.quantity}</span>
                                    <span class="item-price">${formatPeso(item.price * item.quantity)}</span>
                                </div>
                            `).join('')}
                        </div>
                        <div class="receipt-totals">
                            <div class="total-line"><span>Subtotal</span><span>${formatPeso(subtotalValue)}</span></div>
                            <div class="total-line discount"><span>Discount</span><span>-${formatPeso(discountValue)}</span></div>
                            <div class="total-line grand-total"><strong>Total</strong><strong>${formatPeso(total)}</strong></div>
                        </div>
                        <div class="receipt-payment">
                            <p><strong>Payment Method:</strong> ${paymentLabel}</p>
                            <p><strong>Amount Paid:</strong> ${formatPeso(paidAmount)}</p>
                            ${currentPaymentType === 'credit' ? `<p><strong>Remaining Balance:</strong> ${formatPeso(Math.max(0, total - paidAmount))}</p>` : ''}
                            ${paymentReference.value ? `<p><strong>Reference:</strong> ${paymentReference.value}</p>` : ''}
                        </div>
                        <div class="receipt-footer">Thank you for your purchase.</div>
                        <div class="receipt-actions">
                            <button type="button" class="btn-close" onclick="window.closeReceipt()">Close</button>
                        </div>
                    </div>
                </div>
            `;
        }

        window.closeReceipt = function closeReceipt() {
            document.getElementById('receiptModal')?.remove();
        };

        // Dynamic Category Badge Colors and Labels
        const categoryColors = <?php 
        $colors = [];
        $labels = [];
        foreach ($categories as $category_key => $category_name) {
            // Assign colors dynamically
            $color_options = [
                'bg-blue-100 text-blue-700',
                'bg-green-100 text-green-700', 
                'bg-amber-100 text-amber-700',
                'bg-purple-100 text-purple-700',
                'bg-red-100 text-red-700',
                'bg-indigo-100 text-indigo-700'
            ];
            $colors[$category_key] = $color_options[array_rand($color_options)];
            $labels[$category_key] = $category_name;
        }
        echo json_encode($colors);
        ?>;
        
        const categoryLabels = <?php echo json_encode($labels); ?>;

        // Render Products
        function renderProducts(filter = 'all', search = '') {
            let filtered = products;
            
            if (filter !== 'all') {
                filtered = filtered.filter(p => p.category === filter);
            }
            
            if (search) {
                filtered = filtered.filter(p => 
                    p.name.toLowerCase().includes(search.toLowerCase())
                );
            }

            productGrid.innerHTML = filtered.map(product => {
                const isOutOfStock = product.stock === 0;
                const isLowStock = product.stock > 0 && product.stock <= 10;
                const stockClass = isOutOfStock ? 'bg-red-100 text-red-700' : isLowStock ? 'bg-amber-100 text-amber-700' : 'bg-green-100 text-green-700';
                const stockText = isOutOfStock ? 'Out of Stock' : `${product.stock} in stock`;
                
                return `
                <div class="bg-white rounded-2xl shadow-sm hover:shadow-md transition-all border border-gray-100 overflow-hidden group ${isOutOfStock ? 'opacity-60' : ''}">
                    <div class="relative">
                        <img src="${product.image}" alt="${product.name}" class="w-full h-28 object-cover ${isOutOfStock ? 'grayscale' : ''}">
                        <span class="absolute top-2 left-2 px-2 py-1 rounded-full text-xs font-medium ${categoryColors[product.category]}">
                            ${categoryLabels[product.category]}
                        </span>
                        ${isOutOfStock ? '<div class="absolute inset-0 bg-black/30 flex items-center justify-center"><span class="bg-red-600 text-white px-3 py-1 rounded-full text-xs font-bold">SOLD OUT</span></div>' : ''}
                    </div>
                    <div class="p-3">
                        <h3 class="font-semibold text-gray-800 text-sm mb-1 truncate">${product.name}</h3>
                        <p class="text-primary-600 font-bold text-lg">₱${product.price.toLocaleString()}</p>
                        <div class="flex items-center justify-between mt-2">
                            <span class="text-xs font-medium px-2 py-1 rounded-lg ${stockClass}">${stockText}</span>
                        </div>
                        <button onclick="addToCart(${product.id})" ${isOutOfStock ? 'disabled' : ''}
                            class="w-full mt-2 py-2 ${isOutOfStock ? 'bg-gray-100 text-gray-400 cursor-not-allowed' : 'bg-primary-50 hover:bg-primary-100 text-primary-600 group-hover:bg-primary-600 group-hover:text-white'} font-medium rounded-xl transition-all flex items-center justify-center gap-1">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path>
                            </svg>
                                ${isOutOfStock ? 'Unavailable' : 'Add'}
                        </button>
                    </div>
                </div>
                `;
            }).join('');
        }

        // Add to Cart
        window.addToCart = function(productId) {
            const product = products.find(p => p.id === productId);
            const existingItem = cart.find(item => item.id === productId);

            if (existingItem) {
                existingItem.quantity++;
            } else {
                cart.push({ ...product, quantity: 1 });
            }

            renderCart();
        };

        // Update Quantity
        window.updateQuantity = function(productId, change) {
            const item = cart.find(item => item.id === productId);
            if (item) {
                item.quantity += change;
                if (item.quantity <= 0) {
                    cart = cart.filter(i => i.id !== productId);
                }
            }
            renderCart();
        };

        // Remove from Cart
        window.removeFromCart = function(productId) {
            cart = cart.filter(item => item.id !== productId);
            renderCart();
        };

        // Render Cart
        function renderCart() {
            if (cart.length === 0) {
                cartItems.innerHTML = `
                    <div class="text-center text-gray-400 py-8">
                        <svg class="w-16 h-16 mx-auto mb-3 text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z"></path>
                        </svg>
                        <p class="text-sm">Your cart is empty</p>
                    </div>
                `;
                cartCount.textContent = '0';
                mobileCartCount.textContent = '0';
                updateTotals();
                return;
            }

            cartItems.innerHTML = cart.map(item => `
                <div class="bg-white p-3 rounded-xl border border-gray-200 shadow-sm">
                    <div class="flex justify-between items-start mb-2">
                        <h4 class="font-medium text-gray-800 text-sm flex-1">${item.name}</h4>
                        <button onclick="removeFromCart(${item.id})" class="text-red-400 hover:text-red-600 ml-2">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                            </svg>
                        </button>
                    </div>
                    <div class="flex justify-between items-center">
                        <div class="flex items-center gap-2">
                            <button onclick="updateQuantity(${item.id}, -1)" 
                                class="w-7 h-7 rounded-lg bg-gray-100 hover:bg-gray-200 flex items-center justify-center text-gray-600 font-medium transition-all">
                                -
                            </button>
                            <span class="w-8 text-center font-medium text-gray-800">${item.quantity}</span>
                            <button onclick="updateQuantity(${item.id}, 1)" 
                                class="w-7 h-7 rounded-lg bg-gray-100 hover:bg-gray-200 flex items-center justify-center text-gray-600 font-medium transition-all">
                                +
                            </button>
                        </div>
                        <div class="text-right">
                            <p class="text-xs text-gray-500">₱${item.price.toLocaleString()} each</p>
                            <p class="font-semibold text-primary-600">₱${(item.price * item.quantity).toLocaleString()}</p>
                        </div>
                    </div>
                </div>
            `).join('');

            const totalItems = cart.reduce((sum, item) => sum + item.quantity, 0);
            cartCount.textContent = totalItems;
            mobileCartCount.textContent = totalItems;
            updateTotals();
        }

        // Update Totals
        function updateTotals() {
            const { subtotalValue, discountValue, total } = getCartTotal();

            subtotal.textContent = formatPeso(subtotalValue);
            discountAmount.textContent = `-${formatPeso(discountValue)}`;
            totalAmount.textContent = formatPeso(total);

            calculateChange(total);
        }

        let currentPaymentType = 'cash';

        function switchPaymentType(type) {
            currentPaymentType = type;

            // Update button styles
            paymentTypeBtns.forEach(btn => {
                if (btn.dataset.type === type) {
                    btn.classList.remove('bg-white', 'text-gray-700', 'border-gray-200');
                    btn.classList.add('bg-primary-600', 'text-white', 'border-primary-600');
                } else {
                    btn.classList.remove('bg-primary-600', 'text-white', 'border-primary-600');
                    btn.classList.add('bg-white', 'text-gray-700', 'border-gray-200');
                }
            });

            // Show/hide payment sections
            document.getElementById('cashPaymentSection').classList.toggle('hidden', type !== 'cash');
            document.getElementById('ewalletPaymentSection').classList.toggle('hidden', type !== 'ewallet');
            document.getElementById('splitPaymentSection').classList.toggle('hidden', type !== 'split');
            document.getElementById('creditPaymentSection').classList.toggle('hidden', type !== 'credit');

            // Hide change section for credit payments
            if (type === 'credit') {
                changeSection.classList.add('hidden');
            } else {
                const { total } = getCartTotal();
                updateChange(total);
            }
        }

        function calculateChange(total) {
            updateChange(total);
        }

        function updateChange(total) {
            let totalPaid = 0;

            if (currentPaymentType === 'cash') {
                totalPaid = parseFloat(cashPayment.value) || 0;
            } else if (currentPaymentType === 'ewallet') {
                totalPaid = parseFloat(ewalletAmount.value) || 0;
            } else if (currentPaymentType === 'split') {
                totalPaid = (parseFloat(splitCash.value) || 0) + (parseFloat(splitEwallet.value) || 0);
            } else if (currentPaymentType === 'credit') {
                const downpayment = parseFloat(creditDownpayment.value) || 0;
                const remaining = Math.max(0, total - downpayment);
                creditRemaining.textContent = formatPeso(remaining);
                creditRemainingSection.classList.toggle('hidden', remaining <= 0);
                changeSection.classList.add('hidden');
                return;
            }

            if (totalPaid > 0) {
                changeSection.classList.remove('hidden');
                const change = Math.max(0, totalPaid - total);
                changeAmount.textContent = formatPeso(change);
            } else {
                changeSection.classList.add('hidden');
            }
        }

        // Event Listeners
        searchInput.addEventListener('input', (e) => {
            renderProducts(currentCategory, e.target.value);
        });

        categoryBtns.forEach(btn => {
            btn.addEventListener('click', () => {
                categoryBtns.forEach(b => {
                    b.classList.remove('bg-primary-600', 'text-white');
                    b.classList.add('bg-gray-100', 'text-gray-700');
                });
                btn.classList.remove('bg-gray-100', 'text-gray-700');
                btn.classList.add('bg-primary-600', 'text-white');
                currentCategory = btn.dataset.category;
                renderProducts(currentCategory, searchInput.value);
            });
        });

        enableDiscount.addEventListener('change', (e) => {
            discountEnabled = e.target.checked;
            discountSection.classList.toggle('hidden', !discountEnabled);
            if (!discountEnabled) {
                discountSelect.value = '';
                customDiscountInput.classList.add('hidden');
                idUploadSection.classList.add('hidden');
            }
            updateTotals();
        });

        // Handle discount selection
        let customDiscountType = 'percentage';
        
        discountSelect.addEventListener('change', (e) => {
            const value = e.target.value;
            customDiscountInput.classList.add('hidden');
            idUploadSection.classList.add('hidden');
            
            if (value === 'custom') {
                customDiscountInput.classList.remove('hidden');
            } else if (value) {
                const selectedOption = e.target.options[e.target.selectedIndex];
                const requiresId = selectedOption.dataset.requiresId === '1';
                const idType = selectedOption.dataset.idType;
                
                if (requiresId) {
                    idUploadSection.classList.remove('hidden');
                    idUploadLabel.textContent = `Upload ${idType} ID (Required)`;
                }
            }
            updateTotals();
        });
        
        // Handle custom discount type buttons
        document.querySelectorAll('#customDiscountInput .discount-type-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                document.querySelectorAll('#customDiscountInput .discount-type-btn').forEach(b => {
                    b.classList.remove('bg-primary-100', 'text-primary-700');
                    b.classList.add('bg-gray-100', 'text-gray-600');
                });
                btn.classList.remove('bg-gray-100', 'text-gray-600');
                btn.classList.add('bg-primary-100', 'text-primary-700');
                customDiscountType = btn.dataset.type;
                customDiscountPrefix.textContent = customDiscountType === 'percentage' ? '%' : '₱';
                updateTotals();
            });
        });
        
        customDiscountValue.addEventListener('input', updateTotals);

        // Customer Selection
        customerSelect?.addEventListener('change', (e) => {
            if (e.target.value === 'new') {
                // Show Add New Customer modal
                Swal.fire({
                    title: 'Add New Customer',
                    html: `
                        <div class="space-y-3 text-left">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Customer Name</label>
                                <input type="text" id="newCustomerName" class="w-full px-3 py-2 border border-gray-300 rounded-xl focus:outline-none focus:ring-2 focus:ring-primary-500" placeholder="Enter customer name">
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Phone Number</label>
                                <input type="tel" id="newCustomerPhone" class="w-full px-3 py-2 border border-gray-300 rounded-xl focus:outline-none focus:ring-2 focus:ring-primary-500" placeholder="Enter phone number">
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Email (Optional)</label>
                                <input type="email" id="newCustomerEmail" class="w-full px-3 py-2 border border-gray-300 rounded-xl focus:outline-none focus:ring-2 focus:ring-primary-500" placeholder="Enter email address">
                            </div>
                        </div>
                    `,
                    showCancelButton: true,
                    confirmButtonText: 'Add Customer',
                    cancelButtonText: 'Cancel',
                    confirmButtonColor: '#2563eb',
                    cancelButtonColor: '#6b7280',
                    customClass: {
                        popup: 'rounded-2xl',
                        confirmButton: 'rounded-xl px-6 py-2.5',
                        cancelButton: 'rounded-xl px-6 py-2.5'
                    },
                    preConfirm: () => {
                        const name = document.getElementById('newCustomerName').value.trim();
                        const phone = document.getElementById('newCustomerPhone').value.trim();
                        if (!name) {
                            Swal.showValidationMessage('Please enter customer name');
                            return false;
                        }
                        return { name, phone, email: document.getElementById('newCustomerEmail').value.trim() };
                    }
                }).then((result) => {
                    if (result.isConfirmed) {
                        // Add new customer option to dropdown
                        const newOption = document.createElement('option');
                        newOption.value = result.value.name;
                        newOption.textContent = result.value.name;
                        customerSelect.insertBefore(newOption, customerSelect.querySelector('option[value="new"]'));
                        customerSelect.value = result.value.name;
                        Swal.fire({
                            icon: 'success',
                            title: 'Customer Added!',
                            text: `${result.value.name} has been added.`,
                            confirmButtonColor: '#2563eb',
                            customClass: { popup: 'rounded-2xl' }
                        });
                    } else {
                        // Reset to empty if cancelled
                        customerSelect.value = '';
                    }
                });
            }
        });

        // Sidebar Toggle
        function toggleSidebar() {
            sidebar.classList.toggle('open');
            sidebarOverlay.classList.toggle('open');
        }

        menuToggle.addEventListener('click', toggleSidebar);
        closeSidebar.addEventListener('click', toggleSidebar);
        sidebarOverlay.addEventListener('click', toggleSidebar);

        // Payment type buttons
        paymentTypeBtns.forEach(btn => {
            btn.addEventListener('click', () => switchPaymentType(btn.dataset.type));
        });

        [cashPayment, ewalletAmount, splitCash, splitEwallet, creditDownpayment].forEach(input => {
            input.addEventListener('input', () => {
                const { total } = getCartTotal();
                updateChange(total);
            });
        });

        completeTransaction.addEventListener('click', () => {
            if (cart.length === 0) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Cart Empty',
                    text: 'Please add items to cart first.',
                    confirmButtonColor: '#2563eb'
                });
                return;
            }

            if (!customerSelect.value) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Customer Required',
                    text: 'Please select a customer or choose Walk-in Customer.',
                    confirmButtonColor: '#2563eb'
                });
                return;
            }

            // Validate payment
            const { total } = getCartTotal();
            let isValidPayment = false;
            let paymentDetails = {};

            if (currentPaymentType === 'cash') {
                const cashAmount = parseFloat(cashPayment.value) || 0;
                isValidPayment = cashAmount >= total;
                paymentDetails = { cash: cashAmount };
            } else if (currentPaymentType === 'ewallet') {
                const ewalletAmountVal = parseFloat(ewalletAmount.value) || 0;
                isValidPayment = ewalletAmountVal >= total;
                paymentDetails = { 
                    provider: ewalletProvider.value,
                    amount: ewalletAmountVal,
                    reference: ewalletReference.value
                };
            } else if (currentPaymentType === 'split') {
                const splitCashAmount = parseFloat(splitCash.value) || 0;
                const splitEwalletAmount = parseFloat(splitEwallet.value) || 0;
                const totalPaid = splitCashAmount + splitEwalletAmount;
                isValidPayment = totalPaid >= total;
                paymentDetails = { 
                    cash: splitCashAmount,
                    ewallet: splitEwalletAmount,
                    reference: splitEwalletRef.value
                };
            } else if (currentPaymentType === 'credit') {
                const downpayment = parseFloat(creditDownpayment.value) || 0;
                isValidPayment = true; // Credit is always valid
                paymentDetails = { 
                    downpayment: downpayment,
                    customer_name: creditCustomerName.value,
                    notes: creditNotes.value,
                    remaining_balance: Math.max(0, total - downpayment)
                };
            }

            if (!isValidPayment && currentPaymentType !== 'credit') {
                Swal.fire({
                    icon: 'warning',
                    title: 'Insufficient Payment',
                    text: 'Please enter a valid payment amount.',
                    confirmButtonColor: '#2563eb'
                });
                return;
            }

            // Show loading
            Swal.fire({
                title: 'Processing Transaction...',
                text: 'Please wait',
                allowOutsideClick: false,
                didOpen: () => {
                    Swal.showLoading();
                }
            });

            // Prepare transaction data with FormData for file uploads
            const formData = new FormData();
            formData.append('action', 'complete_transaction');
            formData.append('cart', JSON.stringify(cart));
            formData.append('customer_id', customerSelect.value && customerSelect.value !== 'new' && customerSelect.value !== 'walkin' ? customerSelect.value : '');
            formData.append('customer_name', customerSelect.value === 'walkin' ? 'Walk-in Customer' : (customerSelect.options[customerSelect.selectedIndex]?.text || creditCustomerName.value || ''));
            formData.append('subtotal', getCartTotal().subtotalValue);
            formData.append('discount_amount', getCartTotal().discountValue);
            formData.append('total_amount', total);
            formData.append('payment_type', currentPaymentType);
            formData.append('payment_details', JSON.stringify(paymentDetails));
            formData.append('order_notes', orderNotes.value);
            formData.append('discount_reason', discountReason.value);
            
            // Add file uploads
            if (paymentProofUpload.files[0]) {
                formData.append('payment_proof', paymentProofUpload.files[0]);
            }
            if (discountIdUpload.files[0]) {
                formData.append('discount_id', discountIdUpload.files[0]);
            }

            // Send to server
            fetch('', {
                method: 'POST',
                body: formData
            })
            .then(response => {
                // Check if response is OK
                if (!response.ok) {
                    throw new Error('Network response was not ok');
                }
                return response.text();
            })
            .then(text => {
                console.log('Raw response:', text);
                try {
                    return JSON.parse(text);
                } catch (e) {
                    console.error('JSON Parse Error:', e);
                    console.error('Response text:', text);
                    throw new Error('Invalid JSON response from server. Check console for details.');
                }
            })
            .then(data => {
                if (data.success) {
                    // Show receipt and print
                    document.body.insertAdjacentHTML('beforeend', generateReceiptContent(data.transaction_id));
                    
                    // Wait for print to complete before clearing cart
                    window.onafterprint = function() {
                        Swal.fire({
                            icon: 'success',
                            title: 'Transaction Completed!',
                            text: `${data.message}\nTransaction ID: ${data.transaction_id}`,
                            confirmButtonColor: '#2563eb'
                        });
                        cart = [];
                        renderCart();
                        resetCheckoutForm();
                        window.onafterprint = null;
                        document.getElementById('receiptModal')?.remove();
                    };
                    
                    setTimeout(() => {
                        window.print();
                    }, 1000);
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'Transaction Failed',
                        text: data.message,
                        confirmButtonColor: '#2563eb'
                    });
                }
            })
            .catch(error => {
                console.error('Error:', error);
                Swal.fire({
                    icon: 'error',
                    title: 'Error',
                    text: error.message || 'An error occurred while processing the transaction.',
                    confirmButtonColor: '#2563eb'
                });
            });
        });

        // Mobile Cart Toggle Functions
        function openCart() {
            cartPanel.classList.add('open');
            cartOverlay.classList.add('open');
            document.body.style.overflow = 'hidden';
        }

        function closeCartPanel() {
            cartPanel.classList.remove('open');
            cartOverlay.classList.remove('open');
            document.body.style.overflow = '';
        }

        mobileCartToggle.addEventListener('click', openCart);
        closeCart.addEventListener('click', closeCartPanel);
        cartOverlay.addEventListener('click', closeCartPanel);

        logoutButton.addEventListener('click', () => {
            Swal.fire({
                title: 'Logout?',
                text: 'Are you sure you want to logout?',
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#dc2626',
                cancelButtonColor: '#2563eb',
                confirmButtonText: 'Yes, logout!',
                cancelButtonText: 'Cancel'
            }).then((result) => {
                if (result.isConfirmed) {
                    window.location.href = '../features/logout.php';
                }
            });
        });

        // Initialize
        renderProducts();
        renderCart();
    </script>
</body>
</html>
