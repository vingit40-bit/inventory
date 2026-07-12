<?php
session_start();

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || ($_SESSION['user_role'] ?? '') !== 'cashier') {
    header('Location: ../index.php');
    exit();
}

require_once '../config/connect.php';

$branchId = (int) ($_SESSION['user_branch_id'] ?? 0);
$branchName = trim((string) ($_SESSION['user_branch_name'] ?? ''));
$cashierName = trim((string) ($_SESSION['user_name'] ?? 'Cashier'));
$errors = [];

function respondJson($success, $message, $extra = [])
{
    header('Content-Type: application/json');
    echo json_encode(array_merge(['success' => $success, 'message' => $message], $extra));
    exit();
}

function ensureInventoryTables($conn)
{
    static $done = false;
    if ($done) return true;
    $done = true;

    $inventorySql = "CREATE TABLE IF NOT EXISTS inventory_items (
        id INT AUTO_INCREMENT PRIMARY KEY,
        product_id INT NOT NULL,
        branch_id INT NOT NULL,
        quantity INT NOT NULL DEFAULT 0,
        filled_quantity INT NOT NULL DEFAULT 0,
        empty_quantity INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY unique_product_branch (product_id, branch_id),
        KEY idx_inventory_branch (branch_id),
        CONSTRAINT fk_inventory_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
        CONSTRAINT fk_inventory_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

    $movementSql = "CREATE TABLE IF NOT EXISTS stock_movements (
        id INT AUTO_INCREMENT PRIMARY KEY,
        action_type ENUM('Stock In', 'Stock Out', 'Transfer', 'Adjustment', 'Repair') NOT NULL DEFAULT 'Transfer',
        product_id INT NOT NULL,
        source_branch_id INT DEFAULT NULL,
        destination_branch_id INT DEFAULT NULL,
        quantity INT NOT NULL DEFAULT 0,
        remarks TEXT DEFAULT NULL,
        user_id INT DEFAULT NULL,
        user_name VARCHAR(100) DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_movements_product (product_id),
        KEY idx_movements_source_branch (source_branch_id),
        KEY idx_movements_destination_branch (destination_branch_id),
        CONSTRAINT fk_movements_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
        CONSTRAINT fk_movements_source_branch FOREIGN KEY (source_branch_id) REFERENCES branches(id) ON DELETE SET NULL,
        CONSTRAINT fk_movements_destination_branch FOREIGN KEY (destination_branch_id) REFERENCES branches(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

    if ($conn->query($inventorySql) !== true || $conn->query($movementSql) !== true) {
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

function normalizeInventoryCategoryKey($category)
{
    $value = strtolower(trim((string) $category));
    if (strpos($value, 'cylinder') !== false || strpos($value, 'empty') !== false) return 'cylinder_tanks';
    if (strpos($value, 'refill') !== false || strpos($value, 'filled') !== false) return 'lpg_refill_only';
    if (strpos($value, 'accessor') !== false) return 'accessories';
    return 'other';
}

// Add this missing function for JavaScript
function getInventoryTypeForJS($category)
{
    $value = strtolower(trim((string) $category));
    if (strpos($value, 'cylinder') !== false || strpos($value, 'empty') !== false) return 'cylinder_tanks';
    if (strpos($value, 'refill') !== false || strpos($value, 'filled') !== false) return 'lpg_refill_only';
    return 'other';
}

function productStockBreakdown($category, $stockQuantity, $emptyQuantity, $filledQuantity)
{
    $categoryKey = normalizeInventoryCategoryKey($category);
    $stockQuantity = max((int) $stockQuantity, 0);
    $emptyQuantity = max((int) $emptyQuantity, 0);
    $filledQuantity = max((int) $filledQuantity, 0);

    if ($categoryKey === 'cylinder_tanks') {
        if ($emptyQuantity === 0 && $filledQuantity === 0 && $stockQuantity > 0) {
            $emptyQuantity = $stockQuantity;
        }
        return [
            'quantity' => max($stockQuantity, $emptyQuantity + $filledQuantity),
            'filled_quantity' => $filledQuantity,
            'empty_quantity' => $emptyQuantity,
        ];
    }

    if ($categoryKey === 'lpg_refill_only') {
        return [
            'quantity' => $stockQuantity,
            'filled_quantity' => $stockQuantity,
            'empty_quantity' => 0,
        ];
    }

    return [
        'quantity' => $stockQuantity,
        'filled_quantity' => 0,
        'empty_quantity' => 0,
    ];
}

function ensureProductCylinderColumns($conn)
{
    static $done = false;
    if ($done) return true;
    $done = true;

    $columnDefinitions = [
        'empty_stock_quantity' => "ALTER TABLE products ADD COLUMN empty_stock_quantity INT NOT NULL DEFAULT 0 AFTER stock_quantity",
        'filled_stock_quantity' => "ALTER TABLE products ADD COLUMN filled_stock_quantity INT NOT NULL DEFAULT 0 AFTER empty_stock_quantity",
        'empty_min_stock' => "ALTER TABLE products ADD COLUMN empty_min_stock INT NOT NULL DEFAULT 0 AFTER filled_stock_quantity",
        'filled_min_stock' => "ALTER TABLE products ADD COLUMN filled_min_stock INT NOT NULL DEFAULT 0 AFTER empty_min_stock",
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

function getPrimaryBranchId($conn)
{
    $result = $conn->query("SELECT id FROM branches ORDER BY CASE WHEN LOWER(branch_name) = 'main branch' THEN 0 ELSE 1 END, id LIMIT 1");
    $row = $result ? $result->fetch_assoc() : null;
    return (int) ($row['id'] ?? 0);
}

function ensureSeededInventory($conn)
{
    $primaryBranchId = getPrimaryBranchId($conn);
    if ($primaryBranchId <= 0) return;

    $result = $conn->query("SELECT id, category, stock_quantity, empty_stock_quantity, filled_stock_quantity FROM products");
    if (!$result) return;

    $checkStmt = $conn->prepare("SELECT COUNT(*) AS item_count FROM inventory_items WHERE product_id = ?");
    $insertStmt = $conn->prepare("INSERT INTO inventory_items (product_id, branch_id, quantity, filled_quantity, empty_quantity) VALUES (?, ?, ?, ?, ?)");

    while ($row = $result->fetch_assoc()) {
        $productId = (int) $row['id'];
        $breakdown = productStockBreakdown(
            $row['category'] ?? '',
            $row['stock_quantity'] ?? 0,
            $row['empty_stock_quantity'] ?? 0,
            $row['filled_stock_quantity'] ?? 0
        );
        $checkStmt->bind_param('i', $productId);
        $checkStmt->execute();
        $checkRow = $checkStmt->get_result()->fetch_assoc();
        if ((int) ($checkRow['item_count'] ?? 0) === 0) {
            $insertStmt->bind_param('iiiii', $productId, $primaryBranchId, $breakdown['quantity'], $breakdown['filled_quantity'], $breakdown['empty_quantity']);
            $insertStmt->execute();
        }
    }

    $checkStmt->close();
    $insertStmt->close();
}

function fetchProducts($conn, $branchId)
{
    $products = [];
    if (!ensureProductCylinderColumns($conn)) return $products;

    $stmt = $conn->prepare("
        SELECT p.id, p.name, p.category, p.brand, p.size, p.variant_type, p.price, p.description, p.image,
               p.empty_min_stock, p.filled_min_stock,
               COALESCE(ii.quantity, 0) AS stock_quantity,
               COALESCE(ii.empty_quantity, 0) AS empty_stock_quantity,
               COALESCE(ii.filled_quantity, 0) AS filled_stock_quantity
        FROM products p
        LEFT JOIN inventory_items ii ON ii.product_id = p.id AND ii.branch_id = ?
        ORDER BY p.name
    ");
    if (!$stmt) return $products;

    $stmt->bind_param('i', $branchId);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $products[] = [
            'id' => (int) ($row['id'] ?? 0),
            'name' => (string) ($row['name'] ?? ''),
            'category' => (string) ($row['category'] ?? 'Uncategorized'),
            'brand' => (string) ($row['brand'] ?? ''),
            'size' => (string) ($row['size'] ?? ''),
            'variant_type' => (string) ($row['variant_type'] ?? ''),
            'price' => (float) ($row['price'] ?? 0),
            'description' => (string) ($row['description'] ?? ''),
            'image' => trim((string) ($row['image'] ?? '')) !== '' ? (string) $row['image'] : '../assets/logo/logo.png',
            'stock_quantity' => (int) ($row['stock_quantity'] ?? 0),
            'empty_stock_quantity' => (int) ($row['empty_stock_quantity'] ?? 0),
            'filled_stock_quantity' => (int) ($row['filled_stock_quantity'] ?? 0),
            'empty_min_stock' => (int) ($row['empty_min_stock'] ?? 0),
            'filled_min_stock' => (int) ($row['filled_min_stock'] ?? 0),
        ];
    }

    $stmt->close();
    return $products;
}

if (!ensureInventoryTables($conn)) {
    $errors[] = 'Unable to prepare inventory tables.';
}
if (!ensureProductCylinderColumns($conn)) {
    $errors[] = 'Unable to prepare cylinder stock columns.';
}
if (empty($errors)) {
    ensureSeededInventory($conn);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($branchId <= 0) respondJson(false, 'This cashier account has no assigned branch.');
    if (!ensureInventoryTables($conn)) respondJson(false, 'Unable to prepare inventory tables.');

    $action = $_POST['action'] ?? '';
    $productId = (int) ($_POST['product_id'] ?? 0);
    $emptyQuantity = (int) ($_POST['empty_quantity'] ?? 0);
    $filledQuantity = (int) ($_POST['filled_quantity'] ?? 0);
    $adjustment = $_POST['adjustment_type'] ?? '';
    $remarks = trim((string) ($_POST['remarks'] ?? ''));
    $sourceType = $_POST['source_type'] ?? 'warehouse';
    $sourceBranchIdRaw = $_POST['source_branch_id'] ?? null;
    $selectedSourceBranchId = $sourceBranchIdRaw !== null && $sourceBranchIdRaw !== '' ? (int) $sourceBranchIdRaw : null;

    if ($action !== 'stock_adjustment' || $productId <= 0) {
        respondJson(false, 'Please enter a valid stock adjustment.');
    }
    if (!in_array($adjustment, ['stock_in', 'stock_out'], true)) {
        respondJson(false, 'Invalid stock action.');
    }
    
    // Validate quantities based on adjustment type
    if ($adjustment === 'stock_in' && $filledQuantity <= 0) {
        respondJson(false, 'Please enter a valid filled tank quantity for stock in.');
    }
    if ($adjustment === 'stock_out' && $emptyQuantity <= 0) {
        respondJson(false, 'Please enter a valid empty tank quantity for stock out.');
    }

    $productStmt = $conn->prepare("SELECT id, name, category, brand, size, variant_type FROM products WHERE id = ?");
    $productStmt->bind_param('i', $productId);
    $productStmt->execute();
    $selectedProduct = $productStmt->get_result()->fetch_assoc();
    $productStmt->close();
    if (!$selectedProduct) respondJson(false, 'Product not found.');

    $conn->begin_transaction();
    try {
        $pid = (int)$selectedProduct['id'];
        $categoryKey = normalizeInventoryCategoryKey($selectedProduct['category'] ?? '');
        
        // Handle different product types
        if ($categoryKey === 'lpg_refill_only') {
            // For LPG Refill Only products, use filled_quantity
            $updateQuantity = $adjustment === 'stock_in' ? $filledQuantity : $filledQuantity;
            
            if ($adjustment === 'stock_in') {
                $updateStmt = $conn->prepare("
                    UPDATE inventory_items 
                    SET filled_quantity = filled_quantity + ?, quantity = quantity + ?
                    WHERE product_id = ? AND branch_id = ?
                ");
            } else {
                // Stock Out for refill -> check filled stock
                $checkStmt = $conn->prepare("SELECT filled_quantity FROM inventory_items WHERE product_id = ? AND branch_id = ? FOR UPDATE");
                $checkStmt->bind_param('ii', $pid, $branchId);
                $checkStmt->execute();
                $currentStock = $checkStmt->get_result()->fetch_assoc();
                $checkStmt->close();
                
                if (!$currentStock || $currentStock['filled_quantity'] < $filledQuantity) {
                    throw new RuntimeException('Not enough filled stock available for: ' . $selectedProduct['name']);
                }
                
                $updateStmt = $conn->prepare("
                    UPDATE inventory_items 
                    SET filled_quantity = filled_quantity - ?, quantity = quantity - ?
                    WHERE product_id = ? AND branch_id = ?
                ");
            }
            
            if ($updateStmt) {
                $updateStmt->bind_param('iiii', $updateQuantity, $updateQuantity, $pid, $branchId);
                $updateStmt->execute();
                $updateStmt->close();
            }
            
        } elseif ($categoryKey === 'cylinder_tanks') {
            // For Cylinder Tanks: Handle both empty and filled quantities
            if ($adjustment === 'stock_in') {
                // STOCK-IN: Add new tanks (no conversion needed)
                if ($filledQuantity > 0) {
                    // Add filled tanks directly (new tanks from supplier)
                    $updateStmt = $conn->prepare("
                        UPDATE inventory_items 
                        SET filled_quantity = filled_quantity + ?, quantity = quantity + ?
                        WHERE product_id = ? AND branch_id = ?
                    ");
                    $updateStmt->bind_param('iiii', $filledQuantity, $filledQuantity, $pid, $branchId);
                    $updateStmt->execute();
                    $updateStmt->close();
                }
                
                if ($emptyQuantity > 0) {
                    // Add empty tanks
                    $updateStmt = $conn->prepare("
                        UPDATE inventory_items 
                        SET empty_quantity = empty_quantity + ?, quantity = quantity + ?
                        WHERE product_id = ? AND branch_id = ?
                    ");
                    $updateStmt->bind_param('iiii', $emptyQuantity, $emptyQuantity, $pid, $branchId);
                    $updateStmt->execute();
                    $updateStmt->close();
                }
                
            } else {
                // STOCK-OUT: Remove tanks
                if ($emptyQuantity > 0 || $filledQuantity > 0) {
                    // Check both empty and filled quantities in a single query to avoid race conditions
                    $checkStmt = $conn->prepare("SELECT empty_quantity, filled_quantity FROM inventory_items WHERE product_id = ? AND branch_id = ? FOR UPDATE");
                    $checkStmt->bind_param('ii', $pid, $branchId);
                    $checkStmt->execute();
                    $currentStock = $checkStmt->get_result()->fetch_assoc();
                    $checkStmt->close();
                    
                    if (!$currentStock) {
                        // Create inventory record automatically if it doesn't exist
                        $insertStmt = $conn->prepare("INSERT INTO inventory_items (product_id, branch_id, quantity, filled_quantity, empty_quantity) VALUES (?, ?, 0, 0, 0)");
                        $insertStmt->bind_param('ii', $pid, $branchId);
                        $insertStmt->execute();
                        $insertStmt->close();
                        
                        // Set initial stock values to 0 for validation
                        $currentStock = ['empty_quantity' => 0, 'filled_quantity' => 0];
                    }
                    
                    // Validate empty tanks
                    if ($emptyQuantity > 0 && $currentStock['empty_quantity'] < $emptyQuantity) {
                        throw new RuntimeException('Not enough empty tanks available for: ' . $selectedProduct['name'] . ' (Available: ' . $currentStock['empty_quantity'] . ', Requested: ' . $emptyQuantity . ')');
                    }
                    
                    // Validate filled tanks
                    if ($filledQuantity > 0 && $currentStock['filled_quantity'] < $filledQuantity) {
                        throw new RuntimeException('Not enough filled tanks available for: ' . $selectedProduct['name'] . ' (Available: ' . $currentStock['filled_quantity'] . ', Requested: ' . $filledQuantity . ')');
                    }
                    
                    // Update quantities in a single query
                    $updateFields = [];
                    $updateParams = [];
                    $paramTypes = '';
                    
                    if ($emptyQuantity > 0) {
                        $updateFields[] = "empty_quantity = empty_quantity - ?";
                        $updateParams[] = $emptyQuantity;
                        $paramTypes .= 'i';
                    }
                    
                    if ($filledQuantity > 0) {
                        $updateFields[] = "filled_quantity = filled_quantity - ?";
                        $updateParams[] = $filledQuantity;
                        $paramTypes .= 'i';
                    }
                    
                    // Calculate total quantity reduction
                    $totalReduction = $emptyQuantity + $filledQuantity;
                    $updateFields[] = "quantity = quantity - ?";
                    $updateParams[] = $totalReduction;
                    $paramTypes .= 'i';
                    
                    $updateParams[] = $pid;
                    $updateParams[] = $branchId;
                    $paramTypes .= 'ii';
                    
                    $updateSql = "UPDATE inventory_items SET " . implode(', ', $updateFields) . " WHERE product_id = ? AND branch_id = ?";
                    $updateStmt = $conn->prepare($updateSql);
                    $updateStmt->bind_param($paramTypes, ...$updateParams);
                    $updateStmt->execute();
                    $updateStmt->close();
                }
            }
        } else {
            // Regular products (accessories, etc.)
            $updateQuantity = $adjustment === 'stock_in' ? $filledQuantity : $emptyQuantity;
            
            if ($adjustment === 'stock_in') {
                $updateStmt = $conn->prepare("UPDATE inventory_items SET quantity = quantity + ? WHERE product_id = ? AND branch_id = ?");
                $updateStmt->bind_param('iii', $updateQuantity, $pid, $branchId);
            } else {
                $checkStmt = $conn->prepare("SELECT quantity FROM inventory_items WHERE product_id = ? AND branch_id = ? FOR UPDATE");
                $checkStmt->bind_param('ii', $pid, $branchId);
                $checkStmt->execute();
                $currentStock = $checkStmt->get_result()->fetch_assoc();
                $checkStmt->close();
                
                if (!$currentStock || $currentStock['quantity'] < $updateQuantity) {
                    throw new RuntimeException('Not enough stock available for: ' . $selectedProduct['name']);
                }
                
                $updateStmt = $conn->prepare("UPDATE inventory_items SET quantity = quantity - ? WHERE product_id = ? AND branch_id = ?");
                $updateStmt->bind_param('iii', $updateQuantity, $pid, $branchId);
            }
            
            if ($updateStmt) {
                $updateStmt->execute();
                $updateStmt->close();
            }
        }
        
        // Handle case where no inventory record exists
        $checkExists = $conn->prepare("SELECT id FROM inventory_items WHERE product_id = ? AND branch_id = ?");
        $checkExists->bind_param('ii', $pid, $branchId);
        $checkExists->execute();
        if ($checkExists->get_result()->num_rows === 0 && $adjustment === 'stock_in') {
            $insertStmt = $conn->prepare("INSERT INTO inventory_items (product_id, branch_id, quantity, filled_quantity, empty_quantity) VALUES (?, ?, 0, 0, 0)");
            $insertStmt->bind_param('ii', $pid, $branchId);
            $insertStmt->execute();
            $insertStmt->close();
            
            // Re-run the update after insert
            if ($categoryKey === 'lpg_refill_only') {
                $updateStmt = $conn->prepare("UPDATE inventory_items SET filled_quantity = filled_quantity + ?, quantity = quantity + ? WHERE product_id = ? AND branch_id = ?");
                $updateStmt->bind_param('iiii', $filledQuantity, $filledQuantity, $pid, $branchId);
                $updateStmt->execute();
                $updateStmt->close();
            } elseif ($categoryKey === 'cylinder_tanks') {
                if ($filledQuantity > 0) {
                    // Add filled tanks directly (new tanks from supplier)
                    $updateStmt = $conn->prepare("UPDATE inventory_items SET filled_quantity = filled_quantity + ?, quantity = quantity + ? WHERE product_id = ? AND branch_id = ?");
                    $updateStmt->bind_param('iiii', $filledQuantity, $filledQuantity, $pid, $branchId);
                    $updateStmt->execute();
                    $updateStmt->close();
                }
                if ($emptyQuantity > 0) {
                    // Add empty tanks
                    $updateStmt = $conn->prepare("UPDATE inventory_items SET empty_quantity = empty_quantity + ?, quantity = quantity + ? WHERE product_id = ? AND branch_id = ?");
                    $updateStmt->bind_param('iiii', $emptyQuantity, $emptyQuantity, $pid, $branchId);
                    $updateStmt->execute();
                    $updateStmt->close();
                }
            } else {
                $updateQuantity = $filledQuantity > 0 ? $filledQuantity : $emptyQuantity;
                $updateStmt = $conn->prepare("UPDATE inventory_items SET quantity = quantity + ? WHERE product_id = ? AND branch_id = ?");
                $updateStmt->bind_param('iii', $updateQuantity, $pid, $branchId);
                $updateStmt->execute();
                $updateStmt->close();
            }
        }
        $checkExists->close();

        // Sync product table with inventory
        $syncStmt = $conn->prepare("
            UPDATE products p
            JOIN inventory_items ii ON ii.product_id = p.id AND ii.branch_id = ?
            SET p.stock_quantity = ii.quantity,
                p.filled_stock_quantity = ii.filled_quantity,
                p.empty_stock_quantity = ii.empty_quantity
            WHERE p.id = ?
        ");
        $syncStmt->bind_param('ii', $branchId, $pid);
        $syncStmt->execute();
        $syncStmt->close();

        // Log stock movement
        $sourceBranchId = $adjustment === 'stock_out' ? $branchId : null;
        $destinationBranchId = $adjustment === 'stock_in' ? $branchId : null;

        // If this is a branch-to-branch transfer, use 'Transfer' action_type and set both branches
        // For Stock Out: from current branch -> selected branch
        // For Stock In: from selected branch -> current branch
        if ($sourceType === 'branch' && $selectedSourceBranchId && $selectedSourceBranchId > 0) {
            $movementType = 'Transfer';
            if ($adjustment === 'stock_out') {
                $destinationBranchId = $selectedSourceBranchId;
                
                // Add stock to destination branch (automatic branch transfer)
                // Ensure inventory record exists for destination branch
                $destCheckStmt = $conn->prepare("SELECT id FROM inventory_items WHERE product_id = ? AND branch_id = ?");
                $destCheckStmt->bind_param('ii', $pid, $destinationBranchId);
                $destCheckStmt->execute();
                $destExists = $destCheckStmt->get_result()->num_rows > 0;
                $destCheckStmt->close();
                
                if (!$destExists) {
                    $destInsertStmt = $conn->prepare("INSERT INTO inventory_items (product_id, branch_id, quantity, filled_quantity, empty_quantity) VALUES (?, ?, 0, 0, 0)");
                    $destInsertStmt->bind_param('ii', $pid, $destinationBranchId);
                    $destInsertStmt->execute();
                    $destInsertStmt->close();
                }
                
                // Update destination branch inventory
                $destUpdateFields = [];
                $destUpdateParams = [];
                $destParamTypes = '';
                
                if ($emptyQuantity > 0) {
                    $destUpdateFields[] = "empty_quantity = empty_quantity + ?";
                    $destUpdateParams[] = $emptyQuantity;
                    $destParamTypes .= 'i';
                }
                
                if ($filledQuantity > 0) {
                    $destUpdateFields[] = "filled_quantity = filled_quantity + ?";
                    $destUpdateParams[] = $filledQuantity;
                    $destParamTypes .= 'i';
                }
                
                $totalAdd = $emptyQuantity + $filledQuantity;
                $destUpdateFields[] = "quantity = quantity + ?";
                $destUpdateParams[] = $totalAdd;
                $destParamTypes .= 'i';
                
                $destUpdateParams[] = $pid;
                $destUpdateParams[] = $destinationBranchId;
                $destParamTypes .= 'ii';
                
                $destUpdateSql = "UPDATE inventory_items SET " . implode(', ', $destUpdateFields) . " WHERE product_id = ? AND branch_id = ?";
                $destUpdateStmt = $conn->prepare($destUpdateSql);
                $destUpdateStmt->bind_param($destParamTypes, ...$destUpdateParams);
                $destUpdateStmt->execute();
                $destUpdateStmt->close();
                
            } elseif ($adjustment === 'stock_in') {
                $sourceBranchId = $selectedSourceBranchId;
                
                // Remove stock from source branch (they sent tanks to current branch)
                // Check if source branch has enough inventory
                $srcCheckStmt = $conn->prepare("SELECT empty_quantity, filled_quantity FROM inventory_items WHERE product_id = ? AND branch_id = ? FOR UPDATE");
                $srcCheckStmt->bind_param('ii', $pid, $sourceBranchId);
                $srcCheckStmt->execute();
                $srcStock = $srcCheckStmt->get_result()->fetch_assoc();
                $srcCheckStmt->close();
                
                if ($srcStock) {
                    // Validate source branch has enough stock
                    if ($emptyQuantity > 0 && $srcStock['empty_quantity'] < $emptyQuantity) {
                        throw new RuntimeException('Source branch does not have enough empty tanks available. Available: ' . $srcStock['empty_quantity'] . ', Requested: ' . $emptyQuantity);
                    }
                    if ($filledQuantity > 0 && $srcStock['filled_quantity'] < $filledQuantity) {
                        throw new RuntimeException('Source branch does not have enough filled tanks available. Available: ' . $srcStock['filled_quantity'] . ', Requested: ' . $filledQuantity);
                    }
                    
                    // Decrease source branch inventory
                    $srcUpdateFields = [];
                    $srcUpdateParams = [];
                    $srcParamTypes = '';
                    
                    if ($emptyQuantity > 0) {
                        $srcUpdateFields[] = "empty_quantity = empty_quantity - ?";
                        $srcUpdateParams[] = $emptyQuantity;
                        $srcParamTypes .= 'i';
                    }
                    
                    if ($filledQuantity > 0) {
                        $srcUpdateFields[] = "filled_quantity = filled_quantity - ?";
                        $srcUpdateParams[] = $filledQuantity;
                        $srcParamTypes .= 'i';
                    }
                    
                    $totalRemove = $emptyQuantity + $filledQuantity;
                    $srcUpdateFields[] = "quantity = quantity - ?";
                    $srcUpdateParams[] = $totalRemove;
                    $srcParamTypes .= 'i';
                    
                    $srcUpdateParams[] = $pid;
                    $srcUpdateParams[] = $sourceBranchId;
                    $srcParamTypes .= 'ii';
                    
                    $srcUpdateSql = "UPDATE inventory_items SET " . implode(', ', $srcUpdateFields) . " WHERE product_id = ? AND branch_id = ?";
                    $srcUpdateStmt = $conn->prepare($srcUpdateSql);
                    $srcUpdateStmt->bind_param($srcParamTypes, ...$srcUpdateParams);
                    $srcUpdateStmt->execute();
                    $srcUpdateStmt->close();
                }
            }
        } else {
            // Regular stock movements (not branch-to-branch transfers)
            $movementType = $adjustment === 'stock_in' ? 'Stock In' : 'Stock Out';
        }
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        
        // Add quantity details to remarks for cylinder products
        $fullRemarks = $remarks;
        if ($categoryKey === 'cylinder_tanks') {
            $quantityInfo = [];
            if ($emptyQuantity > 0) $quantityInfo[] = "Empty: $emptyQuantity";
            if ($filledQuantity > 0) $quantityInfo[] = "Filled: $filledQuantity";
            if (!empty($quantityInfo)) {
                $fullRemarks = "[" . implode(', ', $quantityInfo) . "] " . $remarks;
            }
        }

        $totalQuantity = $emptyQuantity + $filledQuantity;
        $movementStmt = $conn->prepare("
            INSERT INTO stock_movements (action_type, product_id, source_branch_id, destination_branch_id, quantity, remarks, user_id, user_name)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $movementStmt->bind_param('siiiisis', $movementType, $pid, $sourceBranchId, $destinationBranchId, $totalQuantity, $fullRemarks, $userId, $cashierName);
        $movementStmt->execute();
        $movementStmt->close();

        // Get updated stock info
        $freshStmt = $conn->prepare("SELECT quantity, filled_quantity, empty_quantity FROM inventory_items WHERE product_id = ? AND branch_id = ?");
        $freshStmt->bind_param('ii', $pid, $branchId);
        $freshStmt->execute();
        $freshRow = $freshStmt->get_result()->fetch_assoc();
        $freshStmt->close();
        
        $updatedProducts = [[
            'id' => $pid,
            'stock_quantity' => (int) ($freshRow['quantity'] ?? 0),
            'filled_stock_quantity' => (int) ($freshRow['filled_quantity'] ?? 0),
            'empty_stock_quantity' => (int) ($freshRow['empty_quantity'] ?? 0),
        ]];

        $conn->commit();
        
        // Check for low stock and send alerts if needed
        $currentStock = (int) ($freshRow['quantity'] ?? 0);
        $currentFilled = (int) ($freshRow['filled_quantity'] ?? 0);
        $productName = getProductById($conn, $pid)['name'] ?? 'Unknown Product';
        
        if (($currentStock <= 10 || $currentFilled <= 5) && $adjustment === 'stock_out') {
            // Send low stock alert
            sendLowStockAlert($conn, $pid, $productName, $branchId, $currentStock, $currentFilled);
        }
        
        $successMessage = $adjustment === 'stock_in' 
            ? "Stock added successfully. " . ($categoryKey === 'cylinder_tanks' ? 
                ($filledQuantity > 0 && $emptyQuantity > 0 ? "Added $filledQuantity filled tank(s) and $emptyQuantity empty tank(s)." : 
                 ($filledQuantity > 0 ? "Added $filledQuantity filled tank(s)." : 
                  ($emptyQuantity > 0 ? "Added $emptyQuantity empty tank(s)." : ""))) : "")
            : "Stock removed successfully. " . ($categoryKey === 'cylinder_tanks' ? 
                ($emptyQuantity > 0 && $filledQuantity > 0 ? "Dispatched $emptyQuantity empty tank(s) and $filledQuantity filled tank(s)." : 
                 ($emptyQuantity > 0 ? "Dispatched $emptyQuantity empty tank(s)." : 
                  ($filledQuantity > 0 ? "Dispatched $filledQuantity filled tank(s)." : ""))) : "");
            
        respondJson(true, $successMessage, [
            'product' => ['id' => $productId, 'stock_quantity' => $updatedProducts[0]['stock_quantity']],
            'products' => $updatedProducts
        ]);
        
    } catch (Throwable $e) {
        $conn->rollback();
        respondJson(false, $e->getMessage());
    }
}

$products = ($branchId > 0 && empty($errors)) ? fetchProducts($conn, $branchId) : [];
$hasBranch = $branchId > 0;

$branches = [];
$branchResult = $conn->query("SELECT id, branch_name FROM branches ORDER BY branch_name");
if ($branchResult) {
    while ($row = $branchResult->fetch_assoc()) {
        $branches[] = [
            'id' => (int) ($row['id'] ?? 0),
            'branch_name' => (string) ($row['branch_name'] ?? ''),
        ];
    }
}

// Pass inventory type mapping to JavaScript
$inventoryTypes = [];
foreach ($products as $product) {
    $inventoryTypes[$product['id']] = getInventoryTypeForJS($product['category']);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tin&mig - Cashier Inventory</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <script>
        tailwind.config = { theme: { extend: { fontFamily: { poppins: ['Poppins', 'sans-serif'] } } } };
    </script>
    <style>
        * { font-family: 'Poppins', sans-serif; }
        .sidebar { transform: translateX(-100%); transition: transform .3s ease-in-out; }
        .sidebar.open { transform: translateX(0); }
        .sidebar-overlay { opacity: 0; visibility: hidden; transition: opacity .3s ease-in-out, visibility .3s ease-in-out; }
        .sidebar-overlay.open { opacity: 1; visibility: visible; }
    </style>
</head>
<body class="bg-gray-100 min-h-screen">
    <div id="sidebarOverlay" class="sidebar-overlay fixed inset-0 bg-black/50 z-40"></div>
    <?php $cashierNavActive = 'inventory'; include '../includes/cashiersidebar.php'; ?>

    <div class="bg-white border-b shadow-sm">
        <div class="p-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div class="flex items-center gap-3">
                <button id="menuToggle" class="p-2 hover:bg-gray-100 rounded-lg">
                    <svg class="w-6 h-6 text-gray-700" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path></svg>
                </button>
                <img src="../assets/logo/logo.png" alt="Tin&mig Logo" class="h-10 w-auto">
                <div>
                    <h1 class="text-xl font-bold text-gray-800">Inventory Management</h1>
                    <p class="text-xs text-gray-500">Branch: <?php echo htmlspecialchars($branchName !== '' ? $branchName : 'Not Assigned'); ?></p>
                </div>
            </div>
            <div class="text-sm text-gray-500 sm:text-right"><span class="font-medium">Cashier:</span> <?php echo htmlspecialchars($cashierName); ?></div>
        </div>
    </div>

    <div class="p-4 lg:p-6">
        <?php if (!$hasBranch): ?>
            <div class="mb-6 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">This cashier account has no assigned branch yet.</div>
        <?php endif; ?>
        <?php if (!empty($errors)): ?>
            <div class="mb-6 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700"><?php echo htmlspecialchars(implode(' ', $errors)); ?></div>
        <?php endif; ?>

        <div class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-6">
            <div class="bg-white rounded-2xl p-4 border"><p class="text-xs text-gray-500">Total Products</p><p id="totalProducts" class="text-2xl font-bold text-gray-800">0</p></div>
            <div class="bg-white rounded-2xl p-4 border"><p class="text-xs text-gray-500">In Stock</p><p id="inStock" class="text-2xl font-bold text-gray-800">0</p></div>
            <div class="bg-white rounded-2xl p-4 border"><p class="text-xs text-gray-500">Low Stock</p><p id="lowStock" class="text-2xl font-bold text-gray-800">0</p></div>
            <div class="bg-white rounded-2xl p-4 border"><p class="text-xs text-gray-500">Out of Stock</p><p id="outOfStock" class="text-2xl font-bold text-gray-800">0</p></div>
        </div>

        <div class="bg-white rounded-2xl p-4 border mb-6 flex flex-col md:flex-row gap-4">
            <input id="searchInput" type="text" placeholder="Search products..." class="flex-1 px-4 py-2.5 border rounded-xl focus:outline-none focus:ring-2 focus:ring-blue-500">
            <select id="categoryFilter" class="px-4 py-2.5 border rounded-xl focus:outline-none focus:ring-2 focus:ring-blue-500"><option value="all">All Categories</option></select>
            <select id="stockFilter" class="px-4 py-2.5 border rounded-xl focus:outline-none focus:ring-2 focus:ring-blue-500">
                <option value="all">All Stock Levels</option>
                <option value="in-stock">In Stock</option>
                <option value="low-stock">Low Stock</option>
                <option value="out-of-stock">Out of Stock</option>
            </select>
        </div>

        <div class="bg-white rounded-2xl border overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full">
                    <thead class="bg-gray-50 border-b">
                        <tr>
                            <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Product</th>
                            <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Category</th>
                            <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Price</th>
                            <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Empty</th>
                            <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Filled</th>
                            <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Status</th>
                            <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="inventoryTable" class="divide-y"></tbody>
                </table>
            </div>
            <div id="emptyState" class="hidden px-6 py-10 text-center text-sm text-gray-500">No inventory items matched your filters.</div>
        </div>
    </div>

    <div id="stockModal" class="fixed inset-0 bg-black/50 z-50 hidden items-center justify-center">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-5xl mx-4 max-h-[90vh] flex flex-col overflow-hidden">
            <div class="p-6 border-b flex items-center justify-between">
                <h3 id="modalTitle" class="text-lg font-semibold text-gray-800">Stock Management</h3>
                <button id="closeModal" class="p-1 hover:bg-gray-100 rounded-lg">
                    <svg class="w-6 h-6 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>
            <div class="p-6 overflow-y-auto flex-1">
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <div>
                        <p class="text-sm font-semibold text-gray-800 mb-4">Select Inventory</p>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Select Inventory Type</label>
                                <select id="invCategory" class="w-full px-4 py-2.5 border rounded-xl focus:outline-none focus:ring-2 focus:ring-blue-500">
                                    <option value="">Select type</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Select Brand</label>
                                <select id="invBrand" class="w-full px-4 py-2.5 border rounded-xl focus:outline-none focus:ring-2 focus:ring-blue-500" disabled>
                                    <option value="">Select brand</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Select Variant Type</label>
                                <select id="invVariant" class="w-full px-4 py-2.5 border rounded-xl focus:outline-none focus:ring-2 focus:ring-blue-500" disabled>
                                    <option value="">Select variant</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Select Sizes</label>
                                <select id="invSize" class="w-full px-4 py-2.5 border rounded-xl focus:outline-none focus:ring-2 focus:ring-blue-500" disabled>
                                    <option value="">Select size</option>
                                </select>
                            </div>
                            <div class="md:col-span-2">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Select Item</label>
                                <select id="invProduct" class="w-full px-4 py-2.5 border rounded-xl focus:outline-none focus:ring-2 focus:ring-blue-500" disabled>
                                    <option value="">Select product</option>
                                </select>
                                <div class="mt-2 text-xs text-gray-500">Current stock: <span id="currentStock">0</span></div>
                            </div>
                        </div>
                    </div>

                    <div>
                        <p class="text-sm font-semibold text-gray-800 mb-4">Stock Transaction Details</p>

                        <div id="sourceSection" class="mb-6">
                            <p class="text-sm font-semibold text-gray-800 mb-3">Select Source Info</p>
                            <div class="flex flex-col md:flex-row gap-3 mb-4">
                                <label class="flex items-center gap-2 text-sm text-gray-700"><input type="radio" name="sourceType" value="warehouse" checked> Warehouse Supplier</label>
                                <label class="flex items-center gap-2 text-sm text-gray-700"><input type="radio" name="sourceType" value="branch"> Tin&Mig Branch</label>
                            </div>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Date & Time</label>
                                    <input id="sourceDateTime" type="text" readonly class="w-full px-4 py-2.5 border rounded-xl bg-gray-50 text-sm" value="">
                                </div>
                                <div id="warehouseTruckWrap">
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Truck Name</label>
                                    <input id="warehouseTruck" type="text" class="w-full px-4 py-2.5 border rounded-xl focus:outline-none focus:ring-2 focus:ring-blue-500" placeholder="Optional">
                                </div>
                                <div id="warehouseRepWrap">
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Supplier Rep. Name</label>
                                    <input id="warehouseRep" type="text" class="w-full px-4 py-2.5 border rounded-xl focus:outline-none focus:ring-2 focus:ring-blue-500" placeholder="Optional">
                                </div>
                                <div id="branchSelectWrap" class="hidden">
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Select Branch</label>
                                    <select id="sourceBranch" class="w-full px-4 py-2.5 border rounded-xl focus:outline-none focus:ring-2 focus:ring-blue-500">
                                        <option value="">Select branch</option>
                                        <?php foreach ($branches as $b): ?>
                                            <?php if ((int) $b['id'] !== $branchId): ?>
                                                <option value="<?php echo (int) $b['id']; ?>"><?php echo htmlspecialchars((string) $b['branch_name']); ?></option>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div id="branchRepWrap" class="hidden">
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Branch Rep. Name</label>
                                    <input id="branchRep" type="text" class="w-full px-4 py-2.5 border rounded-xl focus:outline-none focus:ring-2 focus:ring-blue-500" placeholder="Optional">
                                </div>
                                <div class="md:col-span-2">
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Remarks / Notes</label>
                                    <textarea id="sourceNotes" rows="2" class="w-full px-4 py-2.5 border rounded-xl focus:outline-none focus:ring-2 focus:ring-blue-500 resize-none" placeholder="Optional"></textarea>
                                </div>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-6">
                            <div id="singleQuantityWrap">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Enter Quantity</label>
                                <input id="stockQuantity" type="number" min="1" value="1" class="w-full px-4 py-2.5 border rounded-xl focus:outline-none focus:ring-2 focus:ring-blue-500">
                            </div>
                            <div id="cylinderQuantityWrap" class="hidden">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Empty Tank Quantity</label>
                                <input id="emptyQuantity" type="number" min="0" value="0" class="w-full px-4 py-2.5 border rounded-xl focus:outline-none focus:ring-2 focus:ring-blue-500">
                            </div>
                            <div id="cylinderFilledQuantityWrap" class="hidden">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Filled Tank Quantity</label>
                                <input id="filledQuantity" type="number" min="0" value="0" class="w-full px-4 py-2.5 border rounded-xl focus:outline-none focus:ring-2 focus:ring-blue-500">
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Additional Remarks</label>
                                <input id="stockReason" type="text" class="w-full px-4 py-2.5 border rounded-xl focus:outline-none focus:ring-2 focus:ring-blue-500" placeholder="Optional">
                            </div>
                        </div>

                    </div>
                </div>
            </div>

            <div class="px-6 py-4 border-t bg-white">
                <div class="flex flex-col md:flex-row gap-3">
                    <button id="stockInBtn" class="flex-1 py-2.5 bg-green-600 hover:bg-green-700 text-white font-semibold rounded-xl transition">📥 Stock In (Receive)</button>
                    <button id="stockOutBtn" class="flex-1 py-2.5 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-xl transition">📤 Stock Out (Dispatch)</button>
                </div>
                <p class="mt-3 text-xs text-gray-500 text-center">✓ All transactions are logged with date/time ✓ Stock movements affect branch inventory ✓ Audit trail maintained</p>
            </div>
        </div>
    </div>

    <script>
        let products = <?php echo json_encode($products, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const inventoryTypes = <?php echo json_encode($inventoryTypes); ?>;
        const hasBranch = <?php echo $hasBranch ? 'true' : 'false'; ?>;
        let currentProductId = null;
        
        // Ensure data is trimmed for consistent comparison
        products = products.map(p => ({
            ...p,
            category: String(p.category || '').trim(),
            brand: String(p.brand || '').trim(),
            variant_type: String(p.variant_type || '').trim(),
            size: String(p.size || '').trim()
        }));

        const menuToggle = document.getElementById('menuToggle');
        const sidebar = document.getElementById('sidebar');
        const sidebarOverlay = document.getElementById('sidebarOverlay');
        const closeSidebar = document.getElementById('closeSidebar');
        const searchInput = document.getElementById('searchInput');
        const categoryFilter = document.getElementById('categoryFilter');
        const stockFilter = document.getElementById('stockFilter');
        const inventoryTable = document.getElementById('inventoryTable');
        const emptyState = document.getElementById('emptyState');
        const stockModal = document.getElementById('stockModal');
        const closeModal = document.getElementById('closeModal');
        const modalTitle = document.getElementById('modalTitle');
        const currentStock = document.getElementById('currentStock');
        const stockQuantity = document.getElementById('stockQuantity');
        const emptyQuantity = document.getElementById('emptyQuantity');
        const filledQuantity = document.getElementById('filledQuantity');
        const stockReason = document.getElementById('stockReason');
        const singleQuantityWrap = document.getElementById('singleQuantityWrap');
        const cylinderQuantityWrap = document.getElementById('cylinderQuantityWrap');
        const cylinderFilledQuantityWrap = document.getElementById('cylinderFilledQuantityWrap');
        const invCategory = document.getElementById('invCategory');
        const invBrand = document.getElementById('invBrand');
        const invVariant = document.getElementById('invVariant');
        const invSize = document.getElementById('invSize');
        const invProduct = document.getElementById('invProduct');
        const sourceDateTime = document.getElementById('sourceDateTime');
        const warehouseTruck = document.getElementById('warehouseTruck');
        const warehouseRep = document.getElementById('warehouseRep');
        const sourceBranch = document.getElementById('sourceBranch');
        const branchRep = document.getElementById('branchRep');
        const sourceNotes = document.getElementById('sourceNotes');
        const branchSelectWrap = document.getElementById('branchSelectWrap');
        const branchRepWrap = document.getElementById('branchRepWrap');
        const warehouseTruckWrap = document.getElementById('warehouseTruckWrap');
        const warehouseRepWrap = document.getElementById('warehouseRepWrap');

        function escapeHtml(value) {
            return String(value ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
        }

        function formatCurrency(value) {
            return new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));
        }

        function badgeClass(category) {
            const val = String(category || '').toLowerCase();
            if (val.includes('refill')) return 'bg-blue-100 text-blue-700';
            if (val.includes('cylinder')) return 'bg-slate-100 text-slate-700';
            if (val.includes('accessor')) return 'bg-amber-100 text-amber-700';
            return 'bg-gray-100 text-gray-700';
        }

        function isCylinderProduct(product) {
            const category = String(product?.category || '').toLowerCase();
            return category.includes('cylinder') || category.includes('empty');
        }

        function getInventoryType(productId) {
            return inventoryTypes[productId] || 'other';
        }

        function emptyStockFor(product) {
            if (isCylinderProduct(product)) {
                return Number(product.empty_stock_quantity || 0);
            }
            return Number(product.stock_quantity || 0);
        }

        function filledStockFor(product) {
            const category = String(product?.category || '').toLowerCase();
            if (isCylinderProduct(product)) return Number(product.filled_stock_quantity || 0);
            if (category.includes('refill') || category.includes('filled')) return Number(product.stock_quantity || 0);
            return 0;
        }

        function statusFor(product) {
            const stock = isCylinderProduct(product) ? filledStockFor(product) : Number(product.stock_quantity || 0);
            const min = isCylinderProduct(product)
                ? Number(product.filled_min_stock || 0)
                : 0;
            if (stock === 0) return { text: 'Out of Stock', cls: 'bg-red-100 text-red-700' };
            if (min > 0 && stock < min) return { text: 'Low Stock', cls: 'bg-amber-100 text-amber-700' };
            return { text: 'In Stock', cls: 'bg-green-100 text-green-700' };
        }

        function updateStats() {
            const totals = {
                total: products.length,
                inStock: products.filter(p => {
                    if (isCylinderProduct(p)) return filledStockFor(p) > 0;
                    return Number(p.stock_quantity || 0) > 0;
                }).length,
                lowStock: products.filter(p => {
                    if (!isCylinderProduct(p)) return false;
                    const stock = filledStockFor(p);
                    const min = Number(p.filled_min_stock || 0);
                    return stock > 0 && min > 0 && stock < min;
                }).length,
                outOfStock: products.filter(p => {
                    if (isCylinderProduct(p)) return filledStockFor(p) === 0;
                    return Number(p.stock_quantity || 0) === 0;
                }).length
            };
            document.getElementById('totalProducts').textContent = totals.total;
            document.getElementById('inStock').textContent = totals.inStock;
            document.getElementById('lowStock').textContent = totals.lowStock;
            document.getElementById('outOfStock').textContent = totals.outOfStock;
        }

        function populateCategories() {
            const categories = [...new Set(products.map(p => String(p.category || '').trim()).filter(Boolean))].sort((a, b) => a.localeCompare(b));
            categoryFilter.innerHTML = '<option value="all">All Categories</option>' + categories.map(c => `<option value="${escapeHtml(c)}">${escapeHtml(c)}</option>`).join('');
        }

        function filteredProducts() {
            const search = searchInput.value.trim().toLowerCase();
            const category = categoryFilter.value;
            const stockLevel = stockFilter.value;
            return products.filter(product => {
                const haystack = [product.name, product.category, product.brand, product.size, product.variant_type].join(' ').toLowerCase();
                const stock = isCylinderProduct(product) ? filledStockFor(product) : Number(product.stock_quantity || 0);
                const min = isCylinderProduct(product) ? Number(product.filled_min_stock || 0) : 0;
                const matchSearch = !search || haystack.includes(search);
                const matchCategory = category === 'all' || product.category === category;
                let matchStock = true;
                if (stockLevel === 'in-stock') matchStock = stock > 0;
                if (stockLevel === 'low-stock') matchStock = isCylinderProduct(product) && stock > 0 && min > 0 && stock < min;
                if (stockLevel === 'out-of-stock') matchStock = stock === 0;
                return matchSearch && matchCategory && matchStock;
            });
        }

        function renderTable() {
            const rows = filteredProducts();
            updateStats();
            emptyState.classList.toggle('hidden', rows.length !== 0);
            inventoryTable.innerHTML = rows.map(product => {
                const status = statusFor(product);
                const emptyStock = emptyStockFor(product);
                const filledStock = filledStockFor(product);
                const emptyMin = isCylinderProduct(product) ? Number(product.empty_min_stock || 0) : 0;
                const filledMin = isCylinderProduct(product) ? Number(product.filled_min_stock || 0) : 0;
                return `
                    <tr class="hover:bg-gray-50">
                        <td class="px-6 py-4">
                            <div class="flex items-center gap-3">
                                <img src="${escapeHtml(product.image)}" alt="${escapeHtml(product.name)}" class="w-12 h-12 rounded-lg object-cover border bg-white">
                                <div>
                                    <p class="font-medium text-gray-800">${escapeHtml(product.name)}</p>
                                    <p class="text-xs text-gray-500">${escapeHtml(product.brand || 'No brand')}${product.size ? ' • ' + escapeHtml(product.size) : ''}</p>
                                </div>
                            </div>
                        </td>
                        <td class="px-6 py-4"><span class="px-3 py-1 rounded-full text-xs font-medium ${badgeClass(product.category)}">${escapeHtml(product.category || 'Uncategorized')}</span></td>
                        <td class="px-6 py-4 font-semibold text-gray-800">${formatCurrency(product.price)}</td>
                        <td class="px-6 py-4"><div class="font-bold ${emptyStock === 0 ? 'text-red-600' : 'text-blue-600'}">${emptyStock}</div><div class="text-xs text-gray-500">Min: ${emptyMin}</div></td>
                        <td class="px-6 py-4"><div class="font-bold ${filledStock === 0 ? 'text-red-600' : status.text === 'Low Stock' ? 'text-amber-600' : 'text-green-600'}">${filledStock}</div><div class="text-xs text-gray-500">Min: ${filledMin}</div></td>
                        <td class="px-6 py-4"><span class="px-3 py-1 rounded-full text-xs font-medium ${status.cls}">${status.text}</span></td>
                        <td class="px-6 py-4"><button onclick="openStockModal(${Number(product.id)})" ${!hasBranch ? 'disabled' : ''} class="px-4 py-2 rounded-xl text-sm font-medium ${hasBranch ? 'bg-blue-600 hover:bg-blue-700 text-white' : 'bg-gray-200 text-gray-500 cursor-not-allowed'}">Manage Stock</button></td>
                    </tr>
                `;
            }).join('');
        }

        function fillDateTime() {
            const now = new Date();
            const pad = (n) => String(n).padStart(2, '0');
            const formatted = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())} ${pad(now.getHours())}:${pad(now.getMinutes())}:${pad(now.getSeconds())}`;
            sourceDateTime.value = formatted;
        }

        function resetModalFields() {
            currentProductId = null;
            invCategory.value = '';
            invBrand.value = '';
            invVariant.value = '';
            invSize.value = '';
            invProduct.value = '';
            invBrand.disabled = true;
            invVariant.disabled = true;
            invSize.disabled = true;
            invProduct.disabled = true;
            stockQuantity.value = 1;
            emptyQuantity.value = 0;
            filledQuantity.value = 0;
            stockReason.value = '';
            warehouseTruck.value = '';
            warehouseRep.value = '';
            if (sourceBranch) sourceBranch.value = '';
            branchRep.value = '';
            sourceNotes.value = '';
            currentStock.textContent = '0';
            singleQuantityWrap.classList.remove('hidden');
            cylinderQuantityWrap.classList.add('hidden');
            cylinderFilledQuantityWrap.classList.add('hidden');
            fillDateTime();
        }

        function openStockModal(productId = null) {
            if (!hasBranch) return;
            resetModalFields();
            stockModal.classList.remove('hidden');
            stockModal.classList.add('flex');

            if (productId) {
                const product = products.find(p => Number(p.id) === Number(productId));
                if (!product) return;
                currentProductId = Number(productId);
                invCategory.value = String(product.category || '');
                buildBrandOptions();
                invBrand.value = String(product.brand || '');
                buildVariantOptions();
                invVariant.value = String(product.variant_type || '');
                buildSizeOptions();
                invSize.value = String(product.size || '');
                buildProductOptions();
                invProduct.value = String(product.id);
                invCategory.disabled = true;
                invBrand.disabled = true;
                invVariant.disabled = true;
                invSize.disabled = true;
                invProduct.disabled = true;
                updateCurrentStockFromSelection();
            } else {
                invCategory.disabled = false;
            }
        }

        function closeStockModal() {
            stockModal.classList.add('hidden');
            stockModal.classList.remove('flex');
            currentProductId = null;
            invCategory.disabled = false;
        }

        function uniqueSorted(values) {
            return [...new Set(values.map(v => String(v || '').trim()).filter(Boolean))].sort((a, b) => a.localeCompare(b));
        }

        function matchingProducts() {
            const cat = invCategory.value;
            const brand = invBrand.value;
            const variant = invVariant.value;
            const size = invSize.value;
            return products.filter(p => {
                if (cat && String(p.category || '') !== cat) return false;
                if (brand && String(p.brand || '') !== brand) return false;
                if (variant && String(p.variant_type || '') !== variant) return false;
                if (size && String(p.size || '') !== size) return false;
                return true;
            });
        }

        function buildCategoryOptions() {
            const categories = uniqueSorted(products.map(p => p.category));
            invCategory.innerHTML = '<option value="">Select type</option>' + categories.map(c => `<option value="${escapeHtml(c)}">${escapeHtml(c)}</option>`).join('');
        }

        function buildBrandOptions() {
            const cat = invCategory.value;
            const filtered = products.filter(p => !cat || String(p.category || '').trim() === String(cat).trim());
            const brands = uniqueSorted(filtered.map(p => p.brand));
            
            invBrand.innerHTML = '<option value="">Select brand</option>' + brands.map(b => `<option value="${escapeHtml(b)}">${escapeHtml(b)}</option>`).join('');
            invBrand.disabled = !cat;
            if (brands.length === 0 && cat) {
                invBrand.innerHTML = '<option value="">No brands available</option>';
            }
        }

        function buildVariantOptions() {
            const cat = invCategory.value;
            const brand = invBrand.value;
            const filtered = products.filter(p => {
                if (cat && String(p.category || '').trim() !== String(cat).trim()) return false;
                if (brand && String(p.brand || '').trim() !== String(brand).trim()) return false;
                return true;
            });
            const variants = uniqueSorted(filtered.map(p => p.variant_type));
            
            invVariant.innerHTML = '<option value="">Select variant</option>' + variants.map(v => `<option value="${escapeHtml(v)}">${escapeHtml(v)}</option>`).join('');
            invVariant.disabled = !(cat && brand);
            if (variants.length === 0 && cat && brand) {
                invVariant.innerHTML = '<option value="">No variants available</option>';
            }
        }

        function buildSizeOptions() {
            const cat = invCategory.value;
            const brand = invBrand.value;
            const variant = invVariant.value;
            const filtered = products.filter(p => {
                if (cat && String(p.category || '').trim() !== String(cat).trim()) return false;
                if (brand && String(p.brand || '').trim() !== String(brand).trim()) return false;
                if (variant && String(p.variant_type || '').trim() !== String(variant).trim()) return false;
                return true;
            });
            const sizes = uniqueSorted(filtered.map(p => p.size));
            
            invSize.innerHTML = '<option value="">Select size</option>' + sizes.map(s => `<option value="${escapeHtml(s)}">${escapeHtml(s)}</option>`).join('');
            invSize.disabled = !(cat && brand && variant);
            if (sizes.length === 0 && cat && brand && variant) {
                invSize.innerHTML = '<option value="">No sizes available</option>';
            }
        }

        function buildProductOptions() {
            const cat = invCategory.value;
            const brand = invBrand.value;
            const variant = invVariant.value;
            const size = invSize.value;
            const list = products.filter(p => {
                if (cat && String(p.category || '').trim() !== String(cat).trim()) return false;
                if (brand && String(p.brand || '').trim() !== String(brand).trim()) return false;
                if (variant && String(p.variant_type || '').trim() !== String(variant).trim()) return false;
                if (size && String(p.size || '').trim() !== String(size).trim()) return false;
                return true;
            });
            
            invProduct.innerHTML = '<option value="">Select product</option>' + list.map(p => {
                const label = [p.name, p.brand, p.variant_type, p.size].filter(Boolean).join(' • ');
                return `<option value="${Number(p.id)}">${escapeHtml(label)}</option>`;
            }).join('');
            invProduct.disabled = list.length === 0 || !(cat && brand && variant && size);
        }

        function updateCurrentStockFromSelection() {
            const productId = Number(invProduct.value || 0);
            const product = products.find(p => Number(p.id) === productId);
            currentProductId = product ? productId : null;
            
            if (!product) {
                currentStock.textContent = '0';
                return;
            }
            
            const type = getInventoryType(productId);

            if (type === 'cylinder_tanks') {
                const filledStock = Number(product.filled_stock_quantity || 0);
                const emptyStock = Number(product.empty_stock_quantity || 0);
                currentStock.textContent = `Empty: ${emptyStock}, Filled: ${filledStock}`;
                
                // Show cylinder quantity fields, hide single quantity
                singleQuantityWrap.classList.add('hidden');
                cylinderQuantityWrap.classList.remove('hidden');
                cylinderFilledQuantityWrap.classList.remove('hidden');
            } else {
                currentStock.textContent = String(Number(product.stock_quantity || 0));
                
                // Show single quantity field, hide cylinder quantity fields
                singleQuantityWrap.classList.remove('hidden');
                cylinderQuantityWrap.classList.add('hidden');
                cylinderFilledQuantityWrap.classList.add('hidden');
            }
        }

        function setSourceMode(mode) {
            const isBranch = mode === 'branch';
            branchSelectWrap.classList.toggle('hidden', !isBranch);
            branchRepWrap.classList.toggle('hidden', !isBranch);
            warehouseTruckWrap.classList.toggle('hidden', isBranch);
            warehouseRepWrap.classList.toggle('hidden', isBranch);
        }

        async function adjustStock(type) {
            const product = products.find(p => p.id === currentProductId);
            const productType = getInventoryType(currentProductId);
            
            let emptyQty = 0;
            let filledQty = 0;
            
            if (productType === 'cylinder_tanks') {
                emptyQty = parseInt(emptyQuantity.value, 10) || 0;
                filledQty = parseInt(filledQuantity.value, 10) || 0;
                
                if (type === 'stock_in' && filledQty <= 0 && emptyQty <= 0) {
                    Swal.fire({ icon: 'error', title: 'Invalid Quantity', text: 'Please enter a valid quantity (empty or filled) for stock in.', confirmButtonColor: '#2563eb' });
                    return;
                }
                if (type === 'stock_out' && emptyQty <= 0 && filledQty <= 0) {
                    Swal.fire({ icon: 'error', title: 'Invalid Quantity', text: 'Please enter a valid quantity (empty or filled) for stock out.', confirmButtonColor: '#2563eb' });
                    return;
                }
            } else {
                const quantity = parseInt(stockQuantity.value, 10) || 0;
                if (!currentProductId || quantity <= 0) {
                    Swal.fire({ icon: 'error', title: 'Invalid Quantity', text: 'Please enter a valid quantity.', confirmButtonColor: '#2563eb' });
                    return;
                }
                if (type === 'stock_in') {
                    filledQty = quantity;
                } else {
                    emptyQty = quantity;
                }
            }

            const sourceType = document.querySelector('input[name="sourceType"]:checked')?.value || 'warehouse';

            const extraParts = [];
            extraParts.push(`Type: ${invCategory.value || '-'}`);
            extraParts.push(`Brand: ${invBrand.value || '-'}`);
            extraParts.push(`Variant: ${invVariant.value || '-'}`);
            extraParts.push(`Size: ${invSize.value || '-'}`);
            extraParts.push(`Source: ${sourceType === 'branch' ? 'Tin&Mig Branch' : 'Warehouse Supplier'}`);
            extraParts.push(`DateTime: ${sourceDateTime.value || '-'}`);
            if (sourceType === 'warehouse') {
                if (warehouseTruck.value.trim()) extraParts.push(`Truck: ${warehouseTruck.value.trim()}`);
                if (warehouseRep.value.trim()) extraParts.push(`SupplierRep: ${warehouseRep.value.trim()}`);
            } else {
                if (sourceBranch?.value) extraParts.push(`SourceBranchId: ${sourceBranch.value}`);
                if (branchRep.value.trim()) extraParts.push(`BranchRep: ${branchRep.value.trim()}`);
            }
            if (sourceNotes.value.trim()) extraParts.push(`SourceNotes: ${sourceNotes.value.trim()}`);
            if (stockReason.value.trim()) extraParts.push(`Remarks: ${stockReason.value.trim()}`);
            const combinedRemarks = extraParts.join(' | ');

            const formData = new FormData();
            formData.append('action', 'stock_adjustment');
            formData.append('product_id', String(currentProductId));
            formData.append('empty_quantity', String(emptyQty));
            formData.append('filled_quantity', String(filledQty));
            formData.append('adjustment_type', type);
            formData.append('source_type', sourceType);
            if (sourceType === 'branch') {
                formData.append('source_branch_id', String(sourceBranch?.value || ''));
            }
            formData.append('remarks', combinedRemarks);

            try {
                const response = await fetch(window.location.href, { method: 'POST', body: formData });
                const result = await response.json();

                if (!response.ok || !result.success) {
                    throw new Error(result.message || 'Unable to update stock.');
                }

                const updatedProducts = Array.isArray(result.products) ? result.products : [result.product];
                updatedProducts.forEach(updatedProduct => {
                    const productToUpdate = products.find(p => Number(p.id) === Number(updatedProduct.id));
                    if (!productToUpdate) return;
                    productToUpdate.stock_quantity = Number(updatedProduct.stock_quantity || 0);
                    if (Object.prototype.hasOwnProperty.call(updatedProduct, 'filled_stock_quantity')) {
                        productToUpdate.filled_stock_quantity = Number(updatedProduct.filled_stock_quantity || 0);
                    }
                    if (Object.prototype.hasOwnProperty.call(updatedProduct, 'empty_stock_quantity')) {
                        productToUpdate.empty_stock_quantity = Number(updatedProduct.empty_stock_quantity || 0);
                    }
                });

                // Refresh the current stock display immediately (useful before closing modal)
                updateCurrentStockFromSelection();

                closeStockModal();
                renderTable();
                
                let successMessage = '';
                if (productType === 'cylinder_tanks') {
                    if (type === 'stock_in') {
                        if (filledQty > 0 && emptyQty > 0) {
                            successMessage = `✓ Received ${filledQty} filled tank(s) and ${emptyQty} empty tank(s) - Stock increased!`;
                        } else if (filledQty > 0) {
                            successMessage = `✓ Received ${filledQty} filled tank(s) - Stock increased!`;
                        } else if (emptyQty > 0) {
                            successMessage = `✓ Received ${emptyQty} empty tank(s) - Stock increased!`;
                        } else {
                            successMessage = '✓ Stock added successfully!';
                        }
                    } else {
                        if (emptyQty > 0 && filledQty > 0) {
                            successMessage = `✓ Dispatched ${emptyQty} empty tank(s) and ${filledQty} filled tank(s) - Stock decreased!`;
                        } else if (emptyQty > 0) {
                            successMessage = `✓ Dispatched ${emptyQty} empty tank(s) - Stock decreased!`;
                        } else if (filledQty > 0) {
                            successMessage = `✓ Dispatched ${filledQty} filled tank(s) - Stock decreased!`;
                        } else {
                            successMessage = '✓ Stock removed successfully!';
                        }
                    }
                } else {
                    successMessage = type === 'stock_in' ? 'Stock Added Successfully!' : 'Stock Removed Successfully!';
                }
                
                await Swal.fire({
                    icon: 'success',
                    title: 'Success',
                    text: successMessage,
                    confirmButtonColor: '#2563eb'
                });
            } catch (error) {
                Swal.fire({ 
                    icon: 'error', 
                    title: 'Update Failed', 
                    text: error.message, 
                    confirmButtonColor: '#2563eb' 
                });
            }
        }

        function toggleSidebar() {
            sidebar.classList.toggle('open');
            sidebarOverlay.classList.toggle('open');
        }

        menuToggle.addEventListener('click', toggleSidebar);
        closeSidebar.addEventListener('click', toggleSidebar);
        sidebarOverlay.addEventListener('click', toggleSidebar);
        searchInput.addEventListener('input', renderTable);
        categoryFilter.addEventListener('change', renderTable);
        stockFilter.addEventListener('change', renderTable);
        closeModal.addEventListener('click', closeStockModal);
        stockModal.addEventListener('click', e => { if (e.target === stockModal) closeStockModal(); });

        buildCategoryOptions();
        invCategory.addEventListener('change', () => {
            buildBrandOptions();
            invVariant.innerHTML = '<option value="">Select variant</option>';
            invSize.innerHTML = '<option value="">Select size</option>';
            invProduct.innerHTML = '<option value="">Select product</option>';
            invVariant.disabled = true;
            invSize.disabled = true;
            invProduct.disabled = true;
            currentStock.textContent = '0';
        });
        invBrand.addEventListener('change', () => {
            buildVariantOptions();
            invSize.innerHTML = '<option value="">Select size</option>';
            invProduct.innerHTML = '<option value="">Select product</option>';
            invSize.disabled = true;
            invProduct.disabled = true;
            currentStock.textContent = '0';
        });
        invVariant.addEventListener('change', () => {
            buildSizeOptions();
            invProduct.innerHTML = '<option value="">Select product</option>';
            invProduct.disabled = true;
            currentStock.textContent = '0';
        });
        invSize.addEventListener('change', () => {
            buildProductOptions();
            updateCurrentStockFromSelection();
        });
        invProduct.addEventListener('change', updateCurrentStockFromSelection);

        document.querySelectorAll('input[name="sourceType"]').forEach(radio => {
            radio.addEventListener('change', (e) => setSourceMode(e.target.value));
        });
        setSourceMode('warehouse');
        fillDateTime();
        
        document.getElementById('stockInBtn').addEventListener('click', async () => {
            await adjustStock('stock_in');
        });
        
        document.getElementById('stockOutBtn').addEventListener('click', async () => {
            await adjustStock('stock_out');
        });

        populateCategories();
        renderTable();
    </script>
</body>
</html>

<?php
/**
 * Helper functions for inventory management
 */

/**
 * Get product by ID
 */
function getProductById($conn, $productId) {
    $stmt = $conn->prepare("SELECT name, category FROM products WHERE id = ?");
    $stmt->bind_param('i', $productId);
    $stmt->execute();
    $result = $stmt->get_result();
    $product = $result->fetch_assoc();
    $stmt->close();
    return $product;
}

/**
 * Send low stock alert email using consolidated mail system
 */
function sendLowStockAlert($conn, $productId, $productName, $branchId, $currentStock, $currentFilled) {
    // Include consolidated mail configuration
    require_once '../config/mail.php';
    
    // Use the consolidated system's critical alert function
    return sendCriticalLowStockAlert($conn, $productId, $productName, $branchId, $currentStock, $currentFilled);
}

?>