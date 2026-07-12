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
$successMessage = '';

// Handle form submission for saving customer orders
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_customer_order') {
    header('Content-Type: application/json');
    
    $customerName = trim($_POST['customer_name'] ?? '');
    $orderDetails = trim($_POST['order_details'] ?? '');
    $phoneNumber = trim($_POST['phone_number'] ?? '');
    $notes = trim($_POST['notes'] ?? '');
    
    $response = ['success' => false, 'message' => ''];
    
    try {
        if ($customerName === '') {
            throw new Exception('Customer name is required.');
        }
        if ($orderDetails === '') {
            throw new Exception('Order details are required.');
        }
        
        // Check if customers table exists
        $table_check = $conn->query("SHOW TABLES LIKE 'customers'");
        if (!$table_check || $table_check->num_rows === 0) {
            throw new Exception('Customers table does not exist');
        }
        
        // Insert or find customer
        $customer_id = null;
        if ($phoneNumber !== '') {
            // Try to find existing customer with name and phone
            $customer_query = "SELECT id FROM customers WHERE name = ? AND phone = ? LIMIT 1";
            $customer_stmt = $conn->prepare($customer_query);
            $customer_stmt->bind_param("ss", $customerName, $phoneNumber);
            $customer_stmt->execute();
            $existing_customer = $customer_stmt->get_result()->fetch_assoc();
            $customer_stmt->close();
            
            if ($existing_customer) {
                $customer_id = $existing_customer['id'];
            }
        }
        
        if ($customer_id === null) {
            // Create new customer
            $insert_query = "INSERT INTO customers (name, phone, address, is_active, created_at, updated_at) 
                              VALUES (?, ?, ?, 1, NOW(), NOW())";
            $insert_stmt = $conn->prepare($insert_query);
            $insert_stmt->bind_param("sss", $customerName, $phoneNumber, $notes);
            if ($insert_stmt->execute()) {
                $customer_id = $conn->insert_id;
            }
            $insert_stmt->close();
        }
        
        // Generate transaction ID
        $transaction_id = 'ORD-' . str_pad(mt_rand(1, 999), 3, '0', STR_PAD_LEFT);
        
        // Validate branch ID exists
        if ($branchId <= 0) {
            throw new Exception('No valid branch assigned to this cashier.');
        }
        
        // Save as a borrowed transaction for display in the ledger
        $trans_query = "INSERT INTO transactions (transaction_id, customer_id, subtotal, discount_amount, total_amount, payment_type, payment_details, order_notes, branch_id, created_by, created_at) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";
        $trans_stmt = $conn->prepare($trans_query);
        
        $amount = 0; // Default amount for orders
        $discount_amount = 0;
        $payment_type = 'borrowed';
        
        // Handle user ID - use NULL if session user_id is not valid
        $user_id = null;
        if (isset($_SESSION['user_id']) && is_numeric($_SESSION['user_id'])) {
            // Check if user exists
            $user_check = $conn->prepare("SELECT id FROM users WHERE id = ?");
            $user_check->bind_param("i", $_SESSION['user_id']);
            $user_check->execute();
            if ($user_check->get_result()->num_rows > 0) {
                $user_id = $_SESSION['user_id'];
            }
            $user_check->close();
        }
        
        $payment_details = json_encode([
            'customer_name' => $customerName,
            'order_details' => $orderDetails,
            'phone_number' => $phoneNumber,
            'notes' => $notes,
            'status' => 'order_pending',
            'order_type' => 'customer_order'
        ]);
        
        $trans_stmt->bind_param("sidddsssii", 
            $transaction_id, 
            $customer_id, 
            $amount, 
            $discount_amount, 
            $amount, 
            $payment_type, 
            $payment_details, 
            $orderDetails, 
            $branchId, 
            $user_id
        );
        
        if (!$trans_stmt->execute()) {
            throw new Exception('Failed to save customer order: ' . $trans_stmt->error);
        }
        
        $trans_stmt->close();
        
        $response['success'] = true;
        $response['message'] = 'Customer order saved successfully!';
        $response['transaction_id'] = $transaction_id;
            
    } catch (Exception $e) {
        $response['success'] = false;
        $response['message'] = $e->getMessage();
    }
    
    echo json_encode($response);
    exit();
}

// Handle form submission for processing customer orders
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'process_customer_order') {
    header('Content-Type: application/json');
    
    $transactionId = trim($_POST['transaction_id'] ?? '');
    $orderAmount = (float) ($_POST['order_amount'] ?? 0);
    $paymentMethod = trim($_POST['payment_method'] ?? '');
    $processNotes = trim($_POST['process_notes'] ?? '');
    
    $response = ['success' => false, 'message' => ''];
    
    try {
        if ($transactionId === '') {
            throw new Exception('Transaction ID is required.');
        }
        if ($orderAmount <= 0) {
            throw new Exception('Order amount must be greater than zero.');
        }
        if ($paymentMethod === '') {
            throw new Exception('Payment method is required.');
        }
        
        // Get the current transaction
        $stmt = $conn->prepare("SELECT * FROM transactions WHERE transaction_id = ? AND branch_id = ?");
        $stmt->bind_param('si', $transactionId, $branchId);
        $stmt->execute();
        $result = $stmt->get_result();
        $transaction = $result->fetch_assoc();
        $stmt->close();
        
        if (!$transaction) {
            throw new Exception('Transaction not found.');
        }
        
        // Update the transaction to processed status
        $updateStmt = $conn->prepare("UPDATE transactions SET payment_type = ?, total_amount = ?, payment_details = ?, order_notes = ? WHERE transaction_id = ?");
        $paymentDetails = json_encode([
            'customer_name' => json_decode($transaction['payment_details'], true)['customer_name'] ?? '',
            'order_details' => json_decode($transaction['payment_details'], true)['order_details'] ?? '',
            'phone_number' => json_decode($transaction['payment_details'], true)['phone_number'] ?? '',
            'notes' => json_decode($transaction['payment_details'], true)['notes'] ?? '',
            'status' => 'processed',
            'order_type' => 'customer_order',
            'processed_amount' => $orderAmount,
            'payment_method' => $paymentMethod,
            'process_notes' => $processNotes,
            'processed_date' => date('Y-m-d H:i:s')
        ]);
        
        $orderNotes = $transaction['order_notes'] . "\n\nProcessed: " . $processNotes;
        $updateStmt->bind_param('sdsss', $paymentMethod, $orderAmount, $paymentDetails, $orderNotes, $transactionId);
        
        if (!$updateStmt->execute()) {
            throw new Exception('Failed to process order: ' . $updateStmt->error);
        }
        
        $updateStmt->close();
        
        $response['success'] = true;
        $response['message'] = 'Customer order processed successfully!';
            
    } catch (Exception $e) {
        $response['success'] = false;
        $response['message'] = $e->getMessage();
    }
    
    echo json_encode($response);
    exit();
}

// Handle form submission for processing borrow repayment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'handle_borrow') {
    header('Content-Type: application/json');
    
    $transactionId = trim((string) ($_POST['transaction_id'] ?? ''));
    $paymentAmount = (float) ($_POST['payment_amount'] ?? 0);
    $paymentMethod = trim((string) ($_POST['payment_method'] ?? ''));
    $paymentNotes = trim((string) ($_POST['payment_notes'] ?? ''));
    
    $response = ['success' => false, 'message' => ''];
    
    try {
        if ($transactionId === '') {
            throw new Exception('Transaction ID is required.');
        }
        if ($paymentAmount <= 0) {
            throw new Exception('Payment amount must be greater than zero.');
        }
        if ($paymentMethod === '') {
            throw new Exception('Payment method is required.');
        }
        
        // Get the transaction details with the linked customer record.
        $stmt = $conn->prepare("
            SELECT
                t.*,
                c.name AS linked_customer_name,
                c.phone AS linked_customer_phone,
                c.address AS linked_customer_address
            FROM transactions t
            LEFT JOIN customers c ON c.id = t.customer_id
            WHERE t.transaction_id = ? AND t.branch_id = ?
        ");
        $stmt->bind_param('si', $transactionId, $branchId);
        $stmt->execute();
        $result = $stmt->get_result();
        $transaction = $result->fetch_assoc();
        $stmt->close();
        
        if (!$transaction) {
            throw new Exception('Transaction not found. Transaction ID: ' . $transactionId . ', Branch ID: ' . $branchId);
        }
        
        // Check if it's a borrowed transaction (payment_type should be 'borrowed')
        $currentPaymentType = $transaction['payment_type'] ?? '';
        if ($currentPaymentType !== 'borrowed') {
            throw new Exception('Transaction is not a borrowed transaction. Current payment type: ' . $currentPaymentType);
        }
        
        $totalAmount = (float) ($transaction['total_amount'] ?? 0);
        
        if ($paymentAmount > $totalAmount) {
            throw new Exception('Payment amount cannot exceed the total borrowed amount.');
        }
        
        // Update transaction status if fully paid
        $isFullyPaid = ($paymentAmount >= $totalAmount);
        $newStatus = $isFullyPaid ? 'paid' : 'partial';
        
        // Update the transaction
        $updateStmt = $conn->prepare("UPDATE transactions SET payment_type = ? WHERE transaction_id = ?");
        $updateStmt->bind_param('ss', $newStatus, $transactionId);
        
        if (!$updateStmt->execute()) {
            throw new Exception('Failed to update transaction payment type: ' . $conn->error);
        }
        
        // Record the payment in payment_details
        $paymentDetails = json_encode([
            'customer_name' => $transaction['linked_customer_name'] ?? '',
            'payment_amount' => $paymentAmount,
            'payment_method' => $paymentMethod,
            'payment_notes' => $paymentNotes,
            'payment_date' => date('Y-m-d H:i:s'),
            'cashier_name' => $cashierName,
            'status' => $newStatus
        ]);
        
        $detailStmt = $conn->prepare("UPDATE transactions SET payment_details = ? WHERE transaction_id = ?");
        $detailStmt->bind_param('ss', $paymentDetails, $transactionId);
        
        if (!$detailStmt->execute()) {
            throw new Exception('Failed to update payment details: ' . $conn->error);
        }
        
        $detailStmt->close();
        $updateStmt->close();
        
        $response['success'] = true;
        $response['message'] = $isFullyPaid 
            ? 'Borrowed transaction has been fully paid successfully!' 
            : 'Partial payment recorded successfully!';
            
    } catch (Exception $e) {
        $response['success'] = false;
        $response['message'] = $e->getMessage();
    }
    
    echo json_encode($response);
    exit();
}

function tableExists($conn, $table)
{
    $safeTable = $conn->real_escape_string($table);
    $result = $conn->query("SHOW TABLES LIKE '{$safeTable}'");
    return $result && $result->num_rows > 0;
}

function parseBorrowPaymentDetails($raw)
{
    $details = json_decode((string) $raw, true);
    return is_array($details) ? $details : [];
}

function normalizeBorrowRow($row)
{
    $details = parseBorrowPaymentDetails($row['payment_details'] ?? '');
    $customerName = trim((string) ($row['linked_customer_name'] ?? ''));
    $borrowCustomerName = trim((string) ($details['customer_name'] ?? ''));

    if ($borrowCustomerName !== '') {
        $customerName = $borrowCustomerName;
    }
    if ($customerName === '') {
        $customerName = 'Walk-in Customer';
    }

    // Handle customer orders differently
    $isCustomerOrder = ($details['order_type'] ?? '') === 'customer_order';
    $status = trim((string) ($details['status'] ?? ''));
    
    if ($isCustomerOrder) {
        $status = 'order_pending';
        $notes = trim((string) ($details['order_details'] ?? ''));
    } else {
        $status = $status ?: 'borrowed';
        $notes = trim((string) ($details['notes'] ?? ''));
    }

    return [
        'id' => (int) ($row['id'] ?? 0),
        'transaction_id' => (string) ($row['transaction_id'] ?? ''),
        'customer_name' => $customerName,
        'customer_phone' => trim((string) ($details['phone_number'] ?? $row['linked_customer_phone'] ?? '')),
        'delivery_address' => trim((string) ($row['linked_customer_address'] ?? '')),
        'total_amount' => (float) ($row['total_amount'] ?? 0),
        'notes' => $notes,
        'status' => $status,
        'branch_name' => trim((string) ($row['branch_name'] ?? '')),
        'created_at' => (string) ($row['created_at'] ?? ''),
        'is_customer_order' => $isCustomerOrder
    ];
}

$borrowRecords = [];
$summary = [
    'total_accounts' => 0,
    'total_borrowed' => 0.0,
    'with_phone' => 0,
    'with_address' => 0,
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
        WHERE t.payment_type = 'borrowed' AND t.branch_id = ?
        ORDER BY t.created_at DESC
    ");

    if (!$stmt) {
        $errors[] = 'Unable to load borrowed transactions.';
    } else {
        $stmt->bind_param('i', $branchId);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $borrow = normalizeBorrowRow($row);
            $borrowRecords[] = $borrow;
            $summary['total_accounts']++;
            $summary['total_borrowed'] += $borrow['total_amount'];
            if ($borrow['customer_phone'] !== '') {
                $summary['with_phone']++;
            }
            if ($borrow['delivery_address'] !== '') {
                $summary['with_address']++;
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
    <title>Tin&mig - Borrowed Transactions</title>
    <!-- Use HTTP URLs to avoid SSL issues in development -->
    <script src="http://cdn.tailwindcss.com"></script>
    <script src="http://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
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
    
    <script>
        // Define openHandleModal function in the head so it's available when the page loads
        function openHandleModal(transactionId, customerName, totalAmount) {
            Swal.fire({
                title: 'Handle Borrow Repayment',
                html: `
                    <div class="text-left" style="text-align: left;">
                        <div class="mb-4">
                            <p class="text-sm text-gray-600"><strong>Transaction ID:</strong> ${transactionId}</p>
                            <p class="text-sm text-gray-600"><strong>Customer:</strong> ${customerName}</p>
                            <p class="text-sm text-gray-600"><strong>Total Borrowed:</strong> PHP ${parseFloat(totalAmount).toFixed(2)}</p>
                        </div>
                        <div class="mb-3">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Payment Amount (PHP) *</label>
                            <input type="number" id="paymentAmount" step="0.01" min="0.01" max="${totalAmount}" value="${parseFloat(totalAmount).toFixed(2)}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" placeholder="Enter payment amount">
                            <p class="text-xs text-gray-500 mt-1">Maximum: PHP ${parseFloat(totalAmount).toFixed(2)}</p>
                        </div>
                        <div class="mb-3">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Payment Method *</label>
                            <select id="paymentMethod" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
                                <option value="">Select payment method</option>
                                <option value="cash">Cash</option>
                                <option value="card">Card</option>
                                <option value="gcash">GCash</option>
                                <option value="maya">Maya</option>
                                <option value="bank_transfer">Bank Transfer</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Notes (Optional)</label>
                            <textarea id="paymentNotes" rows="2" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" placeholder="Add any notes about this payment"></textarea>
                        </div>
                    </div>
                `,
                width: '500px',
                showCancelButton: true,
                confirmButtonText: 'Process Payment',
                confirmButtonColor: '#16a34a',
                cancelButtonColor: '#6b7280',
                preConfirm: () => {
                    const paymentAmount = parseFloat(document.getElementById('paymentAmount').value);
                    const paymentMethod = document.getElementById('paymentMethod').value;
                    const paymentNotes = document.getElementById('paymentNotes').value;

                    if (!paymentAmount || paymentAmount <= 0) {
                        Swal.showValidationMessage('Please enter a valid payment amount');
                        return false;
                    }
                    if (paymentAmount > parseFloat(totalAmount)) {
                        Swal.showValidationMessage('Payment amount cannot exceed total borrowed amount');
                        return false;
                    }
                    if (!paymentMethod) {
                        Swal.showValidationMessage('Please select a payment method');
                        return false;
                    }

                    return {
                        transactionId: transactionId,
                        paymentAmount: paymentAmount,
                        paymentMethod: paymentMethod,
                        paymentNotes: paymentNotes
                    };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    const formData = new FormData();
                    formData.append('action', 'handle_borrow');
                    formData.append('transaction_id', result.value.transactionId);
                    formData.append('payment_amount', result.value.paymentAmount);
                    formData.append('payment_method', result.value.paymentMethod);
                    formData.append('payment_notes', result.value.paymentNotes);

                    console.log('Submitting payment:', {
                        transactionId: result.value.transactionId,
                        paymentAmount: result.value.paymentAmount,
                        paymentMethod: result.value.paymentMethod
                    });

                    fetch(window.location.href, {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => {
                        console.log('Response status:', response.status);
                        return response.json();
                    })
                    .then(data => {
                        console.log('Response data:', data);
                        if (data.success) {
                            Swal.fire({
                                icon: 'success',
                                title: 'Success',
                                text: data.message,
                                confirmButtonColor: '#16a34a'
                            }).then(() => {
                                window.location.reload();
                            });
                        } else {
                            Swal.fire({
                                icon: 'error',
                                title: 'Error',
                                text: data.message || 'Failed to process payment. Please try again.',
                                confirmButtonColor: '#dc2626'
                            });
                        }
                    })
                    .catch(error => {
                        console.error('Error:', error);
                        Swal.fire({
                            icon: 'error',
                            title: 'Error',
                            text: 'Failed to process payment. Please try again.',
                            confirmButtonColor: '#dc2626'
                        });
                    });
                }
            });
        }

        function openOrderNoteModal() {
            Swal.fire({
                title: 'Take Customer Order',
                html: `
                    <div class="text-left" style="text-align: left;">
                        <div class="mb-4">
                            <p class="text-sm text-gray-600">Enter the customer's order details below. Example: tin&mig Tank Tare Weight (T.W.)12.3</p>
                        </div>
                        <div class="mb-3">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Customer Name *</label>
                            <input type="text" id="orderCustomerName" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" placeholder="Enter customer name">
                        </div>
                        <div class="mb-3">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Order Details *</label>
                            <textarea id="orderDetails" rows="4" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" placeholder="Enter order details (e.g., tin&mig Tank Tare Weight (T.W.)12.3)"></textarea>
                        </div>
                        <div class="mb-3">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Phone Number (Optional)</label>
                            <input type="text" id="orderPhoneNumber" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" placeholder="Enter phone number">
                        </div>
                        <div class="mb-3">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Notes (Optional)</label>
                            <textarea id="orderNotes" rows="2" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" placeholder="Add any additional notes"></textarea>
                        </div>
                    </div>
                `,
                width: '600px',
                showCancelButton: true,
                confirmButtonText: 'Save Order',
                confirmButtonColor: '#2563eb',
                cancelButtonColor: '#6b7280',
                preConfirm: () => {
                    const customerName = document.getElementById('orderCustomerName').value.trim();
                    const orderDetails = document.getElementById('orderDetails').value.trim();
                    const phoneNumber = document.getElementById('orderPhoneNumber').value.trim();
                    const notes = document.getElementById('orderNotes').value.trim();

                    if (!customerName) {
                        Swal.showValidationMessage('Please enter customer name');
                        return false;
                    }
                    if (!orderDetails) {
                        Swal.showValidationMessage('Please enter order details');
                        return false;
                    }

                    return {
                        customerName: customerName,
                        orderDetails: orderDetails,
                        phoneNumber: phoneNumber,
                        notes: notes
                    };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    // Submit the order data to server
                    const formData = new FormData();
                    formData.append('action', 'save_customer_order');
                    formData.append('customer_name', result.value.customerName);
                    formData.append('order_details', result.value.orderDetails);
                    formData.append('phone_number', result.value.phoneNumber);
                    formData.append('notes', result.value.notes);

                    fetch(window.location.href, {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            Swal.fire({
                                icon: 'success',
                                title: 'Order Saved',
                                html: `
                                    <div class="text-left">
                                        <p><strong>Customer:</strong> ${result.value.customerName}</p>
                                        <p><strong>Order:</strong> ${result.value.orderDetails}</p>
                                        ${result.value.phoneNumber ? `<p><strong>Phone:</strong> ${result.value.phoneNumber}</p>` : ''}
                                        ${result.value.notes ? `<p><strong>Notes:</strong> ${result.value.notes}</p>` : ''}
                                        <p><strong>Transaction ID:</strong> ${data.transaction_id}</p>
                                    </div>
                                `,
                                confirmButtonColor: '#16a34a'
                            }).then(() => {
                                // Reload the page to show the new order in the table
                                window.location.reload();
                            });
                        } else {
                            Swal.fire({
                                icon: 'error',
                                title: 'Error',
                                text: data.message || 'Failed to save order. Please try again.',
                                confirmButtonColor: '#dc2626'
                            });
                        }
                    })
                    .catch(error => {
                        console.error('Error:', error);
                        Swal.fire({
                            icon: 'error',
                            title: 'Error',
                            text: 'Failed to save order. Please try again.',
                            confirmButtonColor: '#dc2626'
                        });
                    });
                }
            });
        }

        function processOrder(transactionId, customerName) {
            Swal.fire({
                title: 'Process Customer Order',
                html: `
                    <div class="text-left" style="text-align: left;">
                        <div class="mb-4">
                            <p class="text-sm text-gray-600">Process the customer order and convert it to a transaction.</p>
                        </div>
                        <div class="mb-3">
                            <p class="text-sm text-gray-600"><strong>Transaction ID:</strong> ${transactionId}</p>
                            <p class="text-sm text-gray-600"><strong>Customer:</strong> ${customerName}</p>
                        </div>
                        <div class="mb-3">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Order Amount (PHP) *</label>
                            <input type="number" id="orderAmount" step="0.01" min="0.01" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" placeholder="Enter order amount">
                        </div>
                        <div class="mb-3">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Payment Method *</label>
                            <select id="paymentMethod" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
                                <option value="">Select payment method</option>
                                <option value="cash">Cash</option>
                                <option value="card">Card</option>
                                <option value="gcash">GCash</option>
                                <option value="maya">Maya</option>
                                <option value="bank_transfer">Bank Transfer</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Notes (Optional)</label>
                            <textarea id="processNotes" rows="2" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-blue-500" placeholder="Add any notes about processing this order"></textarea>
                        </div>
                    </div>
                `,
                width: '500px',
                showCancelButton: true,
                confirmButtonText: 'Process Order',
                confirmButtonColor: '#2563eb',
                cancelButtonColor: '#6b7280',
                preConfirm: () => {
                    const orderAmount = parseFloat(document.getElementById('orderAmount').value);
                    const paymentMethod = document.getElementById('paymentMethod').value;
                    const processNotes = document.getElementById('processNotes').value;

                    if (!orderAmount || orderAmount <= 0) {
                        Swal.showValidationMessage('Please enter a valid order amount');
                        return false;
                    }
                    if (!paymentMethod) {
                        Swal.showValidationMessage('Please select a payment method');
                        return false;
                    }

                    return {
                        transactionId: transactionId,
                        orderAmount: orderAmount,
                        paymentMethod: paymentMethod,
                        processNotes: processNotes
                    };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    // Submit the process order data to server
                    const formData = new FormData();
                    formData.append('action', 'process_customer_order');
                    formData.append('transaction_id', result.value.transactionId);
                    formData.append('order_amount', result.value.orderAmount);
                    formData.append('payment_method', result.value.paymentMethod);
                    formData.append('process_notes', result.value.processNotes);

                    fetch(window.location.href, {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            Swal.fire({
                                icon: 'success',
                                title: 'Order Processed',
                                text: data.message || 'Customer order has been processed successfully!',
                                confirmButtonColor: '#16a34a'
                            }).then(() => {
                                window.location.reload();
                            });
                        } else {
                            Swal.fire({
                                icon: 'error',
                                title: 'Error',
                                text: data.message || 'Failed to process order. Please try again.',
                                confirmButtonColor: '#dc2626'
                            });
                        }
                    })
                    .catch(error => {
                        console.error('Error:', error);
                        Swal.fire({
                            icon: 'error',
                            title: 'Error',
                            text: 'Failed to process order. Please try again.',
                            confirmButtonColor: '#dc2626'
                        });
                    });
                }
            });
        }
    </script>
</head>
<body class="bg-slate-50">
    <div id="sidebarOverlay" class="sidebar-overlay fixed inset-0 bg-black/50 z-40"></div>

    <?php $cashierNavActive = 'borrow'; include '../includes/cashiersidebar.php'; ?>

    <div class="min-h-screen">
        <div class="bg-white border-b shadow-sm">
            <div class="p-4 lg:px-6 flex items-center justify-between gap-4">
                <div class="flex items-center gap-3">
                    <button id="menuToggle" class="p-2 hover:bg-gray-100 rounded-lg">
                        <svg class="w-6 h-6 text-gray-700" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path></svg>
                    </button>
                    <img src="../assets/logo/logo.png" alt="Tin&mig Logo" class="h-10 w-auto">
                    <div>
                        <h1 class="text-xl font-bold text-gray-800">Borrowed Transactions</h1>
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
            
            <?php if ($successMessage !== ''): ?>
                <div class="mb-6 rounded-2xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-700">
                    <?php echo htmlspecialchars($successMessage); ?>
                </div>
            <?php endif; ?>

            <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-4 mb-6">
                <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-sm">
                    <p class="text-xs text-gray-500">Borrowed Records</p>
                    <p class="text-2xl font-bold text-gray-800 mt-1"><?php echo number_format($summary['total_accounts']); ?></p>
                </div>
                <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-sm">
                    <p class="text-xs text-gray-500">Total Borrowed Value</p>
                    <p class="text-2xl font-bold text-orange-600 mt-1">PHP <?php echo number_format($summary['total_borrowed'], 2); ?></p>
                </div>
                <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-sm">
                    <p class="text-xs text-gray-500">With Phone Number</p>
                    <p class="text-2xl font-bold text-blue-600 mt-1"><?php echo number_format($summary['with_phone']); ?></p>
                </div>
                <div class="bg-white rounded-2xl p-4 border border-slate-200 shadow-sm">
                    <p class="text-xs text-gray-500">With Address</p>
                    <p class="text-2xl font-bold text-emerald-600 mt-1"><?php echo number_format($summary['with_address']); ?></p>
                </div>
            </div>

            <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
                <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between gap-3">
                    <div>
                        <h2 class="text-lg font-semibold text-gray-800">Borrow Ledger</h2>
                        <p class="text-sm text-gray-500">All borrowed transactions recorded by this branch.</p>
                    </div>
                    <button onclick="openOrderNoteModal()" class="px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 transition-colors">
                        Take Customer Order
                    </button>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full min-w-[980px]">
                        <thead class="bg-slate-50 border-b border-slate-200">
                            <tr>
                                <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Transaction</th>
                                <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Customer</th>
                                <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Phone</th>
                                <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Address</th>
                                <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Amount</th>
                                <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Status</th>
                                <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Notes</th>
                                <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Date</th>
                                <th class="text-left px-6 py-4 text-xs font-semibold text-gray-600 uppercase">Action</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php if (empty($borrowRecords)): ?>
                                <tr>
                                    <td colspan="9" class="px-6 py-12 text-center text-sm text-gray-500">No borrowed transactions found for this branch yet.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($borrowRecords as $borrow): ?>
                                    <tr class="hover:bg-slate-50 transition-colors">
                                        <td class="px-6 py-4">
                                            <p class="font-semibold text-primary-600"><?php echo htmlspecialchars($borrow['transaction_id']); ?></p>
                                            <p class="text-xs text-gray-500"><?php echo htmlspecialchars($borrow['branch_name'] !== '' ? $borrow['branch_name'] : ($branchName !== '' ? $branchName : 'No Branch')); ?></p>
                                        </td>
                                        <td class="px-6 py-4">
                                            <p class="text-sm font-medium text-gray-800"><?php echo htmlspecialchars($borrow['customer_name']); ?></p>
                                        </td>
                                        <td class="px-6 py-4 text-sm text-gray-600"><?php echo htmlspecialchars($borrow['customer_phone'] !== '' ? $borrow['customer_phone'] : 'No phone'); ?></td>
                                        <td class="px-6 py-4 text-sm text-gray-600 max-w-xs">
                                            <span class="block truncate" title="<?php echo htmlspecialchars($borrow['delivery_address'] !== '' ? $borrow['delivery_address'] : 'No address'); ?>">
                                                <?php echo htmlspecialchars($borrow['delivery_address'] !== '' ? $borrow['delivery_address'] : 'No address'); ?>
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 text-sm font-semibold text-orange-600">PHP <?php echo number_format($borrow['total_amount'], 2); ?></td>
                                        <td class="px-6 py-4">
                                            <span class="px-3 py-1 rounded-full text-xs font-semibold <?php 
                                                echo $borrow['status'] === 'borrowed' ? 'bg-orange-100 text-orange-700' : 
                                                     ($borrow['status'] === 'paid' ? 'bg-green-100 text-green-700' : 
                                                     ($borrow['status'] === 'order_pending' ? 'bg-purple-100 text-purple-700' : 'bg-blue-100 text-blue-700')); ?>">
                                                <?php echo htmlspecialchars($borrow['status'] === 'order_pending' ? 'Order Pending' : ucfirst($borrow['status'])); ?>
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 text-sm text-gray-500 max-w-sm">
                                            <span class="block truncate" title="<?php echo htmlspecialchars($borrow['notes'] !== '' ? $borrow['notes'] : 'No notes'); ?>">
                                                <?php echo htmlspecialchars($borrow['notes'] !== '' ? $borrow['notes'] : 'No notes'); ?>
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 text-sm text-gray-500"><?php echo date('M d, Y g:i A', strtotime($borrow['created_at'])); ?></td>
                                        <td class="px-6 py-4">
                                            <?php if ($borrow['status'] === 'borrowed'): ?>
                                                <button onclick="openHandleModal('<?php echo htmlspecialchars($borrow['transaction_id']); ?>', '<?php echo htmlspecialchars($borrow['customer_name']); ?>', <?php echo $borrow['total_amount']; ?>)" class="px-4 py-2 bg-green-600 text-white rounded-lg text-sm font-medium hover:bg-green-700 transition-colors">
                                                    Handle
                                                </button>
                                            <?php elseif ($borrow['status'] === 'order_pending'): ?>
                                                <button onclick="processOrder('<?php echo htmlspecialchars($borrow['transaction_id']); ?>', '<?php echo htmlspecialchars($borrow['customer_name']); ?>')" class="px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 transition-colors">
                                                    Process
                                                </button>
                                            <?php else: ?>
                                                <span class="text-xs text-gray-500">Completed</span>
                                            <?php endif; ?>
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
        // Sidebar toggle functionality
        const sidebar = document.getElementById('sidebar');
        const sidebarOverlay = document.getElementById('sidebarOverlay');
        const menuToggle = document.getElementById('menuToggle');
        const closeSidebar = document.getElementById('closeSidebar');

        function toggleSidebar() {
            if (sidebar) sidebar.classList.toggle('open');
            if (sidebarOverlay) sidebarOverlay.classList.toggle('open');
        }

        if (menuToggle) menuToggle.addEventListener('click', toggleSidebar);
        if (closeSidebar) closeSidebar.addEventListener('click', toggleSidebar);
        if (sidebarOverlay) sidebarOverlay.addEventListener('click', toggleSidebar);
    </script>
</body>
</html>
