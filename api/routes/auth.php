<?php
// ============================================================
// Auth Routes: Login, Me, Change Password, Invite/Register
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/../helpers/jwt.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../middleware/auth.php';

function handleAuthRoutes(PDO $pdo, string $method, array $uriParts): void
{
    $subAction = $uriParts[1] ?? '';
    $config = require __DIR__ . '/../config/config.php';

    switch ($subAction) {
        case 'login':
            if ($method !== 'POST') jsonError('Method not allowed', 405);
            $input = getJsonInput();
            $email = trim($input['email'] ?? '');
            $password = (string)($input['password'] ?? '');

            if (empty($email) || empty($password)) {
                jsonError('Email and password are required', 400);
            }

            $stmt = $pdo->prepare('SELECT u.id, u.email, u.password_hash, u.status, p.full_name, p.avatar_url FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.email = ? LIMIT 1');
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if (!$user || !password_verify($password, $user['password_hash'])) {
                jsonError('Invalid email or password', 401);
            }

            if (($user['status'] ?? 'active') === 'suspended') {
                jsonError('Account suspended. Please contact your system administrator.', 403);
            }

            $membershipSql = '
                SELECT om.organization_id, om.role, om.location_id, o.name AS organization_name
                FROM organization_members om
                JOIN organizations o ON o.id = om.organization_id
                WHERE om.user_id = ? AND om.status = "active" AND o.status = "active"
            ';
            $membershipParams = [$user['id']];
            $requestedOrganizationId = trim((string)($input['organization_id'] ?? ''));
            if ($requestedOrganizationId !== '') {
                $membershipSql .= ' AND om.organization_id = ?';
                $membershipParams[] = $requestedOrganizationId;
            }
            $membershipSql .= ' ORDER BY om.created_at ASC';
            $membershipStmt = $pdo->prepare($membershipSql);
            $membershipStmt->execute($membershipParams);
            $memberships = $membershipStmt->fetchAll();
            if (count($memberships) === 0) {
                jsonError('No active organization membership found for this account', 403);
            }
            if (count($memberships) > 1) {
                jsonError('Select an organization to continue', 409, array_map(
                    static fn(array $membership): array => [
                        'organization_id' => $membership['organization_id'],
                        'organization_name' => $membership['organization_name'],
                    ],
                    $memberships
                ));
            }
            $membership = $memberships[0];
            $role = $membership['role'] === 'owner' ? 'admin' : $membership['role'];

            $tokenPayload = [
                'sub' => $user['id'],
                'email' => $user['email'],
                'role' => $role,
                'organization_id' => $membership['organization_id'],
            ];

            $token = JWT::encode($tokenPayload, $config['jwt_secret'], $config['jwt_expiry_seconds']);

            // Record login in activity_logs and audit_events
            try {
                $clientIp = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
                $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown';
                $logStmt = $pdo->prepare('INSERT INTO activity_logs (id, organization_id, user_id, user_email, action, item_name, entity_type, entity_id, details) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $logStmt->execute([
                    generateUuid(),
                    $membership['organization_id'],
                    $user['id'],
                    $user['email'],
                    'login',
                    $user['full_name'] ? "{$user['full_name']} ({$role})" : "User Login ({$role})",
                    'auth',
                    $user['id'],
                    json_encode([
                        'ip' => $clientIp,
                        'user_agent' => substr($userAgent, 0, 255),
                        'role' => $role,
                    ]),
                ]);

                $auditStmt = $pdo->prepare('INSERT INTO audit_events (id, organization_id, event_type, entity_type, entity_id, sku, quantity_delta, unit_cost, actor_user_email) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $auditStmt->execute([
                    generateUuid(),
                    $membership['organization_id'],
                    'user_login',
                    'session',
                    $user['id'],
                    null,
                    0,
                    0.00,
                    $user['email'],
                ]);
            } catch (Throwable $e) {
                // Non-fatal: do not block login if logging fails
                error_log("Failed to log login activity: " . $e->getMessage());
            }

            jsonSuccess([
                'token' => $token,
                'user' => [
                    'id' => $user['id'],
                    'email' => $user['email'],
                    'role' => $role,
                    'organization_id' => $membership['organization_id'],
                    'organization_name' => $membership['organization_name'],
                    'full_name' => $user['full_name'],
                    'avatar_url' => $user['avatar_url'],
                    'location_id' => $membership['location_id'] ?? null,
                ]
            ], 200, 'Login successful');
            break;

        case 'logout':
            if ($method !== 'POST') jsonError('Method not allowed', 405);
            try {
                $auth = requireAuth($pdo);
                $clientIp = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
                $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown';

                // Fetch full name and role
                $pStmt = $pdo->prepare('SELECT p.full_name FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id = ? LIMIT 1');
                $pStmt->execute([$auth['sub']]);
                $pData = $pStmt->fetch();
                $fullName = $pData['full_name'] ?? '';
                $role = $auth['role'] ?? 'staff';
                $displayName = $fullName ? "$fullName ($role)" : "User Logout ($role)";

                $logStmt = $pdo->prepare('INSERT INTO activity_logs (id, organization_id, user_id, user_email, action, item_name, entity_type, entity_id, details) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $logStmt->execute([
                    generateUuid(),
                    $auth['organization_id'],
                    $auth['sub'],
                    $auth['email'] ?? '',
                    'logout',
                    $displayName,
                    'auth',
                    $auth['sub'],
                    json_encode([
                        'ip' => $clientIp,
                        'user_agent' => substr($userAgent, 0, 255),
                        'role' => $role,
                    ]),
                ]);

                $auditStmt = $pdo->prepare('INSERT INTO audit_events (id, organization_id, event_type, entity_type, entity_id, sku, quantity_delta, unit_cost, actor_user_email) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $auditStmt->execute([
                    generateUuid(),
                    $auth['organization_id'],
                    'user_logout',
                    'session',
                    $auth['sub'],
                    null,
                    0,
                    0.00,
                    $auth['email'] ?? '',
                ]);
            } catch (Throwable $e) {
                // Non-fatal: do not block logout if session is already expired
                error_log("Failed to log logout activity: " . $e->getMessage());
            }
            jsonSuccess(null, 200, 'Logged out successfully');
            break;

        case 'me':
            if ($method !== 'GET') jsonError('Method not allowed', 405);
            $auth = requireAuth($pdo);
            $stmt = $pdo->prepare('SELECT u.id, u.email, u.status, p.full_name, p.avatar_url, om.location_id FROM users u LEFT JOIN profiles p ON p.user_id = u.id JOIN organization_members om ON om.user_id = u.id AND om.organization_id = ? WHERE u.id = ? LIMIT 1');
            $stmt->execute([$auth['organization_id'], $auth['sub']]);
            $user = $stmt->fetch();

            if (!$user) {
                jsonError('User not found', 404);
            }

            jsonSuccess(array_merge($user, [
                'role' => $auth['role'],
                'organization_id' => $auth['organization_id'],
            ]));
            break;

        case 'change-password':
            if ($method !== 'POST') jsonError('Method not allowed', 405);
            $auth = requireAuth($pdo);
            $input = getJsonInput();
            $currentPassword = (string)($input['current_password'] ?? $input['old_password'] ?? '');
            $newPassword = (string)($input['new_password'] ?? $input['password'] ?? '');

            if (strlen($newPassword) < 6) {
                jsonError('New password must be at least 6 characters', 400);
            }

            if ($currentPassword !== '') {
                $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
                $stmt->execute([$auth['sub']]);
                $hash = $stmt->fetchColumn();

                if (!$hash || !password_verify($currentPassword, $hash)) {
                    jsonError('Current password is incorrect', 400);
                }
            }

            $newHash = password_hash($newPassword, PASSWORD_BCRYPT);
            $update = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
            $update->execute([$newHash, $auth['sub']]);

            jsonSuccess(null, 200, 'Password updated successfully');
            break;

        case 'invite':
            if ($method !== 'POST') jsonError('Method not allowed', 405);
            $auth = requireAdmin($pdo);
            $input = getJsonInput();
            $email = trim($input['email'] ?? '');
            $role = in_array($input['role'] ?? '', ['admin', 'staff', 'demo']) ? $input['role'] : 'staff';
            $fullName = trim($input['full_name'] ?? $input['fullName'] ?? '');
            $tempPassword = $input['password'] ?? $input['temp_password'] ?? 'Welcome@123';
            $locationId = $input['location_id'] ?? $input['locationId'] ?? null;
            if ($locationId !== null && $locationId !== '') {
                requireOrganizationLocation($pdo, (string)$locationId, $auth['organization_id']);
            } else {
                $locationId = null;
            }

            if (empty($email)) {
                jsonError('Email is required', 400);
            }

            $check = $pdo->prepare('SELECT id FROM users WHERE email = ?');
            $check->execute([$email]);
            $existingUserId = $check->fetchColumn();
            if ($existingUserId) {
                jsonError('A user with this email already exists', 409);
            }
            $userId = generateUuid();
            $profileId = generateUuid();
            $passwordHash = password_hash($tempPassword, PASSWORD_BCRYPT);

            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare('INSERT INTO users (id, email, password_hash, role, status) VALUES (?, ?, ?, ?, "active")');
                $stmt->execute([$userId, $email, $passwordHash, $role]);

                $stmt2 = $pdo->prepare('INSERT INTO profiles (id, user_id, full_name) VALUES (?, ?, ?)');
                $stmt2->execute([$profileId, $userId, $fullName ?: null]);
                $memberStmt = $pdo->prepare('INSERT INTO organization_members (organization_id, user_id, role, location_id) VALUES (?, ?, ?, ?)');
                $memberStmt->execute([$auth['organization_id'], $userId, $role, $locationId ?: null]);

                $pdo->commit();
                jsonSuccess(['id' => $userId, 'email' => $email, 'role' => $role], 201, 'User invited successfully');
            } catch (Exception $e) {
                $pdo->rollBack();
                jsonError('Failed to create user: ' . $e->getMessage(), 500);
            }
            break;

        default:
            jsonError('Auth action not found', 404);
    }
}