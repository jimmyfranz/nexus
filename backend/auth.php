<?php
/**
 * Auth API - Self-hosted authentication for let-me-dive-in.com
 * 
 * Endpoints:
 * POST ?action=register   - Register with email + password
 * POST ?action=login      - Login with email + password  
 * POST ?action=logout      - Invalidate session (client-side)
 * GET  ?action=session     - Validate token, return user
 * POST ?action=magic-link  - Send magic link email
 * GET  ?action=verify-magic - Verify magic link token
 * POST ?action=set-password - Set new password (after magic link)
 */

require_once __DIR__ . '/config.php';

// Override CORS headers for auth
header('Access-Control-Allow-Headers: Content-Type, Authorization');

// ============ JWT HELPERS ============

function base64url_encode($data)
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64url_decode($data)
{
    return base64_decode(strtr($data, '-_', '+/'));
}

function jwt_create($payload)
{
    $header = base64url_encode(json_encode(['typ' => 'JWT', 'alg' => 'HS256']));
    $payload['iat'] = time();
    $payload['exp'] = time() + JWT_EXPIRY;
    $payloadEncoded = base64url_encode(json_encode($payload));
    $signature = base64url_encode(hash_hmac('sha256', "$header.$payloadEncoded", JWT_SECRET, true));
    return "$header.$payloadEncoded.$signature";
}

function jwt_verify($token)
{
    $parts = explode('.', $token);
    if (count($parts) !== 3)
        return null;

    [$header, $payload, $signature] = $parts;
    $expectedSig = base64url_encode(hash_hmac('sha256', "$header.$payload", JWT_SECRET, true));

    if (!hash_equals($expectedSig, $signature))
        return null;

    $data = json_decode(base64url_decode($payload), true);
    if (!$data || !isset($data['exp']) || $data['exp'] < time())
        return null;

    return $data;
}

function get_bearer_token()
{
    $headers = getallheaders();
    foreach ($headers as $key => $value) {
        if (strtolower($key) === 'authorization') {
            if (preg_match('/Bearer\s+(.+)$/i', $value, $matches)) {
                return $matches[1];
            }
        }
    }
    return null;
}

// ============ UUID HELPER ============

function generate_uuid()
{
    return sprintf(
        '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        mt_rand(0, 0xffff),
        mt_rand(0, 0xffff),
        mt_rand(0, 0xffff),
        mt_rand(0, 0x0fff) | 0x4000,
        mt_rand(0, 0x3fff) | 0x8000,
        mt_rand(0, 0xffff),
        mt_rand(0, 0xffff),
        mt_rand(0, 0xffff)
    );
}

// ============ DB SETUP ============

function ensure_users_table($pdo)
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS `users` (
        `id` VARCHAR(36) NOT NULL PRIMARY KEY,
        `email` VARCHAR(255) UNIQUE NOT NULL,
        `password_hash` VARCHAR(255) DEFAULT NULL,
        `name` VARCHAR(255) DEFAULT NULL,
        `avatar_url` TEXT DEFAULT NULL,
        `google_id` VARCHAR(255) DEFAULT NULL,
        `needs_password_reset` TINYINT(1) DEFAULT 0,
        `magic_token` VARCHAR(255) DEFAULT NULL,
        `magic_token_expires` DATETIME DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        `last_login` DATETIME DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

// ============ USER RESPONSE FORMAT ============

function user_response($user)
{
    return [
        'id' => $user['id'],
        'email' => $user['email'],
        'user_metadata' => [
            'name' => $user['name'] ?? $user['email'],
            'avatar_url' => $user['avatar_url'] ?? null,
            'full_name' => $user['name'] ?? null,
        ],
        'created_at' => $user['created_at'],
        'last_login' => $user['last_login'],
        'needs_password_reset' => (bool) ($user['needs_password_reset'] ?? false),
    ];
}

// ============ MAIN ============

$pdo = getDB();
ensure_users_table($pdo);

$action = $_GET['action'] ?? '';

switch ($action) {

    // ─── REGISTER ───
    case 'register':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            die(json_encode(['error' => 'POST required']));
        }

        $input = json_decode(file_get_contents('php://input'), true);
        $email = strtolower(trim($input['email'] ?? ''));
        $password = $input['password'] ?? '';
        $name = $input['name'] ?? null;

        if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            http_response_code(400);
            die(json_encode(['error' => 'Ungültige E-Mail-Adresse']));
        }
        if (strlen($password) < 6) {
            http_response_code(400);
            die(json_encode(['error' => 'Passwort muss mindestens 6 Zeichen haben']));
        }

        // Check if email exists
        $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            http_response_code(409);
            die(json_encode(['error' => 'Diese E-Mail ist bereits registriert']));
        }

        $userId = generate_uuid();
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);

        $stmt = $pdo->prepare("INSERT INTO users (id, email, password_hash, name, created_at, last_login) VALUES (?, ?, ?, ?, NOW(), NOW())");
        $stmt->execute([$userId, $email, $hash, $name]);

        $token = jwt_create(['sub' => $userId, 'email' => $email]);

        // Fetch the created user
        $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $user = $stmt->fetch();

        echo json_encode([
            'success' => true,
            'token' => $token,
            'user' => user_response($user),
        ]);
        break;

    // ─── LOGIN ───
    case 'login':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            die(json_encode(['error' => 'POST required']));
        }

        $input = json_decode(file_get_contents('php://input'), true);
        $email = strtolower(trim($input['email'] ?? ''));
        $password = $input['password'] ?? '';

        if (!$email || !$password) {
            http_response_code(400);
            die(json_encode(['error' => 'E-Mail und Passwort erforderlich']));
        }

        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user) {
            http_response_code(401);
            die(json_encode(['error' => 'Ungültige E-Mail oder Passwort']));
        }

        // User exists but has no password (Google-only or migrated user)
        if (!$user['password_hash']) {
            http_response_code(401);
            die(json_encode([
                'error' => 'Kein Passwort gesetzt. Bitte nutze den Magic Link.',
                'needs_magic_link' => true,
            ]));
        }

        if (!password_verify($password, $user['password_hash'])) {
            http_response_code(401);
            die(json_encode(['error' => 'Ungültige E-Mail oder Passwort']));
        }

        // Update last login
        $stmt = $pdo->prepare("UPDATE users SET last_login = NOW() WHERE id = ?");
        $stmt->execute([$user['id']]);

        $token = jwt_create(['sub' => $user['id'], 'email' => $user['email']]);

        echo json_encode([
            'success' => true,
            'token' => $token,
            'user' => user_response($user),
        ]);
        break;

    // ─── SESSION (validate token) ───
    case 'session':
        $token = get_bearer_token();
        if (!$token) {
            http_response_code(401);
            die(json_encode(['error' => 'No token', 'user' => null]));
        }

        $payload = jwt_verify($token);
        if (!$payload) {
            http_response_code(401);
            die(json_encode(['error' => 'Invalid or expired token', 'user' => null]));
        }

        $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
        $stmt->execute([$payload['sub']]);
        $user = $stmt->fetch();

        if (!$user) {
            http_response_code(401);
            die(json_encode(['error' => 'User not found', 'user' => null]));
        }

        echo json_encode([
            'success' => true,
            'user' => user_response($user),
        ]);
        break;

    // ─── MAGIC LINK (send email) ───
    case 'magic-link':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            die(json_encode(['error' => 'POST required']));
        }

        $input = json_decode(file_get_contents('php://input'), true);
        $email = strtolower(trim($input['email'] ?? ''));

        if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            http_response_code(400);
            die(json_encode(['error' => 'Ungültige E-Mail-Adresse']));
        }

        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user) {
            // Don't reveal if user exists
            echo json_encode(['success' => true, 'message' => 'Falls ein Account existiert, wurde eine E-Mail gesendet.']);
            break;
        }

        // Generate magic token
        $magicToken = bin2hex(random_bytes(32));
        $expires = date('Y-m-d H:i:s', time() + 3600); // 1 hour

        $stmt = $pdo->prepare("UPDATE users SET magic_token = ?, magic_token_expires = ? WHERE id = ?");
        $stmt->execute([$magicToken, $expires, $user['id']]);

        // Build magic link URL
        $magicUrl = SITE_URL . "/api/auth.php?action=verify-magic&token=" . $magicToken;

        // Send email
        $subject = "Let Me Dive In - Login Link";
        $htmlBody = "
            <div style='font-family: Arial, sans-serif; max-width: 500px; margin: 0 auto; padding: 20px;'>
                <h2 style='color: #0ea5e9;'>🌊 Let Me Dive In</h2>
                <p>Klicke auf den folgenden Link, um dich einzuloggen:</p>
                <a href='{$magicUrl}' style='display: inline-block; padding: 12px 24px; background: linear-gradient(135deg, #0ea5e9, #3b82f6); color: white; text-decoration: none; border-radius: 8px; font-weight: bold;'>Einloggen</a>
                <p style='color: #666; font-size: 12px; margin-top: 20px;'>Dieser Link ist 1 Stunde gültig. Falls du diese E-Mail nicht angefordert hast, ignoriere sie einfach.</p>
            </div>
        ";

        $headers = "MIME-Version: 1.0\r\n";
        $headers .= "Content-type: text/html; charset=utf-8\r\n";
        $headers .= "From: Let Me Dive In <" . MAIL_FROM . ">\r\n";

        mail($email, $subject, $htmlBody, $headers);

        echo json_encode(['success' => true, 'message' => 'Falls ein Account existiert, wurde eine E-Mail gesendet.']);
        break;

    // ─── VERIFY MAGIC LINK ───
    case 'verify-magic':
        $magicToken = $_GET['token'] ?? '';
        if (!$magicToken) {
            http_response_code(400);
            die('Ungültiger Link');
        }

        $stmt = $pdo->prepare("SELECT * FROM users WHERE magic_token = ? AND magic_token_expires > NOW()");
        $stmt->execute([$magicToken]);
        $user = $stmt->fetch();

        if (!$user) {
            die('<html><body style="font-family:Arial;text-align:center;padding:50px;"><h2>❌ Link ungültig oder abgelaufen</h2><p>Bitte fordere einen neuen Link an.</p></body></html>');
        }

        // Clear magic token
        $stmt = $pdo->prepare("UPDATE users SET magic_token = NULL, magic_token_expires = NULL, last_login = NOW() WHERE id = ?");
        $stmt->execute([$user['id']]);

        // Generate JWT
        $token = jwt_create(['sub' => $user['id'], 'email' => $user['email']]);

        // Determine if user needs to set password
        $needsPassword = !$user['password_hash'] ? 'true' : 'false';

        // Redirect to app with token in URL hash (client reads it)
        header("Location: " . SITE_URL . "#auth_token=" . $token . "&needs_password=" . $needsPassword);
        exit;

    // ─── SET PASSWORD ───
    case 'set-password':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            die(json_encode(['error' => 'POST required']));
        }

        $token = get_bearer_token();
        if (!$token) {
            http_response_code(401);
            die(json_encode(['error' => 'Not authenticated']));
        }

        $payload = jwt_verify($token);
        if (!$payload) {
            http_response_code(401);
            die(json_encode(['error' => 'Invalid token']));
        }

        $input = json_decode(file_get_contents('php://input'), true);
        $newPassword = $input['password'] ?? '';

        if (strlen($newPassword) < 6) {
            http_response_code(400);
            die(json_encode(['error' => 'Passwort muss mindestens 6 Zeichen haben']));
        }

        $hash = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]);
        $stmt = $pdo->prepare("UPDATE users SET password_hash = ?, needs_password_reset = 0 WHERE id = ?");
        $stmt->execute([$hash, $payload['sub']]);

        echo json_encode(['success' => true, 'message' => 'Passwort erfolgreich gesetzt']);
        break;

    // ─── GOOGLE AUTH INIT ───
    case 'google':
        $state = bin2hex(random_bytes(16));
        $redirectUri = SITE_URL . '/api/google-callback.php';
        $googleUrl = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => GOOGLE_CLIENT_ID,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
        ]);

        // Return URL for frontend to redirect
        echo json_encode(['success' => true, 'url' => $googleUrl]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['error' => 'Unknown action: ' . $action]);
}
?>