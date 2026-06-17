<?php
/**
 * Main API handler file for LocalLink.
 * Handles routing for providers, users, bookings, and chat.
 */

// === FIX 1: PHP Error Suppression to Prevent HTML from breaking JSON ===
// Turn off display of HTML errors and route errors to logs instead.
ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL & ~E_NOTICE & ~E_DEPRECATED); 
// =====================================================================

// NOTE: db_connect.php MUST implement graceful error handling (try/catch)
require 'db_connect.php'; 

// Set headers for CORS and content type
header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, PATCH, OPTIONS");

// Handle preflight OPTIONS request
if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    http_response_code(200);
    exit();
}

/**
 * Calculates the distance between two points (Haversine formula).
 * @param float $lat1 Latitude of point 1
 * @param float $lon1 Longitude of point 1
 * @param float $lat2 Latitude of point 2
 * @param float $lon2 Longitude of point 2
 * @param string $unit The unit of distance (default 'km')
 * @return float The distance
 */
function calculateDistance($lat1, $lon1, $lat2, $lon2, $unit = 'km') {
    $lat1 = (float)$lat1;
    $lon1 = (float)$lon1;
    $lat2 = (float)$lat2;
    $lon2 = (float)$lon2;

    if (($lat1 == $lat2) && ($lon1 == $lon2)) {
        return 0.0;
    } else {
        $theta = $lon1 - $lon2;
        $dist = sin(deg2rad($lat1)) * sin(deg2rad($lat2)) +  cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * cos(deg2rad($theta));
        $dist = acos($dist);
        $dist = rad2deg($dist);
        $miles = $dist * 60 * 1.1515;
        $km = $miles * 1.609344;
        
        return ($unit == 'km') ? $km : $miles;
    }
}


/**
 * Handles requests to the /providers endpoint.
 * NOTE: Assumes table name is 'service_providers'.
 * @param string $method The HTTP method.
 * @param string|null $id The resource ID.
 * @param array|null $data The request body data (JSON decoded).
 */
function handleProviders($method, $id, $data) {
    global $conn;

    switch ($method) {
        case 'GET':
            // Check for admin view flag
            $adminView = isset($_GET['adminView']) && $_GET['adminView'] === 'true';

            if ($id) {
                try {
                    // Admins need all details, including verification status
                    $sql = "SELECT * FROM service_providers WHERE provider_id = ?";
                    
                    // Regular users should only see verified providers (optional filter)
                    // We remove the verification filter here for simplicity so user pages can show status, but the main list (below) will enforce verification.
                    
                    $stmt = $conn->prepare($sql); 
                    $stmt->execute([$id]);
                    $provider = $stmt->fetch(PDO::FETCH_ASSOC);
                    if ($provider) {
                        // Ensure password hash is never returned
                        unset($provider['password_hash']);
                        echo json_encode($provider);
                    } else {
                        http_response_code(404);
                        echo json_encode(["message" => "Provider not found"]);
                    }
                } catch (PDOException $e) {
                    http_response_code(500);
                    echo json_encode(["message" => "Database error: " . $e->getMessage()]);
                }
                return;
            }

            // Global Provider List Fetching Logic
            $search = $_GET['search'] ?? '';
            $user_lat = $_GET['user_lat'] ?? null;
            $user_lng = $_GET['user_lng'] ?? null;

            // 🌟 CRITICAL FIX: Only show verified providers by default 🌟
            $sql = "SELECT * FROM service_providers WHERE 1=1";
            $params = [];

            if (!$adminView) {
                 // Non-admin users ONLY see providers marked as verified
                 $sql .= " AND is_verified = TRUE";
            }
            
            if ($search) {
                // Search filter is added to the WHERE clause
                $sql .= " AND (service_category LIKE ? OR business_name LIKE ?)";
                $params[] = "%$search%";
                $params[] = "%$search%";
            }
            
            try {
                $stmt = $conn->prepare($sql);
                $stmt->execute($params);
                $providers = $stmt->fetchAll(PDO::FETCH_ASSOC);

                $results = [];
                // --- Start: Standard Get Logic ---
                foreach ($providers as $provider) {
                    // Remove hash before returning data
                    unset($provider['password_hash']);
                    $provider['distance_km'] = null;
                    
                    // The distance calculation requires 'lat' and 'lng' columns
                    $p_lat = $provider['lat'] ?? null;
                    $p_lng = $provider['lng'] ?? null;
                    
                    if (
                        $user_lat !== null && 
                        $user_lng !== null && 
                        is_numeric($user_lat) && 
                        is_numeric($user_lng) && 
                        is_numeric($p_lat) && 
                        is_numeric($p_lng)
                    ) {
                        $distance = calculateDistance(
                            (float)$user_lat, 
                            (float)$user_lng, 
                            (float)$p_lat, 
                            (float)$p_lng, 
                            'km'
                        );
                        $provider['distance_km'] = round($distance, 2);
                    }
                    
                    $results[] = $provider;
                }

                if ($user_lat !== null && $user_lng !== null) {
                    // Sort providers by distance if location data is provided
                    usort($results, function($a, $b) {
                        $distA = $a['distance_km'] ?? PHP_FLOAT_MAX;
                        $distB = $b['distance_km'] ?? PHP_FLOAT_MAX;
                        return $distA <=> $distB;
                    });
                }
                
                echo json_encode($results);
                // --- End: Standard Get Logic ---

            } catch (PDOException $e) {
                http_response_code(500);
                echo json_encode(["message" => "Database error during provider list fetch: " . $e->getMessage()]);
            }
            break;

        case 'POST':
            // 1. === Provider Login Logic ===
            if (isset($data['email']) && isset($data['password']) && !isset($data['business_name'])) { 
                 try {
                    $stmt = $conn->prepare("SELECT * FROM service_providers WHERE email = ?"); 
                    $stmt->execute([$data['email']]);
                    $provider = $stmt->fetch(PDO::FETCH_ASSOC);
                    
                    if ($provider && password_verify($data['password'], $provider['password_hash'])) {
                        // Login successful!
                        unset($provider['password_hash']); 
                        http_response_code(200);
                        echo json_encode($provider); 
                        return;
                    } else {
                        // Login failed
                        http_response_code(401);
                        echo json_encode(["message" => "Invalid email or password"]);
                        return;
                    }
                } catch (PDOException $e) {
                    http_response_code(500);
                    echo json_encode(["message" => "Database error during provider login: " . $e->getMessage()]);
                    return;
                }
            }
            
            // 2. === ✅ Provider Registration Logic (CORRECTED) ✅ ===
            if (
                isset($data['business_name']) && 
                isset($data['email']) && 
                isset($data['password']) && 
                isset($data['service_category']) 
            ) {
                
                $business_name = trim($data['business_name']);
                $email = filter_var(trim($data['email']), FILTER_SANITIZE_EMAIL);
                $service_category = trim($data['service_category']);
                $password_plain = $data['password'];

                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    http_response_code(400);
                    echo json_encode(["message" => "Invalid email format."]);
                    break;
                }

                $password_hash = password_hash($password_plain, PASSWORD_DEFAULT);
                // FIX: Use a randomly generated user_id placeholder to prevent UNIQUE constraint issues 
                // if the primary key was re-used in the database but the user_id wasn't.
                $user_id_placeholder = crc32(uniqid(microtime(true))); 

                // Use provided fields or set defaults/null
                $phone_number = isset($data['phone_number']) ? trim($data['phone_number']) : null;
                $service_area = isset($data['service_area']) ? trim($data['service_area']) : null;
                // NEW: Handle optional fields for registration
                $hourly_rate = isset($data['hourly_rate']) ? (float)$data['hourly_rate'] : 0.00;
                $lat = isset($data['lat']) ? (float)$data['lat'] : null;
                $lng = isset($data['lng']) ? (float)$data['lng'] : null;
                $description = isset($data['description']) ? trim($data['description']) : "Service provider description pending."; 
                $default_rating = 4.0; 
                // NEW: Collect PAN number and Image path
                $pan_number = isset($data['pan_number']) ? trim($data['pan_number']) : null;
                $image = isset($data['image']) ? trim($data['image']) : null;


                try {
                    $sql = "INSERT INTO service_providers (
                                user_id, business_name, service_category, phone_number, email, password_hash, service_area, hourly_rate, rating, lat, lng, description, is_verified, verification_status, pan_number, image
                            ) VALUES (
                                :user_id, :business_name, :service_category, :phone_number, :email, :password_hash, :service_area, :hourly_rate, :rating, :lat, :lng, :description, FALSE, 'pending', :pan_number, :image
                            )";
                            
                    $stmt = $conn->prepare($sql);

                    $stmt->bindParam(':user_id', $user_id_placeholder);
                    $stmt->bindParam(':business_name', $business_name);
                    $stmt->bindParam(':service_category', $service_category);
                    $stmt->bindParam(':phone_number', $phone_number);
                    $stmt->bindParam(':email', $email);
                    $stmt->bindParam(':password_hash', $password_hash);
                    $stmt->bindParam(':service_area', $service_area);
                    $stmt->bindParam(':hourly_rate', $hourly_rate);
                    $stmt->bindParam(':rating', $default_rating);
                    $stmt->bindParam(':lat', $lat); 
                    $stmt->bindParam(':lng', $lng); 
                    $stmt->bindParam(':description', $description);
                    // NEW: Bind PAN and Image
                    $stmt->bindParam(':pan_number', $pan_number); 
                    $stmt->bindParam(':image', $image); 

                    $stmt->execute();

                    // Success response
                    http_response_code(201); // 201 Created
                    echo json_encode([
                        "message" => "Service provider registered successfully! Awaiting verification.",
                        "provider_id" => $conn->lastInsertId()
                    ]);

                } catch (\PDOException $e) {
                    if ($e->getCode() === '23000') {
                        // This handles conflicts on UNIQUE indexes (like email or phone_number)
                        http_response_code(409); // 409 Conflict (Duplicate entry error)
                        echo json_encode(["message" => "Registration failed: This email or phone number is already in use."]);
                    } else {
                        http_response_code(500);
                        echo json_encode(["message" => "An unexpected database error occurred: " . $e->getMessage()]);
                    }
                }
            } else {
                http_response_code(400);
                echo json_encode(["message" => "Missing required fields for provider registration (business_name, email, password, service_category)"]);
            }
            break;

        case 'PATCH':
             if (!$id) {
                http_response_code(400);
                echo json_encode(["message" => "Provider ID required for update"]);
                break;
            }

            $fields = [];
            $values = [];
            
            // Handle password update separately to ensure hashing
            if (isset($data['password'])) {
                 $data['password_hash'] = password_hash($data['password'], PASSWORD_DEFAULT);
                 unset($data['password']); // Remove old key
            }
            
            // ⚠️ CRITICAL LOGIC: Admin-style verification status update ⚠️
            if (isset($data['verification_status'])) {
                $status = $data['verification_status'];
                // Set is_verified based on status string
                if ($status === 'verified' || $status === 'accepted') {
                    $data['is_verified'] = TRUE; // 🌟 SET TO TRUE ON ACCEPT 🌟
                    $data['verification_status'] = 'verified'; // Force 'verified' if accepted
                } else {
                    $data['is_verified'] = FALSE; // 🌟 SET TO FALSE ON DENIAL/PENDING 🌟
                    $data['verification_status'] = $status; // Use 'denied', 'pending', etc.
                }
            }
            
            // Build the UPDATE query dynamically
            foreach ($data as $key => $value) {
                // Skip non-updatable fields and the plain 'password' field
                if ($key !== 'provider_id' && $key !== 'email' && $key !== 'password' && $key !== 'pan_number') { 
                    $fields[] = "$key = ?";
                    $values[] = $value;
                }
            }

            if (!empty($fields)) {
                $sql = "UPDATE service_providers SET " . implode(', ', $fields) . " WHERE provider_id = ?";
                $values[] = $id;

                try {
                    $stmt = $conn->prepare($sql);
                    $stmt->execute($values);
                    echo json_encode(["message" => "Provider updated successfully"]);
                } catch (PDOException $e) {
                     http_response_code(500);
                     echo json_encode(["message" => "Database error during provider update: " . $e->getMessage()]);
                }
            } else {
                http_response_code(400);
                echo json_encode(["message" => "No valid data provided for update"]);
            }
            break;

        default:
            http_response_code(405);
            echo json_encode(["message" => "Method not allowed"]);
            break;
    }
}

/**
 * Handles requests to the /users endpoint.
 * @param string $method The HTTP method.
 * @param string|null $id The resource ID.
 * @param array|null $data The request body data.
 */
function handleUsers($method, $id, $data) {
    global $conn;
    switch ($method) {
        case 'GET':
            if ($id) {
                try {
                    $stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
                    $stmt->execute([$id]);
                    $user = $stmt->fetch(PDO::FETCH_ASSOC);
                    if ($user) {
                        unset($user['password']);
                        echo json_encode($user);
                    } else {
                        http_response_code(404);
                        echo json_encode(["message" => "User not found"]);
                    }
                } catch (PDOException $e) {
                    http_response_code(500);
                    echo json_encode(["message" => "Database error: " . $e->getMessage()]);
                }
            } else {
                 try {
                    $stmt = $conn->prepare("SELECT * FROM users");
                    $stmt->execute();
                    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    echo json_encode($users);
                } catch (PDOException $e) {
                    http_response_code(500);
                    echo json_encode(["message" => "Database error: " . $e->getMessage()]);
                }
            }
            break;

        case 'POST':
            // User Login Logic 
            if (isset($data['email']) && isset($data['password']) && !isset($data['name'])) {
                try {
                    $stmt = $conn->prepare("SELECT * FROM users WHERE email = ?");
                    $stmt->execute([$data['email']]);
                    $user = $stmt->fetch(PDO::FETCH_ASSOC);

                    if ($user && password_verify($data['password'], $user['password'])) {
                        // Login successful!
                        unset($user['password']);
                        http_response_code(200);
                        echo json_encode([
                            "message" => "Login successful", 
                            "user" => $user
                        ]);
                        return;
                    } else {
                        // Login failed
                        http_response_code(401);
                        echo json_encode(["message" => "Invalid email or password"]);
                        return;
                    }
                } catch (PDOException $e) {
                    http_response_code(500);
                    echo json_encode(["message" => "Database error during login: " . $e->getMessage()]);
                    return;
                }
            }

            // User Registration Logic
            if (isset($data['name']) && isset($data['email']) && isset($data['password'])) {
                // NEW: Handle image field for users
                $image = $data['image'] ?? null;
                
                try {
                     $stmt = $conn->prepare("INSERT INTO users (name, email, password, image) VALUES (?, ?, ?, ?)");
                    // CRITICAL: Ensure password is HASHED on registration
                    $stmt->execute([$data['name'], $data['email'], password_hash($data['password'], PASSWORD_DEFAULT), $image]);
                    http_response_code(201);
                    echo json_encode(["message" => "User created successfully", "id" => $conn->lastInsertId()]);
                } catch (\PDOException $e) {
                    if ($e->getCode() === '23000') {
                        http_response_code(409); // 409 Conflict (Duplicate entry error)
                        echo json_encode(["message" => "Registration failed: This email is already in use."]);
                    } else {
                        http_response_code(500);
                        echo json_encode(["message" => "An unexpected database error occurred: " . $e->getMessage()]);
                    }
                }
            } else {
                http_response_code(400);
                echo json_encode(["message" => "Missing required fields for registration (name, email, password)"]);
            }
            break;
            
        case 'PATCH':
            $fields = [];
            $values = [];
            
            // Check if password is being updated and hash it
            if (isset($data['password'])) {
                $data['password'] = password_hash($data['password'], PASSWORD_DEFAULT);
            }
            
            foreach ($data as $key => $value) {
                if ($key !== 'id' && $key !== 'email') { // Prevent changing ID and Email via patch
                    $fields[] = "$key = ?";
                    $values[] = $value;
                }
            }
            
            if (!empty($fields) && $id) {
                try {
                    $sql = "UPDATE users SET " . implode(', ', $fields) . " WHERE id = ?";
                    $values[] = $id;
                    $stmt = $conn->prepare($sql);
                    $stmt->execute($values);
                    echo json_encode(["message" => "User updated successfully"]);
                } catch (PDOException $e) {
                    http_response_code(500);
                    echo json_encode(["message" => "Database error during user update: " . $e->getMessage()]);
                }
            } else {
                 http_response_code(400);
                 echo json_encode(["message" => "No data or ID provided for update"]);
            }
            break;
            
        default:
             http_response_code(405);
            echo json_encode(["message" => "Method not allowed"]);
            break;
    }
}

/**
 * Handles requests to the /bookings endpoint.
 */
function handleBookings($method, $id, $data) {
    global $conn;
    switch ($method) {
        case 'GET':
            $providerId = $_GET['providerId'] ?? null;
            $userId = $_GET['userId'] ?? null;

            if ($providerId) {
                // Fetch bookings for a specific provider
                try {
                    $stmt = $conn->prepare("SELECT * FROM bookings WHERE providerId = ? ORDER BY date DESC, time DESC");
                    $stmt->execute([$providerId]);
                    $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    echo json_encode($bookings);
                } catch (PDOException $e) {
                    http_response_code(500);
                    echo json_encode(["message" => "Database error during provider booking fetch: " . $e->getMessage()]);
                }
            } elseif ($userId) {
                // SQL JOIN to fetch provider details with booking
                $sql = "SELECT 
                            b.*, 
                            p.business_name AS provider_name, 
                            p.service_category AS provider_profession,
                            p.lat AS provider_lat,
                            p.lng AS provider_lng
                        FROM 
                            bookings b
                        JOIN 
                            service_providers p ON b.providerId = p.provider_id
                        WHERE 
                            b.userId = ? 
                        ORDER BY 
                            b.date DESC, b.time DESC";
                
                try {
                    $stmt = $conn->prepare($sql);
                    $stmt->execute([$userId]);
                    $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    echo json_encode($bookings);
                } catch (PDOException $e) {
                    http_response_code(500);
                    echo json_encode(["message" => "Database error during user booking fetch: " . $e->getMessage()]);
                }
            } else {
                // Fetch all bookings (Admin/Fallback)
                try {
                    $stmt = $conn->prepare("SELECT * FROM bookings ORDER BY date DESC, time DESC");
                    $stmt->execute();
                    $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    echo json_encode($bookings);
                } catch (PDOException $e) {
                    http_response_code(500);
                    echo json_encode(["message" => "Database error during all booking fetch: " . $e->getMessage()]);
                }
            }
            break;
        
        case 'POST':
            try {
                // Ensure all fields expected by the database are available from the JSON input
                if (
                    !isset($data['userId']) || 
                    !isset($data['providerId']) || 
                    !isset($data['date']) || 
                    !isset($data['time']) || 
                    !isset($data['customerAddress']) ||
                    !isset($data['customerName']) ||
                    !isset($data['customerEmail'])
                ) {
                    http_response_code(400);
                    echo json_encode(["message" => "Missing required fields for booking."]);
                    break;
                }
                
                $stmt = $conn->prepare("INSERT INTO bookings (userId, providerId, date, time, customerAddress, customerName, customerEmail, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                
                // Execute the statement with the mapped data fields
                $stmt->execute([
                    $data['userId'], 
                    $data['providerId'], 
                    $data['date'], 
                    $data['time'], 
                    $data['customerAddress'], 
                    $data['customerName'],  
                    $data['customerEmail'], 
                    'pending' // Default status
                ]);
                
                http_response_code(201);
                echo json_encode(["message" => "Booking created successfully", "id" => $conn->lastInsertId()]);
            } catch (\PDOException $e) {
                 // Output clean JSON error if database fails
                http_response_code(500);
                echo json_encode(["message" => "Database error during booking creation: " . $e->getMessage()]);
            }
            break;
        
        case 'PATCH':
            if ($id && isset($data['status'])) {
                try {
                    $stmt = $conn->prepare("UPDATE bookings SET status = ? WHERE id = ?");
                    // Status update is here. The provided front-end correctly sends 'accepted' or 'denied'.
                    $stmt->execute([$data['status'], $id]); 
                    echo json_encode(["message" => "Booking updated successfully"]);
                } catch (PDOException $e) {
                    http_response_code(500);
                    echo json_encode(["message" => "Database error during booking status update: " . $e->getMessage()]);
                }
            } else {
                 http_response_code(400);
                 echo json_encode(["message" => "Booking ID and status required"]);
            }
            break;
        case 'DELETE':
            if ($id) {
                try {
                    $stmt = $conn->prepare("DELETE FROM bookings WHERE id = ?");
                    $stmt->execute([$id]);
                    echo json_encode(["message" => "Booking deleted successfully"]);
                } catch (PDOException $e) {
                    http_response_code(500);
                    echo json_encode(["message" => "Database error during booking delete: " . $e->getMessage()]);
                }
            } else {
                http_response_code(400);
                echo json_encode(["message" => "Booking ID required"]);
            }
            break;
        default:
            http_response_code(405);
            echo json_encode(["message" => "Method not allowed"]);
            break;
    }
}

/**
 * Handles requests to the /chat endpoint.
 */
function handleChat($method, $id, $data) {
    global $conn;
    switch ($method) {
        case 'GET':
            $userId = $_GET['userId'] ?? null;
            $providerId = $_GET['providerId'] ?? null;

            if ($userId && $providerId) {
                try {
                    // Fetch messages between a specific user and provider pair
                    $stmt = $conn->prepare("SELECT * FROM chat_messages WHERE (sender_id = ? AND receiver_id = ?) OR (sender_id = ? AND receiver_id = ?) ORDER BY timestamp ASC");
                    // Execute with both permutations (User->Provider and Provider->User)
                    $stmt->execute([$userId, $providerId, $providerId, $userId]);
                    $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    echo json_encode($messages);
                } catch (PDOException $e) {
                    http_response_code(500);
                    echo json_encode(["message" => "Database error during chat fetch: " . $e->getMessage()]);
                }
            } else {
                http_response_code(400);
                echo json_encode(["message" => "User and Provider IDs are required"]);
            }
            break;
        case 'POST':
            if (isset($data['sender_id']) && isset($data['receiver_id']) && isset($data['message']) && isset($data['sender_type'])) {
                try {
                    $stmt = $conn->prepare("INSERT INTO chat_messages (sender_id, receiver_id, message, sender_type) VALUES (?, ?, ?, ?)");
                    $stmt->execute([$data['sender_id'], $data['receiver_id'], $data['message'], $data['sender_type']]);
                    http_response_code(201);
                    echo json_encode(["message" => "Message sent successfully", "id" => $conn->lastInsertId()]);
                } catch (PDOException $e) {
                    http_response_code(500);
                    echo json_encode(["message" => "Database error during message post: " . $e->getMessage()]);
                }
            } else {
                 http_response_code(400);
                 echo json_encode(["message" => "Missing required fields for chat message"]);
            }
            break;
        default:
            http_response_code(405);
            echo json_encode(["message" => "Method not allowed"]);
            break;
    }
}

$method = $_SERVER['REQUEST_METHOD'];
// Check if PATH_INFO is set before using it
$pathInfo = $_SERVER['PATH_INFO'] ?? '/';
$request = explode('/', trim($pathInfo,'/'));
$resource = array_shift($request);
$id = array_shift($request);

// Read raw input for POST, PUT, and PATCH methods (for JSON data)
$input = json_decode(file_get_contents('php://input'), true);

switch ($resource) {
    case 'providers':
        handleProviders($method, $id, $input);
        break;
    case 'users':
        handleUsers($method, $id, $input);
        break;
    case 'bookings':
        handleBookings($method, $id, $input);
        break;
    case 'chat':
        handleChat($method, $id, $input);
        break;
    default:
        http_response_code(404);
        echo json_encode(["message" => "Resource not found"]);
        break;
}
?>