<?php
session_start();
date_default_timezone_set('Asia/Manila');

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['user_role'] !== 'admin') {
    header('Location: ../index.php');
    exit();
}

require_once '../config/connect.php';
require_once '../config/auth.php';

// Define constants at the top, before any output
define('SSS_CONTRIBUTION', 425.00);
define('PHILHEALTH_CONTRIBUTION', 125.00);
define('PAGIBIG_CONTRIBUTION', 100.00);
define('OVERTIME_RATE_MULTIPLIER', 1.25);
define('LATE_DEDUCTION_RATE', 87.00);

// Handle API requests first, before any database setup queries
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    // Clear any output buffers if they exist
    if (ob_get_level()) {
        ob_clean();
    }
    
    // Start output buffering to catch any errors
    ob_start();
    
    header('Content-Type: application/json');
    
    // Set error handler to catch errors
    set_error_handler(function($errno, $errstr, $errfile, $errline) {
        error_log("PHP Error [$errno]: $errstr in $errfile:$errline");
    });
    
    if ($_POST['action'] === 'save_payroll') {
        try {
            $userId = (int)$_POST['user_id'];
            $cutoffStart = $_POST['cutoff_start'];
            $cutoffEnd = $_POST['cutoff_end'];
            $daysWorked = (float)$_POST['days_worked'];
            $dailyRate = (float)$_POST['daily_rate'];
            $overtimeHours = (float)$_POST['overtime_hours'];
            $holidayPay = (float)$_POST['holiday_pay'];
            $allowance = (float)$_POST['allowance'];
            $cashAdvance = (float)$_POST['cash_advance'];
            $pagibigLoan = (float)$_POST['pagibig_loan'];
            $sssLoan = (float)$_POST['sss_loan'];
        
            // Handle government loans from edit modal - use null coalescing operator for safety
            $sssSalaryLoan = (float)($_POST['sss_salary_loan_deduction'] ?? 0);
            $sssCalamityLoan = (float)($_POST['sss_calamity_loan_deduction'] ?? 0);
            $pagibigShortTermLoan = (float)($_POST['pagibig_short_term_loan_deduction'] ?? 0);
            $pagibigCalamityLoan = (float)($_POST['pagibig_calamity_loan_deduction'] ?? 0);
            
            // Handle editable government contributions - use null coalescing operator for safety
            $sssDeduction = (float)($_POST['sss_deduction'] ?? 425.00);
            $philhealthDeduction = (float)($_POST['philhealth_deduction'] ?? 125.00);
            $pagibigDeduction = (float)($_POST['pagibig_deduction'] ?? 100.00);
            $lateDeduction = (float)$_POST['late_deduction'];
            
            $basicPay = $daysWorked * $dailyRate;
            $overtimePay = $overtimeHours * $dailyRate * 1.25;
            
            if (!isset($_POST['late_deduction'])) {
                $lateQuery = "SELECT COUNT(*) as late_count FROM attendance a
                              JOIN users u ON a.user_id = u.id
                              WHERE a.user_id = ? AND a.date BETWEEN ? AND ? AND a.time_in IS NOT NULL
                              AND (
                                  (u.role IN ('cashier', 'rider') AND HOUR(a.time_in) > 8)
                                  OR (u.role = 'officestaff' AND HOUR(a.time_in) > 8)
                                  OR (u.role IN ('driver', 'pahinante') AND HOUR(a.time_in) > 5)
                                  OR (u.role IN ('laborer', 'maintenance') AND HOUR(a.time_in) > 7)
                              )";
                $lateStmt = $conn->prepare($lateQuery);
                $lateStmt->bind_param("iss", $userId, $cutoffStart, $cutoffEnd);
                $lateStmt->execute();
                $lateCount = $lateStmt->get_result()->fetch_assoc()['late_count'] ?? 0;
                $lateDeduction = $lateCount * 87.00;
            }
            
            $grossPay = $basicPay + $overtimePay + $holidayPay + $allowance;
            $totalDeductions = $sssDeduction + $philhealthDeduction + $pagibigDeduction + 
                              $lateDeduction + $cashAdvance + $pagibigLoan + $sssLoan +
                              $sssSalaryLoan + $sssCalamityLoan + $pagibigShortTermLoan + $pagibigCalamityLoan;
            $netPay = $grossPay - $totalDeductions;
            
            $checkQuery = "SELECT id FROM payroll_records WHERE user_id = ? AND cutoff_start = ? AND cutoff_end = ?";
            $checkStmt = $conn->prepare($checkQuery);
            $checkStmt->bind_param("iss", $userId, $cutoffStart, $cutoffEnd);
            $checkStmt->execute();
            $exists = $checkStmt->get_result()->num_rows > 0;
            
            if ($exists) {
                $updateQuery = "UPDATE payroll_records SET 
                    days_worked = ?, daily_rate = ?, basic_pay = ?, overtime_hours = ?, 
                    overtime_pay = ?, holiday_pay = ?, allowance = ?, gross_pay = ?,
                    sss_deduction = ?, philhealth_deduction = ?, pagibig_deduction = ?,
                    late_deduction = ?, cash_advance_deduction = ?, pagibig_loan_deduction = ?,
                    sss_loan_deduction = ?, sss_salary_loan_deduction = ?, sss_calamity_loan_deduction = ?,
                    pagibig_short_term_loan_deduction = ?, pagibig_calamity_loan_deduction = ?,
                    total_deductions = ?, net_pay = ?
                    WHERE user_id = ? AND cutoff_start = ? AND cutoff_end = ?";

                $stmt = $conn->prepare($updateQuery);
                if ($stmt === false) {
                    echo json_encode(['success' => false, 'message' => 'Prepare failed: ' . $conn->error]);
                    exit();
                }

                $bindResult = $stmt->bind_param(
                    "dddddddddddddddddddddsss",
                    $daysWorked, $dailyRate, $basicPay, $overtimeHours, $overtimePay,
                    $holidayPay, $allowance, $grossPay, $sssDeduction, $philhealthDeduction,
                    $pagibigDeduction, $lateDeduction, $cashAdvance, $pagibigLoan, $sssLoan,
                    $sssSalaryLoan, $sssCalamityLoan, $pagibigShortTermLoan, $pagibigCalamityLoan,
                    $totalDeductions, $netPay, $userId, $cutoffStart, $cutoffEnd
                );
                if ($bindResult === false) {
                    echo json_encode(['success' => false, 'message' => 'Bind failed: ' . $stmt->error]);
                    exit();
                }
            } else {
                $insertQuery = "INSERT INTO payroll_records 
                    (user_id, cutoff_start, cutoff_end, days_worked, daily_rate, basic_pay, 
                    overtime_hours, overtime_pay, holiday_pay, allowance, gross_pay,
                    sss_deduction, philhealth_deduction, pagibig_deduction, late_deduction,
                    cash_advance_deduction, pagibig_loan_deduction, sss_loan_deduction,
                    sss_salary_loan_deduction, sss_calamity_loan_deduction,
                    pagibig_short_term_loan_deduction, pagibig_calamity_loan_deduction,
                    total_deductions, net_pay) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                $stmt = $conn->prepare($insertQuery);
                if ($stmt === false) {
                    echo json_encode(['success' => false, 'message' => 'Prepare failed: ' . $conn->error]);
                    exit();
                }
                $bindResult = $stmt->bind_param("issddddddddddddddddddddd", 
                    $userId, $cutoffStart, $cutoffEnd, $daysWorked, $dailyRate, $basicPay,
                    $overtimeHours, $overtimePay, $holidayPay, $allowance, $grossPay,
                    $sssDeduction, $philhealthDeduction, $pagibigDeduction, $lateDeduction,
                    $cashAdvance, $pagibigLoan, $sssLoan, $sssSalaryLoan, $sssCalamityLoan,
                    $pagibigShortTermLoan, $pagibigCalamityLoan, $totalDeductions, $netPay);
                if ($bindResult === false) {
                    echo json_encode(['success' => false, 'message' => 'Bind failed: ' . $stmt->error]);
                    exit();
                }
            }
            
            if ($stmt->execute()) {
                // Update employee_loans - deduct cash advance from remaining balance
                if ($cashAdvance > 0) {
                    // Find active cash advance loans for this user and deduct
                    $loanQuery = "SELECT id, remaining_amount FROM employee_loans 
                                  WHERE user_id = ? AND loan_type = 'cash_advance' AND status = 'active' 
                                  ORDER BY created_at ASC";
                    $loanStmt = $conn->prepare($loanQuery);
                    if ($loanStmt) {
                        $loanStmt->bind_param("i", $userId);
                        $loanStmt->execute();
                        $loanResult = $loanStmt->get_result();
                        
                        $remainingToDeduct = $cashAdvance;
                        while ($loan = $loanResult->fetch_assoc()) {
                            if ($remainingToDeduct <= 0) break;
                            
                            $loanId = $loan['id'];
                            $currentRemaining = $loan['remaining_amount'];
                            $deductAmount = min($currentRemaining, $remainingToDeduct);
                            $newRemaining = $currentRemaining - $deductAmount;
                            
                            $newStatus = $newRemaining <= 0 ? 'completed' : 'active';
                            $updateLoanStmt = $conn->prepare("UPDATE employee_loans 
                                SET remaining_amount = ?, status = ? 
                                WHERE id = ?");
                            if ($updateLoanStmt) {
                                $updateLoanStmt->bind_param("dsi", $newRemaining, $newStatus, $loanId);
                                $updateLoanStmt->execute();
                                $updateLoanStmt->close();
                            }
                            
                            $remainingToDeduct -= $deductAmount;
                        }
                        $loanStmt->close();
                    }
                }
                
                echo json_encode(['success' => true, 'message' => 'Payroll saved successfully']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Error saving payroll: ' . $stmt->error]);
            }
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => 'Exception: ' . $e->getMessage()]);
        }
        exit();
    }
    
    if ($_POST['action'] === 'get_payslip') {
        $userId = (int)$_POST['user_id'];
        $cutoffStart = $_POST['cutoff_start'];
        $cutoffEnd = $_POST['cutoff_end'];
        
        $query = "SELECT pr.*, u.first_name, u.last_name, u.role 
                  FROM payroll_records pr 
                  JOIN users u ON pr.user_id = u.id 
                  WHERE pr.user_id = ? AND pr.cutoff_start = ? AND pr.cutoff_end = ?";
        $stmt = $conn->prepare($query);
        $stmt->bind_param("iss", $userId, $cutoffStart, $cutoffEnd);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($row = $result->fetch_assoc()) {
            echo json_encode(['success' => true, 'payslip' => $row]);
        } else {
            echo json_encode(['success' => false, 'message' => 'No payroll record found']);
        }
        exit();
    }
    
    if ($_POST['action'] === 'get_time_verification') {
        $userId = (int)$_POST['user_id'];
        $cutoffStart = $_POST['cutoff_start'];
        $cutoffEnd = $_POST['cutoff_end'];
        
        // Get employee info
        $empQuery = "SELECT id, first_name, last_name, role FROM users WHERE id = ?";
        $empStmt = $conn->prepare($empQuery);
        $empStmt->bind_param("i", $userId);
        $empStmt->execute();
        $employee = $empStmt->get_result()->fetch_assoc();
        
        // Get attendance records for the cutoff period
        $attendanceQuery = "SELECT date, time_in, time_out, status 
                           FROM attendance 
                           WHERE user_id = ? AND date BETWEEN ? AND ? 
                           ORDER BY date";
        $attStmt = $conn->prepare($attendanceQuery);
        $attStmt->bind_param("iss", $userId, $cutoffStart, $cutoffEnd);
        $attStmt->execute();
        $attendance = $attStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        
        echo json_encode([
            'success' => true,
            'data' => [
                'employee' => $employee,
                'cutoff_start' => $cutoffStart,
                'cutoff_end' => $cutoffEnd,
                'attendance' => $attendance
            ]
        ]);
        exit();
    }
    
    if ($_POST['action'] === 'generate_all_payslips') {
        $cutoffStart = $_POST['cutoff_start'];
        $cutoffEnd = $_POST['cutoff_end'];
        
        // Get all active employees (excluding admin)
        $empQuery = "SELECT id, first_name, last_name, role, salary, allowance FROM users WHERE is_active = 1 AND role != 'admin' ORDER BY last_name, first_name";
        $empResult = $conn->query($empQuery);
        $employees = $empResult->fetch_all(MYSQLI_ASSOC);
        
        $payrollSummary = [];
        $totalGrossSalary = 0;
        $totalDeductions = 0;
        $totalNetSalary = 0;
        
        foreach ($employees as $emp) {
            $userId = $emp['id'];
            $dailyRate = (float)$emp['salary'];
            $allowance = (float)$emp['allowance'];
            
            // Check if payroll record exists
            $payrollQuery = "SELECT * FROM payroll_records WHERE user_id = ? AND cutoff_start = ? AND cutoff_end = ?";
            $payrollStmt = $conn->prepare($payrollQuery);
            $payrollStmt->bind_param("iss", $userId, $cutoffStart, $cutoffEnd);
            $payrollStmt->execute();
            $payrollResult = $payrollStmt->get_result();
            $existing = $payrollResult->num_rows > 0 ? $payrollResult->fetch_assoc() : null;
            
            if ($existing) {
                // Use existing payroll record
                $daysWorked = (float)$existing['days_worked'];
                $lateDeduction = (float)$existing['late_deduction'];
                $grossPay = (float)$existing['gross_pay'];
                $totalDed = (float)$existing['total_deductions'];
                $netPay = (float)$existing['net_pay'];
            } else {
                // Calculate from attendance data
                $daysQuery = "SELECT 
                    COUNT(*) as days_worked,
                    SUM(CASE 
                        WHEN u.role IN ('cashier', 'rider') AND HOUR(a.time_in) > 8 THEN 1
                        WHEN u.role = 'officestaff' AND HOUR(a.time_in) > 8 THEN 1
                        WHEN u.role IN ('driver', 'pahinante') AND HOUR(a.time_in) > 5 THEN 1
                        WHEN u.role IN ('laborer', 'maintenance') AND HOUR(a.time_in) > 7 THEN 1
                        ELSE 0
                    END) as undertime_days
                    FROM attendance a
                    JOIN users u ON a.user_id = u.id
                    WHERE a.user_id = ? AND a.date BETWEEN ? AND ? AND a.time_in IS NOT NULL";
                $daysStmt = $conn->prepare($daysQuery);
                $daysStmt->bind_param("iss", $userId, $cutoffStart, $cutoffEnd);
                $daysStmt->execute();
                $daysData = $daysStmt->get_result()->fetch_assoc();
                
                $daysWorked = (float)($daysData['days_worked'] ?? 0);
                $undertimeDays = (float)($daysData['undertime_days'] ?? 0);
                $lateDeduction = $undertimeDays * 87.00;
                
                // Get cash advance from loans
                $cashAdvanceQuery = "SELECT SUM(remaining_amount) as total FROM employee_loans WHERE user_id = ? AND loan_type = 'cash_advance' AND status = 'active'";
                $cashStmt = $conn->prepare($cashAdvanceQuery);
                $cashStmt->bind_param("i", $userId);
                $cashStmt->execute();
                $cashAdvance = $cashStmt->get_result()->fetch_assoc()['total'] ?? 0;
                
                $basicPay = $daysWorked * $dailyRate;
                $grossPay = $basicPay + $allowance;
                $totalDed = SSS_CONTRIBUTION + PHILHEALTH_CONTRIBUTION + PAGIBIG_CONTRIBUTION + $lateDeduction + $cashAdvance;
                $netPay = $grossPay - $totalDed;
            }
            
            $payrollSummary[] = [
                'employee' => $emp,
                'days_worked' => $daysWorked,
                'late_deduction' => $lateDeduction,
                'gross_pay' => $grossPay,
                'total_deductions' => $totalDed,
                'net_pay' => $netPay
            ];
            
            $totalGrossSalary += $grossPay;
            $totalDeductions += $totalDed;
            $totalNetSalary += $netPay;
        }
        
        echo json_encode([
            'success' => true,
            'data' => [
                'payroll_summary' => $payrollSummary,
                'totals' => [
                    'total_gross_salary' => $totalGrossSalary,
                    'total_deductions' => $totalDeductions,
                    'total_net_salary' => $totalNetSalary
                ],
                'cutoff_start' => $cutoffStart,
                'cutoff_end' => $cutoffEnd
            ]
        ]);
        exit();
    }
    
    if ($_POST['action'] === 'update_record_type') {
        try {
            $userId = (int)$_POST['user_id'];
            $cutoffStart = $_POST['cutoff_start'];
            $cutoffEnd = $_POST['cutoff_end'];
            $recordType = $_POST['record_type'];
            
            $updateQuery = "UPDATE payroll_records SET record_type = ? 
                          WHERE user_id = ? AND cutoff_start = ? AND cutoff_end = ?";
            $stmt = $conn->prepare($updateQuery);
            $stmt->bind_param("siss", $recordType, $userId, $cutoffStart, $cutoffEnd);
            
            if ($stmt->execute()) {
                echo json_encode(['success' => true, 'message' => 'Record type updated successfully']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Error updating record type: ' . $stmt->error]);
            }
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => 'Exception: ' . $e->getMessage()]);
        }
        exit();
    }
    
    // Restore error handler
    restore_error_handler();
    
    // Get any buffered output (errors, warnings, etc.)
    $buffered = ob_get_clean();
    if ($buffered) {
        // If there was any unexpected output, it's an error
        error_log("Unexpected output in POST handler: " . $buffered);
        echo json_encode(['success' => false, 'message' => 'Server error: ' . substr($buffered, 0, 200)]);
        exit();
    }
}

// Database setup - moved after API handling
$conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS sss_number VARCHAR(20) DEFAULT NULL");
$conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS philhealth_number VARCHAR(20) DEFAULT NULL");
$conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS pagibig_number VARCHAR(20) DEFAULT NULL");

$conn->query("CREATE TABLE IF NOT EXISTS payroll_records (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    cutoff_start DATE NOT NULL,
    cutoff_end DATE NOT NULL,
    days_worked DECIMAL(5,2) DEFAULT 0,
    daily_rate DECIMAL(10,2) NOT NULL,
    basic_pay DECIMAL(10,2) DEFAULT 0,
    overtime_hours DECIMAL(5,2) DEFAULT 0,
    overtime_pay DECIMAL(10,2) DEFAULT 0,
    holiday_pay DECIMAL(10,2) DEFAULT 0,
    allowance DECIMAL(10,2) DEFAULT 0,
    gross_pay DECIMAL(10,2) DEFAULT 0,
    sss_deduction DECIMAL(10,2) DEFAULT 0,
    philhealth_deduction DECIMAL(10,2) DEFAULT 0,
    pagibig_deduction DECIMAL(10,2) DEFAULT 0,
    late_deduction DECIMAL(10,2) DEFAULT 0,
    cash_advance_deduction DECIMAL(10,2) DEFAULT 0,
    pagibig_loan_deduction DECIMAL(10,2) DEFAULT 0,
    sss_loan_deduction DECIMAL(10,2) DEFAULT 0,
    sss_salary_loan_deduction DECIMAL(10,2) DEFAULT 0,
    sss_calamity_loan_deduction DECIMAL(10,2) DEFAULT 0,
    pagibig_short_term_loan_deduction DECIMAL(10,2) DEFAULT 0,
    pagibig_calamity_loan_deduction DECIMAL(10,2) DEFAULT 0,
    total_deductions DECIMAL(10,2) DEFAULT 0,
    net_pay DECIMAL(10,2) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user_cutoff (user_id, cutoff_start, cutoff_end)
)");

// Add missing columns if they don't exist
$conn->query("ALTER TABLE payroll_records ADD COLUMN IF NOT EXISTS sss_salary_loan_deduction DECIMAL(10,2) DEFAULT 0");
$conn->query("ALTER TABLE payroll_records ADD COLUMN IF NOT EXISTS sss_calamity_loan_deduction DECIMAL(10,2) DEFAULT 0");
$conn->query("ALTER TABLE payroll_records ADD COLUMN IF NOT EXISTS pagibig_short_term_loan_deduction DECIMAL(10,2) DEFAULT 0");
$conn->query("ALTER TABLE payroll_records ADD COLUMN IF NOT EXISTS pagibig_calamity_loan_deduction DECIMAL(10,2) DEFAULT 0");

$conn->query("CREATE TABLE IF NOT EXISTS employee_loans (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    loan_type ENUM('cash_advance', 'pagibig', 'sss') NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    remaining_amount DECIMAL(10,2) NOT NULL,
    monthly_deduction DECIMAL(10,2) NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NULL,
    status ENUM('active', 'completed', 'cancelled') DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user_loan (user_id, status)
)");

$currentMonth = isset($_GET['month']) ? $_GET['month'] : date('Y-m');
$cutoffPeriod = isset($_GET['cutoff']) ? (int)$_GET['cutoff'] : (date('d') <= 13 ? 1 : 2);

$year = (int)substr($currentMonth, 0, 4);
$month = (int)substr($currentMonth, 5, 2);

if ($cutoffPeriod === 1) {
    // 29th of previous month to 13th of current month
    $prevMonth = $month - 1;
    $prevYear = $year;
    if ($prevMonth == 0) {
        $prevMonth = 12;
        $prevYear = $year - 1;
    }
    $cutoffStart = sprintf('%04d-%02d-29', $prevYear, $prevMonth);
    $cutoffEnd = sprintf('%04d-%02d-13', $year, $month);
} else {
    // 14th to 28th of current month
    $cutoffStart = sprintf('%04d-%02d-14', $year, $month);
    $cutoffEnd = sprintf('%04d-%02d-28', $year, $month);
}

$paymentDate = ($cutoffPeriod === 1) 
    ? sprintf('%04d-%02d-01', $month === 12 ? $year + 1 : $year, $month === 12 ? 1 : $month + 1)
    : sprintf('%04d-%02d-16', $month === 12 ? $year + 1 : $year, $month === 12 ? 1 : $month + 1);

if (isset($_GET['action']) && $_GET['action'] === 'print_payslip') {
    $userId = (int)$_GET['user_id'];
    $cutoffStart = $_GET['cutoff_start'];
    $cutoffEnd = $_GET['cutoff_end'];
    
    // Check if payroll record exists
    $query = "SELECT pr.*, u.first_name, u.last_name, u.role 
              FROM payroll_records pr 
              JOIN users u ON pr.user_id = u.id 
              WHERE pr.user_id = ? AND pr.cutoff_start = ? AND pr.cutoff_end = ?";
    $stmt = $conn->prepare($query);
    $stmt->bind_param("iss", $userId, $cutoffStart, $cutoffEnd);
    $stmt->execute();
    $result = $stmt->get_result();
    
    $row = $result->fetch_assoc();
    
    // Prevent printing if payroll record doesn't exist (status is pending)
    if (!$row) {
        die('<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cannot Print Payslip</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gray-50 flex items-center justify-center min-h-screen">
    <div class="bg-white rounded-lg shadow-lg p-8 max-w-md text-center">
        <div class="text-red-500 mb-4">
            <svg class="w-16 h-16 mx-auto" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"></path>
            </svg>
        </div>
        <h2 class="text-2xl font-bold text-gray-800 mb-2">Cannot Print Payslip</h2>
        <p class="text-gray-600 mb-6">The payslip cannot be printed because the payroll status is still <strong>Pending</strong>. Please save the payroll record first before attempting to print.</p>
        <button onclick="window.close()" class="px-6 py-2 bg-gray-600 text-white rounded-lg hover:bg-gray-700 transition-colors">
            Close Window
        </button>
    </div>
</body>
</html>');
    }
    
    if ($row) {
        // Output HTML for printing with Tailwind CSS styling
        ?>
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>Payslip - <?php echo htmlspecialchars($row['first_name'] . ' ' . $row['last_name']); ?></title>
            <script src="https://cdn.tailwindcss.com"></script>
            <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
            <style>
                body { font-family: 'Poppins', sans-serif; }
                @page {
                    size: auto;
                    margin: 0.5cm;
                }
                @media print { 
                    body { 
                        margin: 0; 
                        padding: 0;
                        background: white;
                        font-size: 12px;
                        line-height: 1.3;
                    }
                    .no-print { display: none !important; }
                    .max-w-lg {
                        max-width: 100% !important;
                        box-shadow: none !important;
                        border-radius: 0 !important;
                        padding: 15px !important;
                    }
                    .bg-gray-50 {
                        background: white !important;
                    }
                    .shadow-lg {
                        box-shadow: none !important;
                    }
                    .rounded-2xl {
                        border-radius: 0 !important;
                    }
                    h2 {
                        font-size: 16px !important;
                        margin-bottom: 2px !important;
                    }
                    h3 {
                        font-size: 13px !important;
                        margin-bottom: 4px !important;
                    }
                    p, span, div {
                        font-size: 12px !important;
                    }
                    .space-y-1 > * {
                        margin-top: 2px !important;
                        margin-bottom: 2px !important;
                    }
                    .mb-4 {
                        margin-bottom: 8px !important;
                    }
                    .mb-2 {
                        margin-bottom: 4px !important;
                    }
                    .py-2 {
                        padding-top: 4px !important;
                        padding-bottom: 4px !important;
                    }
                    .pt-2, .pt-4 {
                        padding-top: 4px !important;
                    }
                    .gap-4 {
                        gap: 8px !important;
                    }
                    /* Prevent page breaks inside important sections */
                    .border-t, .border-b {
                        page-break-inside: avoid;
                    }
                    /* Ensure the payslip fits on one page */
                    .max-w-lg > div {
                        page-break-inside: avoid;
                    }
                }
            </style>
        </head>
        <body class="bg-gray-50 p-4">
            <div class="max-w-lg mx-auto bg-white rounded-2xl shadow-lg p-4">
                <!-- Header -->
                <div class="text-center mb-4">
                    <h2 class="text-xl font-bold text-gray-800">TIN & MIG LPG GAS DEALER</h2>
                    <p class="text-gray-600">Payslip</p>
                </div>
                
                <!-- Employee Info -->
                <div class="space-y-1 mb-4">
                    <div class="flex justify-between">
                        <span class="text-gray-600">Employee Name:</span>
                        <span class="font-medium"><?php echo htmlspecialchars($row['first_name'] . ' ' . $row['last_name']); ?></span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-gray-600">Cutoff Period:</span>
                        <span class="font-medium"><?php echo date('M d', strtotime($row['cutoff_start'])); ?> - <?php echo date('d, Y', strtotime($row['cutoff_end'])); ?></span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-gray-600">Date Released:</span>
                        <span class="font-medium"><?php echo date('M d, Y'); ?></span>
                    </div>
                </div>
                
                <!-- Earnings Section -->
                <div class="border-t border-b border-gray-200 py-2 mb-2">
                    <h3 class="font-semibold text-gray-800 mb-2">EARNINGS</h3>
                    <div class="space-y-1">
                        <div class="flex justify-between">
                            <span class="text-gray-600">Daily Rate:</span>
                            <span>₱<?php echo number_format($row['daily_rate'], 2); ?></span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-600">Days Worked:</span>
                            <span><?php echo $row['days_worked']; ?></span>
                        </div>
                        <div class="flex justify-between font-medium">
                            <span>Basic Pay:</span>
                            <span>₱<?php echo number_format($row['basic_pay'], 2); ?></span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-600">Overtime Pay (<?php echo $row['overtime_hours']; ?> hrs):</span>
                            <span>₱<?php echo number_format($row['overtime_pay'], 2); ?></span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-600">Holiday Pay:</span>
                            <span>₱<?php echo number_format($row['holiday_pay'], 2); ?></span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-600">Allowance:</span>
                            <span>₱<?php echo number_format($row['allowance'], 2); ?></span>
                        </div>
                    </div>
                </div>
                
                <!-- Gross Pay -->
                <div class="flex justify-between font-bold text-lg text-green-600 mb-2">
                    <span>GROSS PAY:</span>
                    <span>₱<?php echo number_format($row['gross_pay'], 2); ?></span>
                </div>
                
                <!-- Deductions Section -->
                <div class="border-t border-b border-gray-200 py-2 mb-2">
                    <h3 class="font-semibold text-gray-800 mb-2">DEDUCTIONS</h3>
                    <div class="space-y-1">
                        <div class="flex justify-between">
                            <span class="text-gray-600">SSS Contribution:</span>
                            <span>₱<?php echo number_format($row['sss_deduction'], 2); ?></span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-600">PhilHealth:</span>
                            <span>₱<?php echo number_format($row['philhealth_deduction'], 2); ?></span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-600">Pag-IBIG:</span>
                            <span>₱<?php echo number_format($row['pagibig_deduction'], 2); ?></span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-600">Late Deduction:</span>
                            <span>₱<?php echo number_format($row['late_deduction'], 2); ?></span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-600">Cash Advance:</span>
                            <span>₱<?php echo number_format($row['cash_advance_deduction'], 2); ?></span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-600">Pag-IBIG Loan:</span>
                            <span>₱<?php echo number_format($row['pagibig_loan_deduction'], 2); ?></span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-600">SSS Loan:</span>
                            <span>₱<?php echo number_format($row['sss_loan_deduction'], 2); ?></span>
                        </div>
                        <?php if (($row['sss_salary_loan_deduction'] ?? 0) > 0): ?>
                        <div class="flex justify-between">
                            <span class="text-gray-600">SSS Salary Loan:</span>
                            <span>₱<?php echo number_format($row['sss_salary_loan_deduction'], 2); ?></span>
                        </div>
                        <?php endif; ?>
                        <?php if (($row['sss_calamity_loan_deduction'] ?? 0) > 0): ?>
                        <div class="flex justify-between">
                            <span class="text-gray-600">SSS Calamity Loan:</span>
                            <span>₱<?php echo number_format($row['sss_calamity_loan_deduction'], 2); ?></span>
                        </div>
                        <?php endif; ?>
                        <?php if (($row['pagibig_short_term_loan_deduction'] ?? 0) > 0): ?>
                        <div class="flex justify-between">
                            <span class="text-gray-600">Pag-IBIG Short Term:</span>
                            <span>₱<?php echo number_format($row['pagibig_short_term_loan_deduction'], 2); ?></span>
                        </div>
                        <?php endif; ?>
                        <?php if (($row['pagibig_calamity_loan_deduction'] ?? 0) > 0): ?>
                        <div class="flex justify-between">
                            <span class="text-gray-600">Pag-IBIG Calamity:</span>
                            <span>₱<?php echo number_format($row['pagibig_calamity_loan_deduction'], 2); ?></span>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                
                <!-- Net Pay -->
                <div class="flex justify-between font-bold text-lg text-gray-800 border-t-2 border-gray-800 pt-2 mb-2">
                    <span>NET PAY:</span>
                    <span class="text-green-600">₱<?php echo number_format($row['net_pay'], 2); ?></span>
                </div>
                
                <!-- Signatures -->
                <div class="grid grid-cols-2 gap-4 pt-2 border-t border-gray-200">
                    <div>
                        <p class="text-sm text-gray-600 mb-1">Prepared By:</p>
                        <p class="font-medium text-gray-800">Admin</p>
                        <div class="border-b border-gray-300 mt-1"></div>
                    </div>
                    <div>
                        <p class="text-sm text-gray-600 mb-1">Received By:</p>
                        <p class="font-medium text-gray-800"><?php echo htmlspecialchars($row['first_name'] . ' ' . $row['last_name']); ?></p>
                        <div class="border-b border-gray-300 mt-1"></div>
                    </div>
                </div>
            </div>
            
            <div class="text-center mt-1 no-print">
                <button onclick="window.print()" class="px-4 py-1 bg-blue-600 text-white rounded hover:bg-blue-700 transition-colors text-sm">
                    Print Payslip
                </button>
            </div>
            
            <script>window.print();</script>
        </body>
        </html>
        <?php
        exit();
    } else {
        die('Payslip not found');
    }
}

$employeesQuery = "SELECT id, first_name, last_name, role, salary, allowance 
                   FROM users WHERE is_active = 1 AND role != 'admin' ORDER BY last_name, first_name";
$employees = $conn->query($employeesQuery)->fetch_all(MYSQLI_ASSOC);

$payrollData = [];
foreach ($employees as $emp) {
    $daysQuery = "SELECT 
                    COUNT(*) as days_worked,
                    SUM(CASE 
                        WHEN u.role IN ('cashier', 'rider') AND HOUR(a.time_in) > 8 THEN 1
                        WHEN u.role = 'officestaff' AND HOUR(a.time_in) > 8 THEN 1
                        WHEN u.role IN ('driver', 'pahinante') AND HOUR(a.time_in) > 5 THEN 1
                        WHEN u.role IN ('laborer', 'maintenance') AND HOUR(a.time_in) > 7 THEN 1
                        ELSE 0
                    END) as undertime_days,
                    SUM(
                        CASE 
                            WHEN a.time_in IS NOT NULL AND a.time_out IS NOT NULL THEN 
                                GREATEST(
                                    0,
                                    (TIMESTAMPDIFF(
                                        MINUTE,
                                        CONCAT(a.date, ' ', a.time_in),
                                        CONCAT(a.date, ' ', a.time_out)
                                    ) / 60) - 8
                                )
                            ELSE 0
                        END
                    ) as overtime_hours
                  FROM attendance a
                  JOIN users u ON a.user_id = u.id
                  WHERE a.user_id = ? AND a.date BETWEEN ? AND ? AND a.time_in IS NOT NULL";
    $daysStmt = $conn->prepare($daysQuery);
    $daysStmt->bind_param("iss", $emp['id'], $cutoffStart, $cutoffEnd);
    $daysStmt->execute();
    $daysResult = $daysStmt->get_result()->fetch_assoc();
    
    $payrollQuery = "SELECT * FROM payroll_records 
                     WHERE user_id = ? AND cutoff_start = ? AND cutoff_end = ?";
    $payrollStmt = $conn->prepare($payrollQuery);
    $payrollStmt->bind_param("iss", $emp['id'], $cutoffStart, $cutoffEnd);
    $payrollStmt->execute();
    $payrollResult = $payrollStmt->get_result();
    $existing = $payrollResult->num_rows > 0 ? $payrollResult->fetch_assoc() : null;
    
    // Get active cash advance from employee_loans if no existing payroll record
    $cashAdvanceFromLoans = 0;
    if (!$existing) {
        $cashAdvanceQuery = "SELECT SUM(remaining_amount) as total_cash_advance 
                             FROM employee_loans 
                             WHERE user_id = ? AND loan_type = 'cash_advance' AND status = 'active'";
        $cashAdvanceStmt = $conn->prepare($cashAdvanceQuery);
        $cashAdvanceStmt->bind_param("i", $emp['id']);
        $cashAdvanceStmt->execute();
        $cashAdvanceResult = $cashAdvanceStmt->get_result()->fetch_assoc();
        $cashAdvanceFromLoans = $cashAdvanceResult['total_cash_advance'] ?? 0;
        $cashAdvanceStmt->close();
    }
    
    $payrollData[] = [
        'employee' => $emp,
        'days_worked' => $daysResult ? ($daysResult['days_worked'] ?? 0) : 0,
        'undertime_days' => $daysResult ? ($daysResult['undertime_days'] ?? 0) : 0,
        'overtime_hours' => $daysResult ? ($daysResult['overtime_hours'] ?? 0) : 0,
        'existing' => $existing,
        'cash_advance_from_loans' => $cashAdvanceFromLoans
    ];
}

$monthOptions = '';
for ($i = 0; $i < 12; $i++) {
    $m = date('Y-m', strtotime("-$i months"));
    $selected = ($m === $currentMonth) ? 'selected' : '';
    $monthOptions .= "<option value='$m' $selected>" . date('F Y', strtotime($m)) . "</option>";
}

// Note: The record_type column is referenced but not defined. You may need to add it:
$conn->query("ALTER TABLE payroll_records ADD COLUMN IF NOT EXISTS record_type VARCHAR(20) DEFAULT 'saved'");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payroll - Admin</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <script>
        window.tailwind = window.tailwind || {};
        window.tailwind.config = {
            theme: {
                extend: {
                    fontFamily: { poppins: ['Poppins', 'sans-serif'] }
                }
            }
        };
    </script>
    <style>
        body { font-family: 'Poppins', sans-serif; }
        .fade-in { animation: fadeIn 0.3s ease-in-out; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }
    </style>
</head>
<body class="bg-gray-50 min-h-screen">
    <div class="flex h-screen overflow-hidden">
        <?php include '../includes/sidebar.php'; ?>

        <!-- Main Content -->
        <div class="flex-1 flex flex-col overflow-hidden">
            <!-- Top Navbar -->
            <header class="bg-white shadow-sm px-4 lg:px-6 py-3 lg:py-4 flex items-center justify-between gap-4">
                <div class="flex items-center flex-1 min-w-0">
                    <button id="sidebarToggle" class="lg:hidden p-2 rounded-lg hover:bg-gray-100 mr-3 flex-shrink-0">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/>
                        </svg>
                    </button>
                    <h1 class="text-xl font-bold text-gray-800">Payroll Management</h1>
                </div>
                <div class="flex items-center gap-4 flex-shrink-0">
                    <span class="text-sm text-gray-600">Payment Date: <strong><?php echo date('M d, Y', strtotime($paymentDate)); ?></strong></span>
                </div>
            </header>

            <!-- Payroll Content -->
            <main class="flex-1 overflow-y-auto p-6 bg-gray-50">
                <div class="bg-white rounded-2xl shadow-sm p-6 mb-6 fade-in">
                    <form method="GET" class="flex flex-wrap items-end gap-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Month</label>
                            <select name="month" class="px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none bg-white">
                                <?php echo $monthOptions; ?>
                            </select>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-2">Cutoff Period</label>
                            <select name="cutoff" class="px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none bg-white">
                                <option value="1" <?php echo $cutoffPeriod === 1 ? 'selected' : ''; ?>>29-13</option>
                                <option value="2" <?php echo $cutoffPeriod === 2 ? 'selected' : ''; ?>>14-28</option>
                            </select>
                        </div>
                        <button type="submit" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition-colors">Filter</button>
                    </form>
                </div>

                <div class="bg-white rounded-2xl shadow-sm overflow-hidden fade-in">
                    <div class="p-6 border-b border-gray-100 flex justify-between items-center">
                        <h2 class="text-lg font-semibold text-gray-800">
                            Payroll - <?php echo date('F d', strtotime($cutoffStart)); ?> to <?php echo date('d, Y', strtotime($cutoffEnd)); ?>
                        </h2>
                        <button onclick="generateAllPayslips()" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition-colors">
                            Generate All Payslips
                        </button>
                    </div>
                    <div class="px-6 pb-4 border-b border-gray-100">
                        <p class="text-sm text-gray-500">Default deductions: SSS ₱425, PhilHealth ₱125, Pag-IBIG ₱100 | Late deduction ₱87/day</p>
                    </div>
                    
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[1000px]">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase whitespace-nowrap">Employee</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase whitespace-nowrap">Role</th>
                                    <th class="px-4 py-3 text-center text-xs font-medium text-gray-500 uppercase whitespace-nowrap">Days Worked</th>
                                    <th class="px-4 py-3 text-center text-xs font-medium text-gray-500 uppercase whitespace-nowrap">Late Deduction</th>
                                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase whitespace-nowrap">Gross Pay</th>
                                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase whitespace-nowrap">Total Deductions</th>
                                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase whitespace-nowrap">Net Pay</th>
                                    <th class="px-4 py-3 text-center text-xs font-medium text-gray-500 uppercase whitespace-nowrap">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php foreach ($payrollData as $data): ?>
                                <?php 
                                    $emp = $data['employee'];
                                    $existing = $data['existing'];
                                    $dailyRate = $existing ? $existing['daily_rate'] : (float)$emp['salary'];
                                    $allowance = $existing ? $existing['allowance'] : (float)$emp['allowance'];
                                    $overtimeHours = $existing ? $existing['overtime_hours'] : (float)($data['overtime_hours'] ?? 0);
                                    $holidayPay = $existing ? $existing['holiday_pay'] : 0;
                                    $cashAdvance = $existing ? $existing['cash_advance_deduction'] : ($data['cash_advance_from_loans'] ?? 0);
                                    $pagibigLoan = $existing ? $existing['pagibig_loan_deduction'] : 0;
                                    $sssLoan = $existing ? $existing['sss_loan_deduction'] : 0;
                                    $daysWorked = $existing ? $existing['days_worked'] : $data['days_worked'];
                                    $basicPay = $daysWorked * $dailyRate;
                                    $overtimePay = $overtimeHours * $dailyRate * 1.25;
                                    $grossPay = $basicPay + $overtimePay + $holidayPay + $allowance;
                                    $lateDeduction = $data['undertime_days'] * 87;
                                    $totalDeductions = 425 + 125 + 100 + $lateDeduction + $cashAdvance + $pagibigLoan + $sssLoan;
                                    $netPay = $grossPay - $totalDeductions;
                                ?>
                                <tr class="hover:bg-gray-50 transition-colors" 
                                    data-user-id="<?php echo $emp['id']; ?>"
                                    data-daily-rate="<?php echo $dailyRate; ?>"
                                    data-allowance="<?php echo $allowance; ?>"
                                    data-overtime-hours="<?php echo $overtimeHours; ?>"
                                    data-holiday-pay="<?php echo $holidayPay; ?>"
                                    data-cash-advance="<?php echo $cashAdvance; ?>"
                                    data-pagibig-loan="<?php echo $pagibigLoan; ?>"
                                    data-sss-loan="<?php echo $sssLoan; ?>"
                                    data-undertime-days="<?php echo $data['undertime_days']; ?>"
                                    data-sss-salary-loan="<?php echo $existing ? ($existing['sss_salary_loan_deduction'] ?? 0) : 0; ?>"
                                    data-sss-calamity-loan="<?php echo $existing ? ($existing['sss_calamity_loan_deduction'] ?? 0) : 0; ?>"
                                    data-pagibig-short-term-loan="<?php echo $existing ? ($existing['pagibig_short_term_loan_deduction'] ?? 0) : 0; ?>"
                                    data-pagibig-calamity-loan="<?php echo $existing ? ($existing['pagibig_calamity_loan_deduction'] ?? 0) : 0; ?>"
                                    data-sss-deduction="<?php echo $existing ? $existing['sss_deduction'] : 425; ?>"
                                    data-philhealth-deduction="<?php echo $existing ? $existing['philhealth_deduction'] : 125; ?>"
                                    data-pagibig-deduction="<?php echo $existing ? $existing['pagibig_deduction'] : 100; ?>"
                                    data-late-deduction="<?php echo $existing ? $existing['late_deduction'] : ($data['undertime_days'] * 87); ?>">
                                    <td class="px-4 py-4">
                                        <div class="flex items-center gap-3">
                                            <div class="w-10 h-10 rounded-full bg-blue-500 flex items-center justify-center text-white font-medium">
                                                <?php echo strtoupper(substr($emp['first_name'], 0, 1) . substr($emp['last_name'], 0, 1)); ?>
                                            </div>
                                            <div>
                                                <p class="font-medium text-gray-800"><?php echo htmlspecialchars($emp['first_name'] . ' ' . $emp['last_name']); ?></p>
                                                <p class="text-sm text-gray-500"><?php echo $existing ? 'Saved' : 'Pending'; ?></p>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-4 py-4 text-sm text-gray-600"><?php echo ucfirst($emp['role']); ?></td>
                                    <td class="px-4 py-4 text-center">
                                        <input type="number" step="0.5" min="0" 
                                            data-field="days_worked" 
                                            value="<?php echo $daysWorked; ?>"
                                            class="w-20 text-center px-2 py-1 border border-gray-300 rounded focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                                    </td>
                                    <td class="px-4 py-4 text-center">
                                        <input type="number" step="0.01" min="0" 
                                            data-field="late_deduction" 
                                            value="<?php echo $existing ? $existing['late_deduction'] : ($data['undertime_days'] * 87); ?>"
                                            class="w-24 text-center px-2 py-1 border border-gray-300 rounded focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none">
                                    </td>
                                    <td class="px-4 py-4 text-right font-medium text-green-600 whitespace-nowrap">₱<?php echo number_format($grossPay, 2); ?></td>
                                    <td class="px-4 py-4 text-right font-medium text-red-600 whitespace-nowrap">₱<?php echo number_format($totalDeductions, 2); ?></td>
                                    <td class="px-4 py-4 text-right font-bold text-gray-800 whitespace-nowrap">₱<?php echo number_format($netPay, 2); ?></td>
                                    <td class="px-4 py-4 text-center">
                                        <div class="flex items-center justify-center gap-1">
                                            <button onclick="openEditModal(<?php echo $emp['id']; ?>)" 
                                                class="p-2 bg-green-600 text-white rounded hover:bg-green-700 transition-colors" title="Edit Payroll">
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path>
                                                </svg>
                                            </button>
                                            <button onclick="viewTimeVerification(<?php echo $emp['id']; ?>)" 
                                                class="p-2 bg-purple-600 text-white rounded hover:bg-purple-700 transition-colors" title="Time Verification">
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                                                </svg>
                                            </button>
                                            <button onclick="viewFullDetails(<?php echo $emp['id']; ?>)" 
                                                class="p-2 bg-blue-600 text-white rounded hover:bg-blue-700 transition-colors" title="View Details">
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path>
                                                </svg>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Payment History Section -->
                <div class="bg-white rounded-2xl shadow-sm overflow-hidden fade-in mt-6 relative z-0">
                    <div class="p-6 border-b border-gray-100 flex justify-between items-center bg-white">
                        <h2 class="text-lg font-semibold text-gray-800">Payment History</h2>
                        <span class="text-sm text-gray-500">All processed payslips</span>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[1000px]">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase whitespace-nowrap">Employee</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase whitespace-nowrap">Cutoff Period</th>
                                    <th class="px-4 py-3 text-center text-xs font-medium text-gray-500 uppercase whitespace-nowrap">Days Worked</th>
                                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase whitespace-nowrap">Gross Pay</th>
                                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase whitespace-nowrap">Total Deductions</th>
                                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase whitespace-nowrap">Net Pay</th>
                                    <th class="px-4 py-3 text-center text-xs font-medium text-gray-500 uppercase whitespace-nowrap">Date Processed</th>
                                    <th class="px-4 py-3 text-center text-xs font-medium text-gray-500 uppercase whitespace-nowrap">Action</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php
                                // Fetch only printed payslip records with employee names
                                $historyQuery = "SELECT pr.*, u.first_name, u.last_name, u.role 
                                                 FROM payroll_records pr 
                                                 JOIN users u ON pr.user_id = u.id 
                                                 WHERE pr.record_type = 'printed'
                                                 ORDER BY pr.created_at DESC, pr.cutoff_start DESC 
                                                 LIMIT 100";
                                $historyResult = $conn->query($historyQuery);
                                $historyRecords = $historyResult ? $historyResult->fetch_all(MYSQLI_ASSOC) : [];
                                
                                if (empty($historyRecords)): ?>
                                <tr>
                                    <td colspan="8" class="px-4 py-8 text-center text-gray-500">
                                        No payment history found. Payslips will appear here after printing.
                                    </td>
                                </tr>
                                <?php else: 
                                    foreach ($historyRecords as $record): 
                                        $totalDeductions = $record['sss_deduction'] + $record['philhealth_deduction'] + 
                                                          $record['pagibig_deduction'] + $record['late_deduction'] + 
                                                          $record['cash_advance_deduction'] + $record['pagibig_loan_deduction'] + 
                                                          $record['sss_loan_deduction'] + ($record['sss_salary_loan_deduction'] ?? 0) + 
                                                          ($record['sss_calamity_loan_deduction'] ?? 0) + 
                                                          ($record['pagibig_short_term_loan_deduction'] ?? 0) + 
                                                          ($record['pagibig_calamity_loan_deduction'] ?? 0);
                                ?>
                                <tr class="hover:bg-gray-50 transition-colors">
                                    <td class="px-4 py-4">
                                        <div class="flex items-center gap-3">
                                            <div class="w-10 h-10 rounded-full bg-blue-500 flex items-center justify-center text-white font-medium">
                                                <?php echo strtoupper(substr($record['first_name'], 0, 1) . substr($record['last_name'], 0, 1)); ?>
                                            </div>
                                            <div>
                                                <p class="font-medium text-gray-800"><?php echo htmlspecialchars($record['first_name'] . ' ' . $record['last_name']); ?></p>
                                                <p class="text-sm text-gray-500"><?php echo ucfirst($record['role']); ?></p>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-4 py-4 text-sm text-gray-600">
                                        <?php echo date('M d', strtotime($record['cutoff_start'])); ?> - <?php echo date('d, Y', strtotime($record['cutoff_end'])); ?>
                                    </td>
                                    <td class="px-4 py-4 text-center text-sm text-gray-600">
                                        <?php echo $record['days_worked']; ?> days
                                    </td>
                                    <td class="px-4 py-4 text-right font-medium text-green-600 whitespace-nowrap">
                                        ₱<?php echo number_format($record['gross_pay'], 2); ?>
                                    </td>
                                    <td class="px-4 py-4 text-right font-medium text-red-600 whitespace-nowrap">
                                        ₱<?php echo number_format($totalDeductions, 2); ?>
                                    </td>
                                    <td class="px-4 py-4 text-right font-bold text-gray-800 whitespace-nowrap">
                                        ₱<?php echo number_format($record['net_pay'], 2); ?>
                                    </td>
                                    <td class="px-4 py-4 text-center text-sm text-gray-600">
                                        <?php echo date('M d, Y', strtotime($record['created_at'])); ?>
                                    </td>
                                    <td class="px-4 py-4 text-center">
                                        <a href="?action=print_payslip&user_id=<?php echo $record['user_id']; ?>&cutoff_start=<?php echo $record['cutoff_start']; ?>&cutoff_end=<?php echo $record['cutoff_end']; ?>" 
                                           target="_blank"
                                           class="px-3 py-1 bg-blue-600 text-white text-sm rounded hover:bg-blue-700 transition-colors inline-flex items-center gap-1">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"></path>
                                            </svg>
                                            Reprint
                                        </a>
                                    </td>
                                </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <div id="payslipModal" class="fixed inset-0 bg-black/50 hidden z-50 flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl shadow-xl max-w-lg w-full max-h-[90vh] overflow-y-auto">
            <div class="p-6 border-b border-gray-100 flex justify-between items-center sticky top-0 bg-white">
                <h3 class="text-lg font-semibold text-gray-800">Payslip</h3>
                <button onclick="closePayslip()" class="text-gray-500 hover:text-gray-700">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                </button>
            </div>
            <div id="payslipContent" class="p-6">
            </div>
        </div>
    </div>

    <div id="editModal" class="fixed inset-0 bg-black/50 hidden z-50 flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl shadow-xl max-w-4xl w-full max-h-[90vh] overflow-y-auto">
            <div class="p-6 border-b border-gray-100 flex justify-between items-center sticky top-0 bg-white">
                <h3 class="text-lg font-semibold text-gray-800">Edit Payroll Details</h3>
                <button onclick="closeEditModal()" class="text-gray-500 hover:text-gray-700">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                </button>
            </div>
            <div id="editContent" class="p-6">
            </div>
        </div>
    </div>

    <div id="timeVerificationModal" class="fixed inset-0 bg-black/50 hidden z-50 flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl shadow-xl max-w-6xl w-full max-h-[90vh] overflow-y-auto">
            <div class="p-6 border-b border-gray-100 flex justify-between items-center sticky top-0 bg-white">
                <h3 class="text-lg font-semibold text-gray-800">Daily Time Verification</h3>
                <button onclick="closeTimeVerificationModal()" class="text-gray-500 hover:text-gray-700">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                </button>
            </div>
            <div id="timeVerificationContent" class="p-6">
            </div>
        </div>
    </div>

    <div id="payrollSummaryModal" class="fixed inset-0 bg-black/50 hidden z-50 flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl shadow-xl max-w-7xl w-full max-h-[90vh] overflow-y-auto">
            <div class="p-6 border-b border-gray-100 flex justify-between items-center sticky top-0 bg-white z-10">
                <h3 class="text-lg font-semibold text-gray-800">Complete Payroll Summary</h3>
                <button onclick="closePayrollSummaryModal()" class="text-gray-500 hover:text-gray-700">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                </button>
            </div>
            <div id="payrollSummaryContent" class="p-6">
            </div>
        </div>
    </div>

    <script>
        const cutoffStart = '<?php echo $cutoffStart; ?>';
        const cutoffEnd = '<?php echo $cutoffEnd; ?>';
        const adminUserName = '<?php echo htmlspecialchars(($_SESSION['user_first_name'] ?? '') . ' ' . ($_SESSION['user_last_name'] ?? '')); ?>';
        
        function getPayrollData(userId) {
            const row = document.querySelector(`tr[data-user-id="${userId}"]`);
            return {
                user_id: userId,
                cutoff_start: cutoffStart,
                cutoff_end: cutoffEnd,
                days_worked: parseFloat(row.querySelector('[data-field="days_worked"]').value) || 0,
                daily_rate: parseFloat(row.dataset.dailyRate) || 0,
                overtime_hours: parseFloat(row.dataset.overtimeHours) || 0,
                holiday_pay: parseFloat(row.dataset.holidayPay) || 0,
                allowance: parseFloat(row.dataset.allowance) || 0,
                cash_advance: parseFloat(row.dataset.cashAdvance) || 0,
                pagibig_loan: parseFloat(row.dataset.pagibigLoan) || 0,
                sss_loan: parseFloat(row.dataset.sssLoan) || 0,
                sss_salary_loan: parseFloat(row.dataset.sssSalaryLoan) || 0,
                sss_calamity_loan: parseFloat(row.dataset.sssCalamityLoan) || 0,
                pagibig_short_term_loan: parseFloat(row.dataset.pagibigShortTermLoan) || 0,
                pagibig_calamity_loan: parseFloat(row.dataset.pagibigCalamityLoan) || 0,
                sss_deduction: parseFloat(row.dataset.sssDeduction) || 425,
                philhealth_deduction: parseFloat(row.dataset.philhealthDeduction) || 125,
                pagibig_deduction: parseFloat(row.dataset.pagibigDeduction) || 100,
                late_deduction: parseFloat(row.querySelector('[data-field="late_deduction"]').value) || 0
            };
        }

        // Add listeners for dynamic calculation
        document.addEventListener('DOMContentLoaded', function() {
            document.querySelectorAll('input[data-field]').forEach(input => {
                input.addEventListener('input', function() {
                    updateRowCalculation(this.closest('tr'));
                });
            });
        });

        function updateRowCalculation(row) {
            const data = getPayrollData(row.dataset.userId);
            const basicPay = data.days_worked * data.daily_rate;
            const overtimePay = data.overtime_hours * data.daily_rate * 1.25;
            const grossPay = basicPay + overtimePay + data.holiday_pay + data.allowance;
            const totalDeductions = data.sss_deduction + data.philhealth_deduction + data.pagibig_deduction + data.late_deduction + data.cash_advance + data.pagibig_loan + data.sss_loan + data.sss_salary_loan + data.sss_calamity_loan + data.pagibig_short_term_loan + data.pagibig_calamity_loan;
            const netPay = grossPay - totalDeductions;

            // Update the display
            const cells = row.querySelectorAll('td');
            cells[4].textContent = '₱' + grossPay.toFixed(2); // Gross Pay
            cells[5].textContent = '₱' + totalDeductions.toFixed(2); // Total Deductions
            cells[6].textContent = '₱' + netPay.toFixed(2); // Net Pay
        }

        function savePayroll(userId) {
            const data = getPayrollData(userId);
            data.action = 'save_payroll';
            
            fetch('', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams(data)
            })
            .then(res => res.json())
            .then(result => {
                if (result.success) {
                    Swal.fire('Success', result.message, 'success').then(() => location.reload());
                } else {
                    Swal.fire('Error', result.message, 'error');
                }
            });
        }

        function viewTimeVerification(userId) {
            fetch('', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams({
                    action: 'get_time_verification',
                    user_id: userId,
                    cutoff_start: cutoffStart,
                    cutoff_end: cutoffEnd
                })
            })
            .then(res => res.json())
            .then(result => {
                if (result.success) {
                    showTimeVerificationModal(result.data);
                } else {
                    Swal.fire('Error', result.message, 'error');
                }
            });
        }

        function viewFullDetails(userId) {
            fetch('', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams({
                    action: 'get_payslip',
                    user_id: userId,
                    cutoff_start: cutoffStart,
                    cutoff_end: cutoffEnd
                })
            })
            .then(res => res.json())
            .then(result => {
                if (result.success) {
                    showFullDetailsModal(result.payslip);
                } else {
                    const row = document.querySelector(`tr[data-user-id="${userId}"]`);
                    const data = getPayrollData(userId);
                    const basicPay = data.days_worked * data.daily_rate;
                    const overtimePay = data.overtime_hours * data.daily_rate * 1.25;
                    const grossPay = basicPay + overtimePay + data.holiday_pay + data.allowance;
                    const totalDeductions = data.sss_deduction + data.philhealth_deduction + data.pagibig_deduction + data.late_deduction + data.cash_advance + data.pagibig_loan + data.sss_loan + data.sss_salary_loan + data.sss_calamity_loan + data.pagibig_short_term_loan + data.pagibig_calamity_loan;
                    const netPay = grossPay - totalDeductions;
                    const fullName = row.querySelector('p.font-medium')?.textContent?.trim() || '';
                    const nameParts = fullName.split(' ');
                    
                    showFullDetailsModal({
                        first_name: nameParts[0] || '',
                        last_name: nameParts.slice(1).join(' ') || '',
                        cutoff_start: cutoffStart,
                        cutoff_end: cutoffEnd,
                        days_worked: data.days_worked,
                        daily_rate: data.daily_rate,
                        basic_pay: basicPay,
                        overtime_hours: data.overtime_hours,
                        overtime_pay: overtimePay,
                        holiday_pay: data.holiday_pay,
                        allowance: data.allowance,
                        gross_pay: grossPay,
                        sss_deduction: data.sss_deduction,
                        philhealth_deduction: data.philhealth_deduction,
                        pagibig_deduction: data.pagibig_deduction,
                        late_deduction: data.late_deduction,
                        cash_advance_deduction: data.cash_advance,
                        pagibig_loan_deduction: data.pagibig_loan + data.pagibig_short_term_loan + data.pagibig_calamity_loan,
                        sss_loan_deduction: data.sss_loan + data.sss_salary_loan + data.sss_calamity_loan,
                        total_deductions: totalDeductions,
                        net_pay: netPay
                    });
                }
            });
        }

        function viewPayslip(userId, cutoffStart, cutoffEnd) {
            fetch('', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams({
                    action: 'get_payslip',
                    user_id: userId,
                    cutoff_start: cutoffStart,
                    cutoff_end: cutoffEnd
                })
            })
            .then(res => res.json())
            .then(result => {
                if (result.success) {
                    showFullDetailsModal(result.payslip);
                } else {
                    Swal.fire('Error', result.message, 'error');
                }
            });
        }

        function generateAllPayslips() {
            Swal.fire({
                title: 'Generate All Payslips',
                text: 'Generating complete payroll summary for all employees...',
                allowOutsideClick: false,
                didOpen: () => {
                    Swal.showLoading();
                }
            });

            fetch('', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams({
                    action: 'generate_all_payslips',
                    cutoff_start: cutoffStart,
                    cutoff_end: cutoffEnd
                })
            })
            .then(res => res.json())
            .then(result => {
                if (result.success) {
                    Swal.close();
                    showPayrollSummaryModal(result.data);
                } else {
                    Swal.fire('Error', 'Failed to generate payroll summary', 'error');
                }
            })
            .catch(error => {
                Swal.fire('Error', 'An error occurred while generating payroll summary', 'error');
                console.error(error);
            });
        }

        function showFullDetailsModal(data) {
            const modal = document.getElementById('payslipModal');
            const content = document.getElementById('payslipContent');
            
            content.innerHTML = `
                <style>
                    @media print {
                        body * {
                            visibility: hidden;
                        }
                        #payslipModal, #payslipModal *, #payslipContent, #payslipContent * {
                            visibility: visible;
                        }
                        #payslipModal {
                            position: absolute;
                            left: 0;
                            top: 0;
                            width: 100%;
                            height: 100%;
                            background: white !important;
                            display: flex;
                            align-items: flex-start;
                            justify-content: center;
                            padding: 20px;
                        }
                        #payslipModal > div {
                            max-width: 100% !important;
                            max-height: none !important;
                            overflow: visible !important;
                            width: 100%;
                            box-shadow: none !important;
                        }
                        #payslipModal .border-b.border-gray-100.sticky {
                            display: none !important;
                        }
                        #payslipContent button {
                            display: none !important;
                        }
                        #payslipContent {
                            max-width: 100%;
                            padding: 0;
                        }
                    }
                </style>
                <div class="text-center mb-6">
                    <h2 class="text-xl font-bold text-gray-800">TIN & MIG LPG GAS DEALER</h2>
                    <p class="text-gray-600">Payslip</p>
                </div>
                
                <div class="space-y-2 mb-6">
                    <div class="flex justify-between">
                        <span class="text-gray-600">Employee Name:</span>
                        <span class="font-medium">${data.first_name} ${data.last_name}</span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-gray-600">Cutoff Period:</span>
                        <span class="font-medium">${new Date(data.cutoff_start).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })} to ${new Date(data.cutoff_end).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })}</span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-gray-600">Date Released:</span>
                        <span class="font-medium">${new Date().toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })}</span>
                    </div>
                </div>
                
                <div class="border-t border-b border-gray-200 py-4 mb-4">
                    <h3 class="font-semibold text-gray-800 mb-3">EARNINGS</h3>
                    <div class="space-y-2">
                        <div class="flex justify-between">
                            <span class="text-gray-600">Daily Rate:</span>
                            <span>₱${parseFloat(data.daily_rate).toFixed(2)}</span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-600">Days Worked:</span>
                            <span>${data.days_worked}</span>
                        </div>
                        <div class="flex justify-between font-medium">
                            <span>Basic Pay:</span>
                            <span>₱${parseFloat(data.basic_pay).toFixed(2)}</span>
                        </div>
                        <div class="flex justify-between">
                            <span>Overtime Pay (${data.overtime_hours} hrs):</span>
                            <span>₱${parseFloat(data.overtime_pay || 0).toFixed(2)}</span>
                        </div>
                        <div class="flex justify-between">
                            <span>Holiday Pay:</span>
                            <span>₱${parseFloat(data.holiday_pay || 0).toFixed(2)}</span>
                        </div>
                        <div class="flex justify-between">
                            <span>Allowance:</span>
                            <span>₱${parseFloat(data.allowance).toFixed(2)}</span>
                        </div>
                    </div>
                </div>
                
                <div class="flex justify-between font-bold mb-4">
                    <span>GROSS PAY:</span>
                    <span>₱${parseFloat(data.gross_pay).toFixed(2)}</span>
                </div>
                
                <div class="border-t border-b border-gray-200 py-4 mb-4">
                    <h3 class="font-semibold text-gray-800 mb-3">DEDUCTIONS</h3>
                    <div class="space-y-2">
                        <div class="flex justify-between">
                            <span class="text-gray-600">SSS Contribution:</span>
                            <span>₱${parseFloat(data.sss_deduction || 425).toFixed(2)}</span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-600">PhilHealth:</span>
                            <span>₱${parseFloat(data.philhealth_deduction || 125).toFixed(2)}</span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-600">Pag-IBIG:</span>
                            <span>₱${parseFloat(data.pagibig_deduction || 100).toFixed(2)}</span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-600">Late Deduction:</span>
                            <span>₱${parseFloat(data.late_deduction || 0).toFixed(2)}</span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-600">Cash Advance:</span>
                            <span>₱${parseFloat(data.cash_advance_deduction || 0).toFixed(2)}</span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-600">Pag-IBIG Loan:</span>
                            <span>₱${parseFloat(data.pagibig_loan_deduction || 0).toFixed(2)}</span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-600">SSS Loan:</span>
                            <span>₱${parseFloat(data.sss_loan_deduction || 0).toFixed(2)}</span>
                        </div>
                    </div>
                </div>
                
                <div class="flex justify-between font-bold text-lg mb-4">
                    <span>NET PAY:</span>
                    <span class="text-green-600">₱${parseFloat(data.net_pay).toFixed(2)}</span>
                </div>
                
                <div class="grid grid-cols-2 gap-4 pt-4 border-t border-gray-200">
                    <div>
                        <p class="text-sm text-gray-600 mb-1">Prepared By:</p>
                        <p class="font-medium text-gray-800">${adminUserName || 'Admin'}</p>
                        <div class="border-b border-gray-300 mt-1"></div>
                    </div>
                    <div>
                        <p class="text-sm text-gray-600 mb-1">Received By:</p>
                        <p class="font-medium text-gray-800">${data.first_name} ${data.last_name}</p>
                        <div class="border-b border-gray-300 mt-1"></div>
                    </div>
                </div>
                
                <button onclick="printAndSavePayslip()" class="w-full mt-6 px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition-colors">
                    Print Payslip
                </button>
            `;
            
            // Store payslip data as data attributes for saving
            content.dataset.userId = data.user_id;
            content.dataset.daysWorked = data.days_worked;
            content.dataset.dailyRate = data.daily_rate;
            content.dataset.overtimeHours = data.overtime_hours;
            content.dataset.holidayPay = data.holiday_pay;
            content.dataset.allowance = data.allowance;
            content.dataset.cashAdvance = data.cash_advance_deduction || data.cash_advance || 0;
            content.dataset.pagibigLoan = data.pagibig_loan_deduction || 0;
            content.dataset.sssLoan = data.sss_loan_deduction || 0;
            content.dataset.sssSalaryLoan = data.sss_salary_loan_deduction || 0;
            content.dataset.sssCalamityLoan = data.sss_calamity_loan_deduction || 0;
            content.dataset.pagibigShortTermLoan = data.pagibig_short_term_loan_deduction || 0;
            content.dataset.pagibigCalamityLoan = data.pagibig_calamity_loan_deduction || 0;
            content.dataset.sssDeduction = data.sss_deduction || 425;
            content.dataset.philhealthDeduction = data.philhealth_deduction || 125;
            content.dataset.pagibigDeduction = data.pagibig_deduction || 100;
            content.dataset.lateDeduction = data.late_deduction || 0;
            
            modal.classList.remove('hidden');
        }

        function closePayslip() {
            document.getElementById('payslipModal').classList.add('hidden');
        }

        function printAndSavePayslip() {
            // Check if payroll record exists (status is not pending)
            const userId = document.querySelector('#payslipContent').dataset.userId;
            const checkData = {
                action: 'get_payslip',
                user_id: userId,
                cutoff_start: cutoffStart,
                cutoff_end: cutoffEnd
            };
            
            // First check if payroll record exists
            fetch('', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams(checkData)
            })
            .then(res => res.json())
            .then(checkResult => {
                if (!checkResult.success) {
                    // Payroll record doesn't exist (status is pending)
                    Swal.fire({
                        icon: 'error',
                        title: 'Cannot Print Payslip',
                        text: 'The payslip cannot be printed because the payroll status is still Pending. Please save the payroll record first before attempting to print.',
                        confirmButtonColor: '#dc2626'
                    });
                    return;
                }
                
                // Payroll record exists, proceed with saving and printing
                // Get the current payslip data from the modal
                const payslipData = {
                    action: 'save_payroll',
                    user_id: userId,
                    cutoff_start: cutoffStart,
                    cutoff_end: cutoffEnd,
                    days_worked: document.querySelector('#payslipContent').dataset.daysWorked || 0,
                    daily_rate: document.querySelector('#payslipContent').dataset.dailyRate || 0,
                    overtime_hours: document.querySelector('#payslipContent').dataset.overtimeHours || 0,
                    holiday_pay: document.querySelector('#payslipContent').dataset.holidayPay || 0,
                    allowance: document.querySelector('#payslipContent').dataset.allowance || 0,
                    cash_advance: document.querySelector('#payslipContent').dataset.cashAdvance || 0,
                    pagibig_loan: document.querySelector('#payslipContent').dataset.pagibigLoan || 0,
                    sss_loan: document.querySelector('#payslipContent').dataset.sssLoan || 0,
                    sss_salary_loan_deduction: document.querySelector('#payslipContent').dataset.sssSalaryLoan || 0,
                    sss_calamity_loan_deduction: document.querySelector('#payslipContent').dataset.sssCalamityLoan || 0,
                    pagibig_short_term_loan_deduction: document.querySelector('#payslipContent').dataset.pagibigShortTermLoan || 0,
                    pagibig_calamity_loan_deduction: document.querySelector('#payslipContent').dataset.pagibigCalamityLoan || 0,
                    sss_deduction: document.querySelector('#payslipContent').dataset.sssDeduction || 425,
                    philhealth_deduction: document.querySelector('#payslipContent').dataset.philhealthDeduction || 125,
                    pagibig_deduction: document.querySelector('#payslipContent').dataset.pagibigDeduction || 100,
                    late_deduction: document.querySelector('#payslipContent').dataset.lateDeduction || 0
                };

                // Save to database first
                fetch('', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: new URLSearchParams(payslipData)
                })
                .then(res => res.json())
                .then(result => {
                    if (result.success) {
                        // Update record_type to 'printed' after successful save
                        const updateData = {
                            action: 'update_record_type',
                            user_id: userId,
                            cutoff_start: cutoffStart,
                            cutoff_end: cutoffEnd,
                            record_type: 'printed'
                        };
                        
                        fetch('', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                            body: new URLSearchParams(updateData)
                        })
                        .then(updateRes => updateRes.json())
                        .then(updateResult => {
                            // Trigger print dialog after updating record type
                            window.print();
                            
                            // Show success message
                            Swal.fire({
                                icon: 'success',
                                title: 'Payslip Saved!',
                                text: 'The payslip has been printed and saved to the payment history.',
                                confirmButtonColor: '#2563eb',
                                timer: 3000,
                                timerProgressBar: true
                            }).then(() => {
                                // Reload page to show updated payment history
                                location.reload();
                            });
                        })
                        .catch(updateError => {
                            console.error('Error updating record type:', updateError);
                            // Still print even if record type update fails
                            window.print();
                            Swal.fire({
                                icon: 'warning',
                                title: 'Payslip Printed',
                                text: 'The payslip was printed but may not appear in payment history.',
                                confirmButtonColor: '#f59e0b'
                            });
                        });
                    } else {
                        Swal.fire('Error', 'Failed to save payslip: ' + result.message, 'error');
                    }
                })
                .catch(error => {
                    console.error('Error saving payslip:', error);
                    // Still try to print even if save fails
                    window.print();
                    Swal.fire('Warning', 'Payslip printed but may not have been saved to history.', 'warning');
                });
            });
        }

        function closeEditModal() {
            document.getElementById('editModal').classList.add('hidden');
        }

        function closeTimeVerificationModal() {
            document.getElementById('timeVerificationModal').classList.add('hidden');
        }

        function closePayrollSummaryModal() {
            document.getElementById('payrollSummaryModal').classList.add('hidden');
        }

        function showPayrollSummaryModal(data) {
            const modal = document.getElementById('payrollSummaryModal');
            const content = document.getElementById('payrollSummaryContent');
            
            const payrollSummary = data.payroll_summary;
            const totals = data.totals;
            const cutoffStart = data.cutoff_start;
            const cutoffEnd = data.cutoff_end;
            
            let tableRows = '';
            payrollSummary.forEach((item, index) => {
                const emp = item.employee;
                const rowClass = index % 2 === 0 ? 'bg-white' : 'bg-gray-50';
                tableRows += `
                    <tr class="${rowClass} hover:bg-blue-50 transition-colors">
                        <td class="px-2 py-1">
                            <div class="flex items-center gap-2">
                                <div class="w-6 h-6 rounded-full bg-blue-500 flex items-center justify-center text-white font-medium text-xs">
                                    ${emp.first_name.charAt(0)}${emp.last_name.charAt(0)}
                                </div>
                                <span class="font-medium text-gray-800 text-sm">${emp.first_name} ${emp.last_name}</span>
                            </div>
                         </td>
                        <td class="px-2 py-1 text-xs text-gray-600">${emp.role.charAt(0).toUpperCase() + emp.role.slice(1)}</td>
                        <td class="px-2 py-1 text-center font-medium text-gray-800 text-sm">${item.days_worked}</td>
                        <td class="px-2 py-1 text-center text-red-600 text-sm">₱${item.late_deduction.toFixed(2)}</td>
                        <td class="px-2 py-1 text-right font-medium text-green-600 text-sm">₱${item.gross_pay.toFixed(2)}</td>
                        <td class="px-2 py-1 text-right font-medium text-red-600 text-sm">₱${item.total_deductions.toFixed(2)}</td>
                        <td class="px-2 py-1 text-right font-bold text-gray-800 text-sm">₱${item.net_pay.toFixed(2)}</td>
                     </tr>
                `;
            });
            
            content.innerHTML = `
                <style>
                    @page {
                        size: landscape;
                        margin: 0.0cm;
                    }
                    @media print {
                        body * {
                            visibility: hidden;
                        }
                        #payrollSummaryModal, #payrollSummaryModal *, #payrollSummaryContent, #payrollSummaryContent * {
                            visibility: visible;
                        }
                        #payrollSummaryModal {
                            position: absolute;
                            left: 0;
                            top: 0;
                            width: 100%;
                            height: 100%;
                            background: white !important;
                            display: flex;
                            align-items: flex-start;
                            justify-content: center;
                            padding: 20px;
                        }
                        #payrollSummaryModal > div {
                            max-width: 100% !important;
                            max-height: none !important;
                            overflow: visible !important;
                            width: 100%;
                            box-shadow: none !important;
                        }
                        #payrollSummaryModal .border-b.border-gray-100.sticky {
                            display: none !important;
                        }
                        #payrollSummaryContent button {
                            display: none !important;
                        }
                        #payrollSummaryContent {
                            max-width: 100%;
                            padding: 0;
                        }
                    }
                </style>
                
                <div class="space-y-2">
                    <!-- Header -->
                    <div class="text-center border-b border-gray-200 pb-2">
                        <h2 class="text-xl font-bold text-gray-800">TIN & MIG LPG GAS DEALER</h2>
                        <p class="text-base text-gray-600 mt-1">Complete Payroll Summary</p>
                        <p class="text-xs text-gray-500 mt-1">
                            Cutoff Period: ${new Date(cutoffStart).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })} to ${new Date(cutoffEnd).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })}
                        </p>
                        <p class="text-xs text-gray-500">Date Generated: ${new Date().toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })}</p>
                    </div>
                    
                    <!-- Payroll Table -->
                    <div class="overflow-x-auto border border-gray-200 rounded-lg">
                        <table class="w-full">
                            <thead class="bg-gradient-to-r from-blue-600 to-blue-700 text-white">
                                <tr>
                                    <th class="px-2 py-1 text-left text-xs font-semibold uppercase tracking-wider">Employee</th>
                                    <th class="px-2 py-1 text-left text-xs font-semibold uppercase tracking-wider">Role</th>
                                    <th class="px-2 py-1 text-center text-xs font-semibold uppercase tracking-wider">Days Worked</th>
                                    <th class="px-2 py-1 text-center text-xs font-semibold uppercase tracking-wider">Late Deduction</th>
                                    <th class="px-2 py-1 text-right text-xs font-semibold uppercase tracking-wider">Gross Pay</th>
                                    <th class="px-2 py-1 text-right text-xs font-semibold uppercase tracking-wider">Total Deductions</th>
                                    <th class="px-2 py-1 text-right text-xs font-semibold uppercase tracking-wider">Net Pay</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200">
                                ${tableRows}
                            </tbody>
                        </table>
                    </div>
                    
                    <!-- Total Salary Summary -->
                    <div class="bg-gradient-to-r from-gray-50 to-gray-100 rounded-lg border border-gray-200 p-2">
                        <h3 class="text-sm font-semibold text-gray-800 mb-2 text-center">Total Salary Summary</h3>
                        <div class="grid grid-cols-3 gap-2">
                            <div class="text-center p-2 bg-white rounded-lg shadow-sm">
                                <p class="text-xs text-gray-600 mb-1">Total Gross Salary</p>
                                <p class="text-lg font-bold text-green-600">₱${totals.total_gross_salary.toFixed(2)}</p>
                            </div>
                            <div class="text-center p-2 bg-white rounded-lg shadow-sm">
                                <p class="text-xs text-gray-600 mb-1">Total Deductions</p>
                                <p class="text-lg font-bold text-red-600">₱${totals.total_deductions.toFixed(2)}</p>
                            </div>
                            <div class="text-center p-2 bg-white rounded-lg shadow-sm">
                                <p class="text-xs text-gray-600 mb-1">Total Net Salary Payout</p>
                                <p class="text-lg font-bold text-blue-600">₱${totals.total_net_salary.toFixed(2)}</p>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Print Button -->
                    <div class="flex justify-center gap-4 pt-2 border-t border-gray-200">
                        <button onclick="window.print()" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition-colors flex items-center gap-2 text-sm">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"></path>
                            </svg>
                            Print Payroll Report
                        </button>
                        <button onclick="closePayrollSummaryModal()" class="px-4 py-2 bg-gray-200 text-gray-700 rounded-lg hover:bg-gray-300 transition-colors text-sm">
                            Close
                        </button>
                    </div>
                </div>
            `;
            
            modal.classList.remove('hidden');
        }

        function openEditModal(userId) {
            const data = getPayrollData(userId);
            const modal = document.getElementById('editModal');
            const content = document.getElementById('editContent');
            
            content.innerHTML = `
                <form id="editForm" class="space-y-6">
                    <div class="grid grid-cols-2 gap-6">
                        <!-- Employee Info -->
                        <div class="col-span-2">
                            <h4 class="font-semibold text-gray-800 mb-3">Employee Information</h4>
                            <div class="grid grid-cols-2 gap-4">
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Employee ID</label>
                                    <input type="text" value="${data.user_id}" readonly class="w-full px-3 py-2 bg-gray-100 border border-gray-300 rounded-lg">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Cutoff Period</label>
                                    <input type="text" value="${new Date(data.cutoff_start).toLocaleDateString()} - ${new Date(data.cutoff_end).toLocaleDateString()}" readonly class="w-full px-3 py-2 bg-gray-100 border border-gray-300 rounded-lg">
                                </div>
                            </div>
                        </div>

                        <!-- Earnings -->
                        <div>
                            <h4 class="font-semibold text-gray-800 mb-3">Earnings</h4>
                            <div class="space-y-3">
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Daily Rate</label>
                                    <input type="number" id="edit_daily_rate" step="0.01" min="0" value="${data.daily_rate}" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Days Worked</label>
                                    <input type="number" id="edit_days_worked" step="0.5" min="0" value="${data.days_worked}" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Overtime Hours</label>
                                    <input type="number" id="edit_overtime_hours" step="0.5" min="0" value="${data.overtime_hours}" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Holiday Pay</label>
                                    <input type="number" id="edit_holiday_pay" step="0.01" min="0" value="${data.holiday_pay}" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Allowance</label>
                                    <input type="number" id="edit_allowance" step="0.01" min="0" value="${data.allowance}" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                </div>
                            </div>
                        </div>

                        <!-- Deductions -->
                        <div>
                            <h4 class="font-semibold text-gray-800 mb-3">Deductions</h4>
                            <div class="space-y-3">
                                <!-- Government Contributions -->
                                <div class="border-b border-gray-200 pb-3">
                                    <h5 class="text-sm font-medium text-gray-700 mb-2">Government Contributions</h5>
                                    <div class="space-y-2">
                                        <div>
                                            <label class="block text-xs font-medium text-gray-600 mb-1">SSS Contribution</label>
                                            <input type="number" id="edit_sss_deduction" step="0.01" min="0" value="${data.sss_deduction}" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                        </div>
                                        <div>
                                            <label class="block text-xs font-medium text-gray-600 mb-1">PhilHealth</label>
                                            <input type="number" id="edit_philhealth_deduction" step="0.01" min="0" value="${data.philhealth_deduction}" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                        </div>
                                        <div>
                                            <label class="block text-xs font-medium text-gray-600 mb-1">Pag-IBIG</label>
                                            <input type="number" id="edit_pagibig_deduction" step="0.01" min="0" value="${data.pagibig_deduction}" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                        </div>
                                    </div>
                                </div>

                                <!-- Late Deduction -->
                                <div class="border-b border-gray-200 pb-3">
                                    <h5 class="text-sm font-medium text-gray-700 mb-2">Late Deduction</h5>
                                    <div>
                                        <label class="block text-xs font-medium text-gray-600 mb-1">Late Deduction Amount</label>
                                        <input type="number" id="edit_late_deduction" step="0.01" min="0" value="${data.late_deduction}" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                    </div>
                                </div>

                                <!-- Cash Advance -->
                                <div class="border-b border-gray-200 pb-3">
                                    <h5 class="text-sm font-medium text-gray-700 mb-2">Cash Advance</h5>
                                    <div>
                                        <label class="block text-xs font-medium text-gray-600 mb-1">Cash Advance Deduction</label>
                                        <input type="number" id="edit_cash_advance" step="0.01" min="0" value="${data.cash_advance}" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                    </div>
                                </div>

                                <!-- Government Loans -->
                                <div>
                                    <h5 class="text-sm font-medium text-gray-700 mb-2">Government Loans</h5>
                                    <div class="space-y-2">
                                        <div>
                                            <label class="block text-xs font-medium text-gray-600 mb-1">SSS Salary Loan</label>
                                            <input type="number" id="edit_sss_salary_loan" step="0.01" min="0" value="${data.sss_salary_loan}" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                        </div>
                                        <div>
                                            <label class="block text-xs font-medium text-gray-600 mb-1">SSS Calamity Loan</label>
                                            <input type="number" id="edit_sss_calamity_loan" step="0.01" min="0" value="${data.sss_calamity_loan}" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                        </div>
                                        <div>
                                            <label class="block text-xs font-medium text-gray-600 mb-1">Pag-IBIG Short Term Loan</label>
                                            <input type="number" id="edit_pagibig_short_term_loan" step="0.01" min="0" value="${data.pagibig_short_term_loan}" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                        </div>
                                        <div>
                                            <label class="block text-xs font-medium text-gray-600 mb-1">Pag-IBIG Calamity Loan</label>
                                            <input type="number" id="edit_pagibig_calamity_loan" step="0.01" min="0" value="${data.pagibig_calamity_loan}" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                        </div>
                                        <div>
                                            <label class="block text-xs font-medium text-gray-600 mb-1">Other SSS Loan</label>
                                            <input type="number" id="edit_sss_loan" step="0.01" min="0" value="${data.sss_loan}" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                        </div>
                                        <div>
                                            <label class="block text-xs font-medium text-gray-600 mb-1">Other Pag-IBIG Loan</label>
                                            <input type="number" id="edit_pagibig_loan" step="0.01" min="0" value="${data.pagibig_loan}" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Summary -->
                    <div class="border-t border-gray-200 pt-4">
                        <div class="grid grid-cols-3 gap-4">
                            <div class="text-center">
                                <p class="text-sm text-gray-600">Basic Pay</p>
                                <p class="text-lg font-semibold text-gray-800" id="summary_basic">₱${(data.days_worked * data.daily_rate).toFixed(2)}</p>
                            </div>
                            <div class="text-center">
                                <p class="text-sm text-gray-600">Gross Pay</p>
                                <p class="text-lg font-semibold text-green-600" id="summary_gross">₱${(data.days_worked * data.daily_rate + data.overtime_hours * data.daily_rate * 1.25 + data.holiday_pay + data.allowance).toFixed(2)}</p>
                            </div>
                            <div class="text-center">
                                <p class="text-sm text-gray-600">Net Pay</p>
                                <p class="text-lg font-bold text-blue-600" id="summary_net">₱${(data.days_worked * data.daily_rate + data.overtime_hours * data.daily_rate * 1.25 + data.holiday_pay + data.allowance - data.sss_deduction - data.philhealth_deduction - data.pagibig_deduction - (data.days_worked > 0 ? data.cash_advance : 0) - data.sss_salary_loan - data.sss_calamity_loan - data.pagibig_short_term_loan - data.pagibig_calamity_loan - data.sss_loan - data.pagibig_loan).toFixed(2)}</p>
                            </div>
                        </div>
                    </div>

                    <!-- Actions -->
                    <div class="flex justify-end gap-3 pt-4 border-t border-gray-200">
                        <button type="button" onclick="closeEditModal()" class="px-4 py-2 bg-gray-200 text-gray-700 rounded-lg hover:bg-gray-300 transition-colors">
                            Cancel
                        </button>
                        <button type="submit" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition-colors">
                            Save Changes
                        </button>
                    </div>
                </form>
            `;
            
            modal.classList.remove('hidden');
            
            // Add form submit handler
            const form = document.getElementById('editForm');
            if (form) {
                form.addEventListener('submit', function(e) {
                    e.preventDefault();
                    console.log('Form submitted for user:', userId);
                    saveEditedPayroll(userId);
                });
            } else {
                console.error('Form not found');
            }
            
            // Add real-time calculation
            addCalculationListeners();
        }

        function addCalculationListeners() {
            const inputs = ['edit_daily_rate', 'edit_days_worked', 'edit_overtime_hours', 'edit_holiday_pay', 'edit_allowance', 
                          'edit_sss_deduction', 'edit_philhealth_deduction', 'edit_pagibig_deduction', 'edit_late_deduction', 'edit_cash_advance',
                          'edit_sss_salary_loan', 'edit_sss_calamity_loan', 'edit_pagibig_short_term_loan', 'edit_pagibig_calamity_loan',
                          'edit_sss_loan', 'edit_pagibig_loan'];
            
            inputs.forEach(id => {
                const input = document.getElementById(id);
                if (input) {
                    input.addEventListener('input', updateSummary);
                }
            });
        }

        function updateSummary() {
            const dailyRate = parseFloat(document.getElementById('edit_daily_rate').value) || 0;
            const daysWorked = parseFloat(document.getElementById('edit_days_worked').value) || 0;
            const overtimeHours = parseFloat(document.getElementById('edit_overtime_hours').value) || 0;
            const holidayPay = parseFloat(document.getElementById('edit_holiday_pay').value) || 0;
            const allowance = parseFloat(document.getElementById('edit_allowance').value) || 0;
            
            const sssDeduction = parseFloat(document.getElementById('edit_sss_deduction').value) || 0;
            const philhealthDeduction = parseFloat(document.getElementById('edit_philhealth_deduction').value) || 0;
            const pagibigDeduction = parseFloat(document.getElementById('edit_pagibig_deduction').value) || 0;
            const lateDeduction = parseFloat(document.getElementById('edit_late_deduction').value) || 0;
            const cashAdvance = parseFloat(document.getElementById('edit_cash_advance').value) || 0;
            const sssSalaryLoan = parseFloat(document.getElementById('edit_sss_salary_loan').value) || 0;
            const sssCalamityLoan = parseFloat(document.getElementById('edit_sss_calamity_loan').value) || 0;
            const pagibigShortTermLoan = parseFloat(document.getElementById('edit_pagibig_short_term_loan').value) || 0;
            const pagibigCalamityLoan = parseFloat(document.getElementById('edit_pagibig_calamity_loan').value) || 0;
            const sssLoan = parseFloat(document.getElementById('edit_sss_loan').value) || 0;
            const pagibigLoan = parseFloat(document.getElementById('edit_pagibig_loan').value) || 0;
            
            const basicPay = daysWorked * dailyRate;
            const overtimePay = overtimeHours * dailyRate * 1.25;
            const grossPay = basicPay + overtimePay + holidayPay + allowance;
            const totalDeductions = sssDeduction + philhealthDeduction + pagibigDeduction + lateDeduction + cashAdvance + sssSalaryLoan + sssCalamityLoan + pagibigShortTermLoan + pagibigCalamityLoan + sssLoan + pagibigLoan;
            const netPay = grossPay - totalDeductions;
            
            document.getElementById('summary_basic').textContent = `₱${basicPay.toFixed(2)}`;
            document.getElementById('summary_gross').textContent = `₱${grossPay.toFixed(2)}`;
            document.getElementById('summary_net').textContent = `₱${netPay.toFixed(2)}`;
        }

        function saveEditedPayroll(userId) {
            console.log('saveEditedPayroll called for userId:', userId);
            
            const data = {
                action: 'save_payroll',
                user_id: userId,
                cutoff_start: cutoffStart,
                cutoff_end: cutoffEnd,
                days_worked: parseFloat(document.getElementById('edit_days_worked').value) || 0,
                daily_rate: parseFloat(document.getElementById('edit_daily_rate').value) || 0,
                overtime_hours: parseFloat(document.getElementById('edit_overtime_hours').value) || 0,
                holiday_pay: parseFloat(document.getElementById('edit_holiday_pay').value) || 0,
                allowance: parseFloat(document.getElementById('edit_allowance').value) || 0,
                sss_deduction: parseFloat(document.getElementById('edit_sss_deduction').value) || 0,
                philhealth_deduction: parseFloat(document.getElementById('edit_philhealth_deduction').value) || 0,
                pagibig_deduction: parseFloat(document.getElementById('edit_pagibig_deduction').value) || 0,
                late_deduction: parseFloat(document.getElementById('edit_late_deduction').value) || 0,
                cash_advance: parseFloat(document.getElementById('edit_cash_advance').value) || 0,
                sss_salary_loan_deduction: parseFloat(document.getElementById('edit_sss_salary_loan').value) || 0,
                sss_calamity_loan_deduction: parseFloat(document.getElementById('edit_sss_calamity_loan').value) || 0,
                pagibig_short_term_loan_deduction: parseFloat(document.getElementById('edit_pagibig_short_term_loan').value) || 0,
                pagibig_calamity_loan_deduction: parseFloat(document.getElementById('edit_pagibig_calamity_loan').value) || 0,
                sss_loan: parseFloat(document.getElementById('edit_sss_loan').value) || 0,
                pagibig_loan: parseFloat(document.getElementById('edit_pagibig_loan').value) || 0
            };
            
            console.log('Sending data:', data);
            
            fetch('', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams(data)
            })
            .then(res => {
                console.log('Response status:', res.status);
                console.log('Response headers:', res.headers.get('content-type'));
                if (!res.ok) {
                    return res.text().then(text => {
                        console.error('Error response body:', text);
                        throw new Error(`Server returned ${res.status}: ${text || 'No response body'}`);
                    });
                }
                return res.text().then(text => {
                    console.log('Raw response:', text);
                    if (!text) {
                        throw new Error('Empty response from server');
                    }
                    return JSON.parse(text);
                });
            })
            .then(result => {
                console.log('Response result:', result);
                if (result.success) {
                    Swal.fire('Success', result.message, 'success').then(() => location.reload());
                } else {
                    Swal.fire('Error', result.message || 'Unknown error', 'error');
                }
            })
            .catch(error => {
                console.error('Error:', error);
                Swal.fire('Error', 'Server Error: ' + error.message, 'error');
            });
        }

        function calculateWorkHours(totalHours, timeIn) {
            const hour = parseInt(timeIn.split(':')[0]);
            const isHalfDaySchedule = (hour >= 12) && (hour < 17); // 12PM-5PM = half day
            
            // Company working hours rules
            const STANDARD_HOURS = 8;
            const HALF_DAY_HOURS = 5;
            
            // Check if this qualifies as a half day based on company policy
            if (isHalfDaySchedule && totalHours <= HALF_DAY_HOURS) {
                return {
                    regular: totalHours,
                    overtime: 0,
                    isHalfDay: true
                };
            }
            
            // Standard overtime calculation
            if (totalHours > STANDARD_HOURS) {
                return {
                    regular: STANDARD_HOURS,
                    overtime: totalHours - STANDARD_HOURS,
                    isHalfDay: false
                };
            }
            
            return {
                regular: totalHours,
                overtime: 0,
                isHalfDay: false
            };
        }

        function showTimeVerificationModal(data) {
            const modal = document.getElementById('timeVerificationModal');
            const content = document.getElementById('timeVerificationContent');
            
            let attendanceRows = '';
            let totalDays = 0;
            let totalOvertime = 0;
            let lateDays = 0;
            
            data.attendance.forEach(record => {
                const date = new Date(record.date);
                const dateStr = date.toLocaleDateString('en-US', { month: 'short', day: 'numeric' }).toUpperCase();
                const timeIn = record.time_in ? new Date(`1970-01-01T${record.time_in}`).toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', hour12: false }) : '';
                const timeOut = record.time_out ? new Date(`1970-01-01T${record.time_out}`).toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', hour12: false }) : '';
                
                let hours = 0;
                let overtime = 0;
                let remarks = '';
                let isHalfDay = false;
                
                if (record.time_in && record.time_out) {
                    const start = new Date(`1970-01-01T${record.time_in}`);
                    const end = new Date(`1970-01-01T${record.time_out}`);
                    const diffMs = end - start;
                    hours = diffMs / (1000 * 60 * 60);
                    
                    // Apply company working hours rules
                    const workHours = calculateWorkHours(hours, record.time_in);
                    hours = workHours.regular;
                    overtime = workHours.overtime;
                    isHalfDay = workHours.isHalfDay;
                    
                    if (record.status === 'undertime') {
                        remarks = 'UNDE';
                        lateDays++;
                    } else if (isHalfDay) {
                        remarks = 'HALF';
                        totalDays += 0.5;
                    } else {
                        remarks = '';
                        totalDays++;
                    }
                } else {
                    remarks = 'ABSENT';
                }
                
                totalOvertime += overtime;
                
                attendanceRows += `
                    <tr>
                        <td class="px-2 py-1 text-center text-xs">${dateStr}</td>
                        <td class="px-2 py-1 text-center text-xs">${timeIn}</td>
                        <td class="px-2 py-1 text-center text-xs">${timeOut}</td>
                        <td class="px-2 py-1 text-center text-xs">${hours.toFixed(1)}</td>
                        <td class="px-2 py-1 text-center text-xs">${overtime.toFixed(1)}</td>
                        <td class="px-2 py-1 text-center text-xs">${remarks}</td>
                    </tr>
                `;
            });
            
            content.innerHTML = `
                <style>
                    @media print {
                        body * {
                            visibility: hidden !important;
                        }
                        body #timeVerificationModal,
                        body #timeVerificationModal *,
                        body #timeVerificationContent,
                        body #timeVerificationContent * {
                            visibility: visible !important;
                        }
                        body #timeVerificationModal {
                            position: absolute !important;
                            left: 0 !important;
                            top: 0 !important;
                            width: 100% !important;
                            height: 100% !important;
                            background: white !important;
                            display: flex !important;
                            align-items: flex-start !important;
                            justify-content: center !important;
                            padding: 20px !important;
                            z-index: 9999 !important;
                        }
                        body #timeVerificationModal > div {
                            max-width: 100% !important;
                            max-height: none !important;
                            overflow: visible !important;
                            width: 100% !important;
                            box-shadow: none !important;
                        }
                        body #timeVerificationModal .border-b.border-gray-100.sticky {
                            display: none !important;
                        }
                        /* Hide payslip modal when printing time verification */
                        body #payslipModal,
                        body #payslipModal * {
                            visibility: hidden !important;
                        }
                        /* Hide page header when printing time verification */
                        body header,
                        body header *,
                        body .bg-white.border-b,
                        body .bg-white.border-b *,
                        body .bg-white.rounded-2xl.shadow-sm,
                        body .bg-white.rounded-2xl.shadow-sm *,
                        body main,
                        body main * {
                            visibility: hidden !important;
                        }
                    }
                </style>
                <div class="space-y-6">
                    <!-- Header Information -->
                    <div class="grid grid-cols-3 gap-4 border-b border-gray-200 pb-4">
                        <div>
                            <h4 class="font-semibold text-gray-800">Employee</h4>
                            <p class="text-gray-600">${data.employee.first_name} ${data.employee.last_name}</p>
                        </div>
                        <div>
                            <h4 class="font-semibold text-gray-800">Cutoff Period</h4>
                            <p class="text-gray-600">${new Date(data.cutoff_start).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })} - ${new Date(data.cutoff_end).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })}</p>
                        </div>
                        <div>
                            <h4 class="font-semibold text-gray-800">Year</h4>
                            <p class="text-gray-600">${new Date(data.cutoff_start).getFullYear()}</p>
                        </div>
                    </div>

                    <!-- Attendance Table -->
                    <div>
                        <h4 class="font-semibold text-gray-800 mb-3">Daily Attendance Record</h4>
                        <div class="overflow-x-auto">
                            <table class="w-full border border-gray-300">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th class="px-2 py-2 text-center text-xs font-medium text-gray-700 border border-gray-300">Date</th>
                                        <th class="px-2 py-2 text-center text-xs font-medium text-gray-700 border border-gray-300">Time In</th>
                                        <th class="px-2 py-2 text-center text-xs font-medium text-gray-700 border border-gray-300">Time Out</th>
                                        <th class="px-2 py-2 text-center text-xs font-medium text-gray-700 border border-gray-300">Hours</th>
                                        <th class="px-2 py-2 text-center text-xs font-medium text-gray-700 border border-gray-300">OT</th>
                                        <th class="px-2 py-2 text-center text-xs font-medium text-gray-700 border border-gray-300">Remarks</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-200">
                                    ${attendanceRows}
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Summary -->
                    <div class="grid grid-cols-3 gap-6 border-t border-gray-200 pt-4">
                        <div class="text-center">
                            <h4 class="font-semibold text-gray-800">TOTAL DAYS</h4>
                            <p class="text-2xl font-bold text-gray-900">${totalDays}</p>
                        </div>
                        <div class="text-center">
                            <h4 class="font-semibold text-gray-800">Late Days</h4>
                            <p class="text-2xl font-bold text-red-600">${lateDays}</p>
                        </div>
                        <div class="text-center">
                            <h4 class="font-semibold text-gray-800">OT HOURS</h4>
                            <p class="text-2xl font-bold text-blue-600">${totalOvertime.toFixed(2)}</p>
                        </div>
                    </div>

                    <!-- Signature Section -->
                    <div class="grid grid-cols-2 gap-8 border-t border-gray-200 pt-6">
                        <div>
                            <h4 class="font-semibold text-gray-800 mb-4">Employee Signature</h4>
                            <div class="border-b-2 border-gray-400 h-12"></div>
                            <p class="text-sm text-gray-600 mt-1">_________________________</p>
                        </div>
                        <div>
                            <h4 class="font-semibold text-gray-800 mb-4">HR Signature</h4>
                            <div class="border-b-2 border-gray-400 h-12"></div>
                            <p class="text-sm text-gray-600 mt-1">_________________________</p>
                        </div>
                    </div>

                    <!-- Print Button -->
                    <div class="flex justify-center">
                        <button onclick="window.print()" class="px-6 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition-colors">
                            Print Verification Report
                        </button>
                    </div>
                </div>
            `;
            
            modal.classList.remove('hidden');
        }

        document.getElementById('sidebarToggle')?.addEventListener('click', () => {
            document.getElementById('sidebar')?.classList.toggle('-translate-x-full');
            document.getElementById('sidebarOverlay')?.classList.toggle('hidden');
        });
    </script>
</body>
</html>