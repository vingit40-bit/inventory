<?php
session_start();

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['user_role'] !== 'officestaff') {
    header('Location: ../index.php');
    exit();
}

require_once '../config/connect.php';

function tableExists($conn, $table) {
    $result = $conn->query("SHOW TABLES LIKE '$table'");
    return $result && $result->num_rows > 0;
}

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

function normalizeProductCategoryKey($category): string {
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

function categoryLabelFromKey(string $key): string {
    return match ($key) {
        'cylinder_tanks' => 'Cylinder Tanks',
        'lpg_refill_only' => 'LPG (Refill Only)',
        'accessories' => 'Accessories',
        default => 'Other',
    };
}

function findMatchingBranchProduct(array $products, string $categoryLabel, string $brand, string $variantType, string $size): ?array {
    foreach ($products as $product) {
        if (($product['category'] ?? '') !== $categoryLabel) {
            continue;
        }
        if (($product['brand'] ?? '') !== $brand) {
            continue;
        }
        if (($product['variant_type'] ?? '') !== $variantType) {
            continue;
        }
        if (($product['size'] ?? '') !== $size) {
            continue;
        }
        return $product;
    }

    return null;
}

function timeAgo(?string $dateTime): string {
    if (empty($dateTime)) {
        return 'Unknown time';
    }

    $timestamp = strtotime($dateTime);
    if ($timestamp === false) {
        return 'Unknown time';
    }

    $difference = time() - $timestamp;
    if ($difference < 60) {
        return 'Just now';
    }
    if ($difference < 3600) {
        return floor($difference / 60) . ' minute(s) ago';
    }
    if ($difference < 86400) {
        return floor($difference / 3600) . ' hour(s) ago';
    }

    return date('M d, Y h:i A', $timestamp);
}

$searchTerm = trim((string) ($_GET['search'] ?? ''));
$selectedBranchId = isset($_GET['branch']) ? (int) $_GET['branch'] : 0;

$totalInventory = 0;
$trackedProducts = 0;
$lowStockAlerts = 0;
$activeBranchesCount = 0;
$notificationItems = [];
$allBranches = [];
$filteredBranches = [];
$branchDetailsMap = [];
$recentTransfers = [];
$allTransfers = [];

if (tableExists($conn, 'branches')) {
    $branchResult = $conn->query("SELECT id, branch_name FROM branches WHERE status = 'active' ORDER BY branch_name");
    if ($branchResult) {
        while ($row = $branchResult->fetch_assoc()) {
            $branchId = (int) $row['id'];
            $branchName = (string) $row['branch_name'];

            $allBranches[] = [
                'id' => $branchId,
                'branch_name' => $branchName,
            ];

            $branchDetailsMap[$branchId] = [
                'id' => $branchId,
                'branch_name' => $branchName,
                'product_count' => 0,
                'total_quantity' => 0,
                'refill_quantity' => 0,
                'cylinder_quantity' => 0,
                'accessories_quantity' => 0,
                'low_stock_items' => 0,
                'out_of_stock_items' => 0,
                'last_updated' => null,
                'status' => 'No Inventory',
                'statusClass' => 'bg-gray-100 text-gray-700',
                'size_breakdown' => [],
                'category_breakdown' => [],
                'products' => [],
            ];
        }
    }
}

$activeBranchesCount = count($allBranches);

if (tableExists($conn, 'branches') && tableExists($conn, 'inventory_items') && tableExists($conn, 'products') && ensureInventoryQuantityColumns($conn)) {
    $inventoryQuery = "
        SELECT
            b.id AS branch_id,
            b.branch_name,
            p.id AS product_id,
            p.name AS product_name,
            p.category AS product_category,
            p.brand AS product_brand,
            p.variant_type AS product_variant_type,
            p.size AS product_size,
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
            COALESCE(ii.quantity, 0) AS quantity,
            ii.updated_at
        FROM branches b
        LEFT JOIN inventory_items ii ON ii.branch_id = b.id
        LEFT JOIN products p ON p.id = ii.product_id
        WHERE b.status = 'active'
        ORDER BY b.branch_name, p.name
    ";

    $inventoryResult = $conn->query($inventoryQuery);
    if ($inventoryResult) {
        while ($row = $inventoryResult->fetch_assoc()) {
            $branchId = (int) ($row['branch_id'] ?? 0);
            $productId = (int) ($row['product_id'] ?? 0);

            if ($branchId <= 0 || !isset($branchDetailsMap[$branchId]) || $productId <= 0) {
                continue;
            }

            $quantity = (int) ($row['quantity'] ?? 0);
            $productName = (string) ($row['product_name'] ?? 'Unnamed Product');
            $productCategory = (string) ($row['product_category'] ?? '');
            $categoryKey = normalizeProductCategoryKey($productCategory);
            $productSize = trim((string) ($row['product_size'] ?? 'N/A'));
            $productBrand = trim((string) ($row['product_brand'] ?? ''));
            $productVariantType = trim((string) ($row['product_variant_type'] ?? ''));
            $updatedAt = $row['updated_at'] ?? null;

            $branchDetailsMap[$branchId]['product_count']++;
            $branchDetailsMap[$branchId]['total_quantity'] += $quantity;
            $totalInventory += $quantity;
            $trackedProducts++;

            if ($categoryKey === 'lpg_refill_only') {
                $branchDetailsMap[$branchId]['refill_quantity'] += $quantity;
            } elseif ($categoryKey === 'cylinder_tanks') {
                $branchDetailsMap[$branchId]['cylinder_quantity'] += $quantity;
            } elseif ($categoryKey === 'accessories') {
                $branchDetailsMap[$branchId]['accessories_quantity'] += $quantity;
            }

            if ($quantity === 0) {
                $branchDetailsMap[$branchId]['out_of_stock_items']++;
            }

            if (!isset($branchDetailsMap[$branchId]['size_breakdown'][$productSize])) {
                $branchDetailsMap[$branchId]['size_breakdown'][$productSize] = 0;
            }
            $branchDetailsMap[$branchId]['size_breakdown'][$productSize] += $quantity;

            if (!isset($branchDetailsMap[$branchId]['category_breakdown'][$categoryKey])) {
                $branchDetailsMap[$branchId]['category_breakdown'][$categoryKey] = 0;
            }
            $branchDetailsMap[$branchId]['category_breakdown'][$categoryKey] += $quantity;

            if ($updatedAt && ($branchDetailsMap[$branchId]['last_updated'] === null || strtotime($updatedAt) > strtotime($branchDetailsMap[$branchId]['last_updated']))) {
                $branchDetailsMap[$branchId]['last_updated'] = $updatedAt;
            }

            $branchDetailsMap[$branchId]['products'][] = [
                'id' => $productId,
                'name' => $productName,
                'category' => categoryLabelFromKey($categoryKey),
                'brand' => $productBrand,
                'variant_type' => $productVariantType,
                'size' => $productSize,
                'quantity' => $quantity,
                'empty_quantity' => (int) ($row['empty_quantity'] ?? 0),
                'filled_quantity' => (int) ($row['filled_quantity'] ?? 0),
                'updated_at' => $updatedAt,
                'status' => $quantity === 0 ? 'Out of Stock' : 'Healthy',
                'statusClass' => $quantity === 0
                    ? 'bg-red-100 text-red-700'
                    : 'bg-green-100 text-green-700',
            ];
        }
    }
}

foreach ($branchDetailsMap as $branchId => $branchData) {
    if ($branchData['product_count'] === 0) {
        $branchDetailsMap[$branchId]['status'] = 'No Inventory';
        $branchDetailsMap[$branchId]['statusClass'] = 'bg-gray-100 text-gray-700';
    } elseif ($branchData['total_quantity'] === 0 || $branchData['out_of_stock_items'] === $branchData['product_count']) {
        $branchDetailsMap[$branchId]['status'] = 'Out of Stock';
        $branchDetailsMap[$branchId]['statusClass'] = 'bg-red-100 text-red-700';
    } elseif ($branchData['low_stock_items'] > 0) {
        $branchDetailsMap[$branchId]['status'] = 'Low Stock';
        $branchDetailsMap[$branchId]['statusClass'] = 'bg-yellow-100 text-yellow-700';
    } else {
        $branchDetailsMap[$branchId]['status'] = 'Healthy';
        $branchDetailsMap[$branchId]['statusClass'] = 'bg-green-100 text-green-700';
    }

    ksort($branchDetailsMap[$branchId]['size_breakdown']);
    ksort($branchDetailsMap[$branchId]['category_breakdown']);
}

foreach ($branchDetailsMap as $branchData) {
    $matchesBranch = $selectedBranchId === 0 || $branchData['id'] === $selectedBranchId;
    $matchesSearch = $searchTerm === '';

    if (!$matchesSearch) {
        $searchableParts = [$branchData['branch_name'], $branchData['status']];
        foreach ($branchData['products'] as $product) {
            $searchableParts[] = $product['name'];
            $searchableParts[] = $product['size'];
        }
        $matchesSearch = stripos(implode(' ', $searchableParts), $searchTerm) !== false;
    }

    if ($matchesBranch && $matchesSearch) {
        $filteredBranches[] = $branchData;
    }
}

usort($notificationItems, static function ($a, $b) {
    if ($a['suggested_request'] === $b['suggested_request']) {
        return strcmp($a['branch_name'], $b['branch_name']);
    }
    return $b['suggested_request'] <=> $a['suggested_request'];
});

if (tableExists($conn, 'stock_movements')) {
    $transferQuery = "
        SELECT
            sm.id,
            sm.quantity,
            sm.remarks,
            sm.created_at,
            COALESCE(sb.branch_name, 'Unknown') AS from_branch,
            COALESCE(db.branch_name, 'Unknown') AS to_branch,
            COALESCE(p.name, 'Unknown Product') AS product_name,
            COALESCE(p.size, 'N/A') AS product_size
        FROM stock_movements sm
        LEFT JOIN branches sb ON sb.id = sm.source_branch_id
        LEFT JOIN branches db ON db.id = sm.destination_branch_id
        LEFT JOIN products p ON p.id = sm.product_id
        WHERE sm.action_type = 'Transfer'
    ";

    if ($selectedBranchId > 0) {
        $transferQuery .= " AND (sm.source_branch_id = " . $selectedBranchId . " OR sm.destination_branch_id = " . $selectedBranchId . ")";
    }

    $transferQuery .= " ORDER BY sm.created_at DESC LIMIT 25";

    $transferResult = $conn->query($transferQuery);
    if ($transferResult) {
        while ($row = $transferResult->fetch_assoc()) {
            $row['time_ago'] = timeAgo($row['created_at'] ?? null);
            $allTransfers[] = $row;
        }
    }
}

$recentTransfers = array_slice($allTransfers, 0, 5);

$selectedBranchForRequest = null;
if ($selectedBranchId > 0 && isset($branchDetailsMap[$selectedBranchId])) {
    $selectedBranchForRequest = $branchDetailsMap[$selectedBranchId];
} else {
    foreach ($branchDetailsMap as $branchData) {
        if ($branchData['low_stock_items'] > 0) {
            $selectedBranchForRequest = $branchData;
            break;
        }
    }
    if ($selectedBranchForRequest === null) {
        foreach ($filteredBranches as $branchData) {
            if ((int) ($branchData['product_count'] ?? 0) > 0 || (int) ($branchData['total_quantity'] ?? 0) > 0) {
                $selectedBranchForRequest = $branchData;
                break;
            }
        }
    }
    if ($selectedBranchForRequest === null && !empty($filteredBranches)) {
        $selectedBranchForRequest = $filteredBranches[0];
    }
}

$summaryBranch = null;
if ($selectedBranchId > 0 && isset($branchDetailsMap[$selectedBranchId])) {
    $summaryBranch = $branchDetailsMap[$selectedBranchId];
} else {
    $summaryBranch = [
        'id' => 0,
        'branch_name' => 'All Inventory',
        'product_count' => 0,
        'total_quantity' => 0,
        'refill_quantity' => 0,
        'cylinder_quantity' => 0,
        'accessories_quantity' => 0,
        'low_stock_items' => 0,
        'out_of_stock_items' => 0,
        'category_breakdown' => [],
        'products' => [],
    ];

    $aggregatedProducts = [];
    foreach ($filteredBranches as $branchData) {
        $summaryBranch['product_count'] += (int) ($branchData['product_count'] ?? 0);
        $summaryBranch['total_quantity'] += (int) ($branchData['total_quantity'] ?? 0);
        $summaryBranch['refill_quantity'] += (int) ($branchData['refill_quantity'] ?? 0);
        $summaryBranch['cylinder_quantity'] += (int) ($branchData['cylinder_quantity'] ?? 0);
        $summaryBranch['accessories_quantity'] += (int) ($branchData['accessories_quantity'] ?? 0);
        $summaryBranch['low_stock_items'] += (int) ($branchData['low_stock_items'] ?? 0);
        $summaryBranch['out_of_stock_items'] += (int) ($branchData['out_of_stock_items'] ?? 0);

        foreach (($branchData['category_breakdown'] ?? []) as $categoryKey => $quantity) {
            if (!isset($summaryBranch['category_breakdown'][$categoryKey])) {
                $summaryBranch['category_breakdown'][$categoryKey] = 0;
            }
            $summaryBranch['category_breakdown'][$categoryKey] += (int) $quantity;
        }

        foreach (($branchData['products'] ?? []) as $product) {
            $productKey = implode('|', [
                $product['name'] ?? '',
                $product['category'] ?? '',
                $product['brand'] ?? '',
                $product['variant_type'] ?? '',
                $product['size'] ?? '',
            ]);

            if (!isset($aggregatedProducts[$productKey])) {
                $aggregatedProducts[$productKey] = $product;
                $aggregatedProducts[$productKey]['quantity'] = 0;
                $aggregatedProducts[$productKey]['empty_quantity'] = 0;
                $aggregatedProducts[$productKey]['filled_quantity'] = 0;
            }

            $aggregatedProducts[$productKey]['quantity'] += (int) ($product['quantity'] ?? 0);
            $aggregatedProducts[$productKey]['empty_quantity'] += (int) ($product['empty_quantity'] ?? 0);
            $aggregatedProducts[$productKey]['filled_quantity'] += (int) ($product['filled_quantity'] ?? 0);
        }
    }

    $summaryBranch['products'] = array_values($aggregatedProducts);
}

$refillOnlyExample = null;
$buyTankExample = null;
$summaryCategoryRows = [];

if ($summaryBranch !== null) {
    foreach ($summaryBranch['products'] as $product) {
        if (($product['category'] ?? '') === 'LPG (Refill Only)') {
            $matchingCylinder = findMatchingBranchProduct(
                $summaryBranch['products'],
                'Cylinder Tanks',
                (string) ($product['brand'] ?? ''),
                (string) ($product['variant_type'] ?? ''),
                (string) ($product['size'] ?? '')
            );

            $product['matching_cylinder_quantity'] = (int) ($matchingCylinder['quantity'] ?? 0);

            if ($refillOnlyExample === null) {
                $refillOnlyExample = $product;
            } elseif ($buyTankExample === null) {
                $buyTankExample = $product;
                break;
            }
        }
    }

    if ($buyTankExample === null) {
        $buyTankExample = $refillOnlyExample;
    }

    foreach (($summaryBranch['category_breakdown'] ?? []) as $categoryKey => $quantity) {
        $summaryCategoryRows[] = [
            'label' => categoryLabelFromKey((string) $categoryKey),
            'quantity' => (int) $quantity,
        ];
    }
}

// Group products by Brand + Variant Type for cylinder tanks view
$groupedInventory = [];
$accessoriesInventory = [];

if ($summaryBranch !== null) {
    foreach ($summaryBranch['products'] as $product) {
        $brand = $product['brand'] ?? '';
        $variant = $product['variant_type'] ?? '';
        $category = $product['category'] ?? '';
        $size = $product['size'] ?? '';

        if ($category === 'Accessories') {
            $accessoriesInventory[] = [
                'item' => $product['name'] ?? $size,
                'stock' => (int) ($product['quantity'] ?? 0),
            ];
        } elseif ($category === 'Cylinder Tanks' || $category === 'LPG (Refill Only)') {
            $groupKey = $brand . '|' . $variant;
            if (!isset($groupedInventory[$groupKey])) {
                $groupedInventory[$groupKey] = [
                    'brand' => $brand,
                    'variant' => $variant,
                    'sizes' => [],
                ];
            }
            if (!isset($groupedInventory[$groupKey]['sizes'][$size])) {
                $groupedInventory[$groupKey]['sizes'][$size] = [
                    'filled' => 0,
                    'empty' => 0,
                ];
            }

            $groupedInventory[$groupKey]['sizes'][$size]['filled'] += (int) ($product['filled_quantity'] ?? 0);
            $groupedInventory[$groupKey]['sizes'][$size]['empty'] += (int) ($product['empty_quantity'] ?? 0);
        }
    }
}

$currentUser = $_SESSION['user_name'] ?? ($_SESSION['user_first_name'] ?? 'Office Staff');
$userInitials = 'OS';
if (!empty($_SESSION['user_first_name'])) {
    $userInitials = strtoupper(substr($_SESSION['user_first_name'], 0, 1));
    if (!empty($_SESSION['user_last_name'])) {
        $userInitials .= strtoupper(substr($_SESSION['user_last_name'], 0, 1));
    }
}

$branchJson = json_encode(array_values($branchDetailsMap), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tin&mig - Inventory Monitoring</title>
    <link rel="icon" href="../assets/logo/logo.png">
    <script src="https://cdn.tailwindcss.com"></script>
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
                    }
                }
            }
        };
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
        .modal-backdrop {
            background: rgba(15, 23, 42, 0.55);
        }
        .logic-card {
            background: linear-gradient(180deg, #ffffff 0%, #f8fbff 100%);
            border: 1px solid #dbeafe;
            box-shadow: 0 10px 30px rgba(37, 99, 235, 0.08);
        }
        .logic-pill {
            border: 1px solid #bfdbfe;
            background: #eff6ff;
            color: #1d4ed8;
        }
        .logic-step {
            border: 1px solid #cbd5e1;
            background: #ffffff;
        }
        @media (max-width: 768px) {
            .inventory-controls {
                flex-direction: column;
                align-items: stretch;
            }
            .inventory-controls > * {
                width: 100%;
            }
            .stock-transfer-item {
                flex-direction: column;
                align-items: flex-start;
                gap: 0.75rem;
            }
            .stock-transfer-item .text-right {
                text-align: left;
                width: 100%;
            }
        }
    </style>
</head>
<body class="bg-gray-50">
    <div id="sidebarOverlay" class="fixed inset-0 bg-black/50 z-40 hidden lg:hidden"></div>

    <div class="flex h-screen overflow-hidden">
        <?php include '../includes/staffsidebar.php'; ?>

        <div class="flex-1 flex flex-col overflow-hidden">
            <header class="bg-white shadow-sm px-4 lg:px-6 py-3 lg:py-4 flex items-center justify-between gap-4">
                <div class="flex items-center flex-1 min-w-0 gap-3">
                    <button id="sidebarToggle" class="lg:hidden p-2 rounded-lg hover:bg-gray-100 flex-shrink-0" type="button">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path>
                        </svg>
                    </button>
                    <h1 class="text-xl font-bold text-gray-800">Inventory</h1>
                </div>

                <div class="flex items-center space-x-2 lg:space-x-4 flex-shrink-0">
                    <button id="notificationsButton" class="p-2 rounded-lg hover:bg-gray-100 relative" title="Low stock alerts" type="button">
                        <svg class="w-6 h-6 text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"></path>
                        </svg>
                        <?php if ($lowStockAlerts > 0): ?>
                            <span class="absolute -top-0.5 -right-0.5 min-w-[18px] h-[18px] px-1 bg-red-500 text-white text-[10px] font-semibold rounded-full flex items-center justify-center border-2 border-white">
                                <?php echo min($lowStockAlerts, 99); ?>
                            </span>
                        <?php endif; ?>
                    </button>
                    <div class="relative">
                        <button id="userMenuButton" class="flex items-center space-x-2 lg:space-x-3 p-2 rounded-lg hover:bg-gray-100 transition-colors" type="button">
                            <div class="w-9 h-9 lg:w-10 lg:h-10 bg-primary rounded-full flex items-center justify-center text-white font-semibold text-sm lg:text-base flex-shrink-0">
                                <?php echo htmlspecialchars($userInitials); ?>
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

            <main class="flex-1 overflow-y-auto p-6 bg-gray-50">
                <div class="mb-6">
                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                        <div>
                            <h2 class="text-2xl font-bold text-gray-800">Inventory Monitoring</h2>
                            <p class="text-gray-500 text-sm">Monitor live branch inventory, low-stock alerts, and recent transfers from the database.</p>
                        </div>
                        <form action="inventorymonitoring.php" method="get" class="flex-shrink-0">
                            <?php if ($searchTerm !== ''): ?>
                                <input type="hidden" name="search" value="<?php echo htmlspecialchars($searchTerm); ?>">
                            <?php endif; ?>
                            <div class="relative w-48">
                                <select name="branch" onchange="this.form.submit()" class="w-full pl-3 pr-8 py-2 bg-white border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 focus:border-primary transition-all appearance-none cursor-pointer">
                                    <option value="0" <?php echo $selectedBranchId === 0 ? 'selected' : ''; ?>>All Branches</option>
                                    <?php foreach ($allBranches as $branch): ?>
                                        <option value="<?php echo $branch['id']; ?>" <?php echo $selectedBranchId === $branch['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($branch['branch_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <svg class="w-4 h-4 absolute right-3 top-1/2 transform -translate-y-1/2 text-gray-400 pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                                </svg>
                            </div>
                        </form>
                    </div>
                    <?php if ($searchTerm !== '' || $selectedBranchId > 0): ?>
                        <div class="mt-3 flex flex-wrap items-center gap-2 text-xs">
                            <?php if ($searchTerm !== ''): ?>
                                <span class="px-3 py-1 bg-blue-50 text-blue-700 rounded-full">Search: <?php echo htmlspecialchars($searchTerm); ?></span>
                            <?php endif; ?>
                            <?php if ($selectedBranchId > 0 && isset($branchDetailsMap[$selectedBranchId])): ?>
                                <span class="px-3 py-1 bg-gray-100 text-gray-700 rounded-full">Branch: <?php echo htmlspecialchars($branchDetailsMap[$selectedBranchId]['branch_name']); ?></span>
                            <?php endif; ?>
                            <a href="inventorymonitoring.php" class="px-3 py-1 bg-white border border-gray-200 text-gray-700 rounded-full hover:bg-gray-50">Clear filters</a>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-4 mb-6">
                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Total Inventory Units</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo number_format($totalInventory); ?></p>
                                <p class="text-xs text-gray-500 mt-1">Across active branches</p>
                            </div>
                            <div class="w-12 h-12 bg-blue-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-1">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Tracked Products</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo number_format($trackedProducts); ?></p>
                                <p class="text-xs text-gray-500 mt-1">Inventory rows with product data</p>
                            </div>
                            <div class="w-12 h-12 bg-green-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6M7 4h10a2 2 0 012 2v12a2 2 0 01-2 2H7a2 2 0 01-2-2V6a2 2 0 012-2z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>

                    <div class="kpi-card bg-white rounded-2xl p-5 shadow-sm transition-all duration-300 fade-in fade-in-delay-2">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs text-gray-500 font-medium">Low Stock Alerts</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo number_format($lowStockAlerts); ?></p>
                                <p class="text-xs text-red-500 mt-1">Needs replenishment review</p>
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
                                <p class="text-xs text-gray-500 font-medium">Active Branches</p>
                                <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo number_format($activeBranchesCount); ?></p>
                                <p class="text-xs text-gray-500 mt-1">Monitored in real time</p>
                            </div>
                            <div class="w-12 h-12 bg-orange-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-orange-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"></path>
                                </svg>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Grouped Inventory Summary -->
                <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-6 mb-6 fade-in">
                    <?php foreach ($groupedInventory as $group): ?>
                        <?php
                            $brand = $group['brand'];
                            $variant = $group['variant'];
                            $sizes = $group['sizes'];
                            $brandColor = stripos($brand, 'tin') !== false ? 'bg-blue-600' : 'bg-purple-600';
                        ?>
                        <div class="bg-white rounded-2xl shadow-sm overflow-hidden">
                            <div class="<?php echo $brandColor; ?> text-white px-4 py-3">
                                <h4 class="font-semibold text-sm uppercase tracking-wide"><?php echo htmlspecialchars($brand); ?> (<?php echo htmlspecialchars($variant); ?>)</h4>
                            </div>
                            <div class="p-4">
                                <table class="w-full text-sm">
                                    <thead>
                                        <tr class="text-gray-500 border-b">
                                            <th class="text-left py-2 font-medium">Size</th>
                                            <th class="text-center py-2 font-medium">Filled</th>
                                            <th class="text-center py-2 font-medium">Empty</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($sizes as $size => $qty): ?>
                                            <tr class="border-b border-gray-50 last:border-0">
                                                <td class="py-2 text-gray-800 font-medium"><?php echo htmlspecialchars($size); ?></td>
                                                <td class="py-2 text-center text-green-600 font-semibold"><?php echo number_format($qty['filled']); ?></td>
                                                <td class="py-2 text-center text-blue-600 font-semibold"><?php echo number_format($qty['empty']); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endforeach; ?>

                    <!-- Accessories Inventory Card -->
                    <?php if (!empty($accessoriesInventory)): ?>
                        <div class="bg-white rounded-2xl shadow-sm overflow-hidden">
                            <div class="bg-orange-500 text-white px-4 py-3">
                                <h4 class="font-semibold text-sm uppercase tracking-wide">Accessories Inventory</h4>
                            </div>
                            <div class="p-4">
                                <table class="w-full text-sm">
                                    <thead>
                                        <tr class="text-gray-500 border-b">
                                            <th class="text-left py-2 font-medium">Item</th>
                                            <th class="text-right py-2 font-medium">Stock Qty</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($accessoriesInventory as $accessory): ?>
                                            <tr class="border-b border-gray-50 last:border-0">
                                                <td class="py-2 text-gray-800 font-medium"><?php echo htmlspecialchars($accessory['item']); ?></td>
                                                <td class="py-2 text-right text-gray-800 font-semibold"><?php echo number_format($accessory['stock']); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="bg-white rounded-2xl shadow-sm mb-6 fade-in fade-in-delay-1">
                    <div class="p-6 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="text-lg font-semibold text-gray-800">Recent Stock Transfers</h3>
                        <a href="#transfer-history" class="text-sm text-primary hover:text-primaryHover font-medium">View All</a>
                    </div>
                    <div class="p-6">
                        <div class="space-y-4">
                            <?php if (empty($recentTransfers)): ?>
                                <p class="text-sm text-gray-500 text-center py-4">No transfer records found for the selected filters.</p>
                            <?php else: ?>
                                <?php foreach ($recentTransfers as $transfer): ?>
                                    <div class="flex items-center justify-between p-4 bg-gray-50 rounded-xl stock-transfer-item">
                                        <div class="flex items-center">
                                            <div class="w-10 h-10 bg-blue-100 rounded-lg flex items-center justify-center mr-4">
                                                <svg class="w-5 h-5 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"></path>
                                                </svg>
                                            </div>
                                            <div>
                                                <p class="text-sm font-medium text-gray-800"><?php echo htmlspecialchars($transfer['from_branch']); ?> to <?php echo htmlspecialchars($transfer['to_branch']); ?></p>
                                                <p class="text-xs text-gray-500">
                                                    <?php echo number_format((int) $transfer['quantity']); ?> x
                                                    <?php echo htmlspecialchars($transfer['product_name']); ?>
                                                    (<?php echo htmlspecialchars($transfer['product_size']); ?>)
                                                </p>
                                            </div>
                                        </div>
                                        <div class="text-right">
                                            <p class="text-sm font-medium text-gray-800">Transferred</p>
                                            <p class="text-xs text-gray-500"><?php echo htmlspecialchars($transfer['time_ago']); ?></p>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div id="transfer-history" class="bg-white rounded-2xl shadow-sm fade-in fade-in-delay-2">
                    <div class="p-6 border-b border-gray-100">
                        <h3 class="text-lg font-semibold text-gray-800">Transfer History</h3>
                        <p class="text-sm text-gray-500 mt-1">Latest recorded transfers from the `stock_movements` table.</p>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Date</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Product</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">From</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">To</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Quantity</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Remarks</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php if (empty($allTransfers)): ?>
                                    <tr>
                                        <td colspan="6" class="px-6 py-8 text-center text-gray-500">No transfer history available.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($allTransfers as $transfer): ?>
                                        <tr class="hover:bg-gray-50 transition-colors">
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600"><?php echo date('M d, Y h:i A', strtotime($transfer['created_at'])); ?></td>
                                            <td class="px-4 py-3 text-sm font-medium text-gray-800">
                                                <?php echo htmlspecialchars($transfer['product_name']); ?>
                                                <span class="text-gray-500">(<?php echo htmlspecialchars($transfer['product_size']); ?>)</span>
                                            </td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600"><?php echo htmlspecialchars($transfer['from_branch']); ?></td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600"><?php echo htmlspecialchars($transfer['to_branch']); ?></td>
                                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600"><?php echo number_format((int) $transfer['quantity']); ?></td>
                                            <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars(trim((string) ($transfer['remarks'] ?? '')) !== '' ? $transfer['remarks'] : '-'); ?></td>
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

    <div id="branchDetailsModal" class="fixed inset-0 z-[60] hidden">
        <div class="absolute inset-0 modal-backdrop"></div>
        <div class="relative h-full flex items-center justify-center p-4">
            <div class="w-full max-w-3xl bg-white rounded-2xl shadow-2xl overflow-hidden">
                <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between">
                    <div>
                        <h3 id="branchModalTitle" class="text-lg font-semibold text-gray-800">Branch Details</h3>
                        <p id="branchModalSubtitle" class="text-sm text-gray-500 mt-1"></p>
                    </div>
                    <button type="button" class="close-modal text-gray-400 hover:text-gray-600 text-2xl leading-none" data-modal="branchDetailsModal">&times;</button>
                </div>
                <div class="p-6 max-h-[70vh] overflow-y-auto">
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-6">
                        <div class="bg-gray-50 rounded-xl p-4">
                            <p class="text-xs text-gray-500">Products</p>
                            <p id="branchProductsCount" class="text-xl font-semibold text-gray-800 mt-1">0</p>
                        </div>
                        <div class="bg-gray-50 rounded-xl p-4">
                            <p class="text-xs text-gray-500">Total Quantity</p>
                            <p id="branchTotalQuantity" class="text-xl font-semibold text-gray-800 mt-1">0</p>
                        </div>
                        <div class="bg-gray-50 rounded-xl p-4">
                            <p class="text-xs text-gray-500">Low Stock Items</p>
                            <p id="branchLowStockCount" class="text-xl font-semibold text-gray-800 mt-1">0</p>
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-6">
                        <div class="bg-blue-50 rounded-xl p-4">
                            <p class="text-xs text-blue-700">Refill Qty</p>
                            <p id="branchRefillQuantity" class="text-xl font-semibold text-blue-900 mt-1">0</p>
                        </div>
                        <div class="bg-amber-50 rounded-xl p-4">
                            <p class="text-xs text-amber-700">Cylinder Qty</p>
                            <p id="branchCylinderQuantity" class="text-xl font-semibold text-amber-900 mt-1">0</p>
                        </div>
                        <div class="bg-emerald-50 rounded-xl p-4">
                            <p class="text-xs text-emerald-700">Accessories Qty</p>
                            <p id="branchAccessoriesQuantity" class="text-xl font-semibold text-emerald-900 mt-1">0</p>
                        </div>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase">Product</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase">Category</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase">Brand / Variant</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase">Size</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase">Quantity</th>
                                    <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase">Status</th>
                                </tr>
                            </thead>
                            <tbody id="branchProductsTable" class="divide-y divide-gray-100"></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div id="requestStockModal" class="fixed inset-0 z-[60] hidden">
        <div class="absolute inset-0 modal-backdrop"></div>
        <div class="relative h-full flex items-center justify-center p-4">
            <div class="w-full max-w-2xl bg-white rounded-2xl shadow-2xl overflow-hidden">
                <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between">
                    <div>
                        <h3 class="text-lg font-semibold text-gray-800">Stock Request Draft</h3>
                        <p class="text-sm text-gray-500 mt-1">Uses live low-stock items from the current branch selection.</p>
                    </div>
                    <button type="button" class="close-modal text-gray-400 hover:text-gray-600 text-2xl leading-none" data-modal="requestStockModal">&times;</button>
                </div>
                <div class="p-6 max-h-[70vh] overflow-y-auto">
                    <?php if ($selectedBranchForRequest === null): ?>
                        <div class="rounded-xl bg-gray-50 p-4 text-sm text-gray-600">
                            No branch inventory is available yet, so there is nothing to draft for stock replenishment.
                        </div>
                    <?php else: ?>
                        <div class="mb-4">
                            <p class="text-sm text-gray-500">Branch</p>
                            <p class="text-lg font-semibold text-gray-800"><?php echo htmlspecialchars($selectedBranchForRequest['branch_name']); ?></p>
                        </div>
                        <?php
                            $requestItems = array_values(array_filter(
                                $selectedBranchForRequest['products'],
                                static fn($product) => (int) $product['quantity'] === 0
                            ));
                        ?>
                        <?php if (empty($requestItems)): ?>
                            <div class="rounded-xl bg-green-50 p-4 text-sm text-green-700">
                                This branch currently has no out-of-stock items based on the selected inventory.
                            </div>
                        <?php else: ?>
                            <div class="rounded-xl border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-800 mb-4">
                                This draft is branch-specific and based solely on the selected branch inventory.
                            </div>
                            <div class="overflow-x-auto">
                                <table class="w-full">
                                    <thead class="bg-gray-50">
                                        <tr>
                                            <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase">Product</th>
                                            <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase">Category</th>
                                            <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase">Current</th>
                                            <th class="px-4 py-2.5 text-left text-xs font-medium text-gray-500 uppercase">Status</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100">
                                        <?php foreach ($requestItems as $item): ?>
                                            <tr>
                                                <td class="px-4 py-3 text-sm text-gray-800">
                                                    <?php echo htmlspecialchars($item['name']); ?>
                                                    <span class="text-gray-500">(<?php echo htmlspecialchars($item['size']); ?>)</span>
                                                </td>
                                                <td class="px-4 py-3 text-sm text-gray-600"><?php echo htmlspecialchars($item['category'] ?? 'Other'); ?></td>
                                                <td class="px-4 py-3 text-sm text-gray-600"><?php echo number_format((int) $item['quantity']); ?></td>
                                                <td class="px-4 py-3 text-sm"><span class="px-2 py-1 text-xs font-medium rounded-full <?php echo htmlspecialchars($item['statusClass'] ?? 'bg-gray-100 text-gray-700'); ?>"><?php echo htmlspecialchars($item['status'] ?? 'Out of Stock'); ?></span></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
                <div class="px-6 py-4 border-t border-gray-100 flex items-center justify-end gap-3">
                    <button type="button" class="close-modal px-4 py-2 border border-gray-300 rounded-xl text-sm font-medium text-gray-700 hover:bg-gray-50" data-modal="requestStockModal">Close</button>
                    <button type="button" onclick="window.print()" class="px-4 py-2 bg-primary text-white rounded-xl text-sm font-medium hover:bg-primaryHover">Print Draft</button>
                </div>
            </div>
        </div>
    </div>

    <div id="alertsModal" class="fixed inset-0 z-[60] hidden">
        <div class="absolute inset-0 modal-backdrop"></div>
        <div class="relative h-full flex items-center justify-center p-4">
            <div class="w-full max-w-2xl bg-white rounded-2xl shadow-2xl overflow-hidden">
                <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between">
                    <div>
                        <h3 class="text-lg font-semibold text-gray-800">Out-of-Stock Alerts</h3>
                        <p class="text-sm text-gray-500 mt-1">Current branch inventory alerts for products that are out of stock.</p>
                    </div>
                    <button type="button" class="close-modal text-gray-400 hover:text-gray-600 text-2xl leading-none" data-modal="alertsModal">&times;</button>
                </div>
                <div class="p-6 max-h-[70vh] overflow-y-auto">
                    <?php if (empty($notificationItems)): ?>
                        <p class="text-sm text-gray-500">No out-of-stock alerts at the moment.</p>
                    <?php else: ?>
                        <div class="space-y-3">
                            <?php foreach (array_slice($notificationItems, 0, 20) as $alert): ?>
                                <div class="rounded-xl bg-gray-50 p-4 flex items-start justify-between gap-4">
                                    <div>
                                        <p class="text-sm font-medium text-gray-800"><?php echo htmlspecialchars($alert['branch_name']); ?></p>
                                        <p class="text-xs text-gray-500 mt-1">
                                            <?php echo htmlspecialchars($alert['product_name']); ?> (<?php echo htmlspecialchars($alert['product_size']); ?>)
                                        </p>
                                    </div>
                                    <div class="text-right text-xs text-gray-600">
                                        <p>Current: <?php echo number_format((int) $alert['quantity']); ?></p>
                                        <p class="text-red-600 font-medium">Status: Out of Stock</p>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <script>
        const sidebarToggle = document.getElementById('sidebarToggle');
        const sidebar = document.getElementById('sidebar');
        const sidebarOverlay = document.getElementById('sidebarOverlay');
        const userMenuButton = document.getElementById('userMenuButton');
        const userMenu = document.getElementById('userMenu');
        const notificationsButton = document.getElementById('notificationsButton');
        const requestStockButton = document.getElementById('requestStockButton');
        const branchData = <?php echo $branchJson ?: '[]'; ?>;

        function openModal(modalId) {
            const modal = document.getElementById(modalId);
            if (modal) {
                modal.classList.remove('hidden');
                document.body.classList.add('overflow-hidden');
            }
        }

        function closeModal(modalId) {
            const modal = document.getElementById(modalId);
            if (modal) {
                modal.classList.add('hidden');
            }

            if (!document.querySelector('[id$="Modal"]:not(.hidden)')) {
                document.body.classList.remove('overflow-hidden');
            }
        }

        function renderBranchDetails(branchId) {
            const branch = branchData.find(item => Number(item.id) === Number(branchId));
            if (!branch) {
                return;
            }

            document.getElementById('branchModalTitle').textContent = branch.branch_name;
            document.getElementById('branchModalSubtitle').textContent = `${branch.status} inventory overview`;
            document.getElementById('branchProductsCount').textContent = Number(branch.product_count || 0).toLocaleString();
            document.getElementById('branchTotalQuantity').textContent = Number(branch.total_quantity || 0).toLocaleString();
            document.getElementById('branchLowStockCount').textContent = Number(branch.low_stock_items || 0).toLocaleString();
            document.getElementById('branchRefillQuantity').textContent = Number(branch.refill_quantity || 0).toLocaleString();
            document.getElementById('branchCylinderQuantity').textContent = Number(branch.cylinder_quantity || 0).toLocaleString();
            document.getElementById('branchAccessoriesQuantity').textContent = Number(branch.accessories_quantity || 0).toLocaleString();

            const tableBody = document.getElementById('branchProductsTable');
            tableBody.innerHTML = '';

            if (!branch.products || branch.products.length === 0) {
                tableBody.innerHTML = '<tr><td colspan="6" class="px-4 py-6 text-center text-sm text-gray-500">No product inventory for this branch.</td></tr>';
                return;
            }

            branch.products.forEach(product => {
                const row = document.createElement('tr');
                row.innerHTML = `
                    <td class="px-4 py-3 text-sm text-gray-800">${escapeHtml(product.name || 'Unnamed Product')}</td>
                    <td class="px-4 py-3 text-sm text-gray-600">${escapeHtml(product.category || 'Other')}</td>
                    <td class="px-4 py-3 text-sm text-gray-600">${escapeHtml([product.brand || '-', product.variant_type || '-'].join(' / '))}</td>
                    <td class="px-4 py-3 text-sm text-gray-600">${escapeHtml(product.size || 'N/A')}</td>
                    <td class="px-4 py-3 text-sm text-gray-600">${Number(product.quantity || 0).toLocaleString()}</td>
                    <td class="px-4 py-3 text-sm"><span class="px-2 py-1 text-xs font-medium rounded-full ${product.statusClass}">${escapeHtml(product.status || 'Unknown')}</span></td>
                `;
                tableBody.appendChild(row);
            });
        }

        function escapeHtml(value) {
            return String(value)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        sidebarToggle.addEventListener('click', () => {
            sidebar.classList.toggle('-translate-x-full');
            sidebarOverlay.classList.toggle('hidden');
        });

        sidebarOverlay.addEventListener('click', () => {
            sidebar.classList.add('-translate-x-full');
            sidebarOverlay.classList.add('hidden');
        });

        userMenuButton.addEventListener('click', () => {
            userMenu.classList.toggle('hidden');
        });

        notificationsButton.addEventListener('click', () => openModal('alertsModal'));
        requestStockButton?.addEventListener('click', () => openModal('requestStockModal'));

        document.querySelectorAll('.branch-details-button').forEach(button => {
            button.addEventListener('click', () => {
                renderBranchDetails(button.dataset.branchId);
                openModal('branchDetailsModal');
            });
        });

        document.querySelectorAll('.close-modal').forEach(button => {
            button.addEventListener('click', () => closeModal(button.dataset.modal));
        });

        document.querySelectorAll('.modal-backdrop').forEach(backdrop => {
            backdrop.addEventListener('click', () => {
                const modal = backdrop.parentElement;
                if (modal && modal.id) {
                    closeModal(modal.id);
                }
            });
        });

        document.addEventListener('click', event => {
            if (window.innerWidth < 1024 && !sidebar.contains(event.target) && !sidebarToggle.contains(event.target)) {
                sidebar.classList.add('-translate-x-full');
                sidebarOverlay.classList.add('hidden');
            }

            if (!userMenuButton.contains(event.target) && !userMenu.contains(event.target)) {
                userMenu.classList.add('hidden');
            }
        });

        document.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                ['branchDetailsModal', 'requestStockModal', 'alertsModal'].forEach(closeModal);
                userMenu.classList.add('hidden');
            }
        });
    </script>
</body>
</html>
