<?php
session_start();
date_default_timezone_set('Asia/Manila');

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
$branch_valid = false;

if ($current_branch_id) {
    $branch_query = "SELECT branch_name, branch_code FROM branches WHERE id = ?";
    $branch_stmt = $conn->prepare($branch_query);
    $branch_stmt->bind_param("i", $current_branch_id);
    $branch_stmt->execute();
    $branch_result = $branch_stmt->get_result();
    if ($branch_result && $branch_result->num_rows > 0) {
        $branch_info = $branch_result->fetch_assoc();
        $branch_valid = true;
    } else {
        // Branch ID from session does not exist in database
        $branch_valid = false;
    }
}

$logged_in_branch_label = 'Not Assigned';
if ($branch_info) {
    $branch_name = trim((string) ($branch_info['branch_name'] ?? ''));
    $branch_code = trim((string) ($branch_info['branch_code'] ?? ''));
    $logged_in_branch_label = $branch_name !== '' ? $branch_name : 'Unnamed Branch';
    if ($branch_code !== '') {
        $logged_in_branch_label .= ' (' . $branch_code . ')';
    }
}

$login_location_note = '';
$login_distance = $_SESSION['login_branch_match_distance_meters'] ?? null;
$login_accuracy = $_SESSION['login_location_accuracy_meters'] ?? null;
if ($login_distance !== null || $login_accuracy !== null) {
    $login_location_parts = [];
    if ($login_distance !== null) {
        $login_location_parts[] = 'Distance: ' . (int) $login_distance . 'm';
    }
    if ($login_accuracy !== null) {
        $login_location_parts[] = 'Accuracy: ' . (int) $login_accuracy . 'm';
    }
    $login_location_note = implode(' | ', $login_location_parts);
}

function normalizeProductCategoryKey($category) {
    $value = strtolower(trim((string) $category));
    $value = str_replace(['&', '-'], ['and', '_'], $value);
    $value = preg_replace('/[^a-z0-9]+/', '_', $value);
    $value = trim((string) $value, '_');

    if (strpos($value, 'cylinder') !== false || strpos($value, 'empty') !== false) {
        return 'cylinder_tanks';
    }
    if (strpos($value, 'accessor') !== false) {
        return 'accessories';
    }

    return $value !== '' ? $value : 'uncategorized';
}

function normalizeBrandKey($brand) {
    $value = strtolower(trim((string) $brand));
    $value = str_replace(['&', '-', ' '], '', $value);

    if (strpos($value, 'tin') !== false && strpos($value, 'mig') !== false) {
        return 'tinmig';
    }
    if (strpos($value, 'gasul') !== false || strpos($value, 'petron') !== false) {
        return 'gasul';
    }

    return $value;
}

function cashierHasActiveTimeIn($conn, $userId) {
    if (empty($userId)) {
        return false;
    }

    $tableCheck = $conn->query("SHOW TABLES LIKE 'attendance'");
    if (!$tableCheck || $tableCheck->num_rows === 0) {
        return false;
    }

    $today = date('Y-m-d');
    $stmt = $conn->prepare("SELECT id FROM attendance WHERE user_id = ? AND date = ? AND time_in IS NOT NULL AND time_out IS NULL ORDER BY id DESC LIMIT 1");
    if (!$stmt) {
        return false;
    }

    $stmt->bind_param('is', $userId, $today);
    $stmt->execute();
    $result = $stmt->get_result();
    $hasActiveTimeIn = $result && $result->num_rows > 0;
    $stmt->close();

    return $hasActiveTimeIn;
}

function ensureProductCylinderColumns($conn) {
    static $checked = false;

    if ($checked) {
        return true;
    }

    $checked = true;

    $columnDefinitions = [
        'empty_stock_quantity' => "ALTER TABLE products ADD COLUMN empty_stock_quantity INT NOT NULL DEFAULT 0 AFTER stock_quantity",
        'filled_stock_quantity' => "ALTER TABLE products ADD COLUMN filled_stock_quantity INT NOT NULL DEFAULT 0 AFTER empty_stock_quantity",
        'empty_min_stock' => "ALTER TABLE products ADD COLUMN empty_min_stock INT NOT NULL DEFAULT 0 AFTER filled_stock_quantity",
        'filled_min_stock' => "ALTER TABLE products ADD COLUMN filled_min_stock INT NOT NULL DEFAULT 0 AFTER empty_min_stock",
        'refill_price' => "ALTER TABLE products ADD COLUMN refill_price DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER price",
        'tank_refill_price' => "ALTER TABLE products ADD COLUMN tank_refill_price DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER refill_price",
    ];

    foreach ($columnDefinitions as $columnName => $sql) {
        $result = $conn->query("SHOW COLUMNS FROM products LIKE '{$columnName}'");
        if (!$result || $result->num_rows === 0) {
            if ($conn->query($sql) !== true) {
                return false;
            }
        }
    }

    return true;
}

function ensureInventoryItemsTable($conn) {
    $sql = "CREATE TABLE IF NOT EXISTS inventory_items (
        id INT AUTO_INCREMENT PRIMARY KEY,
        product_id INT NOT NULL,
        branch_id INT NOT NULL,
        quantity INT NOT NULL DEFAULT 0,
        filled_quantity INT NOT NULL DEFAULT 0,
        empty_quantity INT NOT NULL DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY unique_product_branch (product_id, branch_id),
        KEY idx_inventory_branch (branch_id)
    )";

    if ($conn->query($sql) !== true) {
        return false;
    }

    $columnDefinitions = [
        'filled_quantity' => "ALTER TABLE inventory_items ADD COLUMN filled_quantity INT NOT NULL DEFAULT 0 AFTER quantity",
        'empty_quantity' => "ALTER TABLE inventory_items ADD COLUMN empty_quantity INT NOT NULL DEFAULT 0 AFTER filled_quantity",
    ];

    foreach ($columnDefinitions as $columnName => $alterSql) {
        $result = $conn->query("SHOW COLUMNS FROM inventory_items LIKE '{$columnName}'");
        if (!$result || $result->num_rows === 0) {
            if ($conn->query($alterSql) !== true) {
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

// Fetch products from database
function getProducts($conn, $branch_id = null) {
    $products = [];
    ensureProductCylinderColumns($conn);
    ensureInventoryItemsTable($conn);
    
    if ($branch_id) {
        // Get products with inventory for current branch
        $query = "SELECT
                    p.*,
                    COALESCE(ii.quantity, 0) AS stock_quantity,
                    COALESCE(ii.empty_quantity, p.empty_stock_quantity, 0) AS empty_stock_quantity,
                    COALESCE(ii.filled_quantity, p.filled_stock_quantity, 0) AS filled_stock_quantity
                  FROM products p 
                  LEFT JOIN inventory_items ii ON p.id = ii.product_id AND ii.branch_id = ? 
                  ORDER BY p.name";
        $stmt = $conn->prepare($query);
        if (!$stmt) {
            error_log('Unable to prepare branch product lookup: ' . $conn->error);
            return [];
        }
        $stmt->bind_param("i", $branch_id);
    } else {
        // Get all products
        $query = "SELECT p.*, p.stock_quantity as stock_quantity 
                  FROM products p 
                  ORDER BY p.name";
        $stmt = $conn->prepare($query);
        if (!$stmt) {
            error_log('Unable to prepare product lookup: ' . $conn->error);
            return [];
        }
    }
    
    if (!$stmt->execute()) {
        error_log('Unable to execute product lookup: ' . $stmt->error);
        $stmt->close();
        return [];
    }

    $result = $stmt->get_result();
    
    while ($row = $result->fetch_assoc()) {
        $categoryKey = normalizeProductCategoryKey($row['category'] ?? '');
        $emptyStock = (int) ($row['empty_stock_quantity'] ?? 0);
        $filledStock = (int) ($row['filled_stock_quantity'] ?? 0);
        $displayStock = $categoryKey === 'cylinder_tanks'
            ? $filledStock
            : (int) ($row['stock_quantity'] ?? 0);

        $products[] = [
            'id' => (int)$row['id'],
            'name' => $row['name'],
            'price' => (float)$row['price'],
            'refill_price' => (float)($row['refill_price'] ?? $row['price']),
            'tank_refill_price' => (float)($row['tank_refill_price'] ?? $row['price']),
            'category' => $categoryKey,
            'stock' => $displayStock,
            'empty_stock' => $emptyStock,
            'filled_stock' => $filledStock,
            'image' => $row['image'] ?? 'https://via.placeholder.com/150x150/3b82f6/ffffff?text=Product',
            'brand' => $row['brand'],
            'size' => $row['size'],
            'variant_type' => $row['variant_type'] ?? ''
        ];
    }
    
    return $products;
}

// Fetch customers from database
function getCustomers($conn) {
    $customers = [];
    
    // Check if customers table exists
    $table_check = $conn->query("SHOW TABLES LIKE 'customers'");
    if ($table_check && $table_check->num_rows > 0) {
        $query = "SELECT id, name, phone, address FROM customers WHERE is_active = 1 ORDER BY name";
        $result = $conn->query($query);
        
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $customers[] = [
                    'id' => $row['id'],
                    'name' => $row['name'],
                    'phone' => $row['phone'] ?? '',
                    'address' => $row['address'] ?? ''
                ];
            }
        }
    }
    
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
$has_active_time_in = cashierHasActiveTimeIn($conn, $current_user);

// Updated function to generate sequential transaction ID (TXN-001, TXN-002, etc.)
function generateTransactionId() {
    global $conn;
    
    // Ensure transactions table exists with proper structure
    ensureTransactionTableStructure($conn);
    
    // Query to get the last transaction number
    $query = "SELECT transaction_id FROM transactions 
              WHERE transaction_id REGEXP '^TXN-[0-9]+$' 
              ORDER BY id DESC LIMIT 1";
    $result = $conn->query($query);
    
    $lastNumber = 0;
    if ($result && $result->num_rows > 0) {
        $lastTransaction = $result->fetch_assoc();
        // Extract the number part from TXN-001 format
        if (preg_match('/TXN-(\d+)/', $lastTransaction['transaction_id'], $matches)) {
            $lastNumber = intval($matches[1]);
        }
    }
    
    // Increment the number
    $nextNumber = $lastNumber + 1;
    
    // Format with leading zeros (3 digits)
    $formattedNumber = str_pad($nextNumber, 3, '0', STR_PAD_LEFT);
    
    // Generate the new transaction ID
    return 'TXN-' . $formattedNumber;
}

function ensureTransactionTableStructure($conn) {
    $create_table = "CREATE TABLE IF NOT EXISTS transactions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        transaction_id VARCHAR(50) UNIQUE NOT NULL,
        customer_id INT NULL,
        subtotal DECIMAL(10,2) DEFAULT 0,
        discount_amount DECIMAL(10,2) DEFAULT 0,
        total_amount DECIMAL(10,2) DEFAULT 0,
        payment_type VARCHAR(50),
        payment_details TEXT,
        order_notes TEXT,
        discount_reason VARCHAR(255),
        payment_proof_path VARCHAR(255) DEFAULT NULL,
        discount_id_path VARCHAR(255) DEFAULT NULL,
        branch_id INT,
        created_by INT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )";

    if (!$conn->query($create_table)) {
        throw new Exception('Unable to create transactions table: ' . $conn->error);
    }

    $alter_queries = [
        "ALTER TABLE transactions ADD COLUMN IF NOT EXISTS customer_id INT NULL AFTER transaction_id",
        "ALTER TABLE transactions ADD COLUMN IF NOT EXISTS subtotal DECIMAL(10,2) DEFAULT 0 AFTER customer_id",
        "ALTER TABLE transactions ADD COLUMN IF NOT EXISTS discount_amount DECIMAL(10,2) DEFAULT 0 AFTER subtotal",
        "ALTER TABLE transactions ADD COLUMN IF NOT EXISTS total_amount DECIMAL(10,2) DEFAULT 0 AFTER discount_amount",
        "ALTER TABLE transactions ADD COLUMN IF NOT EXISTS payment_type VARCHAR(50) DEFAULT NULL AFTER total_amount",
        "ALTER TABLE transactions ADD COLUMN IF NOT EXISTS payment_details TEXT DEFAULT NULL AFTER payment_type",
        "ALTER TABLE transactions ADD COLUMN IF NOT EXISTS order_notes TEXT DEFAULT NULL AFTER payment_details",
        "ALTER TABLE transactions ADD COLUMN IF NOT EXISTS discount_reason VARCHAR(255) DEFAULT NULL AFTER order_notes",
        "ALTER TABLE transactions ADD COLUMN IF NOT EXISTS payment_proof_path VARCHAR(255) DEFAULT NULL AFTER discount_reason",
        "ALTER TABLE transactions ADD COLUMN IF NOT EXISTS discount_id_path VARCHAR(255) DEFAULT NULL AFTER payment_proof_path",
        "ALTER TABLE transactions ADD COLUMN IF NOT EXISTS branch_id INT DEFAULT NULL AFTER discount_id_path",
        "ALTER TABLE transactions ADD COLUMN IF NOT EXISTS created_by INT DEFAULT NULL AFTER branch_id",
        "ALTER TABLE transactions ADD COLUMN IF NOT EXISTS created_at DATETIME DEFAULT CURRENT_TIMESTAMP AFTER created_by"
    ];

    foreach ($alter_queries as $sql) {
        if (!$conn->query($sql)) {
            throw new Exception('Unable to update transactions table: ' . $conn->error);
        }
    }
}

function ensureTransactionItemsTableStructure($conn) {
    $createTable = "CREATE TABLE IF NOT EXISTS transaction_items (
        id INT AUTO_INCREMENT PRIMARY KEY,
        transaction_id INT NOT NULL,
        product_id INT NOT NULL,
        quantity INT NOT NULL,
        price DECIMAL(10,2) NOT NULL,
        subtotal DECIMAL(10,2) NOT NULL,
        transaction_mode VARCHAR(50) DEFAULT NULL,
        transaction_label VARCHAR(100) DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )";

    if (!$conn->query($createTable)) {
        throw new Exception('Unable to create transaction_items table: ' . $conn->error);
    }

    $alterQueries = [
        "ALTER TABLE transaction_items ADD COLUMN IF NOT EXISTS transaction_mode VARCHAR(50) DEFAULT NULL AFTER subtotal",
        "ALTER TABLE transaction_items ADD COLUMN IF NOT EXISTS transaction_label VARCHAR(100) DEFAULT NULL AFTER transaction_mode",
        "ALTER TABLE transaction_items ADD COLUMN IF NOT EXISTS created_at DATETIME DEFAULT CURRENT_TIMESTAMP AFTER transaction_label"
    ];

    foreach ($alterQueries as $sql) {
        if (!$conn->query($sql)) {
            throw new Exception('Unable to update transaction_items table: ' . $conn->error);
        }
    }
}

function fetchProductForPos($conn, $productId) {
    ensureProductCylinderColumns($conn);

    $stmt = $conn->prepare("SELECT id, name, category, brand, size, variant_type, price, stock_quantity, empty_stock_quantity, filled_stock_quantity FROM products WHERE id = ?");
    if (!$stmt) {
        throw new Exception('Unable to prepare product lookup: ' . $conn->error);
    }

    $stmt->bind_param('i', $productId);
    $stmt->execute();
    $product = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$product) {
        throw new Exception('Product not found.');
    }

    return $product;
}

function findMatchingCylinderProduct($conn, array $product) {
    $brand = trim((string) ($product['brand'] ?? ''));
    $size = trim((string) ($product['size'] ?? ''));
    $variantType = trim((string) ($product['variant_type'] ?? ''));
    $productId = (int) ($product['id'] ?? 0);

    $stmt = $conn->prepare("
        SELECT id, name, category, brand, size, variant_type, price
        FROM products
        WHERE id != ?
          AND size = ?
          AND variant_type = ?
          AND (LOWER(category) LIKE '%cylinder%' OR LOWER(category) LIKE '%empty%')
        ORDER BY id ASC
    ");
    if (!$stmt) {
        throw new Exception('Unable to prepare cylinder lookup: ' . $conn->error);
    }

    $stmt->bind_param('iss', $productId, $size, $variantType);
    $stmt->execute();
    $result = $stmt->get_result();
    $stmt->close();

    $normalizedBrand = normalizeBrandKey($brand);
    $fallbackMatch = null;

    while ($candidate = $result->fetch_assoc()) {
        $candidateBrand = trim((string) ($candidate['brand'] ?? ''));
        if (normalizeBrandKey($candidateBrand) === $normalizedBrand) {
            return $candidate;
        }

        if ($fallbackMatch === null) {
            $fallbackMatch = $candidate;
        }
    }

    return $fallbackMatch;
}

function ensureInventoryRowForProductBranch($conn, array $product, $branchId) {
    ensureInventoryItemsTable($conn);

    $productId = (int) ($product['id'] ?? 0);
    $categoryKey = normalizeProductCategoryKey($product['category'] ?? '');
    $stockQuantity = max((int) ($product['stock_quantity'] ?? 0), 0);
    $emptyQuantity = max((int) ($product['empty_stock_quantity'] ?? 0), 0);
    $filledQuantity = max((int) ($product['filled_stock_quantity'] ?? 0), 0);

    if ($categoryKey === 'cylinder_tanks') {
        if ($emptyQuantity === 0 && $filledQuantity === 0 && $stockQuantity > 0) {
            $emptyQuantity = $stockQuantity;
        }
        $quantity = max($stockQuantity, $emptyQuantity + $filledQuantity);
    } else {
        $quantity = $stockQuantity;
        $filledQuantity = 0;
        $emptyQuantity = 0;
    }

    $stmt = $conn->prepare("
        INSERT INTO inventory_items (product_id, branch_id, quantity, filled_quantity, empty_quantity)
        VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE product_id = product_id
    ");
    if (!$stmt) {
        throw new Exception('Unable to prepare inventory row: ' . $conn->error);
    }

    $stmt->bind_param('iiiii', $productId, $branchId, $quantity, $filledQuantity, $emptyQuantity);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new Exception('Unable to prepare inventory row: ' . $error);
    }
    $stmt->close();
}

function getInventoryStockForUpdate($conn, array $product, $branchId) {
    ensureInventoryRowForProductBranch($conn, $product, $branchId);

    $productId = (int) ($product['id'] ?? 0);
    $stmt = $conn->prepare("SELECT quantity, filled_quantity, empty_quantity FROM inventory_items WHERE product_id = ? AND branch_id = ? FOR UPDATE");
    if (!$stmt) {
        throw new Exception('Unable to prepare inventory lock: ' . $conn->error);
    }

    $stmt->bind_param('ii', $productId, $branchId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return [
        'quantity' => (int) ($row['quantity'] ?? 0),
        'filled_quantity' => (int) ($row['filled_quantity'] ?? 0),
        'empty_quantity' => (int) ($row['empty_quantity'] ?? 0),
    ];
}

function adjustInventoryStock($conn, array $product, $branchId, $quantityDelta = 0, $filledDelta = 0, $emptyDelta = 0) {
    $productId = (int) ($product['id'] ?? 0);
    $quantityDelta = (int) $quantityDelta;
    $filledDelta = (int) $filledDelta;
    $emptyDelta = (int) $emptyDelta;

    if ($quantityDelta === 0 && $filledDelta === 0 && $emptyDelta === 0) {
        return;
    }

    ensureInventoryRowForProductBranch($conn, $product, $branchId);

    $stmt = $conn->prepare("
        UPDATE inventory_items
        SET
            quantity = GREATEST(quantity + ?, 0),
            filled_quantity = GREATEST(filled_quantity + ?, 0),
            empty_quantity = GREATEST(empty_quantity + ?, 0)
        WHERE product_id = ? AND branch_id = ?
    ");
    if (!$stmt) {
        throw new Exception('Unable to prepare inventory update: ' . $conn->error);
    }

    $stmt->bind_param('iiiii', $quantityDelta, $filledDelta, $emptyDelta, $productId, $branchId);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new Exception('Unable to update inventory: ' . $error);
    }
    $stmt->close();
}

function syncProductStockQuantity($conn, $productId, $branchId) {
    $stmt = $conn->prepare("
        UPDATE products p
        JOIN inventory_items ii ON ii.product_id = p.id AND ii.branch_id = ?
        SET
            p.stock_quantity = ii.quantity,
            p.filled_stock_quantity = ii.filled_quantity,
            p.empty_stock_quantity = ii.empty_quantity
        WHERE p.id = ?
    ");
    if (!$stmt) {
        throw new Exception('Unable to prepare stock sync: ' . $conn->error);
    }

    $stmt->bind_param('ii', $branchId, $productId);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new Exception('Unable to sync product stock: ' . $error);
    }
    $stmt->close();
}

function logStockMovement($conn, $actionType, $productId, $branchId, $quantity, $remarks, $currentUser, $userName) {
    $sourceBranchId = $actionType === 'Stock Out' ? $branchId : null;
    $destinationBranchId = $actionType === 'Stock In' ? $branchId : null;

    $stmt = $conn->prepare("
        INSERT INTO stock_movements (action_type, product_id, source_branch_id, destination_branch_id, quantity, remarks, user_id, user_name, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");
    if (!$stmt) {
        throw new Exception('Unable to prepare stock movement insert: ' . $conn->error);
    }

    $stmt->bind_param('siiiisis', $actionType, $productId, $sourceBranchId, $destinationBranchId, $quantity, $remarks, $currentUser, $userName);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new Exception('Unable to save stock movement: ' . $error);
    }
    $stmt->close();
}

// Process add customer if submitted
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_customer') {
    ob_clean();
    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => ''];
    
    try {
        $name = trim($_POST['name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $address = trim($_POST['address'] ?? '');
        
        if (empty($name)) {
            throw new Exception('Customer name is required');
        }
        
        // Check if customers table exists
        $table_check = $conn->query("SHOW TABLES LIKE 'customers'");
        if (!$table_check || $table_check->num_rows === 0) {
            throw new Exception('Customers table does not exist');
        }
        
        // Insert new customer
        $query = "INSERT INTO customers (name, phone, address, is_active, created_at, updated_at) 
                  VALUES (?, ?, ?, 1, NOW(), NOW())";
        $stmt = $conn->prepare($query);
        if (!$stmt) {
            throw new Exception('Unable to prepare customer insert: ' . $conn->error);
        }
        $stmt->bind_param("sss", $name, $phone, $address);
        
        if (!$stmt->execute()) {
            throw new Exception('Unable to save customer: ' . $stmt->error);
        }
        
        $customer_id = $conn->insert_id;
        
        $response['success'] = true;
        $response['message'] = 'Customer added successfully';
        $response['customer'] = [
            'id' => $customer_id,
            'name' => $name,
            'phone' => $phone,
            'address' => $address
        ];
        
    } catch (Exception $e) {
        $response['message'] = 'Error adding customer: ' . $e->getMessage();
    }
    
    echo json_encode($response);
    exit();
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

        if (!$branch_valid || empty($current_branch_id)) {
            throw new Exception('Cannot complete transaction because no valid cashier branch is active.');
        }

        if (!cashierHasActiveTimeIn($conn, $current_user)) {
            throw new Exception('You must time in before selling products.');
        }
        
        $conn->begin_transaction();
        
        // Get transaction data
        $cart_data = json_decode($_POST['cart'] ?? '[]', true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception('Invalid cart data format');
        }
        
        $customer_id = !empty($_POST['customer_id']) && is_numeric($_POST['customer_id']) ? (int)$_POST['customer_id'] : null;
        
        // Handle walk-in customer - create a customer record
        if ($customer_id === null || $customer_id === 0) {
            $customer_name = trim($_POST['customer_name'] ?? 'Walk-in Customer');
            $customer_phone = trim($_POST['customer_phone'] ?? '');
            $delivery_address = trim($_POST['delivery_address'] ?? '');
            
            // Check if customers table exists
            $table_check = $conn->query("SHOW TABLES LIKE 'customers'");
            if ($table_check && $table_check->num_rows > 0) {
                // Insert walk-in customer
                $query = "INSERT INTO customers (name, phone, address, is_active, created_at, updated_at) 
                          VALUES (?, ?, ?, 1, NOW(), NOW())";
                $stmt = $conn->prepare($query);
                if ($stmt) {
                    $stmt->bind_param("sss", $customer_name, $customer_phone, $delivery_address);
                    if ($stmt->execute()) {
                        $customer_id = $conn->insert_id;
                    }
                }
            }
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
        
        // Generate transaction ID using sequential format
        $transaction_id = generateTransactionId();

        // Determine valid branch_id for transaction (must exist in branches table)
        $transaction_branch_id = $branch_valid ? $current_branch_id : null;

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
        
        // Ensure transactions table includes all required columns for older installs.
        ensureTransactionTableStructure($conn);
        
        // Insert transaction record
        $trans_query = "INSERT INTO transactions (transaction_id, customer_id, subtotal, discount_amount, total_amount, payment_type, payment_details, order_notes, discount_reason, payment_proof_path, discount_id_path, branch_id, created_by, created_at) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";
        $trans_stmt = $conn->prepare($trans_query);
        if (!$trans_stmt) {
            throw new Exception('Unable to prepare transaction insert: ' . $conn->error);
        }
        $payment_details_json = json_encode($payment_details);
        $trans_stmt->bind_param("sidddssssssii", $transaction_id, $customer_id, $subtotal, $discount_amount, $total_amount, $payment_type, $payment_details_json, $order_notes, $discount_reason, $payment_proof_path, $discount_id_path, $transaction_branch_id, $current_user);
        if (!$trans_stmt->execute()) {
            throw new Exception('Unable to save transaction: ' . $trans_stmt->error);
        }
        $transaction_db_id = $conn->insert_id;
        
        ensureTransactionItemsTableStructure($conn);
        
        // Insert transaction items and update inventory
        $user_name = trim(($_SESSION['user_first_name'] ?? '') . ' ' . ($_SESSION['user_last_name'] ?? ''));
        if ($user_name === '') {
            $user_name = trim((string) ($_SESSION['user_name'] ?? 'Cashier'));
        }

        foreach ($cart_data as $item) {
            $product_id = (int) ($item['id'] ?? 0);
            $quantity = (int) ($item['quantity'] ?? 0);
            $price = (float) ($item['price'] ?? 0);
            $transaction_mode = trim((string) ($item['transaction_mode'] ?? ''));
            $transaction_label = trim((string) ($item['transaction_label'] ?? ''));

            if ($product_id <= 0 || $quantity <= 0) {
                throw new Exception('Invalid cart item detected.');
            }

            $product = fetchProductForPos($conn, $product_id);
            $movementNotes = [
                "POS Transaction #{$transaction_id}",
                'Product: ' . ($product['name'] ?? 'Unknown Product'),
            ];

            if (normalizeProductCategoryKey($product['category'] ?? '') === 'cylinder_tanks') {
                if (!in_array($transaction_mode, ['refill_only', 'buy_tank_refill'], true)) {
                    throw new Exception('Transaction type is required for cylinder items.');
                }

                $workflowLabel = $transaction_label !== ''
                    ? $transaction_label
                    : ($transaction_mode === 'refill_only' ? 'Refill Only' : 'Buy Tank + Refill');

                $cylinderStock = getInventoryStockForUpdate($conn, $product, $current_branch_id);
                $filledStock = (int) ($cylinderStock['filled_quantity'] ?? 0);

                if ($filledStock < $quantity) {
                    throw new Exception('Not enough filled stock for ' . $product['name'] . '.');
                }

                if ($transaction_mode === 'refill_only') {
                    adjustInventoryStock($conn, $product, $current_branch_id, 0, -$quantity, $quantity);
                    syncProductStockQuantity($conn, $product_id, $current_branch_id);
                    logStockMovement(
                        $conn,
                        'Stock Out',
                        $product_id,
                        $current_branch_id,
                        $quantity,
                        implode(' | ', array_merge($movementNotes, ['Workflow: Refill Only', 'Filled cylinders decreased by ' . $quantity])),
                        $current_user,
                        $user_name
                    );
                    logStockMovement(
                        $conn,
                        'Stock In',
                        $product_id,
                        $current_branch_id,
                        $quantity,
                        implode(' | ', array_merge($movementNotes, ['Workflow: Refill Only', 'Empty cylinders increased by ' . $quantity])),
                        $current_user,
                        $user_name
                    );
                } else {
                    adjustInventoryStock($conn, $product, $current_branch_id, -$quantity, -$quantity, 0);
                    syncProductStockQuantity($conn, $product_id, $current_branch_id);
                    logStockMovement(
                        $conn,
                        'Stock Out',
                        $product_id,
                        $current_branch_id,
                        $quantity,
                        implode(' | ', array_merge($movementNotes, ['Workflow: Buy Tank + Refill', 'Filled cylinders decreased by ' . $quantity, 'Empty cylinders unchanged'])),
                        $current_user,
                        $user_name
                    );
                }
            } else {
                $regularStock = getInventoryStockForUpdate($conn, $product, $current_branch_id);
                $currentStock = (int) ($regularStock['quantity'] ?? 0);
                if ($currentStock < $quantity) {
                    throw new Exception('Not enough stock for ' . $product['name'] . '.');
                }

                adjustInventoryStock($conn, $product, $current_branch_id, -$quantity, 0, 0);
                syncProductStockQuantity($conn, $product_id, $current_branch_id);
                logStockMovement(
                    $conn,
                    'Stock Out',
                    $product_id,
                    $current_branch_id,
                    $quantity,
                    implode(' | ', $movementNotes),
                    $current_user,
                    $user_name
                );
            }

            $storedTransactionMode = $transaction_mode !== '' ? $transaction_mode : null;
            $storedTransactionLabel = $transaction_label !== '' ? $transaction_label : null;

            $item_query = "INSERT INTO transaction_items (transaction_id, product_id, quantity, price, subtotal, transaction_mode, transaction_label) VALUES (?, ?, ?, ?, ?, ?, ?)";
            $item_stmt = $conn->prepare($item_query);
            $item_subtotal = $price * $quantity;
            $item_stmt->bind_param("iidddss", $transaction_db_id, $product_id, $quantity, $price, $item_subtotal, $storedTransactionMode, $storedTransactionLabel);
            if (!$item_stmt->execute()) {
                $itemError = $item_stmt->error;
                $item_stmt->close();
                throw new Exception('Unable to save transaction item: ' . $itemError);
            }
            $item_stmt->close();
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
                            <div class="rounded-lg border border-blue-100 bg-blue-50 px-3 py-1.5 text-xs text-blue-800 lg:text-sm">
                                <span class="font-semibold">Logged in Branch:</span>
                                <span><?php echo htmlspecialchars($logged_in_branch_label); ?></span>
                                <?php if ($login_location_note !== ''): ?>
                                    <span class="block text-[11px] text-blue-700"><?php echo htmlspecialchars($login_location_note); ?></span>
                                <?php endif; ?>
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

            
            <!-- Attribute Filters -->
            <div class="p-3 lg:p-4 bg-white border-b border-gray-200">
                <div class="grid grid-cols-1 sm:grid-cols-4 gap-2">
                    <select id="categoryFilter" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-xs lg:text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 bg-white">
                        <option value="">All Categories</option>
                        <option value="Cylinder Tanks">Cylinder Tanks</option>
                        <option value="Accessories">Accessories</option>
                    </select>
                    <select id="brandFilter" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-xs lg:text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 bg-white">
                        <option value="">All Brands</option>
                        <option value="Tin&Mig Gas">Tin&Mig Gas</option>
                        <option value="Petron Gasul">Petron Gasul</option>
                    </select>
                    <select id="variantFilter" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-xs lg:text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 bg-white">
                        <option value="">All Variants</option>
                    </select>
                    <select id="sizeFilter" class="w-full px-3 py-2 border border-gray-300 rounded-xl text-xs lg:text-sm focus:outline-none focus:ring-2 focus:ring-primary-500 bg-white">
                        <option value="">All Sizes</option>
                    </select>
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
                            </div>
                            <div id="creditRemainingSection" class="hidden">
                                <div class="flex justify-between text-xs">
                                    <span class="text-gray-600">Remaining Balance:</span>
                                    <span id="creditRemaining" class="font-bold text-amber-600">₱0.00</span>
                                </div>
                            </div>
                        </div>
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
        const cashierCanSell = <?php echo $has_active_time_in ? 'true' : 'false'; ?>;

        // Cart State
        let cart = [];
        let currentCategory = 'all';
        let discountType = 'percentage';
        let discountEnabled = false;
        const cashierEndpoint = `${window.location.origin}<?php echo htmlspecialchars(implode('/', array_map('rawurlencode', explode('/', $_SERVER['SCRIPT_NAME']))), ENT_QUOTES); ?>`;

        // DOM Elements
        const productGrid = document.getElementById('productGrid');
        const cartItems = document.getElementById('cartItems');
        const cartCount = document.getElementById('cartCount');
        const subtotal = document.getElementById('subtotal');
        const discountAmount = document.getElementById('discountAmount');
        const totalAmount = document.getElementById('totalAmount');
        const searchInput = document.getElementById('searchInput');
        const enableDiscount = document.getElementById('enableDiscount');
        const discountSection = document.getElementById('discountSection');
        const discountTypeBtns = document.querySelectorAll('.discount-type-btn');
        const paymentTypeBtns = document.querySelectorAll('.payment-type-btn');
        const cashPayment = document.getElementById('cashPayment');
        const ewalletProvider = document.getElementById('ewalletProvider');
        const ewalletAmount = document.getElementById('ewalletAmount');
        const splitCash = document.getElementById('splitCash');
        const splitEwallet = document.getElementById('splitEwallet');
        const creditDownpayment = document.getElementById('creditDownpayment');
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

        function showTimeInRequiredAlert() {
            Swal.fire({
                icon: 'warning',
                title: 'Time In Required',
                text: 'Please time in first before selling products.',
                showCancelButton: true,
                confirmButtonText: 'Go to Time In',
                cancelButtonText: 'Close',
                confirmButtonColor: '#2563eb',
                cancelButtonColor: '#6b7280'
            }).then((result) => {
                if (result.isConfirmed) {
                    window.location.href = 'qrcashier.php';
                }
            });
        }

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
            splitCash.value = '';
            splitEwallet.value = '';
            creditDownpayment.value = '';
            discountReason.value = '';
            discountSelect.value = '';
            customDiscountValue.value = '';
            discountIdUpload.value = '';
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
            const customerName = customerSelect.value && customerSelect.value !== 'walkin' 
                ? (customerSelect.options[customerSelect.selectedIndex]?.text || 'Walk-in Customer')
                : 'Walk-in Customer';
            const paidAmount = currentPaymentType === 'cash'
                ? (parseFloat(cashPayment.value) || 0)
                : currentPaymentType === 'ewallet'
                    ? (parseFloat(ewalletAmount.value) || 0)
                    : currentPaymentType === 'split'
                        ? (parseFloat(splitCash.value) || 0) + (parseFloat(splitEwallet.value) || 0)
                        : currentPaymentType === 'credit'
                            ? (parseFloat(creditDownpayment.value) || 0)
                            : 0;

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
                                    <span class="item-name">${item.name} x${item.quantity}${item.transaction_label ? ` (${item.transaction_label})` : ''}</span>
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

        // Category Badge Colors and Labels
        const categoryColors = {
            all: 'bg-gray-100 text-gray-700',
            cylinder_tanks: 'bg-blue-100 text-blue-700',
            accessories: 'bg-amber-100 text-amber-700'
        };
        
        const categoryLabels = {
            all: 'All Products',
            cylinder_tanks: 'Cylinder Tanks',
            accessories: 'Accessories'
        };

        const transactionModeLabels = {
            refill_only: 'Refill Only',
            buy_tank_refill: 'Buy Tank + Refill'
        };

        const brandFilter = document.getElementById('brandFilter');
        const variantFilter = document.getElementById('variantFilter');
        const sizeFilter = document.getElementById('sizeFilter');
        const categoryFilter = document.getElementById('categoryFilter');

        function updateVariantAndSizeFilters() {
            const brand = brandFilter.value;
            variantFilter.innerHTML = '<option value="">All Variants</option>';
            sizeFilter.innerHTML = '<option value="">All Sizes</option>';

            if (brand === 'Tin&Mig Gas') {
                variantFilter.innerHTML += '<option value="Pull-Valve">Pull-Valve</option>';
                sizeFilter.innerHTML += '<option value="50kg">50kg</option>';
                sizeFilter.innerHTML += '<option value="22kg">22kg</option>';
                sizeFilter.innerHTML += '<option value="11kg">11kg</option>';
                sizeFilter.innerHTML += '<option value="5kg">5kg</option>';
                sizeFilter.innerHTML += '<option value="2.7kg">2.7kg</option>';
            } else if (brand === 'Petron Gasul') {
                variantFilter.innerHTML += '<option value="Pull-Valve">Pull-Valve</option>';
                variantFilter.innerHTML += '<option value="Snap-on">Snap-on</option>';
                sizeFilter.innerHTML += '<option value="11kg">11kg</option>';
                sizeFilter.innerHTML += '<option value="7kg">7kg</option>';
                sizeFilter.innerHTML += '<option value="2.7kg">2.7kg</option>';
            } else {
                // No brand selected: allow all sizes/variants based on your rules
                variantFilter.innerHTML += '<option value="Pull-Valve">Pull-Valve</option>';
                variantFilter.innerHTML += '<option value="Snap-on">Snap-on</option>';

                sizeFilter.innerHTML += '<option value="2.7kg">2.7kg</option>';
                sizeFilter.innerHTML += '<option value="5kg">5kg</option>';
                sizeFilter.innerHTML += '<option value="7kg">7kg</option>';
                sizeFilter.innerHTML += '<option value="11kg">11kg</option>';
                sizeFilter.innerHTML += '<option value="22kg">22kg</option>';
                sizeFilter.innerHTML += '<option value="50kg">50kg</option>';
            }
        }

        // Render Products
        function renderProducts(filter = 'all', search = '') {
            const selectedCategory = categoryFilter.value;
            const selectedBrand = brandFilter.value;
            const selectedVariant = variantFilter.value;
            const selectedSize = sizeFilter.value;

            let filtered = products;

            const categoryKey = selectedCategory || filter;
            if (categoryKey && categoryKey !== 'all') {
                // Normalize the filter category to match the stored normalized category
                const normalizedCategory = normalizeProductCategoryKey(categoryKey);
                filtered = filtered.filter(p => p.category === normalizedCategory);
            }

            if (selectedBrand) {
                filtered = filtered.filter(p => (p.brand || '') === selectedBrand);
            }

            if (selectedVariant) {
                filtered = filtered.filter(p => (p.variant_type || '') === selectedVariant);
            }

            if (selectedSize) {
                filtered = filtered.filter(p => (p.size || '') === selectedSize);
            }
            
            if (search) {
                filtered = filtered.filter(p =>
                    (p.name || '').toLowerCase().includes(search.toLowerCase())
                );
            }

            productGrid.innerHTML = filtered.map(product => {
                const isOutOfStock = product.stock === 0;
                const isLowStock = product.stock > 0 && product.stock <= 10;
                const stockClass = isOutOfStock ? 'bg-red-100 text-red-700' : isLowStock ? 'bg-amber-100 text-amber-700' : 'bg-green-100 text-green-700';
                const stockText = product.category === 'cylinder_tanks'
                    ? `Filled: ${product.filled_stock || 0} | Empty: ${product.empty_stock || 0}`
                    : (isOutOfStock ? 'Out of Stock' : `${product.stock} in stock`);
                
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
                        <p class="text-xs text-gray-500 mb-2">${[product.brand, product.variant_type, product.size].filter(v => v && v !== 'N/A').join(' | ') || '-'}</p>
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

        function getCartItemKey(product, transactionMode = '') {
            return `${product.id}::${transactionMode || 'default'}`;
        }

        function isRefillProduct(product) {
            // Refill only category removed - all cylinder transactions use Cylinder Tanks
            return false;
        }

        function normalizeBrandForMatch(brand) {
            const value = String(brand || '').toLowerCase().replace(/[&\-\s]/g, '');
            if (value.includes('tin') && value.includes('mig')) return 'tinmig';
            if (value.includes('gasul') || value.includes('petron')) return 'gasul';
            return value;
        }

        function normalizeProductCategoryKey(category) {
            if (!category) return '';
            let value = String(category).toLowerCase().trim();
            value = value.replace(/[&-]/g, (match) => match === '&' ? 'and' : '_');
            value = value.replace(/[^a-z0-9]+/g, '_');
            value = value.replace(/^_+|_+$/g, '');

            if (value.indexOf('cylinder') !== -1 || value.indexOf('empty') !== -1) {
                return 'cylinder_tanks';
            }
            if (value.indexOf('accessor') !== -1) {
                return 'accessories';
            }

            return value !== '' ? value : 'uncategorized';
        }

        function hasMatchingCylinderProduct(product) {
            if (!product) return false;

            return products.some(candidate => {
                if (candidate.id === product.id) return false;
                if (String(candidate.category || '') !== 'cylinder_tanks') return false;
                if (String(candidate.size || '') !== String(product.size || '')) return false;
                if (String(candidate.variant_type || '') !== String(product.variant_type || '')) return false;

                return normalizeBrandForMatch(candidate.brand) === normalizeBrandForMatch(product.brand);
            });
        }

        // Create matching cylinder product automatically
        window.createMatchingCylinderProduct = async function(refillProductId) {
            const refillProduct = products.find(p => p.id === refillProductId);
            if (!refillProduct) {
                Swal.fire('Error', 'Refill product not found', 'error');
                return;
            }

            const result = await Swal.fire({
                title: 'Create Matching Cylinder Product',
                html: `
                    <div class="text-left space-y-3">
                        <div class="bg-blue-50 border border-blue-200 rounded-lg p-3">
                            <p class="text-sm font-medium text-blue-800 mb-2">This will create:</p>
                            <p class="text-xs text-blue-700"><strong>Product Name:</strong> ${refillProduct.size} LPG Cylinder</p>
                            <p class="text-xs text-blue-700"><strong>Category:</strong> Cylinder Tanks</p>
                            <p class="text-xs text-blue-700"><strong>Brand:</strong> ${refillProduct.brand}</p>
                            <p class="text-xs text-blue-700"><strong>Size:</strong> ${refillProduct.size}</p>
                            <p class="text-xs text-blue-700"><strong>Variant:</strong> ${refillProduct.variant_type}</p>
                        </div>
                        <div class="space-y-2">
                            <label class="block text-sm font-medium text-gray-700">Cylinder Tank Price (₱)</label>
                            <input type="number" id="cylinderPrice" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm" value="1500" step="0.01" min="0">
                            <p class="text-xs text-gray-500">Set the price for the empty cylinder tank</p>
                        </div>
                        <div class="space-y-2">
                            <label class="block text-sm font-medium text-gray-700">Initial Stock Quantity</label>
                            <input type="number" id="cylinderStock" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm" value="50" min="0">
                            <p class="text-xs text-gray-500">Initial stock for the cylinder tank</p>
                        </div>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Create Product',
                confirmButtonColor: '#10b981',
                cancelButtonColor: '#6b7280',
                preConfirm: () => {
                    const price = document.getElementById('cylinderPrice').value;
                    const stock = document.getElementById('cylinderStock').value;
                    
                    if (!price || price <= 0) {
                        Swal.showValidationMessage('Please enter a valid price');
                        return false;
                    }
                    
                    if (!stock || stock < 0) {
                        Swal.showValidationMessage('Please enter a valid stock quantity');
                        return false;
                    }
                    
                    return { price: parseFloat(price), stock: parseInt(stock) };
                }
            });

            if (result.isConfirmed) {
                try {
                    const response = await fetch('../admin/inventory.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                            'Accept': 'application/json',
                        },
                        body: new URLSearchParams({
                            action: 'add_product',
                            name: `${refillProduct.size} LPG Cylinder`,
                            category: 'Cylinder Tanks',
                            brand: refillProduct.brand,
                            size: refillProduct.size,
                            variant_type: refillProduct.variant_type,
                            price: result.value.price,
                            stock_quantity: result.value.stock,
                            description: `Matching cylinder tank for ${refillProduct.name}`,
                            auto_create: 'true'
                        })
                    });

                    const rawResponse = await response.text();
                    let data;

                    try {
                        data = JSON.parse(rawResponse);
                    } catch (parseError) {
                        throw new Error(rawResponse.slice(0, 200) || 'Invalid JSON response from product endpoint.');
                    }
                    
                    if (data.success) {
                        const createdProduct = data.product || {
                            id: Date.now(),
                            name: `${refillProduct.size} LPG Cylinder`,
                            price: result.value.price,
                            category: 'cylinder_tanks',
                            stock: result.value.stock,
                            image: 'https://via.placeholder.com/150x150/3b82f6/ffffff?text=Product',
                            brand: refillProduct.brand,
                            size: refillProduct.size,
                            variant_type: refillProduct.variant_type
                        };

                        products.push(createdProduct);
                        updateVariantAndSizeFilters();
                        renderProducts(currentCategory, searchInput.value);
                        
                        Swal.fire({
                            icon: 'success',
                            title: 'Product Created!',
                            html: `
                                <div class="text-left">
                                    <p class="text-sm text-gray-700 mb-2">Matching cylinder product has been created successfully!</p>
                                    <p class="text-xs text-gray-600">You can now use "Refill Only" transaction type.</p>
                                </div>
                            `,
                            timer: 2000,
                            showConfirmButton: false
                        }).then(() => {
                            // Retry adding to cart with refill only
                            addToCart(refillProductId);
                        });
                    } else {
                        Swal.fire('Error', data.message || 'Failed to create product', 'error');
                    }
                } catch (error) {
                    Swal.fire('Error', 'Failed to create product: ' + error.message, 'error');
                }
            }
        };

        function addResolvedProductToCart(product, transactionMode = '') {
            const cartKey = getCartItemKey(product, transactionMode);
            const existingItem = cart.find(item => item.cart_key === cartKey);

            // Determine the correct price based on transaction mode
            let itemPrice = product.price;
            if (transactionMode === 'refill_only') {
                itemPrice = product.refill_price || product.price;
            } else if (transactionMode === 'buy_tank_refill') {
                itemPrice = product.tank_refill_price || product.price;
            }

            if (existingItem) {
                existingItem.quantity++;
            } else {
                cart.push({
                    ...product,
                    price: itemPrice,
                    quantity: 1,
                    cart_key: cartKey,
                    transaction_mode: transactionMode,
                    transaction_label: transactionModeLabels[transactionMode] || ''
                });
            }

            renderCart();
        }

        // Add to Cart
        window.addToCart = function(productId) {
            if (!cashierCanSell) {
                showTimeInRequiredAlert();
                return;
            }

            const product = products.find(p => p.id === productId);
            if (!product) {
                console.log('Product not found for ID:', productId);
                return;
            }

            console.log('Adding to cart - Product:', product);
            console.log('Category:', product.category);

            // Non-cylinder products add directly to cart
            if (String(product.category || '') !== 'cylinder_tanks') {
                console.log('Not a cylinder product, adding directly to cart');
                addResolvedProductToCart(product);
                return;
            }

            const refillPrice = product.refill_price || product.price;
                const tankRefillPrice = product.tank_refill_price || product.price;

                Swal.fire({
                    title: '🛢️ Select Transaction Type',
                    html: `
                    <div class="space-y-4 text-left">
                        <div class="rounded-xl border border-blue-200 bg-blue-50 p-3">
                            <p class="text-sm font-semibold text-blue-800">${product.name}</p>
                            <p class="text-xs text-blue-600">${[product.brand, product.variant_type, product.size].filter(v => v && v !== 'N/A').join(' | ') || '-'}</p>
                            <p class="text-xs text-blue-600 mt-1">Filled: ${product.filled_stock || 0} | Empty: ${product.empty_stock || 0}</p>
                        </div>

                        <div class="space-y-3">
                            <label class="block text-sm font-bold text-gray-700 uppercase tracking-wide">Transaction Type</label>

                            <!-- Option A: Refill Only -->
                            <label class="flex items-start gap-3 p-3 rounded-xl border-2 border-gray-200 hover:border-green-400 cursor-pointer transition-all">
                                <input type="radio" name="transactionMode" value="refill_only" class="mt-1 w-4 h-4 text-green-600 focus:ring-green-500">
                                <div class="flex-1">
                                    <div class="flex items-center justify-between">
                                        <div class="flex items-center gap-2">
                                            <span class="bg-green-100 text-green-700 px-2 py-0.5 rounded text-xs font-bold">A</span>
                                            <span class="font-semibold text-gray-800">Refill Only</span>
                                        </div>
                                        <span class="font-bold text-green-600">₱${refillPrice.toFixed(2)}</span>
                                    </div>
                                    <p class="text-xs text-gray-500 mt-1">Customer provides empty tank</p>
                                    <div class="flex gap-2 mt-2 text-xs">
                                        <span class="text-red-600 font-medium">Filled ↓ 1</span>
                                        <span class="text-gray-400">|</span>
                                        <span class="text-green-600 font-medium">Empty ↑ 1</span>
                                    </div>
                                </div>
                            </label>

                            <!-- Option B: Buy Tank + Refill -->
                            <label class="flex items-start gap-3 p-3 rounded-xl border-2 border-gray-200 hover:border-blue-400 cursor-pointer transition-all">
                                <input type="radio" name="transactionMode" value="buy_tank_refill" class="mt-1 w-4 h-4 text-blue-600 focus:ring-blue-500">
                                <div class="flex-1">
                                    <div class="flex items-center justify-between">
                                        <div class="flex items-center gap-2">
                                            <span class="bg-blue-100 text-blue-700 px-2 py-0.5 rounded text-xs font-bold">B</span>
                                            <span class="font-semibold text-gray-800">Buy Tank + Refill</span>
                                        </div>
                                        <span class="font-bold text-blue-600">₱${tankRefillPrice.toFixed(2)}</span>
                                    </div>
                                    <p class="text-xs text-gray-500 mt-1">Customer does not own tank</p>
                                    <div class="flex gap-2 mt-2 text-xs">
                                        <span class="text-red-600 font-medium">Filled ↓ 1</span>
                                        <span class="text-gray-400">|</span>
                                        <span class="text-gray-500 font-medium">Empty unchanged</span>
                                    </div>
                                </div>
                            </label>
                        </div>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Add to Cart',
                confirmButtonColor: '#2563eb',
                cancelButtonColor: '#6b7280',
                preConfirm: () => {
                    const selectedMode = document.querySelector('input[name="transactionMode"]:checked');
                    if (!selectedMode) {
                        Swal.showValidationMessage('Please select a transaction type (A or B).');
                        return false;
                    }
                    return selectedMode.value;
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    addResolvedProductToCart(product, result.value);
                }
            });
        };

        // Update Quantity
        window.updateQuantity = function(cartKey, change) {
            const item = cart.find(entry => entry.cart_key === cartKey);
            if (item) {
                item.quantity += change;
                if (item.quantity <= 0) {
                    cart = cart.filter(entry => entry.cart_key !== cartKey);
                }
            }
            renderCart();
        };

        // Remove from Cart
        window.removeFromCart = function(cartKey) {
            cart = cart.filter(item => item.cart_key !== cartKey);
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
                        <div class="flex-1 pr-2">
                            <h4 class="font-medium text-gray-800 text-sm">${item.name}</h4>
                            <p class="mt-1 text-[11px] text-gray-500">${[item.brand, item.variant_type, item.size].filter(v => v && v !== 'N/A').join(' | ') || '-'}</p>
                            ${item.transaction_label ? `<p class="mt-1 inline-flex rounded-full bg-blue-50 px-2 py-1 text-[11px] font-medium text-blue-700">${item.transaction_label}</p>` : ''}
                        </div>
                        <button onclick="removeFromCart('${item.cart_key}')" class="text-red-400 hover:text-red-600 ml-2">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                            </svg>
                        </button>
                    </div>
                    <div class="flex justify-between items-center">
                        <div class="flex items-center gap-2">
                            <button onclick="updateQuantity('${item.cart_key}', -1)" 
                                class="w-7 h-7 rounded-lg bg-gray-100 hover:bg-gray-200 flex items-center justify-center text-gray-600 font-medium transition-all">
                                -
                            </button>
                            <span class="w-8 text-center font-medium text-gray-800">${item.quantity}</span>
                            <button onclick="updateQuantity('${item.cart_key}', 1)" 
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

        brandFilter.addEventListener('change', () => {
            updateVariantAndSizeFilters();
            renderProducts(currentCategory, searchInput.value);
        });
        categoryFilter.addEventListener('change', () => {
            const selected = categoryFilter.value;
            currentCategory = selected || 'all';
            renderProducts(currentCategory, searchInput.value);
        });
        variantFilter.addEventListener('change', () => {
            renderProducts(currentCategory, searchInput.value);
        });
        sizeFilter.addEventListener('change', () => {
            renderProducts(currentCategory, searchInput.value);
        });

        updateVariantAndSizeFilters();

        enableDiscount.addEventListener('change', (e) => {
            discountEnabled = e.target.checked;
            discountSection.classList.toggle('hidden', !discountEnabled);
            if (!discountEnabled) {
                discountSelect.value = '';
                discountIdUpload.value = '';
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
            discountIdUpload.value = '';
            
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

        function getRequiredDiscountIdType() {
            if (!discountEnabled || !discountSelect.value || discountSelect.value === 'custom') {
                return '';
            }

            const selectedOption = discountSelect.options[discountSelect.selectedIndex];
            if (!selectedOption || selectedOption.dataset.requiresId !== '1') {
                return '';
            }

            return (selectedOption.dataset.idType || 'Discount').trim();
        }
        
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

        let customCustomerData = null;

        // Customer Selection
        customerSelect?.addEventListener('change', (e) => {
            if (e.target.value === 'walkin') {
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
                                <label class="block text-sm font-medium text-gray-700 mb-1">Address</label>
                                <input type="text" id="newCustomerAddress" class="w-full px-3 py-2 border border-gray-300 rounded-xl focus:outline-none focus:ring-2 focus:ring-primary-500" placeholder="Enter home address">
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
                        const address = document.getElementById('newCustomerAddress').value.trim();
                        if (!name) {
                            Swal.showValidationMessage('Please enter customer name');
                            return false;
                        }
                        return { name, phone, address };
                    }
                }).then((result) => {
                    if (result.isConfirmed) {
                        // Send customer data to server
                        const formData = new FormData();
                        formData.append('action', 'add_customer');
                        formData.append('name', result.value.name);
                        formData.append('phone', result.value.phone);
                        formData.append('address', result.value.address);

                        fetch(cashierEndpoint, {
                            method: 'POST',
                            body: formData
                        })
                        .then(response => response.json())
                        .then(data => {
                            if (data.success) {
                                // Add new customer option to dropdown
                                const newOption = document.createElement('option');
                                newOption.value = data.customer.id;
                                newOption.textContent = data.customer.name;
                                newOption.dataset.name = data.customer.name;
                                newOption.dataset.phone = data.customer.phone;
                                customerSelect.insertBefore(newOption, customerSelect.querySelector('option[value="walkin"]'));
                                customerSelect.value = data.customer.id;
                                customCustomerData = data.customer;
                                Swal.fire({
                                    icon: 'success',
                                    title: 'Customer Added!',
                                    text: `${data.customer.name} has been saved to the database.`,
                                    confirmButtonColor: '#2563eb',
                                    customClass: { popup: 'rounded-2xl' }
                                });
                            } else {
                                Swal.fire({
                                    icon: 'error',
                                    title: 'Error',
                                    text: data.message,
                                    confirmButtonColor: '#dc2626'
                                });
                                customerSelect.value = '';
                            }
                        })
                        .catch(error => {
                            Swal.fire({
                                icon: 'error',
                                title: 'Error',
                                text: 'Failed to add customer. Please try again.',
                                confirmButtonColor: '#dc2626'
                            });
                            customerSelect.value = '';
                        });
                    } else {
                        // Reset to empty if cancelled
                        customCustomerData = null;
                        customerSelect.value = '';
                    }
                });
            } else {
                customCustomerData = null;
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
            if (!cashierCanSell) {
                showTimeInRequiredAlert();
                return;
            }

            if (cart.length === 0) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Cart Empty',
                    text: 'Please add items to cart first.',
                    confirmButtonColor: '#2563eb'
                });
                return;
            }

            if (!customerSelect.value || customerSelect.value === 'walkin') {
                Swal.fire({
                    icon: 'warning',
                    title: 'Customer Required',
                    text: 'Please select a customer or add a walk-in customer before completing the transaction.',
                    confirmButtonColor: '#2563eb'
                });
                return;
            }

            const selectedCustomerOption = customerSelect.options[customerSelect.selectedIndex] || null;
            const selectedCustomerName = (selectedCustomerOption?.text || '').trim();
            const requiredDiscountIdType = getRequiredDiscountIdType();

            if (requiredDiscountIdType && !discountIdUpload.files[0]) {
                Swal.fire({
                    icon: 'warning',
                    title: `${requiredDiscountIdType} ID Required`,
                    text: `Please upload ${requiredDiscountIdType} ID before completing the transaction.`,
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
                    amount: ewalletAmountVal
                };
            } else if (currentPaymentType === 'split') {
                const splitCashAmount = parseFloat(splitCash.value) || 0;
                const splitEwalletAmount = parseFloat(splitEwallet.value) || 0;
                const totalPaid = splitCashAmount + splitEwalletAmount;
                isValidPayment = totalPaid >= total;
                paymentDetails = { 
                    cash: splitCashAmount,
                    ewallet: splitEwalletAmount
                };
            } else if (currentPaymentType === 'credit') {
                const downpayment = parseFloat(creditDownpayment.value) || 0;
                isValidPayment = true; // Credit is always valid
                paymentDetails = { 
                    downpayment: downpayment,
                    customer_name: selectedCustomerName,
                    notes: '',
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
            formData.append('customer_id', customerSelect.value && customerSelect.value !== 'walkin' ? customerSelect.value : '');
            const customerName = selectedCustomerName || 'Walk-in Customer';

            formData.append('customer_name', customerName);
            formData.append('customer_phone', '');
            formData.append('delivery_address', '');
            formData.append('subtotal', getCartTotal().subtotalValue);
            formData.append('discount_amount', getCartTotal().discountValue);
            formData.append('total_amount', total);
            formData.append('payment_type', currentPaymentType);
            formData.append('payment_details', JSON.stringify(paymentDetails));
            formData.append('order_notes', '');
            formData.append('discount_reason', discountReason.value);
            
            if (discountIdUpload.files[0]) {
                formData.append('discount_id', discountIdUpload.files[0]);
            }

            // Send to server
            fetch(cashierEndpoint, {
                method: 'POST',
                body: formData
            })
            .then(async response => {
                const text = await response.text();

                if (!response.ok) {
                    const responsePreview = text.trim().slice(0, 200);
                    throw new Error(`Transaction request failed (${response.status}). ${responsePreview || 'No response details returned.'}`);
                }

                return text;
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
