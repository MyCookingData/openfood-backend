<?php
/**
 * OpenFood - Envoi de notifications Push FCM HTTP v1 (Android / iOS) pour les commandes.
 * Fonctionne même lorsque l'application client ou livreur est fermée / en arrière-plan.
 */

require_once __DIR__ . '/_stripe_config.php';
require_once __DIR__ . '/_stripe_helpers.php';
require_once __DIR__ . '/_brevo_helpers.php';
require_once __DIR__ . '/_referral_helpers.php';

sendCorsAndJsonHeaders();
handlePreflight();

$ALLOWED_EVENTS = ['order_created', 'status_changed', 'driver_assigned', 'order_picked_up'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    sendJsonResponse(200, [
        'status' => 'online',
        'service' => 'OpenFood Push Notification API (FCM v1)',
        'version' => '1.0',
        'events' => $ALLOWED_EVENTS,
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
$orderId = trim((string) ($input['orderId'] ?? ''));
$event = trim((string) ($input['event'] ?? ''));
$inputStatus = isset($input['status']) && is_numeric($input['status']) ? (int) $input['status'] : null;
$inputPrepTime = isset($input['prepTimeMinutes']) && is_numeric($input['prepTimeMinutes'])
    ? max(0, (int) $input['prepTimeMinutes'])
    : null;
$inputDriverName = trim((string) ($input['driverName'] ?? ''));

if (!preg_match('/^[A-Za-z0-9_-]{4,128}$/', $orderId)) {
    sendJsonResponse(400, ['success' => false, 'error' => 'Identifiant de commande invalide.']);
}
if (!in_array($event, $ALLOWED_EVENTS, true)) {
    sendJsonResponse(400, ['success' => false, 'error' => 'Événement de notification invalide.']);
}

$adminTokenResp = getFirebaseAdminAccessToken($firebaseServiceAccount);
if (!$adminTokenResp['ok']) {
    sendJsonResponse(500, ['success' => false, 'error' => $adminTokenResp['error']]);
}
$adminToken = (string) $adminTokenResp['accessToken'];

$orderResp = firestoreGetDocument($firebaseProjectId, 'orders', $orderId, $adminToken);
if ($orderResp['httpCode'] === 404 || !is_array($orderResp['data']['fields'] ?? null)) {
    sendJsonResponse(404, ['success' => false, 'error' => 'Commande introuvable.']);
}
if ($orderResp['httpCode'] !== 200) {
    sendJsonResponse(500, ['success' => false, 'error' => 'Impossible de lire la commande (HTTP ' . $orderResp['httpCode'] . ').']);
}

$f = $orderResp['data']['fields'];
$orderUserId = trim(fsStr($f, 'userId'));
$orderRestaurantId = trim(fsStr($f, 'restaurantId'));
$orderDriverId = trim(fsStr($f, 'driverId') ?: fsStr($f, 'livreurId'));
$orderStatus = (int) (fsNum($f, 'status') ?? ($inputStatus ?? 0));
$prepTimeMinutes = (int) (fsNum($f, 'prepTimeMinutes') ?? ($inputPrepTime ?? 0));
$totalAmount = round((float) (fsNum($f, 'totalAmount') ?? 0.0), 2);
$deliveryAddress = trim(fsStr($f, 'deliveryAddress'));
$customerName = trim(fsStr($f, 'customerName')) ?: 'Un client';
$driverName = $inputDriverName !== '' ? $inputDriverName : (trim(fsStr($f, 'driverName')) ?: 'Votre livreur');

$rawRestaurantName = trim(fsStr($f, 'restaurantName')) ?: 'le restaurant';
$restoParts = explode('·', $rawRestaurantName);
$restaurantName = trim($restoParts[0]) !== '' ? trim($restoParts[0]) : $rawRestaurantName;
$shortOrderId = '#' . strtoupper(substr($orderId, -4));
$isClickAndCollect = ($deliveryAddress === '' || mb_strtolower($deliveryAddress) === 'à emporter');

// Check caller permissions
$callerDoc = firestoreGetDocument($firebaseProjectId, 'users', $callerUid, $adminToken);
$callerFields = is_array($callerDoc['data']['fields'] ?? null) ? $callerDoc['data']['fields'] : [];
$callerRole = strtolower(trim(fsStr($callerFields, 'role')));
$callerRestaurantId = trim(fsStr($callerFields, 'restaurantId'));

$restoFields = [];
if ($orderRestaurantId !== '') {
    $restoDoc = firestoreGetDocument($firebaseProjectId, 'restaurants', $orderRestaurantId, $adminToken);
    if ($restoDoc['httpCode'] === 200 && is_array($restoDoc['data']['fields'] ?? null)) {
        $restoFields = $restoDoc['data']['fields'];
    }
}
$restoOwnerId = trim(fsStr($restoFields, 'ownerId'));

$isAdmin = ($callerRole === 'admin');
$isCustomer = ($orderUserId !== '' && $callerUid === $orderUserId);
$isDriver = ($orderDriverId !== '' && $callerUid === $orderDriverId) || ($callerRole === 'livreur');
$isRestoOwner = ($orderRestaurantId !== '' && (
    ($callerRestaurantId !== '' && $callerRestaurantId === $orderRestaurantId) ||
    ($restoOwnerId !== '' && $restoOwnerId === $callerUid)
));

if ($event === 'order_created' && !$isCustomer && !$isAdmin) {
    sendJsonResponse(403, ['success' => false, 'error' => 'Accès refusé pour cette notification.']);
}
if ($event !== 'order_created' && !$isAdmin && !$isRestoOwner && !$isDriver && !$isCustomer) {
    sendJsonResponse(403, ['success' => false, 'error' => 'Accès refusé pour cette notification de statut.']);
}

/**
 * Helper to fetch unique FCM tokens for a set of user IDs.
 */
$collectTokensForUids = static function (array $uids) use ($firebaseProjectId, $adminToken): array {
    $tokens = [];
    $seenUids = [];
    foreach ($uids as $uid) {
        $cleanUid = trim((string) $uid);
        if ($cleanUid === '' || isset($seenUids[$cleanUid])) continue;
        $seenUids[$cleanUid] = true;
        $userDoc = firestoreGetDocument($firebaseProjectId, 'users', $cleanUid, $adminToken);
        if ($userDoc['httpCode'] !== 200 || !is_array($userDoc['data']['fields'] ?? null)) continue;
        foreach (extractFcmTokensFromUserFields($userDoc['data']['fields']) as $tok) {
            $tokens[$tok] = true;
        }
    }
    return array_keys($tokens);
};

/**
 * Helper to query users collection by equality filter and collect their FCM tokens.
 */
$collectTokensByUserFilter = static function (string $fieldPath, string $value) use ($firebaseProjectId, $adminToken): array {
    if (trim($value) === '') return [];
    $queryResp = firestoreRunQuery(
        $firebaseProjectId,
        [
            'from' => [['collectionId' => 'users']],
            'where' => [
                'fieldFilter' => [
                    'field' => ['fieldPath' => $fieldPath],
                    'op' => 'EQUAL',
                    'value' => ['stringValue' => $value],
                ],
            ],
            'limit' => 200,
        ],
        $adminToken
    );
    if ($queryResp['httpCode'] !== 200 || !is_array($queryResp['data'])) {
        return [];
    }
    $tokens = [];
    foreach ($queryResp['data'] as $row) {
        if (!is_array($row['document']['fields'] ?? null)) continue;
        foreach (extractFcmTokensFromUserFields($row['document']['fields']) as $tok) {
            $tokens[$tok] = true;
        }
    }
    return array_keys($tokens);
};

// Build list of push jobs: each item has ['tokens' => [...], 'title' => ..., 'body' => ..., 'data' => [...]]
$jobs = [];

if ($event === 'order_created') {
    $targetTokens = [];
    if ($restoOwnerId !== '') {
        foreach ($collectTokensForUids([$restoOwnerId]) as $t) {
            $targetTokens[$t] = true;
        }
    }
    if ($orderRestaurantId !== '') {
        foreach ($collectTokensByUserFilter('restaurantId', $orderRestaurantId) as $t) {
            $targetTokens[$t] = true;
        }
    }
    foreach ($collectTokensByUserFilter('role', 'admin') as $t) {
        $targetTokens[$t] = true;
    }
    $amountStr = number_format($totalAmount, 2, ',', ' ') . ' €';
    $jobs[] = [
        'tokens' => array_keys($targetTokens),
        'title' => "Nouvelle commande {$shortOrderId}",
        'body' => "{$customerName} a commandé chez {$restaurantName} ({$amountStr})",
        'data' => [
            'orderId' => $orderId,
            'status' => (string) $orderStatus,
            'eventType' => 'order_created',
        ],
    ];
} elseif ($event === 'driver_assigned') {
    $customerTokens = $orderUserId !== '' ? $collectTokensForUids([$orderUserId]) : [];
    $jobs[] = [
        'tokens' => $customerTokens,
        'title' => 'Livreur assigné 🛵',
        'body' => "{$driverName} va récupérer votre commande {$shortOrderId} chez {$restaurantName}.",
        'data' => [
            'orderId' => $orderId,
            'status' => (string) $orderStatus,
            'eventType' => 'driver_assigned',
        ],
    ];
} elseif ($event === 'order_picked_up') {
    $customerTokens = $orderUserId !== '' ? $collectTokensForUids([$orderUserId]) : [];
    $jobs[] = [
        'tokens' => $customerTokens,
        'title' => 'Votre commande est en route ! 🛵',
        'body' => "{$driverName} a récupéré votre commande {$shortOrderId} chez {$restaurantName} et arrive bientôt.",
        'data' => [
            'orderId' => $orderId,
            'status' => (string) $orderStatus,
            'eventType' => 'order_picked_up',
        ],
    ];
} elseif ($event === 'status_changed') {
    $customerTokens = $orderUserId !== '' ? $collectTokensForUids([$orderUserId]) : [];
    $effectiveStatus = $inputStatus !== null ? $inputStatus : $orderStatus;

    $title = '';
    $body = '';
    if ($effectiveStatus === 1) {
        $title = 'Commande acceptée 👨‍🍳';
        $prepSuffix = $prepTimeMinutes > 0 ? " (env. {$prepTimeMinutes} min)" : '';
        $body = "{$restaurantName} prépare votre commande {$shortOrderId}{$prepSuffix}.";
    } elseif ($effectiveStatus === 2) {
        if ($isClickAndCollect) {
            $title = 'Commande prête à emporter ! 🛍️';
            $body = "Votre commande {$shortOrderId} chez {$restaurantName} est prête.";
        } else {
            $title = 'Commande prête ! 🛵';
            $body = ($orderDriverId !== '')
                ? "Votre commande {$shortOrderId} chez {$restaurantName} est prête et prise en charge par votre livreur."
                : "Votre commande {$shortOrderId} chez {$restaurantName} est prête et en attente d'un livreur.";
        }
    } elseif ($effectiveStatus === 3) {
        $title = 'Commande livrée ! 🎉';
        $body = "Votre commande {$shortOrderId} chez {$restaurantName} a été livrée. Bon appétit !";
    } elseif ($effectiveStatus === 4) {
        $title = 'Commande annulée ❌';
        $body = "Votre commande {$shortOrderId} chez {$restaurantName} a été annulée.";

        // Track real-time order_cancelled event in Brevo
        $custEmail = strtolower(str_replace(["\r", "\n"], '', trim(fsStr($f, 'customerEmail'))));
        if (($custEmail === '' || !filter_var($custEmail, FILTER_VALIDATE_EMAIL)) && $orderUserId !== '') {
            $custDoc = firestoreGetDocument($firebaseProjectId, 'users', $orderUserId, $adminToken);
            if ($custDoc['httpCode'] === 200 && is_array($custDoc['data']['fields'] ?? null)) {
                $custEmail = strtolower(str_replace(["\r", "\n"], '', trim(fsStr($custDoc['data']['fields'], 'email'))));
            }
        }
        if ($custEmail !== '' && filter_var($custEmail, FILTER_VALIDATE_EMAIL)) {
            $cancelReason = trim(fsStr($f, 'cancellationReason') ?: fsStr($f, 'refusalReason'));
            $cancelledByCustomer = fsBool($f, 'isCancelledByCustomer');
            brevoTrackEvent($custEmail, 'order_cancelled', [
                'order_id' => $orderId,
                'short_order_id' => $shortOrderId,
                'reason' => $cancelReason !== '' ? $cancelReason : 'Non précisé',
                'cancellation_step' => $cancelledByCustomer ? 'customer' : ($isAdmin ? 'admin' : 'restaurant'),
                'restaurant_name' => $restaurantName,
                'total' => $totalAmount,
            ]);
        }
    }

    if ($title !== '' && $body !== '' && !empty($customerTokens)) {
        $jobs[] = [
            'tokens' => $customerTokens,
            'title' => $title,
            'body' => $body,
            'data' => [
                'orderId' => $orderId,
                'status' => (string) $effectiveStatus,
                'eventType' => 'status_changed',
            ],
        ];
    }

    // When order is ready for delivery and no driver has claimed it yet, alert available drivers
    if ($effectiveStatus === 2 && !$isClickAndCollect && $orderDriverId === '') {
        $driverTokens = $collectTokensByUserFilter('role', 'livreur');
        if (!empty($driverTokens)) {
            $jobs[] = [
                'tokens' => $driverTokens,
                'title' => 'Nouvelle course disponible 🛵',
                'body' => "Commande {$shortOrderId} prête chez {$restaurantName} → {$deliveryAddress}",
                'data' => [
                    'orderId' => $orderId,
                    'status' => (string) $effectiveStatus,
                    'eventType' => 'driver_available',
                ],
            ];
        }
    }

    // Automatic server-side referral qualification (best-effort, idempotent)
    if (in_array($orderStatus, [1, 2, 3], true)) {
        try {
            referralEvaluateOrderQualification($firebaseProjectId, $orderId, $adminToken, $f);
        } catch (Throwable $e) {
            error_log('Referral evaluation warning (notification): ' . $e->getMessage());
        }
    }
}

$targetCount = 0;
$sentCount = 0;
$failedCount = 0;
$errors = [];

foreach ($jobs as $job) {
    $tokens = $job['tokens'];
    $targetCount += count($tokens);
    foreach ($tokens as $tok) {
        $pushResp = fcmSendPushMessage(
            $firebaseProjectId,
            $adminToken,
            $tok,
            $job['title'],
            $job['body'],
            $job['data']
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
}

sendJsonResponse(200, [
    'success' => true,
    'orderId' => $orderId,
    'event' => $event,
    'status' => $orderStatus,
    'targetCount' => $targetCount,
    'sentCount' => $sentCount,
    'failedCount' => $failedCount,
    'errors' => $errors,
]);
