<?php
/**
 * OpenFood - API Parrainage Client-à-Client.
 * Actions POST authentifiées (Bearer Firebase ID Token) :
 * - get_summary    : retourne config, code parrain unique, filleuls et bons gagnés
 * - apply_code     : applique un code de parrainage à un nouveau client (anti-fraude)
 * - evaluate_order : évalue la qualification d'une commande et émet les bons
 */

require_once __DIR__ . '/_stripe_config.php';
require_once __DIR__ . '/_stripe_helpers.php';
require_once __DIR__ . '/_referral_helpers.php';

sendCorsAndJsonHeaders();
handlePreflight();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    sendJsonResponse(200, [
        'status' => 'online',
        'service' => 'OpenFood Referral API',
        'version' => '1.0',
        'actions' => ['get_summary', 'apply_code', 'evaluate_order'],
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
$callerEmail = referralNormalizeEmail($caller['email']);

$input = readJsonOrPostInput();
$action = trim((string) ($input['action'] ?? 'get_summary'));

$adminTokenResp = getFirebaseAdminAccessToken($firebaseServiceAccount);
if (!$adminTokenResp['ok']) {
    sendJsonResponse(500, ['success' => false, 'error' => $adminTokenResp['error']]);
}
$adminToken = (string) $adminTokenResp['accessToken'];

if ($action === 'get_summary') {
    $config = referralLoadConfig($firebaseProjectId, $adminToken);

    $userDoc = firestoreGetDocument($firebaseProjectId, 'users', $callerUid, $adminToken);
    $userFields = ($userDoc['httpCode'] === 200 && is_array($userDoc['data']['fields'] ?? null))
        ? $userDoc['data']['fields']
        : [];
    if ($callerEmail === '') {
        $callerEmail = referralNormalizeEmail(fsStr($userFields, 'email'));
    }

    $referralCode = referralEnsureUserCode($firebaseProjectId, $callerUid, $userFields, $adminToken);

    $myReferralAsReferee = null;
    $refDoc = firestoreGetDocument($firebaseProjectId, 'referrals', $callerUid, $adminToken);
    if ($refDoc['httpCode'] === 200 && is_array($refDoc['data']['fields'] ?? null)) {
        $myReferralAsReferee = referralDecodeRecord($callerUid, $refDoc['data']['fields']);
    }

    $myReferralsAsReferrer = [];
    $refQuery = [
        'from' => [['collectionId' => 'referrals']],
        'where' => [
            'fieldFilter' => [
                'field' => ['fieldPath' => 'referrerUid'],
                'op' => 'EQUAL',
                'value' => ['stringValue' => $callerUid],
            ],
        ],
        'limit' => 200,
    ];
    $refQueryResp = firestoreRunQuery($firebaseProjectId, $refQuery, $adminToken);
    if ($refQueryResp['httpCode'] === 200 && is_array($refQueryResp['data'])) {
        foreach ($refQueryResp['data'] as $row) {
            if (!empty($row['document']['name']) && is_array($row['document']['fields'] ?? null)) {
                $docId = referralExtractDocId((string) $row['document']['name']);
                $myReferralsAsReferrer[] = referralDecodeRecord($docId, $row['document']['fields']);
            }
        }
    }
    usort($myReferralsAsReferrer, function ($a, $b) {
        return strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? ''));
    });

    $myVouchers = [];
    if ($callerEmail !== '') {
        $vQuery = [
            'from' => [['collectionId' => 'promo_codes']],
            'where' => [
                'compositeFilter' => [
                    'op' => 'AND',
                    'filters' => [
                        [
                            'fieldFilter' => [
                                'field' => ['fieldPath' => 'restrictedEmail'],
                                'op' => 'EQUAL',
                                'value' => ['stringValue' => $callerEmail],
                            ],
                        ],
                        [
                            'fieldFilter' => [
                                'field' => ['fieldPath' => 'batchId'],
                                'op' => 'EQUAL',
                                'value' => ['stringValue' => 'referral'],
                            ],
                        ],
                    ],
                ],
            ],
            'limit' => 200,
        ];
        $vResp = firestoreRunQuery($firebaseProjectId, $vQuery, $adminToken);
        if ($vResp['httpCode'] === 200 && is_array($vResp['data'])) {
            foreach ($vResp['data'] as $row) {
                if (!empty($row['document']['name']) && is_array($row['document']['fields'] ?? null)) {
                    $vf = $row['document']['fields'];
                    $pId = referralExtractDocId((string) $row['document']['name']);
                    $code = trim(fsStr($vf, 'code'));
                    $val = round((float) (fsNum($vf, 'value') ?? 0.0), 2);
                    $minAmt = round((float) (fsNum($vf, 'minAmount') ?? 0.0), 2);
                    $curUses = (int) (fsNum($vf, 'currentUses') ?? 0);
                    $maxUses = fsNum($vf, 'maxUses');
                    $isUsed = ($maxUses !== null && $maxUses > 0 && $curUses >= (int) $maxUses);
                    $isRefereeCode = str_starts_with($code, 'FILLEUL-') || str_ends_with($pId, '_referee');
                    $myVouchers[] = [
                        'promoId' => $pId,
                        'code' => $code,
                        'value' => $val,
                        'minAmount' => $minAmt,
                        'isActive' => array_key_exists('isActive', $vf) ? fsBool($vf, 'isActive') : true,
                        'currentUses' => $curUses,
                        'maxUses' => $maxUses !== null ? (int) $maxUses : null,
                        'isUsed' => $isUsed,
                        'expirationDate' => fsTimestamp($vf, 'expirationDate') ?: null,
                        'createdAt' => fsTimestamp($vf, 'createdAt') ?: null,
                        'role' => $isRefereeCode ? 'referee' : 'referrer',
                    ];
                }
            }
        }
    }
    usort($myVouchers, function ($a, $b) {
        return strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? ''));
    });

    sendJsonResponse(200, [
        'success' => true,
        'config' => $config,
        'referralCode' => $referralCode,
        'myReferralAsReferee' => $myReferralAsReferee,
        'myReferralsAsReferrer' => $myReferralsAsReferrer,
        'myVouchers' => $myVouchers,
    ]);
}

if ($action === 'apply_code') {
    $rawCode = trim((string) ($input['code'] ?? ''));
    $res = referralAttachCodeToUser($firebaseProjectId, $callerUid, $rawCode, $adminToken, $callerEmail);
    if (!$res['ok']) {
        sendJsonResponse(400, ['success' => false, 'error' => $res['error'] ?? 'Code invalide.']);
    }
    sendJsonResponse(200, [
        'success' => true,
        'message' => 'Code de parrainage enregistré avec succès !',
        'config' => $res['config'],
        'referral' => $res['referral'],
    ]);
}

if ($action === 'evaluate_order') {
    $orderId = trim((string) ($input['orderId'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9_-]{4,128}$/', $orderId)) {
        sendJsonResponse(400, ['success' => false, 'error' => 'Identifiant de commande invalide.']);
    }

    $orderResp = firestoreGetDocument($firebaseProjectId, 'orders', $orderId, $adminToken);
    if ($orderResp['httpCode'] === 404 || !is_array($orderResp['data']['fields'] ?? null)) {
        sendJsonResponse(404, ['success' => false, 'error' => 'Commande introuvable.']);
    }
    $orderFields = $orderResp['data']['fields'];

    $orderUserId = trim(fsStr($orderFields, 'userId'));
    $orderRestaurantId = trim(fsStr($orderFields, 'restaurantId'));
    $orderDriverId = trim(fsStr($orderFields, 'driverId') ?: fsStr($orderFields, 'livreurId'));

    $callerDoc = firestoreGetDocument($firebaseProjectId, 'users', $callerUid, $adminToken);
    $callerFields = ($callerDoc['httpCode'] === 200 && is_array($callerDoc['data']['fields'] ?? null))
        ? $callerDoc['data']['fields']
        : [];
    $callerRole = strtolower(trim(fsStr($callerFields, 'role')));
    $callerRestoId = trim(fsStr($callerFields, 'restaurantId'));

    $isAdmin = ($callerRole === 'admin');
    $isCustomer = ($orderUserId !== '' && $callerUid === $orderUserId);
    $isDriver = ($orderDriverId !== '' && $callerUid === $orderDriverId) || ($callerRole === 'livreur');
    $isRestoOwner = ($orderRestaurantId !== '' && $callerRestoId === $orderRestaurantId);

    if (!$isAdmin && !$isCustomer && !$isDriver && !$isRestoOwner) {
        sendJsonResponse(403, ['success' => false, 'error' => 'Accès refusé pour cette commande.']);
    }

    $res = referralEvaluateOrderQualification($firebaseProjectId, $orderId, $adminToken, $orderFields);
    if (!$res['ok']) {
        sendJsonResponse(500, ['success' => false, 'error' => $res['error'] ?? 'Erreur parrainage.']);
    }
    sendJsonResponse(200, array_merge(['success' => true], $res));
}

sendJsonResponse(400, ['success' => false, 'error' => 'Action inconnue : ' . $action]);
