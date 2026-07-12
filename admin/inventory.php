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
require_once '../config/auth.php';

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

function normalizeProductCategoryKey($category) {
    $value = strtolower(trim((string) $category));
    $value = str_replace(['&', '-'], ['and', '_'], $value);
    $value = preg_replace('/[^a-z0-9]+/', '_', $value);
    $value = trim((string) $value, '_');

    if (strpos($value, 'cylinder') !== false || strpos($value, 'empty') !== false) {
        return 'cylinder_tanks';
    }
    if (strpos($value, 'refill') !== false || strpos($value, 'filled') !== false) {
        return 'lpg_refill_only';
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

function annotateProductPairStatus(array $products): array {
    $normalizedProducts = [];
    foreach ($products as $index => $product) {
        $categoryKey = normalizeProductCategoryKey($product['category'] ?? '');
        $brandKey = normalizeBrandKey($product['brand'] ?? '');
        $size = trim((string) ($product['size'] ?? ''));
        $variantType = trim((string) ($product['variant_type'] ?? ''));

        $normalizedProducts[$index] = [
            'categoryKey' => $categoryKey,
            'brandKey' => $brandKey,
            'size' => $size,
            'variantType' => $variantType,
        ];
    }

    foreach ($products as $index => &$product) {
        $categoryKey = $normalizedProducts[$index]['categoryKey'];
        $product['pair_warning'] = '';
        $product['pair_ok'] = true;

        if (!in_array($categoryKey, ['lpg_refill_only', 'cylinder_tanks'], true)) {
            continue;
        }

        $targetCategory = $categoryKey === 'lpg_refill_only' ? 'cylinder_tanks' : 'lpg_refill_only';
        $hasMatch = false;

        foreach ($normalizedProducts as $candidateIndex => $candidate) {
            if ($candidateIndex === $index) {
                continue;
            }
            if ($candidate['categoryKey'] !== $targetCategory) {
                continue;
            }
            if ($candidate['size'] !== $normalizedProducts[$index]['size']) {
                continue;
            }
            if ($candidate['variantType'] !== $normalizedProducts[$index]['variantType']) {
                continue;
            }
            if ($candidate['brandKey'] !== $normalizedProducts[$index]['brandKey']) {
                continue;
            }

            $hasMatch = true;
            break;
        }
    }
    unset($product);

    return $products;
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

    // Check and add variant_type column
    $variantResult = $conn->query("SHOW COLUMNS FROM products LIKE 'variant_type'");
    if (!$variantResult || $variantResult->num_rows === 0) {
        if ($conn->query("ALTER TABLE products ADD COLUMN variant_type VARCHAR(50) DEFAULT 'Pull-Valve' AFTER size") !== true) {
            return false;
        }
    }

    // Drop type column if it exists
    $typeResult = $conn->query("SHOW COLUMNS FROM products LIKE 'type'");
    if ($typeResult && $typeResult->num_rows > 0) {
        if ($conn->query("ALTER TABLE products DROP COLUMN type") !== true) {
            return false;
        }
    }

    return true;
}

function ensureProductRefillPriceColumns($conn) {
    static $checked = false;

    if ($checked) {
        return true;
    }

    $checked = true;

    // Check and add refill_price column
    $refillPriceResult = $conn->query("SHOW COLUMNS FROM products LIKE 'refill_price'");
    if (!$refillPriceResult || $refillPriceResult->num_rows === 0) {
        if ($conn->query("ALTER TABLE products ADD COLUMN refill_price DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER price") !== true) {
            return false;
        }
    }

    // Check and add tank_refill_price column
    $tankRefillPriceResult = $conn->query("SHOW COLUMNS FROM products LIKE 'tank_refill_price'");
    if (!$tankRefillPriceResult || $tankRefillPriceResult->num_rows === 0) {
        if ($conn->query("ALTER TABLE products ADD COLUMN tank_refill_price DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER refill_price") !== true) {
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
    if ($checkStmt) {
        $checkStmt->bind_param('i', $productId);
        $checkStmt->execute();
        $result = $checkStmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $checkStmt->close();
    } else {
        return false;
    }

    if (($row['item_count'] ?? 0) > 0) {
        return true;
    }

    $insertStmt = $conn->prepare("INSERT INTO inventory_items (product_id, branch_id, quantity) VALUES (?, ?, ?)");
    if ($insertStmt) {
        $insertStmt->bind_param('iii', $productId, $defaultBranchId, $totalStock);
        $success = $insertStmt->execute();
        $insertStmt->close();
    } else {
        return false;
    }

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
    if ($branchStmt) {
        $branchStmt->bind_param('ii', $productId, $userBranchId);
        $branchStmt->execute();
        $branchResult = $branchStmt->get_result();
        $branchRow = $branchResult ? $branchResult->fetch_assoc() : null;
        $branchStmt->close();
    } else {
        return false;
    }

    $branchQuantity = (int) ($branchRow['branch_quantity'] ?? 0);

    // Update products.stock_quantity to match user's branch stock
    $updateStmt = $conn->prepare("UPDATE products SET stock_quantity = ? WHERE id = ?");
    if ($updateStmt) {
        $updateStmt->bind_param('ii', $branchQuantity, $productId);
        $success = $updateStmt->execute();
        $updateStmt->close();
    } else {
        return false;
    }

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
        if (!ensureProductImageColumn($conn) || !ensureProductStockQuantityColumn($conn) || !ensureProductBrandSizeColumns($conn) || !ensureProductRefillPriceColumns($conn) || !ensureInventoryTables($conn)) {
            respondJson(false, 'Unable to prepare product fields: ' . $conn->error);
        }

        $name = trim($_POST['name'] ?? '');
        $category = trim($_POST['category'] ?? '');
        $brand = trim($_POST['brand'] ?? '');
        $size = trim($_POST['size'] ?? '');
        $variantType = trim($_POST['variant_type'] ?? '');
        $price = trim($_POST['price'] ?? '');
        $refillPrice = trim($_POST['refill_price'] ?? '0');
        $tankRefillPrice = trim($_POST['tank_refill_price'] ?? '0');
        $stockQuantity = trim($_POST['stock_quantity'] ?? '0');
        $description = trim($_POST['description'] ?? '');

        // Required fields: name, category, price always; brand and size only for non-accessories
        $isAccessory = (stripos($category, 'accessor') !== false);
        if ($name === '' || $category === '' || $price === '' || (!$isAccessory && ($brand === '' || $size === ''))) {
            respondJson(false, 'Please fill in all required fields.');
        }

        if (!is_numeric($price) || (float) $price <= 0) {
            respondJson(false, 'Price must be greater than 0.');
        }

        if (!is_numeric($stockQuantity) || (int) $stockQuantity < 0) {
            respondJson(false, 'Stock quantity cannot be negative.');
        }

        try {
            $imagePath = handleProductImageUpload($_FILES['image'] ?? null);
        } catch (RuntimeException $exception) {
            respondJson(false, $exception->getMessage());
        }

        $conn->begin_transaction();

        try {
            $stmt = $conn->prepare("
                INSERT INTO products (
                    name, category, brand, size, variant_type, description, image, price, refill_price, tank_refill_price, stock_quantity
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $priceValue = (float) $price;
            $refillPriceValue = (float) $refillPrice;
            $tankRefillPriceValue = (float) $tankRefillPrice;
            $stockQuantityValue = (int) $stockQuantity;
            $stmt->bind_param(
                'sssssssdddi',
                $name,
                $category,
                $brand,
                $size,
                $variantType,
                $description,
                $imagePath,
                $priceValue,
                $refillPriceValue,
                $tankRefillPriceValue,
                $stockQuantityValue
            );

            if (!$stmt->execute()) {
                throw new RuntimeException('Failed to create product: ' . $stmt->error);
            }
            $newProductId = $stmt->insert_id;
            $stmt->close();

            $primaryBranchId = getPrimaryBranchId($conn);
            if ($primaryBranchId > 0) {
                ensureProductInventoryInitialized($conn, $newProductId, $stockQuantityValue, $primaryBranchId);
            }

            $conn->commit();

            respondJson(true, 'Product added successfully.', [
                'product' => [
                    'id' => $newProductId,
                    'name' => $name,
                    'price' => $priceValue,
                    'category' => normalizeProductCategoryKey($category),
                    'stock' => $stockQuantityValue,
                    'image' => $imagePath ?: 'https://via.placeholder.com/150x150/3b82f6/ffffff?text=Product',
                    'brand' => $brand,
                    'size' => $size,
                    'variant_type' => $variantType,
                ],
            ]);
        } catch (Throwable $exception) {
            $conn->rollback();
            respondJson(false, $exception->getMessage());
        }
    }

    if ($action === 'edit_product') {
        if (!ensureProductImageColumn($conn) || !ensureProductStockQuantityColumn($conn) || !ensureProductBrandSizeColumns($conn) || !ensureProductRefillPriceColumns($conn) || !ensureInventoryTables($conn)) {
            respondJson(false, 'Unable to prepare product fields: ' . $conn->error);
        }

        $productId = (int) ($_POST['product_id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $category = trim($_POST['category'] ?? '');
        $brand = trim($_POST['brand'] ?? '');
        $size = trim($_POST['size'] ?? '');
        $variantType = trim($_POST['variant_type'] ?? '');
        $price = trim($_POST['price'] ?? '');
        $refillPrice = trim($_POST['refill_price'] ?? '0');
        $tankRefillPrice = trim($_POST['tank_refill_price'] ?? '0');
        $stockQuantity = trim($_POST['stock_quantity'] ?? '0');
        $description = trim($_POST['description'] ?? '');
        // Required fields: name, category, price always; brand and size only for non-accessories
        $isAccessory = (stripos($category, 'accessor') !== false);
        if ($productId <= 0 || $name === '' || $category === '' || $price === '' || (!$isAccessory && ($brand === '' || $size === ''))) {
            respondJson(false, 'Please fill in all required fields.');
        }

        if (!is_numeric($price) || (float) $price <= 0) {
            respondJson(false, 'Price must be greater than 0.');
        }

        if (!is_numeric($stockQuantity) || (int) $stockQuantity < 0) {
            respondJson(false, 'Stock quantity cannot be negative.');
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
            SET name = ?, category = ?, brand = ?, size = ?, variant_type = ?, description = ?, image = ?, price = ?, refill_price = ?, tank_refill_price = ?, stock_quantity = ?
            WHERE id = ?
        ");

        $priceValue = (float) $price;
        $refillPriceValue = (float) $refillPrice;
        $tankRefillPriceValue = (float) $tankRefillPrice;
        $stockQuantityValue = (int) $stockQuantity;
        $stmt->bind_param('sssssssdddis', $name, $category, $brand, $size, $variantType, $description, $imagePath, $priceValue, $refillPriceValue, $tankRefillPriceValue, $stockQuantityValue, $productId);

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

            $prodStmt = $conn->prepare("SELECT id, name, category, brand, size, variant_type FROM products WHERE id = ?");
            $prodStmt->bind_param('i', $productId);
            $prodStmt->execute();
            $selectedProduct = $prodStmt->get_result()->fetch_assoc();
            $prodStmt->close();

            if (!$selectedProduct) {
                throw new RuntimeException('Selected product was not found.');
            }

            $categoryKey = normalizeProductCategoryKey($selectedProduct['category'] ?? '');

            // Transfer rule aligned with POS workflow:
            // Moving a filled refill item between branches only moves the selected filled stock.
            // Empty cylinder quantities are not auto-adjusted during branch transfer.
            // Cylinder products are transferred only when the admin explicitly transfers the cylinder product itself.

            $deductStmt = $conn->prepare("UPDATE inventory_items SET quantity = quantity - ? WHERE product_id = ? AND branch_id = ?");
            $deductStmt->bind_param('iii', $quantity, $productId, $sourceBranchId);
            if (!$deductStmt->execute()) {
                throw new RuntimeException('Unable to deduct source stock.');
            }
            $deductStmt->close();

            $addStmt = $conn->prepare("INSERT INTO inventory_items (product_id, branch_id, quantity) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE quantity = quantity + VALUES(quantity)");
            $addStmt->bind_param('iii', $productId, $destinationBranchId, $quantity);
            if (!$addStmt->execute()) {
                throw new RuntimeException('Unable to add destination stock.');
            }
            $addStmt->close();

            $syncSourceStmt = $conn->prepare("UPDATE products SET stock_quantity = (SELECT quantity FROM inventory_items WHERE product_id = ? AND branch_id = ?) WHERE id = ?");
            $syncSourceStmt->bind_param('iii', $productId, $sourceBranchId, $productId);
            $syncSourceStmt->execute();
            $syncSourceStmt->close();

            $syncDestStmt = $conn->prepare("UPDATE products SET stock_quantity = (SELECT quantity FROM inventory_items WHERE product_id = ? AND branch_id = ?) WHERE id = ?");
            $syncDestStmt->bind_param('iii', $productId, $destinationBranchId, $productId);
            $syncDestStmt->execute();
            $syncDestStmt->close();

            $movementType = 'Transfer';
            $userId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
            $userName = trim((string) ($_SESSION['user_name'] ?? ''));
            $workflowNote = $categoryKey === 'lpg_refill_only'
                ? 'Workflow: filled refill transfer only; empty cylinder stock unchanged'
                : ($categoryKey === 'cylinder_tanks'
                    ? 'Workflow: cylinder transfer'
                    : 'Workflow: standard transfer');
            $movementRemarks = trim($remarks) !== '' ? $remarks . ' | ' . $workflowNote : $workflowNote;

            $movementStmt = $conn->prepare("INSERT INTO stock_movements (action_type, product_id, source_branch_id, destination_branch_id, quantity, remarks, user_id, user_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $movementStmt->bind_param('siiiisis', $movementType, $productId, $sourceBranchId, $destinationBranchId, $quantity, $movementRemarks, $userId, $userName);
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
        p.variant_type,
        p.price,
        COALESCE(ii.quantity, 0) AS stockQuantity,
        /* p.min_stock removed: no longer stored in products */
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
$products = [];
if ($productsStmt) {
    $productsStmt->bind_param('iii', $loggedInBranchId, $itemsPerPage, $offset);
    $productsStmt->execute();
    $productsResult = $productsStmt->get_result();
    if ($productsResult) {
        $products = $productsResult->fetch_all(MYSQLI_ASSOC);
    } else {
        $errors[] = "Products query failed: " . $conn->error;
    }
    $productsStmt->close();
} else {
    $errors[] = "Products statement preparation failed: " . $conn->error;
}
if (!empty($products)) {
    $products = annotateProductPairStatus($products);
}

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
$transferProducts = [];
if ($transferProductsStmt) {
    $transferProductsStmt->bind_param('i', $loggedInBranchId);
    $transferProductsStmt->execute();
    $transferProductsResult = $transferProductsStmt->get_result();
    if ($transferProductsResult) {
        while ($row = $transferProductsResult->fetch_assoc()) {
            $transferProducts[] = [
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'stock_quantity' => (int) ($row['stock_quantity'] ?? 0),
            ];
        }
    }
    $transferProductsStmt->close();
} else {
    $errors[] = "Transfer products statement preparation failed: " . $conn->error;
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
$recentMovements = [];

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

    $recentMovementsResult = $conn->query("
        SELECT
            sm.id,
            sm.action_type,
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
        ORDER BY sm.created_at DESC
        LIMIT 12
    ");

    if ($recentMovementsResult) {
        $recentMovements = $recentMovementsResult->fetch_all(MYSQLI_ASSOC);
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

// Total Value based on branch stock and product price
$valueStmt = $conn->prepare("\n    SELECT SUM(p.price * COALESCE(ii.quantity, 0)) as total_value\n    FROM products p\n    LEFT JOIN inventory_items ii ON ii.product_id = p.id AND ii.branch_id = ?\n");
if ($valueStmt) {
    $valueStmt->bind_param('i', $loggedInBranchId);
    $valueStmt->execute();
    $valueResult = $valueStmt->get_result();
    if ($valueResult) {
        $stats['total_value'] = $valueResult->fetch_assoc()['total_value'] ?? 0;
    }
    $valueStmt->close();
} else {
    $stats['total_value'] = 0;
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
                    <h1 class="text-xl font-bold text-gray-800">Inventory</h1>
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
                $lowStockCount = 0;
                $lowStockQuery = "
                    SELECT COUNT(*) as count 
                    FROM products p
                    INNER JOIN inventory_items ii ON ii.product_id = p.id AND ii.branch_id = ?
                    WHERE ii.quantity > 0 AND ii.quantity < 5
                ";
                $lowStockStmt = $conn->prepare($lowStockQuery);
                if ($lowStockStmt) {
                    $lowStockStmt->bind_param('i', $loggedInBranchId);
                    $lowStockStmt->execute();
                    $lowStockResult = $lowStockStmt->get_result();
                    $lowStockCount = $lowStockResult ? $lowStockResult->fetch_assoc()['count'] : 0;
                    $lowStockStmt->close();
                }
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
                                    $outOfStockCount = 0;
                                    $outOfStockQuery = "
                                        SELECT COUNT(*) as count
                                        FROM products p
                                        LEFT JOIN inventory_items ii ON ii.product_id = p.id AND ii.branch_id = ?
                                        WHERE COALESCE(ii.quantity, 0) = 0
                                    ";
                                    $outOfStockStmt = $conn->prepare($outOfStockQuery);
                                    if ($outOfStockStmt) {
                                        $outOfStockStmt->bind_param('i', $loggedInBranchId);
                                        $outOfStockStmt->execute();
                                        $outOfStockResult = $outOfStockStmt->get_result();
                                        $outOfStockCount = $outOfStockResult ? $outOfStockResult->fetch_assoc()['count'] : 0;
                                        $outOfStockStmt->close();
                                    }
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
                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Search Products</label>
                            <div class="relative">
                                <input type="text" id="searchInput" placeholder="Search products..." class="w-full pl-10 pr-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                <svg class="absolute left-3 top-3 w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                                </svg>
                            </div>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Category</label>
                            <select id="categoryFilter" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                <option value="">All Categories</option>
                                <option value="cylinder tanks">Cylinder Tanks</option>
                                <option value="accessories">LPG Accessories</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Brand</label>
                            <select id="brandFilter" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                <option value="">All Brands</option>
                                <option value="tin&mig gas">Tin&Mig Gas</option>
                                <option value="petron gasul">Petron Gasul</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Size</label>
                            <select id="sizeFilter" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                <option value="">All Sizes</option>
                                <option value="2.7kg">2.7kg</option>
                                <option value="5kg">5kg</option>
                                <option value="7kg">7kg</option>
                                <option value="11kg">11kg</option>
                                <option value="22kg">22kg</option>
                                <option value="50kg">50kg</option>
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
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Product</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Category</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Brand</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Price (₱)</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php foreach ($products as $product): ?>
                                <tr class="hover:bg-gray-50 transition-colors">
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
                                            <div>
                                                <span class="text-sm font-medium text-gray-800"><?php echo htmlspecialchars($product['name']); ?></span>
                                                <?php if (!($product['pair_ok'] ?? true)): ?>
                                                    <div class="mt-1">
                                                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-amber-100 text-amber-800">Pair Missing</span>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600">
                                        <div>
                                            <div><?php echo htmlspecialchars($product['category']); ?></div>
                                            <?php if (!($product['pair_ok'] ?? true)): ?>
                                                <div class="mt-1 text-xs text-amber-700 max-w-xs"><?php echo htmlspecialchars($product['pair_warning'] ?? ''); ?></div>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-600"><?php echo htmlspecialchars($product['brand'] ?? 'N/A'); ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-800">₱<?php echo number_format($product['price'], 2); ?></td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm">
                                        <div class="flex items-center space-x-1">
                                            <button onclick="editProduct('<?php echo $product['id']; ?>', this)" data-description="<?php echo htmlspecialchars($product['description'] ?? '', ENT_QUOTES); ?>" data-image="<?php echo htmlspecialchars($product['image'] ?? '', ENT_QUOTES); ?>" data-name="<?php echo htmlspecialchars($product['name'] ?? '', ENT_QUOTES); ?>" data-category="<?php echo htmlspecialchars($product['category'] ?? '', ENT_QUOTES); ?>" data-brand="<?php echo htmlspecialchars($product['brand'] ?? '', ENT_QUOTES); ?>" data-size="<?php echo htmlspecialchars($product['size'] ?? '', ENT_QUOTES); ?>" data-variant-type="<?php echo htmlspecialchars($product['variant_type'] ?? '', ENT_QUOTES); ?>" data-price="<?php echo htmlspecialchars((string) $product['price'], ENT_QUOTES); ?>" data-stock-quantity="<?php echo (int) ($product['stockQuantity'] ?? 0); ?>" data-pair-warning="<?php echo htmlspecialchars((string) ($product['pair_warning'] ?? ''), ENT_QUOTES); ?>" class="p-2 text-blue-600 hover:bg-blue-50 rounded-lg transition-colors" title="Edit Product">
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path>
                                                </svg>
                                            </button>
                                            <button onclick="deleteProduct('<?php echo $product['id']; ?>', this)" data-name="<?php echo htmlspecialchars($product['name'] ?? '', ENT_QUOTES); ?>" class="p-2 text-red-600 hover:bg-red-50 rounded-lg transition-colors" title="Delete Product">
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path>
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
                            <h3 class="text-lg font-semibold text-gray-800">Recent Inventory Movements</h3>
                            <p class="text-sm text-gray-500 mt-1">Latest stock in, stock out, repair, adjustment, and transfer activity</p>
                        </div>
                        <button onclick="viewRealStockMovements()" class="px-4 py-2 text-sm font-medium text-blue-600 bg-blue-50 hover:bg-blue-100 rounded-xl transition-colors">
                            View All
                        </button>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Type</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Product</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Route</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Quantity</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Remarks</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">By</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Date</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php if (empty($recentMovements)): ?>
                                    <tr>
                                        <td colspan="7" class="px-6 py-10 text-center text-sm text-gray-500">
                                            No inventory movements yet. Stock changes will appear here once they are saved to `stock_movements`.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($recentMovements as $movement): ?>
                                        <tr class="hover:bg-gray-50 transition-colors">
                                            <td class="px-6 py-4 text-sm">
                                                <?php
                                                    $movementType = (string) ($movement['action_type'] ?? '');
                                                    $movementBadgeClass = 'bg-gray-100 text-gray-700';

                                                    if ($movementType === 'Stock In') {
                                                        $movementBadgeClass = 'bg-green-100 text-green-700';
                                                    } elseif ($movementType === 'Stock Out') {
                                                        $movementBadgeClass = 'bg-red-100 text-red-700';
                                                    } elseif ($movementType === 'Transfer') {
                                                        $movementBadgeClass = 'bg-blue-100 text-blue-700';
                                                    } elseif ($movementType === 'Adjustment') {
                                                        $movementBadgeClass = 'bg-amber-100 text-amber-700';
                                                    } elseif ($movementType === 'Repair') {
                                                        $movementBadgeClass = 'bg-purple-100 text-purple-700';
                                                    }
                                                ?>
                                                <span class="inline-flex px-2.5 py-1 rounded-full text-xs font-semibold <?php echo $movementBadgeClass; ?>">
                                                    <?php echo htmlspecialchars($movementType); ?>
                                                </span>
                                            </td>
                                            <td class="px-6 py-4 text-sm font-medium text-gray-800"><?php echo htmlspecialchars($movement['product_name']); ?></td>
                                            <td class="px-6 py-4 text-sm text-gray-600">
                                                <?php
                                                    $sourceBranchName = trim((string) ($movement['source_branch_name'] ?? ''));
                                                    $destinationBranchName = trim((string) ($movement['destination_branch_name'] ?? ''));
                                                    if ($movementType === 'Transfer') {
                                                        echo htmlspecialchars($sourceBranchName . ' to ' . $destinationBranchName);
                                                    } elseif ($movementType === 'Stock Out') {
                                                        echo htmlspecialchars($sourceBranchName !== '' ? $sourceBranchName : 'Source branch');
                                                    } elseif ($movementType === 'Stock In') {
                                                        echo htmlspecialchars($destinationBranchName !== '' ? $destinationBranchName : 'Destination branch');
                                                    } else {
                                                        echo htmlspecialchars(trim($sourceBranchName . ($sourceBranchName !== '' && $destinationBranchName !== '' ? ' / ' : '') . $destinationBranchName) ?: '-');
                                                    }
                                                ?>
                                            </td>
                                            <td class="px-6 py-4 text-sm text-gray-600"><?php echo (int) $movement['quantity']; ?></td>
                                            <td class="px-6 py-4 text-sm text-gray-600"><?php echo htmlspecialchars($movement['remarks'] ?: '-'); ?></td>
                                            <td class="px-6 py-4 text-sm text-gray-600"><?php echo htmlspecialchars($movement['user_name']); ?></td>
                                            <td class="px-6 py-4 text-sm text-gray-600"><?php echo date('M d, Y h:i A', strtotime($movement['created_at'])); ?></td>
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
        const recentStockMovements = <?php echo json_encode($recentMovements); ?>;

        function escapeHtml(value) {
            return String(value ?? '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        function formatMovementRoute(movement) {
            const type = movement.action_type || '';
            const source = movement.source_branch_name || '';
            const destination = movement.destination_branch_name || '';

            if (type === 'Transfer') {
                return `${source || 'Unknown'} to ${destination || 'Unknown'}`;
            }
            if (type === 'Stock Out') {
                return source || 'Unknown';
            }
            if (type === 'Stock In') {
                return destination || 'Unknown';
            }

            return [source, destination].filter(Boolean).join(' / ') || '-';
        }

        function getMovementBadgeClass(type) {
            if (type === 'Stock In') return 'bg-green-100 text-green-700';
            if (type === 'Stock Out') return 'bg-red-100 text-red-700';
            if (type === 'Transfer') return 'bg-blue-100 text-blue-700';
            if (type === 'Adjustment') return 'bg-amber-100 text-amber-700';
            if (type === 'Repair') return 'bg-purple-100 text-purple-700';
            return 'bg-gray-100 text-gray-700';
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
                    <div class="text-left max-h-[60vh] overflow-y-auto pr-2">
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
                    <div class="text-left max-h-[60vh] overflow-y-auto pr-2">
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
                    <div class="text-left max-h-[60vh] overflow-y-auto pr-2">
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
                    <div class="text-left max-h-[60vh] overflow-y-auto pr-2">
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
                    <div class="text-left max-h-[60vh] overflow-y-auto pr-2">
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

        function viewRealStockMovements() {
            const movementRows = recentStockMovements.length
                ? recentStockMovements.map((movement) => `
                    <tr class="border-b border-gray-100">
                        <td class="p-3">
                            <span class="inline-flex px-2.5 py-1 rounded-full text-xs font-semibold ${getMovementBadgeClass(movement.action_type)}">
                                ${escapeHtml(movement.action_type || 'Unknown')}
                            </span>
                        </td>
                        <td class="p-3 text-sm text-gray-700">${escapeHtml(movement.product_name || 'N/A')}</td>
                        <td class="p-3 text-sm text-gray-600">${escapeHtml(formatMovementRoute(movement))}</td>
                        <td class="p-3 text-sm text-gray-600">${escapeHtml(movement.quantity ?? 0)}</td>
                        <td class="p-3 text-sm text-gray-600">${escapeHtml(movement.user_name || 'System')}</td>
                        <td class="p-3 text-sm text-gray-600">${escapeHtml(movement.created_at || '')}</td>
                    </tr>
                `).join('')
                : `
                    <tr>
                        <td colspan="6" class="p-6 text-center text-sm text-gray-500">No stock movement records found.</td>
                    </tr>
                `;

            Swal.fire({
                title: 'Stock Movement Logs',
                html: `
                    <div class="text-left">
                        <p class="text-sm text-gray-600 mb-4">Recent inventory movements saved in the system.</p>
                        <div class="max-h-[420px] overflow-auto border border-gray-100 rounded-xl">
                            <table class="w-full text-left">
                                <thead class="bg-gray-50 sticky top-0">
                                    <tr>
                                        <th class="p-3 text-xs font-semibold text-gray-500 uppercase">Type</th>
                                        <th class="p-3 text-xs font-semibold text-gray-500 uppercase">Product</th>
                                        <th class="p-3 text-xs font-semibold text-gray-500 uppercase">Route</th>
                                        <th class="p-3 text-xs font-semibold text-gray-500 uppercase">Qty</th>
                                        <th class="p-3 text-xs font-semibold text-gray-500 uppercase">By</th>
                                        <th class="p-3 text-xs font-semibold text-gray-500 uppercase">Created</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    ${movementRows}
                                </tbody>
                            </table>
                        </div>
                        <div class="mt-3 text-xs text-gray-500">
                            If this stays empty, check whether the stock change flow is writing rows into the <code>stock_movements</code> table.
                        </div>
                    </div>
                `,
                width: '980px',
                confirmButtonText: 'Close',
                confirmButtonColor: '#2563eb',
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
                    <div class="text-left max-h-[60vh] overflow-y-auto pr-2">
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
                headers: {
                    'Accept': 'application/json'
                },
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

        // Function to update variant and size options based on brand
        function updateVariantAndSizeOptions() {
            const brand = document.getElementById('productBrand').value;
            const variantSelect = document.getElementById('productVariantType');
            const sizeSelect = document.getElementById('productSize');

            // Clear existing options
            variantSelect.innerHTML = '<option value="">Select Variant</option>';
            sizeSelect.innerHTML = '<option value="">Select Size</option>';

            if (brand === 'Tin&Mig Gas') {
                // Tin&Mig Gas: Pull-Valve only, sizes: 50kg, 22kg, 11kg, 5kg, 2.7kg
                variantSelect.innerHTML += '<option value="Pull-Valve">Pull-Valve</option>';
                sizeSelect.innerHTML += '<option value="50kg">50kg</option>';
                sizeSelect.innerHTML += '<option value="22kg">22kg</option>';
                sizeSelect.innerHTML += '<option value="11kg">11kg</option>';
                sizeSelect.innerHTML += '<option value="5kg">5kg</option>';
                sizeSelect.innerHTML += '<option value="2.7kg">2.7kg</option>';
            } else if (brand === 'Petron Gasul') {
                // Petron Gasul: Pull-Valve and Snap-on, sizes: 11kg, 7kg, 2.7kg
                variantSelect.innerHTML += '<option value="Pull-Valve">Pull-Valve</option>';
                variantSelect.innerHTML += '<option value="Snap-on">Snap-on</option>';
                sizeSelect.innerHTML += '<option value="11kg">11kg</option>';
                sizeSelect.innerHTML += '<option value="7kg">7kg</option>';
                sizeSelect.innerHTML += '<option value="2.7kg">2.7kg</option>';
            } else {
                // Default options for accessories or other
                variantSelect.innerHTML += '<option value="Pull-Valve">Pull-Valve</option>';
                variantSelect.innerHTML += '<option value="Snap-on">Snap-on</option>';
                sizeSelect.innerHTML += '<option value="2.7kg">2.7kg</option>';
                sizeSelect.innerHTML += '<option value="5kg">5kg</option>';
                sizeSelect.innerHTML += '<option value="7kg">7kg</option>';
                sizeSelect.innerHTML += '<option value="11kg">11kg</option>';
                sizeSelect.innerHTML += '<option value="22kg">22kg</option>';
                sizeSelect.innerHTML += '<option value="50kg">50kg</option>';
            }
        }

        // Function to update variant and size options for edit modal
        function updateEditVariantAndSizeOptions() {
            const brand = document.getElementById('editProductBrand').value;
            const variantSelect = document.getElementById('editProductVariantType');
            const sizeSelect = document.getElementById('editProductSize');

            // Clear existing options
            variantSelect.innerHTML = '<option value="">Select Variant</option>';
            sizeSelect.innerHTML = '<option value="">Select Size</option>';

            if (brand === 'Tin&Mig Gas') {
                // Tin&Mig Gas: Pull-Valve only, sizes: 50kg, 22kg, 11kg, 5kg, 2.7kg
                variantSelect.innerHTML += '<option value="Pull-Valve">Pull-Valve</option>';
                sizeSelect.innerHTML += '<option value="50kg">50kg</option>';
                sizeSelect.innerHTML += '<option value="22kg">22kg</option>';
                sizeSelect.innerHTML += '<option value="11kg">11kg</option>';
                sizeSelect.innerHTML += '<option value="5kg">5kg</option>';
                sizeSelect.innerHTML += '<option value="2.7kg">2.7kg</option>';
            } else if (brand === 'Petron Gasul') {
                // Petron Gasul: Pull-Valve and Snap-on, sizes: 11kg, 7kg, 2.7kg
                variantSelect.innerHTML += '<option value="Pull-Valve">Pull-Valve</option>';
                variantSelect.innerHTML += '<option value="Snap-on">Snap-on</option>';
                sizeSelect.innerHTML += '<option value="11kg">11kg</option>';
                sizeSelect.innerHTML += '<option value="7kg">7kg</option>';
                sizeSelect.innerHTML += '<option value="2.7kg">2.7kg</option>';
            } else {
                // Default options for accessories or other
                variantSelect.innerHTML += '<option value="Pull-Valve">Pull-Valve</option>';
                variantSelect.innerHTML += '<option value="Snap-on">Snap-on</option>';
                sizeSelect.innerHTML += '<option value="2.7kg">2.7kg</option>';
                sizeSelect.innerHTML += '<option value="5kg">5kg</option>';
                sizeSelect.innerHTML += '<option value="7kg">7kg</option>';
                sizeSelect.innerHTML += '<option value="11kg">11kg</option>';
                sizeSelect.innerHTML += '<option value="22kg">22kg</option>';
                sizeSelect.innerHTML += '<option value="50kg">50kg</option>';
            }
        }

        // Function to handle category change
        function handleCategoryChange() {
            const category = document.getElementById('productCategory')?.value;
            const accessoryDropdown = document.getElementById('accessoryDropdown');
            const brandSelect = document.getElementById('productBrand');
            const sizeSelect = document.getElementById('productSize');
            const variantSelect = document.getElementById('productVariantType');
            const cylinderPriceFields = document.getElementById('cylinderPriceFields');

            // Handle Accessories dropdown
            if (category === 'Accessories') {
                accessoryDropdown.style.display = 'block';
                brandSelect.value = 'Tin&Mig Gas';
                if (!Array.from(sizeSelect.options).some(option => option.value === 'N/A')) {
                    sizeSelect.add(new Option('N/A', 'N/A'));
                }
                if (!Array.from(variantSelect.options).some(option => option.value === 'N/A')) {
                    variantSelect.add(new Option('N/A', 'N/A'));
                }
                sizeSelect.value = 'N/A';
                variantSelect.value = 'N/A';
                // Hide cylinder price fields for accessories
                if (cylinderPriceFields) cylinderPriceFields.classList.add('hidden');
            } else if (category === 'Cylinder Tanks') {
                accessoryDropdown.style.display = 'none';
                document.getElementById('accessorySelect').value = '';
                if (sizeSelect.value === 'N/A') {
                    sizeSelect.value = '';
                }
                if (variantSelect.value === 'N/A') {
                    variantSelect.value = '';
                }
                // Show cylinder price fields for cylinder tanks
                if (cylinderPriceFields) cylinderPriceFields.classList.remove('hidden');
            } else {
                accessoryDropdown.style.display = 'none';
                document.getElementById('accessorySelect').value = '';
                if (sizeSelect.value === 'N/A') {
                    sizeSelect.value = '';
                }
                if (variantSelect.value === 'N/A') {
                    variantSelect.value = '';
                }
                // Hide cylinder price fields for other categories
                if (cylinderPriceFields) cylinderPriceFields.classList.add('hidden');
            }

            // No stock quantity fields are shown in the product modal.
        }

        // Function to fill accessory data
        function fillAccessoryData() {
            const accessorySelect = document.getElementById('accessorySelect');
            const selectedValue = accessorySelect?.value;
            
            if (selectedValue && selectedValue !== '') {
                const [name, price] = selectedValue.split('|');

                // Fill price
                document.getElementById('productPrice').value = price;
                
                // Set category to Accessories (should already be set)
                document.getElementById('productCategory').value = 'Accessories';
                
                // Set brand to default
                document.getElementById('productBrand').value = 'Tin&Mig Gas';
                
                // Set size and variant to N/A for accessories
                const sizeSelect = document.getElementById('productSize');
                const variantSelect = document.getElementById('productVariantType');
                
                // Add N/A option if not present
                if (!Array.from(sizeSelect.options).some(option => option.value === 'N/A')) {
                    const naOption = new Option('N/A', 'N/A');
                    sizeSelect.add(naOption);
                }
                if (!Array.from(variantSelect.options).some(option => option.value === 'N/A')) {
                    const naOption = new Option('N/A', 'N/A');
                    variantSelect.add(naOption);
                }
                
                sizeSelect.value = 'N/A';
                variantSelect.value = 'N/A';
            }
        }

        // Add New Product Modal
        function openAddProductModal() {
            Swal.fire({
                title: 'Add New Product',
                html: `
                    <div class="text-left max-h-[60vh] overflow-y-auto pr-2">
                        <div class="mb-4 rounded-2xl border border-blue-200 bg-gradient-to-r from-blue-50 to-sky-50 p-4">
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs text-gray-700">
                                <div>
                                    <p class="font-bold uppercase tracking-wide text-blue-800 mb-2">Product Categories</p>
                                    <ul class="space-y-1">
                                        <li>1. Cylinder Tanks (includes filled or empty)</li>
                                        <li>2. LPG Accessories (regulators, hoses, etc.)</li>
                                    </ul>
                                </div>
                                <div>
                                    <p class="font-bold uppercase tracking-wide text-blue-800 mb-2">Brand Rules</p>
                                    <ul class="space-y-1">
                                        <li>Tin&amp;Mig Gas: Pull-Valve only, sizes 50kg, 22kg, 11kg, 5kg, 2.7kg</li>
                                        <li>Petron Gasul: Pull-Valve or Snap-on, sizes 11kg, 7kg, 2.7kg</li>
                                    </ul>
                                </div>
                            </div>
                        </div>
                        <div class="grid grid-cols-2 gap-4 mb-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Category *</label>
                                <select id="productCategory" onchange="handleCategoryChange()" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500/30">
                                    <option value="">Select Category</option>
                                    <option value="Cylinder Tanks">Cylinder Tanks</option>
                                    <option value="Accessories">LPG Accessories</option>
                                </select>
                            </div>
                            <div id="accessoryDropdown" style="display: none;">
                                <label class="block text-sm font-medium text-gray-700 mb-2">Select Accessory *</label>
                                <select id="accessorySelect" onchange="fillAccessoryData()" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500/30">
                                    <option value="">Select an accessory...</option>
                                    <option value="Regulator|450.00">Regulator - ₱450.00</option>
                                    <option value="Burner|280.00">Burner - ₱280.00</option>
                                    <option value="Hose 1.5m|150.00">Hose 1.5m - ₱150.00</option>
                                    <option value="Clamp|45.00">Clamp - ₱45.00</option>
                                    <option value="Mgas Gasket|25.00">Mgas Gasket - ₱25.00</option>
                                    <option value="SK Gasket|30.00">SK Gasket - ₱30.00</option>
                                    <option value="Cup Burner|320.00">Cup Burner - ₱320.00</option>
                                    <option value="Controller|180.00">Controller - ₱180.00</option>
                                </select>
                            </div>
                        </div>
                        <div class="grid grid-cols-3 gap-4 mb-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Brand *</label>
                                <select id="productBrand" onchange="updateVariantAndSizeOptions()" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500/30">
                                    <option value="">Select Brand</option>
                                    <option value="Tin&Mig Gas">Tin&Mig Gas</option>
                                    <option value="Petron Gasul">Petron Gasul</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Size *</label>
                                <select id="productSize" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500/30">
                                    <option value="">Select Size</option>
                                    <option value="2.7kg">2.7kg</option>
                                    <option value="5kg">5kg</option>
                                    <option value="7kg">7kg</option>
                                    <option value="11kg">11kg</option>
                                    <option value="22kg">22kg</option>
                                    <option value="50kg">50kg</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Variant Type *</label>
                                <select id="productVariantType" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500/30">
                                    <option value="">Select Variant</option>
                                    <option value="Pull-Valve">Pull-Valve</option>
                                    <option value="Snap-on">Snap-on</option>
                                </select>
                            </div>
                        </div>
                        <div class="grid grid-cols-1 gap-4 mb-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Unit Price (₱) *</label>
                                <input type="number" id="productPrice" placeholder="0.00" step="0.01" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500/30">
                            </div>
                        </div>
                        <div id="cylinderPriceFields" class="hidden grid grid-cols-2 gap-4 mb-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Refill Price (₱)</label>
                                <input type="number" id="productRefillPrice" placeholder="0.00" step="0.01" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-green-500/30">
                                <p class="text-xs text-gray-500 mt-1">Price for refill only transactions</p>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Tank + Refill Price (₱)</label>
                                <input type="number" id="productTankRefillPrice" placeholder="0.00" step="0.01" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                <p class="text-xs text-gray-500 mt-1">Price for buy tank + refill transactions</p>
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
                width: '900px',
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
                didOpen: () => {
                    // Initialize accessory dropdown state
                    handleCategoryChange();
                    
                    // Add N/A options to size and variant selects for accessories
                    const sizeSelect = document.getElementById('productSize');
                    const variantSelect = document.getElementById('productVariantType');
                    
                    if (!Array.from(sizeSelect.options).some(option => option.value === 'N/A')) {
                        const naOption = new Option('N/A', 'N/A');
                        sizeSelect.add(naOption);
                    }
                    if (!Array.from(variantSelect.options).some(option => option.value === 'N/A')) {
                        const naOption = new Option('N/A', 'N/A');
                        variantSelect.add(naOption);
                    }
                },
                preConfirm: async () => {
                    const category = document.getElementById('productCategory').value;
                    const brand = document.getElementById('productBrand').value;
                    const size = document.getElementById('productSize').value;
                    const variantType = document.getElementById('productVariantType').value;
                    const price = document.getElementById('productPrice').value;
                    const refillPrice = document.getElementById('productRefillPrice')?.value || '0';
                    const tankRefillPrice = document.getElementById('productTankRefillPrice')?.value || '0';
                    const description = document.getElementById('productDescription').value;
                    const imageInput = document.getElementById('productImage');
                    const imageFile = imageInput.files[0];

                    // Stock values are now defaulted to zero for product creation.
                    const stockQuantity = 0;

                    // Auto-generate product name based on category and size
                    let name = '';
                    if (category === 'Cylinder Tanks') {
                        name = `${size} LPG Cylinder`;
                    } else if (category === 'Accessories') {
                        const accessoryValue = document.getElementById('accessorySelect').value || '';
                        name = accessoryValue ? accessoryValue.split('|')[0] : '';
                    }

                    // Required fields: category and price always; brand, size, variant only for non-accessories
                    const isAccessory = category === 'Accessories';
                    if (!category || !price || (!isAccessory && (!brand || !size || !variantType))) {
                        Swal.showValidationMessage('Please fill in all required fields');
                        return false;
                    }

                    if (parseFloat(price) <= 0) {
                        Swal.showValidationMessage('Price must be greater than 0');
                        return false;
                    }

                    if (category === 'Accessories' && !name) {
                        Swal.showValidationMessage('Please select an accessory');
                        return false;
                    }

                    const formData = new FormData();
                    formData.append('action', 'add_product');
                    formData.append('name', name);
                    formData.append('category', category);
                    formData.append('brand', brand);
                    formData.append('size', size);
                    formData.append('variant_type', variantType);
                    formData.append('price', price);
                    formData.append('refill_price', refillPrice);
                    formData.append('tank_refill_price', tankRefillPrice);
                    formData.append('stock_quantity', stockQuantity);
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

        // Function to handle edit category change
        function handleEditCategoryChange() {
            const category = document.getElementById('editProductCategory')?.value;
            const accessoryDropdown = document.getElementById('editAccessoryDropdown');
            const cylinderPriceFields = document.getElementById('editCylinderPriceFields');
            
            if (category === 'Accessories') {
                accessoryDropdown.style.display = 'block';
                if (cylinderPriceFields) cylinderPriceFields.classList.add('hidden');
            } else if (category === 'Cylinder Tanks') {
                accessoryDropdown.style.display = 'none';
                document.getElementById('editAccessorySelect').value = '';
                if (cylinderPriceFields) cylinderPriceFields.classList.remove('hidden');
            } else {
                accessoryDropdown.style.display = 'none';
                document.getElementById('editAccessorySelect').value = '';
                if (cylinderPriceFields) cylinderPriceFields.classList.add('hidden');
            }
        }

        // Function to fill edit accessory data
        function fillEditAccessoryData() {
            const accessorySelect = document.getElementById('editAccessorySelect');
            const selectedValue = accessorySelect?.value;
            
            if (selectedValue && selectedValue !== '') {
                const [name, price] = selectedValue.split('|');
                
                // Fill product name
                document.getElementById('editProductName').value = name;
                
                // Fill price
                document.getElementById('editProductPrice').value = price;
                
                // Set category to Accessories (should already be set)
                document.getElementById('editProductCategory').value = 'Accessories';
                
                // Set brand to default
                document.getElementById('editProductBrand').value = 'Tin&Mig Gas';
                
                // Set size and variant to N/A for accessories
                const sizeSelect = document.getElementById('editProductSize');
                const variantSelect = document.getElementById('editProductVariantType');
                
                // Add N/A option if not present
                if (!Array.from(sizeSelect.options).some(option => option.value === 'N/A')) {
                    const naOption = new Option('N/A', 'N/A');
                    sizeSelect.add(naOption);
                }
                if (!Array.from(variantSelect.options).some(option => option.value === 'N/A')) {
                    const naOption = new Option('N/A', 'N/A');
                    variantSelect.add(naOption);
                }
                
                sizeSelect.value = 'N/A';
                variantSelect.value = 'N/A';
            }
        }

        function editProduct(id, buttonElement = null) {
            const editButton = buttonElement;
            const productName = editButton?.dataset.name || '';
            const category = editButton?.dataset.category || '';
            const brand = editButton?.dataset.brand || '';
            const size = editButton?.dataset.size || '';
            const variantType = editButton?.dataset.variantType || '';
            const price = editButton?.dataset.price || '';
            const stockQuantity = editButton?.dataset.stockQuantity || '0';
            const description = editButton?.dataset.description || '';
            const image = editButton?.dataset.image || '';
            const pairWarning = editButton?.dataset.pairWarning || '';

            Swal.fire({
                title: `Edit Product - ${productName}`,
                html: `
                    <div class="text-left max-h-[60vh] overflow-y-auto pr-2">
                        <div class="space-y-4">
                            ${pairWarning ? `
                                <div class="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                                    ${pairWarning}
                                </div>
                            ` : ''}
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
                                    <select id="editProductCategory" disabled class="w-full px-4 py-2.5 bg-gray-100 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30 cursor-not-allowed opacity-60">
                                        <option value="Cylinder Tanks" ${(category === 'Cylinder Tanks' || category === 'Cylinder tanks') ? 'selected' : ''}>Cylinder Tanks</option>
                                        <option value="Accessories" ${category === 'Accessories' ? 'selected' : ''}>Accessories</option>
                                    </select>
                                </div>
                                <div id="editAccessoryDropdown" style="display: ${category === 'Accessories' ? 'block' : 'none'};">
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Select Accessory *</label>
                                    <select id="editAccessorySelect" onchange="fillEditAccessoryData()" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                        <option value="">Select an accessory...</option>
                                        <option value="Regulator|450.00" ${productName === 'Regulator' ? 'selected' : ''}>Regulator - ₱450.00</option>
                                        <option value="Burner|280.00" ${productName === 'Burner' ? 'selected' : ''}>Burner - ₱280.00</option>
                                        <option value="Hose 1.5m|150.00" ${productName === 'Hose 1.5m' ? 'selected' : ''}>Hose 1.5m - ₱150.00</option>
                                        <option value="Clamp|45.00" ${productName === 'Clamp' ? 'selected' : ''}>Clamp - ₱45.00</option>
                                        <option value="Mgas Gasket|25.00" ${productName === 'Mgas Gasket' ? 'selected' : ''}>Mgas Gasket - ₱25.00</option>
                                        <option value="SK Gasket|30.00" ${productName === 'SK Gasket' ? 'selected' : ''}>SK Gasket - ₱30.00</option>
                                        <option value="Cup Burner|320.00" ${productName === 'Cup Burner' ? 'selected' : ''}>Cup Burner - ₱320.00</option>
                                        <option value="Controller|180.00" ${productName === 'Controller' ? 'selected' : ''}>Controller - ₱180.00</option>
                                    </select>
                                </div>
                            </div>
                            <div class="grid grid-cols-3 gap-4">
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Brand *</label>
                                    <select id="editProductBrand" onchange="updateEditVariantAndSizeOptions()" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                        <option value="Tin&Mig Gas" ${brand === 'Tin&Mig Gas' ? 'selected' : ''}>Tin&Mig Gas</option>
                                        <option value="Petron Gasul" ${brand === 'Petron Gasul' ? 'selected' : ''}>Petron Gasul</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Size *</label>
                                    <select id="editProductSize" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                        <option value="2.7kg" ${size === '2.7kg' ? 'selected' : ''}>2.7kg</option>
                                        <option value="5kg" ${size === '5kg' ? 'selected' : ''}>5kg</option>
                                        <option value="7kg" ${size === '7kg' ? 'selected' : ''}>7kg</option>
                                        <option value="11kg" ${size === '11kg' ? 'selected' : ''}>11kg</option>
                                        <option value="22kg" ${size === '22kg' ? 'selected' : ''}>22kg</option>
                                        <option value="50kg" ${size === '50kg' ? 'selected' : ''}>50kg</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Variant Type *</label>
                                    <select id="editProductVariantType" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                        <option value="Pull-Valve" ${variantType === 'Pull-Valve' ? 'selected' : ''}>Pull-Valve</option>
                                        <option value="Snap-on" ${variantType === 'Snap-on' ? 'selected' : ''}>Snap-on</option>
                                    </select>
                                </div>
                            </div>
                            <div class="grid grid-cols-1 gap-4 mb-4">
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Unit Price (PHP) *</label>
                                    <input type="number" id="editProductPrice" value="${price}" step="0.01" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                </div>
                            </div>
                            <div id="editCylinderPriceFields" class="${category === 'Cylinder Tanks' ? '' : 'hidden'} grid grid-cols-2 gap-4 mb-4">
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Refill Price (₱)</label>
                                    <input type="number" id="editProductRefillPrice" value="${editButton?.dataset?.refillPrice || '0'}" step="0.01" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-green-500/30">
                                    <p class="text-xs text-gray-500 mt-1">Price for refill only transactions</p>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-2">Tank + Refill Price (₱)</label>
                                    <input type="number" id="editProductTankRefillPrice" value="${editButton?.dataset?.tankRefillPrice || '0'}" step="0.01" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30">
                                    <p class="text-xs text-gray-500 mt-1">Price for buy tank + refill transactions</p>
                                </div>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Description</label>
                                <textarea id="editProductDescription" rows="3" class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/30 resize-none">${description}</textarea>
                            </div>
                        </div>
                    </div>
                `,
                width: '900px',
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
                didOpen: () => {
                    // Initialize edit accessory dropdown state
                    handleEditCategoryChange();
                    
                    // Add N/A options to size and variant selects for accessories
                    const sizeSelect = document.getElementById('editProductSize');
                    const variantSelect = document.getElementById('editProductVariantType');
                    
                    if (!Array.from(sizeSelect.options).some(option => option.value === 'N/A')) {
                        const naOption = new Option('N/A', 'N/A');
                        sizeSelect.add(naOption);
                    }
                    if (!Array.from(variantSelect.options).some(option => option.value === 'N/A')) {
                        const naOption = new Option('N/A', 'N/A');
                        variantSelect.add(naOption);
                    }
                },
                preConfirm: async () => {
                    const name = document.getElementById('editProductName').value;
                    const updatedCategory = document.getElementById('editProductCategory').value;
                    const updatedBrand = document.getElementById('editProductBrand').value;
                    const updatedSize = document.getElementById('editProductSize').value;
                    const updatedVariantType = document.getElementById('editProductVariantType').value;
                    const updatedPrice = document.getElementById('editProductPrice').value;
                    const updatedRefillPrice = document.getElementById('editProductRefillPrice')?.value || '0';
                    const updatedTankRefillPrice = document.getElementById('editProductTankRefillPrice')?.value || '0';
                    const updatedStockQuantity = 0;
                    const updatedDescription = document.getElementById('editProductDescription').value;
                    const imageInput = document.getElementById('editProductImage');
                    const imageFile = imageInput.files[0];

                    // Required fields: name, category and price always; brand, size, variant only for non-accessories
                    const isAccessory = updatedCategory === 'Accessories';
                    if (!name || !updatedCategory || !updatedPrice || (!isAccessory && (!updatedBrand || !updatedSize || !updatedVariantType))) {
                        Swal.showValidationMessage('Please fill in all required fields');
                        return false;
                    }

                    if (parseFloat(updatedPrice) <= 0) {
                        Swal.showValidationMessage('Price must be greater than 0');
                        return false;
                    }

                    const formData = new FormData();
                    formData.append('action', 'edit_product');
                    formData.append('product_id', id);
                    formData.append('name', name);
                    formData.append('category', updatedCategory);
                    formData.append('brand', updatedBrand);
                    formData.append('size', updatedSize);
                    formData.append('variant_type', updatedVariantType);
                    formData.append('price', updatedPrice);
                    formData.append('refill_price', updatedRefillPrice);
                    formData.append('tank_refill_price', updatedTankRefillPrice);
                    formData.append('stock_quantity', updatedStockQuantity);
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
        function viewProductDetails(name, category, type, price, stockQuantity, description, image, id = null, buttonElement = null) {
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

            const rows = document.querySelectorAll('#productTable tbody tr');
            rows.forEach(row => {
                const cells = row.querySelectorAll('td');
                if (cells.length < 7) return;

                const rowText = row.textContent.toLowerCase();
                const rowCategory = cells[2]?.textContent.toLowerCase().trim() || '';
                const rowBrand = cells[3]?.textContent.toLowerCase().trim() || '';
                const rowSize = cells[4]?.textContent.toLowerCase().trim() || '';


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
