<?php
session_start();

// Check if user is logged in and is admin
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['user_role'] !== 'admin') {
    header('Location: ../index.php');
    exit();
}

require_once '../config/connect.php';
require_once '../config/auth.php';

$message = $_SESSION['message'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['message'], $_SESSION['error']);

function tableExists($conn, $table) {
    $result = $conn->query("SHOW TABLES LIKE '$table'");
    return $result && $result->num_rows > 0;
}

function columnExists($conn, $table, $column) {
    $stmt = $conn->prepare("SELECT COUNT(*) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    if (!$stmt) {
        return false;
    }

    $stmt->bind_param('ss', $table, $column);
    $stmt->execute();
    $result = $stmt->get_result();
    $count = $result ? (int) ($result->fetch_assoc()['c'] ?? 0) : 0;
    $stmt->close();

    return $count > 0;
}

function ensureDiscountsTable($conn) {
    $sql = "CREATE TABLE IF NOT EXISTS discounts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        discount_name VARCHAR(150) NOT NULL,
        discount_type ENUM('percentage', 'fixed') NOT NULL DEFAULT 'percentage',
        discount_value DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        description TEXT DEFAULT NULL,
        requires_id TINYINT(1) NOT NULL DEFAULT 0,
        id_type_required VARCHAR(100) DEFAULT 'None',
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_by INT DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

    if (!$conn->query($sql)) {
        return false;
    }

    $alterStatements = [
        'requires_id' => "ALTER TABLE discounts ADD COLUMN requires_id TINYINT(1) NOT NULL DEFAULT 0 AFTER description",
        'id_type_required' => "ALTER TABLE discounts ADD COLUMN id_type_required VARCHAR(100) DEFAULT 'None' AFTER requires_id",
        'is_active' => "ALTER TABLE discounts ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER id_type_required",
        'created_by' => "ALTER TABLE discounts ADD COLUMN created_by INT DEFAULT NULL AFTER is_active",
        'created_at' => "ALTER TABLE discounts ADD COLUMN created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER created_by",
        'updated_at' => "ALTER TABLE discounts ADD COLUMN updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at",
    ];

    foreach ($alterStatements as $column => $statement) {
        if (!columnExists($conn, 'discounts', $column) && !$conn->query($statement)) {
            return false;
        }
    }

    return true;
}

if (!ensureDiscountsTable($conn)) {
    $error = 'Unable to prepare discounts table: ' . $conn->error;
}

// Pagination
$itemsPerPage = isset($_POST['per_page']) ? (int)$_POST['per_page'] : (isset($_GET['per_page']) ? (int)$_GET['per_page'] : 10);
if ($itemsPerPage < 1 || $itemsPerPage > 100) $itemsPerPage = 10;
$currentPage = isset($_POST['page']) ? (int)$_POST['page'] : (isset($_GET['page']) ? (int)$_GET['page'] : 1);
if ($currentPage < 1) $currentPage = 1;
$offset = ($currentPage - 1) * $itemsPerPage;

// Handle Add Discount
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add') {
    $discount_name = trim($_POST['discount_name'] ?? '');
    $discount_type = $_POST['discount_type'] ?? 'percentage';
    $discount_value = floatval($_POST['discount_value'] ?? 0);
    $description = trim($_POST['description'] ?? '');
    $requires_id = isset($_POST['requires_id']) ? 1 : 0;
    $id_type_required = !empty($_POST['id_type_required']) ? $_POST['id_type_required'] : 'None';

    if (!empty($discount_name) && $discount_value > 0) {
        $stmt = $conn->prepare("INSERT INTO discounts (discount_name, discount_type, discount_value, description, requires_id, id_type_required, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $created_by = $_SESSION['user_id'] ?? 0;
        if ($stmt) {
            $stmt->bind_param("ssdsisi", $discount_name, $discount_type, $discount_value, $description, $requires_id, $id_type_required, $created_by);

            if ($stmt->execute()) {
                $_SESSION['message'] = 'Discount created successfully!';
            } else {
                $_SESSION['error'] = 'Error creating discount: ' . $stmt->error;
            }
            $stmt->close();
        } else {
            $_SESSION['error'] = 'Error preparing discount insert: ' . $conn->error;
        }
    } else {
        $_SESSION['error'] = 'Please fill in all required fields.';
    }
    $redirectPage = isset($_POST['page']) ? (int)$_POST['page'] : $currentPage;
    $redirectPerPage = isset($_POST['per_page']) ? (int)$_POST['per_page'] : $itemsPerPage;
    header('Location: discount.php?page=' . $redirectPage . '&per_page=' . $redirectPerPage);
    exit;
}

// Handle Edit Discount
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit') {
    $id = intval($_POST['discount_id'] ?? 0);
    $discount_name = trim($_POST['discount_name'] ?? '');
    $discount_type = $_POST['discount_type'] ?? 'percentage';
    $discount_value = floatval($_POST['discount_value'] ?? 0);
    $description = trim($_POST['description'] ?? '');
    $requires_id = isset($_POST['requires_id']) ? 1 : 0;
    $id_type_required = !empty($_POST['id_type_required']) ? $_POST['id_type_required'] : 'None';
    $is_active = isset($_POST['is_active']) ? 1 : 0;
    
    if ($id > 0 && !empty($discount_name) && $discount_value > 0) {
        $stmt = $conn->prepare("UPDATE discounts SET discount_name = ?, discount_type = ?, discount_value = ?, description = ?, requires_id = ?, id_type_required = ?, is_active = ? WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param("ssdsisii", $discount_name, $discount_type, $discount_value, $description, $requires_id, $id_type_required, $is_active, $id);

            if ($stmt->execute()) {
                $_SESSION['message'] = 'Discount updated successfully!';
            } else {
                $_SESSION['error'] = 'Error updating discount: ' . $stmt->error;
            }
            $stmt->close();
        } else {
            $_SESSION['error'] = 'Error preparing discount update: ' . $conn->error;
        }
    } else {
        $_SESSION['error'] = 'Please fill in all required fields.';
    }
    $redirectPage = isset($_POST['page']) ? (int)$_POST['page'] : $currentPage;
    $redirectPerPage = isset($_POST['per_page']) ? (int)$_POST['per_page'] : $itemsPerPage;
    header('Location: discount.php?page=' . $redirectPage . '&per_page=' . $redirectPerPage);
    exit;
}

// Handle Delete Discount
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete') {
    $id = intval($_POST['discount_id'] ?? 0);
    
    if ($id > 0) {
        $stmt = $conn->prepare("DELETE FROM discounts WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param("i", $id);

            if ($stmt->execute()) {
                $_SESSION['message'] = 'Discount deleted successfully!';
            } else {
                $_SESSION['error'] = 'Error deleting discount: ' . $stmt->error;
            }
            $stmt->close();
        } else {
            $_SESSION['error'] = 'Error preparing discount delete: ' . $conn->error;
        }
    }
    $redirectPage = isset($_POST['page']) ? (int)$_POST['page'] : $currentPage;
    $redirectPerPage = isset($_POST['per_page']) ? (int)$_POST['per_page'] : $itemsPerPage;
    header('Location: discount.php?page=' . $redirectPage . '&per_page=' . $redirectPerPage);
    exit;
}

// Get discount to edit (for modal - passed via JS now)
$edit_discount = null;

// Fetch all discounts with pagination - must happen AFTER all POST operations
$discounts = [];
$totalDiscounts = 0;

// Get total count
$countResult = $conn->query("SELECT COUNT(*) as total FROM discounts");
if ($countResult) {
    $totalDiscounts = $countResult->fetch_assoc()['total'];
}

// Calculate total pages
$totalPages = ceil($totalDiscounts / $itemsPerPage);
if ($currentPage > $totalPages && $totalPages > 0) {
    $currentPage = $totalPages;
    $offset = ($currentPage - 1) * $itemsPerPage;
}

// Get paginated discounts
$result = $conn->query("SELECT * FROM discounts ORDER BY created_at DESC LIMIT $itemsPerPage OFFSET $offset");
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $discounts[] = $row;
    }
} else {
    $error = 'Error fetching discounts: ' . $conn->error;
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tin&mig - Discount Management</title>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>🔥</text></svg>">
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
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
        * { font-family: 'Poppins', sans-serif; }
        .sidebar-link:hover { background-color: rgba(24, 119, 242, 0.1); }
        .sidebar-link.active { background-color: #1877f2; color: white; }
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .fade-in { animation: fadeIn 0.5s ease-out forwards; }
    </style>
</head>
<body class="bg-gray-50">
    <div id="sidebarOverlay" class="fixed inset-0 bg-black/50 z-40 hidden lg:hidden"></div>
    
    <div class="flex h-screen overflow-hidden">
        <?php include '../includes/sidebar.php'; ?>

        <div class="flex-1 flex flex-col overflow-hidden">
            <!-- Top Navbar -->
            <header class="bg-white shadow-sm px-4 lg:px-6 py-3 lg:py-4 flex items-center justify-between gap-4">
                <div class="flex items-center flex-1 min-w-0">
                    <button id="sidebarToggle" class="lg:hidden p-2 rounded-lg hover:bg-gray-100 mr-3 flex-shrink-0">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path>
                        </svg>
                    </button>
                    <h1 class="text-xl font-bold text-gray-800">Discounts</h1>
                </div>
                <div class="flex items-center space-x-2 lg:space-x-4 flex-shrink-0">
                    <div class="relative">
                        <button onclick="toggleUserMenu()" class="flex items-center space-x-2 lg:space-x-3 p-2 rounded-lg hover:bg-gray-100 transition-colors">
                            <div class="w-9 h-9 lg:w-10 lg:h-10 bg-primary rounded-full flex items-center justify-center text-white font-semibold text-sm lg:text-base flex-shrink-0">
                                <?php echo strtoupper(substr($_SESSION['user_name'] ?? ($_SESSION['user_first_name'] ?? 'U'), 0, 1)); ?>
                            </div>
                            <span class="text-sm font-medium text-gray-700 hidden lg:block"><?php echo $_SESSION['user_name'] ?? ($_SESSION['user_first_name'] ?? 'User'); ?></span>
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

            <!-- Main Content -->
            <main class="flex-1 overflow-y-auto p-6 bg-gray-50">
                <!-- Discount List -->
                    <div class="bg-white rounded-2xl p-6 shadow-sm fade-in">
                            <div class="flex items-center justify-between mb-4">
                                <h3 class="text-lg font-semibold text-gray-800 flex items-center">
                                    <svg class="w-5 h-5 mr-2 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h2m-7 4h14M5 12a2 2 0 110-4h14a2 2 0 110 4M5 12v7a2 2 0 002 2h10a2 2 0 002-2v-7"></path>
                                    </svg>
                                    Available Discounts
                                </h3>
                                <div class="flex items-center gap-3">
                                    <span class="text-sm text-gray-500"><?php echo $totalDiscounts; ?> total</span>
                                    <select onchange="window.location.href='?per_page='+this.value+'&page=1'" class="px-3 py-1.5 bg-gray-100 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-primary/30">
                                        <option value="10" <?php echo $itemsPerPage == 10 ? 'selected' : ''; ?>>10 per page</option>
                                        <option value="25" <?php echo $itemsPerPage == 25 ? 'selected' : ''; ?>>25 per page</option>
                                        <option value="50" <?php echo $itemsPerPage == 50 ? 'selected' : ''; ?>>50 per page</option>
                                        <option value="100" <?php echo $itemsPerPage == 100 ? 'selected' : ''; ?>>100 per page</option>
                                    </select>
                                    <button onclick="openDiscountModal()" class="bg-primary hover:bg-primaryHover text-white px-4 py-2 rounded-xl text-sm font-medium transition-all flex items-center gap-2">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path>
                                        </svg>
                                        Create Discount
                                    </button>
                                </div>
                            </div>

                            <div class="overflow-x-auto">
                                <table class="w-full">
                                    <thead>
                                        <tr class="bg-gray-50">
                                            <th class="px-4 py-3 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider rounded-l-xl">Name</th>
                                            <th class="px-4 py-3 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Type</th>
                                            <th class="px-4 py-3 text-right text-xs font-semibold text-gray-600 uppercase tracking-wider">Value</th>
                                            <th class="px-4 py-3 text-center text-xs font-semibold text-gray-600 uppercase tracking-wider">ID Required</th>
                                            <th class="px-4 py-3 text-center text-xs font-semibold text-gray-600 uppercase tracking-wider">Status</th>
                                            <th class="px-4 py-3 text-center text-xs font-semibold text-gray-600 uppercase tracking-wider rounded-r-xl">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100">
                                        <?php if (empty($discounts)): ?>
                                        <tr>
                                            <td colspan="6" class="px-4 py-8 text-center text-gray-500">
                                                <svg class="w-12 h-12 mx-auto mb-3 text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                                                </svg>
                                                <p>No discounts created yet</p>
                                            </td>
                                        </tr>
                                        <?php else: ?>
                                            <?php foreach ($discounts as $discount): ?>
                                            <tr class="hover:bg-gray-50 transition-colors">
                                                <td class="px-4 py-3">
                                                    <div class="text-sm font-medium text-gray-800"><?php echo htmlspecialchars($discount['discount_name']); ?></div>
                                                    <?php if ($discount['description']): ?>
                                                    <div class="text-xs text-gray-500"><?php echo htmlspecialchars($discount['description']); ?></div>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="px-4 py-3">
                                                    <span class="px-2 py-1 text-xs font-medium rounded-full <?php echo $discount['discount_type'] == 'percentage' ? 'bg-purple-100 text-purple-700' : 'bg-blue-100 text-blue-700'; ?>">
                                                        <?php echo $discount['discount_type'] == 'percentage' ? 'Percentage' : 'Fixed Amount'; ?>
                                                    </span>
                                                </td>
                                                <td class="px-4 py-3 text-sm text-gray-800 font-semibold text-right">
                                                    <?php echo $discount['discount_type'] == 'percentage' ? $discount['discount_value'] . '%' : '₱' . number_format($discount['discount_value'], 2); ?>
                                                </td>
                                                <td class="px-4 py-3 text-center">
                                                    <?php if (intval($discount['requires_id']) === 1): ?>
                                                        <span class="px-2 py-1 text-xs font-medium rounded-full bg-orange-100 text-orange-700">
                                                            <?php 
                                                            $idType = $discount['id_type_required'] ?? '';
                                                            echo htmlspecialchars(!empty($idType) ? $idType : 'None'); 
                                                            ?>
                                                        </span>
                                                    <?php else: ?>
                                                        <span class="text-gray-400 text-sm">-</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="px-4 py-3 text-center">
                                                    <span class="px-2 py-1 text-xs font-medium rounded-full <?php echo $discount['is_active'] ? 'bg-green-100 text-green-700' : 'bg-red-100 text-red-700'; ?>">
                                                        <?php echo $discount['is_active'] ? 'Active' : 'Inactive'; ?>
                                                    </span>
                                                </td>
                                                <td class="px-4 py-3 text-center">
                                                    <div class="flex items-center justify-center gap-2">
                                                        <button onclick='openEditModal(<?php echo json_encode($discount); ?>)' 
                                                            class="p-2 text-blue-600 hover:bg-blue-50 rounded-lg transition-colors" title="Edit">
                                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path>
                                                            </svg>
                                                        </button>
                                                        <button onclick="deleteDiscount(<?php echo $discount['id']; ?>)" class="p-2 text-red-600 hover:bg-red-50 rounded-lg transition-colors" title="Delete">
                                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path>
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

                            <!-- Pagination -->
                            <div class="p-4 border-t border-gray-100 flex flex-col sm:flex-row items-center justify-between gap-4">
                                <div class="text-sm text-gray-600">
                                    Showing <?php echo min($currentPage * $itemsPerPage, $totalDiscounts); ?> of <?php echo $totalDiscounts; ?> entries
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
                    </div>
            </main>
        </div>
    </div>

    <!-- Create/Edit Discount Modal -->
    <div id="discountModal" class="fixed inset-0 bg-black/50 z-50 hidden flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl w-full max-w-2xl max-h-[95vh] overflow-y-auto shadow-xl">
            <div class="p-6">
                <div class="flex items-center justify-between mb-4">
                    <h3 class="text-lg font-semibold text-gray-800 flex items-center" id="modalTitle">
                        <svg class="w-5 h-5 mr-2 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v13m0-13V6a2 2 0 112 2h-2zm0 0V5.5A2.5 2.5 0 109.5 8H12zm-7 4h14M5 12a2 2 0 110-4h14a2 2 0 110 4M5 12v7a2 2 0 002 2h10a2 2 0 002-2v-7"></path>
                        </svg>
                        Create Discount
                    </h3>
                    <button onclick="closeDiscountModal()" class="p-2 hover:bg-gray-100 rounded-lg transition-colors">
                        <svg class="w-5 h-5 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                        </svg>
                    </button>
                </div>
                
                <form method="POST" class="space-y-4" id="discountForm" action="">
                    <input type="hidden" name="page" value="<?php echo $currentPage; ?>">
                    <input type="hidden" name="per_page" value="<?php echo $itemsPerPage; ?>">
                    <input type="hidden" name="action" id="formAction" value="add">
                    <input type="hidden" name="discount_id" id="discountId" value="">

                    <!-- Discount Name -->
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Discount Name <span class="text-red-500">*</span></label>
                        <input type="text" name="discount_name" id="discountName" required
                            placeholder="e.g., Senior Citizen Discount" 
                            class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 focus:border-primary focus:bg-white transition-all">
                    </div>

                    <!-- Discount Type -->
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Discount Type <span class="text-red-500">*</span></label>
                        <select name="discount_type" id="discountType" required
                            class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 focus:border-primary focus:bg-white transition-all"
                            onchange="updateModalValuePlaceholder(this.value)">
                            <option value="percentage">Percentage (%)</option>
                            <option value="fixed">Fixed Amount (₱)</option>
                        </select>
                    </div>

                    <!-- Discount Value -->
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Discount Value <span class="text-red-500">*</span></label>
                        <div class="relative">
                            <span class="absolute left-3 top-2.5 text-gray-500" id="modalValuePrefix">%</span>
                            <input type="number" name="discount_value" id="discountValue" step="0.01" min="0" required
                                placeholder="e.g., 20" 
                                class="w-full pl-8 pr-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 focus:border-primary focus:bg-white transition-all">
                        </div>
                    </div>

                    <!-- Description -->
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Description</label>
                        <textarea name="description" id="discountDescription" rows="2"
                            placeholder="Optional description..."
                            class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 focus:border-primary focus:bg-white transition-all resize-none"></textarea>
                    </div>

                    <!-- Requires ID -->
                    <div class="flex items-center gap-2">
                        <input type="checkbox" name="requires_id" id="modalRequiresId" 
                            class="w-4 h-4 text-primary rounded border-gray-300 focus:ring-primary">
                        <label for="modalRequiresId" class="text-sm text-gray-700">Requires ID Verification</label>
                    </div>

                    <!-- ID Type Required -->
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">ID Type Required</label>
                        <select name="id_type_required" id="modalIdTypeRequired"
                            class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 focus:border-primary focus:bg-white transition-all">
                            <option value="None">None</option>
                            <option value="PWD">PWD ID</option>
                            <option value="Senior">Senior Citizen ID</option>
                            <option value="Any">Any Valid ID</option>
                        </select>
                    </div>

                    <!-- Active Status (only for edit) -->
                    <div class="flex items-center gap-2 hidden" id="activeStatusContainer">
                        <input type="checkbox" name="is_active" id="modalIsActive" 
                            class="w-4 h-4 text-primary rounded border-gray-300 focus:ring-primary">
                        <label for="modalIsActive" class="text-sm text-gray-700">Active</label>
                    </div>

                    <!-- Submit Buttons -->
                    <div class="flex gap-2 pt-2">
                        <button type="submit" 
                            class="flex-1 bg-primary hover:bg-primaryHover text-white font-medium py-3 rounded-xl transition-all duration-200 flex items-center justify-center">
                            <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span id="submitButtonText">Create Discount</span>
                        </button>
                        <button type="button" onclick="closeDiscountModal()" class="px-4 py-3 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-xl transition-all">
                            Cancel
                        </button>
                    </div>
                </form>
            </div>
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

        // Update value placeholder based on discount type
        function updateValuePlaceholder(type) {
            const prefix = document.getElementById('valuePrefix');
            if (prefix) prefix.textContent = type === 'fixed' ? '₱' : '%';
        }

        // Modal functions
        function openDiscountModal() {
            const urlParams = new URLSearchParams(window.location.search);
            const page = urlParams.get('page') || '1';
            const perPage = urlParams.get('per_page') || '10';
            document.getElementById('discountForm').action = `discount.php?page=${page}&per_page=${perPage}`;
            document.getElementById('formAction').value = 'add';
            document.getElementById('discountId').value = '';
            document.getElementById('modalTitle').innerHTML = `
                <svg class="w-5 h-5 mr-2 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v13m0-13V6a2 2 0 112 2h-2zm0 0V5.5A2.5 2.5 0 109.5 8H12zm-7 4h14M5 12a2 2 0 110-4h14a2 2 0 110 4M5 12v7a2 2 0 002 2h10a2 2 0 002-2v-7"></path>
                </svg>
                Create Discount
            `;
            document.getElementById('submitButtonText').textContent = 'Create Discount';
            document.getElementById('activeStatusContainer').classList.add('hidden');
            document.getElementById('modalValuePrefix').textContent = '%';
            document.getElementById('discountModal').classList.remove('hidden');
        }

        function openEditModal(discount) {
            const urlParams = new URLSearchParams(window.location.search);
            const page = urlParams.get('page') || '1';
            const perPage = urlParams.get('per_page') || '10';
            document.getElementById('discountForm').action = `discount.php?page=${page}&per_page=${perPage}`;
            // Populate form for edit
            document.getElementById('formAction').value = 'edit';
            document.getElementById('discountId').value = discount.id;
            document.getElementById('discountName').value = discount.discount_name;
            document.getElementById('discountType').value = discount.discount_type;
            document.getElementById('discountValue').value = discount.discount_value;
            document.getElementById('discountDescription').value = discount.description || '';
            document.getElementById('modalRequiresId').checked = discount.requires_id == 1;
            document.getElementById('modalIdTypeRequired').value = discount.id_type_required || 'None';
            document.getElementById('modalIsActive').checked = discount.is_active == 1;
            
            document.getElementById('modalTitle').innerHTML = `
                <svg class="w-5 h-5 mr-2 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path>
                </svg>
                Edit Discount
            `;
            document.getElementById('submitButtonText').textContent = 'Update Discount';
            document.getElementById('activeStatusContainer').classList.remove('hidden');
            updateModalValuePlaceholder(discount.discount_type);
            document.getElementById('discountModal').classList.remove('hidden');
        }

        function closeDiscountModal() {
            document.getElementById('discountModal').classList.add('hidden');
        }

        function updateModalValuePlaceholder(type) {
            const prefix = document.getElementById('modalValuePrefix');
            if (prefix) {
                prefix.textContent = type === 'fixed' ? '₱' : '%';
            }
        }

        // Close modal when clicking outside
        const modal = document.getElementById('discountModal');
        if (modal) {
            modal.addEventListener('click', (e) => {
                if (e.target === modal) {
                    closeDiscountModal();
                }
            });
        }

        // Close modal with Escape key
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && modal && !modal.classList.contains('hidden')) {
                closeDiscountModal();
            }
        });

        // SweetAlert for messages
        <?php if ($message): ?>
        Swal.fire({
            icon: 'success',
            title: '<?php echo htmlspecialchars($message); ?>',
            toast: true,
            position: 'top-end',
            showConfirmButton: false,
            timer: 3000,
            timerProgressBar: true
        });
        <?php endif; ?>

        <?php if ($error): ?>
        Swal.fire({
            icon: 'error',
            title: '<?php echo htmlspecialchars($error); ?>',
            toast: true,
            position: 'top-end',
            showConfirmButton: false,
            timer: 3000,
            timerProgressBar: true
        });
        <?php endif; ?>

        // Delete confirmation with SweetAlert
        function deleteDiscount(id) {
            Swal.fire({
                title: 'Delete Discount?',
                text: 'This action cannot be undone.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#dc2626',
                cancelButtonColor: '#6b7280',
                confirmButtonText: 'Delete',
                cancelButtonText: 'Cancel'
            }).then((result) => {
                if (result.isConfirmed) {
                    const form = document.createElement('form');
                    form.method = 'POST';
                    const urlParams = new URLSearchParams(window.location.search);
                    const page = urlParams.get('page') || '1';
                    const perPage = urlParams.get('per_page') || '10';
                    form.action = `discount.php?page=${page}&per_page=${perPage}`;
                    form.innerHTML = `
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="discount_id" value="${id}">
                    `;
                    document.body.appendChild(form);
                    form.submit();
                }
            });
        }
    </script>
</body>
</html>