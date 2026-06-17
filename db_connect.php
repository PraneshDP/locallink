<?php
/**
 * Database Connection File: db_connect.php
 * Establishes a PDO connection and assigns it to the global $conn variable.
 * Outputs a clean JSON error upon failure to prevent HTML output.
 */

// !!! CRITICAL CORRECTION: USING XAMPP DEFAULT ROOT CREDENTIALS !!!
$host = 'localhost';          // Local server address
$db   = 'locallink';          // <--- CORRECTED: Your actual database name
$user = 'root';               // <--- CORRECTED: Default XAMPP username
$pass = '';                   // <--- CORRECTED: Empty password for default XAMPP root
$charset = 'utf8mb4';

// Data Source Name (DSN)
$dsn = "mysql:host=$host;dbname=$db;charset=$charset";

// PDO options for security and error handling
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
     // Establish the connection, assigning it to the global $conn variable
     $conn = new PDO($dsn, $user, $pass, $options);
} catch (\PDOException $e) {
     // CRITICAL FIX: Graceful error handling
     http_response_code(500);
     header('Content-Type: application/json');
     echo json_encode([
         "message" => "FATAL ERROR: Database connection failed.",
         "error_details" => "Check host, user, and password in db_connect.php or ensure database is running."
     ]);
     // STOP execution immediately
     exit(); 
}?>