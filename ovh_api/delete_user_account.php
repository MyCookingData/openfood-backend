<?php
/**
 * OpenFood - API Suppression Compte Utilisateur (Firebase Auth + Firestore)
 * Accès strictement réservé aux administrateurs Firebase authentifiés.
 */

require_once __DIR__ . '/_stripe_config.php';
require_once __DIR__ . '/_stripe_helpers.php';
require_once __DIR__ . '/_brevo_helpers.php';

sendCorsAndJsonHeaders();
handlePreflight();

function loadFirebaseServiceAccount(): ?array {
    $path = __DIR__ . '/_firebase_config.php';
    if (!file_exists($path)) {
        return null;
    }
    $data = require $path;
    if (!is_array($data)) {
        return null;
    }
    $email = trim((string) ($data['client_email'] ?? ''));
    $key = (string) ($data['private_key'] ?? '');
    if ($email === '' || $key === '') {
        return null;
    }
    return $data;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $sa = loadFirebaseServiceAccount();
    $saConfigured = $sa !== null;
    $opensslReady = false;
    if ($saConfigured && function_exists('openssl_sign') && function_exists('openssl_pkey_get_private')) {
        $pkey = @openssl_pkey_get_private((string) $sa['private_key']);
        if ($pkey !== false) {
            $opensslReady = true;
        }
    }

    sendJsonResponse(200, [
        'status' => 'online',
        'service' => 'OpenFood Firebase User Deletion API',
        'version' => '1.0',
        'serviceAccountConfigured' => $saConfigured,
        'opensslReady' => $opensslReady,
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    sendJsonResponse(405, ['success' => false, 'error' => 'Méthode non autorisée. Utilisez POST.']);
}

// 1. Verify Admin Firebase Auth Token
$auth = requireAdminAuth($firebaseWebApiKey, $firebaseProjectId);
$callerUid = $auth['uid'];

// 2. Parse & validate input
$input = readJsonOrPostInput();
$targetUid = isset($input['uid']) ? trim((string) $input['uid']) : '';
$email = isset($input['email']) ? trim((string) $input['email']) : '';

if ($targetUid === '' || !preg_match('/^[A-Za-z0-9_\-:]{1,128}$/', $targetUid)) {
    sendJsonResponse(400, ['success' => false, 'error' => 'Identifiant utilisateur (uid) invalide ou manquant.']);
}

// 3. Protect against self-deletion of the active admin
if ($targetUid === $callerUid) {
    sendJsonResponse(400, ['success' => false, 'error' => 'Impossible de supprimer votre propre compte administrateur actif.']);
}

// 4. Load Firebase Admin Service Account & obtain OAuth2 access token
$serviceAccount = loadFirebaseServiceAccount();
if ($serviceAccount === null) {
    sendJsonResponse(500, ['success' => false, 'error' => 'Configuration Firebase Admin (_firebase_config.php) absente sur le serveur.']);
}

$tokenResp = getFirebaseAdminAccessToken($serviceAccount);
if (empty($tokenResp['ok']) || empty($tokenResp['accessToken'])) {
    sendJsonResponse(500, [
        'success' => false,
        'error' => $tokenResp['error'] ?? 'Impossible d\'obtenir un jeton Firebase Admin.',
    ]);
}
$adminAccessToken = (string) $tokenResp['accessToken'];

// 5. Fallback: fetch email from Firestore if not supplied
if ($email === '') {
    $userDoc = firestoreGetDocument($firebaseProjectId, 'users', $targetUid, $adminAccessToken);
    if ($userDoc['httpCode'] === 200 && is_array($userDoc['data']['fields'] ?? null)) {
        $email = trim(fsStr($userDoc['data']['fields'], 'email'));
    }
}

$projectId = trim((string) ($serviceAccount['project_id'] ?? '')) ?: $firebaseProjectId;
$authHeaders = [
    'Authorization: Bearer ' . $adminAccessToken,
    'Content-Type: application/json',
];
$deleteEndpoint = 'https://identitytoolkit.googleapis.com/v1/projects/' . rawurlencode($projectId) . '/accounts:delete';
$lookupEndpoint = 'https://identitytoolkit.googleapis.com/v1/projects/' . rawurlencode($projectId) . '/accounts:lookup';

// 6. Delete user in Firebase Authentication (with USER_NOT_FOUND fallback lookup by email)
$authDeleted = false;
$authStatus = 'deleted';
$resolvedAuthUid = null;

$authDeleteResp = httpRequest('POST', $deleteEndpoint, $authHeaders, json_encode(['localId' => $targetUid]), 15);
if ($authDeleteResp['error'] !== null) {
    sendJsonResponse(500, ['success' => false, 'error' => 'Erreur réseau Firebase Auth : ' . $authDeleteResp['error']]);
}

$authHttp = $authDeleteResp['httpCode'];
if ($authHttp === 200) {
    $authDeleted = true;
    $authStatus = 'deleted';
} else {
    $errMessage = (string) ($authDeleteResp['data']['error']['message'] ?? '');
    if ($authHttp === 400 && stripos($errMessage, 'USER_NOT_FOUND') !== false) {
        if ($email !== '') {
            $lookupResp = httpRequest('POST', $lookupEndpoint, $authHeaders, json_encode(['email' => [$email]]), 15);
            if ($lookupResp['httpCode'] === 200 && !empty($lookupResp['data']['users'][0]['localId'])) {
                $foundLocalId = trim((string) $lookupResp['data']['users'][0]['localId']);
                if ($foundLocalId === $callerUid) {
                    sendJsonResponse(400, ['success' => false, 'error' => 'Impossible de supprimer votre propre compte administrateur actif.']);
                }
                if ($foundLocalId !== '') {
                    $deleteByEmailResp = httpRequest(
                        'POST',
                        $deleteEndpoint,
                        $authHeaders,
                        json_encode(['localId' => $foundLocalId]),
                        15
                    );
                    if ($deleteByEmailResp['httpCode'] === 200) {
                        $authDeleted = true;
                        $authStatus = 'deleted_by_email';
                        $resolvedAuthUid = $foundLocalId;
                    } else {
                        $subErr = (string) ($deleteByEmailResp['data']['error']['message'] ?? ('HTTP ' . $deleteByEmailResp['httpCode']));
                        sendJsonResponse(500, ['success' => false, 'error' => 'Échec suppression Firebase Auth (par e-mail) : ' . $subErr]);
                    }
                }
            } else {
                $authDeleted = false;
                $authStatus = 'already_missing';
            }
        } else {
            $authDeleted = false;
            $authStatus = 'already_missing';
        }
    } else {
        $friendlyErr = $errMessage !== '' ? $errMessage : ('HTTP ' . $authHttp);
        sendJsonResponse(500, ['success' => false, 'error' => 'Échec suppression Firebase Auth : ' . $friendlyErr]);
    }
}

// 7. Delete Firestore users/{uid} document (only after Firebase Auth succeeds or is already absent)
$fsResp = firestoreDeleteDocument($firebaseProjectId, 'users', $targetUid, $adminAccessToken);
$fsHttp = $fsResp['httpCode'];
if ($fsHttp !== 200 && $fsHttp !== 404) {
    $fsErr = $fsResp['data']['error']['message'] ?? ($fsResp['error'] ?? ('HTTP ' . $fsHttp));
    sendJsonResponse(500, [
        'success' => false,
        'error' => 'Compte supprimé de Firebase Auth, mais échec suppression Firestore : ' . $fsErr,
    ]);
}

if ($resolvedAuthUid !== null && $resolvedAuthUid !== $targetUid) {
    firestoreDeleteDocument($firebaseProjectId, 'users', $resolvedAuthUid, $adminAccessToken);
}

if ($email !== '') {
    brevoDeleteContactIfEnabled($email);
}

sendJsonResponse(200, [
    'success' => true,
    'uid' => $targetUid,
    'authDeleted' => $authDeleted,
    'authStatus' => $authStatus,
    'firestoreDeleted' => true,
]);
