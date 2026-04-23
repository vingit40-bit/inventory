<?php
session_start();

error_reporting(0);
ini_set('display_errors', 0);

// Check if user is logged in
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: ../index.php');
    exit();
}

// Database connection
require_once '../config/connect.php';

// User role for admin approval
$userRole = $_SESSION['user_role'] ?? 'staff';
$loggedInBranchId = (int) ($_SESSION['user_branch_id'] ?? 0);
$loggedInBranchName = trim((string) ($_SESSION['user_branch_name'] ?? ''));

$errors = [];

function respondJson($success, $message, $extra = []) {
    header('Content-Type: application/json');
    echo json_encode(array_merge([
        'success' => $success,
        'message' => $message,
    ], $extra));
    exit();
}

function ensureProductImageColumn($conn) {
    static $checked = false;

    if ($checked) {
        return true;
    }

    $checked = true;
    $result = $conn->query("SHOW COLUMNS FROM products LIKE 'image'");

    if ($result && $result->num_rows > 0) {
        return true;
    }

    return $conn->query("ALTER TABLE products ADD COLUMN image VARCHAR(255) DEFAULT NULL AFTER description") === true;
}

function ensureProductStockQuantityColumn($conn) {
    static $checked = false;

    if ($checked) {
        return true;
    }

    $checked = true;
    $result = $conn->query("SHOW COLUMNS FROM products LIKE 'stock_quantity'");

    if ($result && $result->num_rows > 0) {
        return true;
    }

    return $conn->query("ALTER TABLE products ADD COLUMN stock_quantity INT NOT NULL DEFAULT 0 AFTER price") === true;
}

function ensureProductBrandSizeColumns($conn) {
    static $checked = false;

    if ($checked) {
        return true;
    }

    $checked = true;

    // Check and add brand column
    $brandResult = $conn->query("SHOW COLUMNS FROM products LIKE 'brand'");
    if (!$brandResult || $brandResult->num_rows === 0) {
        if ($conn->query("ALTER TABLE products ADD COLUMN brand VARCHAR(50) DEFAULT 'Tin&Mig' AFTER category") !== true) {
            return false;
        }
    }

    // Check and add size column
    $sizeResult = $conn->query("SHOW COLUMNS FROM products LIKE 'size'");
    if (!$sizeResult || $sizeResult->num_rows === 0) {
        if ($conn->query("ALTER TABLE products ADD COLUMN size VARCHAR(20) DEFAULT 'N/A' AFTER brand") !== true) {
            return false;
        }
    }

    return true;
}

function ensureInventoryTables($conn) {
    static $checked = false;

    if ($checked) {
        return true;
    }

    $checked = true;

    $inventorySql = "
        CREATE TABLE IF NOT EXISTS inventory_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            product_id INT NOT NULL,
            branch_id INT NOT NULL,
            quantity INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY unique_product_branch (product_id, branch_id),
            KEY idx_inventory_branch (branch_id),
            CONSTRAINT fk_inventory_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
            CONSTRAINT fk_inventory_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ";

    if ($conn->query($inventorySql) !== true) {
        return false;
    }

    $movementsSql = "
        CREATE TABLE IF NOT EXISTS stock_movements (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ";

    return $conn->query($movementsSql) === true;
}

function getPrimaryBranchId($conn) {
    static $branchId = null;

    if ($branchId !== null) {
        return $branchId;
    }

    $result = $conn->query("
        SELECT id
        FROM branches
        ORDER BY CASE WHEN LOWER(branch_name) = 'main branch' THEN 0 ELSE 1 END, id
        LIMIT 1
    ");

    if ($result && ($row = $result->fetch_assoc())) {
        $branchId = (int) $row['id'];
        return $branchId;
    }

    $branchId = 0;
    return $branchId;
}

function ensureProductInventoryInitialized($conn, $productId, $totalStock, $defaultBranchId) {
    if ($productId <= 0 || $defaultBranchId <= 0) {
        return false;
    }

    $checkStmt = $conn->prepare("SELECT COUNT(*) AS item_count, COALESCE(SUM(quantity), 0) AS total_quantity FROM inventory_items WHERE product_id = ?");
    $checkStmt->bind_param('i', $productId);
    $checkStmt->execute();
    $result = $checkStmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $checkStmt->close();

    if (($row['item_count'] ?? 0) > 0) {
        return true;
    }

    $insertStmt = $conn->prepare("INSERT INTO inventory_items (product_id, branch_id, quantity) VALUES (?, ?, ?)");
    $insertStmt->bind_param('iii', $productId, $defaultBranchId, $totalStock);
    $success = $insertStmt->execute();
    $insertStmt->close();

    return $success;
}

function syncProductInventoryTotal($conn, $productId, $newTotal, $defaultBranchId) {
    if ($productId <= 0 || $defaultBranchId <= 0) {
        return false;
    }

    if (!ensureProductInventoryInitialized($conn, $productId, $newTotal, $defaultBranchId)) {
        return false;
    }

    $sumStmt = $conn->prepare("SELECT COALESCE(SUM(quantity), 0) AS total_quantity FROM inventory_items WHERE product_id = ?");
    $sumStmt->bind_param('i', $productId);
    $sumStmt->execute();
    $sumResult = $sumStmt->get_result();
    $sumRow = $sumResult ? $sumResult->fetch_assoc() : null;
    $sumStmt->close();

    $currentTotal = (int) ($sumRow['total_quantity'] ?? 0);
    $difference = $newTotal - $currentTotal;

    if ($difference === 0) {
        return true;
    }

    $updateStmt = $conn->prepare("
        INSERT INTO inventory_items (product_id, branch_id, quantity)
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE quantity = GREATEST(quantity + VALUES(quantity), 0)
    ");
    $updateStmt->bind_param('iii', $productId, $defaultBranchId, $difference);
    $success = $updateStmt->execute();
    $updateStmt->close();

    return $success;
}

function syncUserBranchStockToProduct($conn, $productId, $userBranchId) {
    if ($productId <= 0 || $userBranchId <= 0) {
        return false;
    }

    // Get user's branch stock quantity
    $branchStmt = $conn->prepare("SELECT COALESCE(quantity, 0) AS branch_quantity FROM inventory_items WHERE product_id = ? AND branch_id = ?");
    $branchStmt->bind_param('ii', $productId, $userBranchId);
    $branchStmt->execute();
    $branchResult = $branchStmt->get_result();
    $branchRow = $branchResult ? $branchResult->fetch_assoc() : null;
    $branchStmt->close();

    $branchQuantity = (int) ($branchRow['branch_quantity'] ?? 0);

    // Update products.stock_quantity to match user's branch stock
    $updateStmt = $conn->prepare("UPDATE products SET stock_quantity = ? WHERE id = ?");
    $updateStmt->bind_param('ii', $branchQuantity, $productId);
    $success = $updateStmt->execute();
    $updateStmt->close();

    return $success;
}

function handleProductImageUpload($file) {
    if (!isset($file) || !isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Image upload failed.');
    }

    if (($file['size'] ?? 0) > 5 * 1024 * 1024) {
        throw new RuntimeException('Image must be 5MB or smaller.');
    }

    $tmpName = $file['tmp_name'] ?? '';
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        throw new RuntimeException('Invalid image upload.');
    }

    $mimeType = function_exists('mime_content_type') ? mime_content_type($tmpName) : '';
    $allowedMimeTypes = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    if (!isset($allowedMimeTypes[$mimeType])) {
        throw new RuntimeException('Please upload a JPG, PNG, GIF, or WEBP image.');
    }

    $uploadDirectory = realpath(__DIR__ . '/../assets');
    if ($uploadDirectory === false) {
        throw new RuntimeException('Assets directory not found.');
    }

    $productDirectory = $uploadDirectory . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'products';
    if (!is_dir($productDirectory) && !mkdir($productDirectory, 0777, true) && !is_dir($productDirectory)) {
        throw new RuntimeException('Unable to create product upload directory.');
    }

    $filename = 'product_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $allowedMimeTypes[$mimeType];
    $targetPath = $productDirectory . DIRECTORY_SEPARATOR . $filename;

    if (!move_uploaded_file($tmpName, $targetPath)) {
        throw new RuntimeException('Unable to save uploaded image.');
    }

    return '../assets/uploads/products/' . $filename;
}

function deleteProductImageFile($relativePath) {
    $relativePath = trim((string) $relativePath);

    if ($relativePath === '' || strpos($relativePath, '../assets/uploads/products/') !== 0) {
        return;
    }

    $fullPath = realpath(__DIR__ . '/' . $relativePath);
    $uploadsDirectory = realpath(__DIR__ . '/../assets/uploads/products');

    if ($fullPath && $uploadsDirectory && strpos($fullPath, $uploadsDirectory) === 0 && is_file($fullPath)) {
        @unlink($fullPath);
    }
}

if (!ensureProductImageColumn($conn)) {
    $errors[] = 'Unable to prepare product image column: ' . $conn->error;
}

if (!ensureProductStockQuantityColumn($conn)) {
    $errors[] = 'Unable to prepare stock quantity column: ' . $conn->error;
}

if (!ensureProductBrandSizeColumns($conn)) {
    $errors[] = 'Unable to prepare brand/size columns: ' . $conn->error;
}

if (!ensureInventoryTables($conn)) {
    $errors[] = 'Unable to prepare inventory tables: ' . $conn->error;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'add_product') {
        if (!ensureProductImageColumn($conn) || !ensureProductStockQuantityColumn($conn) || !ensureProductBrandSizeColumns($conn) || !ensureInventoryTables($conn)) {
            respondJson(false, 'Unable to prepare product fields: ' . $conn->error);
        }

        $name = trim($_POST['name'] ?? '');
        $category = trim($_POST['category'] ?? '');
        $brand = trim($_POST['brand'] ?? '');
        $size = trim($_POST['size'] ?? '');
        $type = trim($_POST['type'] ?? '');
        $price = trim($_POST['price'] ?? '');
        $stockQuantity = trim($_POST['stock_quantity'] ?? '');
        $minStock = trim($_POST['min_stock'] ?? '');
        $description = trim($_POST['description'] ?? '');

        if ($name === '' || $category === '' || $brand === '' || $size === '' || $price === '' || $stockQuantity === '' || $minStock === '') {
            respondJson(false, 'Please fill in all required fields.');
        }

        if (!is_numeric($price) || (float) $price <= 0) {
            respondJson(false, 'Price must be greater than 0.');
        }

        if (!is_numeric($stockQuantity) || (int) $stockQuantity < 0) {
            respondJson(false, 'Stock quantity cannot be negative.');
        }

        if (!is_numeric($minStock) || (int) $minStock < 0) {
            respondJson(false, 'Minimum stock level cannot be negative.');
        }

        try {
            $imagePath = handleProductImageUpload($_FILES['image'] ?? null);
        } catch (RuntimeException $exception) {
            respondJson(false, $exception->getMessage());
        }

        $stmt = $conn->prepare("
            INSERT INTO products (name, category, brand, size, type, description, image, price, stock_quantity, min_stock)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $priceValue = (float) $price;
        $stockQuantityValue = (int) $stockQuantity;
        $minStockValue = (int) $minStock;
        $stmt->bind_param('sssssssiii', $name, $category, $brand, $size, $type, $description, $imagePath, $priceValue, $stockQuantityValue, $minStockValue);

        if ($stmt->execute()) {
            $newProductId = $stmt->insert_id;
            $stmt->close();

            $primaryBranchId = getPrimaryBranchId($conn);
            if ($primaryBranchId > 0) {
                ensureProductInventoryInitialized($conn, $newProductId, $stockQuantityValue, $primaryBranchId);
            }

            respondJson(true, 'Product added successfully.');
        }

        $error = $stmt->error;
        $stmt->close();
        respondJson(false, 'Unable to add product: ' . $error);
    }

    if ($action === 'edit_product') {
        if (!ensureProductImageColumn($conn) || !ensureProductStockQuantityColumn($conn) || !ensureProductBrandSizeColumns($conn) || !ensureInventoryTables($conn)) {
            respondJson(false, 'Unable to prepare product fields: ' . $conn->error);
        }

        $productId = (int) ($_POST['product_id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $category = trim($_POST['category'] ?? '');
        $brand = trim($_POST['brand'] ?? '');
        $size = trim($_POST['size'] ?? '');
        $type = trim($_POST['type'] ?? '');
        $price = trim($_POST['price'] ?? '');
        $stockQuantity = trim($_POST['stock_quantity'] ?? '');
        $minStock = trim($_POST['min_stock'] ?? '');
        $description = trim($_POST['description'] ?? '');
        if ($productId <= 0 || $name === '' || $category === '' || $brand === '' || $size === '' || $price === '' || $stockQuantity === '' || $minStock === '') {
            respondJson(false, 'Please fill in all required fields.');
        }

        if (!is_numeric($price) || (float) $price <= 0) {
            respondJson(false, 'Price must be greater than 0.');
        }

        if (!is_numeric($stockQuantity) || (int) $stockQuantity < 0) {
            respondJson(false, 'Stock quantity cannot be negative.');
        }

        if (!is_numeric($minStock) || (int) $minStock < 0) {
            respondJson(false, 'Minimum stock level cannot be negative.');
        }

        $currentStmt = $conn->prepare("SELECT image FROM products WHERE id = ?");
        $currentStmt->bind_param('i', $productId);
        $currentStmt->execute();
        $currentResult = $currentStmt->get_result();
        $currentProduct = $currentResult ? $currentResult->fetch_assoc() : null;
        $currentStmt->close();

        if (!$currentProduct) {
            respondJson(false, 'Product not found.');
        }

        $currentImage = $currentProduct['image'] ?? null;
        $imagePath = $currentImage;
        $newImageUploaded = false;

        try {
            $uploadedImagePath = handleProductImageUpload($_FILES['image'] ?? null);
        } catch (RuntimeException $exception) {
            respondJson(false, $exception->getMessage());
        }

        if ($uploadedImagePath !== null) {
            $imagePath = $uploadedImagePath;
            $newImageUploaded = true;
        }

        $stmt = $conn->prepare("
            UPDATE products
            SET name = ?, category = ?, brand = ?, size = ?, type = ?, description = ?, image = ?, price = ?, stock_quantity = ?, min_stock = ?
            WHERE id = ?
        ");

        $priceValue = (float) $price;
        $stockQuantityValue = (int) $stockQuantity;
        $minStockValue = (int) $minStock;
        $stmt->bind_param('sssssssiiii', $name, $category, $brand, $size, $type, $description, $imagePath, $priceValue, $stockQuantityValue, $minStockValue, $productId);

        if ($stmt->execute()) {
            $stmt->close();

            $primaryBranchId = getPrimaryBranchId($conn);
            if ($primaryBranchId > 0) {
                syncProductInventoryTotal($conn, $productId, $stockQuantityValue, $primaryBranchId);
            }

            if ($newImageUploaded && !empty($currentImage) && $currentImage !== $imagePath) {
                deleteProductImageFile($currentImage);
            }

            respondJson(true, 'Product updated successfully.');
        }

        if ($newImageUploaded && $uploadedImagePath !== null) {
            deleteProductImageFile($uploadedImagePath);
        }

        $error = $stmt->error;
        $stmt->close();
        respondJson(false, 'Unable to update product: ' . $error);
    }

    if ($action === 'delete_product') {
        $productId = (int) ($_POST['product_id'] ?? 0);

        if ($productId <= 0) {
            respondJson(false, 'Invalid product selected.');
        }

        $currentStmt = $conn->prepare("SELECT image FROM products WHERE id = ?");
        $currentStmt->bind_param('i', $productId);
        $currentStmt->execute();
        $currentResult = $currentStmt->get_result();
        $currentProduct = $currentResult ? $currentResult->fetch_assoc() : null;
        $currentStmt->close();

        if (!$currentProduct) {
            respondJson(false, 'Product not found.');
        }

        $deleteStmt = $conn->prepare("DELETE FROM products WHERE id = ?");
        $deleteStmt->bind_param('i', $productId);

        if ($deleteStmt->execute()) {
            $deleteStmt->close();

            if (!empty($currentProduct['image'])) {
                deleteProductImageFile($currentProduct['image']);
            }

            respondJson(true, 'Product deleted successfully.');
        }

        $error = $deleteStmt->error;
        $deleteStmt->close();
        respondJson(false, 'Unable to delete product: ' . $error);
    }

    if ($action === 'transfer_product') {
        if (!ensureInventoryTables($conn)) {
            respondJson(false, 'Unable to prepare inventory transfer tables: ' . $conn->error);
        }

        $productId = (int) ($_POST['product_id'] ?? 0);
        $sourceBranchId = (int) ($_SESSION['user_branch_id'] ?? 0);
        $destinationBranchId = (int) ($_POST['destination_branch_id'] ?? 0);
        $quantity = (int) ($_POST['quantity'] ?? 0);
        $remarks = trim($_POST['remarks'] ?? '');

        if ($sourceBranchId <= 0) {
            respondJson(false, 'Your account has no assigned source branch. Please assign a branch to this user first.');
        }

        if ($productId <= 0 || $sourceBranchId <= 0 || $destinationBranchId <= 0 || $quantity <= 0) {
            respondJson(false, 'Please complete all transfer fields.');
        }

        if ($sourceBranchId === $destinationBranchId) {
            respondJson(false, 'Source and destination branches cannot be the same.');
        }

        $primaryBranchId = getPrimaryBranchId($conn);
        if ($primaryBranchId > 0) {
            $productStockStmt = $conn->prepare("SELECT stock_quantity FROM products WHERE id = ?");
            $productStockStmt->bind_param('i', $productId);
            $productStockStmt->execute();
            $productStockResult = $productStockStmt->get_result();
            $productStockRow = $productStockResult ? $productStockResult->fetch_assoc() : null;
            $productStockStmt->close();

            if (!$productStockRow) {
                respondJson(false, 'Selected product was not found.');
            }

            if (!ensureProductInventoryInitialized($conn, $productId, (int) $productStockRow['stock_quantity'], $primaryBranchId)) {
                respondJson(false, 'Unable to prepare branch stock for this product.');
            }
        }

        $conn->begin_transaction();

        try {
            $sourceStmt = $conn->prepare("
                SELECT ii.quantity, p.name AS product_name, sb.branch_name AS source_branch_name, db.branch_name AS destination_branch_name
                FROM inventory_items ii
                INNER JOIN products p ON p.id = ii.product_id
                INNER JOIN branches sb ON sb.id = ii.branch_id
                INNER JOIN branches db ON db.id = ?
                WHERE ii.product_id = ? AND ii.branch_id = ?
                FOR UPDATE
            ");
            $sourceStmt->bind_param('iii', $destinationBranchId, $productId, $sourceBranchId);
            $sourceStmt->execute();
            $sourceResult = $sourceStmt->get_result();
            $sourceRow = $sourceResult ? $sourceResult->fetch_assoc() : null;
            $sourceStmt->close();

            if (!$sourceRow) {
                throw new RuntimeException('No stock record was found for the selected source branch.');
            }

            $availableQuantity = (int) ($sourceRow['quantity'] ?? 0);
            if ($availableQuantity < $quantity) {
                throw new RuntimeException('Not enough stock available in the source branch.');
            }

            $destinationLockStmt = $conn->prepare("
                SELECT quantity
                FROM inventory_items
                WHERE product_id = ? AND branch_id = ?
                FOR UPDATE
            ");
            $destinationLockStmt->bind_param('ii', $productId, $destinationBranchId);
            $destinationLockStmt->execute();
            $destinationLockStmt->get_result();
            $destinationLockStmt->close();

            $deductStmt = $conn->prepare("
                UPDATE inventory_items
                SET quantity = quantity - ?
                WHERE product_id = ? AND branch_id = ?
            ");
            $deductStmt->bind_param('iii', $quantity, $productId, $sourceBranchId);
            if (!$deductStmt->execute()) {
                throw new RuntimeException('Unable to deduct source stock.');
            }
            $deductStmt->close();

            $addStmt = $conn->prepare("
                INSERT INTO inventory_items (product_id, branch_id, quantity)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE quantity = quantity + VALUES(quantity)
            ");
            $addStmt->bind_param('iii', $productId, $destinationBranchId, $quantity);
            if (!$addStmt->execute()) {
                throw new RuntimeException('Unable to add destination stock.');
            }
            $addStmt->close();


            $movementType = 'Transfer';
            $userId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
            $userName = trim((string) ($_SESSION['user_name'] ?? ''));
            $movementStmt = $conn->prepare("
                INSERT INTO stock_movements (action_type, product_id, source_branch_id, destination_branch_id, quantity, remarks, user_id, user_name)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $movementStmt->bind_param(
                'siiiisis',
                $movementType,
                $productId,
                $sourceBranchId,
                $destinationBranchId,
                $quantity,
                $remarks,
                $userId,
                $userName
            );
            if (!$movementStmt->execute()) {
                throw new RuntimeException('Unable to save transfer history.');
            }
            $movementStmt->close();

            $conn->commit();

            respondJson(
                true,
                sprintf(
                    'Transferred %d unit(s) of %s from %s to %s.',
                    $quantity,
                    $sourceRow['product_name'],
                    $sourceRow['source_branch_name'],
                    $sourceRow['destination_branch_name']
                )
            );
        } catch (Throwable $exception) {
            $conn->rollback();
            respondJson(false, $exception->getMessage());
        }
    }
}

// Fetch Branches
$branchesResult = $conn->query("SELECT id, branch_code, branch_name FROM branches ORDER BY branch_name");
$branches = [];
$branchList = [];
if ($branchesResult) {
    while ($row = $branchesResult->fetch_assoc()) {
        $branches[$row['branch_code']] = $row['branch_name'];
        $branchList[] = [
            'id' => (int) $row['id'],
            'branch_code' => $row['branch_code'],
            'branch_name' => $row['branch_name'],
        ];
    }
} else {
    $errors[] = "Branches query failed: " . $conn->error;
}

// Pagination Settings
$itemsPerPage = isset($_GET['per_page']) ? (int) $_GET['per_page'] : 10;
if ($itemsPerPage < 1 || $itemsPerPage > 100) {
    $itemsPerPage = 10;
}
$currentPage = isset($_GET['page']) ? (int) $_GET['page'] : 1;
if ($currentPage < 1) {
    $currentPage = 1;
}
$offset = ($currentPage - 1) * $itemsPerPage;

// Get Total Product Count
$totalResult = $conn->query("SELECT COUNT(*) as total FROM products");
$totalProducts = $totalResult ? $totalResult->fetch_assoc()['total'] : 0;
$totalPages = ceil($totalProducts / $itemsPerPage);
if ($currentPage > $totalPages && $totalPages > 0) {
    $currentPage = $totalPages;
    $offset = ($currentPage - 1) * $itemsPerPage;
}

// Fetch Products with Pagination - show user's branch stock
$productsQuery = "
    SELECT
        p.id,
        p.name,
        p.category,
        p.brand,
        p.size,
        p.type,
        p.price,
        COALESCE(ii.quantity, 0) AS stockQuantity,
        p.min_stock AS minStock,
        p.description,
        p.image,
        p.created_at,
        p.updated_at
    FROM products p
    LEFT JOIN inventory_items ii ON ii.product_id = p.id AND ii.branch_id = ?
    ORDER BY p.name
    LIMIT ? OFFSET ?
";
$productsStmt = $conn->prepare($productsQuery);
$productsStmt->bind_param('iii', $loggedInBranchId, $itemsPerPage, $offset);
$productsStmt->execute();
$productsResult = $productsStmt->get_result();
$products = [];
if ($productsResult) {
    $products = $productsResult->fetch_all(MYSQLI_ASSOC);
} else {
    $errors[] = "Products query failed: " . $conn->error;
}
$productsStmt->close();

$primaryBranchId = getPrimaryBranchId($conn);
if ($primaryBranchId > 0 && ensureInventoryTables($conn)) {
    foreach ($products as $product) {
        ensureProductInventoryInitialized($conn, (int) $product['id'], (int) ($product['stockQuantity'] ?? 0), $primaryBranchId);
    }
}

$transferProductsQuery = "
    SELECT 
        p.id, 
        p.name, 
        COALESCE(ii.quantity, 0) AS stock_quantity 
    FROM products p
    LEFT JOIN inventory_items ii ON ii.product_id = p.id AND ii.branch_id = ?
    ORDER BY p.name
";
$transferProductsStmt = $conn->prepare($transferProductsQuery);
$transferProductsStmt->bind_param('i', $loggedInBranchId);
$transferProductsStmt->execute();
$transferProductsResult = $transferProductsStmt->get_result();
$transferProducts = [];
if ($transferProductsResult) {
    while ($row = $transferProductsResult->fetch_assoc()) {
        $transferProducts[] = [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'stock_quantity' => (int) ($row['stock_quantity'] ?? 0),
        ];
    }
    $transferProductsStmt->close();
}

if ($primaryBranchId > 0 && ensureInventoryTables($conn)) {
    foreach ($transferProducts as $transferProduct) {
        ensureProductInventoryInitialized(
            $conn,
            (int) $transferProduct['id'],
            (int) $transferProduct['stock_quantity'],
            $primaryBranchId
        );
    }
}

$branchInventoryMap = [];
$recentTransfers = [];

if (ensureInventoryTables($conn)) {
    $branchInventoryResult = $conn->query("
        SELECT
            ii.product_id,
            ii.branch_id,
            ii.quantity,
            b.branch_name
        FROM inventory_items ii
        INNER JOIN branches b ON b.id = ii.branch_id
        ORDER BY b.branch_name
    ");

    if ($branchInventoryResult) {
        while ($row = $branchInventoryResult->fetch_assoc()) {
            $productId = (int) $row['product_id'];

            if (!isset($branchInventoryMap[$productId])) {
                $branchInventoryMap[$productId] = [];
            }

            $branchInventoryMap[$productId][] = [
                'branch_id' => (int) $row['branch_id'],
                'branch_name' => $row['branch_name'],
                'quantity' => (int) $row['quantity'],
            ];
        }
    }

    $recentTransfersResult = $conn->query("
        SELECT
            sm.id,
            p.name AS product_name,
            sm.quantity,
            sm.remarks,
            sm.created_at,
            COALESCE(sb.branch_name, 'Unknown') AS source_branch_name,
            COALESCE(db.branch_name, 'Unknown') AS destination_branch_name,
            COALESCE(NULLIF(sm.user_name, ''), 'System') AS user_name
        FROM stock_movements sm
        INNER JOIN products p ON p.id = sm.product_id
        LEFT JOIN branches sb ON sb.id = sm.source_branch_id
        LEFT JOIN branches db ON db.id = sm.destination_branch_id
        WHERE sm.action_type = 'Transfer'
        ORDER BY sm.created_at DESC
        LIMIT 8
    ");

    if ($recentTransfersResult) {
        $recentTransfers = $recentTransfersResult->fetch_all(MYSQLI_ASSOC);
    }
}

// Product Statistics
$stats = [
    'total_products' => 0,
    'categories' => 0,
    'total_value' => 0
];

// Total Products
$statsResult = $conn->query("SELECT COUNT(*) as count FROM products");
if ($statsResult) {
    $stats['total_products'] = $statsResult->fetch_assoc()['count'];
}

// Categories Count
$catResult = $conn->query("SELECT COUNT(DISTINCT category) as count FROM products");
if ($catResult) {
    $stats['categories'] = $catResult->fetch_assoc()['count'];
}

// Total Value (price * min_stock as estimate)
$valueResult = $conn->query("
    SELECT SUM(price * min_stock) as total_value FROM products
");
if ($valueResult) {
    $stats['total_value'] = $valueResult->fetch_assoc()['total_value'] ?? 0;
}

// Product Categories Summary
$categoryQuery = "
    SELECT 
        category,
        COUNT(*) as product_count,
        AVG(price) as avg_price,
        MIN(price) as min_price,
        MAX(price) as max_price
    FROM products
    GROUP BY category
    ORDER BY product_count DESC
";
$categoryResult = $conn->query($categoryQuery);
$categorySummary = [];
if ($categoryResult) {
    $categorySummary = $categoryResult->fetch_all(MYSQLI_ASSOC);
}

// Fetch unique categories for filter
$categoriesResult = $conn->query("SELECT DISTINCT category FROM products ORDER BY category");
$categories = [];
if ($categoriesResult) {
    while ($row = $categoriesResult->fetch_assoc()) {
        $categories[] = $row['category'];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tin&mig - Product Management</title>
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
                        <h2 class="text-xl font-bold text-gray-800">Product Management</h2>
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

            <!-- Product Management Content -->
            <main class="flex-1 overflow-y-auto p-6 bg-gray-50">
                <?php if (!empty($errors)): ?>
                    <div class="mb-6 rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
                        <strong class="block font-semibold mb-2">Database error detected</strong>
                        <ul class="list-disc list-inside space-y-1">
                            <?php foreach ($errors as $error): ?>
                                <li><?php echo htmlspecialchars($error); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
                <!-- Product Statistics Cards -->
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
                    <div class="bg-white rounded-2xl p-5 shadow-sm fade-in">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Total Products</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $stats['total_products']; ?></p>
                                <p class="text-xs text-gray-500 mt-1">In catalog</p>
                            </div>
                            <div class="w-12 h-12 bg-blue-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="bg-white rounded-2xl p-5 shadow-sm fade-in">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Categories</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo $stats['categories']; ?></p>
                                <p class="text-xs text-green-500 mt-1">Active categories</p>
                            </div>
                            <div class="w-12 h-12 bg-green-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="bg-white rounded-2xl p-5 shadow-sm fade-in">
    <div class="flex items-center justify-between">
        <div>
            <p class="text-xs text-gray-500 font-medium">Low Stocks</p>
            <p class="text-2xl font-bold text-gray-800 mt-1"><?php
                // Fix: Count low stock based on user's branch inventory
                $lowStockQuery = "
                    SELECT COUNT(*) as count 
                    FROM products p
                    INNER JOIN inventory_items ii ON ii.product_id = p.id AND ii.branch_id = ?
                    WHERE ii.quantity < p.min_stock AND ii.quantity > 0
                ";
                $lowStockStmt = $conn->prepare($lowStockQuery);
                $lowStockStmt->bind_param('i', $loggedInBranchId);
                $lowStockStmt->execute();
                $lowStockResult = $lowStockStmt->get_result();
                $lowStockCount = $lowStockResult ? $lowStockResult->fetch_assoc()['count'] : 0;
                $lowStockStmt->close();
                echo $lowStockCount;
            ?></p>
            <p class="text-xs text-red-500 mt-1">Need attention</p>
        </div>
        <div class="w-12 h-12 bg-red-100 rounded-xl flex items-center justify-center">
            <svg class="w-6 h-6 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path>
            </svg>
        </div>
    </div>
</div>

                    <div class="bg-white rounded-2xl p-5 shadow-sm fade-in">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Out of Stock</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php
                                    $outOfStockResult = $conn->query("SELECT COUNT(*) as count FROM products WHERE stock_quantity = 0");
                                    $outOfStockCount = $outOfStockResult ? $outOfStockResult->fetch_assoc()['count'] : 0;
                                    echo $outOfStockCount;
                                ?></p>
                                <p class="text-xs text-red-500 mt-1">Restock needed</p>
                            </div>
                            <div class="w-12 h-12 bg-red-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 12H4"></path>
                                </svg>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Top Controls -->
                <div class="bg-white rounded-2xl p-6 shadow-sm mb-6 fade-in">
                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-5 gap-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Search Products</label>
                            <div class="relative">
                                <input type="text" id="searchProducts" placeholder="Search by name..." class="w-full pl-10 pr-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                <svg class="w-5 h-5 absolute left-3 top-2.5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                                </svg>
                            </div>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Category</label>
                            <select id="categoryFilter" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                <option value="">All Categories</option>
                                <option value="LPG Refill">LPG Refill</option>
                                <option value="Cylinder Tanks">Cylinder Tanks</option>
                                <option value="Accessories">Accessories</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Brand</label>
                            <select id="brandFilter" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                <option value="">All Brands</option>
                                <option value="Tin&Mig">Tin&Mig</option>
                                <option value="Gasul">Gasul</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Size</label>
                            <select id="sizeFilter" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                <option value="">All Sizes</option>
                                <option value="2.7kg">2.7kg</option>
                                <option value="5kg">5kg</option>
                                <option value="11kg">11kg</option>
                                <option value="22kg">22kg</option>
                                <option value="50kg">50kg</option>
                                <option value="N/A">N/A</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Stock Status</label>
                            <select id="stockFilter" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                <option value="">All Stock</option>
                                <option value="in_stock">In Stock</option>
                                <option value="low_stock">Low Stock</option>
                                <option value="out_of_stock">Out of Stock</option>
                            </select>
                        </div>
                    </div>
                </div>

                <!-- Product List Table -->
                <div class="bg-white rounded-2xl shadow-sm mb-6 fade-in">
                    <div class="p-6 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="text-lg font-semibold text-gray-800">Product List</h3>
                        <div class="flex items-center gap-2">
                            <span class="text-sm text-gray-500" id="productCount"><?php echo count($products); ?> products</span>
                          
                            <button onclick="openAddProductModal()" class="px-4 py-2 bg-indigo-600 text-white rounded-xl text-sm font-medium hover:bg-indigo-700 transition-colors">
                                + Add Product
                            </button>
                        </div>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full" id="productTable">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider w-10">
                                        <input type="checkbox" id="selectAll" class="w-4 h-4 rounded border-gray-300 text-primary focus:ring-primary">
                                    </th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Product</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Category</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Brand</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Size</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Price (₱)</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Stock Qty</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php foreach ($products as $product): ?>
                                <tr class="hover:bg-gray-50 transition-colors" data-min-stock="<?php echo (int) ($product['minStock'] ?? 0); ?>">
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <input type="checkbox" class="product-checkbox w-4 h-4 rounded border-gray-300 text-primary focus:ring-primary" value="<?php echo $product['id']; ?>">
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <div class="flex items-center gap-3">
                                            <?php if (!empty($product['image'])): ?>
                                                <img src="<?php echo htmlspecialchars($product['image']); ?>" alt="<?php echo htmlspecialchars($product['name']); ?>" class="h-12 w-12 rounded-xl object-cover border border-gray-200 bg-white flex-shrink-0">
                                            <?php else: ?>
                                                <div class="h-12 w-12 rounded-xl bg-gray-100 flex items-center justify-center flex-shrink-0">
                                                    <svg class="w-6 h-6 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                                                    </svg>
                                                </div>
                                            <?php endif; ?>
                                            <span class="text-sm font-medium text-gray-800"><?php echo htmlspecialchars($product['name']); ?></span>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo htmlspecialchars($product['category']); ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo htmlspecialchars($product['brand'] ?? 'N/A'); ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo htmlspecialchars($product['size'] ?? 'N/A'); ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-800">₱<?php echo number_format($product['price'], 2); ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm">
                                        <?php
                                        $stockQty = (int) ($product['stockQuantity'] ?? 0);
                                        $minStock = (int) ($product['minStock'] ?? 0);
                                        $isLowStock = $stockQty < $minStock;
                                        $isCritical = $stockQty === 0;
                                        ?>
                                        <div class="flex items-center gap-2">
                                            <span class="<?php echo $isLowStock ? 'font-semibold text-red-600' : 'font-medium text-green-600'; ?>"><?php echo $stockQty; ?></span>
                                            <?php if ($isCritical): ?>
                                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-red-100 text-red-800">Out of Stock</span>
                                            <?php elseif ($isLowStock): ?>
                                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-orange-100 text-orange-800">Low Stock</span>
                                            <?php else: ?>
                                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-green-100 text-green-800">In Stock</span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm">
                                        <div class="flex items-center space-x-1">
                                            <button onclick="editProduct('<?php echo $product['id']; ?>', this)" data-description="<?php echo htmlspecialchars($product['description'] ?? '', ENT_QUOTES); ?>" data-image="<?php echo htmlspecialchars($product['image'] ?? '', ENT_QUOTES); ?>" data-name="<?php echo htmlspecialchars($product['name'] ?? '', ENT_QUOTES); ?>" data-category="<?php echo htmlspecialchars($product['category'] ?? '', ENT_QUOTES); ?>" data-brand="<?php echo htmlspecialchars($product['brand'] ?? '', ENT_QUOTES); ?>" data-size="<?php echo htmlspecialchars($product['size'] ?? '', ENT_QUOTES); ?>" data-type="<?php echo htmlspecialchars($product['type'] ?? '', ENT_QUOTES); ?>" data-price="<?php echo htmlspecialchars((string) $product['price'], ENT_QUOTES); ?>" data-stock-quantity="<?php echo (int) ($product['stockQuantity'] ?? 0); ?>" data-min-stock="<?php echo (int) ($product['minStock'] ?? 0); ?>" class="p-2 text-blue-600 hover:bg-blue-50 rounded-lg transition-colors" title="Edit Product">
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path>
                                                </svg>
                                            </button>
                                            <button onclick="deleteProduct('<?php echo $product['id']; ?>', this)" data-name="<?php echo htmlspecialchars($product['name'] ?? '', ENT_QUOTES); ?>" class="p-2 text-red-600 hover:bg-red-50 rounded-lg transition-colors" title="Delete Product">
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path>
                                                </svg>
                                            </button>
                                            <button
                                                onclick="openTransferModal('<?php echo $product['id']; ?>', this)"
                                                data-product-id="<?php echo (int) $product['id']; ?>"
                                                data-name="<?php echo htmlspecialchars($product['name'] ?? '', ENT_QUOTES); ?>"
                                                class="p-2 text-blue-700 hover:bg-blue-50 rounded-lg transition-colors"
                                                title="Transfer Product"
                                            >
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"></path>
                                                </svg>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Pagination -->
                    <div class="p-6 border-t border-gray-100 flex flex-col sm:flex-row items-center justify-between gap-4">
                        <div class="text-sm text-gray-600">
                            Showing <?php echo min($currentPage * $itemsPerPage, $totalProducts); ?> of <?php echo $totalProducts; ?> entries
                        </div>

                        <?php if ($totalPages > 1): ?>
                        <div class="flex items-center gap-1">
                            <!-- Previous Button -->
                            <a href="?page=<?php echo max(1, $currentPage - 1); ?>&per_page=<?php echo $itemsPerPage; ?>" 
                               class="w-8 h-8 flex items-center justify-center text-gray-500 hover:text-gray-700 transition-colors <?php echo $currentPage <= 1 ? 'opacity-30 pointer-events-none' : ''; ?>">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path>
                                </svg>
                            </a>

                            <!-- Page Numbers -->
                            <?php
                            $startPage = max(1, $currentPage - 2);
                            $endPage = min($totalPages, $currentPage + 2);
                            
                            if ($startPage > 1): ?>
                                <a href="?page=1&per_page=<?php echo $itemsPerPage; ?>" class="w-8 h-8 flex items-center justify-center text-sm font-medium text-gray-600 hover:text-blue-600 transition-colors">1</a>
                                <?php if ($startPage > 2): ?>
                                    <span class="w-8 h-8 flex items-center justify-center text-sm text-gray-400">...</span>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
                                <?php if ($i == $currentPage): ?>
                                    <span class="w-8 h-8 flex items-center justify-center text-sm font-medium text-white bg-blue-500 rounded"><?php echo $i; ?></span>
                                <?php else: ?>
                                    <a href="?page=<?php echo $i; ?>&per_page=<?php echo $itemsPerPage; ?>" class="w-8 h-8 flex items-center justify-center text-sm font-medium text-gray-600 hover:text-blue-600 transition-colors"><?php echo $i; ?></a>
                                <?php endif; ?>
                            <?php endfor; ?>

                            <?php if ($endPage < $totalPages): ?>
                                <?php if ($endPage < $totalPages - 1): ?>
                                    <span class="w-8 h-8 flex items-center justify-center text-sm text-gray-400">...</span>
                                <?php endif; ?>
                                <a href="?page=<?php echo $totalPages; ?>&per_page=<?php echo $itemsPerPage; ?>" class="w-8 h-8 flex items-center justify-center text-sm font-medium text-gray-600 hover:text-blue-600 transition-colors"><?php echo $totalPages; ?></a>
                            <?php endif; ?>

                            <!-- Next Button -->
                            <a href="?page=<?php echo min($totalPages, $currentPage + 1); ?>&per_page=<?php echo $itemsPerPage; ?>" 
                               class="w-8 h-8 flex items-center justify-center text-gray-500 hover:text-gray-700 transition-colors <?php echo $currentPage >= $totalPages ? 'opacity-30 pointer-events-none' : ''; ?>">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path>
                                </svg>
                            </a>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div id="transfer-history" class="bg-white rounded-2xl shadow-sm fade-in">
                    <div class="p-6 border-b border-gray-100 flex items-center justify-between">
                        <div>
                            <h3 class="text-lg font-semibold text-gray-800">Recent Transfers</h3>
                            <p class="text-sm text-gray-500 mt-1">Latest branch-to-branch product movements</p>
                        </div>
                        
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Product</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Route</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Quantity</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Remarks</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">By</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Date</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php if (empty($recentTransfers)): ?>
                                    <tr>
                                        <td colspan="6" class="px-6 py-10 text-center text-sm text-gray-500">
                                            No transfers yet. Use the Transfer button above to move product quantity between branches.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($recentTransfers as $transfer): ?>
                                        <tr class="hover:bg-gray-50 transition-colors">
                                            <td class="px-6 py-4 text-sm font-medium text-gray-800"><?php echo htmlspecialchars($transfer['product_name']); ?></td>
                                            <td class="px-6 py-4 text-sm text-gray-600">
                                                <?php echo htmlspecialchars($transfer['source_branch_name']); ?> to <?php echo htmlspecialchars($transfer['destination_branch_name']); ?>
                                            </td>
                                            <td class="px-6 py-4 text-sm text-gray-600"><?php echo (int) $transfer['quantity']; ?></td>
                                            <td class="px-6 py-4 text-sm text-gray-600"><?php echo htmlspecialchars($transfer['remarks'] ?: '-'); ?></td>
                                            <td class="px-6 py-4 text-sm text-gray-600"><?php echo htmlspecialchars($transfer['user_name']); ?></td>
                                            <td class="px-6 py-4 text-sm text-gray-600"><?php echo date('M d, Y h:i A', strtotime($transfer['created_at'])); ?></td>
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

        const inventoryProducts = <?php echo json_encode($transferProducts); ?>;
        const inventoryBranches = <?php echo json_encode($branchList); ?>;
        const productBranchStock = <?php echo json_encode($branchInventoryMap); ?>;
        const userBranchId = <?php echo json_encode($loggedInBranchId); ?>;

        function escapeHtml(value) {
            return String(value ?? '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        function buildTransferProductOptions(selectedProductId = '') {
            return inventoryProducts.map((product) => `
                <option value="${product.id}" ${String(product.id) === String(selectedProductId) ? 'selected' : ''}>
                    ${escapeHtml(product.name)}
                </option>
            `).join('');
        }

        function buildTransferBranchOptions(selectedBranchId = '', excludeBranchId = '') {
            return inventoryBranches
                .filter((branch) => excludeBranchId === '' || String(branch.id) !== String(excludeBranchId))
                .map((branch) => `
                    <option
                        value="${branch.id}"
                        ${String(branch.id) === String(selectedBranchId) ? 'selected' : ''}
                    >
                        ${escapeHtml(branch.branch_name)}
                    </option>
                `).join('');
        }

        function renderTransferAvailability(productId, sourceBranchId = '') {
            const productStock = productBranchStock[String(productId)] || productBranchStock[productId] || [];

            if (!productId) {
                return '<p class="text-xs text-gray-500">Select a product to view branch stock availability.</p>';
            }

            if (productStock.length === 0) {
                return '<p class="text-xs text-red-500">No branch stock is available for this product yet.</p>';
            }

            return productStock.map((entry) => {
                const isSelected = String(entry.branch_id) === String(sourceBranchId);
                return `
                    <div class="flex items-center justify-between rounded-xl border ${isSelected ? 'border-blue-200 bg-blue-50' : 'border-gray-200 bg-gray-50'} px-3 py-2">
                        <span class="text-sm text-gray-700">${escapeHtml(entry.branch_name)}</span>
                        <span class="text-sm font-semibold ${entry.quantity > 0 ? 'text-green-600' : 'text-red-600'}">${entry.quantity}</span>
                    </div>
                `;
            }).join('');
        }

        // View Inventory
        function viewInventory() {
            Swal.fire({
                icon: 'success',
                title: 'Inventory Loaded',
                text: 'Inventory data has been refreshed.',
                confirmButtonColor: '#1877f2',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                }
            });
        }

        // Stock In Modal
        function openStockInModal() {
            Swal.fire({
                title: 'Stock In',
                html: `
                    <div class="text-left">
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Select Item</label>
                            <select id="stockInItem" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="">Select item</option>
                                <option value="11kg">11kg LPG Cylinder</option>
                                <option value="22kg">22kg LPG Cylinder</option>
                                <option value="50kg">50kg LPG Cylinder</option>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Quantity</label>
                            <input type="number" id="stockInQty" placeholder="Enter quantity" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Branch</label>
                            <select id="stockInBranch" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="">Select branch</option>
                                <option value="main">Main Branch</option>
                                <option value="branch_a">Branch A</option>
                                <option value="branch_b">Branch B</option>
                                <option value="branch_c">Branch C</option>
                                <option value="branch_d">Branch D</option>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Remarks</label>
                            <textarea id="stockInRemarks" rows="2" placeholder="Optional remarks..." class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30 resize-none"></textarea>
                        </div>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Stock In',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#16a34a',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                },
                preConfirm: () => {
                    const item = document.getElementById('stockInItem').value;
                    const qty = document.getElementById('stockInQty').value;
                    const branch = document.getElementById('stockInBranch').value;

                    if (!item || !qty || !branch) {
                        Swal.showValidationMessage('Please fill in all required fields');
                        return false;
                    }

                    return { item, qty, branch };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Stock In Complete!',
                        text: 'Items have been added to inventory.',
                        confirmButtonColor: '#16a34a',
                        customClass: {
                            popup: 'rounded-2xl',
                            confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                        }
                    });
                }
            });
        }

        // Stock Out Modal
        function openStockOutModal() {
            Swal.fire({
                title: 'Stock Out',
                html: `
                    <div class="text-left">
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Select Item</label>
                            <select id="stockOutItem" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="">Select item</option>
                                <option value="11kg">11kg LPG Cylinder</option>
                                <option value="22kg">22kg LPG Cylinder</option>
                                <option value="50kg">50kg LPG Cylinder</option>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Quantity</label>
                            <input type="number" id="stockOutQty" placeholder="Enter quantity" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Branch</label>
                            <select id="stockOutBranch" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="">Select branch</option>
                                <option value="main">Main Branch</option>
                                <option value="branch_a">Branch A</option>
                                <option value="branch_b">Branch B</option>
                                <option value="branch_c">Branch C</option>
                                <option value="branch_d">Branch D</option>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Purpose</label>
                            <select id="stockOutPurpose" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="">Select purpose</option>
                                <option value="sale">Customer Sale</option>
                                <option value="transfer">Transfer</option>
                                <option value="repair">For Repair</option>
                                <option value="other">Other</option>
                            </select>
                        </div>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Stock Out',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#dc2626',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                },
                preConfirm: () => {
                    const item = document.getElementById('stockOutItem').value;
                    const qty = document.getElementById('stockOutQty').value;
                    const branch = document.getElementById('stockOutBranch').value;
                    const purpose = document.getElementById('stockOutPurpose').value;

                    if (!item || !qty || !branch || !purpose) {
                        Swal.showValidationMessage('Please fill in all required fields');
                        return false;
                    }

                    return { item, qty, branch, purpose };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Stock Out Complete!',
                        text: 'Items have been removed from inventory.',
                        confirmButtonColor: '#dc2626',
                        customClass: {
                            popup: 'rounded-2xl',
                            confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                        }
                    });
                }
            });
        }

        // Adjust Inventory Modal
        function openAdjustInventoryModal() {
            Swal.fire({
                title: 'Adjust Inventory',
                html: `
                    <div class="text-left">
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Select Item</label>
                            <select id="adjustItem" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="">Select item</option>
                                <option value="11kg">11kg LPG Cylinder</option>
                                <option value="22kg">22kg LPG Cylinder</option>
                                <option value="50kg">50kg LPG Cylinder</option>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Adjustment Type</label>
                            <select id="adjustType" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="">Select type</option>
                                <option value="increase">Increase</option>
                                <option value="decrease">Decrease</option>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Quantity</label>
                            <input type="number" id="adjustQty" placeholder="Enter quantity" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Branch</label>
                            <select id="adjustBranch" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="">Select branch</option>
                                <option value="main">Main Branch</option>
                                <option value="branch_a">Branch A</option>
                                <option value="branch_b">Branch B</option>
                                <option value="branch_c">Branch C</option>
                                <option value="branch_d">Branch D</option>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Remarks <span class="text-red-500">*</span></label>
                            <textarea id="adjustRemarks" rows="2" placeholder="Reason for adjustment (e.g., for repair, damaged, etc.)" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30 resize-none"></textarea>
                        </div>
                        <p class="text-xs text-gray-500">* Requires admin approval for certain adjustments</p>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Submit Adjustment',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#ca8a04',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                },
                preConfirm: () => {
                    const item = document.getElementById('adjustItem').value;
                    const type = document.getElementById('adjustType').value;
                    const qty = document.getElementById('adjustQty').value;
                    const branch = document.getElementById('adjustBranch').value;
                    const remarks = document.getElementById('adjustRemarks').value;

                    if (!item || !type || !qty || !branch || !remarks) {
                        Swal.showValidationMessage('Please fill in all required fields including remarks');
                        return false;
                    }

                    return { item, type, qty, branch, remarks };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Adjustment Submitted',
                        text: 'Adjustment requires admin approval.',
                        confirmButtonColor: '#ca8a04',
                        customClass: {
                            popup: 'rounded-2xl',
                            confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                        }
                    });
                }
            });
        }

        // Mark for Repair Modal
        function openMarkRepairModal() {
            Swal.fire({
                title: 'Mark for Repair',
                html: `
                    <div class="text-left">
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Select Item</label>
                            <select id="repairItem" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="">Select item</option>
                                <option value="11kg">11kg LPG Cylinder</option>
                                <option value="22kg">22kg LPG Cylinder</option>
                                <option value="50kg">50kg LPG Cylinder</option>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Quantity</label>
                            <input type="number" id="repairQty" placeholder="Enter quantity" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Branch</label>
                            <select id="repairBranch" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="">Select branch</option>
                                <option value="main">Main Branch</option>
                                <option value="branch_a">Branch A</option>
                                <option value="branch_b">Branch B</option>
                                <option value="branch_c">Branch C</option>
                                <option value="branch_d">Branch D</option>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Repair Description</label>
                            <textarea id="repairDesc" rows="2" placeholder="Describe the issue..." class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30 resize-none"></textarea>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Upload Image</label>
                            <input type="file" id="repairImage" accept="image/*" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Mark for Repair',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#ea580c',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                },
                preConfirm: () => {
                    const item = document.getElementById('repairItem').value;
                    const qty = document.getElementById('repairQty').value;
                    const branch = document.getElementById('repairBranch').value;
                    const desc = document.getElementById('repairDesc').value;

                    if (!item || !qty || !branch || !desc) {
                        Swal.showValidationMessage('Please fill in all required fields');
                        return false;
                    }

                    return { item, qty, branch, desc };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Marked for Repair!',
                        text: 'Item has been marked for repair.',
                        confirmButtonColor: '#ea580c',
                        customClass: {
                            popup: 'rounded-2xl',
                            confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                        }
                    });
                }
            });
        }

        // Transfer Products Modal
        function openTransferModal(productId = '', buttonElement = null) {
            const selectedProductId = productId || buttonElement?.dataset.productId || '';
            const selectedProductName = buttonElement?.dataset.name || '';

            Swal.fire({
                title: selectedProductName ? `Transfer ${selectedProductName}` : 'Transfer Product',
                html: `
                    <div class="text-left">
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Product</label>
                            <div class="w-full px-4 py-2.5 bg-gray-100 border border-gray-200 rounded-xl text-sm text-gray-800 font-medium">
                                ${selectedProductName || 'Select a product'}
                            </div>
                            <input type="hidden" id="transferItem" value="${selectedProductId}">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">From Branch</label>
                            <div class="w-full px-4 py-2.5 bg-gray-100 border border-gray-200 rounded-xl text-sm text-gray-800 font-medium">
                                ${inventoryBranches.find(b => String(b.id) === String(userBranchId))?.branch_name || 'Your Branch'}
                            </div>
                            <input type="hidden" id="transferFrom" value="${userBranchId}">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">To Branch</label>
                            <select id="transferTo" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <option value="">Select destination branch</option>
                                ${buildTransferBranchOptions('', userBranchId)}
                            </select>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Quantity</label>
                            <input type="number" id="transferQty" min="1" placeholder="Enter quantity" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Remarks</label>
                            <textarea id="transferRemarks" rows="2" placeholder="Optional remarks..." class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30 resize-none"></textarea>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Available Branch Stock</label>
                            <div id="transferAvailability" class="space-y-2"></div>
                        </div>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Transfer',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#2563eb',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                },
                didOpen: () => {
                    const productSelect = document.getElementById('transferItem');
                    const sourceSelect = document.getElementById('transferFrom');
                    const destinationSelect = document.getElementById('transferTo');
                    const availabilityContainer = document.getElementById('transferAvailability');

                    const refreshAvailability = () => {
                        availabilityContainer.innerHTML = renderTransferAvailability(productSelect.value, sourceSelect.value);
                    };

                    const refreshDestinationOptions = () => {
                        const currentDestination = destinationSelect.value;
                        destinationSelect.innerHTML = `
                            <option value="">Select destination branch</option>
                            ${buildTransferBranchOptions(currentDestination, sourceSelect.value)}
                        `;

                        if (sourceSelect.value && sourceSelect.value === currentDestination) {
                            destinationSelect.value = '';
                        }
                    };

                    refreshAvailability();
                    refreshDestinationOptions();
                },
                preConfirm: async () => {
                    const selectedId = document.getElementById('transferItem').value;
                    const qty = document.getElementById('transferQty').value;
                    const sourceBranchId = document.getElementById('transferFrom').value;
                    const destinationBranchId = document.getElementById('transferTo').value;
                    const remarks = document.getElementById('transferRemarks').value.trim();

                    if (!selectedId || !qty || !sourceBranchId || !destinationBranchId) {
                        Swal.showValidationMessage('Please fill in all required fields');
                        return false;
                    }

                    if (parseInt(qty, 10) <= 0) {
                        Swal.showValidationMessage('Transfer quantity must be greater than 0');
                        return false;
                    }

                    if (sourceBranchId === destinationBranchId) {
                        Swal.showValidationMessage('Source and destination branches cannot be the same');
                        return false;
                    }

                    const formData = new FormData();
                    formData.append('action', 'transfer_product');
                    formData.append('product_id', selectedId);
                    formData.append('source_branch_id', sourceBranchId);
                    formData.append('destination_branch_id', destinationBranchId);
                    formData.append('quantity', qty);
                    formData.append('remarks', remarks);

                    try {
                        return await submitInventoryAction(formData);
                    } catch (error) {
                        Swal.showValidationMessage(error.message);
                        return false;
                    }
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    showInventorySuccess(result.value?.message || 'Products have been transferred successfully.');
                }
            });
        }

        // View Stock Movements
        function viewStockMovements() {
            Swal.fire({
                title: '📜 Stock Movement Logs',
                html: `
                    <div class="text-left">
                        <p class="text-sm text-gray-600 mb-4">View detailed stock movement logs for all branches.</p>
                        <div class="space-y-2">
                            <div class="flex items-center p-2 bg-green-50 rounded">
                                <span class="text-xs font-medium text-green-700 mr-2">Stock In:</span>
                                <span class="text-xs text-gray-600">+50 items</span>
                            </div>
                            <div class="flex items-center p-2 bg-red-50 rounded">
                                <span class="text-xs font-medium text-red-700 mr-2">Stock Out:</span>
                                <span class="text-xs text-gray-600">-25 items</span>
                            </div>
                            <div class="flex items-center p-2 bg-blue-50 rounded">
                                <span class="text-xs font-medium text-blue-700 mr-2">Transfers:</span>
                                <span class="text-xs text-gray-600">30 items</span>
                            </div>
                        </div>
                    </div>
                `,
                confirmButtonText: 'Close',
                confirmButtonColor: '#9333ea',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                }
            });
        }

        // Edit Item
        function editItem(id) {
            // Find the item details from the table
            const row = event.target.closest('tr');
            const cells = row.querySelectorAll('td');
            const itemName = cells[1].textContent;
            const itemType = cells[2].textContent;
            const branch = cells[3].textContent;
            const filled = cells[4].textContent;
            const empty = cells[5].textContent;
            const total = cells[6].textContent;
            const status = cells[7].textContent;

            Swal.fire({
                title: 'Edit Item - ' + id,
                html: `
                    <div class="text-left">
                        <div class="space-y-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Item ID</label>
                                <input type="text" value="${id}" disabled class="w-full px-4 py-2.5 bg-gray-100 border border-gray-200 rounded-xl text-sm text-gray-600">
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Item Name</label>
                                <input type="text" id="editItemName" value="${itemName}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Type</label>
                                <input type="text" id="editItemType" value="${itemType}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Branch</label>
                                <select id="editBranch" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                    <option value="Main Branch" ${branch === 'Main Branch' ? 'selected' : ''}>Main Branch</option>
                                    <option value="Branch A" ${branch === 'Branch A' ? 'selected' : ''}>Branch A</option>
                                    <option value="Branch B" ${branch === 'Branch B' ? 'selected' : ''}>Branch B</option>
                                    <option value="Branch C" ${branch === 'Branch C' ? 'selected' : ''}>Branch C</option>
                                    <option value="Branch D" ${branch === 'Branch D' ? 'selected' : ''}>Branch D</option>
                                </select>
                            </div>
                            <div class="grid grid-cols-3 gap-3">
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Filled</label>
                                    <input type="number" id="editFilled" value="${filled}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Empty</label>
                                    <input type="number" id="editEmpty" value="${empty}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Total</label>
                                    <input type="number" id="editTotal" value="${total}" disabled class="w-full px-4 py-2.5 bg-gray-100 border border-gray-200 rounded-xl text-sm text-gray-600">
                                </div>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Status</label>
                                <select id="editStatus" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                    <option value="Normal" ${status === 'Normal' ? 'selected' : ''}>Normal</option>
                                    <option value="Low Stock" ${status === 'Low Stock' ? 'selected' : ''}>Low Stock</option>
                                    <option value="Critical" ${status === 'Critical' ? 'selected' : ''}>Critical</option>
                                </select>
                            </div>
                        </div>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Save Changes',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#1877f2',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                },
                preConfirm: () => {
                    const itemName = document.getElementById('editItemName').value;
                    const itemType = document.getElementById('editItemType').value;
                    const branch = document.getElementById('editBranch').value;
                    const filled = document.getElementById('editFilled').value;
                    const empty = document.getElementById('editEmpty').value;
                    const status = document.getElementById('editStatus').value;

                    if (!itemName || !itemType || !branch) {
                        Swal.showValidationMessage('Please fill in all required fields');
                        return false;
                    }

                    return { itemName, itemType, branch, filled, empty, status };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Item Updated!',
                        text: 'The item has been updated successfully.',
                        confirmButtonColor: '#1877f2',
                        customClass: {
                            popup: 'rounded-2xl',
                            confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                        }
                    });
                }
            });
        }

        async function submitInventoryAction(formData) {
            const response = await fetch(window.location.href, {
                method: 'POST',
                body: formData
            });

            const text = await response.text();
            let data;

            try {
                data = JSON.parse(text);
            } catch (error) {
                console.error('Server response:', text);
                throw new Error('Server returned an invalid response.');
            }

            if (!data.success) {
                throw new Error(data.message || 'Request failed.');
            }

            return data;
        }

        function showInventorySuccess(message) {
            Swal.fire({
                icon: 'success',
                title: 'Success',
                text: message,
                confirmButtonColor: '#4f46e5',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                }
            }).then(() => window.location.reload());
        }

        function showInventoryError(message) {
            Swal.fire({
                icon: 'error',
                title: 'Unable to continue',
                text: message,
                confirmButtonColor: '#dc2626',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                }
            });
        }

        // Add New Product Modal
        function openAddProductModal() {
            Swal.fire({
                title: 'Add New Product',
                html: `
                    <div class="text-left">
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Product Name *</label>
                            <input type="text" id="productName" placeholder="e.g., 11kg LPG Cylinder" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500/30">
                        </div>
                        <div class="grid grid-cols-2 gap-4 mb-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Category *</label>
                                <select id="productCategory" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500/30">
                                    <option value="">Select Category</option>
                                    <option value="LPG Refill">LPG Refill</option>
                                    <option value="Cylinder Tanks">Cylinder Tanks</option>
                                    <option value="Accessories">Accessories</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Brand *</label>
                                <select id="productBrand" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500/30">
                                    <option value="">Select Brand</option>
                                    <option value="Tin&Mig">Tin&Mig</option>
                                    <option value="Gasul">Gasul</option>
                                </select>
                            </div>
                        </div>
                        <div class="grid grid-cols-2 gap-4 mb-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Size *</label>
                                <select id="productSize" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500/30">
                                    <option value="">Select Size</option>
                                    <option value="2.7kg">2.7kg</option>
                                    <option value="5kg">5kg</option>
                                    <option value="11kg">11kg</option>
                                    <option value="22kg">22kg</option>
                                    <option value="50kg">50kg</option>
                                    <option value="N/A">N/A</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Product Type</label>
                                <input type="text" id="productType" placeholder="e.g., Standard (Optional)" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500/30">
                            </div>
                        </div>
                        <div class="grid grid-cols-2 gap-4 mb-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Unit Price (₱) *</label>
                                <input type="number" id="productPrice" placeholder="0.00" step="0.01" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500/30">
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Stock Quantity *</label>
                                <input type="number" id="productStockQuantity" placeholder="0" value="0" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500/30">
                            </div>
                        </div>
                        <div class="grid grid-cols-1 gap-4 mb-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Minimum Stock Level *</label>
                                <input type="number" id="productMinStock" placeholder="50" value="50" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500/30">
                            </div>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Description (Optional)</label>
                            <textarea id="productDescription" rows="3" placeholder="Product description..." class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500/30 resize-none"></textarea>
                        </div>
                        <div class="mb-2">
                            <label class="block text-sm font-medium text-gray-700 mb-2">Product Image (Optional)</label>
                            <input type="file" id="productImage" accept="image/png,image/jpeg,image/gif,image/webp" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500/30">
                            <p class="text-xs text-gray-500 mt-2">Accepted formats: JPG, PNG, GIF, WEBP. Max 5MB.</p>
                        </div>
                    </div>
                `,
                width: '600px',
                showCancelButton: true,
                confirmButtonText: 'Add Product',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#4f46e5',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                },
                preConfirm: async () => {
                    const name = document.getElementById('productName').value;
                    const category = document.getElementById('productCategory').value;
                    const brand = document.getElementById('productBrand').value;
                    const size = document.getElementById('productSize').value;
                    const type = document.getElementById('productType').value;
                    const price = document.getElementById('productPrice').value;
                    const stockQuantity = document.getElementById('productStockQuantity').value;
                    const minStock = document.getElementById('productMinStock').value;
                    const description = document.getElementById('productDescription').value;
                    const imageInput = document.getElementById('productImage');
                    const imageFile = imageInput.files[0];

                    if (!name || !category || !brand || !size || !price || stockQuantity === '' || !minStock) {
                        Swal.showValidationMessage('Please fill in all required fields');
                        return false;
                    }

                    if (parseFloat(price) <= 0) {
                        Swal.showValidationMessage('Price must be greater than 0');
                        return false;
                    }

                    if (parseFloat(stockQuantity) < 0) {
                        Swal.showValidationMessage('Stock quantity cannot be negative');
                        return false;
                    }

                    if (parseFloat(minStock) < 0) {
                        Swal.showValidationMessage('Minimum stock level cannot be negative');
                        return false;
                    }

                    const formData = new FormData();
                    formData.append('action', 'add_product');
                    formData.append('name', name);
                    formData.append('category', category);
                    formData.append('brand', brand);
                    formData.append('size', size);
                    formData.append('type', type);
                    formData.append('price', price);
                    formData.append('stock_quantity', stockQuantity);
                    formData.append('min_stock', minStock);
                    formData.append('description', description);

                    if (imageFile) {
                        formData.append('image', imageFile);
                    }

                    try {
                        return await submitInventoryAction(formData);
                    } catch (error) {
                        Swal.showValidationMessage(error.message);
                        return false;
                    }
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    showInventorySuccess(result.value?.message || 'New product has been added successfully and is now available in the POS system.');
                }
            });
        }

        function editProduct(id, buttonElement = null) {
            const editButton = buttonElement;
            const productName = editButton?.dataset.name || '';
            const category = editButton?.dataset.category || '';
            const brand = editButton?.dataset.brand || '';
            const size = editButton?.dataset.size || '';
            const type = editButton?.dataset.type || '';
            const price = editButton?.dataset.price || '';
            const stockQuantity = editButton?.dataset.stockQuantity || '0';
            const minStock = editButton?.dataset.minStock || '0';
            const description = editButton?.dataset.description || '';
            const image = editButton?.dataset.image || '';

            Swal.fire({
                title: `Edit Product - ${productName}`,
                html: `
                    <div class="text-left">
                        <div class="space-y-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Current Image</label>
                                ${image ? `
                                    <div class="rounded-2xl border border-gray-200 bg-gray-50 p-4">
                                        <img src="${image}" alt="${productName}" class="w-full max-h-56 object-contain rounded-xl bg-white">
                                    </div>
                                ` : `
                                    <div class="rounded-2xl border border-dashed border-gray-300 bg-gray-50 p-4 text-sm text-gray-500">
                                        No image uploaded for this product.
                                    </div>
                                `}
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Replace Image</label>
                                <input type="file" id="editProductImage" accept="image/png,image/jpeg,image/gif,image/webp" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <p class="text-xs text-gray-500 mt-2">Selecting a new file will automatically replace the current image. Accepted formats: JPG, PNG, GIF, WEBP. Max 5MB.</p>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Product Name *</label>
                                <input type="text" id="editProductName" value="${productName}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                            </div>
                            <div class="grid grid-cols-2 gap-4">
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Category *</label>
                                    <select id="editProductCategory" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                        <option value="LPG Refill" ${category === 'LPG Refill' ? 'selected' : ''}>LPG Refill</option>
                                        <option value="Cylinder Tanks" ${category === 'Cylinder Tanks' ? 'selected' : ''}>Cylinder Tanks</option>
                                        <option value="Accessories" ${category === 'Accessories' ? 'selected' : ''}>Accessories</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Brand *</label>
                                    <select id="editProductBrand" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                        <option value="Tin&Mig" ${brand === 'Tin&Mig' ? 'selected' : ''}>Tin&Mig</option>
                                        <option value="Gasul" ${brand === 'Gasul' ? 'selected' : ''}>Gasul</option>
                                    </select>
                                </div>
                            </div>
                            <div class="grid grid-cols-2 gap-4">
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Size *</label>
                                    <select id="editProductSize" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                        <option value="2.7kg" ${size === '2.7kg' ? 'selected' : ''}>2.7kg</option>
                                        <option value="5kg" ${size === '5kg' ? 'selected' : ''}>5kg</option>
                                        <option value="11kg" ${size === '11kg' ? 'selected' : ''}>11kg</option>
                                        <option value="22kg" ${size === '22kg' ? 'selected' : ''}>22kg</option>
                                        <option value="50kg" ${size === '50kg' ? 'selected' : ''}>50kg</option>
                                        <option value="N/A" ${size === 'N/A' || !size ? 'selected' : ''}>N/A</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Type</label>
                                    <input type="text" id="editProductType" value="${type}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                </div>
                            </div>
                            <div class="grid grid-cols-2 gap-4">
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Unit Price (PHP) *</label>
                                    <input type="number" id="editProductPrice" value="${price}" step="0.01" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Stock Quantity *</label>
                                    <input type="number" id="editProductStockQuantity" value="${stockQuantity}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                </div>
                            </div>
                            <div class="grid grid-cols-1 gap-4">
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Minimum Stock *</label>
                                    <input type="number" id="editProductMinStock" value="${minStock}" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                </div>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Description</label>
                                <textarea id="editProductDescription" rows="3" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30 resize-none">${description}</textarea>
                            </div>
                        </div>
                    </div>
                `,
                width: '600px',
                showCancelButton: true,
                confirmButtonText: 'Save Changes',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#1877f2',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                },
                preConfirm: async () => {
                    const name = document.getElementById('editProductName').value;
                    const updatedCategory = document.getElementById('editProductCategory').value;
                    const updatedBrand = document.getElementById('editProductBrand').value;
                    const updatedSize = document.getElementById('editProductSize').value;
                    const updatedType = document.getElementById('editProductType').value;
                    const updatedPrice = document.getElementById('editProductPrice').value;
                    const updatedStockQuantity = document.getElementById('editProductStockQuantity').value;
                    const updatedMinStock = document.getElementById('editProductMinStock').value;
                    const updatedDescription = document.getElementById('editProductDescription').value;
                    const imageInput = document.getElementById('editProductImage');
                    const imageFile = imageInput.files[0];

                    if (!name || !updatedCategory || !updatedBrand || !updatedSize || !updatedPrice || updatedStockQuantity === '' || !updatedMinStock) {
                        Swal.showValidationMessage('Please fill in all required fields');
                        return false;
                    }

                    if (parseFloat(updatedPrice) <= 0) {
                        Swal.showValidationMessage('Price must be greater than 0');
                        return false;
                    }

                    if (parseFloat(updatedStockQuantity) < 0) {
                        Swal.showValidationMessage('Stock quantity cannot be negative');
                        return false;
                    }

                    if (parseFloat(updatedMinStock) < 0) {
                        Swal.showValidationMessage('Minimum stock level cannot be negative');
                        return false;
                    }

                    const formData = new FormData();
                    formData.append('action', 'edit_product');
                    formData.append('product_id', id);
                    formData.append('name', name);
                    formData.append('category', updatedCategory);
                    formData.append('brand', updatedBrand);
                    formData.append('size', updatedSize);
                    formData.append('type', updatedType);
                    formData.append('price', updatedPrice);
                    formData.append('stock_quantity', updatedStockQuantity);
                    formData.append('min_stock', updatedMinStock);
                    formData.append('description', updatedDescription);

                    if (imageFile) {
                        formData.append('image', imageFile);
                    }

                    try {
                        return await submitInventoryAction(formData);
                    } catch (error) {
                        Swal.showValidationMessage(error.message);
                        return false;
                    }
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    showInventorySuccess(result.value?.message || 'Product has been updated successfully.');
                }
            });
        }

        async function deleteProduct(id, buttonElement = null) {
            const productName = buttonElement?.dataset.name || 'this product';

            const result = await Swal.fire({
                title: 'Delete Product?',
                text: `Are you sure you want to delete ${productName}? This action cannot be undone.`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Yes, Delete',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#dc2626',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                }
            });

            if (!result.isConfirmed) {
                return;
            }

            const formData = new FormData();
            formData.append('action', 'delete_product');
            formData.append('product_id', id);

            try {
                const response = await submitInventoryAction(formData);
                showInventorySuccess(response.message || 'Product has been deleted successfully.');
            } catch (error) {
                showInventoryError(error.message);
            }
        }


        // View Product Details Modal
        function viewProductDetails(name, category, type, price, stockQuantity, minStock, description, image, id = null, buttonElement = null) {
            Swal.fire({
                title: 'Product Details',
                html: `
                    <div class="text-left space-y-4">
                        ${image ? `
                        <div class="bg-gray-50 rounded-xl p-4">
                            <label class="block text-xs text-gray-500 mb-3">Product Image</label>
                            <img src="${image}" alt="${name}" class="w-full max-h-56 object-contain rounded-xl border border-gray-200 bg-white">
                        </div>
                        ` : ''}
                        <div class="bg-gray-50 rounded-xl p-4">
                            <div class="mb-4">
                                <label class="block text-xs text-gray-500 mb-1">Product Name</label>
                                <p class="text-base font-semibold text-gray-800">${name}</p>
                            </div>
                            <div class="grid grid-cols-2 gap-4 mb-4">
                                <div>
                                    <label class="block text-xs text-gray-500 mb-1">Category</label>
                                    <span class="inline-block px-2 py-1 bg-blue-100 text-blue-700 text-xs rounded-full">${category}</span>
                                </div>
                                <div>
                                    <label class="block text-xs text-gray-500 mb-1">Type</label>
                                    <p class="text-sm font-medium text-gray-800">${type}</p>
                                </div>
                            </div>
                            <div class="grid grid-cols-2 gap-4">
                                <div>
                                    <label class="block text-xs text-gray-500 mb-1">Unit Price</label>
                                    <p class="text-lg font-bold text-indigo-600">₱${parseFloat(price).toFixed(2)}</p>
                                </div>
                                <div>
                                    <label class="block text-xs text-gray-500 mb-1">Stock Quantity</label>
                                    <p class="text-sm font-medium text-gray-800">${stockQuantity} units</p>
                                </div>
                            </div>
                            <div class="grid grid-cols-1 gap-4">
                                <div>
                                    <label class="block text-xs text-gray-500 mb-1">Min Stock Level</label>
                                    <p class="text-sm font-medium text-gray-800">${minStock} units</p>
                                </div>
                            </div>
                        </div>
                        ${description ? `
                        <div class="bg-gray-50 rounded-xl p-4">
                            <label class="block text-xs text-gray-500 mb-1">Description</label>
                            <p class="text-sm text-gray-700">${description}</p>
                        </div>
                        ` : ''}
                    </div>
                `,
                showCancelButton: true,
                showConfirmButton: true,
                confirmButtonText: 'Edit Product',
                cancelButtonText: 'Close',
                confirmButtonColor: '#1877f2',
                cancelButtonColor: '#6b7280',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium',
                    cancelButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                }
            }).then((result) => {
                if (result.isConfirmed && id) {
                    editProduct(id, buttonElement);
                }
            });
        }

        // Export Products to CSV
        function exportProducts() {
            // Get the products table data
            const rows = document.querySelectorAll('#productTable tbody tr');
            if (rows.length === 0) {
                Swal.fire({
                    icon: 'info',
                    title: 'No Data',
                    text: 'No products to export.',
                    confirmButtonColor: '#1877f2',
                    customClass: {
                        popup: 'rounded-2xl',
                        confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                    }
                });
                return;
            }

            let csv = 'Product Name,Category,Type,Price,Stock Quantity,Min Stock\n';
            
            rows.forEach(row => {
                const cells = row.querySelectorAll('td');
                if (cells.length >= 7) {
                    const rowData = [
                        cells[0].textContent.trim(),
                        cells[1].textContent.trim(),
                        cells[2].textContent.trim(),
                        cells[3].textContent.trim().replace(/[^^\d.]/g, ''),
                        cells[4].textContent.trim(),
                        cells[5].textContent.trim()
                    ];
                    csv += rowData.join(',') + '\n';
                }
            });

            // Create download link
            const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
            const link = document.createElement('a');
            const url = URL.createObjectURL(blob);
            link.setAttribute('href', url);
            link.setAttribute('download', 'products_' + new Date().toISOString().split('T')[0] + '.csv');
            link.style.visibility = 'hidden';
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);

            Swal.fire({
                icon: 'success',
                title: 'Export Complete!',
                text: 'Products have been exported to CSV.',
                confirmButtonColor: '#1877f2',
                customClass: {
                    popup: 'rounded-2xl',
                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                }
            });
        }

        // Combined filter function
        function applyFilters() {
            const searchTerm = document.getElementById('searchProducts')?.value.toLowerCase() || '';
            const category = document.getElementById('categoryFilter')?.value.toLowerCase() || '';
            const brand = document.getElementById('brandFilter')?.value.toLowerCase() || '';
            const size = document.getElementById('sizeFilter')?.value.toLowerCase() || '';
            const stockStatus = document.getElementById('stockFilter')?.value || '';

            const rows = document.querySelectorAll('#productTable tbody tr');
            rows.forEach(row => {
                const cells = row.querySelectorAll('td');
                if (cells.length < 7) return;

                const rowText = row.textContent.toLowerCase();
                const rowCategory = cells[2]?.textContent.toLowerCase().trim() || '';
                const rowBrand = cells[3]?.textContent.toLowerCase().trim() || '';
                const rowSize = cells[4]?.textContent.toLowerCase().trim() || '';

                // Stock status calculation
                const stockQtyCell = cells[6];
                const stockText = stockQtyCell?.textContent.trim() || '';
                const stockQty = parseInt(stockText) || 0;
                let minStock = 0;
                const stockMatch = stockText.match(/(\d+)/);
                if (stockMatch) {
                    // Extract min stock from data attribute or use default
                    minStock = parseInt(row.dataset.minStock) || 0;
                }

                let show = true;

                // Search filter
                if (searchTerm && !rowText.includes(searchTerm)) {
                    show = false;
                }

                // Category filter
                if (category && rowCategory !== category) {
                    show = false;
                }

                // Brand filter
                if (brand && rowBrand !== brand) {
                    show = false;
                }

                // Size filter
                if (size && rowSize !== size) {
                    show = false;
                }

                // Stock status filter
                if (stockStatus === 'out_of_stock') {
                    show = show && stockQty === 0;
                } else if (stockStatus === 'low_stock') {
                    show = show && stockQty > 0 && stockQty < minStock;
                } else if (stockStatus === 'in_stock') {
                    show = show && stockQty >= minStock && stockQty > 0;
                }

                row.style.display = show ? '' : 'none';
            });

            // Update product count
            const visibleRows = document.querySelectorAll('#productTable tbody tr:not([style*="display: none"])');
            const productCountEl = document.getElementById('productCount');
            if (productCountEl) {
                productCountEl.textContent = visibleRows.length + ' products';
            }
        }

        document.getElementById('searchProducts')?.addEventListener('input', applyFilters);
        document.getElementById('categoryFilter')?.addEventListener('change', applyFilters);
        document.getElementById('brandFilter')?.addEventListener('change', applyFilters);
        document.getElementById('sizeFilter')?.addEventListener('change', applyFilters);
        document.getElementById('stockFilter')?.addEventListener('change', applyFilters);

        // Change items per page
        function changeItemsPerPage(perPage) {
            const url = new URL(window.location.href);
            url.searchParams.set('per_page', perPage);
            url.searchParams.set('page', 1);
            window.location.href = url.toString();
        }

        // Select All checkbox functionality
        document.getElementById('selectAll')?.addEventListener('change', function(e) {
            const isChecked = e.target.checked;
            const checkboxes = document.querySelectorAll('.product-checkbox');
            checkboxes.forEach(checkbox => {
                checkbox.checked = isChecked;
            });
        });

        // Update select all checkbox state based on individual checkboxes
        document.querySelectorAll('.product-checkbox')?.forEach(checkbox => {
            checkbox.addEventListener('change', function() {
                const allCheckboxes = document.querySelectorAll('.product-checkbox');
                const checkedCheckboxes = document.querySelectorAll('.product-checkbox:checked');
                const selectAllCheckbox = document.getElementById('selectAll');
                if (selectAllCheckbox) {
                    selectAllCheckbox.checked = checkedCheckboxes.length === allCheckboxes.length;
                    selectAllCheckbox.indeterminate = checkedCheckboxes.length > 0 && checkedCheckboxes.length < allCheckboxes.length;
                }
            });
        });

        // Get selected product IDs
        function getSelectedProducts() {
            const selected = [];
            document.querySelectorAll('.product-checkbox:checked').forEach(checkbox => {
                selected.push(checkbox.value);
            });
            return selected;
        }
    </script>
</body>
</html>
