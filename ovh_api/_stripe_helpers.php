<?php
/**
 * OpenFood - Shared Stripe & Firebase REST helpers for OVH PHP API endpoints.
 */

function sendCorsAndJsonHeaders(): void {
    header("Access-Control-Allow-Origin: *");
    header("Access-Control-Allow-Methods: POST, GET, OPTIONS");
    header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Firebase-Token, X-Requested-With");
    header("Content-Type: application/json; charset=UTF-8");
}

function handlePreflight(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(200);
        exit;
    }
}

function sendJsonResponse(int $statusCode, array $payload): void {
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function readJsonOrPostInput(): array {
    $rawInput = file_get_contents('php://input');
    $input = json_decode($rawInput ?: '', true);
    if (!is_array($input)) {
        $input = $_POST;
    }
    return is_array($input) ? $input : [];
}

function extractBearerToken(): string {
    $candidates = [];
    if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
        $candidates[] = $_SERVER['HTTP_AUTHORIZATION'];
    }
    if (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $candidates[] = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    }
    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        if (is_array($headers)) {
            foreach ($headers as $k => $v) {
                $lower = strtolower((string) $k);
                if ($lower === 'authorization' || $lower === 'x-firebase-token') {
                    $candidates[] = (string) $v;
                }
            }
        }
    }
    if (!empty($_SERVER['HTTP_X_FIREBASE_TOKEN'])) {
        $candidates[] = $_SERVER['HTTP_X_FIREBASE_TOKEN'];
    }

    foreach ($candidates as $raw) {
        $trimmed = trim((string) $raw);
        if (stripos($trimmed, 'Bearer ') === 0) {
            $tok = trim(substr($trimmed, 7));
            if ($tok !== '') return $tok;
        } elseif ($trimmed !== '' && substr_count($trimmed, '.') >= 2) {
            return $trimmed;
        }
    }
    return '';
}

function httpRequest(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 15): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    if (!empty($headers)) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }

    $raw = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return [
        'httpCode' => $httpCode,
        'error' => $curlError ?: null,
        'raw' => $raw,
        'data' => is_array($decoded) ? $decoded : null,
    ];
}

function stripePost(string $endpoint, string $stripeSecretKey, array $postFields = [], array $extraHeaders = []): array {
    $headers = array_merge([
        'Authorization: Bearer ' . $stripeSecretKey,
        'Content-Type: application/x-www-form-urlencoded',
    ], $extraHeaders);
    $body = empty($postFields) ? '' : http_build_query($postFields);
    return httpRequest('POST', $endpoint, $headers, $body, 20);
}

function stripeGet(string $endpoint, string $stripeSecretKey): array {
    $headers = [
        'Authorization: Bearer ' . $stripeSecretKey,
    ];
    return httpRequest('GET', $endpoint, $headers, null, 20);
}

function requireAuthenticatedUser(string $firebaseWebApiKey): array {
    $idToken = extractBearerToken();
    if ($idToken === '') {
        sendJsonResponse(401, ['success' => false, 'error' => 'Authentification Firebase requise.']);
    }

    $verifyUrl = 'https://identitytoolkit.googleapis.com/v1/accounts:lookup?key=' . rawurlencode($firebaseWebApiKey);
    $verifyResp = httpRequest(
        'POST',
        $verifyUrl,
        ['Content-Type: application/json'],
        json_encode(['idToken' => $idToken]),
        10
    );
    if ($verifyResp['httpCode'] !== 200 || empty($verifyResp['data']['users'][0]['localId'])) {
        sendJsonResponse(401, ['success' => false, 'error' => 'Session Firebase invalide ou expirée.']);
    }

    $user = $verifyResp['data']['users'][0];
    return [
        'uid' => (string) $user['localId'],
        'email' => trim((string) ($user['email'] ?? '')),
        'idToken' => $idToken,
    ];
}

function requireAdminAuth(string $firebaseWebApiKey, string $firebaseProjectId): array {
    $auth = requireAuthenticatedUser($firebaseWebApiKey);
    $callerUid = $auth['uid'];
    $idToken = $auth['idToken'];

    $callerDoc = firestoreGetDocument($firebaseProjectId, 'users', $callerUid, $idToken);
    if ($callerDoc['httpCode'] !== 200 || !is_array($callerDoc['data']['fields'] ?? null)) {
        sendJsonResponse(403, ['success' => false, 'error' => 'Profil administrateur introuvable.']);
    }
    $callerRole = strtolower(trim(fsStr($callerDoc['data']['fields'], 'role')));
    if ($callerRole !== 'admin') {
        sendJsonResponse(403, ['success' => false, 'error' => 'Action réservée aux administrateurs.']);
    }

    return [
        'uid' => $callerUid,
        'idToken' => $idToken,
    ];
}

function firestoreGetDocument(string $projectId, string $collection, string $docId, ?string $idToken = null): array {
    $url = 'https://firestore.googleapis.com/v1/projects/' . rawurlencode($projectId)
        . '/databases/(default)/documents/' . rawurlencode($collection) . '/' . rawurlencode($docId);
    $headers = [];
    if ($idToken !== null && $idToken !== '') {
        $headers[] = 'Authorization: Bearer ' . $idToken;
    }
    return httpRequest('GET', $url, $headers, null, 8);
}

function firestorePatchFields(string $projectId, string $collection, string $docId, string $idToken, array $fields, array $updateMaskPaths): array {
    $maskQuery = implode('&', array_map(fn($p) => 'updateMask.fieldPaths=' . rawurlencode($p), $updateMaskPaths));
    $url = 'https://firestore.googleapis.com/v1/projects/' . rawurlencode($projectId)
        . '/databases/(default)/documents/' . rawurlencode($collection) . '/' . rawurlencode($docId)
        . '?' . $maskQuery;
    $headers = [
        'Authorization: Bearer ' . $idToken,
        'Content-Type: application/json',
    ];
    return httpRequest('PATCH', $url, $headers, json_encode(['fields' => $fields]), 10);
}

function fsStr(array $fields, string $key): string {
    if (!isset($fields[$key]) || !is_array($fields[$key])) return '';
    if (isset($fields[$key]['stringValue'])) return (string) $fields[$key]['stringValue'];
    return '';
}

function fsNum(array $fields, string $key): ?float {
    if (!isset($fields[$key]) || !is_array($fields[$key])) return null;
    if (isset($fields[$key]['doubleValue'])) return floatval($fields[$key]['doubleValue']);
    if (isset($fields[$key]['integerValue'])) return floatval($fields[$key]['integerValue']);
    return null;
}

function fsBool(array $fields, string $key): bool {
    if (!isset($fields[$key]) || !is_array($fields[$key])) return false;
    return isset($fields[$key]['booleanValue']) && $fields[$key]['booleanValue'] === true;
}

function fsTimestamp(array $fields, string $key): string {
    if (!isset($fields[$key]) || !is_array($fields[$key])) return '';
    if (!empty($fields[$key]['timestampValue'])) return (string) $fields[$key]['timestampValue'];
    if (!empty($fields[$key]['stringValue'])) return (string) $fields[$key]['stringValue'];
    return '';
}

function fsDecodeValue(array $val) {
    if (array_key_exists('nullValue', $val)) return null;
    if (array_key_exists('stringValue', $val)) return (string) $val['stringValue'];
    if (array_key_exists('booleanValue', $val)) return (bool) $val['booleanValue'];
    if (array_key_exists('integerValue', $val)) return intval($val['integerValue']);
    if (array_key_exists('doubleValue', $val)) return floatval($val['doubleValue']);
    if (array_key_exists('timestampValue', $val)) return (string) $val['timestampValue'];
    if (isset($val['arrayValue']) && is_array($val['arrayValue'])) {
        $out = [];
        foreach ($val['arrayValue']['values'] ?? [] as $item) {
            if (is_array($item)) {
                $out[] = fsDecodeValue($item);
            }
        }
        return $out;
    }
    if (isset($val['mapValue']) && is_array($val['mapValue'])) {
        $out = [];
        foreach ($val['mapValue']['fields'] ?? [] as $k => $v) {
            if (is_array($v)) {
                $out[$k] = fsDecodeValue($v);
            }
        }
        return $out;
    }
    return null;
}

function base64UrlEncode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64UrlDecode(string $data): ?string {
    if ($data === '') {
        return null;
    }
    $b64 = strtr($data, '-_', '+/');
    $pad = strlen($b64) % 4;
    if ($pad !== 0) {
        $b64 .= str_repeat('=', 4 - $pad);
    }
    $decoded = base64_decode($b64, true);
    return $decoded === false ? null : $decoded;
}

if (!defined('OPENFOOD_CONNECT_LINK_TTL_DAYS')) {
    define('OPENFOOD_CONNECT_LINK_TTL_DAYS', 14);
}

function stripeConnectSigningKey(string $stripeSecretKey): string {
    return hash('sha256', 'openfood_stripe_connect_onboarding_v1|' . $stripeSecretKey, true);
}

/**
 * Create a signed 14-day durable OpenFood onboarding URL that mints a fresh Stripe Account Link on click.
 */
function signStripeConnectToken(
    string $accountId,
    string $stripeSecretKey,
    int $ttlDays = OPENFOOD_CONNECT_LINK_TTL_DAYS
): array {
    $expiresAt = time() + ($ttlDays * 86400);
    $b64Payload = base64UrlEncode((string) json_encode([
        'acct' => $accountId,
        'exp' => $expiresAt,
    ], JSON_UNESCAPED_SLASHES));
    $sig = base64UrlEncode(hash_hmac('sha256', $b64Payload, stripeConnectSigningKey($stripeSecretKey), true));
    $token = $b64Payload . '.' . $sig;

    return [
        'token' => $token,
        'onboardingUrl' => 'https://openfood.fr/api/stripe_connect_start.php?t=' . rawurlencode($token),
        'expiresAt' => $expiresAt,
        'validDays' => $ttlDays,
    ];
}

/**
 * Verify a signed Stripe Connect durable onboarding token in constant time.
 */
function verifyStripeConnectToken(string $token, string $stripeSecretKey): array {
    $trimmed = trim($token);
    if ($trimmed === '') {
        return ['ok' => false, 'reason' => 'invalid'];
    }
    $parts = explode('.', $trimmed);
    if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
        return ['ok' => false, 'reason' => 'invalid'];
    }
    [$b64Payload, $b64Sig] = $parts;

    $expectedSig = base64UrlEncode(hash_hmac('sha256', $b64Payload, stripeConnectSigningKey($stripeSecretKey), true));
    if (!hash_equals($expectedSig, $b64Sig)) {
        return ['ok' => false, 'reason' => 'invalid'];
    }

    $rawJson = base64UrlDecode($b64Payload);
    if ($rawJson === null) {
        return ['ok' => false, 'reason' => 'invalid'];
    }
    $payload = json_decode($rawJson, true);
    if (!is_array($payload)) {
        return ['ok' => false, 'reason' => 'invalid'];
    }

    $acct = trim((string) ($payload['acct'] ?? ''));
    $exp = $payload['exp'] ?? null;
    if (!preg_match('/^acct_[A-Za-z0-9]+$/', $acct) || !is_int($exp)) {
        return ['ok' => false, 'reason' => 'invalid'];
    }
    if (time() > $exp) {
        return ['ok' => false, 'reason' => 'expired'];
    }

    return [
        'ok' => true,
        'accountId' => $acct,
        'expiresAt' => $exp,
    ];
}

/**
 * Exchange a Firebase Admin Service Account JWT (RS256) for a short-lived Google OAuth2 access token.
 */
function getFirebaseAdminAccessToken(array $serviceAccount): array {
    $clientEmail = trim((string) ($serviceAccount['client_email'] ?? ''));
    $privateKey = (string) ($serviceAccount['private_key'] ?? '');
    if ($clientEmail === '' || $privateKey === '') {
        return ['ok' => false, 'error' => 'Configuration Service Account incomplète.'];
    }
    if (!function_exists('openssl_sign')) {
        return ['ok' => false, 'error' => 'Extension PHP OpenSSL indisponible sur le serveur.'];
    }

    $now = time();
    $header = base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $claims = base64UrlEncode(json_encode([
        'iss' => $clientEmail,
        'scope' => 'https://www.googleapis.com/auth/identitytoolkit https://www.googleapis.com/auth/datastore https://www.googleapis.com/auth/cloud-platform',
        'aud' => 'https://oauth2.googleapis.com/token',
        'iat' => $now,
        'exp' => $now + 3600,
    ]));

    $signingInput = $header . '.' . $claims;
    $signature = '';
    $signed = @openssl_sign($signingInput, $signature, $privateKey, OPENSSL_ALGO_SHA256);
    if (!$signed || $signature === '') {
        return ['ok' => false, 'error' => 'Impossible de signer le jeton Service Account (clé invalide).'];
    }

    $jwt = $signingInput . '.' . base64UrlEncode($signature);
    $body = http_build_query([
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
        'assertion' => $jwt,
    ]);

    $resp = httpRequest(
        'POST',
        'https://oauth2.googleapis.com/token',
        ['Content-Type: application/x-www-form-urlencoded'],
        $body,
        15
    );
    if ($resp['error'] !== null || $resp['httpCode'] !== 200 || empty($resp['data']['access_token'])) {
        $oauthErr = $resp['data']['error_description'] ?? $resp['data']['error'] ?? ($resp['error'] ?? ('HTTP ' . $resp['httpCode']));
        return ['ok' => false, 'error' => 'Échec OAuth2 Service Account : ' . $oauthErr];
    }

    return [
        'ok' => true,
        'accessToken' => (string) $resp['data']['access_token'],
    ];
}

function firestoreDeleteDocument(string $projectId, string $collection, string $docId, string $accessToken): array {
    $url = 'https://firestore.googleapis.com/v1/projects/' . rawurlencode($projectId)
        . '/databases/(default)/documents/' . rawurlencode($collection) . '/' . rawurlencode($docId);
    $headers = [
        'Authorization: Bearer ' . $accessToken,
    ];
    return httpRequest('DELETE', $url, $headers, null, 10);
}
