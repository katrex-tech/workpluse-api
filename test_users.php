<?php
require_once __DIR__ . '/config/database.php';
header('Content-Type: application/json');

try {
    $stmt = $pdo->query("SELECT id, employee_id, full_name, email, role, status, password FROM users");
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
    file_put_contents(__DIR__ . '/all_users.json', json_encode($users, JSON_PRETTY_PRINT));
    echo json_encode(['status' => true, 'count' => count($users), 'users' => $users]);
} catch (Throwable $e) {
    file_put_contents(__DIR__ . '/all_users.json', json_encode(['error' => $e->getMessage()]));
    echo json_encode(['status' => false, 'error' => $e->getMessage()]);
}
