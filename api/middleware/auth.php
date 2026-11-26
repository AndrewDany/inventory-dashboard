<?php
// ============================================================
// Authentication & Role Middleware
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/../helpers/jwt.php';
require_once __DIR__ . '/../helpers/response.php';

function requireAuth(PDO $pdo): array
{
    $config = require __DIR__ . '/../config/config.php';
    
    $authHeader = '';
    if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
        $authHeader = $_SERVER['HTTP_AUTHORIZATION'];
    } elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $authHeader = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    } elseif (function_exists('getallheaders')) {
        $headers = getallheaders();
        $authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? '';
    }

    if (!preg_match('/Bearer\s(\S+)/', $authHeader, $matches)) {
        jsonError('Unauthorized: Missing or invalid token', 401);
    }

    $token = $matches[1];
    $payload = JWT::decode($token, $config['jwt_secret']);

    if (!$payload || empty($payload['sub'])) {
        jsonError('Unauthorized: Token expired or invalid signature', 401);
    }

    $organizationId = trim((string)($payload['organization_id'] ?? ''));
    if ($organizationId === '') {
        jsonError('Unauthorized: Organization context is missing', 401);
    }

    $membershipStmt = $pdo->prepare('
        SELECT om.role, om.status, o.status AS organization_status, u.status AS user_status
        FROM organization_members om
        JOIN organizations o ON o.id = om.organization_id
        JOIN users u ON u.id = om.user_id
        WHERE om.user_id = ? AND om.organization_id = ?
        LIMIT 1
    ');
    $membershipStmt->execute([$payload['sub'], $organizationId]);
    $membership = $membershipStmt->fetch();
    if (!$membership || $membership['status'] !== 'active' || $membership['organization_status'] !== 'active' || $membership['user_status'] !== 'active') {
        jsonError('Forbidden: Organization membership is inactive', 403);
    }

    $payload['organization_id'] = $organizationId;
    $payload['role'] = $membership['role'] === 'owner' ? 'admin' : $membership['role'];

    return $payload;
}

function requireAdmin(PDO $pdo): array
{
    $user = requireAuth($pdo);
    if (!in_array(($user['role'] ?? ''), ['owner', 'admin'], true)) {
        jsonError('Forbidden: Organization administrator access required', 403);
    }
    return $user;
}

function requireOrganizationLocation(PDO $pdo, string $locationId, string $organizationId): void
{
    $stmt = $pdo->prepare('SELECT id FROM locations WHERE id = ? AND organization_id = ?');
    $stmt->execute([$locationId, $organizationId]);
    if (!$stmt->fetchColumn()) {
        jsonError('Location not found in this organization', 400);
    }
}
