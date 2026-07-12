<?php
session_start();
date_default_timezone_set('Asia/Manila');

// Check if user is logged in and is cashier
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || $_SESSION['user_role'] !== 'cashier') {
    header('Location: ../index.php');
    exit();
}

// Include database connection
require_once '../config/connect.php';

const ATTENDANCE_BRANCH_MATCH_RADIUS_METERS = 30;
const ATTENDANCE_LOCATION_MAX_ACCURACY_METERS = 500;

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
        SELECT id, branch_name, branch_code, barangay_name, street_address, city_name, branch_latitude, branch_longitude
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

function getUserBranchInfo($conn, $userId) {
    $userId = (int) $userId;

    if ($userId <= 0) {
        return ['id' => 0, 'name' => ''];
    }

    $stmt = $conn->prepare("
        SELECT b.id, b.branch_name
        FROM users u
        LEFT JOIN branches b ON b.id = u.branch_id
        WHERE u.id = ?
        LIMIT 1
    ");
    if (!$stmt) {
        return ['id' => 0, 'name' => ''];
    }

    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();

    return [
        'id' => (int) ($row['id'] ?? 0),
        'name' => trim((string) ($row['branch_name'] ?? '')),
    ];
}

function getPendingBranchExpenseCount($conn, $userId, array $branchCandidates) {
    $userId = (int) $userId;
    $branchValues = [];

    foreach ($branchCandidates as $candidate) {
        $value = trim((string) $candidate);
        if ($value !== '' && !in_array($value, $branchValues, true)) {
            $branchValues[] = $value;
        }
    }

    if ($userId <= 0 && empty($branchValues)) {
        return 0;
    }

    $conditions = [];
    $types = '';
    $params = [];

    if ($userId > 0) {
        $conditions[] = 'created_by = ?';
        $types .= 'i';
        $params[] = $userId;
    }

    if (!empty($branchValues)) {
        $placeholders = implode(',', array_fill(0, count($branchValues), '?'));
        $conditions[] = "branch_id IN ($placeholders)";
        $types .= str_repeat('s', count($branchValues));
        foreach ($branchValues as $branchValue) {
            $params[] = $branchValue;
        }
    }

    $whereClause = implode(' OR ', $conditions);
    $stmt = $conn->prepare("SELECT COUNT(*) AS pending_count FROM branch_expenses WHERE status = 'pending' AND ($whereClause)");
    if (!$stmt) {
        throw new Exception('Unable to check pending branch expenses.');
    }

    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();

    return (int) ($row['pending_count'] ?? 0);
}

function ensureAttendanceLocationColumns() {
    global $conn;

    $queries = [
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_in_latitude DECIMAL(10,8) DEFAULT NULL AFTER time_in",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_in_longitude DECIMAL(11,8) DEFAULT NULL AFTER time_in_latitude",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_in_location_text VARCHAR(255) DEFAULT NULL AFTER time_in_longitude",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_in_branch_id INT DEFAULT NULL AFTER time_in_location_text",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_in_branch_name VARCHAR(255) DEFAULT NULL AFTER time_in_branch_id",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_in_face_image VARCHAR(500) DEFAULT NULL AFTER time_in_branch_name",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_in_qr_scan_timestamp TIMESTAMP NULL AFTER time_in_face_image",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_in_face_capture_timestamp TIMESTAMP NULL AFTER time_in_qr_scan_timestamp",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_out_latitude DECIMAL(10,8) DEFAULT NULL AFTER time_out",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_out_longitude DECIMAL(11,8) DEFAULT NULL AFTER time_out_latitude",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_out_location_text VARCHAR(255) DEFAULT NULL AFTER time_out_longitude",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_out_branch_id INT DEFAULT NULL AFTER time_out_location_text",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_out_branch_name VARCHAR(255) DEFAULT NULL AFTER time_out_branch_id",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_out_face_image VARCHAR(500) DEFAULT NULL AFTER time_out_branch_name",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_out_qr_scan_timestamp TIMESTAMP NULL AFTER time_out_face_image",
        "ALTER TABLE attendance ADD COLUMN IF NOT EXISTS time_out_face_capture_timestamp TIMESTAMP NULL AFTER time_out_qr_scan_timestamp"
    ];

    foreach ($queries as $sql) {
        if (!mysqli_query($conn, $sql)) {
            return false;
        }
    }

    return true;
}

if (!ensureAttendanceLocationColumns()) {
    die('Unable to prepare attendance location columns.');
}

// Get current user and branch information
$current_user = $_SESSION['user_id'] ?? null;
$current_branch_id = $_SESSION['user_branch_id'] ?? null;
$branch_info = null;
$branches = [];

if ($current_branch_id) {
    $branch_query = "SELECT branch_name, branch_code, barangay_name, street_address, city_name, branch_latitude, branch_longitude FROM branches WHERE id = ?";
    $branch_stmt = $conn->prepare($branch_query);
    $branch_stmt->bind_param("i", $current_branch_id);
    $branch_stmt->execute();
    $branch_result = $branch_stmt->get_result();
    $branch_info = $branch_result->fetch_assoc();
}

$branches_result = $conn->query("SELECT id, branch_name, barangay_name, street_address, city_name, branch_latitude, branch_longitude FROM branches WHERE status = 'active' AND branch_latitude IS NOT NULL AND branch_longitude IS NOT NULL ORDER BY branch_name");
if ($branches_result) {
    while ($row = $branches_result->fetch_assoc()) {
        $branches[] = [
            'id' => (int) $row['id'],
            'branch_name' => (string) $row['branch_name'],
            'barangay_name' => (string) ($row['barangay_name'] ?? ''),
            'street_address' => (string) ($row['street_address'] ?? ''),
            'city_name' => (string) ($row['city_name'] ?? ''),
            'branch_latitude' => isset($row['branch_latitude']) ? (float) $row['branch_latitude'] : null,
            'branch_longitude' => isset($row['branch_longitude']) ? (float) $row['branch_longitude'] : null,
        ];
    }
}

// Handle AJAX request to fetch employee info from QR code
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'fetch_employee') {
    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => '', 'data' => null];
    
    try {
        $qr_data = trim($_POST['qr_data'] ?? '');
        
        if (empty($qr_data)) {
            throw new Exception('QR data is empty');
        }
        
        // Parse QR data - handle "EMPLOYEE:NAME" format
        $search_term = $qr_data;
        if (strpos($qr_data, 'EMPLOYEE:') === 0) {
            $employee_name = trim(substr($qr_data, 9)); // Remove "EMPLOYEE:" prefix
            $search_term = $employee_name;
        }
        
        // Try to find user by QR code, ID, email, or name
        $query = "SELECT id, first_name, last_name, role, email, phone, branch_id 
                  FROM users 
                  WHERE (qr_code = ? OR id = ? OR email = ? OR CONCAT(first_name, ' ', last_name) = ? OR first_name = ? OR last_name = ?) AND is_active = 1";
        $stmt = $conn->prepare($query);
        $stmt->bind_param("sissss", $qr_data, $qr_data, $qr_data, $search_term, $search_term, $search_term);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows > 0) {
            $user = $result->fetch_assoc();
            $response['success'] = true;
            $response['message'] = 'Employee found';
            $response['data'] = [
                'id' => $user['id'],
                'name' => trim($user['first_name'] . ' ' . $user['last_name']),
                'role' => ucfirst($user['role']),
                'email' => $user['email'],
                'phone' => $user['phone'],
                'branch_id' => $user['branch_id']
            ];
        } else {
            $response['message'] = 'Employee not found';
        }
        
    } catch (Exception $e) {
        $response['message'] = 'Error: ' . $e->getMessage();
    }
    
    echo json_encode($response);
    exit();
}

// Handle attendance recording (time in/time out)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'record_attendance') {
    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => '', 'data' => null];
    
    try {
        $user_id = intval($_POST['user_id'] ?? 0);
        $location_barangay = trim($_POST['location_barangay'] ?? '');
        $exact_location_text = trim($_POST['exact_location_text'] ?? '');
        $scan_latitude = isset($_POST['scan_latitude']) && $_POST['scan_latitude'] !== '' ? (float) $_POST['scan_latitude'] : null;
        $scan_longitude = isset($_POST['scan_longitude']) && $_POST['scan_longitude'] !== '' ? (float) $_POST['scan_longitude'] : null;
        $scan_accuracy = isset($_POST['scan_accuracy']) && $_POST['scan_accuracy'] !== '' ? (float) $_POST['scan_accuracy'] : null;
        $type = $_POST['type'] ?? 'time_in'; // 'time_in' or 'time_out'
        $face_image_path = trim($_POST['face_image_path'] ?? '');
        
        if ($user_id === 0) {
            throw new Exception('Invalid user ID');
        }

        // Fetch user role for restriction check
        $user_role_query = "SELECT role FROM users WHERE id = ? AND is_active = 1";
        $user_role_stmt = $conn->prepare($user_role_query);
        $user_role_stmt->bind_param("i", $user_id);
        $user_role_stmt->execute();
        $user_role_result = $user_role_stmt->get_result();
        $user_role = ($user_role_result && $user_role_result->num_rows > 0) ? $user_role_result->fetch_assoc()['role'] : '';

        if (empty($location_barangay)) {
            throw new Exception('Location (barangay) is required');
        }

        if ($scan_latitude === null || $scan_longitude === null) {
            throw new Exception('Exact scan location is required. Please allow device location and try again.');
        }

        if ($scan_accuracy === null || $scan_accuracy > ATTENDANCE_LOCATION_MAX_ACCURACY_METERS) {
            throw new Exception('Scan location is not accurate enough for attendance. Please turn on precise location/GPS and try again.');
        }

        $scan_branch = findClosestBranchByLocation($conn, $scan_latitude, $scan_longitude);
        $scan_distance = isset($scan_branch['distance_meters']) ? (float) $scan_branch['distance_meters'] : null;

        if (!$scan_branch || $scan_distance === null || $scan_distance > ATTENDANCE_BRANCH_MATCH_RADIUS_METERS) {
            $nearestBranchText = $scan_branch
                ? ' Nearest branch: ' . ($scan_branch['branch_name'] ?? 'Unknown') . ' (' . (int) round($scan_distance) . 'm away).'
                : '';
            throw new Exception('QR attendance can only be recorded within ' . ATTENDANCE_BRANCH_MATCH_RADIUS_METERS . 'm of an active branch.' . $nearestBranchText);
        }

        $current_branch_id = (int) $scan_branch['id'];
        $current_branch_name = trim((string) ($scan_branch['branch_name'] ?? ''));
        $user_branch_info = getUserBranchInfo($conn, $user_id);

        if ($exact_location_text === '') {
            $exact_location_text = $location_barangay;
        }
        
        $today = date('Y-m-d');
        $current_time = date('H:i:s');
        
        // Check if there's an active attendance (time in without time out) for today
        $check_query = "SELECT id, time_in, time_out, location_barangay, time_in_branch_id, time_in_branch_name FROM attendance WHERE user_id = ? AND date = ? AND time_in IS NOT NULL AND time_out IS NULL ORDER BY id DESC LIMIT 1";
        $check_stmt = $conn->prepare($check_query);
        $check_stmt->bind_param("is", $user_id, $today);
        $check_stmt->execute();
        $check_result = $check_stmt->get_result();
        
        if ($check_result->num_rows > 0) {
            $existing = $check_result->fetch_assoc();
            $existingBranchId = isset($existing['time_in_branch_id']) ? (int) $existing['time_in_branch_id'] : 0;
            $existingBranchName = trim((string) ($existing['time_in_branch_name'] ?? ''));
            
            if ($type === 'time_in') {
                $activeBranchLabel = $existingBranchName !== '' ? $existingBranchName : $existing['location_barangay'];
                throw new Exception('Already timed in today at branch ' . $activeBranchLabel . '. Please time out there first.');
            } else {
                // time_out
                if ($existing['time_out']) {
                    throw new Exception('Already timed out today');
                }

                if ($existingBranchId > 0 && $existingBranchId !== $current_branch_id) {
                    $timeInBranchLabel = $existingBranchName !== '' ? $existingBranchName : 'the time-in branch';
                    throw new Exception('You timed in at ' . $timeInBranchLabel . '. Please time out at the same branch.');
                }

                // Check if user is cashier - only cashiers are blocked from timing out with pending expenses
                if (strtolower($user_role) === 'cashier') {
                    $pendingExpenseCount = getPendingBranchExpenseCount($conn, $user_id, [
                        $current_branch_id,
                        $current_branch_name,
                        $existingBranchId,
                        $existingBranchName,
                        $user_branch_info['id'],
                        $user_branch_info['name'],
                    ]);
                    if ($pendingExpenseCount > 0) {
                        throw new Exception(
                            'Cannot time out. You have ' . $pendingExpenseCount . ' pending expense(s) that need approval from admin. Please submit all expenses or wait for approval.'
                        );
                    }
                }
                // Non-cashier users can time out even with pending expenses
                
                // Update time out - simplified version first
                error_log("Time Out Update Debug: existing_id=" . $existing['id'] . ", current_time=$current_time, face_image_path=$face_image_path");
                
                // Try basic time out update first
                $basic_update_query = "UPDATE attendance SET time_out = ?, updated_at = NOW() WHERE id = ?";
                $basic_update_stmt = $conn->prepare($basic_update_query);
                
                if (!$basic_update_stmt) {
                    throw new Exception('Failed to prepare basic time out update: ' . $conn->error);
                }
                
                $basic_bind_result = $basic_update_stmt->bind_param("si", $current_time, $existing['id']);
                if (!$basic_bind_result) {
                    throw new Exception('Failed to bind basic time out parameters: ' . $basic_update_stmt->error);
                }
                
                $basic_execute_result = $basic_update_stmt->execute();
                if (!$basic_execute_result) {
                    throw new Exception('Failed to execute basic time out update: ' . $basic_update_stmt->error);
                }
                
                error_log("Basic time out update successful for ID: " . $existing['id']);
                
                // Now try to update with additional data if basic update worked
                if ($face_image_path || $scan_latitude || $scan_longitude) {
                    $update_fields = [];
                    $update_params = [];
                    $update_types = "";
                    
                    if ($scan_latitude !== null) {
                        $update_fields[] = "time_out_latitude = ?";
                        $update_params[] = $scan_latitude;
                        $update_types .= "d";
                    }
                    
                    if ($scan_longitude !== null) {
                        $update_fields[] = "time_out_longitude = ?";
                        $update_params[] = $scan_longitude;
                        $update_types .= "d";
                    }
                    
                    if ($exact_location_text) {
                        $update_fields[] = "time_out_location_text = ?";
                        $update_params[] = $exact_location_text;
                        $update_types .= "s";
                    }
                    
                    if ($current_branch_id) {
                        $update_fields[] = "time_out_branch_id = ?";
                        $update_params[] = $current_branch_id;
                        $update_types .= "i";
                    }
                    
                    if ($current_branch_name) {
                        $update_fields[] = "time_out_branch_name = ?";
                        $update_params[] = $current_branch_name;
                        $update_types .= "s";
                    }
                    
                    if ($face_image_path) {
                        $update_fields[] = "time_out_face_image = ?";
                        $update_params[] = $face_image_path;
                        $update_types .= "s";
                        
                        $qr_scan_timestamp = date('Y-m-d H:i:s');
                        $update_fields[] = "time_out_qr_scan_timestamp = ?";
                        $update_params[] = $qr_scan_timestamp;
                        $update_types .= "s";
                        
                        $face_capture_timestamp = date('Y-m-d H:i:s');
                        $update_fields[] = "time_out_face_capture_timestamp = ?";
                        $update_params[] = $face_capture_timestamp;
                        $update_types .= "s";
                    }
                    
                    if (!empty($update_fields)) {
                        $update_params[] = $existing['id'];
                        $update_types .= "i";
                        
                        $additional_update_query = "UPDATE attendance SET " . implode(', ', $update_fields) . " WHERE id = ?";
                        $additional_update_stmt = $conn->prepare($additional_update_query);
                        
                        if ($additional_update_stmt) {
                            $additional_update_stmt->bind_param($update_types, ...$update_params);
                            $additional_update_stmt->execute();
                            error_log("Time out record updated with additional data");
                        }
                    }
                }
                
                $response['success'] = true;
                $response['message'] = 'Time out recorded successfully';
                $response['data'] = ['time' => $current_time, 'type' => 'time_out', 'location' => $exact_location_text];
            }
        } else {
            // No active attendance - check if there are completed records for today
            $completed_check_query = "SELECT id FROM attendance WHERE user_id = ? AND date = ? AND time_in IS NOT NULL AND time_out IS NOT NULL";
            $completed_stmt = $conn->prepare($completed_check_query);
            $completed_stmt->bind_param("is", $user_id, $today);
            $completed_stmt->execute();
            $completed_result = $completed_stmt->get_result();
            
            if ($type === 'time_out') {
                throw new Exception('Must time in first');
            }
            
            // Create new attendance record - simplified version first
            error_log("Attendance Insert Debug: user_id=$user_id, date=$today, time_in=$current_time, face_image_path=$face_image_path");
            
            // Try basic insert first without new columns
            $basic_insert_query = "INSERT INTO attendance (user_id, date, time_in, location_barangay, status) VALUES (?, ?, ?, ?, 'present')";
            
            $basic_insert_stmt = $conn->prepare($basic_insert_query);
            if (!$basic_insert_stmt) {
                throw new Exception('Failed to prepare basic attendance insert: ' . $conn->error);
            }
            
            $basic_bind_result = $basic_insert_stmt->bind_param("isss", $user_id, $today, $current_time, $location_barangay);
            if (!$basic_bind_result) {
                throw new Exception('Failed to bind basic attendance parameters: ' . $basic_insert_stmt->error);
            }
            
            $basic_execute_result = $basic_insert_stmt->execute();
            if (!$basic_execute_result) {
                throw new Exception('Failed to execute basic attendance insert: ' . $basic_insert_stmt->error);
            }
            
            $inserted_id = $basic_insert_stmt->insert_id;
            error_log("Basic attendance record created successfully with ID: $inserted_id");
            
            // Now try to update with additional data if basic insert worked
            if ($inserted_id && ($face_image_path || $scan_latitude || $scan_longitude)) {
                $update_fields = [];
                $update_params = [];
                $update_types = "";
                
                if ($scan_latitude !== null) {
                    $update_fields[] = "time_in_latitude = ?";
                    $update_params[] = $scan_latitude;
                    $update_types .= "d";
                }
                
                if ($scan_longitude !== null) {
                    $update_fields[] = "time_in_longitude = ?";
                    $update_params[] = $scan_longitude;
                    $update_types .= "d";
                }
                
                if ($exact_location_text) {
                    $update_fields[] = "time_in_location_text = ?";
                    $update_params[] = $exact_location_text;
                    $update_types .= "s";
                }
                
                if ($current_branch_id) {
                    $update_fields[] = "time_in_branch_id = ?";
                    $update_params[] = $current_branch_id;
                    $update_types .= "i";
                }
                
                if ($current_branch_name) {
                    $update_fields[] = "time_in_branch_name = ?";
                    $update_params[] = $current_branch_name;
                    $update_types .= "s";
                }
                
                if ($face_image_path) {
                    $update_fields[] = "time_in_face_image = ?";
                    $update_params[] = $face_image_path;
                    $update_types .= "s";
                    
                    $qr_scan_timestamp = date('Y-m-d H:i:s');
                    $update_fields[] = "time_in_qr_scan_timestamp = ?";
                    $update_params[] = $qr_scan_timestamp;
                    $update_types .= "s";
                    
                    $face_capture_timestamp = date('Y-m-d H:i:s');
                    $update_fields[] = "time_in_face_capture_timestamp = ?";
                    $update_params[] = $face_capture_timestamp;
                    $update_types .= "s";
                }
                
                if (!empty($update_fields)) {
                    $update_params[] = $inserted_id;
                    $update_types .= "i";
                    
                    $update_query = "UPDATE attendance SET " . implode(', ', $update_fields) . " WHERE id = ?";
                    $update_stmt = $conn->prepare($update_query);
                    
                    if ($update_stmt) {
                        $update_stmt->bind_param($update_types, ...$update_params);
                        $update_stmt->execute();
                        error_log("Attendance record updated with additional data");
                    }
                }
            }
            
            $response['success'] = true;
            $response['message'] = 'Time in recorded successfully';
            $response['data'] = ['time' => $current_time, 'type' => 'time_in', 'location' => $exact_location_text];
        }
        
    } catch (Exception $e) {
        $response['message'] = 'Error: ' . $e->getMessage();
    }
    
    echo json_encode($response);
    exit();
}

// Handle check attendance status
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'check_attendance') {
    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => '', 'data' => null];
    
    try {
        $user_id = intval($_POST['user_id'] ?? 0);
        
        if ($user_id === 0) {
            throw new Exception('Invalid user ID');
        }
        
        $today = date('Y-m-d');
        
        $query = "SELECT time_in, time_out, location_barangay, time_in_location_text, time_out_location_text, status FROM attendance WHERE user_id = ? AND date = ? ORDER BY id DESC LIMIT 1";
        $stmt = $conn->prepare($query);
        $stmt->bind_param("is", $user_id, $today);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows > 0) {
            $attendance = $result->fetch_assoc();
            $response['success'] = true;
            $response['data'] = [
                'has_time_in' => !empty($attendance['time_in']),
                'has_time_out' => !empty($attendance['time_out']),
                'time_in' => $attendance['time_in'],
                'time_out' => $attendance['time_out'],
                'location' => $attendance['location_barangay'],
                'time_in_location' => $attendance['time_in_location_text'],
                'time_out_location' => $attendance['time_out_location_text'],
                'status' => $attendance['status']
            ];
        } else {
            $response['success'] = true;
            $response['data'] = [
                'has_time_in' => false,
                'has_time_out' => false,
                'time_in' => null,
                'time_out' => null,
                'location' => null,
                'time_in_location' => null,
                'time_out_location' => null,
                'status' => null
            ];
        }
        
    } catch (Exception $e) {
        $response['message'] = 'Error: ' . $e->getMessage();
    }
    
    echo json_encode($response);
    exit();
}

// Handle face image upload
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'upload_face') {
    // Suppress any PHP warnings/errors that could corrupt JSON output
    error_reporting(0);
    ini_set('display_errors', 0);
    
    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => '', 'image_path' => null];
    
    try {
        $employeeId = intval($_POST['employee_id'] ?? 0);
        $attendanceType = $_POST['attendance_type'] ?? 'time_in';
        
        if ($employeeId === 0) {
            throw new Exception('Invalid employee ID');
        }
        
        if (!isset($_FILES['face_image']) || $_FILES['face_image']['error'] !== UPLOAD_ERR_OK) {
            $errorCode = $_FILES['face_image']['error'] ?? 'unknown';
            throw new Exception("Upload error code: $errorCode");
        }
        
        $file = $_FILES['face_image'];
        $allowedTypes = ['image/jpeg', 'image/jpg', 'image/png'];
        
        if (!in_array($file['type'], $allowedTypes)) {
            throw new Exception('Invalid file type: ' . $file['type'] . '. Only JPEG and PNG images are allowed.');
        }
        
        if ($file['size'] > 5 * 1024 * 1024) { // 5MB limit
            throw new Exception('File size too large: ' . round($file['size'] / 1024 / 1024, 2) . 'MB. Maximum size is 5MB.');
        }
        
        // Generate unique filename using safer method
        $timestamp = date('Y-m-d_H-i-s');
        $randomSuffix = substr(md5(uniqid(mt_rand(), true)), 0, 8);
        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($extension, ['jpg', 'jpeg', 'png'])) {
            $extension = 'jpg';
        }
        $filename = "face_{$employeeId}_{$attendanceType}_{$timestamp}_{$randomSuffix}.{$extension}";
        
        // Create upload directory if it doesn't exist
        $uploadDir = '../assets/uploads/faces/';
        if (!is_dir($uploadDir)) {
            if (!mkdir($uploadDir, 0755, true)) {
                throw new Exception('Failed to create upload directory');
            }
        }
        
        // Move uploaded file
        $uploadPath = $uploadDir . $filename;
        if (!move_uploaded_file($file['tmp_name'], $uploadPath)) {
            throw new Exception('Failed to save uploaded file to: ' . $uploadPath);
        }
        
        // Verify file was uploaded successfully
        if (!file_exists($uploadPath)) {
            throw new Exception('File was not saved properly');
        }
        
        // Store only the relative path for database
        $relativePath = "faces/{$filename}";
        
        $response['success'] = true;
        $response['message'] = 'Face image uploaded successfully';
        $response['image_path'] = $relativePath;
        
    } catch (Exception $e) {
        $response['message'] = 'Upload Error: ' . $e->getMessage();
    }
    
    // Clear any output buffers that might contain HTML errors
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    
    echo json_encode($response);
    exit();
}

// Handle attendance table viewer for debugging
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'view_attendance') {
    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => '', 'data' => null];
    
    try {
        $user_id = intval($_POST['user_id'] ?? 0);
        $limit = intval($_POST['limit'] ?? 10);
        
        $query = "SELECT id, user_id, date, time_in, time_out, time_in_face_image, time_out_face_image, 
                         time_in_qr_scan_timestamp, time_in_face_capture_timestamp, location_barangay, status
                  FROM attendance 
                  ORDER BY created_at DESC 
                  LIMIT ?";
        
        $stmt = $conn->prepare($query);
        $stmt->bind_param("i", $limit);
        $stmt->execute();
        $result = $stmt->get_result();
        
        $attendance_records = [];
        while ($row = $result->fetch_assoc()) {
            $attendance_records[] = $row;
        }
        
        $response['success'] = true;
        $response['message'] = 'Attendance records retrieved';
        $response['data'] = $attendance_records;
        
    } catch (Exception $e) {
        $response['message'] = 'Error: ' . $e->getMessage();
    }
    
    echo json_encode($response);
    exit();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>QR Cashier - Tin&mig</title>
    <link rel="icon" href="../assets/logo/logo.png">
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, Ubuntu, sans-serif;
        }
        .sidebar-overlay {
            display: none;
        }
        .sidebar-overlay.active {
            display: block;
        }
        .sidebar {
            transform: translateX(-100%);
            transition: transform 0.3s ease-in-out;
        }
        .sidebar.active {
            transform: translateX(0);
        }
        .scanner-container {
            position: relative;
            width: 100%;
            max-width: 400px;
            aspect-ratio: 1;
            margin: 0 auto;
        }
        .scanner-border {
            position: absolute;
            inset: 0;
            border: 3px solid #3b82f6;
            border-radius: 16px;
            overflow: hidden;
        }
        .scanner-border::before,
        .scanner-border::after {
            content: '';
            position: absolute;
            width: 60px;
            height: 60px;
            border-color: #3b82f6;
            border-style: solid;
        }
        .scanner-border::before {
            top: 0;
            left: 0;
            border-width: 4px 0 0 4px;
            border-radius: 12px 0 0 0;
        }
        .scanner-border::after {
            bottom: 0;
            right: 0;
            border-width: 0 4px 4px 0;
            border-radius: 0 0 12px 0;
        }
        .scan-line {
            position: absolute;
            left: 10px;
            right: 10px;
            height: 3px;
            background: linear-gradient(90deg, transparent, #3b82f6, transparent);
            animation: scan 2s linear infinite;
            display: none;
        }
        .scan-line.active {
            display: block;
        }
        @keyframes scan {
            0% {
                top: 10px;
            }
            50% {
                top: calc(100% - 13px);
            }
            100% {
                top: 10px;
            }
        }
        .pulse-ring {
            position: absolute;
            inset: 0;
            border: 2px solid #3b82f6;
            border-radius: 16px;
            animation: pulse 2s ease-out infinite;
            opacity: 0;
        }
        .pulse-ring.active {
            opacity: 1;
        }
        @keyframes pulse {
            0% {
                transform: scale(1);
                opacity: 0.5;
            }
            100% {
                transform: scale(1.1);
                opacity: 0;
            }
        }
        .status-indicator {
            width: 12px;
            height: 12px;
            border-radius: 50%;
            background-color: #d1d5db;
            transition: background-color 0.3s;
        }
        .status-indicator.active {
            background-color: #22c55e;
            box-shadow: 0 0 8px #22c55e;
        }
        .status-indicator.scanning {
            background-color: #3b82f6;
            box-shadow: 0 0 8px #3b82f6;
            animation: blink 1s ease-in-out infinite;
        }
        @keyframes blink {
            0%, 100% {
                opacity: 1;
            }
            50% {
                opacity: 0.5;
            }
        }
        .result-card {
            animation: slideUp 0.3s ease-out;
        }
        @keyframes slideUp {
            from {
                opacity: 0;
                transform: translateY(20px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
    </style>
</head>
<body class="bg-gray-100 min-h-screen">
    <!-- Sidebar Overlay -->
    <div id="sidebarOverlay" class="sidebar-overlay fixed inset-0 bg-black/50 z-50"></div>
    
    <?php $cashierNavActive = 'qrcashier'; include '../includes/cashiersidebar.php'; ?>
    
    <!-- Main Container -->
    <div class="flex min-h-screen flex-col lg:h-screen lg:flex-row lg:overflow-hidden">
        
        <!-- Main Content -->
        <div class="flex w-full min-h-0 flex-col bg-white lg:w-full">
            
            <!-- Header -->
            <div class="bg-white border-b shadow-sm">
                <div class="p-4 lg:px-6 flex items-center justify-between gap-4">
                    <div class="flex items-center gap-3">
                        <button id="menuToggle" class="p-2 hover:bg-gray-100 rounded-lg">
                            <svg class="w-6 h-6 text-gray-700" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path>
                            </svg>
                        </button>
                        <img src="../assets/logo/logo.png" alt="Tin&mig Logo" class="h-10 w-auto">
                        <div>
                            <h1 class="text-xl font-bold text-gray-800">QR Cashier</h1>
                            <p class="text-xs text-gray-500">Branch: <?php echo htmlspecialchars($branch_info['branch_name'] ?? 'None'); ?></p>
                        </div>
                    </div>
                    <div class="text-sm text-gray-500 hidden sm:block"><span class="font-medium">Cashier:</span> <?php echo htmlspecialchars($_SESSION['user_name'] ?? 'User'); ?></div>
                </div>
            </div>

            <!-- QR Scanner Content -->
            <div class="flex-1 overflow-y-auto bg-gradient-to-br from-blue-50 to-white p-4 lg:p-8">
                <div class="max-w-6xl mx-auto">
                    
                    <!-- How to Use Header -->
                    <div class="bg-white rounded-2xl shadow-lg p-6 mb-6">
                        <div class="flex items-start gap-4">
                            <div class="flex-shrink-0 w-12 h-12 bg-blue-100 rounded-xl flex items-center justify-center">
                                <svg class="w-6 h-6 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                            </div>
                            <div class="flex-1">
                                <h2 class="text-lg font-semibold text-gray-800 mb-2">How to Use QR Scanner</h2>
                                <ul class="text-sm text-gray-600 space-y-1">
                                    <li class="flex items-center gap-2">
                                        <svg class="w-4 h-4 text-blue-500" fill="currentColor" viewBox="0 0 20 20">
                                            <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"></path>
                                        </svg>
                                        Click the "Start Scanner" button
                                    </li>
                                    <li class="flex items-center gap-2">
                                        <svg class="w-4 h-4 text-blue-500" fill="currentColor" viewBox="0 0 20 20">
                                            <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"></path>
                                        </svg>
                                        Position the QR code within the scanning frame
                                    </li>
                                    <li class="flex items-center gap-2">
                                        <svg class="w-4 h-4 text-blue-500" fill="currentColor" viewBox="0 0 20 20">
                                            <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"></path>
                                        </svg>
                                        Wait for the scanner to detect and decode the QR code
                                    </li>
                                </ul>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Two Column Layout -->
                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
                        
                        <!-- Left Column - Camera Scanner -->
                        <div class="bg-white rounded-2xl shadow-lg p-6 flex flex-col h-full">
                            <div class="text-center mb-6">
                                <h3 class="text-xl font-bold text-gray-800 mb-2">Camera Scanner</h3>
                                <div class="flex items-center justify-center gap-2">
                                    <span class="text-sm text-gray-500">Camera Ready</span>
                                </div>
                            </div>
                            
                            <div class="mb-5 rounded-xl border border-green-100 bg-green-50 px-4 py-3">
                                <p class="text-xs font-semibold uppercase tracking-wide text-green-700">Camera Status</p>
                                <p class="mt-1 text-sm font-semibold text-green-900">Device camera is available</p>
                                <p class="mt-1 text-xs text-green-700">Ensure camera permissions are granted for scanning</p>
                            </div>
                            
                            <div class="mb-6 flex-1">
                                <div class="scanner-container mb-6">
                                    <div class="scanner-border border-green-400">
                                        <div id="scanLineCamera" class="scan-line"></div>
                                        <div id="pulseRingCamera" class="pulse-ring"></div>
                                        <video id="cameraVideo" class="w-full h-full object-cover rounded-2xl" style="display: none;"></video>
                                        <div id="cameraPlaceholder" class="absolute inset-0 flex items-center justify-center bg-gray-50">
                                            <div class="text-center p-6">
                                                <svg class="w-16 h-16 mx-auto mb-3 text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z"></path>
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M15 13a3 3 0 11-6 0 3 3 0 016 0z"></path>
                                                </svg>
                                                <p class="text-sm text-gray-400">Camera preview will appear here</p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            
                            </div>

                        <!-- Right Column - Scanner -->
                        <div class="bg-white rounded-2xl shadow-lg p-6 flex flex-col h-full">
                        <div class="text-center mb-6">
                            <h3 class="text-xl font-bold text-gray-800 mb-2">QR Code Scanner</h3>
                            <div class="flex items-center justify-center gap-2">
                                <div id="statusIndicator" class="status-indicator"></div>
                                <span id="statusText" class="min-w-0 max-w-full truncate text-sm text-gray-500">Ready to scan</span>
                            </div>
                        </div>

                        <div class="mb-5 rounded-xl border border-blue-100 bg-blue-50 px-4 py-3">
                            <p class="text-xs font-semibold uppercase tracking-wide text-blue-700">Detected Scan Branch</p>
                            <p id="detectedBranchName" class="mt-1 text-sm font-semibold text-blue-900">Location will be checked automatically</p>
                            <p id="detectedBranchMeta" class="mt-1 text-xs text-blue-700">QR attendance can only be recorded at the exact active branch location.</p>
                        </div>

                        <!-- Scanner Frame -->
                        <div class="flex-1">
                            <div class="scanner-container mb-6">
                                <div class="scanner-border">
                                    <div id="scanLine" class="scan-line"></div>
                                    <div id="pulseRing" class="pulse-ring"></div>
                                    <div id="reader" class="w-full h-full"></div>
                                    <div id="scannerPlaceholder" class="absolute inset-0 flex items-center justify-center bg-gray-50">
                                        <div class="text-center p-6">
                                            <svg class="w-16 h-16 mx-auto mb-3 text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 4v1m6 11h2m-6 0h-2v4m0-11v3m0 0h.01M12 12h4.01M16 20h4M4 12h4m12 0h.01M5 8h2a1 1 0 001-1V5a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1zm12 0h2a1 1 0 001-1V5a1 1 0 00-1-1h-2a1 1 0 00-1 1v2a1 1 0 001 1zM5 20h2a1 1 0 001-1v-2a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1z"></path>
                                            </svg>
                                            <p class="text-sm text-gray-400">Camera preview will appear here</p>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Control Buttons -->
                        <div class="mt-auto">
                            <div class="flex flex-col sm:flex-row gap-3 justify-center">
                                <button id="startScanner" class="flex items-center justify-center gap-2 px-6 py-3 bg-blue-600 text-white rounded-xl font-semibold hover:bg-blue-700 transition-all shadow-md hover:shadow-lg">
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.752 11.168l-3.197-2.132A1 1 0 0010 9.87v4.263a1 1 0 001.555.832l3.197-2.132a1 1 0 000-1.664z"></path>
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                    </svg>
                                    Start Scanner
                                </button>
                                <button id="stopScanner" class="hidden flex items-center justify-center gap-2 px-6 py-3 bg-red-500 text-white rounded-xl font-semibold hover:bg-red-600 transition-all shadow-md hover:shadow-lg">
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 10a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1h-4a1 1 0 01-1-1v-4z"></path>
                                    </svg>
                                    Stop Scanner
                                </button>
                            </div>
                        </div>
                        </div>
                    </div>

                    <!-- Scan Result -->
                    <div id="resultCard" class="hidden result-card bg-white rounded-2xl shadow-lg p-4 sm:p-6 mb-6 overflow-hidden">
                        <div class="flex flex-col sm:flex-row items-start gap-4">
                            <div id="resultIcon" class="flex-shrink-0 w-12 h-12 bg-green-100 rounded-xl flex items-center justify-center mx-auto sm:mx-0">
                                <svg class="w-6 h-6 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                            </div>
                            <div class="flex-1 min-w-0 w-full">
                                <h3 id="resultTitle" class="text-lg font-semibold text-gray-800 mb-2 text-center sm:text-left">Scan Result</h3>
                                
                                <!-- Employee Info -->
                                <div id="employeeInfo" class="hidden bg-blue-50 rounded-xl p-3 sm:p-4 mb-4 border border-blue-200 min-w-0">
                                    <div class="flex flex-col sm:flex-row items-center sm:items-start gap-3 mb-3 min-w-0">
                                        <div class="w-10 h-10 bg-blue-600 rounded-full flex items-center justify-center text-white font-bold flex-shrink-0">
                                            <span id="employeeInitials">?</span>
                                        </div>
                                        <div class="min-w-0 text-center sm:text-left">
                                            <p id="employeeName" class="font-semibold text-gray-800 break-words"></p>
                                            <p id="employeeRole" class="text-sm text-blue-600 font-medium break-words"></p>
                                        </div>
                                    </div>
                                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 text-sm mb-3 min-w-0">
                                        <div class="min-w-0">
                                            <p class="text-gray-500">Email:</p>
                                            <p id="employeeEmail" class="text-gray-800 break-all"></p>
                                        </div>
                                        <div class="min-w-0">
                                            <p class="text-gray-500">Phone:</p>
                                            <p id="employeePhone" class="text-gray-800 break-all"></p>
                                        </div>
                                    </div>
                                    
                                    <!-- Attendance Section -->
                                    <div class="border-t border-blue-200 pt-3 mt-3">
                                        <p class="text-sm font-medium text-gray-700 mb-2">Attendance</p>
                                        <div class="space-y-2">
                                            <div>
                                                <label class="block text-xs text-gray-500 mb-1">Scan Location</label>
                                                <input type="text" id="locationBarangay" placeholder="Loading location..." readonly class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm bg-gray-100 text-gray-700 focus:outline-none min-w-0">
                                                <input type="hidden" id="branchBarangay" value="<?php echo htmlspecialchars($branch_info['barangay_name'] ?? ''); ?>">
                                            </div>
                                            <div id="attendanceStatus" class="hidden bg-white rounded-lg p-2 text-sm">
                                                <div class="flex justify-between items-center">
                                                    <span class="text-gray-600">Time In:</span>
                                                    <span id="displayTimeIn" class="font-medium text-green-600">-</span>
                                                </div>
                                                <div class="flex justify-between items-center">
                                                    <span class="text-gray-600">Time Out:</span>
                                                    <span id="displayTimeOut" class="font-medium text-red-600">-</span>
                                                </div>
                                            </div>
                                            <p class="text-xs text-gray-500 text-center">Time in and time out are automatic when QR is scanned</p>
                                        </div>
                                    </div>
                                </div>
                                
                                <!-- QR Data -->
                                <div class="bg-gray-50 rounded-xl p-4 mb-4">
                                    <p class="text-sm text-gray-500 mb-1">QR Code Data:</p>
                                    <p id="scanResult" class="text-base font-mono text-gray-800 break-all"></p>
                                </div>
                                <div class="flex flex-col sm:flex-row gap-3">
                                    <button id="copyResult" class="flex items-center justify-center gap-2 px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 transition-all w-full sm:w-auto">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"></path>
                                        </svg>
                                        Copy
                                    </button>
                                    <button id="clearResult" class="flex items-center justify-center gap-2 px-4 py-2 bg-gray-200 text-gray-700 rounded-lg text-sm font-medium hover:bg-gray-300 transition-all w-full sm:w-auto">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                                        </svg>
                                        Clear
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Recent Scans -->
                    <div class="bg-white rounded-2xl shadow-lg p-6">
                        <h3 class="text-lg font-semibold text-gray-800 mb-4">Recent Scans</h3>
                        <div id="recentScans" class="space-y-3">
                            <div class="text-center text-gray-400 py-4">
                                <svg class="w-12 h-12 mx-auto mb-2 text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                                <p class="text-sm">No recent scans</p>
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </div>

    <script>
        // Sidebar Toggle
        const menuToggle = document.getElementById('menuToggle');
        const sidebar = document.getElementById('sidebar');
        const sidebarOverlay = document.getElementById('sidebarOverlay');
        const closeSidebar = document.getElementById('closeSidebar');

        menuToggle.addEventListener('click', () => {
            sidebar.classList.add('active');
            sidebarOverlay.classList.add('active');
        });

        closeSidebar.addEventListener('click', () => {
            sidebar.classList.remove('active');
            sidebarOverlay.classList.remove('active');
        });

        sidebarOverlay.addEventListener('click', () => {
            sidebar.classList.remove('active');
            sidebarOverlay.classList.remove('active');
        });

        // QR Scanner Logic
        const startScanner = document.getElementById('startScanner');
        const stopScanner = document.getElementById('stopScanner');
        const loggedInCashierId = <?php echo json_encode((int) ($current_user ?? 0)); ?>;
        const scanLine = document.getElementById('scanLine');
        const pulseRing = document.getElementById('pulseRing');
        const statusIndicator = document.getElementById('statusIndicator');
        const statusText = document.getElementById('statusText');

        // Camera Scanner Logic
        let openCameraBtn, stopCameraBtn, cameraVideo, cameraPlaceholder, scanLineCamera, pulseRingCamera;
        let cameraStream = null;
        let isCameraActive = false;

        // Face Capture Logic
        let capturedFaceData = null;
        let faceCaptureCanvas = null;
        let lastScanTime = 0;
        const SCAN_COOLDOWN_MS = 3000; // Prevent duplicate scans within 3 seconds

        // Initialize camera elements when DOM is ready
        function initializeCameraElements() {
            openCameraBtn = document.getElementById('openCameraBtn');
            stopCameraBtn = document.getElementById('stopCameraBtn');
            cameraVideo = document.getElementById('cameraVideo');
            cameraPlaceholder = document.getElementById('cameraPlaceholder');
            scanLineCamera = document.getElementById('scanLineCamera');
            pulseRingCamera = document.getElementById('pulseRingCamera');
            
            console.log('Camera elements initialized:', {
                openCameraBtn: !!openCameraBtn,
                stopCameraBtn: !!stopCameraBtn,
                cameraVideo: !!cameraVideo,
                cameraPlaceholder: !!cameraPlaceholder,
                scanLineCamera: !!scanLineCamera,
                pulseRingCamera: !!pulseRingCamera
            });
        }

        // Auto-populate location from branch data
        document.addEventListener('DOMContentLoaded', async () => {
            locationBarangay.value = '';
            locationBarangay.placeholder = 'Location will be detected from device';
            await refreshDetectedBranch();
            
            // Initialize camera elements after DOM is loaded
            initializeCameraElements();
            
            // Setup camera event listeners
            setupCameraEventListeners();
        });

        function setupCameraEventListeners() {
            console.log('Setting up camera event listeners...');
            
            if (openCameraBtn) {
                openCameraBtn.addEventListener('click', async () => {
                    console.log('Open Camera button clicked');
                    await startCamera();
                });
            } else {
                console.error('Open Camera button not found');
            }

            if (stopCameraBtn) {
                stopCameraBtn.addEventListener('click', async () => {
                    console.log('Stop Camera button clicked');
                    await stopCamera();
                });
            } else {
                console.error('Stop Camera button not found');
            }
        }
        const scannerPlaceholder = document.getElementById('scannerPlaceholder');
        const resultCard = document.getElementById('resultCard');
        const scanResult = document.getElementById('scanResult');
        const copyResult = document.getElementById('copyResult');
        const clearResult = document.getElementById('clearResult');
        const recentScans = document.getElementById('recentScans');
        const employeeInfo = document.getElementById('employeeInfo');
        const employeeName = document.getElementById('employeeName');
        const employeeRole = document.getElementById('employeeRole');
        const employeeEmail = document.getElementById('employeeEmail');
        const employeePhone = document.getElementById('employeePhone');
        const employeeInitials = document.getElementById('employeeInitials');
        const resultIcon = document.getElementById('resultIcon');
        const resultTitle = document.getElementById('resultTitle');
        const locationBarangay = document.getElementById('locationBarangay');
        const attendanceStatus = document.getElementById('attendanceStatus');
        const displayTimeIn = document.getElementById('displayTimeIn');
        const displayTimeOut = document.getElementById('displayTimeOut');
        const branchBarangay = document.getElementById('branchBarangay');
        const detectedBranchName = document.getElementById('detectedBranchName');
        const detectedBranchMeta = document.getElementById('detectedBranchMeta');
        const branches = <?php echo json_encode($branches, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
        const attendanceBranchMatchRadiusMeters = <?php echo ATTENDANCE_BRANCH_MATCH_RADIUS_METERS; ?>;

        let html5QrcodeScanner = null;
        let isScanning = false;
        let scanHistory = [];
        let currentUserId = null;
        const reverseGeocodeCache = new Map();
        let latestScanLocation = null;

        function calculateDistanceMeters(lat1, lng1, lat2, lng2) {
            const earthRadiusMeters = 6371000;
            const lat1Rad = Number(lat1) * Math.PI / 180;
            const lat2Rad = Number(lat2) * Math.PI / 180;
            const deltaLat = (Number(lat2) - Number(lat1)) * Math.PI / 180;
            const deltaLng = (Number(lng2) - Number(lng1)) * Math.PI / 180;
            const a = Math.sin(deltaLat / 2) ** 2
                + Math.cos(lat1Rad) * Math.cos(lat2Rad)
                * Math.sin(deltaLng / 2) ** 2;
            return earthRadiusMeters * (2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a)));
        }

        function findClosestBranch(lat, lng) {
            let closest = null;
            let closestDistance = null;

            branches.forEach(branch => {
                if (!branch.branch_latitude || !branch.branch_longitude) {
                    return;
                }

                const distance = calculateDistanceMeters(lat, lng, branch.branch_latitude, branch.branch_longitude);
                if (closestDistance === null || distance < closestDistance) {
                    closestDistance = distance;
                    closest = { ...branch, distance_meters: distance };
                }
            });

            return closest;
        }

        function setDetectedBranch(branch) {
            if (!branch) {
                if (branchBarangay) branchBarangay.value = '';
                if (detectedBranchName) detectedBranchName.textContent = 'No active branch detected';
                if (detectedBranchMeta) detectedBranchMeta.textContent = 'Move to the exact branch location and allow location access.';
                return;
            }

            const distance = Math.round(branch.distance_meters || 0);
            if (branchBarangay) branchBarangay.value = branch.barangay_name || '';
            if (locationBarangay && !locationBarangay.value) {
                locationBarangay.value = branch.barangay_name || '';
            }
            if (detectedBranchName) detectedBranchName.textContent = branch.branch_name || 'Detected Branch';
            if (detectedBranchMeta) {
                detectedBranchMeta.textContent = `Distance: ${distance}m | Required: within ${attendanceBranchMatchRadiusMeters}m`;
            }
        }

        async function refreshDetectedBranch() {
            const location = await getCurrentScanLocation();
            latestScanLocation = location;
            setDetectedBranch(location?.branch || null);
            return location;
        }

        startScanner.addEventListener('click', async () => {
            const scanLocation = await refreshDetectedBranch();
            if (!scanLocation || !scanLocation.branch || scanLocation.branch.distance_meters > attendanceBranchMatchRadiusMeters) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Branch Location Required',
                    text: 'QR attendance can only be scanned at the exact active branch location.'
                });
                return;
            }

            startScanner.classList.add('hidden');
            stopScanner.classList.remove('hidden');
            scanLine.classList.add('active');
            pulseRing.classList.add('active');
            statusIndicator.classList.remove('active');
            statusIndicator.classList.add('scanning');
            statusText.textContent = 'Starting camera...';
            scannerPlaceholder.classList.add('hidden');

            // Initialize HTML5-QRCode scanner
            html5QrcodeScanner = new Html5Qrcode("reader");
            
            const config = { 
                fps: 10, 
                qrbox: { width: 250, height: 250 },
                aspectRatio: 1.0
            };
            
            html5QrcodeScanner.start(
                { facingMode: "environment" }, 
                config, 
                onScanSuccess, 
                onScanFailure
            ).then(() => {
                isScanning = true;
                statusText.textContent = 'Scanning...';
            }).catch((err) => {
                console.error("Error starting scanner", err);
                statusText.textContent = 'Camera access denied';
                statusIndicator.classList.remove('scanning');
                startScanner.classList.remove('hidden');
                stopScanner.classList.add('hidden');
                scanLine.classList.remove('active');
                pulseRing.classList.remove('active');
                scannerPlaceholder.classList.remove('hidden');
                Swal.fire({
                    icon: 'error',
                    title: 'Camera Error',
                    text: 'Unable to access camera. Please ensure camera permissions are granted.'
                });
            });
        });

        async function stopScannerSession() {
            if (html5QrcodeScanner && isScanning) {
                try {
                    await html5QrcodeScanner.stop();
                    isScanning = false;
                    startScanner.classList.remove('hidden');
                    stopScanner.classList.add('hidden');
                    scanLine.classList.remove('active');
                    pulseRing.classList.remove('active');
                    statusIndicator.classList.remove('scanning');
                    statusText.textContent = 'Ready to scan';
                    scannerPlaceholder.classList.remove('hidden');
                    html5QrcodeScanner.clear();
                } catch (err) {
                    console.error("Error stopping scanner", err);
                }
            }
        }

        // Camera Scanner Functions
        async function startCamera() {
            console.log('Starting camera...');
            try {
                // Check if mediaDevices is supported
                if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                    throw new Error('Camera API not supported in this browser');
                }
                
                console.log('Requesting camera access...');
                // Request camera access
                cameraStream = await navigator.mediaDevices.getUserMedia({ 
                    video: { 
                        facingMode: "environment",
                        width: { ideal: 1280 },
                        height: { ideal: 720 }
                    } 
                });
                
                console.log('Camera access granted, setting up video...');
                
                // Show video stream
                if (cameraVideo) {
                    cameraVideo.srcObject = cameraStream;
                    cameraVideo.style.display = 'block';
                    cameraVideo.play();
                } else {
                    console.error('Camera video element not found');
                }
                
                if (cameraPlaceholder) {
                    cameraPlaceholder.style.display = 'none';
                }
                
                // Update UI
                if (openCameraBtn) openCameraBtn.classList.add('hidden');
                if (stopCameraBtn) stopCameraBtn.classList.remove('hidden');
                if (scanLineCamera) scanLineCamera.classList.add('active');
                if (pulseRingCamera) pulseRingCamera.classList.add('active');
                isCameraActive = true;
                
                console.log('Camera started successfully');
                
                // Play success sound
                playBeep();
                
            } catch (error) {
                console.error('Error accessing camera:', error);
                Swal.fire({
                    icon: 'error',
                    title: 'Camera Error',
                    text: 'Unable to access camera. Please ensure camera permissions are granted and try again.'
                });
            }
        }

        async function stopCamera() {
            try {
                // Stop camera stream
                if (cameraStream) {
                    cameraStream.getTracks().forEach(track => track.stop());
                    cameraStream = null;
                }
                
                // Hide video stream
                cameraVideo.style.display = 'none';
                cameraPlaceholder.style.display = 'flex';
                
                // Update UI
                openCameraBtn.classList.remove('hidden');
                stopCameraBtn.classList.add('hidden');
                scanLineCamera.classList.remove('active');
                pulseRingCamera.classList.remove('active');
                isCameraActive = false;
                
            } catch (error) {
                console.error('Error stopping camera:', error);
            }
        }

        // Face Capture Functions
        function captureFaceFromVideo() {
            return new Promise((resolve, reject) => {
                console.log('Starting face capture...');
                console.log('Camera video element:', cameraVideo);
                console.log('Camera stream:', cameraStream);
                console.log('Camera active:', isCameraActive);
                
                if (!cameraVideo) {
                    reject(new Error('Camera video element not found'));
                    return;
                }
                
                if (!cameraStream) {
                    reject(new Error('Camera stream not available'));
                    return;
                }
                
                // Check if video is ready
                if (cameraVideo.readyState !== 4) {
                    reject(new Error('Camera video not ready'));
                    return;
                }
                
                console.log('Video dimensions:', cameraVideo.videoWidth, 'x', cameraVideo.videoHeight);
                
                // Create canvas for face capture
                if (!faceCaptureCanvas) {
                    faceCaptureCanvas = document.createElement('canvas');
                }
                
                const video = cameraVideo;
                const canvas = faceCaptureCanvas;
                const context = canvas.getContext('2d');
                
                // Set canvas dimensions to match video
                canvas.width = video.videoWidth || 640;
                canvas.height = video.videoHeight || 480;
                
                console.log('Canvas dimensions:', canvas.width, 'x', canvas.height);
                
                // Draw current video frame to canvas
                try {
                    context.drawImage(video, 0, 0, canvas.width, canvas.height);
                    console.log('Video frame drawn to canvas');
                } catch (error) {
                    reject(new Error('Failed to draw video frame: ' + error.message));
                    return;
                }
                
                // Convert to blob
                canvas.toBlob((blob) => {
                    if (blob) {
                        console.log('Face captured successfully, blob size:', blob.size);
                        resolve(blob);
                    } else {
                        reject(new Error('Failed to convert canvas to blob'));
                    }
                }, 'image/jpeg', 0.9);
            });
        }

        async function captureFaceAfterQRScan(employeeData) {
            try {
                console.log('Starting face capture after QR scan...');
                console.log('Current camera state:', { isCameraActive, cameraStream: !!cameraStream });
                
                // Check cooldown to prevent duplicate scans
                const currentTime = Date.now();
                if (currentTime - lastScanTime < SCAN_COOLDOWN_MS) {
                    console.log('Scan blocked - cooldown period active');
                    return null;
                }
                lastScanTime = currentTime;
                
                // If camera is not active, start it temporarily
                let wasCameraActive = isCameraActive;
                if (!isCameraActive || !cameraStream) {
                    console.log('Camera not active, starting camera...');
                    await startCamera();
                    // Wait a bit longer for camera to initialize and video to be ready
                    console.log('Waiting for camera to initialize...');
                    await new Promise(resolve => setTimeout(resolve, 2000));
                    
                    // Check if camera started successfully
                    if (!isCameraActive || !cameraStream) {
                        throw new Error('Failed to start camera for face capture');
                    }
                }
                
                // Wait for video to be ready
                if (cameraVideo && cameraVideo.readyState !== 4) {
                    console.log('Waiting for video to be ready...');
                    await new Promise(resolve => {
                        const checkVideo = () => {
                            if (cameraVideo.readyState === 4) {
                                resolve();
                            } else {
                                setTimeout(checkVideo, 100);
                            }
                        };
                        checkVideo();
                        // Timeout after 5 seconds
                        setTimeout(resolve, 5000);
                    });
                }
                
                console.log('Attempting to capture face...');
                // Capture face
                const faceBlob = await captureFaceFromVideo();
                capturedFaceData = faceBlob;
                
                console.log('Face captured successfully, showing preview...');
                
                // Show face preview modal
                const isConfirmed = await showFacePreviewModal(faceBlob, employeeData);
                
                if (isConfirmed) {
                    console.log('Face confirmed, uploading...');
                    // Upload face image and proceed with attendance
                    const faceImagePath = await uploadFaceImage(faceBlob, employeeData.id, 'time_in');
                    
                    // Update employee info to show captured face
                    updateEmployeeInfoWithFace(faceImagePath, employeeData);
                    
                    // Proceed with attendance recording
                    await autoHandleAttendance(employeeData.id, faceImagePath);
                } else {
                    // User cancelled, retake or stop
                    console.log('Face capture cancelled by user');
                    return null;
                }
                
                // If camera was not originally active, stop it
                if (!wasCameraActive) {
                    console.log('Stopping temporary camera...');
                    await stopCamera();
                }
                
                return faceBlob;
                
            } catch (error) {
                console.error('Error capturing face:', error);
                Swal.fire({
                    icon: 'error',
                    title: 'Face Capture Failed',
                    text: error.message || 'Unable to capture face. Please try again.'
                });
                return null;
            }
        }

        async function showFacePreviewModal(faceBlob, employeeData) {
            return new Promise((resolve) => {
                const faceUrl = URL.createObjectURL(faceBlob);
                
                Swal.fire({
                    title: 'Face Capture Preview',
                    html: `
                        <div class="text-center">
                            <div class="mb-4">
                                <img src="${faceUrl}" alt="Captured Face" class="w-32 h-32 rounded-full mx-auto object-cover border-4 border-blue-500">
                            </div>
                            <div class="text-sm text-gray-600">
                                <p class="mb-2"><strong>Employee:</strong> ${employeeData.name}</p>
                                <p class="mb-2"><strong>Role:</strong> ${employeeData.role}</p>
                                <p class="text-xs text-gray-500">Please confirm this is the correct person</p>
                            </div>
                        </div>
                    `,
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonText: 'Confirm & Save',
                    cancelButtonText: 'Retake',
                    confirmButtonColor: '#3b82f6',
                    cancelButtonColor: '#ef4444',
                    preConfirm: () => {
                        URL.revokeObjectURL(faceUrl);
                        return true;
                    }
                }).then((result) => {
                    URL.revokeObjectURL(faceUrl);
                    resolve(result.isConfirmed);
                });
            });
        }

        async function uploadFaceImage(faceBlob, employeeId, attendanceType) {
            const formData = new FormData();
            formData.append('action', 'upload_face');
            formData.append('face_image', faceBlob);
            formData.append('employee_id', employeeId);
            formData.append('attendance_type', attendanceType);
            
            try {
                const response = await fetch('qrcashier.php', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                if (result.success) {
                    console.log('Face image uploaded successfully:', result.image_path);
                    return result.image_path;
                } else {
                    throw new Error(result.message || 'Upload failed');
                }
                
            } catch (error) {
                console.error('Error uploading face image:', error);
                throw error;
            }
        }

        function updateEmployeeInfoWithFace(faceImagePath, employeeData) {
            // Add face image display to employee info section
            const employeeInfo = document.getElementById('employeeInfo');
            if (employeeInfo && !document.getElementById('capturedFaceImage')) {
                const faceImageHtml = `
                    <div class="border-t border-blue-200 pt-3 mt-3">
                        <p class="text-sm font-medium text-gray-700 mb-2">Captured Face</p>
                        <div class="flex justify-center">
                            <img id="capturedFaceImage" src="../assets/uploads/faces/${faceImagePath}" alt="Captured Face" class="w-24 h-24 rounded-full object-cover border-2 border-green-500">
                        </div>
                        <p class="text-xs text-green-600 text-center mt-2">Face captured and verified</p>
                    </div>
                `;
                employeeInfo.insertAdjacentHTML('beforeend', faceImageHtml);
            }
        }

        // Debug function to view attendance table data
        async function viewAttendanceTable() {
            try {
                const formData = new FormData();
                formData.append('action', 'view_attendance');
                formData.append('limit', '10');
                
                const response = await fetch('qrcashier.php', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                if (result.success) {
                    console.log('Attendance Table Data:', result.data);
                    
                    // Display in a readable format
                    let tableHtml = '<div class="bg-white rounded-lg p-4"><h3 class="font-bold mb-2">Recent Attendance Records</h3><table class="w-full text-sm"><thead><tr class="border-b"><th>ID</th><th>User ID</th><th>Date</th><th>Time In</th><th>Time Out</th><th>Face Image</th><th>Status</th></tr></thead><tbody>';
                    
                    result.data.forEach(record => {
                        tableHtml += `
                            <tr class="border-b">
                                <td>${record.id}</td>
                                <td>${record.user_id}</td>
                                <td>${record.date}</td>
                                <td>${record.time_in || '-'}</td>
                                <td>${record.time_out || '-'}</td>
                                <td>${record.time_in_face_image ? '✓' : '-'}</td>
                                <td>${record.status}</td>
                            </tr>
                        `;
                    });
                    
                    tableHtml += '</tbody></table></div>';
                    
                    // Show in console and optionally alert
                    console.table(result.data);
                    
                    return result.data;
                } else {
                    console.error('Failed to fetch attendance data:', result.message);
                    return null;
                }
            } catch (error) {
                console.error('Error viewing attendance table:', error);
                return null;
            }
        }

        // Add debug button to console (call this in browser console to view attendance)
        window.debugAttendance = viewAttendanceTable;

        stopScanner.addEventListener('click', () => {
            stopScannerSession();
        });

        
        async function onScanSuccess(decodedText, decodedResult) {
            // Play a beep sound
            playBeep();

            // Stop scanning after successful scan
            await stopScannerSession();

            // Fetch employee info from database
            const employeeData = await fetchEmployeeInfo(decodedText);
            
            // If employee found, proceed with face capture
            if (employeeData) {
                await captureFaceAfterQRScan(employeeData);
            }
        }

        async function fetchEmployeeInfo(qrData) {
            statusText.textContent = 'Fetching employee info...';
            console.log('QR Data scanned:', qrData);
            
            const formData = new FormData();
            formData.append('action', 'fetch_employee');
            formData.append('qr_data', qrData);
            
            try {
                const response = await fetch('qrcashier.php', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                console.log('Server response:', result);
                
                if (result.success && result.data) {
                    if (loggedInCashierId > 0 && Number(result.data.id) !== loggedInCashierId) {
                        showEmployeeInfo(result.data);
                        showResult(qrData);
                        addToHistory(qrData, result.data.name, result.data.role);
                        Swal.fire({
                            icon: 'warning',
                            title: 'Wrong QR Code',
                            text: 'Please scan your own cashier QR code to time in before selling products.',
                            confirmButtonColor: '#2563eb'
                        });
                        return null;
                    }

                    // Show employee info
                    showEmployeeInfo(result.data);
                    showResult(qrData);
                    addToHistory(qrData, result.data.name, result.data.role);
                    
                    // Return employee data for face capture
                    return result.data;
                } else {
                    // Show error
                    console.log('Employee not found. Message:', result.message);
                    showResult(qrData, false, result.message);
                    addToHistory(qrData, 'Unknown', 'Not Found');
                    return null;
                }
            } catch (error) {
                console.error('Error fetching employee info:', error);
                showResult(qrData, false, 'Failed to fetch employee info');
                addToHistory(qrData, 'Unknown', 'Error');
                return null;
            }
        }

        async function autoHandleAttendance(userId, faceImagePath = null) {
            const scanLocation = latestScanLocation || await refreshDetectedBranch();
            if (!scanLocation) {
                Swal.fire({
                    icon: 'warning',
                    title: 'Location Required',
                    text: 'Please allow device location so we can save the exact QR scan location.'
                });
                return;
            }

            const location = scanLocation.barangayName || branchBarangay?.value || '';
            if (!location) {
                console.error('Barangay location not available for attendance');
                Swal.fire({
                    icon: 'warning',
                    title: 'Location Incomplete',
                    text: 'We detected your position but could not resolve the barangay for attendance validation.'
                });
                return;
            }
            
            // First check current attendance status
            const checkFormData = new FormData();
            checkFormData.append('action', 'check_attendance');
            checkFormData.append('user_id', userId);
            
            try {
                const checkResponse = await fetch('qrcashier.php', {
                    method: 'POST',
                    body: checkFormData
                });
                
                const checkResult = await checkResponse.json();
                
                if (checkResult.success && checkResult.data) {
                    if (!checkResult.data.has_time_in) {
                        // Not timed in yet - do time in
                        await recordAttendance(userId, location, 'time_in', scanLocation, faceImagePath);
                    } else if (!checkResult.data.has_time_out) {
                        // Already timed in but not timed out - do time out
                        await recordAttendance(userId, location, 'time_out', scanLocation, faceImagePath);
                    } else {
                        // Already timed in and out - just show status
                        console.log('Employee already completed attendance for today');
                        checkAttendanceStatus(userId);
                    }
                }
            } catch (error) {
                console.error('Error checking attendance status:', error);
            }
        }

        async function requestCurrentPosition(options) {
            if (!navigator.geolocation) {
                return null;
            }

            return new Promise((resolve) => {
                navigator.geolocation.getCurrentPosition(
                    (position) => resolve({
                        lat: Number(position.coords.latitude),
                        lng: Number(position.coords.longitude),
                        accuracy: Number(position.coords.accuracy) || null
                    }),
                    () => resolve(null),
                    options
                );
            });
        }

        async function reverseGeocodeCoordinates(lat, lng) {
            try {
                const cacheKey = `${Number(lat).toFixed(5)},${Number(lng).toFixed(5)}`;
                if (reverseGeocodeCache.has(cacheKey)) {
                    return reverseGeocodeCache.get(cacheKey);
                }

                const response = await fetch(`https://nominatim.openstreetmap.org/reverse?format=jsonv2&lat=${encodeURIComponent(lat)}&lon=${encodeURIComponent(lng)}&zoom=18&addressdetails=1`);
                if (!response.ok) {
                    return null;
                }

                const data = await response.json();
                const address = data.address || {};
                const locationText = [
                    address.house_number,
                    address.road || address.pedestrian || address.residential || address.footway || address.path || address.cycleway || address.service,
                    address.suburb || address.neighbourhood || address.quarter || address.village || address.hamlet || address.city_district,
                    address.city || address.town || address.municipality || address.county,
                    address.state || address.province
                ].filter(Boolean).join(', ');

                const result = {
                    exactAddress: locationText || data.display_name || '',
                    barangayName: address.suburb || address.neighbourhood || address.quarter || address.village || address.hamlet || address.city_district || ''
                };

                reverseGeocodeCache.set(cacheKey, result);
                return result;
            } catch (error) {
                console.error('Reverse geocoding error:', error);
                return null;
            }
        }

        async function getCurrentScanLocation() {
            const quickReading = await requestCurrentPosition({
                enableHighAccuracy: false,
                timeout: 3500,
                maximumAge: 300000
            });

            const deviceLocation = quickReading || await requestCurrentPosition({
                enableHighAccuracy: true,
                timeout: 8000,
                maximumAge: 30000
            });

            if (!deviceLocation) {
                return null;
            }

            const reverse = await reverseGeocodeCoordinates(deviceLocation.lat, deviceLocation.lng);
            const fallbackBarangay = branchBarangay?.value || locationBarangay.value.trim() || '';
            const branch = findClosestBranch(deviceLocation.lat, deviceLocation.lng);

            return {
                latitude: deviceLocation.lat,
                longitude: deviceLocation.lng,
                accuracy: deviceLocation.accuracy,
                branch,
                exactLocationText: reverse?.exactAddress || `${deviceLocation.lat.toFixed(6)}, ${deviceLocation.lng.toFixed(6)}`,
                barangayName: reverse?.barangayName || branch?.barangay_name || fallbackBarangay
            };
        }

        async function recordAttendance(userId, location, type, scanLocation, faceImagePath = null) {
            const formData = new FormData();
            formData.append('action', 'record_attendance');
            formData.append('user_id', userId);
            formData.append('location_barangay', location);
            formData.append('exact_location_text', scanLocation.exactLocationText);
            formData.append('scan_latitude', String(scanLocation.latitude));
            formData.append('scan_longitude', String(scanLocation.longitude));
            formData.append('scan_accuracy', String(scanLocation.accuracy || ''));
            formData.append('type', type);
            if (faceImagePath) {
                formData.append('face_image_path', faceImagePath);
            }
            
            try {
                const response = await fetch('qrcashier.php', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                if (result.success) {
                    console.log('Auto ' + type + ' recorded at ' + result.data.time);
                    const successMessage = type === 'time_in'
                        ? (faceImagePath 
                            ? 'Time in recorded at ' + result.data.time + ' from ' + (result.data.location || scanLocation.exactLocationText) + ' with face verification'
                            : 'Time in recorded at ' + result.data.time + ' from ' + (result.data.location || scanLocation.exactLocationText))
                        : (faceImagePath
                            ? 'Time out recorded at ' + result.data.time + ' from ' + (result.data.location || scanLocation.exactLocationText) + ' with face verification'
                            : 'Time out recorded at ' + result.data.time + ' from ' + (result.data.location || scanLocation.exactLocationText));
                    
                    Swal.fire({
                        icon: 'success',
                        title: 'Success',
                        text: successMessage,
                        timer: 2000,
                        showConfirmButton: false
                    });
                    checkAttendanceStatus(userId);
                } else {
                    console.log('Auto ' + type + ' skipped:', result.message);
                    // Show error to user
                    Swal.fire({
                        icon: 'error',
                        title: 'Error',
                        text: result.message
                    });
                    // Still check status to show current state
                    checkAttendanceStatus(userId);
                }
            } catch (error) {
                console.error('Error with auto ' + type + ':', error);
                Swal.fire({
                    icon: 'error',
                    title: 'Error',
                    text: 'Failed to record ' + type
                });
            }
        }

        function showEmployeeInfo(employee) {
            employeeInfo.classList.remove('hidden');
            employeeName.textContent = employee.name;
            employeeRole.textContent = employee.role;
            employeeEmail.textContent = employee.email || 'N/A';
            employeePhone.textContent = employee.phone || 'N/A';
            
            // Store current user ID
            currentUserId = employee.id;
            
            // Generate initials
            const names = employee.name.split(' ');
            const initials = names.length >= 2 
                ? (names[0][0] + names[names.length - 1][0]).toUpperCase()
                : names[0][0].toUpperCase();
            employeeInitials.textContent = initials;
            
            // Update icon to success
            resultIcon.className = 'flex-shrink-0 w-12 h-12 bg-green-100 rounded-xl flex items-center justify-center';
            resultIcon.innerHTML = '<svg class="w-6 h-6 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>';
            resultTitle.textContent = 'Employee Found';
            
            // Check attendance status
            checkAttendanceStatus(employee.id);
        }

        async function checkAttendanceStatus(userId) {
            const formData = new FormData();
            formData.append('action', 'check_attendance');
            formData.append('user_id', userId);
            
            try {
                const response = await fetch('qrcashier.php', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                if (result.success && result.data) {
                    attendanceStatus.classList.remove('hidden');
                    displayTimeIn.textContent = result.data.time_in || '-';
                    displayTimeOut.textContent = result.data.time_out || '-';
                    
                    
                    // Pre-fill location if available
                    if (result.data.time_out_location) {
                        locationBarangay.value = result.data.time_out_location;
                    } else if (result.data.time_in_location) {
                        locationBarangay.value = result.data.time_in_location;
                    } else if (result.data.location) {
                        locationBarangay.value = result.data.location;
                    }
                }
            } catch (error) {
                console.error('Error checking attendance:', error);
            }
        }

        
        function onScanFailure(error) {
            // This is normal during scanning, no need to handle
        }

        function playBeep() {
            const audioContext = new (window.AudioContext || window.webkitAudioContext)();
            const oscillator = audioContext.createOscillator();
            const gainNode = audioContext.createGain();
            
            oscillator.connect(gainNode);
            gainNode.connect(audioContext.destination);
            
            oscillator.frequency.value = 1000;
            oscillator.type = 'sine';
            gainNode.gain.value = 0.1;
            
            oscillator.start();
            setTimeout(() => {
                oscillator.stop();
            }, 100);
        }

        function showResult(data, success = true, message = '') {
            scanResult.textContent = data;
            resultCard.classList.remove('hidden');
            statusIndicator.classList.remove('scanning');
            
            if (success) {
                statusIndicator.classList.add('active');
                statusText.textContent = 'Scan successful!';
            } else {
                statusIndicator.classList.remove('active');
                statusText.textContent = message || 'Scan failed';
                // Update icon to error
                resultIcon.className = 'flex-shrink-0 w-12 h-12 bg-red-100 rounded-xl flex items-center justify-center';
                resultIcon.innerHTML = '<svg class="w-6 h-6 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>';
                resultTitle.textContent = 'Employee Not Found';
                employeeInfo.classList.add('hidden');
            }
        }

        function addToHistory(data, employeeName = null, employeeRole = null) {
            const timestamp = new Date().toLocaleTimeString();
            scanHistory.unshift({ 
                data, 
                timestamp,
                employeeName: employeeName || 'Unknown',
                employeeRole: employeeRole || 'N/A'
            });
            
            if (scanHistory.length > 5) {
                scanHistory.pop();
            }
            
            updateRecentScans();
        }

        function updateRecentScans() {
            if (scanHistory.length === 0) {
                recentScans.innerHTML = `
                    <div class="text-center text-gray-400 py-4">
                        <svg class="w-12 h-12 mx-auto mb-2 text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                        <p class="text-sm">No recent scans</p>
                    </div>
                `;
                return;
            }

            recentScans.innerHTML = scanHistory.map((scan, index) => `
                <div class="flex items-center justify-between p-3 bg-gray-50 rounded-xl">
                    <div class="flex-1 min-w-0">
                        <div class="flex items-center gap-2 mb-1">
                            <span class="text-sm font-medium text-gray-800 truncate">${scan.employeeName}</span>
                            <span class="text-xs px-2 py-0.5 bg-blue-100 text-blue-700 rounded-full">${scan.employeeRole}</span>
                        </div>
                        <p class="text-xs text-gray-500 font-mono truncate">${scan.data}</p>
                        <p class="text-xs text-gray-400">${scan.timestamp}</p>
                    </div>
                    <button onclick="copyToClipboard('${scan.data.replace(/'/g, "\\'")}')" class="p-2 hover:bg-gray-200 rounded-lg transition-all">
                        <svg class="w-4 h-4 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"></path>
                        </svg>
                    </button>
                </div>
            `).join('');
        }

        copyResult.addEventListener('click', () => {
            copyToClipboard(scanResult.textContent);
        });

        clearResult.addEventListener('click', () => {
            resultCard.classList.add('hidden');
            statusIndicator.classList.remove('active');
            statusText.textContent = 'Ready to scan';
        });

        function copyToClipboard(text) {
            navigator.clipboard.writeText(text).then(() => {
                // Show brief success feedback
                const originalText = copyResult.innerHTML;
                copyResult.innerHTML = `
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                    </svg>
                    Copied!
                `;
                setTimeout(() => {
                    copyResult.innerHTML = originalText;
                }, 1500);
            });
        }
    </script>
</body>
</html>
