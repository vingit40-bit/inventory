<?php
session_start();

// Include database connection and auth functions
require_once '../config/connect.php';
require_once '../config/auth.php';

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['user_role'] !== 'admin') {
    header('Location: ../index.php');
    exit();
}

// Handle form submissions
$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action'])) {
        $action = $_POST['action'];
        
        if ($action === 'update_profile') {
            // Update personal information
            $first_name = trim($_POST['first_name'] ?? '');
            $last_name = trim($_POST['last_name'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $phone = trim($_POST['phone'] ?? '');
            
            if (empty($first_name) || empty($last_name) || empty($email)) {
                $message = 'Please fill in all required fields';
                $message_type = 'error';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $message = 'Please enter a valid email address';
                $message_type = 'error';
            } else {
                // Check if email is already taken by another user
                $check_email = $conn->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
                $check_email->bind_param('si', $email, $_SESSION['user_id']);
                $check_email->execute();
                $email_exists = $check_email->get_result()->num_rows > 0;
                $check_email->close();
                
                if ($email_exists) {
                    $message = 'Email address is already taken';
                    $message_type = 'error';
                } else {
                    // Update user profile
                    $update_profile = $conn->prepare("UPDATE users SET first_name = ?, last_name = ?, email = ?, phone = ? WHERE id = ?");
                    $update_profile->bind_param('ssssi', $first_name, $last_name, $email, $phone, $_SESSION['user_id']);
                    
                    if ($update_profile->execute()) {
                        $_SESSION['user_first_name'] = $first_name;
                        $_SESSION['user_last_name'] = $last_name;
                        $_SESSION['user_email'] = $email;
                        $_SESSION['user_name'] = $first_name . ' ' . $last_name;
                        
                        $message = 'Profile updated successfully';
                        $message_type = 'success';
                    } else {
                        $message = 'Failed to update profile';
                        $message_type = 'error';
                    }
                    $update_profile->close();
                }
            }
        } elseif ($_POST['action'] === 'change_password') {
            // Change password
            $current_password = $_POST['current_password'] ?? '';
            $new_password = $_POST['new_password'] ?? '';
            $confirm_password = $_POST['confirm_password'] ?? '';
            
            if (empty($current_password) || empty($new_password) || empty($confirm_password)) {
                $message = 'Please fill in all password fields';
                $message_type = 'error';
            } elseif (strlen($new_password) < 6) {
                $message = 'New password must be at least 6 characters long';
                $message_type = 'error';
            } elseif ($new_password !== $confirm_password) {
                $message = 'New passwords do not match';
                $message_type = 'error';
            } else {
                // Verify current password
                $verify_password = $conn->prepare("SELECT password FROM users WHERE id = ?");
                $verify_password->bind_param('i', $_SESSION['user_id']);
                $verify_password->execute();
                $user_data = $verify_password->get_result()->fetch_assoc();
                $verify_password->close();
                
                if (password_verify($current_password, $user_data['password'])) {
                    // Update password
                    $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
                    $update_password = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
                    $update_password->bind_param('si', $hashed_password, $_SESSION['user_id']);
                    
                    if ($update_password->execute()) {
                        $message = 'Password changed successfully';
                        $message_type = 'success';
                    } else {
                        $message = 'Failed to change password';
                        $message_type = 'error';
                    }
                    $update_password->close();
                } else {
                    $message = 'Current password is incorrect';
                    $message_type = 'error';
                }
            }
        } elseif ($_POST['action'] === 'update_notifications') {
            // Update notification preferences
            $email_notifications = isset($_POST['email_notifications']) ? 1 : 0;
            $inventory_alerts = isset($_POST['inventory_alerts']) ? 1 : 0;
            
            // Check if user preferences already exist
            $check_prefs = $conn->prepare("SELECT user_id FROM user_preferences WHERE user_id = ?");
            $prefs_exist = false;
            if ($check_prefs) {
                $check_prefs->bind_param('i', $_SESSION['user_id']);
                $check_prefs->execute();
                $prefs_result = $check_prefs->get_result();
                $prefs_exist = $prefs_result && $prefs_result->num_rows > 0;
                $check_prefs->close();
            }
            
            if ($prefs_exist) {
                // Update existing preferences
                $update_prefs = $conn->prepare("UPDATE user_preferences SET email_notifications = ?, inventory_alerts = ? WHERE user_id = ?");
                $update_prefs->bind_param('iii', $email_notifications, $inventory_alerts, $_SESSION['user_id']);
                $success = $update_prefs->execute();
                $update_prefs->close();
            } else {
                // Insert new preferences
                $insert_prefs = $conn->prepare("INSERT INTO user_preferences (user_id, email_notifications, inventory_alerts) VALUES (?, ?, ?)");
                $insert_prefs->bind_param('iii', $_SESSION['user_id'], $email_notifications, $inventory_alerts);
                $success = $insert_prefs->execute();
                $insert_prefs->close();
            }
            
            if ($success) {
                // Also update session for immediate use
                $_SESSION['email_notifications'] = $email_notifications;
                $_SESSION['inventory_alerts'] = $inventory_alerts;
                
                $message = 'Notification preferences updated successfully';
                $message_type = 'success';
            } else {
                $message = 'Failed to update notification preferences';
                $message_type = 'error';
            }
        }
    }
    
    // Redirect to prevent re-submission on refresh
    header('Location: settings.php');
    exit();
}

// Get current user data and preferences
$user_data = [];

// First get basic user info
$get_user = $conn->prepare("SELECT first_name, last_name, email, phone FROM users WHERE id = ?");
if ($get_user) {
    $get_user->bind_param('i', $_SESSION['user_id']);
    $get_user->execute();
    $user_result = $get_user->get_result();
    if ($user_result && $user_result->num_rows > 0) {
        $user_data = $user_result->fetch_assoc();
    }
    $get_user->close();
}

// Get notification preferences separately
$email_notifications = 1;
$inventory_alerts = 1;
$get_prefs = $conn->prepare("SELECT email_notifications, inventory_alerts FROM user_preferences WHERE user_id = ?");
if ($get_prefs) {
    $get_prefs->bind_param('i', $_SESSION['user_id']);
    $get_prefs->execute();
    $prefs_result = $get_prefs->get_result();
    if ($prefs_result && $prefs_result->num_rows > 0) {
        $prefs_data = $prefs_result->fetch_assoc();
        $email_notifications = $prefs_data['email_notifications'] ?? 1;
        $inventory_alerts = $prefs_data['inventory_alerts'] ?? 1;
    }
    $get_prefs->close();
}
$user_data['email_notifications'] = $email_notifications;
$user_data['inventory_alerts'] = $inventory_alerts;
$_SESSION['email_notifications'] = $email_notifications;
$_SESSION['inventory_alerts'] = $inventory_alerts;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tin&mig - Settings</title>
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
        .fade-in-delay-1 { animation-delay: 0.1s; }
        .fade-in-delay-2 { animation-delay: 0.2s; }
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
                    <h1 class="text-xl font-bold text-gray-800">User Settings</h1>
                </div>
                <div class="flex items-center space-x-2 lg:space-x-4 flex-shrink-0">
                    <div class="relative">
                        <button class="flex items-center space-x-2 lg:space-x-3 p-2 rounded-lg hover:bg-gray-100 transition-colors">
                            <div class="w-9 h-9 lg:w-10 lg:h-10 bg-primary rounded-full flex items-center justify-center text-white font-semibold text-sm lg:text-base flex-shrink-0">
                                <?php echo strtoupper(substr($_SESSION['user_name'] ?? ($_SESSION['user_first_name'] ?? 'U'), 0, 1)); ?>
                            </div>
                            <span class="text-sm font-medium text-gray-700 hidden lg:block"><?php echo $_SESSION['user_name'] ?? ($_SESSION['user_first_name'] ?? 'User'); ?></span>
                            <svg class="w-4 h-4 text-gray-500 hidden lg:block" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                            </svg>
                        </button>
                    </div>
                </div>
            </header>

            <!-- Settings Content -->
            <main class="flex-1 overflow-y-auto p-6 bg-gray-50">
                <!-- SweetAlert Message Display -->
                <?php if (!empty($message)): ?>
                    <script>
                        document.addEventListener('DOMContentLoaded', function() {
                            Swal.fire({
                                icon: '<?php echo $message_type === 'success' ? 'success' : 'error'; ?>',
                                title: '<?php echo $message_type === 'success' ? 'Success!' : 'Error!'; ?>',
                                text: '<?php echo htmlspecialchars($message, ENT_QUOTES); ?>',
                                confirmButtonColor: '<?php echo $message_type === 'success' ? '#22c55e' : '#dc2626'; ?>',
                                confirmButtonText: 'OK',
                                customClass: {
                                    popup: 'rounded-2xl',
                                    confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                                }
                            });
                        });
                    </script>
                <?php endif; ?>

                <div class="mb-6">
                    <h2 class="text-2xl font-bold text-gray-800">User Settings</h2>
                    <p class="text-gray-500 text-sm">Manage your personal information and preferences</p>
                </div>

                <!-- Settings Sections -->
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
                    <!-- Personal Information -->
                    <div class="bg-white rounded-2xl p-6 shadow-sm fade-in fade-in-delay-1">
                        <h3 class="text-lg font-semibold text-gray-800 mb-4">Personal Information</h3>
                        <form method="POST" action="" class="space-y-4">
                            <input type="hidden" name="action" value="update_profile">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">First Name *</label>
                                <input type="text" name="first_name" value="<?php echo htmlspecialchars($user_data['first_name'] ?? ''); ?>" 
                                       class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 focus:bg-white transition-all" required>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Last Name *</label>
                                <input type="text" name="last_name" value="<?php echo htmlspecialchars($user_data['last_name'] ?? ''); ?>" 
                                       class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 focus:bg-white transition-all" required>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Email Address *</label>
                                <input type="email" name="email" value="<?php echo htmlspecialchars($user_data['email'] ?? ''); ?>" 
                                       class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 focus:bg-white transition-all" required>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Phone Number</label>
                                <input type="tel" name="phone" value="<?php echo htmlspecialchars($user_data['phone'] ?? ''); ?>" 
                                       class="w-full px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 focus:bg-white transition-all">
                            </div>
                            <button type="submit" class="w-full px-4 py-2.5 bg-primary text-white rounded-xl text-sm font-medium hover:bg-primaryHover transition-colors">
                                Update Profile
                            </button>
                        </form>
                    </div>

                    <!-- Change Password -->
                    <div class="bg-white rounded-2xl p-6 shadow-sm fade-in fade-in-delay-2">
                        <h3 class="text-lg font-semibold text-gray-800 mb-4">Change Password</h3>
                        <form method="POST" action="" class="space-y-4">
                            <input type="hidden" name="action" value="change_password">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Current Password *</label>
                                <div class="relative">
                                    <input type="password" name="current_password" id="current_password"
                                           class="w-full px-4 py-2.5 pr-12 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 focus:bg-white transition-all" required>
                                    <button type="button" onclick="togglePassword('current_password')" class="absolute right-3 top-1/2 transform -translate-y-1/2 text-gray-400 hover:text-gray-600 focus:outline-none">
                                        <svg id="current_password_eye" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path>
                                        </svg>
                                    </button>
                                </div>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">New Password *</label>
                                <div class="relative">
                                    <input type="password" name="new_password" id="new_password" minlength="6"
                                           class="w-full px-4 py-2.5 pr-12 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 focus:bg-white transition-all" required>
                                    <button type="button" onclick="togglePassword('new_password')" class="absolute right-3 top-1/2 transform -translate-y-1/2 text-gray-400 hover:text-gray-600 focus:outline-none">
                                        <svg id="new_password_eye" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path>
                                        </svg>
                                    </button>
                                </div>
                                <p class="text-xs text-gray-500 mt-1">Minimum 6 characters</p>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Confirm New Password *</label>
                                <div class="relative">
                                    <input type="password" name="confirm_password" id="confirm_password" minlength="6"
                                           class="w-full px-4 py-2.5 pr-12 bg-gray-50 border border-gray-200 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-primary/30 focus:bg-white transition-all" required>
                                    <button type="button" onclick="togglePassword('confirm_password')" class="absolute right-3 top-1/2 transform -translate-y-1/2 text-gray-400 hover:text-gray-600 focus:outline-none">
                                        <svg id="confirm_password_eye" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path>
                                        </svg>
                                    </button>
                                </div>
                            </div>
                            <button type="submit" class="w-full px-4 py-2.5 bg-orange-600 text-white rounded-xl text-sm font-medium hover:bg-orange-700 transition-colors">
                                Change Password
                            </button>
                        </form>
                    </div>
                </div>

                <!-- Notification Preferences -->
                <div class="bg-white rounded-2xl p-6 shadow-sm mb-6 fade-in fade-in-delay-1">
                    <h3 class="text-lg font-semibold text-gray-800 mb-4">Notification Preferences</h3>
                    <form method="POST" action="" class="space-y-4">
                        <input type="hidden" name="action" value="update_notifications">
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div class="flex items-center justify-between p-4 bg-gray-50 rounded-xl">
                                <div>
                                    <p class="text-sm font-medium text-gray-700">Email Notifications</p>
                                    <p class="text-xs text-gray-500">Receive updates via email</p>
                                </div>
                                <label class="relative inline-flex items-center cursor-pointer">
                                    <input type="checkbox" name="email_notifications" value="1" 
                                           <?php echo ($user_data['email_notifications'] ?? 1) ? 'checked' : ''; ?> class="sr-only peer">
                                    <div class="w-11 h-6 bg-gray-200 peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-primary/30 rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-primary"></div>
                                </label>
                            </div>
                            <div class="flex items-center justify-between p-4 bg-gray-50 rounded-xl">
                                <div>
                                    <p class="text-sm font-medium text-gray-700">Inventory Alerts</p>
                                    <p class="text-xs text-gray-500">Low stock warnings</p>
                                </div>
                                <label class="relative inline-flex items-center cursor-pointer">
                                    <input type="checkbox" name="inventory_alerts" value="1" 
                                           <?php echo ($user_data['inventory_alerts'] ?? 1) ? 'checked' : ''; ?> class="sr-only peer">
                                    <div class="w-11 h-6 bg-gray-200 peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-primary/30 rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-primary"></div>
                                </label>
                            </div>
                        </div>
                        <button type="submit" class="px-6 py-2.5 bg-green-600 text-white rounded-xl text-sm font-medium hover:bg-green-700 transition-colors">
                            Update Preferences
                        </button>
                    </form>
                </div>
            </main>
        </div>
    </div>

    <script>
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

        // Close sidebar when clicking outside on mobile
        document.addEventListener('click', (e) => {
            if (window.innerWidth < 1024) {
                if (!sidebar.contains(e.target) && !sidebarToggle.contains(e.target)) {
                    sidebar.classList.add('-translate-x-full');
                    sidebarOverlay.classList.add('hidden');
                }
            }
        });

        // Form validation for password change with SweetAlert
        document.querySelector('form[action*="change_password"]').addEventListener('submit', function(e) {
            const newPassword = this.querySelector('input[name="new_password"]').value;
            const confirmPassword = this.querySelector('input[name="confirm_password"]').value;
            
            if (newPassword !== confirmPassword) {
                e.preventDefault();
                Swal.fire({
                    icon: 'error',
                    title: 'Password Mismatch',
                    text: 'New passwords do not match!',
                    confirmButtonColor: '#dc2626',
                    confirmButtonText: 'OK',
                    customClass: {
                        popup: 'rounded-2xl',
                        confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                    }
                });
                return false;
            }
            
            if (newPassword.length < 6) {
                e.preventDefault();
                Swal.fire({
                    icon: 'warning',
                    title: 'Password Too Short',
                    text: 'New password must be at least 6 characters long!',
                    confirmButtonColor: '#f59e0b',
                    confirmButtonText: 'OK',
                    customClass: {
                        popup: 'rounded-2xl',
                        confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                    }
                });
                return false;
            }
        });

        // Form validation for profile update with SweetAlert
        document.querySelector('form[action*="update_profile"]').addEventListener('submit', function(e) {
            const email = this.querySelector('input[name="email"]').value;
            const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
            
            if (!emailRegex.test(email)) {
                e.preventDefault();
                Swal.fire({
                    icon: 'error',
                    title: 'Invalid Email',
                    text: 'Please enter a valid email address!',
                    confirmButtonColor: '#dc2626',
                    confirmButtonText: 'OK',
                    customClass: {
                        popup: 'rounded-2xl',
                        confirmButton: 'rounded-xl px-6 py-2.5 text-sm font-medium'
                    }
                });
                return false;
            }
        });

        // Toggle password visibility
        function togglePassword(fieldId) {
            const passwordField = document.getElementById(fieldId);
            const eyeIcon = document.getElementById(fieldId + '_eye');
            
            if (passwordField.type === 'password') {
                passwordField.type = 'text';
                // Change eye icon to eye-slash (password is now visible)
                eyeIcon.innerHTML = `
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"></path>
                `;
            } else {
                passwordField.type = 'password';
                // Change eye icon back to eye (password is now hidden)
                eyeIcon.innerHTML = `
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path>
                `;
            }
        }
    </script>
</body>
</html>
