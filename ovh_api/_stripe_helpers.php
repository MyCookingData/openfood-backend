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

function stripeGet(string $endpoint, string $stripeSecretKey, array $extraHeaders = []): array {
    $headers = array_merge([
        'Authorization: Bearer ' . $stripeSecretKey,
    ], $extraHeaders);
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
    $callerFields = $callerDoc['data']['fields'];
    $callerRole = strtolower(trim(fsStr($callerFields, 'role')));
    $callerIsAdminFlag = isset($callerFields['isAdmin']['booleanValue']) && $callerFields['isAdmin']['booleanValue'] === true;
    if ($callerRole !== 'admin' && $callerRole !== 'superadmin' && $callerRole !== '99' && !$callerIsAdminFlag) {
        sendJsonResponse(403, ['success' => false, 'error' => 'Action réservée aux administrateurs.']);
    }
    $callerIsActive = !isset($callerFields['isActive']['booleanValue']) || $callerFields['isActive']['booleanValue'] !== false;
    $callerStatus = strtolower(trim(fsStr($callerFields, 'status')));
    if (!$callerIsActive || $callerStatus === 'disabled' || $callerStatus === 'inactive') {
        sendJsonResponse(403, ['success' => false, 'error' => 'Ce compte administrateur est désactivé.']);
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
        'scope' => 'https://www.googleapis.com/auth/identitytoolkit https://www.googleapis.com/auth/datastore https://www.googleapis.com/auth/cloud-platform https://www.googleapis.com/auth/firebase.messaging',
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

function firestoreRunQuery(string $projectId, array $structuredQuery, string $accessToken): array {
    $url = 'https://firestore.googleapis.com/v1/projects/' . rawurlencode($projectId)
        . '/databases/(default)/documents:runQuery';
    $headers = [
        'Authorization: Bearer ' . $accessToken,
        'Content-Type: application/json',
    ];
    return httpRequest(
        'POST',
        $url,
        $headers,
        json_encode(['structuredQuery' => $structuredQuery], JSON_UNESCAPED_SLASHES),
        20
    );
}

/**
 * Resolves the effective fee-sharing rule for a restaurant, automatically falling back
 * to the configured standard/fallback rule if a time-limited subscription plan has expired.
 */
function resolveEffectiveRestaurantFeeRule(array $restoFields, ?int $nowTs = null): array {
    $now = $nowTs ?? time();
    $planId = trim(fsStr($restoFields, 'planId'));
    $planName = trim(fsStr($restoFields, 'planName'));
    $durationType = strtolower(trim(fsStr($restoFields, 'planDurationType')));
    $expiresRaw = fsTimestamp($restoFields, 'planExpiresAt');
    $planExpired = false;

    if ($durationType === 'until_date' && $expiresRaw !== '') {
        $expiresTs = strtotime($expiresRaw);
        if ($expiresTs !== false && $now > $expiresTs) {
            $planExpired = true;
        }
    }

    $modeKey = $planExpired ? 'planFallbackFeeShareMode' : 'feeShareMode';
    $percentKey = $planExpired ? 'planFallbackCommissionPercent' : 'platformCommissionPercent';
    $fixedKey = $planExpired ? 'planFallbackCommissionFixed' : 'platformCommissionFixed';
    $stripeModeKey = $planExpired ? 'planFallbackStripeFeeMode' : 'stripeFeeMode';
    $deliveryFeeKey = $planExpired ? 'planFallbackReceivesDeliveryFee' : 'restaurantReceivesDeliveryFee';

    $feeShareMode = 'commission';
    $rawMode = trim(fsStr($restoFields, $modeKey));
    if (in_array($rawMode, ['food_only', 'commission', 'full_total'], true)) {
        $feeShareMode = $rawMode;
    }

    $platformCommissionPercent = 22.0;
    $rawPercent = fsNum($restoFields, $percentKey);
    if ($rawPercent !== null && is_finite($rawPercent)) {
        $platformCommissionPercent = max(0.0, min(100.0, $rawPercent));
    }

    $platformCommissionFixed = 0.0;
    $rawFixed = fsNum($restoFields, $fixedKey);
    if ($rawFixed !== null && is_finite($rawFixed)) {
        $platformCommissionFixed = max(0.0, round($rawFixed, 2));
    }

    $stripeFeeMode = 'platform';
    $rawStripeFeeMode = trim(fsStr($restoFields, $stripeModeKey));
    if (in_array($rawStripeFeeMode, ['platform', 'split_50', 'restaurant'], true)) {
        $stripeFeeMode = $rawStripeFeeMode;
    }

    $restaurantReceivesDeliveryFee = fsBool($restoFields, $deliveryFeeKey);

    return [
        'feeShareMode' => $feeShareMode,
        'platformCommissionPercent' => $platformCommissionPercent,
        'platformCommissionFixed' => $platformCommissionFixed,
        'stripeFeeMode' => $stripeFeeMode,
        'restaurantReceivesDeliveryFee' => $restaurantReceivesDeliveryFee,
        'planId' => $planId,
        'planName' => $planName,
        'planDurationType' => $durationType !== '' ? $durationType : 'infinite',
        'planExpiresAt' => $expiresRaw,
        'planExpired' => $planExpired,
    ];
}

/**
 * Computes authoritative per-order payouts for Separate Charges and Transfers.
 * Restaurant gets products * (1 - commission) [- optional Stripe share] adjusted by promo funding.
 * Driver gets 100% of deliveryFee (0 if Click & Collect or restaurantReceivesDeliveryFee).
 */
function computeAuthoritativeOrderSplit(array $orderFields, array $restoFields = [], array $promoFields = []): array {
    $totalEur = max(0.0, round((float) (fsNum($orderFields, 'totalAmount') ?? 0.0), 2));
    $totalCents = (int) round($totalEur * 100);

    $rawItems = isset($orderFields['items']) && is_array($orderFields['items'])
        ? fsDecodeValue($orderFields['items'])
        : [];
    $itemsSubtotalTTC = 0.0;
    if (is_array($rawItems)) {
        foreach ($rawItems as $item) {
            if (!is_array($item)) continue;
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $vatRate = (isset($item['vatRate']) && is_numeric($item['vatRate'])) ? max(0.0, (float) $item['vatRate']) : 2.1;
            if (isset($item['price']) && is_numeric($item['price'])) {
                $unitTTC = max(0.0, (float) $item['price']);
            } elseif (isset($item['priceHT']) && is_numeric($item['priceHT'])) {
                $unitTTC = max(0.0, (float) $item['priceHT']) * (1.0 + $vatRate / 100.0);
            } else {
                $unitTTC = 0.0;
            }
            $itemsSubtotalTTC += ($unitTTC * $qty);
        }
    }
    $itemsSubtotalTTC = round($itemsSubtotalTTC, 2);

    if ($itemsSubtotalTTC <= 0.0) {
        $subtotalField = fsNum($orderFields, 'subtotalAmount');
        if ($subtotalField !== null && $subtotalField > 0.0) {
            $itemsSubtotalTTC = round($subtotalField, 2);
        }
    }

    $deliveryFeeField = fsNum($orderFields, 'deliveryFee');
    $managementFee = max(0.0, round((float) (fsNum($orderFields, 'managementFee') ?? 0.0), 2));
    $smallOrderFee = max(0.0, round((float) (fsNum($orderFields, 'smallOrderFee') ?? 0.0), 2));
    $discountAmount = max(0.0, round((float) (fsNum($orderFields, 'discountAmount') ?? 0.0), 2));

    $promoTarget = trim(fsStr($promoFields, 'discountTarget'));
    if ($promoTarget === '') {
        $promoTarget = trim(fsStr($orderFields, 'promoTarget'));
    }
    $promoFundedBy = trim(fsStr($promoFields, 'fundedBy'));
    if ($promoFundedBy === '') {
        $promoFundedBy = trim(fsStr($orderFields, 'promoFundedBy'));
    }
    $isDeliveryPromo = ($promoTarget === 'delivery_fee');
    if ($isDeliveryPromo) {
        $promoFundedBy = 'openfood';
    } elseif (!in_array($promoFundedBy, ['openfood', 'shared', 'restaurant'], true)) {
        $promoFundedBy = 'shared';
    }

    if ($itemsSubtotalTTC <= 0.0 && $totalEur > 0.0) {
        $inferredNet = max(0.0, round($totalEur - max(0.0, $deliveryFeeField ?? 0.0) - $managementFee - $smallOrderFee, 2));
        $itemsSubtotalTTC = $isDeliveryPromo ? $inferredNet : round($inferredNet + $discountAmount, 2);
    }

    $foodNetDiscount = $isDeliveryPromo ? 0.0 : min($itemsSubtotalTTC, $discountAmount);
    $foodNetAmount = max(0.0, round($itemsSubtotalTTC - $foodNetDiscount, 2));
    $foodAmount = ($promoFundedBy === 'openfood')
        ? $foodNetAmount
        : max(0.0, min($totalEur, $foodNetAmount));

    $effectiveRule = resolveEffectiveRestaurantFeeRule($restoFields);
    $feeShareMode = $effectiveRule['feeShareMode'];
    $platformCommissionPercent = $effectiveRule['platformCommissionPercent'];
    $platformCommissionFixed = $effectiveRule['platformCommissionFixed'];
    $stripeFeeMode = $effectiveRule['stripeFeeMode'];
    $restaurantReceivesDeliveryFee = $effectiveRule['restaurantReceivesDeliveryFee'];

    $deliveryAddress = trim(fsStr($orderFields, 'deliveryAddress'));
    $isClickAndCollect = ($deliveryAddress === '' || mb_strtolower($deliveryAddress) === 'à emporter');
    $driverId = trim(fsStr($orderFields, 'driverId') ?: fsStr($orderFields, 'livreurId'));

    $effectiveDeliveryFee = ($deliveryFeeField !== null) ? max(0.0, round($deliveryFeeField, 2)) : 0.0;

    $estimatedStripeFee = $totalEur > 0 ? min($totalEur, round(($totalEur * 0.015) + 0.25, 2)) : 0.0;
    if ($stripeFeeMode === 'split_50') {
        $restaurantStripeFee = round($estimatedStripeFee * 0.5, 2);
    } elseif ($stripeFeeMode === 'restaurant') {
        $restaurantStripeFee = $estimatedStripeFee;
    } else {
        $restaurantStripeFee = 0.0;
    }

    $deliveryToRestaurant = $restaurantReceivesDeliveryFee ? $effectiveDeliveryFee : 0.0;
    if ($feeShareMode === 'full_total') {
        $commissionEur = 0.0;
        $baseRestaurant = $totalEur;
    } elseif ($promoFundedBy === 'openfood' && $discountAmount > 0.0) {
        $commissionEur = ($feeShareMode === 'commission')
            ? round(($itemsSubtotalTTC * ($platformCommissionPercent / 100.0)) + $platformCommissionFixed, 2)
            : 0.0;
        $baseRestaurant = max(0.0, $itemsSubtotalTTC - $commissionEur) + $deliveryToRestaurant;
    } elseif ($promoFundedBy === 'restaurant' && $discountAmount > 0.0) {
        $commissionEur = ($feeShareMode === 'commission')
            ? round(($itemsSubtotalTTC * ($platformCommissionPercent / 100.0)) + $platformCommissionFixed, 2)
            : 0.0;
        $baseRestaurant = max(0.0, $itemsSubtotalTTC - $commissionEur - $discountAmount) + $deliveryToRestaurant;
    } else {
        $commissionEur = ($feeShareMode === 'commission')
            ? round(($foodAmount * ($platformCommissionPercent / 100.0)) + $platformCommissionFixed, 2)
            : 0.0;
        $baseRestaurant = max(0.0, $foodAmount - $commissionEur) + $deliveryToRestaurant;
    }

    if ($promoFundedBy === 'openfood') {
        $restaurantEur = max(0.0, round($baseRestaurant - $restaurantStripeFee, 2));
        $restaurantCents = max(0, (int) round($restaurantEur * 100));
    } else {
        $restaurantEur = max(0.0, min($totalEur, round($baseRestaurant - $restaurantStripeFee, 2)));
        $restaurantCents = max(0, min($totalCents, (int) round($restaurantEur * 100)));
    }

    if ($isClickAndCollect || $restaurantReceivesDeliveryFee || $driverId === '') {
        $driverEur = 0.0;
    } elseif ($deliveryFeeField !== null) {
        $driverEur = round(max(0.0, $deliveryFeeField), 2);
    } else {
        $driverEur = 2.50;
    }
    $driverCents = max(0, (int) round($driverEur * 100));

    $platformGrossCents = $totalCents - $restaurantCents - $driverCents;
    if ($promoFundedBy !== 'openfood') {
        $platformGrossCents = max(0, $platformGrossCents);
    }
    $platformGrossEur = round($platformGrossCents / 100.0, 2);
    $requiresPlatformBalanceFunding = (($restaurantCents + $driverCents) > $totalCents);

    return [
        'totalEur' => $totalEur,
        'totalCents' => $totalCents,
        'foodGrossAmountEur' => $itemsSubtotalTTC,
        'foodAmountEur' => $foodAmount,
        'foodAmountCents' => (int) round($foodAmount * 100),
        'restaurantEur' => round($restaurantCents / 100.0, 2),
        'restaurantCents' => $restaurantCents,
        'driverEur' => round($driverCents / 100.0, 2),
        'driverCents' => $driverCents,
        'platformGrossEur' => $platformGrossEur,
        'platformGrossCents' => $platformGrossCents,
        'commissionCents' => (int) round($commissionEur * 100),
        'restaurantStripeFeeCents' => (int) round($restaurantStripeFee * 100),
        'feeShareMode' => $feeShareMode,
        'platformCommissionPercent' => $platformCommissionPercent,
        'stripeFeeMode' => $stripeFeeMode,
        'planId' => $effectiveRule['planId'],
        'planName' => $effectiveRule['planName'],
        'planExpired' => $effectiveRule['planExpired'],
        'isClickAndCollect' => $isClickAndCollect,
        'promoFundedBy' => $promoFundedBy,
        'promoTarget' => $promoTarget,
        'discountCents' => (int) round($discountAmount * 100),
        'requiresPlatformBalanceFunding' => $requiresPlatformBalanceFunding,
    ];
}

function stripeGetPaymentIntentChargeInfo(string $paymentIntentId, string $stripeSecretKey): array {
    $url = 'https://api.stripe.com/v1/payment_intents/' . rawurlencode($paymentIntentId) . '?expand[]=latest_charge';
    $resp = stripeGet($url, $stripeSecretKey);
    if ($resp['error'] !== null || $resp['httpCode'] < 200 || $resp['httpCode'] >= 300 || !is_array($resp['data'])) {
        $msg = $resp['data']['error']['message'] ?? ($resp['error'] ?? ('HTTP ' . $resp['httpCode']));
        return ['ok' => false, 'error' => $msg];
    }

    $pi = $resp['data'];
    $latestCharge = is_array($pi['latest_charge'] ?? null) ? $pi['latest_charge'] : [];
    $chargeId = '';
    if (!empty($latestCharge['id'])) {
        $chargeId = (string) $latestCharge['id'];
    } elseif (is_string($pi['latest_charge'] ?? null)) {
        $chargeId = (string) $pi['latest_charge'];
    }

    $transferDataDest = is_array($pi['transfer_data'] ?? null) ? trim((string) ($pi['transfer_data']['destination'] ?? '')) : '';

    return [
        'ok' => true,
        'status' => (string) ($pi['status'] ?? ''),
        'hasLegacyTransferData' => ($transferDataDest !== ''),
        'transferGroup' => (string) ($pi['transfer_group'] ?? ''),
        'chargeId' => $chargeId,
        'amountReceived' => (int) ($pi['amount_received'] ?? 0),
        'amountRefunded' => (int) ($latestCharge['amount_refunded'] ?? 0),
        'disputed' => !empty($latestCharge['disputed']),
    ];
}

/**
 * Extracts unique non-empty FCM registration tokens from a Firestore users/{uid} fields map.
 */
function extractFcmTokensFromUserFields(array $userFields): array {
    $tokens = [];
    $primary = trim(fsStr($userFields, 'fcmToken'));
    if ($primary !== '') {
        $tokens[$primary] = true;
    }
    if (isset($userFields['fcmTokens']) && is_array($userFields['fcmTokens'])) {
        $decoded = fsDecodeValue($userFields['fcmTokens']);
        if (is_array($decoded)) {
            foreach ($decoded as $item) {
                if (is_string($item)) {
                    $clean = trim($item);
                    if ($clean !== '') {
                        $tokens[$clean] = true;
                    }
                }
            }
        }
    }
    return array_keys($tokens);
}

/**
 * Sends a high-priority FCM HTTP v1 push notification to a single device token.
 */
function fcmSendPushMessage(
    string $projectId,
    string $accessToken,
    string $fcmToken,
    string $title,
    string $body,
    array $data = []
): array {
    $cleanToken = trim($fcmToken);
    if ($cleanToken === '') {
        return ['ok' => false, 'httpCode' => 400, 'error' => 'Token FCM vide.'];
    }

    $stringData = [];
    foreach ($data as $k => $v) {
        $key = trim((string) $k);
        if ($key === '') continue;
        $stringData[$key] = (string) $v;
    }
    if (!isset($stringData['click_action'])) {
        $stringData['click_action'] = 'FLUTTER_NOTIFICATION_CLICK';
    }

    $payload = [
        'message' => [
            'token' => $cleanToken,
            'notification' => [
                'title' => $title,
                'body' => $body,
            ],
            'data' => empty($stringData) ? new stdClass() : $stringData,
            'android' => [
                'priority' => 'HIGH',
                'notification' => [
                    'channel_id' => 'openfood_channel',
                    'sound' => 'default',
                    'click_action' => 'FLUTTER_NOTIFICATION_CLICK',
                ],
            ],
            'apns' => [
                'headers' => [
                    'apns-priority' => '10',
                    'apns-push-type' => 'alert',
                ],
                'payload' => [
                    'aps' => [
                        'alert' => [
                            'title' => $title,
                            'body' => $body,
                        ],
                        'sound' => 'default',
                        'badge' => 1,
                        'content-available' => 1,
                    ],
                ],
            ],
        ],
    ];

    $url = 'https://fcm.googleapis.com/v1/projects/' . rawurlencode($projectId) . '/messages:send';
    $headers = [
        'Authorization: Bearer ' . $accessToken,
        'Content-Type: application/json',
    ];
    $resp = httpRequest(
        'POST',
        $url,
        $headers,
        json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        12
    );

    if ($resp['error'] !== null || $resp['httpCode'] < 200 || $resp['httpCode'] >= 300) {
        $errMsg = $resp['data']['error']['message'] ?? ($resp['error'] ?? ('HTTP ' . $resp['httpCode']));
        return [
            'ok' => false,
            'httpCode' => (int) ($resp['httpCode'] ?? 0),
            'error' => (string) $errMsg,
        ];
    }

    return [
        'ok' => true,
        'httpCode' => (int) $resp['httpCode'],
        'messageName' => (string) ($resp['data']['name'] ?? ''),
    ];
}

/**
 * Ensures a connected restaurant Express account has manual bank payouts so J+0 escrowed funds
 * are never automatically swept to the restaurant's IBAN before the J+5 release window.
 */
function ensureRestaurantManualPayoutSchedule(string $accountId, string $stripeSecretKey): array {
    if (!preg_match('/^acct_[A-Za-z0-9]+$/', $accountId)) {
        return ['ok' => false, 'error' => 'ID de compte Stripe invalide (acct_... attendu).'];
    }

    $resp = stripePost(
        'https://api.stripe.com/v1/accounts/' . rawurlencode($accountId),
        $stripeSecretKey,
        ['settings[payouts][schedule][interval]' => 'manual']
    );
    if ($resp['error'] === null && $resp['httpCode'] >= 200 && $resp['httpCode'] < 300) {
        return ['ok' => true, 'method' => 'accounts_v1'];
    }

    $firstErr = (string) ($resp['data']['error']['message'] ?? ($resp['error'] ?? ('HTTP ' . $resp['httpCode'])));

    // Fallback: Balance Settings API (Stripe-Account header)
    $fbResp = stripePost(
        'https://api.stripe.com/v1/balance_settings',
        $stripeSecretKey,
        ['payments[payouts][schedule][interval]' => 'manual'],
        ['Stripe-Account: ' . $accountId]
    );
    if ($fbResp['error'] === null && $fbResp['httpCode'] >= 200 && $fbResp['httpCode'] < 300) {
        return ['ok' => true, 'method' => 'balance_settings'];
    }

    $fbErr = (string) ($fbResp['data']['error']['message'] ?? ($fbResp['error'] ?? ('HTTP ' . $fbResp['httpCode'])));
    return [
        'ok' => false,
        'error' => "accounts_v1: {$firstErr} | balance_settings: {$fbErr}",
    ];
}

/**
 * Fetches available and pending EUR balances for a Stripe Connect Express account.
 */
function getConnectedAccountAvailableEurCents(string $accountId, string $stripeSecretKey): array {
    if (!preg_match('/^acct_[A-Za-z0-9]+$/', $accountId)) {
        return ['ok' => false, 'error' => 'ID de compte Stripe invalide.', 'availableCents' => 0, 'pendingCents' => 0];
    }

    $resp = stripeGet(
        'https://api.stripe.com/v1/balance',
        $stripeSecretKey,
        ['Stripe-Account: ' . $accountId]
    );
    if ($resp['error'] !== null || $resp['httpCode'] < 200 || $resp['httpCode'] >= 300 || !is_array($resp['data'])) {
        $msg = (string) ($resp['data']['error']['message'] ?? ($resp['error'] ?? ('HTTP ' . $resp['httpCode'])));
        return ['ok' => false, 'error' => $msg, 'availableCents' => 0, 'pendingCents' => 0];
    }

    $availableCents = 0;
    foreach (($resp['data']['available'] ?? []) as $entry) {
        if (is_array($entry) && strtolower((string) ($entry['currency'] ?? '')) === 'eur') {
            $availableCents += (int) ($entry['amount'] ?? 0);
        }
    }
    $pendingCents = 0;
    foreach (($resp['data']['pending'] ?? []) as $entry) {
        if (is_array($entry) && strtolower((string) ($entry['currency'] ?? '')) === 'eur') {
            $pendingCents += (int) ($entry['amount'] ?? 0);
        }
    }

    return [
        'ok' => true,
        'availableCents' => $availableCents,
        'pendingCents' => $pendingCents,
    ];
}

/**
 * Executes the idempotent J+0 escrow transfer of the restaurant's net share into its
 * manual-payout Stripe Connect Express wallet (funds remain held until J+5 payout release).
 */
function executeRestaurantEscrowTransferForOrder(
    string $orderId,
    array $orderFields,
    array $restoFields,
    array $promoFields,
    array $piInfo,
    string $stripeSecretKey,
    string $firebaseProjectId,
    string $adminToken,
    string $triggeredBy,
    bool $scheduleAlreadyVerified = false
): array {
    $split = computeAuthoritativeOrderSplit($orderFields, $restoFields, $promoFields);
    $existingRestoPaid = fsBool($orderFields, 'restaurantPaid');
    $existingTransferId = trim(fsStr($orderFields, 'restaurantStripeTransferId'));

    if ($existingRestoPaid || $existingTransferId !== '') {
        return [
            'ok' => true,
            'skipped' => true,
            'reason' => 'already_transferred',
            'transferId' => $existingTransferId !== '' ? $existingTransferId : null,
            'amountEur' => $split['restaurantEur'],
        ];
    }

    if (fsBool($orderFields, 'payoutHold')) {
        return [
            'ok' => true,
            'skipped' => true,
            'status' => 'on_hold',
            'reason' => trim(fsStr($orderFields, 'payoutHoldReason')),
            'amountEur' => $split['restaurantEur'],
        ];
    }

    if ($split['restaurantCents'] <= 0) {
        return [
            'ok' => true,
            'skipped' => true,
            'reason' => 'zero_amount',
            'amountEur' => 0.0,
        ];
    }

    $restoId = trim(fsStr($orderFields, 'restaurantId'));
    $restoStripeId = trim(fsStr($restoFields, 'stripeAccountId'));
    if (!preg_match('/^acct_[A-Za-z0-9]+$/', $restoStripeId)) {
        firestorePatchFields(
            $firebaseProjectId,
            'orders',
            $orderId,
            $adminToken,
            [
                'restaurantAmount' => ['doubleValue' => floatval($split['restaurantEur'])],
                'restaurantTransferStatus' => ['stringValue' => 'pending_account'],
            ],
            ['restaurantAmount', 'restaurantTransferStatus']
        );
        return [
            'ok' => false,
            'skipped' => true,
            'status' => 'pending_account',
            'error' => 'Compte Stripe Connect restaurant manquant.',
            'amountEur' => $split['restaurantEur'],
        ];
    }

    if (!empty($piInfo['hasLegacyTransferData'])) {
        firestorePatchFields(
            $firebaseProjectId,
            'orders',
            $orderId,
            $adminToken,
            [
                'restaurantPaid' => ['booleanValue' => true],
                'restaurantTransferStatus' => ['stringValue' => 'legacy_destination_charge'],
            ],
            ['restaurantPaid', 'restaurantTransferStatus']
        );
        return [
            'ok' => true,
            'skipped' => true,
            'status' => 'legacy_destination_charge',
            'amountEur' => $split['restaurantEur'],
        ];
    }

    $piStatus = (string) ($piInfo['status'] ?? '');
    if ($piStatus !== 'succeeded') {
        return [
            'ok' => false,
            'skipped' => true,
            'status' => 'payment_not_succeeded',
            'stripeStatus' => $piStatus,
            'amountEur' => $split['restaurantEur'],
        ];
    }

    if (((int) ($piInfo['amountRefunded'] ?? 0)) > 0 || !empty($piInfo['disputed'])) {
        firestorePatchFields(
            $firebaseProjectId,
            'orders',
            $orderId,
            $adminToken,
            ['restaurantTransferStatus' => ['stringValue' => 'blocked_refund_or_dispute']],
            ['restaurantTransferStatus']
        );
        return [
            'ok' => false,
            'skipped' => true,
            'status' => 'blocked_refund_or_dispute',
            'amountEur' => $split['restaurantEur'],
        ];
    }

    $scheduleMethod = 'cached';
    if (!$scheduleAlreadyVerified) {
        $schedResp = ensureRestaurantManualPayoutSchedule($restoStripeId, $stripeSecretKey);
        if (!$schedResp['ok']) {
            $attemptIso = gmdate('Y-m-d\TH:i:s\Z');
            $errMsg = 'Mode manuel non activé sur le compte restaurant : ' . (string) ($schedResp['error'] ?? 'erreur inconnue');
            firestorePatchFields(
                $firebaseProjectId,
                'orders',
                $orderId,
                $adminToken,
                [
                    'restaurantAmount' => ['doubleValue' => floatval($split['restaurantEur'])],
                    'restaurantTransferStatus' => ['stringValue' => 'failed'],
                    'restaurantTransferError' => ['stringValue' => mb_substr($errMsg, 0, 500)],
                    'restaurantTransferLastAttemptAt' => ['timestampValue' => $attemptIso],
                ],
                ['restaurantAmount', 'restaurantTransferStatus', 'restaurantTransferError', 'restaurantTransferLastAttemptAt']
            );
            return [
                'ok' => false,
                'status' => 'failed',
                'error' => $errMsg,
                'amountEur' => $split['restaurantEur'],
            ];
        }
        $scheduleMethod = (string) ($schedResp['method'] ?? 'accounts_v1');
    }

    $cleanAlnum = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $orderId));
    $shortId = strlen($cleanAlnum) >= 8 ? substr($cleanAlnum, 0, 8) : strtoupper($orderId);

    $transferFields = [
        'amount' => $split['restaurantCents'],
        'currency' => 'eur',
        'destination' => $restoStripeId,
        'transfer_group' => ((string) ($piInfo['transferGroup'] ?? '')) !== '' ? (string) $piInfo['transferGroup'] : ('order_' . $orderId),
        'description' => 'OpenFood - Séquestre restaurant commande #' . $shortId . ' (J+0 → J+5)',
        'metadata[orderId]' => $orderId,
        'metadata[restaurantId]' => $restoId,
        'metadata[transferType]' => 'restaurant_j0_escrow',
        'metadata[foodAmountCents]' => (string) $split['foodAmountCents'],
        'metadata[commissionCents]' => (string) $split['commissionCents'],
        'metadata[promoFundedBy]' => $split['promoFundedBy'],
        'metadata[triggeredBy]' => $triggeredBy,
    ];
    $chargeId = (string) ($piInfo['chargeId'] ?? '');
    $useSourceTx = ($chargeId !== '' && empty($split['requiresPlatformBalanceFunding']));
    if ($useSourceTx) {
        $transferFields['source_transaction'] = $chargeId;
    }
    $idempotencySuffix = $useSourceTx ? '_src' : '_bal';
    $idempotencyKey = 'order_restaurant_transfer_' . $orderId . '_' . $split['restaurantCents'] . $idempotencySuffix;

    $stripeResp = stripePost(
        'https://api.stripe.com/v1/transfers',
        $stripeSecretKey,
        $transferFields,
        ['Idempotency-Key: ' . $idempotencyKey]
    );

    $respData = $stripeResp['data'] ?? [];
    if ($useSourceTx && ($stripeResp['error'] !== null || $stripeResp['httpCode'] < 200 || $stripeResp['httpCode'] >= 300 || empty($respData['id']))) {
        $firstErrMsg = (string) ($respData['error']['message'] ?? ($stripeResp['error'] ?? ''));
        $isDestOrCapabilityErr = (stripos($firstErrMsg, 'destination') !== false || stripos($firstErrMsg, 'capabilities') !== false || stripos($firstErrMsg, 'capability') !== false);
        if (!$isDestOrCapabilityErr) {
            unset($transferFields['source_transaction']);
            $fallbackKey = 'order_restaurant_transfer_' . $orderId . '_' . $split['restaurantCents'] . '_bal';
            $stripeResp = stripePost(
                'https://api.stripe.com/v1/transfers',
                $stripeSecretKey,
                $transferFields,
                ['Idempotency-Key: ' . $fallbackKey]
            );
            $respData = $stripeResp['data'] ?? [];
        }
    }

    if ($stripeResp['error'] !== null || $stripeResp['httpCode'] < 200 || $stripeResp['httpCode'] >= 300 || empty($respData['id'])) {
        $attemptIso = gmdate('Y-m-d\TH:i:s\Z');
        $errMsg = (string) ($respData['error']['message'] ?? ($stripeResp['error'] ?? ('HTTP ' . $stripeResp['httpCode'])));
        firestorePatchFields(
            $firebaseProjectId,
            'orders',
            $orderId,
            $adminToken,
            [
                'restaurantAmount' => ['doubleValue' => floatval($split['restaurantEur'])],
                'restaurantTransferStatus' => ['stringValue' => 'failed'],
                'restaurantTransferError' => ['stringValue' => mb_substr($errMsg, 0, 500)],
                'restaurantTransferLastAttemptAt' => ['timestampValue' => $attemptIso],
            ],
            ['restaurantAmount', 'restaurantTransferStatus', 'restaurantTransferError', 'restaurantTransferLastAttemptAt']
        );
        return [
            'ok' => false,
            'status' => 'failed',
            'error' => $errMsg,
            'amountEur' => $split['restaurantEur'],
        ];
    }

    $transferId = (string) $respData['id'];
    $nowIso = gmdate('Y-m-d\TH:i:s\Z');
    firestorePatchFields(
        $firebaseProjectId,
        'orders',
        $orderId,
        $adminToken,
        [
            'restaurantPaid' => ['booleanValue' => false],
            'restaurantTransferredAt' => ['timestampValue' => $nowIso],
            'restaurantAmount' => ['doubleValue' => floatval($split['restaurantEur'])],
            'platformShareAmount' => ['doubleValue' => floatval($split['platformGrossEur'])],
            'feeShareMode' => ['stringValue' => $split['feeShareMode']],
            'restaurantStripeTransferId' => ['stringValue' => $transferId],
            'restaurantTransferStatus' => ['stringValue' => 'transferred_escrow'],
            'restaurantTransferError' => ['stringValue' => ''],
            'restaurantTransferLastAttemptAt' => ['timestampValue' => $nowIso],
            'stripeConnectMode' => ['stringValue' => 'separate_charges_and_transfers'],
        ],
        [
            'restaurantPaid',
            'restaurantTransferredAt',
            'restaurantAmount',
            'platformShareAmount',
            'feeShareMode',
            'restaurantStripeTransferId',
            'restaurantTransferStatus',
            'restaurantTransferError',
            'restaurantTransferLastAttemptAt',
            'stripeConnectMode',
        ]
    );

    return [
        'ok' => true,
        'transferred' => true,
        'status' => 'transferred_escrow',
        'transferId' => $transferId,
        'destination' => $restoStripeId,
        'amountEur' => $split['restaurantEur'],
        'amountCents' => $split['restaurantCents'],
        'manualScheduleMethod' => $scheduleMethod,
    ];
}
