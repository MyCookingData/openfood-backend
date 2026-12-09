<?php
/**
 * OpenFood - Notifications Push Admin vers les Livreurs (FCM HTTP v1).
 * Permet de demander une mise à jour de l'application, notifier une déconnexion,
 * réaffecter une livraison (avant/après récupération) ou envoyer un message.
 */

require_once __DIR__ . '/_stripe_config.php';
require_once __DIR__ . '/_stripe_helpers.php';

sendCorsAndJsonHeaders();
handlePreflight();

$ALLOWED_TYPES = [
    'app_update',
    'force_offline',
    'custom_message',
    'delivery_reassigned_away',
    'delivery_assigned',
    'delivery_available',
];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    sendJsonResponse(200, [
        'status' => 'online',
        'service' => 'OpenFood Driver Admin Push API (FCM v1)',
        'version' => '1.1',
        'types' => $ALLOWED_TYPES,
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    sendJsonResponse(405, ['success' => false, 'error' => 'Méthode non autorisée. Utilisez POST.']);
}

$firebaseConfigPath = __DIR__ . '/_firebase_config.php';
if (!is_file($firebaseConfigPath)) {
    sendJsonResponse(500, ['success' => false, 'error' => 'Configuration Firebase Admin absente.']);
}
$firebaseServiceAccount = require $firebaseConfigPath;
if (!is_array($firebaseServiceAccount)) {
    sendJsonResponse(500, ['success' => false, 'error' => 'Configuration Firebase Admin invalide.']);
}

$caller = requireAuthenticatedUser($firebaseWebApiKey);
$callerUid = $caller['uid'];

$input = readJsonOrPostInput();
$type = trim((string) ($input['type'] ?? 'app_update'));
$driverId = trim((string) ($input['driverId'] ?? ''));
$sendToAll = !empty($input['sendToAll']) && $input['sendToAll'] !== 'false';
$customMessage = trim((string) ($input['message'] ?? ''));
$latestVersion = trim((string) ($input['latestVersion'] ?? ''));
$orderId = trim((string) ($input['orderId'] ?? ''));
$afterPickup = !empty($input['afterPickup']) && $input['afterPickup'] !== 'false';
$onlyOnline = !empty($input['onlyOnline']) && $input['onlyOnline'] !== 'false';
$excludeDriverId = trim((string) ($input['excludeDriverId'] ?? ''));

if (!in_array($type, $ALLOWED_TYPES, true)) {
    sendJsonResponse(400, ['success' => false, 'error' => 'Type de notification livreur invalide.']);
}
if (!$sendToAll && !preg_match('/^[A-Za-z0-9_-]{4,128}$/', $driverId)) {
    sendJsonResponse(400, ['success' => false, 'error' => 'Identifiant livreur invalide.']);
}
if ($orderId !== '' && !preg_match('/^[A-Za-z0-9_-]{4,128}$/', $orderId)) {
    sendJsonResponse(400, ['success' => false, 'error' => 'Identifiant de commande invalide.']);
}
if ($type === 'custom_message' && $customMessage === '') {
    sendJsonResponse(400, ['success' => false, 'error' => 'Veuillez fournir un message à envoyer.']);
}

$adminTokenResp = getFirebaseAdminAccessToken($firebaseServiceAccount);
if (!$adminTokenResp['ok']) {
    sendJsonResponse(500, ['success' => false, 'error' => $adminTokenResp['error']]);
}
$adminToken = (string) $adminTokenResp['accessToken'];

// Vérification stricte rôle Admin
$callerDoc = firestoreGetDocument($firebaseProjectId, 'users', $callerUid, $adminToken);
$callerFields = is_array($callerDoc['data']['fields'] ?? null) ? $callerDoc['data']['fields'] : [];
$callerRole = strtolower(trim(fsStr($callerFields, 'role')));
if ($callerRole !== 'admin') {
    sendJsonResponse(403, ['success' => false, 'error' => 'Accès réservé aux administrateurs OpenFood.']);
}

$driverTokens = [];
$driverCount = 0;

if ($sendToAll) {
    $queryResp = firestoreRunQuery(
        $firebaseProjectId,
        [
            'from' => [['collectionId' => 'users']],
            'where' => [
                'fieldFilter' => [
                    'field' => ['fieldPath' => 'role'],
                    'op' => 'EQUAL',
                    'value' => ['stringValue' => 'livreur'],
                ],
            ],
            'limit' => 300,
        ],
        $adminToken
    );
    if ($queryResp['httpCode'] !== 200 || !is_array($queryResp['data'])) {
        sendJsonResponse(500, ['success' => false, 'error' => 'Impossible de lister les livreurs Firestore.']);
    }
    foreach ($queryResp['data'] as $row) {
        if (!is_array($row['document']['fields'] ?? null)) continue;
        $docName = (string) ($row['document']['name'] ?? '');
        $docId = $docName !== '' ? basename($docName) : '';
        if ($excludeDriverId !== '' && $docId === $excludeDriverId) {
            continue;
        }
        if ($onlyOnline && empty($row['document']['fields']['isOnline']['booleanValue'])) {
            continue;
        }
        $driverCount++;
        foreach (extractFcmTokensFromUserFields($row['document']['fields']) as $tok) {
            $driverTokens[$tok] = true;
        }
    }
} else {
    $driverDoc = firestoreGetDocument($firebaseProjectId, 'users', $driverId, $adminToken);
    if ($driverDoc['httpCode'] === 404 || !is_array($driverDoc['data']['fields'] ?? null)) {
        sendJsonResponse(404, ['success' => false, 'error' => 'Livreur introuvable.']);
    }
    $driverCount = 1;
    foreach (extractFcmTokensFromUserFields($driverDoc['data']['fields']) as $tok) {
        $driverTokens[$tok] = true;
    }
}

$title = '';
$body = '';
$dataPayload = [];

if ($type === 'app_update') {
    $title = 'Mise à jour OpenFood disponible 🚀';
    $versionNote = $latestVersion !== '' ? " (v{$latestVersion})" : '';
    $body = $customMessage !== ''
        ? $customMessage
        : "Une nouvelle version{$versionNote} de l'application OpenFood Livreur est disponible. Appuyez ici pour mettre à jour votre application.";
    $dataPayload = [
        'eventType' => 'app_update',
        'latestVersion' => $latestVersion,
        'playStoreUrl' => 'https://play.google.com/store/apps/details?id=openfood.app',
        'appStoreUrl' => 'https://apps.apple.com/app/openfood/id6737152431',
    ];
} elseif ($type === 'force_offline') {
    $title = 'Session livreur terminée';
    $body = $customMessage !== ''
        ? $customMessage
        : "Vous avez été passé hors ligne par l'administration OpenFood.";
    $dataPayload = [
        'eventType' => 'force_offline',
    ];
} elseif ($type === 'custom_message') {
    $title = "Message de l'équipe OpenFood";
    $body = $customMessage;
    $dataPayload = [
        'eventType' => 'admin_message',
    ];
} elseif ($type === 'delivery_reassigned_away') {
    $title = $afterPickup
        ? '⚠️ Livraison retirée (réaffectation)'
        : 'Livraison réaffectée 🔄';
    $body = $customMessage !== ''
        ? $customMessage
        : ($afterPickup
            ? "Votre livraison a été réaffectée par l'administration après prise en charge. Merci de contacter OpenFood immédiatement."
            : "Cette course a été réaffectée à un autre livreur par l'administration OpenFood.");
    $dataPayload = [
        'eventType' => 'delivery_reassigned_away',
        'orderId' => $orderId,
        'afterPickup' => $afterPickup ? 'true' : 'false',
    ];
} elseif ($type === 'delivery_assigned') {
    $title = 'Nouvelle livraison assignée 🛵';
    $body = $customMessage !== ''
        ? $customMessage
        : "Une course vient de vous être assignée par l'administration OpenFood.";
    $dataPayload = [
        'eventType' => 'delivery_assigned',
        'orderId' => $orderId,
        'afterPickup' => $afterPickup ? 'true' : 'false',
    ];
} elseif ($type === 'delivery_available') {
    $title = 'Course à reprendre disponible 🛵';
    $body = $customMessage !== ''
        ? $customMessage
        : "Une commande prête vient d'être remise en libre-service. Ouvrez l'app pour l'accepter.";
    $dataPayload = [
        'eventType' => 'delivery_available',
        'orderId' => $orderId,
    ];
}

$tokensList = array_keys($driverTokens);
$targetCount = count($tokensList);
$sentCount = 0;
$failedCount = 0;
$errors = [];

foreach ($tokensList as $tok) {
    $pushResp = fcmSendPushMessage(
        $firebaseProjectId,
        $adminToken,
        $tok,
        $title,
        $body,
        $dataPayload
    );
    if ($pushResp['ok']) {
        $sentCount++;
    } else {
        $failedCount++;
        if (count($errors) < 5) {
            $errors[] = $pushResp['error'] ?? 'Erreur FCM inconnue';
        }
    }
}

sendJsonResponse(200, [
    'success' => true,
    'type' => $type,
    'driverCount' => $driverCount,
    'targetCount' => $targetCount,
    'sentCount' => $sentCount,
    'failedCount' => $failedCount,
    'errors' => $errors,
]);
