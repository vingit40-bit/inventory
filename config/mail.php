<?php
/**
 * Tin&mig Email System Configuration
 * Uses REAL PHPMailer with Gmail SMTP
 * 
 * Email Configuration:
 * - Email: panganibanalvin4@gmail.com
 * - Password: sgymhpcojhscfnyh
 * - SMTP: smtp.gmail.com:587 with TLS
 */

// Load real PHPMailer
require_once __DIR__ . '/../vendor/phpmailer/phpmailer/src/PHPMailer.php';
require_once __DIR__ . '/../vendor/phpmailer/phpmailer/src/SMTP.php';
require_once __DIR__ . '/../vendor/phpmailer/phpmailer/src/Exception.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

// Gmail Configuration
define('GMAIL_EMAIL', 'tinmig.lpgmarketing@gmail.com');
define('GMAIL_PASSWORD', 'zkqepzhfpgxcbjfx');
define('SMTP_HOST', 'smtp.gmail.com');
define('SMTP_PORT', 587);

/**
 * Send email using REAL PHPMailer with Gmail SMTP
 */
function sendEmailWithSMTP($to, $subject, $body, $fromName = 'Tin&mig System') {
    $mail = new PHPMailer(true);
    
    try {
        // Server settings
        $mail->isSMTP();
        $mail->Host = SMTP_HOST;
        $mail->SMTPAuth = true;
        $mail->Username = GMAIL_EMAIL;
        $mail->Password = GMAIL_PASSWORD;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = SMTP_PORT;
        
        // Enable debug output (remove in production)
        // $mail->SMTPDebug = SMTP::DEBUG_SERVER;
        
        // Recipients
        $mail->setFrom(GMAIL_EMAIL, $fromName);
        $mail->addAddress($to);
        
        // Content
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $body;
        $mail->AltBody = strip_tags($body);
        
        $mail->send();
        return true;
    } catch (Exception $e) {
        error_log("Email Error: {$mail->ErrorInfo}");
        return false;
    }
}

/**
 * Email notification system for Tin&mig
 */
class EmailNotifications {
    private $conn;
    
    public function __construct($connection) {
        $this->conn = $connection;
    }
    
    /**
     * Send daily sales summary email
     */
    public function sendDailySalesSummary($date = null) {
        if ($date === null) {
            $date = date('Y-m-d');
        }
        
        // Get users who want email notifications
        $users = $this->getUsersWithEmailNotifications();
        
        if (empty($users)) {
            return false;
        }
        
        // Get sales data for the day
        $salesData = $this->getDailySalesData($date);
        
        if (empty($salesData)) {
            return false;
        }
        
        $subject = "Daily Sales Report - " . date('F j, Y', strtotime($date));
        $body = $this->generateSalesEmailBody($salesData, $date);
        
        $success = 0;
        foreach ($users as $user) {
            if ($this->sendEmail($user['email'], $subject, $body)) {
                $success++;
            }
        }
        
        return $success > 0;
    }
    
    /**
     * Send low stock alert email
     */
    public function sendLowStockAlert($products = null) {
        if ($products === null) {
            $products = $this->getLowStockProducts();
        }
        
        if (empty($products)) {
            return false;
        }
        
        // Get users who want inventory alerts
        $users = $this->getUsersWithInventoryAlerts();
        
        if (empty($users)) {
            return false;
        }
        
        $subject = "⚠️ Low Stock Alert - " . count($products) . " products need restocking";
        $body = $this->generateLowStockEmailBody($products);
        
        $success = 0;
        foreach ($users as $user) {
            if ($this->sendEmail($user['email'], $subject, $body)) {
                $success++;
            }
        }
        
        return $success > 0;
    }
    
    /**
     * Send critical low stock alert for single product
     */
    public function sendCriticalLowStockAlert($productId, $productName, $branchId, $currentStock, $currentFilled) {
        // Get users with inventory alerts enabled
        $users = $this->getUsersWithInventoryAlerts();
        
        if (empty($users)) {
            return false;
        }
        
        // Get branch name
        $branchQuery = $this->conn->prepare("SELECT branch_name FROM branches WHERE id = ?");
        $branchQuery->bind_param('i', $branchId);
        $branchQuery->execute();
        $branchResult = $branchQuery->get_result();
        $branchName = $branchResult->fetch_assoc()['branch_name'] ?? 'Unknown Branch';
        $branchQuery->close();
        
        // Send alert to each user
        $subject = "🚨 CRITICAL: Low Stock Alert - " . $productName;
        $body = $this->generateCriticalLowStockEmailBody($productName, $branchName, $currentStock, $currentFilled);
        
        $success = 0;
        foreach ($users as $user) {
            if ($this->sendEmail($user['email'], $subject, $body)) {
                $success++;
            }
        }
        
        return $success > 0;
    }
    
    /**
     * Get users with email notifications enabled
     */
    private function getUsersWithEmailNotifications() {
        $query = "SELECT u.email, u.first_name, u.last_name 
                 FROM users u 
                 JOIN user_preferences up ON u.id = up.user_id 
                 WHERE up.email_notifications = 1 AND u.email IS NOT NULL AND u.email != ''";
        
        $result = $this->conn->query($query);
        $users = array();
        
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $users[] = $row;
            }
        }
        
        return $users;
    }
    
    /**
     * Get users with inventory alerts enabled
     */
    private function getUsersWithInventoryAlerts() {
        $query = "SELECT u.email, u.first_name, u.last_name 
                 FROM users u 
                 JOIN user_preferences up ON u.id = up.user_id 
                 WHERE up.inventory_alerts = 1 AND u.email IS NOT NULL AND u.email != ''";
        
        $result = $this->conn->query($query);
        $users = array();
        
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $users[] = $row;
            }
        }
        
        return $users;
    }
    
    /**
     * Get daily sales data
     */
    private function getDailySalesData($date) {
        // Get payment breakdown
        $query = "SELECT 
                    COUNT(*) as total_transactions,
                    COALESCE(SUM(total_amount), 0) as total_revenue,
                    COALESCE(AVG(total_amount), 0) as avg_transaction,
                    payment_type,
                    COUNT(*) as payment_count
                 FROM transactions 
                 WHERE DATE(created_at) = ? 
                 GROUP BY payment_type WITH ROLLUP";
        
        $stmt = $this->conn->prepare($query);
        $stmt->bind_param('s', $date);
        $stmt->execute();
        
        $paymentData = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        
        // Get branch breakdown
        $branchQuery = "SELECT 
                           b.branch_name,
                           COUNT(*) as branch_transactions,
                           COALESCE(SUM(t.total_amount), 0) as branch_revenue,
                           COALESCE(AVG(t.total_amount), 0) as branch_avg
                        FROM transactions t
                        JOIN branches b ON t.branch_id = b.id
                        WHERE DATE(t.created_at) = ?
                        GROUP BY b.id, b.branch_name
                        ORDER BY branch_revenue DESC";
        
        $branchStmt = $this->conn->prepare($branchQuery);
        $branchStmt->bind_param('s', $date);
        $branchStmt->execute();
        
        $branchData = $branchStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $branchStmt->close();
        
        return [
            'payment_data' => $paymentData,
            'branch_data' => $branchData
        ];
    }
    
    /**
     * Get low stock products
     */
    private function getLowStockProducts() {
        $query = "SELECT p.name, p.category, ii.quantity, ii.empty_quantity, ii.filled_quantity, b.branch_name
                 FROM products p
                 JOIN inventory_items ii ON p.id = ii.product_id
                 JOIN branches b ON ii.branch_id = b.id
                 WHERE ii.quantity <= 10 OR ii.filled_quantity <= 5
                 ORDER BY ii.quantity ASC";
        
        $result = $this->conn->query($query);
        $products = array();
        
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $products[] = $row;
            }
        }
        
        return $products;
    }
    
    /**
     * Generate sales email body
     */
    private function generateSalesEmailBody($salesData, $date) {
        $paymentData = $salesData['payment_data'];
        $branchData = $salesData['branch_data'];
        
        $totalRevenue = 0;
        $totalTransactions = 0;
        
        foreach ($paymentData as $row) {
            if ($row['payment_type'] === null) {
                $totalRevenue = $row['total_revenue'];
                $totalTransactions = $row['total_transactions'];
            }
        }
        
        $body = "
        <html>
        <head>
            <style>
                body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
                .container { max-width: 600px; margin: 0 auto; padding: 20px; }
                .header { background: #1877f2; color: white; padding: 20px; text-align: center; }
                .content { background: #f9f9f9; padding: 20px; }
                .summary { background: white; padding: 15px; margin: 10px 0; border-left: 4px solid #1877f2; }
                .footer { text-align: center; padding: 20px; color: #666; font-size: 12px; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h1>📊 Daily Sales Report</h1>
                    <p>" . date('F j, Y', strtotime($date)) . "</p>
                </div>
                <div class='content'>
                    <div class='summary'>
                        <h2>📈 Sales Summary</h2>
                        <p><strong>Total Revenue:</strong> ₱" . number_format($totalRevenue, 2) . "</p>
                        <p><strong>Total Transactions:</strong> " . $totalTransactions . "</p>
                        <p><strong>Average Transaction:</strong> ₱" . number_format($totalTransactions > 0 ? $totalRevenue / $totalTransactions : 0, 2) . "</p>
                    </div>
                    
                    <h3>💳 Payment Breakdown</h3>
                    <table style='width: 100%; border-collapse: collapse;'>
                        <tr style='background: #f0f0f0;'>
                            <th style='padding: 10px; text-align: left;'>Payment Type</th>
                            <th style='padding: 10px; text-align: right;'>Count</th>
                            <th style='padding: 10px; text-align: right;'>Amount</th>
                        </tr>";
        
        foreach ($paymentData as $row) {
            if ($row['payment_type'] !== null) {
                $body .= "
                <tr>
                    <td style='padding: 10px; border-bottom: 1px solid #ddd;'>" . ucfirst($row['payment_type']) . "</td>
                    <td style='padding: 10px; text-align: right; border-bottom: 1px solid #ddd;'>" . $row['payment_count'] . "</td>
                    <td style='padding: 10px; text-align: right; border-bottom: 1px solid #ddd;'>₱" . number_format($row['total_revenue'], 2) . "</td>
                </tr>";
            }
        }
        
        $body .= "
                    </table>
                </div>
                
                <h3>🏢 Branch Performance</h3>
                <table style='width: 100%; border-collapse: collapse; margin-top: 15px;'>
                    <tr style='background: #f0f0f0;'>
                        <th style='padding: 10px; text-align: left;'>Branch</th>
                        <th style='padding: 10px; text-align: right;'>Transactions</th>
                        <th style='padding: 10px; text-align: right;'>Revenue</th>
                        <th style='padding: 10px; text-align: right;'>Average</th>
                    </tr>";
        
        foreach ($branchData as $branch) {
            $body .= "
                    <tr>
                        <td style='padding: 10px; border-bottom: 1px solid #ddd;'>" . htmlspecialchars($branch['branch_name']) . "</td>
                        <td style='padding: 10px; text-align: right; border-bottom: 1px solid #ddd;'>" . $branch['branch_transactions'] . "</td>
                        <td style='padding: 10px; text-align: right; border-bottom: 1px solid #ddd;'>₱" . number_format($branch['branch_revenue'], 2) . "</td>
                        <td style='padding: 10px; text-align: right; border-bottom: 1px solid #ddd;'>₱" . number_format($branch['branch_avg'], 2) . "</td>
                    </tr>";
        }
        
        $body .= "
                    </table>
                </div>
                <div class='footer'>
                    <p>This is an automated email from Tin&mig System</p>
                    <p>Generated on " . date('Y-m-d H:i:s') . "</p>
                </div>
            </div>
        </body>
        </html>";
        
        return $body;
    }
    
    /**
     * Generate low stock email body
     */
    private function generateLowStockEmailBody($products) {
        $body = "
        <html>
        <head>
            <style>
                body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
                .container { max-width: 600px; margin: 0 auto; padding: 20px; }
                .header { background: #dc3545; color: white; padding: 20px; text-align: center; }
                .content { background: #f9f9f9; padding: 20px; }
                .product { background: white; padding: 15px; margin: 10px 0; border-left: 4px solid #dc3545; }
                .low-stock { color: #dc3545; font-weight: bold; }
                .footer { text-align: center; padding: 20px; color: #666; font-size: 12px; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h1>⚠️ Low Stock Alert</h1>
                    <p>" . count($products) . " products need immediate attention</p>
                </div>
                <div class='content'>
                    <p>The following products are running low on stock and need to be restocked:</p>";
        
        foreach ($products as $product) {
            $stockStatus = $product['quantity'] <= 5 ? 'critical' : 'low';
            $body .= "
                    <div class='product'>
                        <h3>" . htmlspecialchars($product['name']) . "</h3>
                        <p><strong>Category:</strong> " . htmlspecialchars($product['category']) . "</p>
                        <p><strong>Branch:</strong> " . htmlspecialchars($product['branch_name']) . "</p>
                        <p><strong>Total Stock:</strong> <span class='low-stock'>" . $product['quantity'] . "</span></p>
                        <p><strong>Filled:</strong> " . $product['filled_quantity'] . " | <strong>Empty:</strong> " . $product['empty_quantity'] . "</p>
                        <p><strong>Status:</strong> <span class='low-stock'>" . ucfirst($stockStatus) . " stock</span></p>
                    </div>";
        }
        
        $body .= "
                    <div style='background: #fff3cd; padding: 15px; margin: 20px 0; border-left: 4px solid #ffc107;'>
                        <p><strong>📝 Recommendation:</strong> Please restock these items as soon as possible to avoid stockouts.</p>
                    </div>
                </div>
                <div class='footer'>
                    <p>This is an automated alert from Tin&mig System</p>
                    <p>Generated on " . date('Y-m-d H:i:s') . "</p>
                </div>
            </div>
        </body>
        </html>";
        
        return $body;
    }
    
    /**
     * Generate critical low stock email body
     */
    private function generateCriticalLowStockEmailBody($productName, $branchName, $currentStock, $currentFilled) {
        $body = "
        <html>
        <head>
            <style>
                body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
                .container { max-width: 600px; margin: 0 auto; padding: 20px; }
                .header { background: #dc3545; color: white; padding: 20px; text-align: center; }
                .content { background: #f9f9f9; padding: 20px; }
                .alert { background: #fff3cd; padding: 15px; margin: 20px 0; border-left: 4px solid #ffc107; }
                .critical { color: #dc3545; font-weight: bold; font-size: 18px; }
                .footer { text-align: center; padding: 20px; color: #666; font-size: 12px; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h1>🚨 CRITICAL LOW STOCK ALERT</h1>
                    <p>Immediate action required!</p>
                </div>
                <div class='content'>
                    <div class='alert'>
                        <p class='critical'>Product is critically low on stock!</p>
                    </div>
                    
                    <h3>📦 Product Details</h3>
                    <p><strong>Product Name:</strong> " . htmlspecialchars($productName) . "</p>
                    <p><strong>Branch:</strong> " . htmlspecialchars($branchName) . "</p>
                    <p><strong>Current Total Stock:</strong> <span class='critical'>" . $currentStock . "</span></p>
                    <p><strong>Filled Units:</strong> " . $currentFilled . "</p>
                    <p><strong>Empty Units:</strong> " . ($currentStock - $currentFilled) . "</p>
                    
                    <div style='background: #f8d7da; padding: 15px; margin: 20px 0; border-left: 4px solid #dc3545;'>
                        <p><strong>🚨 URGENT:</strong> This product needs immediate restocking to avoid stockouts!</p>
                        <p><strong>Recommended Action:</strong> Order more inventory immediately</p>
                    </div>
                    
                    <p><strong>Alert generated:</strong> " . date('Y-m-d H:i:s') . "</p>
                </div>
                <div class='footer'>
                    <p>This is an automated critical alert from Tin&mig System</p>
                    <p>Please take immediate action to resolve this stock issue</p>
                </div>
            </div>
        </body>
        </html>";
        
        return $body;
    }
    
    /**
     * Send email using real PHPMailer with SMTP
     */
    private function sendEmail($to, $subject, $body) {
        return sendEmailWithSMTP($to, $subject, $body);
    }
}

/**
 * Convenience functions for email operations
 */

/**
 * Send daily sales summary (convenience function)
 */
function sendDailySalesReport($conn, $date = null) {
    $emailNotifications = new EmailNotifications($conn);
    return $emailNotifications->sendDailySalesSummary($date);
}

/**
 * Send low stock alerts (convenience function)
 */
function sendLowStockAlerts($conn, $products = null) {
    $emailNotifications = new EmailNotifications($conn);
    return $emailNotifications->sendLowStockAlert($products);
}

/**
 * Send critical low stock alert for single product (convenience function)
 */
function sendCriticalLowStockAlert($conn, $productId, $productName, $branchId, $currentStock, $currentFilled) {
    $emailNotifications = new EmailNotifications($conn);
    return $emailNotifications->sendCriticalLowStockAlert($productId, $productName, $branchId, $currentStock, $currentFilled);
}

/**
 * Send email to specific user (convenience function)
 */
function sendEmailToUser($email, $subject, $body) {
    return sendEmailWithSMTP($email, $subject, $body);
}

/**
 * Email Scheduler Function
 * Sends daily sales reports at 7:00 PM and low stock alerts
 * 
 * This function should be called via cron job:
 * 0 19 * * * /usr/bin/php -r "require '/path/to/config/mail.php'; runEmailScheduler();"
 * 
 * @param mysqli $conn Database connection
 * @param string|null $forcedDate Optional date override for testing
 * @return array Results of scheduled tasks
 */
function runEmailScheduler($conn, $forcedDate = null) {
    $results = [
        'sales_report' => false,
        'low_stock_alerts' => false,
        'messages' => []
    ];
    
    // Use forced date for testing, otherwise check if it's 7:00 PM Philippines time
    if ($forcedDate !== null) {
        $current_date = $forcedDate;
        $results['messages'][] = "Running with forced date: $current_date";
    } else {
        // Check if this is the correct time to run (7:00 PM Philippines time)
        $current_time = date('H:i', strtotime('now +8 hours')); // Philippines timezone is UTC+8
        $current_hour = date('H', strtotime('now +8 hours'));
        $current_minute = date('i', strtotime('now +8 hours'));
        $current_date = date('Y-m-d', strtotime('now +8 hours'));
        
        // Only run at 7:00 PM (19:00)
        if ($current_hour != '19') {
            $results['messages'][] = "Not scheduled time. Current PH time: $current_time (waiting for 7:00 PM)";
            return $results;
        }
        
        $results['messages'][] = "🚀 RUNNING: Scheduled tasks for date: $current_date at 7:00 PM PH time";
    }
    
    try {
        // Initialize email notifications
        $emailNotifications = new EmailNotifications($conn);
        
        // Send daily sales summary
        $results['messages'][] = "Sending daily sales summary...";
        $salesSent = $emailNotifications->sendDailySalesSummary($current_date);
        
        if ($salesSent) {
            $results['sales_report'] = true;
            $results['messages'][] = "✅ Daily sales summary sent successfully";
        } else {
            $results['messages'][] = "❌ Failed to send daily sales summary or no recipients";
        }
        
        // Send low stock alerts
        $results['messages'][] = "Checking for low stock alerts...";
        $alertSent = $emailNotifications->sendLowStockAlert();
        
        if ($alertSent) {
            $results['low_stock_alerts'] = true;
            $results['messages'][] = "✅ Low stock alerts sent successfully";
        } else {
            $results['messages'][] = "ℹ️ No low stock alerts to send";
        }
        
        $results['messages'][] = "Email scheduler completed successfully";
        
    } catch (Exception $e) {
        $errorMsg = "❌ Error in email scheduler: " . $e->getMessage();
        $results['messages'][] = $errorMsg;
        error_log("Email Scheduler Error: " . $e->getMessage());
    }
    
    return $results;
}

/**
 * Manual email trigger for testing
 * Use this to test the email system manually
 * 
 * @param mysqli $conn Database connection
 * @param string $type 'sales' or 'inventory'
 * @return bool Success status
 */
function sendTestEmail($conn, $type = 'sales') {
    $emailNotifications = new EmailNotifications($conn);
    
    if ($type === 'sales') {
        return $emailNotifications->sendDailySalesSummary(date('Y-m-d'));
    } elseif ($type === 'inventory') {
        return $emailNotifications->sendLowStockAlert();
    }
    
    return false;
}
?>