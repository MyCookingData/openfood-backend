<?php
/**
 * OpenFood - API Événements Client & Avis Post-Livraison (Brevo v3 /v3/events).
 * - app_opened : trace l'ouverture de l'app (platform + session_id).
 * - submit_review : enregistre la note 1-5 étoiles (commande/restaurant + livreur),
 *   met à jour les moyennes côté serveur et émet l'événement Brevo `review_submitted`.
 */

require_once __DIR__ . '/_stripe_config.php';
require_once __DIR__ . '/_stripe_helpers.php';
require_once __DIR__ . '/_brevo_helpers.php';

sendCorsAndJsonHeaders();
handlePreflight();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    sendJsonResponse(200, [
        'status' => 'online',
        'service' => 'OpenFood Brevo Client Events & Reviews API',
        'version' => '1.0',
        'actions' => ['app_opened', 'submit_review'],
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
$callerEmail = strtolower(str_replace(["\r", "\n"], '', trim((string) ($caller['email'] ?? ''))));

$adminTokenResp = getFirebaseAdminAccessToken($firebaseServiceAccount);
if (empty($adminTokenResp['ok']) || empty($adminTokenResp['accessToken'])) {
    sendJsonResponse(500, ['success' => false, 'error' => (string) ($adminTokenResp['error'] ?? 'Erreur OAuth2 Firebase Admin.')]);
}
$adminToken = (string) $adminTokenResp['accessToken'];

$input = readJsonOrPostInput();
$action = trim((string) ($input['action'] ?? ''));

if ($action === 'app_opened') {
    $rawPlatform = trim((string) ($input['platform'] ?? 'Mobile'));
    $platform = in_array($rawPlatform, ['iOS', 'Android', 'Web'], true) ? $rawPlatform : 'Mobile';
    $sessionId = mb_substr(trim((string) ($input['sessionId'] ?? '')), 0, 80);

    $resolvedEmail = $callerEmail;
    if ($resolvedEmail === '' || !filter_var($resolvedEmail, FILTER_VALIDATE_EMAIL)) {
        $uDoc = firestoreGetDocument($firebaseProjectId, 'users', $callerUid, $adminToken);
        if ($uDoc['httpCode'] === 200 && is_array($uDoc['data']['fields'] ?? null)) {
            $resolvedEmail = strtolower(str_replace(["\r", "\n"], '', trim(fsStr($uDoc['data']['fields'], 'email'))));
        }
    }

    // Best-effort update of lastAppOpenedAt on Firestore user doc
    firestorePatchFields(
        $firebaseProjectId,
        'users',
        $callerUid,
        $adminToken,
        [
            'lastAppOpenedAt' => ['timestampValue' => gmdate('Y-m-d\TH:i:s\Z')],
            'lastPlatform' => ['stringValue' => $platform],
        ],
        ['lastAppOpenedAt', 'lastPlatform']
    );

    $tracked = false;
    if ($resolvedEmail !== '' && filter_var($resolvedEmail, FILTER_VALIDATE_EMAIL)) {
        $ev = brevoTrackEvent($resolvedEmail, 'app_opened', [
            'platform' => $platform,
            'session_id' => $sessionId,
            'uid' => $callerUid,
        ]);
        $tracked = !empty($ev['ok']);
    }

    sendJsonResponse(200, [
        'success' => true,
        'tracked' => $tracked,
        'platform' => $platform,
    ]);
}

if ($action === 'submit_review') {
    $orderId = trim((string) ($input['orderId'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9_-]{4,128}$/', $orderId)) {
        sendJsonResponse(400, ['success' => false, 'error' => 'Identifiant de commande invalide.']);
    }

    $rating = isset($input['rating']) && is_numeric($input['rating']) ? (int) $input['rating'] : 0;
    if ($rating < 1 || $rating > 5) {
        sendJsonResponse(400, ['success' => false, 'error' => 'La note doit être comprise entre 1 et 5 étoiles.']);
    }

    $rawDriverRating = isset($input['driverRating']) && is_numeric($input['driverRating'])
        ? (int) $input['driverRating']
        : null;
    if ($rawDriverRating !== null && ($rawDriverRating < 1 || $rawDriverRating > 5)) {
        $rawDriverRating = null;
    }

    $comment = mb_substr(trim((string) ($input['comment'] ?? '')), 0, 500);

    $orderResp = firestoreGetDocument($firebaseProjectId, 'orders', $orderId, $adminToken);
    if ($orderResp['httpCode'] === 404 || !is_array($orderResp['data']['fields'] ?? null)) {
        sendJsonResponse(404, ['success' => false, 'error' => 'Commande introuvable.']);
    }
    if ($orderResp['httpCode'] !== 200) {
        sendJsonResponse(500, ['success' => false, 'error' => 'Impossible de lire la commande.']);
    }

    $orderFields = $orderResp['data']['fields'];
    $orderUserId = trim(fsStr($orderFields, 'userId'));
    $orderStatus = (int) (fsNum($orderFields, 'status') ?? 0);
    $restaurantId = trim(fsStr($orderFields, 'restaurantId'));
    $restaurantName = trim(fsStr($orderFields, 'restaurantName'));
    $driverId = trim(fsStr($orderFields, 'driverId') ?: fsStr($orderFields, 'livreurId'));

    $callerDoc = firestoreGetDocument($firebaseProjectId, 'users', $callerUid, $adminToken);
    $callerRole = is_array($callerDoc['data']['fields'] ?? null)
        ? strtolower(trim(fsStr($callerDoc['data']['fields'], 'role')))
        : '';
    $isAdmin = ($callerRole === 'admin');

    if (!$isAdmin && ($orderUserId === '' || $callerUid !== $orderUserId)) {
        sendJsonResponse(403, ['success' => false, 'error' => 'Vous ne pouvez noter que vos propres commandes.']);
    }
    if ($orderStatus !== 3) {
        sendJsonResponse(409, ['success' => false, 'error' => 'Vous pourrez noter cette commande une fois livrée.']);
    }

    $prevClientRating = fsNum($orderFields, 'clientRating');
    $prevDriverRating = fsNum($orderFields, 'driverRating');
    $effectiveDriverRating = ($driverId !== '') ? ($rawDriverRating ?? $rating) : null;
    $nowIso = gmdate('Y-m-d\TH:i:s\Z');

    // 1. Update order document with rating
    $orderPatch = [
        'clientRating' => ['integerValue' => (string) $rating],
        'reviewComment' => ['stringValue' => $comment],
        'reviewedAt' => ['timestampValue' => $nowIso],
    ];
    $orderMask = ['clientRating', 'reviewComment', 'reviewedAt'];
    if ($effectiveDriverRating !== null) {
        $orderPatch['driverRating'] = ['integerValue' => (string) $effectiveDriverRating];
        $orderMask[] = 'driverRating';
    }
    firestorePatchFields($firebaseProjectId, 'orders', $orderId, $adminToken, $orderPatch, $orderMask);

    // 2. Update restaurant aggregate rating
    if ($restaurantId !== '') {
        $restoDoc = firestoreGetDocument($firebaseProjectId, 'restaurants', $restaurantId, $adminToken);
        if ($restoDoc['httpCode'] === 200 && is_array($restoDoc['data']['fields'] ?? null)) {
            $rf = $restoDoc['data']['fields'];
            $oldCount = max(0, (int) (fsNum($rf, 'reviewCount') ?? 0));
            $oldSum = max(0.0, (float) (fsNum($rf, 'reviewRatingSum') ?? 0.0));
            if ($oldCount > 0 && $oldSum <= 0.0) {
                $existingAvg = (float) (fsNum($rf, 'rating') ?? 0.0);
                if ($existingAvg > 0) {
                    $oldSum = $existingAvg * $oldCount;
                }
            }
            if ($prevClientRating !== null && $prevClientRating >= 1 && $prevClientRating <= 5) {
                $newCount = max(1, $oldCount);
                $newSum = max(0.0, $oldSum - (float) $prevClientRating + $rating);
            } else {
                $newCount = $oldCount + 1;
                $newSum = $oldSum + $rating;
            }
            $newAvg = round($newSum / $newCount, 2);
            firestorePatchFields(
                $firebaseProjectId,
                'restaurants',
                $restaurantId,
                $adminToken,
                [
                    'reviewCount' => ['integerValue' => (string) $newCount],
                    'reviewRatingSum' => ['doubleValue' => $newSum],
                    'rating' => ['doubleValue' => $newAvg],
                ],
                ['reviewCount', 'reviewRatingSum', 'rating']
            );
        }
    }

    // 3. Update driver aggregate rating
    if ($driverId !== '' && $effectiveDriverRating !== null) {
        $drvDoc = firestoreGetDocument($firebaseProjectId, 'users', $driverId, $adminToken);
        if ($drvDoc['httpCode'] === 200 && is_array($drvDoc['data']['fields'] ?? null)) {
            $df = $drvDoc['data']['fields'];
            $oldCount = max(0, (int) (fsNum($df, 'ratingCount') ?? 0));
            $oldSum = max(0.0, (float) (fsNum($df, 'ratingSum') ?? 0.0));
            if ($oldCount > 0 && $oldSum <= 0.0) {
                $existingAvg = (float) (fsNum($df, 'avgRating') ?? 0.0);
                if ($existingAvg > 0) {
                    $oldSum = $existingAvg * $oldCount;
                }
            }
            if ($prevDriverRating !== null && $prevDriverRating >= 1 && $prevDriverRating <= 5) {
                $newCount = max(1, $oldCount);
                $newSum = max(0.0, $oldSum - (float) $prevDriverRating + $effectiveDriverRating);
            } else {
                $newCount = $oldCount + 1;
                $newSum = $oldSum + $effectiveDriverRating;
            }
            $newAvg = round($newSum / $newCount, 2);
            firestorePatchFields(
                $firebaseProjectId,
                'users',
                $driverId,
                $adminToken,
                [
                    'ratingCount' => ['integerValue' => (string) $newCount],
                    'ratingSum' => ['doubleValue' => $newSum],
                    'avgRating' => ['doubleValue' => $newAvg],
                ],
                ['ratingCount', 'ratingSum', 'avgRating']
            );
        }
    }

    // 4. Emit real-time Brevo `review_submitted` event
    $custEmail = strtolower(str_replace(["\r", "\n"], '', trim(fsStr($orderFields, 'customerEmail'))));
    if (($custEmail === '' || !filter_var($custEmail, FILTER_VALIDATE_EMAIL)) && $callerEmail !== '') {
        $custEmail = $callerEmail;
    }
    if (($custEmail === '' || !filter_var($custEmail, FILTER_VALIDATE_EMAIL)) && $orderUserId !== '') {
        $custDoc = firestoreGetDocument($firebaseProjectId, 'users', $orderUserId, $adminToken);
        if ($custDoc['httpCode'] === 200 && is_array($custDoc['data']['fields'] ?? null)) {
            $custEmail = strtolower(str_replace(["\r", "\n"], '', trim(fsStr($custDoc['data']['fields'], 'email'))));
        }
    }

    $tracked = false;
    if ($custEmail !== '' && filter_var($custEmail, FILTER_VALIDATE_EMAIL)) {
        $ev = brevoTrackEvent($custEmail, 'review_submitted', [
            'order_id' => $orderId,
            'rating' => $rating,
            'driver_rating' => $effectiveDriverRating,
            'comment' => $comment,
            'restaurant_id' => $restaurantId,
            'restaurant_name' => $restaurantName,
        ]);
        $tracked = !empty($ev['ok']);
    }

    sendJsonResponse(200, [
        'success' => true,
        'orderId' => $orderId,
        'rating' => $rating,
        'driverRating' => $effectiveDriverRating,
        'comment' => $comment,
        'tracked' => $tracked,
    ]);
}

sendJsonResponse(400, ['success' => false, 'error' => 'Action non supportée : ' . $action]);
