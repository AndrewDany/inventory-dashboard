<?php
// ============================================================
// Users Management Routes (Admin Only)
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../middleware/auth.php';

function handleUserRoutes(PDO $pdo, string $method, array $uriParts): void
{
    $auth = requireAdmin($pdo);
    $organizationId = $auth['organization_id'];
    $id = $uriParts[1] ?? null;

    if ($id) {
        $membershipCheck = $pdo->prepare('SELECT user_id FROM organization_members WHERE user_id = ? AND organization_id = ?');
        $membershipCheck->execute([$id, $organizationId]);
        if (!$membershipCheck->fetchColumn()) jsonError('User not found', 404);

        // Reset password: POST /api/users/{id}/reset-password
        $sub = $uriParts[2] ?? null;
        if ($sub === 'reset-password' && $method === 'POST') {
            $input = getJsonInput();
            $newPassword = $input['new_password'] ?? 'Welcome@123';
            $hash = password_hash($newPassword, PASSWORD_BCRYPT);
            $stmt = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
            $stmt->execute([$hash, $id]);
            jsonSuccess(null, 200, 'Password reset successfully');
        }

        // Update role: PATCH /api/users/{id}
        if (($method === 'PATCH' || $method === 'PUT')) {
            $input = getJsonInput();
            if (isset($input['role'])) {
                $role = in_array($input['role'], ['admin', 'staff', 'demo']) ? $input['role'] : 'staff';
                $stmt = $pdo->prepare('UPDATE organization_members SET role = ? WHERE user_id = ? AND organization_id = ?');
                $stmt->execute([$role, $id, $organizationId]);
            }
            if (isset($input['full_name'])) {
                $stmt = $pdo->prepare('UPDATE profiles SET full_name = ? WHERE user_id = ?');
                $stmt->execute([$input['full_name'], $id]);
            }
            if (isset($input['location_id'])) {
                $locationId = $input['location_id'] ?: null;
                if ($locationId !== null) {
                    requireOrganizationLocation($pdo, (string)$locationId, $organizationId);
                }
                $stmt = $pdo->prepare('UPDATE organization_members SET location_id = ? WHERE user_id = ? AND organization_id = ?');
                $stmt->execute([$locationId, $id, $organizationId]);
            }
            if (isset($input['status'])) {
                $status = in_array($input['status'], ['active', 'suspended'], true) ? $input['status'] : null;
                if ($status === null) jsonError('Invalid user status', 400);
                if ($id === $auth['sub'] && $status === 'suspended') {
                    jsonError('Cannot suspend your own admin account', 400);
                }
                $stmt = $pdo->prepare('UPDATE organization_members SET status = ? WHERE user_id = ? AND organization_id = ?');
                $stmt->execute([$status, $id, $organizationId]);
            }
            jsonSuccess(null, 200, 'User updated');
        }

        // Delete user: DELETE /api/users/{id}
        if ($method === 'DELETE') {
            if ($id === $auth['sub']) jsonError('Cannot delete your own admin account', 400);
            $stmt = $pdo->prepare('DELETE FROM organization_members WHERE user_id = ? AND organization_id = ?');
            $stmt->execute([$id, $organizationId]);
            jsonSuccess(null, 200, 'User deleted');
        }
    }

    if ($method === 'GET') {
        $stmt = $pdo->prepare('
            SELECT u.id, u.email, CASE WHEN om.role = "owner" THEN "admin" ELSE om.role END AS role,
                   om.status, u.created_at, p.full_name,
                   p.avatar_url, om.location_id,
                   (SELECT created_at FROM activity_logs WHERE user_id = u.id AND organization_id = om.organization_id AND action = "login" ORDER BY created_at DESC LIMIT 1) AS last_login_at,
                   (SELECT created_at FROM activity_logs WHERE user_id = u.id AND organization_id = om.organization_id AND action = "logout" ORDER BY created_at DESC LIMIT 1) AS last_logout_at
            FROM users u
            JOIN organization_members om ON om.user_id = u.id AND om.organization_id = ?
            LEFT JOIN profiles p ON p.user_id = u.id
            ORDER BY u.created_at ASC
        ');
        $stmt->execute([$organizationId]);
        jsonSuccess($stmt->fetchAll());
    }

    jsonError('Method not allowed', 405);
}
