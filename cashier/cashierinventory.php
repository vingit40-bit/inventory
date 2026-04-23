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

    return $conn->query($inventorySql) === true && $conn->query($movementSql) === true;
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

    $result = $conn->query("SELECT id, stock_quantity FROM products");
    if (!$result) return;

    $checkStmt = $conn->prepare("SELECT COUNT(*) AS item_count FROM inventory_items WHERE product_id = ?");
    $insertStmt = $conn->prepare("INSERT INTO inventory_items (product_id, branch_id, quantity) VALUES (?, ?, ?)");

    while ($row = $result->fetch_assoc()) {
        $productId = (int) $row['id'];
        $stock = (int) ($row['stock_quantity'] ?? 0);
        $checkStmt->bind_param('i', $productId);
        $checkStmt->execute();
        $checkRow = $checkStmt->get_result()->fetch_assoc();
        if ((int) ($checkRow['item_count'] ?? 0) === 0) {
            $insertStmt->bind_param('iii', $productId, $primaryBranchId, $stock);
            $insertStmt->execute();
        }
    }

    $checkStmt->close();
    $insertStmt->close();
}

function fetchProducts($conn, $branchId)
{
    $products = [];
    $stmt = $conn->prepare("
        SELECT p.id, p.name, p.category, p.brand, p.size, p.type, p.price, p.min_stock, p.description, p.image,
               COALESCE(ii.quantity, 0) AS stock_quantity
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
            'id' => (int) $row['id'],
            'name' => (string) ($row['name'] ?? ''),
            'category' => (string) ($row['category'] ?? 'Uncategorized'),
            'brand' => (string) ($row['brand'] ?? ''),
            'size' => (string) ($row['size'] ?? ''),
            'type' => (string) ($row['type'] ?? ''),
            'price' => (float) ($row['price'] ?? 0),
            'min_stock' => (int) ($row['min_stock'] ?? 0),
            'description' => (string) ($row['description'] ?? ''),
            'image' => trim((string) ($row['image'] ?? '')) !== '' ? (string) $row['image'] : '../assets/logo/logo.png',
            'stock_quantity' => (int) ($row['stock_quantity'] ?? 0),
        ];
    }

    $stmt->close();
    return $products;
}

if (!ensureInventoryTables($conn)) {
    $errors[] = 'Unable to prepare inventory tables.';
}
if (empty($errors)) {
    ensureSeededInventory($conn);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($branchId <= 0) respondJson(false, 'This cashier account has no assigned branch.');
    if (!ensureInventoryTables($conn)) respondJson(false, 'Unable to prepare inventory tables.');

    $action = $_POST['action'] ?? '';
    $productId = (int) ($_POST['product_id'] ?? 0);
    $quantity = (int) ($_POST['quantity'] ?? 0);
    $adjustment = $_POST['adjustment_type'] ?? '';
    $remarks = trim((string) ($_POST['remarks'] ?? ''));

    if ($action !== 'stock_adjustment' || $productId <= 0 || $quantity <= 0) {
        respondJson(false, 'Please enter a valid stock adjustment.');
    }
    if (!in_array($adjustment, ['stock_in', 'stock_out'], true)) {
        respondJson(false, 'Invalid stock action.');
    }

    $productStmt = $conn->prepare("SELECT id, name FROM products WHERE id = ?");
    $productStmt->bind_param('i', $productId);
    $productStmt->execute();
    $product = $productStmt->get_result()->fetch_assoc();
    $productStmt->close();
    if (!$product) respondJson(false, 'Product not found.');

    $conn->begin_transaction();
    try {
        $lockStmt = $conn->prepare("SELECT quantity FROM inventory_items WHERE product_id = ? AND branch_id = ? FOR UPDATE");
        $lockStmt->bind_param('ii', $productId, $branchId);
        $lockStmt->execute();
        $currentRow = $lockStmt->get_result()->fetch_assoc();
        $lockStmt->close();

        $currentQty = (int) ($currentRow['quantity'] ?? 0);
        if ($adjustment === 'stock_out' && $currentQty < $quantity) {
            throw new RuntimeException('Not enough stock available for this branch.');
        }

        if ($adjustment === 'stock_in') {
            $updateStmt = $conn->prepare("
                INSERT INTO inventory_items (product_id, branch_id, quantity)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE quantity = quantity + VALUES(quantity)
            ");
            $updateStmt->bind_param('iii', $productId, $branchId, $quantity);
        } else {
            $updateStmt = $conn->prepare("UPDATE inventory_items SET quantity = quantity - ? WHERE product_id = ? AND branch_id = ?");
            $updateStmt->bind_param('iii', $quantity, $productId, $branchId);
        }
        $updateStmt->execute();
        $updateStmt->close();

        $movementType = $adjustment === 'stock_in' ? 'Stock In' : 'Stock Out';
        $sourceBranchId = $adjustment === 'stock_out' ? $branchId : null;
        $destinationBranchId = $adjustment === 'stock_in' ? $branchId : null;
        $userId = (int) ($_SESSION['user_id'] ?? 0);

        $movementStmt = $conn->prepare("
            INSERT INTO stock_movements (action_type, product_id, source_branch_id, destination_branch_id, quantity, remarks, user_id, user_name)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $movementStmt->bind_param('siiiisis', $movementType, $productId, $sourceBranchId, $destinationBranchId, $quantity, $remarks, $userId, $cashierName);
        $movementStmt->execute();
        $movementStmt->close();

        $qtyStmt = $conn->prepare("SELECT COALESCE(quantity, 0) AS quantity FROM inventory_items WHERE product_id = ? AND branch_id = ?");
        $qtyStmt->bind_param('ii', $productId, $branchId);
        $qtyStmt->execute();
        $updatedQty = (int) (($qtyStmt->get_result()->fetch_assoc())['quantity'] ?? 0);
        $qtyStmt->close();

        $conn->commit();
        respondJson(true, 'Inventory updated successfully.', [
            'product' => ['id' => $productId, 'stock_quantity' => $updatedQty]
        ]);
    } catch (Throwable $e) {
        $conn->rollback();
        respondJson(false, $e->getMessage());
    }
}

$products = ($branchId > 0 && empty($errors)) ? fetchProducts($conn, $branchId) : [];
$hasBranch = $branchId > 0;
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
        <div class="p-4 flex items-center justify-between gap-4">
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
            <div class="text-sm text-gray-500"><span class="font-medium">Cashier:</span> <?php echo htmlspecialchars($cashierName); ?></div>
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
                            <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Stock</th>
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
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md mx-4">
            <div class="p-6 border-b flex items-center justify-between">
                <h3 class="text-lg font-semibold text-gray-800">Stock Management</h3>
                <button id="closeModal" class="p-1 hover:bg-gray-100 rounded-lg">
                    <svg class="w-6 h-6 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>
            <div class="p-6">
                <div id="modalProductName" class="text-sm text-gray-600 mb-4"></div>
                <p class="text-sm font-medium text-gray-700 mb-2">Current Stock</p>
                <p id="currentStock" class="text-2xl font-bold text-gray-800 mb-4"></p>
                <label class="block text-sm font-medium text-gray-700 mb-2">Quantity</label>
                <input id="stockQuantity" type="number" min="1" value="1" class="w-full px-4 py-2.5 border rounded-xl focus:outline-none focus:ring-2 focus:ring-blue-500 mb-4">
                <label class="block text-sm font-medium text-gray-700 mb-2">Reason (Optional)</label>
                <textarea id="stockReason" rows="2" class="w-full px-4 py-2.5 border rounded-xl focus:outline-none focus:ring-2 focus:ring-blue-500 resize-none mb-6"></textarea>
                <div class="flex gap-3">
                    <button id="stockInBtn" class="flex-1 py-2.5 bg-green-600 hover:bg-green-700 text-white font-semibold rounded-xl">Stock In</button>
                    <button id="stockOutBtn" class="flex-1 py-2.5 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-xl">Stock Out</button>
                </div>
            </div>
        </div>
    </div>

    <script>
        let products = <?php echo json_encode($products, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const hasBranch = <?php echo $hasBranch ? 'true' : 'false'; ?>;
        let currentProductId = null;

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
        const modalProductName = document.getElementById('modalProductName');
        const currentStock = document.getElementById('currentStock');
        const stockQuantity = document.getElementById('stockQuantity');
        const stockReason = document.getElementById('stockReason');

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

        function statusFor(product) {
            const stock = Number(product.stock_quantity || 0);
            const min = Number(product.min_stock || 0);
            if (stock === 0) return { text: 'Out of Stock', cls: 'bg-red-100 text-red-700' };
            if (min > 0 && stock < min) return { text: 'Low Stock', cls: 'bg-amber-100 text-amber-700' };
            return { text: 'In Stock', cls: 'bg-green-100 text-green-700' };
        }

        function updateStats() {
            const totals = {
                total: products.length,
                inStock: products.filter(p => Number(p.stock_quantity || 0) > 0 && Number(p.stock_quantity || 0) >= Number(p.min_stock || 0)).length,
                lowStock: products.filter(p => Number(p.stock_quantity || 0) > 0 && Number(p.min_stock || 0) > 0 && Number(p.stock_quantity || 0) < Number(p.min_stock || 0)).length,
                outOfStock: products.filter(p => Number(p.stock_quantity || 0) === 0).length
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
                const haystack = [product.name, product.category, product.brand, product.size, product.type].join(' ').toLowerCase();
                const stock = Number(product.stock_quantity || 0);
                const min = Number(product.min_stock || 0);
                const matchSearch = !search || haystack.includes(search);
                const matchCategory = category === 'all' || product.category === category;
                let matchStock = true;
                if (stockLevel === 'in-stock') matchStock = stock > 0 && stock >= min;
                if (stockLevel === 'low-stock') matchStock = stock > 0 && min > 0 && stock < min;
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
                const stock = Number(product.stock_quantity || 0);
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
                        <td class="px-6 py-4"><div class="font-bold ${stock === 0 ? 'text-red-600' : status.text === 'Low Stock' ? 'text-amber-600' : 'text-green-600'}">${stock}</div><div class="text-xs text-gray-500">Min: ${Number(product.min_stock || 0)}</div></td>
                        <td class="px-6 py-4"><span class="px-3 py-1 rounded-full text-xs font-medium ${status.cls}">${status.text}</span></td>
                        <td class="px-6 py-4"><button onclick="openStockModal(${Number(product.id)})" ${!hasBranch ? 'disabled' : ''} class="px-4 py-2 rounded-xl text-sm font-medium ${hasBranch ? 'bg-blue-600 hover:bg-blue-700 text-white' : 'bg-gray-200 text-gray-500 cursor-not-allowed'}">Manage Stock</button></td>
                    </tr>
                `;
            }).join('');
        }

        function openStockModal(productId) {
            const product = products.find(p => Number(p.id) === Number(productId));
            if (!product || !hasBranch) return;
            currentProductId = productId;
            modalProductName.textContent = product.name;
            currentStock.textContent = Number(product.stock_quantity || 0);
            stockQuantity.value = 1;
            stockReason.value = '';
            stockModal.classList.remove('hidden');
            stockModal.classList.add('flex');
        }

        function closeStockModal() {
            stockModal.classList.add('hidden');
            stockModal.classList.remove('flex');
            currentProductId = null;
        }

        async function adjustStock(type) {
            const quantity = parseInt(stockQuantity.value, 10) || 0;
            if (!currentProductId || quantity <= 0) {
                Swal.fire({ icon: 'error', title: 'Invalid Quantity', text: 'Please enter a valid quantity.', confirmButtonColor: '#2563eb' });
                return;
            }

            const formData = new FormData();
            formData.append('action', 'stock_adjustment');
            formData.append('product_id', String(currentProductId));
            formData.append('quantity', String(quantity));
            formData.append('adjustment_type', type);
            formData.append('remarks', stockReason.value.trim());

            const response = await fetch('cashierinventory.php', { method: 'POST', body: formData });
            const result = await response.json();

            if (!response.ok || !result.success) {
                throw new Error(result.message || 'Unable to update stock.');
            }

            const product = products.find(p => Number(p.id) === Number(result.product.id));
            if (product) product.stock_quantity = Number(result.product.stock_quantity || 0);

            closeStockModal();
            renderTable();
            await Swal.fire({
                icon: 'success',
                title: type === 'stock_in' ? 'Stock Added' : 'Stock Removed',
                text: result.message,
                confirmButtonColor: '#2563eb'
            });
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
        document.getElementById('stockInBtn').addEventListener('click', async () => {
            try { await adjustStock('stock_in'); } catch (error) { Swal.fire({ icon: 'error', title: 'Update Failed', text: error.message, confirmButtonColor: '#2563eb' }); }
        });
        document.getElementById('stockOutBtn').addEventListener('click', async () => {
            try { await adjustStock('stock_out'); } catch (error) { Swal.fire({ icon: 'error', title: 'Update Failed', text: error.message, confirmButtonColor: '#2563eb' }); }
        });

        populateCategories();
        renderTable();
    </script>
</body>
</html>
