<?php
declare(strict_types=1);

require_once __DIR__ . '/core/core.php';

if (!function_exists('app_env_value')) {
    function app_env_value(string $key, ?string $default = null): ?string
    {
        static $env = null;

        if ($env === null) {
            $envPath = realpath(__DIR__ . '/../.env');
            $env = ($envPath && file_exists($envPath)) ? (parse_ini_file($envPath) ?: []) : [];
        }

        return isset($env[$key]) && (string)$env[$key] !== '' ? (string)$env[$key] : $default;
    }
}

if (!function_exists('ensure_mobile_alarm_tables')) {
    function ensure_mobile_alarm_tables(PDO $pdo): void
    {
        static $checked = false;

        if ($checked) {
            return;
        }

        $checked = true;

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS mobile_sessions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                token_hash VARCHAR(255) NOT NULL UNIQUE,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                last_used_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS mobile_device_tokens (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                device_token VARCHAR(512) NOT NULL UNIQUE,
                device_name VARCHAR(255) NULL,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }
}

if (!function_exists('normalise_alarm_row')) {
    function normalise_alarm_row(?array $alarm): ?array
    {
        if (!$alarm) {
            return null;
        }

        return [
            'active' => true,
            'id' => (int)($alarm['id'] ?? 0),
            'shift_id' => isset($alarm['shift_id']) ? (int)$alarm['shift_id'] : null,
            'room' => (string)($alarm['location'] ?? ''),
            'severity' => max(1, min(5, (int)($alarm['severity'] ?? 1))),
            'description' => (string)($alarm['reason'] ?? ''),
            'reported_at' => (string)($alarm['time'] ?? ''),
        ];
    }
}

if (!function_exists('get_active_alarm')) {
    function get_active_alarm(PDO $pdo): ?array
    {
        $rows = db_query(
            $pdo,
            'SELECT id, shift_id, location, severity, reason, time FROM alarm ORDER BY time DESC, id DESC LIMIT 1'
        );

        return normalise_alarm_row($rows[0] ?? null);
    }
}

if (!function_exists('get_alarm_by_id')) {
    function get_alarm_by_id(PDO $pdo, int $alarmId): ?array
    {
        $rows = db_query(
            $pdo,
            'SELECT id, shift_id, location, severity, reason, time FROM alarm WHERE id = ? LIMIT 1',
            [$alarmId]
        );

        return normalise_alarm_row($rows[0] ?? null);
    }
}

if (!function_exists('create_alarm')) {
    function create_alarm(PDO $pdo, ?int $shiftId, string $location, int $severity, string $reason): int
    {
        $severity = max(1, min(5, $severity));

        db_query(
            $pdo,
            'INSERT INTO alarm (shift_id, location, severity, reason, time) VALUES (?, ?, ?, ?, NOW())',
            [$shiftId, $location, $severity, $reason]
        );

        return (int)$pdo->lastInsertId();
    }
}

if (!function_exists('create_mobile_session')) {
    function create_mobile_session(PDO $pdo, int $userId): string
    {
        ensure_mobile_alarm_tables($pdo);
        $token = bin2hex(random_bytes(32));

        db_query(
            $pdo,
            'INSERT INTO mobile_sessions (user_id, token_hash, created_at, last_used_at) VALUES (?, ?, NOW(), NOW())',
            [$userId, hash('sha256', $token)]
        );

        return $token;
    }
}

if (!function_exists('mobile_user_from_bearer')) {
    function mobile_user_from_bearer(PDO $pdo): ?array
    {
        ensure_mobile_alarm_tables($pdo);
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';

        if (!preg_match('/Bearer\s+(.+)/i', $header, $matches)) {
            return null;
        }

        $rows = db_query(
            $pdo,
            'SELECT users.* FROM mobile_sessions INNER JOIN users ON users.id = mobile_sessions.user_id WHERE mobile_sessions.token_hash = ? LIMIT 1',
            [hash('sha256', trim($matches[1]))]
        );

        if (empty($rows)) {
            return null;
        }

        db_query($pdo, 'UPDATE mobile_sessions SET last_used_at = NOW() WHERE token_hash = ?', [hash('sha256', trim($matches[1]))]);

        return $rows[0];
    }
}

if (!function_exists('upsert_mobile_device_token')) {
    function upsert_mobile_device_token(PDO $pdo, int $userId, string $deviceToken, string $deviceName = ''): void
    {
        ensure_mobile_alarm_tables($pdo);

        db_query(
            $pdo,
            'INSERT INTO mobile_device_tokens (user_id, device_token, device_name, created_at, updated_at)
             VALUES (?, ?, ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), device_name = VALUES(device_name), updated_at = NOW()',
            [$userId, $deviceToken, $deviceName]
        );
    }
}

if (!function_exists('decode_id_list')) {
    function decode_id_list($json): array
    {
        $decoded = json_decode((string)($json ?? '[]'), true);

        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_filter(array_map('intval', $decoded), fn($id) => $id > 0));
    }
}

if (!function_exists('shift_user_ids')) {
    function shift_user_ids(array $shift): array
    {
        $ids = [];

        foreach (['leader_id', 'backpack_id', 'protocol_id', 'b_leader_id', 'b_backpack_id', 'b_protocol_id'] as $field) {
            if (!empty($shift[$field])) {
                $ids[] = (int)$shift[$field];
            }
        }

        return array_values(array_unique(array_merge(
            $ids,
            decode_id_list($shift['medics'] ?? '[]'),
            decode_id_list($shift['b_medics'] ?? '[]')
        )));
    }
}

if (!function_exists('current_alarm_shift')) {
    function current_alarm_shift(PDO $pdo): ?array
    {
        $rows = db_query(
            $pdo,
            'SELECT * FROM shifts WHERE NOW() BETWEEN start_time AND end_time ORDER BY start_time DESC LIMIT 1'
        );

        return $rows[0] ?? null;
    }
}

if (!function_exists('device_tokens_for_users')) {
    function device_tokens_for_users(PDO $pdo, array $userIds): array
    {
        ensure_mobile_alarm_tables($pdo);
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), fn($id) => $id > 0)));

        if (empty($userIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($userIds), '?'));

        return db_query(
            $pdo,
            "SELECT user_id, device_token FROM mobile_device_tokens WHERE user_id IN ($placeholders)",
            $userIds
        );
    }
}

if (!function_exists('base64url_encode_value')) {
    function base64url_encode_value(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}

if (!function_exists('firebase_access_token')) {
    function firebase_access_token(): ?string
    {
        $serviceAccountPath = app_env_value('FIREBASE_SERVICE_ACCOUNT');

        if (!$serviceAccountPath) {
            return null;
        }

        if (substr($serviceAccountPath, 0, 1) !== DIRECTORY_SEPARATOR && !preg_match('/^[A-Za-z]:\\\\/', $serviceAccountPath)) {
            $serviceAccountPath = __DIR__ . '/../' . $serviceAccountPath;
        }

        if (!file_exists($serviceAccountPath)) {
            return null;
        }

        $serviceAccount = json_decode((string)file_get_contents($serviceAccountPath), true);
        if (!is_array($serviceAccount) || empty($serviceAccount['client_email']) || empty($serviceAccount['private_key'])) {
            return null;
        }

        $now = time();
        $jwtHeader = base64url_encode_value(json_encode(['alg' => 'RS256', 'typ' => 'JWT']) ?: '');
        $jwtClaim = base64url_encode_value(json_encode([
            'iss' => $serviceAccount['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ]) ?: '');
        $unsignedJwt = $jwtHeader . '.' . $jwtClaim;
        $signature = '';

        if (!openssl_sign($unsignedJwt, $signature, (string)$serviceAccount['private_key'], OPENSSL_ALGO_SHA256)) {
            return null;
        }

        $jwt = $unsignedJwt . '.' . base64url_encode_value($signature);
        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]),
        ]);
        $response = curl_exec($ch);
        curl_close($ch);

        $decoded = json_decode((string)$response, true);

        return is_array($decoded) ? ($decoded['access_token'] ?? null) : null;
    }
}

if (!function_exists('send_fcm_message')) {
    function send_fcm_message(string $deviceToken, array $alarm): array
    {
        $projectId = app_env_value('FIREBASE_PROJECT_ID');
        $accessToken = firebase_access_token();

        if (!$projectId || !$accessToken) {
            return ['success' => false, 'error' => 'firebase_not_configured'];
        }

        $payload = [
            'message' => [
                'token' => $deviceToken,
                'data' => [
                    'type' => 'school_aid_alarm',
                    'alarm_id' => (string)($alarm['id'] ?? ''),
                    'room' => (string)($alarm['room'] ?? ''),
                    'severity' => (string)($alarm['severity'] ?? ''),
                    'description' => (string)($alarm['description'] ?? ''),
                    'reported_at' => (string)($alarm['reported_at'] ?? ''),
                ],
                'android' => [
                    'priority' => 'HIGH',
                    'ttl' => '30s',
                ],
            ],
        ];

        $ch = curl_init("https://fcm.googleapis.com/v1/projects/$projectId/messages:send");
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $accessToken,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode($payload),
        ]);
        $response = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [
            'success' => $status >= 200 && $status < 300,
            'status' => $status,
            'response' => $response,
        ];
    }
}

if (!function_exists('notify_shift_users_for_alarm')) {
    function notify_shift_users_for_alarm(PDO $pdo, array $alarm): array
    {
        $shift = current_alarm_shift($pdo);
        $userIds = $shift ? shift_user_ids($shift) : [];
        $tokens = device_tokens_for_users($pdo, $userIds);
        $sent = 0;
        $failed = 0;
        $skipped = 0;

        foreach ($tokens as $token) {
            $result = send_fcm_message((string)$token['device_token'], $alarm);
            if ($result['success']) {
                $sent++;
            } elseif (($result['error'] ?? '') === 'firebase_not_configured') {
                $skipped++;
            } else {
                $failed++;
            }
        }

        return [
            'shift_id' => $shift ? (int)$shift['id'] : null,
            'affected_users' => count($userIds),
            'device_tokens' => count($tokens),
            'sent' => $sent,
            'failed' => $failed,
            'skipped' => $skipped,
        ];
    }
}

if (basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === basename(__FILE__)) {
    header('Content-Type: application/json; charset=utf-8');

    if (!is_logged_in()) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error' => 'not_authenticated',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode([
        'success' => true,
        'alarm' => get_active_alarm($pdo),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
