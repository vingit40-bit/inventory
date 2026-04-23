<?php
session_start();
include 'config/connect.php';
include 'config/auth.php';

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = $_POST['email'] ?? '';
    $password = $_POST['password'] ?? '';

    $user = authenticateUser($email, $password);
    
    if ($user) {
        // Login successful
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['user_email'] = $user['email'];
        $_SESSION['user_role'] = $user['role'];
        $_SESSION['user_first_name'] = $user['first_name'];
        $_SESSION['user_last_name'] = $user['last_name'];
        $_SESSION['user_branch_id'] = isset($user['branch_id']) ? (int) $user['branch_id'] : 0;
        $_SESSION['user_branch_name'] = $user['branch_name'] ?? '';
        $_SESSION['user_name'] = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
        $_SESSION['logged_in'] = true;
        
        // Redirect to appropriate page
        $redirectUrl = getRedirectUrl($user['role']);
        header('Location: ' . $redirectUrl);
        exit();
    } else {
        $error = "Invalid email or password";
    }
}

// Check if already logged in
checkAuthRedirect();

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tin&mig - Log In or Sign Up</title>
    <link rel="icon" href="assets/logo/logo.png">
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, Ubuntu, sans-serif;
            background-color: #e8e8e8;
            background-image: url('assets/images/5082238.jpg');
            background-size: cover;
            background-position: center;
            background-attachment: fixed;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }
        .container {
            display: flex;
            flex: 1;
            padding: 20px;
            max-width: 980px;
            margin: 0 auto;
            width: 100%;
        }
        .left-section {
            flex: 1;
            display: flex;
            flex-direction: column;
            justify-content: center;
            padding-right: 32px;
        }
        .logo {
            color: #1877f2;
            font-size: 60px;
            font-weight: bold;
            letter-spacing: -2px;
            margin-bottom: 0;
        }
        .tagline {
            font-size: 28px;
            line-height: 32px;
            font-weight: normal;
            color: #1c1e21;
            margin-bottom: 20px;
        }
        .right-section {
            flex: 1;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
        }
        .login-card {
            background: white;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1), 0 8px 16px rgba(0, 0, 0, 0.1);
            padding: 20px;
            width: 396px;
            max-width: 100%;
        }
        .subtitle {
            font-size: 15px;
            color: #606770;
            margin-bottom: 20px;
            line-height: 1.5;
        }
        .login-card .form-group {
            margin-bottom: 16px;
            text-align: left;
        }
        .login-card label {
            display: block;
            font-size: 14px;
            font-weight: 600;
            color: #1c1e21;
            margin-bottom: 6px;
        }
        .login-card input {
            width: 100%;
            padding: 14px 16px;
            border: 1px solid #dddfe2;
            border-radius: 6px;
            font-size: 17px;
            outline: none;
            transition: border-color 0.2s;
        }
        .login-card input:focus {
            border-color: #1877f2;
            box-shadow: 0 0 0 2px #e7f3ff;
        }
        .login-card input::placeholder {
            color: #8a8d91;
        }
        .login-btn {
            width: 100%;
            background-color: #1877f2;
            color: white;
            border: none;
            border-radius: 6px;
            font-size: 20px;
            font-weight: bold;
            padding: 12px;
            cursor: pointer;
            transition: background-color 0.2s;
        }
        .login-btn:hover {
            background-color: #166fe5;
        }
        .forgot-link {
            display: block;
            text-align: center;
            color: #1877f2;
            text-decoration: none;
            font-size: 14px;
            margin-top: 16px;
            margin-bottom: 20px;
        }
        .forgot-link:hover {
            text-decoration: underline;
        }
        .divider {
            border-bottom: 1px solid #dadde1;
            margin: 20px 0;
        }
        .create-btn {
            width: 100%;
            background-color: #42b72a;
            color: white;
            border: none;
            border-radius: 6px;
            font-size: 17px;
            font-weight: bold;
            padding: 12px 16px;
            cursor: pointer;
            transition: background-color 0.2s;
        }
        .create-btn:hover {
            background-color: #36a420;
        }
        .create-page-text {
            text-align: center;
            font-size: 14px;
            color: #1c1e21;
            margin-top: 20px;
        }
        .create-page-text a {
            color: #1c1e21;
            font-weight: bold;
            text-decoration: none;
        }
        .create-page-text a:hover {
            text-decoration: underline;
        }
        .error-message {
            background-color: #ffebe8;
            border: 1px solid #dc3545;
            color: #dc3545;
            padding: 10px 14px;
            border-radius: 6px;
            font-size: 14px;
            margin-bottom: 16px;
            text-align: center;
        }
        @media (max-width: 900px) {
            body {
                min-height: auto;
            }
            .container {
                flex-direction: column;
                padding: 0;
                flex: auto;
            }
            .left-section {
                padding: 0 20px 0px;
                text-align: center;
            }
            .logo {
                font-size: 48px;
            }
            .tagline {
                font-size: 24px;
            }
            .right-section {
                padding: 0 20px;
                justify-content: flex-start;
            }
            .login-card {
                width: 100%;
                max-width: 400px;
                margin: 0 auto;
            }
        }
        @media (max-width: 480px) {
            body {
                min-height: auto;
            }
            .container {
                padding: 0;
            }
            .left-section {
                padding: 0 15px 0px;
            }
            .logo {
                font-size: 40px;
            }
            .tagline {
                font-size: 20px;
                line-height: 28px;
            }
            .right-section {
                padding: 0 15px;
            }
            .login-card {
                padding: 24px 20px;
            }
            .login-card input {
                padding: 16px 14px;
                font-size: 16px;
            }
            .login-btn {
                font-size: 18px;
                padding: 14px;
            }
            .create-btn {
                font-size: 16px;
                padding: 14px 16px;
            }
            .subtitle {
                font-size: 14px;
            }
            .forgot-link {
                font-size: 13px;
                margin-top: 14px;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="left-section">
            <img src="assets/logo/logo.png" alt="Tin&mig Logo" class="logo" style="width: 300px; height: auto; margin: 0 auto 10px auto;">
        </div>
        <div class="right-section">
            <div class="login-card">
                <?php if (isset($error)): ?>
                    <div class="error-message"><?php echo $error; ?></div>
                <?php endif; ?>
               
                <form action="#" method="POST">
                    <div class="form-group">
                        <label for="email">Email Address</label>
                        <input type="text" id="email" name="email" placeholder="Enter your email" required>
                    </div>
                    <div class="form-group">
                        <label for="password">Password</label>
                        <input type="password" id="password" name="password" placeholder="Enter your password" required>
                    </div>
                    <button type="submit" class="login-btn">Log In</button>
                    <a href="features/forgot.php" class="forgot-link">Forgot password?</a>
                    <div class="divider"></div>
                </form>
            </div>
        </div>
    </div>
</body>
</html>
