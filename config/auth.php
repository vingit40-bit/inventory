<?php
/**
 * Authentication functions
 * Handles user login, registration, and session management
 */

require_once 'connect.php';

/**
 * Authenticate user with email and password
 * @param string $email User email
 * @param string $password User password
 * @return array|false User data if authentication successful, false otherwise
 */
function authenticateUser($email, $password) {
    $conn = getConnection();
    
    // Prepare statement to prevent SQL injection
    $stmt = $conn->prepare("
        SELECT
            u.id,
            u.email,
            u.password,
            u.role,
            u.first_name,
            u.last_name,
            u.phone,
            u.branch_id,
            b.branch_name
        FROM users u
        LEFT JOIN branches b ON b.id = u.branch_id
        WHERE u.email = ? AND u.is_active = TRUE
    ");
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows === 1) {
        $user = $result->fetch_assoc();
        
        // Verify password
        if (password_verify($password, $user['password'])) {
            // Remove password from returned data for security
            unset($user['password']);
            return $user;
        }
    }
    
    return false;
}

/**
 * Get redirect URL based on user role
 * @param string $role User role
 * @return string Redirect URL
 */
function getRedirectUrl($role) {
    $redirects = [
        'admin' => 'admin/admindb.php',
        'officestaff' => 'OfficeStaff/staffdb.php',
        'cashier' => 'cashier/cashierdb.php'
    ];
    
    return $redirects[$role] ?? 'index.php';
}

/**
 * Check if user is logged in
 * @return bool True if logged in, false otherwise
 */
function isLoggedIn() {
    return isset($_SESSION['user_id']) && $_SESSION['logged_in'] === true;
}

/**
 * Get current user data
 * @return array|null Current user data or null if not logged in
 */
function getCurrentUser() {
    if (isLoggedIn()) {
        return [
            'id' => $_SESSION['user_id'],
            'email' => $_SESSION['user_email'],
            'role' => $_SESSION['user_role'],
            'first_name' => $_SESSION['user_first_name'],
            'last_name' => $_SESSION['user_last_name'],
            'branch_id' => $_SESSION['user_branch_id'] ?? null,
            'branch_name' => $_SESSION['user_branch_name'] ?? null
        ];
    }
    return null;
}

/**
 * Logout user
 */
function logout() {
    session_unset();
    session_destroy();
}

/**
 * Redirect based on authentication status
 */
function checkAuthRedirect() {
    if (isLoggedIn()) {
        $role = $_SESSION['user_role'];
        $redirectUrl = getRedirectUrl($role);
        header('Location: ' . $redirectUrl);
        exit();
    }
}
?>
