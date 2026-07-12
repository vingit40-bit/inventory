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
$currentUserId = (int) ($_SESSION['user_id'] ?? 0);
$errors = [];

function respondJson($success, $message, $extra = [])
{
    header('Content-Type: application/json');
    echo json_encode(array_merge(['success' => $success, 'message' => $message], $extra));
    exit();
}

function tableExists($conn, $table)
{
    $safeTable = $conn->real_escape_string($table);
    $result = $conn->query("SHOW TABLES LIKE '{$safeTable}'");
    return $result && $result->num_rows > 0;
}

function ensureTransactionsUpdatedAtColumn($conn)
{
    $result = $conn->query("SHOW COLUMNS FROM transactions LIKE 'updated_at'");
    if ($result && $result->num_rows > 0) {
        return true;
    }

    return $conn->query("ALTER TABLE transactions ADD COLUMN updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at") === true;
}

function parsePaymentDetails($raw)
{
    $details = json_decode((string) $raw, true);
    return is_array($details) ? $details : [];
}

function getCreditSummaryRow($row)
{
    $details = parsePaymentDetails($row['payment_details'] ?? '');
    $totalAmount = (float) ($row['total_amount'] ?? 0);
    $downpayment = isset($details['downpayment']) ? (float) $details['downpayment'] : 0.0;
    $remaining = isset($details['remaining_balance']) ? (float) $details['remaining_balance'] : max(0, $totalAmount - $downpayment);
    $creditCustomer = trim((string) ($details['customer_name'] ?? ''));
    $displayCustomer = trim((string) ($row['linked_customer_name'] ?? ''));

    if ($creditCustomer !== '') {
        $displayCustomer = $creditCustomer;
    }
    if ($displayCustomer === '') {
        $displayCustomer = 'Walk-in Customer';
    }

    $status = 'settled';
    if ($remaining > 0.009) {
        $status = $downpayment > 0 ? 'partial' : 'unpaid';
    }

    return [
        'id' => (int) ($row['id'] ?? 0),
        'transaction_id' => (string) ($row['transaction_id'] ?? ''),
        'customer_name' => $displayCustomer,
        'original_customer_name' => (string) ($row['linked_customer_name'] ?? ''),
        'customer_phone' => trim((string) ($row['linked_customer_phone'] ?? '')),
        'delivery_address' => trim((string) ($row['linked_customer_address'] ?? '')),
        'total_amount' => $totalAmount,
        'downpayment' => $downpayment,
        'remaining_balance' => $remaining,
        'notes' => trim((string) ($details['notes'] ?? '')),
        'payment_type' => (string) ($row['payment_type'] ?? ''),
        'created_at' => (string) ($row['created_at'] ?? ''),
        'branch_name' => (string) ($row['branch_name'] ?? ''),
        'status' => $status,
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'record_credit_payment') {
    try {
        if (!tableExists($conn, 'transactions')) {
            respondJson(false, 'Transactions table was not found.');
        }

        if (!ensureTransactionsUpdatedAtColumn($conn)) {
            respondJson(false, 'Unable to prepare credit payment tracking column.');
        }

        $transactionDbId = (int) ($_POST['transaction_db_id'] ?? 0);
        $paymentAmount = (float) ($_POST['payment_amount'] ?? 0);
        $paymentNote = trim((string) ($_POST['payment_note'] ?? ''));

        if ($branchId <= 0) {
            respondJson(false, 'This cashier account has no assigned branch.');
        }
        if ($transactionDbId <= 0 || $paymentAmount <= 0) {
            respondJson(false, 'Enter a valid payment amount.');
        }

        $stmt = $conn->prepare("
            SELECT
                t.*,
                b.branch_name,
                c.name AS linked_customer_name,
                c.phone AS linked_customer_phone,
                c.address AS linked_customer_address
            FROM transactions t
            LEFT JOIN branches b ON b.id = t.branch_id
            LEFT JOIN customers c ON c.id = t.customer_id
            WHERE t.id = ? AND t.payment_type = 'credit' AND t.branch_id = ?
            LIMIT 1
        ");
        if (!$stmt) {
            respondJson(false, 'Unable to prepare credit transaction lookup.');
        }

        $stmt->bind_param('ii', $transactionDbId, $branchId);
        $stmt->execute();
        $transaction = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$transaction) {
            respondJson(false, 'Credit transaction not found for this branch.');
        }

        $details = parsePaymentDetails($transaction['payment_details'] ?? '');
        $currentDownpayment = isset($details['downpayment']) ? (float) $details['downpayment'] : 0.0;
        $currentRemaining = isset($details['remaining_balance']) ? (float) $details['remaining_balance'] : max(0, (float) $transaction['total_amount'] - $currentDownpayment);

        if ($currentRemaining <= 0.009) {
            respondJson(false, 'This credit transaction is already fully paid.');
        }
        if ($paymentAmount - $currentRemaining > 0.009) {
            respondJson(false, 'Payment amount cannot exceed the remaining balance.');
        }

        $details['downpayment'] = round($currentDownpayment + $paymentAmount, 2);
        $details['remaining_balance'] = round(max(0, $currentRemaining - $paymentAmount), 2);

        $existingNotes = trim((string) ($details['notes'] ?? ''));
        $noteParts = [];
        if ($existingNotes !== '') {
            $noteParts[] = $existingNotes;
        }
        $receiptNote = 'Payment ' . number_format($paymentAmount, 2) . ' on ' . date('Y-m-d H:i');
        if ($paymentNote !== '') {
            $receiptNote .= ' - ' . $paymentNote;
        }
        $noteParts[] = $receiptNote;
        $details['notes'] = implode(' | ', $noteParts);

        $updatedJson = json_encode($details);
        $updateStmt = $conn->prepare("UPDATE transactions SET payment_details = ?, updated_at = NOW() WHERE id = ? LIMIT 1");
        if (!$updateStmt) {
            respondJson(false, 'Unable to prepare credit update.');
        }

        $updateStmt->bind_param('si', $updatedJson, $transactionDbId);
        if (!$updateStmt->execute()) {
            $updateStmt->close();
            respondJson(false, 'Unable to update the credit record.');
        }
        $updateStmt->close();

        respondJson(true, 'Credit payment recorded successfully.', [
            'remaining_balance' => $details['remaining_balance'],
            'downpayment' => $details['downpayment'],
        ]);
    } catch (Throwable $exception) {
        respondJson(false, 'Error recording credit payment: ' . $exception->getMessage());
    }
}

$credits = [];
$summary = [
    'total_accounts' => 0,
    'total_receivable' => 0.0,
    'total_credit_sales' => 0.0,
    'settled_accounts' => 0,
];

if ($branchId <= 0) {
    $errors[] = 'This cashier account has no assigned branch.';
} elseif (!tableExists($conn, 'transactions')) {
    $errors[] = 'Transactions table was not found.';
} else {
    $stmt = $conn->prepare("
        SELECT
            t.*,
            b.branch_name,
            c.name AS linked_customer_name,
            c.phone AS linked_customer_phone,
            c.address AS linked_customer_address
        FROM transactions t
        LEFT JOIN branches b ON b.id = t.branch_id
        LEFT JOIN customers c ON c.id = t.customer_id
        WHERE t.payment_type = 'credit' AND t.branch_id = ?
        ORDER BY t.created_at DESC
    ");

    if (!$stmt) {
        $errors[] = 'Unable to load credit transactions.';
    } else {
        $stmt->bind_param('i', $branchId);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $credit = getCreditSummaryRow($row);
            $credits[] = $credit;
            $summary['total_accounts']++;
            $summary['total_receivable'] += $credit['remaining_balance'];
            $summary['total_credit_sales'] += $credit['total_amount'];
            if ($credit['status'] === 'settled') {
                $summary['settled_accounts']++;
            }
        }

        $stmt->close();
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tin&mig - Credits</title>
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
                            500: '#2563eb',
                            600: '#1d4ed8',
                            700: '#1e40af',
                        }
                    }
                }
            }
        };
    </script>
    <style>
        * { font-family: 'Poppins', sans-serif; }
        .sidebar { transform: translateX(-100%); transition: transform .3s ease-in-out; }
        .sidebar.open { transform: translateX(0); }
        .sidebar-overlay { opacity: 0; visibility: hidden; transition: opacity .3s ease-in-out, visibility .3s ease-in-out; }
        .sidebar-overlay.open { opacity: 1; visibility: visible; }
    </style>
</head>
<body class="bg-slate-50">
    <div id="sidebarOverlay" class="sidebar-overlay fixed inset-0 bg-black/50 z-40"></div>

    <?php $cashierNavActive = 'credits'; include '../includes/cashiersidebar.php'; ?>

    <div class="min-h-screen">
        <div class="bg-white border-b shadow-sm">
            <div class="p-4 lg:px-6 flex items-center justify-between gap-4">
                <div class="flex items-center gap-3">
                    <button id="menuToggle" class="p-2 hover:bg-gray-100 rounded-lg">
                        <svg class="w-6 h-6 text-gray-700" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path></svg>
                    </button>
                    <img src="../assets/logo/logo.png" alt="Tin&mig Logo" class="h-10 w-auto">
                    <div>
                        <h1 class="text-xl font-bold text-gray-800">Credits / Utang</h1>
                        <p class="text-xs text-gray-500">Branch: <?php echo htmlspecialchars($branchName !== '' ? $branchName : 'Not Assigned'); ?></p>
                    </div>
                </div>
                <div class="text-sm text-gray-500 hidden sm:block"><span class="font-medium">Cashier:</span> <?php echo htmlspecialchars($cashierName); ?></div>
            </div>
        </div>

        <div class="p-4 lg:p-6">
            <?php if (!empty($errors)): ?>
                <div class="mb-6 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                    <?php echo htmlspecialchars(implode(' ', $errors)); ?>
                </div>
            <?php endif; ?>

            <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-4 mb-6">
                <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-sm">
                    <p class="text-xs text-gray-500">Credit Accounts</p>
                    <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo number_format($summary['total_accounts']); ?></p>
                </div>
                <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-sm">
                    <p class="text-xs text-gray-500">Total Receivable</p>
                    <p class="text-2xl font-bold text-amber-600 mt-1">PHP <?php echo number_format($summary['total_receivable'], 2); ?></p>
                </div>
                <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-sm">
                    <p class="text-xs text-gray-500">Total Credit Sales</p>
                    <p class="text-2xl font-bold text-blue-600 mt-1">PHP <?php echo number_format($summary['total_credit_sales'], 2); ?></p>
                </div>
                <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-sm">
                    <p class="text-xs text-gray-500">Settled Accounts</p>
                    <p class="text-2xl font-bold text-emerald-600 mt-1"><?php echo number_format($summary['settled_accounts']); ?></p>
                </div>
            </div>

            <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
                <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between gap-3">
                    <div>
                        <h2 class="text-lg font-semibold text-gray-800">Credit Ledger</h2>
                        <p class="text-sm text-gray-500">All credit or utang transactions recorded by this branch.</p>
                    </div>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full min-w-[1100px]">
                        <thead class="bg-slate-50 border-b border-slate-200">
                            <tr>
                                <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Transaction</th>
                                <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Customer</th>
                                <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Phone</th>
                                <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Address</th>
                                <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Original Amount</th>
                                <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Paid</th>
                                <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Remaining</th>
                                <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Status</th>
                                <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Date</th>
                                <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php if (empty($credits)): ?>
                                <tr>
                                    <td colspan="10" class="px-6 py-12 text-center text-sm text-gray-500">No credit transactions found for this branch yet.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($credits as $credit): ?>
                                    <?php
                                        $statusClasses = [
                                            'unpaid' => 'bg-red-100 text-red-700',
                                            'partial' => 'bg-amber-100 text-amber-700',
                                            'settled' => 'bg-emerald-100 text-emerald-700',
                                        ];
                                        $statusLabels = [
                                            'unpaid' => 'Unpaid',
                                            'partial' => 'Partially Paid',
                                            'settled' => 'Settled',
                                        ];
                                    ?>
                                    <tr class="hover:bg-slate-50 transition-colors">
                                        <td class="px-6 py-4">
                                            <p class="font-semibold text-primary-600"><?php echo htmlspecialchars($credit['transaction_id']); ?></p>
                                            <p class="text-xs text-gray-500"><?php echo htmlspecialchars($credit['branch_name'] !== '' ? $credit['branch_name'] : ($branchName !== '' ? $branchName : 'No Branch')); ?></p>
                                        </td>
                                        <td class="px-6 py-4">
                                            <p class="text-sm font-medium text-gray-800"><?php echo htmlspecialchars($credit['customer_name']); ?></p>
                                            <p class="text-xs text-gray-500"><?php echo $credit['notes'] !== '' ? htmlspecialchars($credit['notes']) : 'No notes'; ?></p>
                                        </td>
                                        <td class="px-6 py-4 text-sm text-gray-600"><?php echo htmlspecialchars($credit['customer_phone'] !== '' ? $credit['customer_phone'] : 'No phone'); ?></td>
                                        <td class="px-6 py-4 text-sm text-gray-600 max-w-xs">
                                            <span class="block truncate" title="<?php echo htmlspecialchars($credit['delivery_address'] !== '' ? $credit['delivery_address'] : 'No address'); ?>">
                                                <?php echo htmlspecialchars($credit['delivery_address'] !== '' ? $credit['delivery_address'] : 'No address'); ?>
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 text-sm font-semibold text-gray-800">PHP <?php echo number_format($credit['total_amount'], 2); ?></td>
                                        <td class="px-6 py-4 text-sm text-blue-600 font-semibold">PHP <?php echo number_format($credit['downpayment'], 2); ?></td>
                                        <td class="px-6 py-4 text-sm text-amber-600 font-semibold">PHP <?php echo number_format($credit['remaining_balance'], 2); ?></td>
                                        <td class="px-6 py-4">
                                            <span class="px-3 py-1 rounded-full text-xs font-semibold <?php echo $statusClasses[$credit['status']] ?? 'bg-slate-100 text-slate-700'; ?>">
                                                <?php echo $statusLabels[$credit['status']] ?? 'Unknown'; ?>
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 text-sm text-gray-500"><?php echo date('M d, Y g:i A', strtotime($credit['created_at'])); ?></td>
                                        <td class="px-6 py-4">
                                            <div class="flex items-center gap-2">
                                                <button
                                                    type="button"
                                                    class="px-3 py-2 rounded-xl bg-blue-50 text-blue-600 text-xs font-semibold hover:bg-blue-100 transition-colors record-payment-btn"
                                                    data-transaction-db-id="<?php echo $credit['id']; ?>"
                                                    data-transaction-id="<?php echo htmlspecialchars($credit['transaction_id']); ?>"
                                                    data-customer-name="<?php echo htmlspecialchars($credit['customer_name']); ?>"
                                                    data-remaining-balance="<?php echo htmlspecialchars((string) $credit['remaining_balance']); ?>"
                                                    <?php echo $credit['remaining_balance'] <= 0 ? 'disabled' : ''; ?>
                                                >
                                                    Record Payment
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
        </div>
    </div>

    <script>
        const sidebar = document.getElementById('sidebar');
        const sidebarOverlay = document.getElementById('sidebarOverlay');
        const menuToggle = document.getElementById('menuToggle');
        const closeSidebar = document.getElementById('closeSidebar');

        function toggleSidebar() {
            sidebar.classList.toggle('open');
            sidebarOverlay.classList.toggle('open');
        }

        menuToggle.addEventListener('click', toggleSidebar);
        closeSidebar.addEventListener('click', toggleSidebar);
        sidebarOverlay.addEventListener('click', toggleSidebar);

        document.querySelectorAll('.record-payment-btn').forEach((button) => {
            button.addEventListener('click', async () => {
                if (button.disabled) return;

                const remainingBalance = parseFloat(button.dataset.remainingBalance || '0');
                const transactionDbId = button.dataset.transactionDbId;
                const transactionId = button.dataset.transactionId;
                const customerName = button.dataset.customerName;

                const result = await Swal.fire({
                    title: 'Record Credit Payment',
                    html: `
                        <div class="text-left space-y-3">
                            <div class="rounded-xl bg-slate-50 px-4 py-3 border border-slate-200">
                                <p class="text-xs text-slate-500">Transaction</p>
                                <p class="font-semibold text-slate-800">${transactionId}</p>
                                <p class="text-xs text-slate-500 mt-2">Customer</p>
                                <p class="font-medium text-slate-700">${customerName}</p>
                                <p class="text-xs text-slate-500 mt-2">Remaining Balance</p>
                                <p class="font-semibold text-amber-600">PHP ${remainingBalance.toFixed(2)}</p>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-slate-700 mb-1">Payment Amount</label>
                                <input id="paymentAmount" type="number" min="0.01" step="0.01" class="swal2-input !w-full !m-0" placeholder="Enter amount">
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-slate-700 mb-1">Payment Note</label>
                                <textarea id="paymentNote" class="swal2-textarea !w-full !m-0" placeholder="Optional note"></textarea>
                            </div>
                        </div>
                    `,
                    focusConfirm: false,
                    showCancelButton: true,
                    confirmButtonText: 'Save Payment',
                    confirmButtonColor: '#2563eb',
                    preConfirm: () => {
                        const paymentAmount = parseFloat(document.getElementById('paymentAmount').value || '0');
                        const paymentNote = document.getElementById('paymentNote').value.trim();

                        if (!paymentAmount || paymentAmount <= 0) {
                            Swal.showValidationMessage('Enter a valid payment amount.');
                            return false;
                        }
                        if (paymentAmount > remainingBalance) {
                            Swal.showValidationMessage('Payment cannot exceed the remaining balance.');
                            return false;
                        }

                        return { paymentAmount, paymentNote };
                    }
                });

                if (!result.isConfirmed) return;

                const formData = new FormData();
                formData.append('action', 'record_credit_payment');
                formData.append('transaction_db_id', transactionDbId);
                formData.append('payment_amount', result.value.paymentAmount);
                formData.append('payment_note', result.value.paymentNote);

                const response = await fetch('', {
                    method: 'POST',
                    body: formData,
                });

                const responseText = await response.text();
                let data;
                try {
                    data = JSON.parse(responseText);
                } catch (error) {
                    console.error('Credit payment response:', responseText);
                    Swal.fire({
                        icon: 'error',
                        title: 'Server Error',
                        text: 'The server did not return a valid response. Please check the PHP error log.',
                        confirmButtonColor: '#2563eb'
                    });
                    return;
                }

                if (!data.success) {
                    Swal.fire({ icon: 'error', title: 'Unable to Save', text: data.message, confirmButtonColor: '#2563eb' });
                    return;
                }

                await Swal.fire({ icon: 'success', title: 'Payment Recorded', text: data.message, confirmButtonColor: '#2563eb' });
                window.location.reload();
            });
        });
    </script>
</body>
</html>
