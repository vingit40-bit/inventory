<?php
session_start();
include 'config/connect.php';
include 'config/auth.php';

const CASHIER_BRANCH_MATCH_RADIUS_METERS = 30;
const CASHIER_LOCATION_MAX_ACCURACY_METERS = 500;

function calculateDistanceMeters($lat1, $lng1, $lat2, $lng2) {
    $earthRadiusMeters = 6371000;
    $lat1Rad = deg2rad((float) $lat1);
    $lat2Rad = deg2rad((float) $lat2);
    $deltaLat = deg2rad((float) $lat2 - (float) $lat1);
    $deltaLng = deg2rad((float) $lng2 - (float) $lng1);

    $a = sin($deltaLat / 2) * sin($deltaLat / 2)
        + cos($lat1Rad) * cos($lat2Rad)
        * sin($deltaLng / 2) * sin($deltaLng / 2);

    return $earthRadiusMeters * (2 * atan2(sqrt($a), sqrt(1 - $a)));
}

function findClosestBranchByLocation($conn, $latitude, $longitude) {
    $stmt = $conn->prepare("
        SELECT id, branch_name, branch_code, branch_latitude, branch_longitude
        FROM branches
        WHERE status = 'active'
          AND branch_latitude IS NOT NULL
          AND branch_longitude IS NOT NULL
    ");

    if (!$stmt) {
        return null;
    }

    $stmt->execute();
    $result = $stmt->get_result();
    $closestBranch = null;
    $closestDistance = null;

    while ($branch = $result->fetch_assoc()) {
        $distance = calculateDistanceMeters(
            $latitude,
            $longitude,
            $branch['branch_latitude'],
            $branch['branch_longitude']
        );

        if ($closestDistance === null || $distance < $closestDistance) {
            $closestDistance = $distance;
            $closestBranch = $branch;
            $closestBranch['distance_meters'] = $distance;
        }
    }

    $stmt->close();

    return $closestBranch;
}

$needsCashierLocation = false;

function completeLogin($user, $branchId, $branchName, $loginLatitude = null, $loginLongitude = null, $loginAccuracy = null, $matchedBranch = null) {
    session_regenerate_id(true);

    $_SESSION['user_id'] = $user['id'];
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['user_role'] = $user['role'];
    $_SESSION['user_first_name'] = $user['first_name'];
    $_SESSION['user_last_name'] = $user['last_name'];
    $_SESSION['user_branch_id'] = (int) $branchId;
    $_SESSION['user_branch_name'] = $branchName;
    $_SESSION['user_name'] = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
    $_SESSION['login_ip_address'] = $_SERVER['REMOTE_ADDR'] ?? '';
    $_SESSION['login_latitude'] = is_numeric($loginLatitude) ? (float) $loginLatitude : null;
    $_SESSION['login_longitude'] = is_numeric($loginLongitude) ? (float) $loginLongitude : null;
    $_SESSION['login_location_accuracy_meters'] = is_numeric($loginAccuracy) ? (int) round((float) $loginAccuracy) : null;
    $_SESSION['login_branch_match_distance_meters'] = isset($matchedBranch['distance_meters']) ? (int) round($matchedBranch['distance_meters']) : null;
    $_SESSION['logged_in'] = true;

    unset($_SESSION['pending_cashier_login_user']);

    header('Location: ' . getRedirectUrl($user['role']));
    exit();
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $loginAction = $_POST['login_action'] ?? 'login';
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $loginLatitude = trim($_POST['login_latitude'] ?? '');
    $loginLongitude = trim($_POST['login_longitude'] ?? '');
    $loginAccuracy = trim($_POST['login_accuracy'] ?? '');

    if ($loginAction === 'cashier_location_login') {
        $user = $_SESSION['pending_cashier_login_user'] ?? null;

        if (!$user || ($user['role'] ?? '') !== 'cashier') {
            $error = 'Cashier login session expired. Please enter your email and password again.';
        } else if (!is_numeric($loginLatitude) || !is_numeric($loginLongitude)) {
            unset($_SESSION['pending_cashier_login_user']);
            $error = 'Cashier login requires location access. Please allow location and try again.';
        } else if (!is_numeric($loginAccuracy) || (float) $loginAccuracy > CASHIER_LOCATION_MAX_ACCURACY_METERS) {
            unset($_SESSION['pending_cashier_login_user']);
            $error = 'Your location is not accurate enough for cashier login. Please turn on precise location/GPS and try again.';
        } else {
            $matchedBranch = findClosestBranchByLocation($conn, (float) $loginLatitude, (float) $loginLongitude);
            $matchDistance = isset($matchedBranch['distance_meters']) ? (float) $matchedBranch['distance_meters'] : null;

            if (!$matchedBranch || $matchDistance === null || $matchDistance > CASHIER_BRANCH_MATCH_RADIUS_METERS) {
                unset($_SESSION['pending_cashier_login_user']);
                $nearestBranchText = $matchedBranch
                    ? ' Nearest branch: ' . ($matchedBranch['branch_name'] ?? 'Unknown') . ' (' . (int) round($matchDistance) . 'm away).'
                    : '';
                $error = 'You are not within ' . CASHIER_BRANCH_MATCH_RADIUS_METERS . 'm of an active branch.' . $nearestBranchText;
            } else {
                completeLogin(
                    $user,
                    (int) $matchedBranch['id'],
                    $matchedBranch['branch_name'] ?? '',
                    $loginLatitude,
                    $loginLongitude,
                    $loginAccuracy,
                    $matchedBranch
                );
            }
        }
    } else {
        unset($_SESSION['pending_cashier_login_user']);

        $user = authenticateUser($email, $password);

        if ($user) {
            if (($user['role'] ?? '') === 'cashier') {
                $_SESSION['pending_cashier_login_user'] = $user;
                $needsCashierLocation = true;
            } else {
                completeLogin(
                    $user,
                    isset($user['branch_id']) ? (int) $user['branch_id'] : 0,
                    $user['branch_name'] ?? '',
                    null,
                    null,
                    null,
                    null
                );
            }
        } else {
            $error = "Invalid email or password";
        }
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
        .scan-qr-wrapper-mobile {
            display: none;
        }
        .scan-qr-desktop {
            text-align: center;
            margin-top: 15px;
        }
        .scan-qr-btn {
            display: inline-block;
            background-color: #ff6b35;
            color: white;
            border: none;
            border-radius: 6px;
            font-size: 15px;
            font-weight: bold;
            padding: 10px 16px;
            text-decoration: none;
            transition: background-color 0.2s;
        }
        .scan-qr-btn:hover {
            background-color: #e55a2b;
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
        .location-message {
            color: #606770;
            font-size: 13px;
            line-height: 1.4;
            margin-bottom: 12px;
            min-height: 18px;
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
            .scan-qr-wrapper-mobile {
                display: block;
                text-align: right;
                margin-bottom: 8px;
            }
            .scan-qr-desktop {
                display: none;
            }
            .scan-qr-btn {
                font-size: 14px;
                padding: 8px 14px;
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
                    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
                <?php endif; ?>
               
                <form id="loginForm" action="#" method="POST">
                    <input type="hidden" id="loginAction" name="login_action" value="login">
                    <input type="hidden" id="loginLatitude" name="login_latitude">
                    <input type="hidden" id="loginLongitude" name="login_longitude">
                    <input type="hidden" id="loginAccuracy" name="login_accuracy">
                    <div id="locationStatus" class="location-message"></div>
                    <div class="scan-qr-wrapper-mobile">
                        <a href="attendance/scanqr.php" class="scan-qr-btn">Scan QR for Attendance</a>
                    </div>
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
            <div class="scan-qr-desktop">
                <a href="attendance/scanqr.php" class="create-btn" style="display: inline-block; text-decoration: none; background-color: #ff6b35;">Scan QR for Attendance</a>
            </div>
        </div>
    </div>
    <script>
        const loginForm = document.getElementById('loginForm');
        const loginButton = loginForm?.querySelector('.login-btn');
        const locationStatus = document.getElementById('locationStatus');
        const loginAction = document.getElementById('loginAction');
        const latitudeInput = document.getElementById('loginLatitude');
        const longitudeInput = document.getElementById('loginLongitude');
        const accuracyInput = document.getElementById('loginAccuracy');
        const needsCashierLocation = <?php echo $needsCashierLocation ? 'true' : 'false'; ?>;

        function requestCashierLocation() {
            if (!loginForm || !navigator.geolocation) {
                if (locationStatus) {
                    locationStatus.textContent = 'This browser cannot share location. Cashier login requires location access.';
                }
                return;
            }

            if (locationStatus) {
                locationStatus.textContent = 'Checking your current branch location...';
            }
            if (loginButton) {
                loginButton.disabled = true;
                loginButton.textContent = 'Checking Location...';
            }

            navigator.geolocation.getCurrentPosition(
                (position) => {
                    loginAction.value = 'cashier_location_login';
                    latitudeInput.value = String(position.coords.latitude);
                    longitudeInput.value = String(position.coords.longitude);
                    accuracyInput.value = String(position.coords.accuracy);
                    loginForm.submit();
                },
                () => {
                    if (locationStatus) {
                        locationStatus.textContent = 'Location was not shared. Cashier accounts must allow location access.';
                    }
                    if (loginButton) {
                        loginButton.disabled = false;
                        loginButton.textContent = 'Log In';
                    }
                },
                {
                    enableHighAccuracy: true,
                    timeout: 10000,
                    maximumAge: 0
                }
            );
        }

        if (needsCashierLocation) {
            requestCashierLocation();
        }
    </script>
</body>
</html>
