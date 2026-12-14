<?php
/**
 * OpenFood - Transferts Stripe Connect J+5 vers les restaurants (Separate Charges and Transfers).
 * Peut etre appele par l'Admin en HTTP POST ou par cron_restaurant_transfers.php en CLI.
 */

if (!defined('OPENFOOD_RESTAURANT_TRANSFER_DELAY_DAYS')) {
    define('OPENFOOD_RESTAURANT_TRANSFER_DELAY_DAYS', 5);
}

require_once __DIR__ . '/_stripe_helpers.php';

function executeRestaurantTransfersBatch(
    string $stripeSecretKey,
    string $firebaseProjectId,
    array $firebaseServiceAccount,
    array $options = []
): array {
    $previewOnly = !empty($options['previewOnly']);
    $singleOrderId = isset($options['orderId']) ? trim((string) $options['orderId']) : '';
    $bypassDelay = !empty($options['bypassDelay']);
    $triggeredBy = trim((string) ($options['triggeredBy'] ?? 'cron'));
    $phpSapi = trim((string) ($options['phpSapi'] ?? PHP_SAPI));
    $delaySeconds = OPENFOOD_RESTAURANT_TRANSFER_DELAY_DAYS * 86400;

    $adminTokenResp = getFirebaseAdminAccessToken($firebaseServiceAccount);
    if (!$adminTokenResp['ok']) {
        return ['httpCode' => 500, 'payload' => ['success' => false, 'error' => $adminTokenResp['error']]];
    }
    $adminToken = (string) $adminTokenResp['accessToken'];

    $docs = [];
    if ($singleOrderId !== '') {
        if (!preg_match('/^[A-Za-z0-9_-]{4,128}$/', $singleOrderId)) {
            return ['httpCode' => 400, 'payload' => ['success' => false, 'error' => 'orderId invalide.']];
        }
        $singleResp = firestoreGetDocument($firebaseProjectId, 'orders', $singleOrderId, $adminToken);
        if ($singleResp['httpCode'] === 404 || !is_array($singleResp['data']['fields'] ?? null)) {
            return ['httpCode' => 404, 'payload' => ['success' => false, 'error' => 'Commande introuvable.']];
        }
        $docs[] = ['id' => $singleOrderId, 'fields' => $singleResp['data']['fields']];
    } else {
        $queryResp = firestoreRunQuery(
            $firebaseProjectId,
            [
                'from' => [['collectionId' => 'orders']],
                'where' => [
                    'fieldFilter' => [
                        'field' => ['fieldPath' => 'status'],
                        'op' => 'EQUAL',
                        'value' => ['integerValue' => '3'],
                    ],
                ],
                'limit' => 1000,
            ],
            $adminToken
        );
        if ($queryResp['httpCode'] !== 200 || !is_array($queryResp['data'])) {
            return ['httpCode' => 500, 'payload' => ['success' => false, 'error' => 'Erreur lecture Firestore commandes livrées.']];
        }
        foreach ($queryResp['data'] as $row) {
            if (!is_array($row['document'] ?? null) || !is_array($row['document']['fields'] ?? null)) {
                continue;
            }
            $nameParts = explode('/', (string) ($row['document']['name'] ?? ''));
            $oid = end($nameParts);
            if ($oid !== false && $oid !== '') {
                $docs[] = ['id' => (string) $oid, 'fields' => $row['document']['fields']];
            }
        }
    }

    $now = time();
    $restoCache = [];
    $promoCache = [];
    $scannedDelivered = 0;
    $eligibleCount = 0;
    $transferredCount = 0;
    $skippedNotDueCount = 0;
    $skippedLegacyCount = 0;
    $skippedNoAccountCount = 0;
    $skippedHoldCount = 0;
    $blockedCount = 0;
    $failedCount = 0;
    $totalTransferredCents = 0;
    $results = [];

    foreach ($docs as $entry) {
        $orderId = $entry['id'];
        $f = $entry['fields'];
        $status = (int) (fsNum($f, 'status') ?? 0);
        if ($status !== 3) {
            continue;
        }
        $scannedDelivered++;

        if (fsBool($f, 'restaurantPaid') || trim(fsStr($f, 'restaurantStripeTransferId')) !== '') {
            continue;
        }

        if (fsBool($f, 'payoutHold')) {
            $skippedHoldCount++;
            $results[] = [
                'orderId' => $orderId,
                'status' => 'on_hold',
                'reason' => trim(fsStr($f, 'payoutHoldReason')),
            ];
            continue;
        }

        $piId = trim(fsStr($f, 'stripePaymentIntentId'));
        if ($piId === '' || !preg_match('/^pi_[A-Za-z0-9]+$/', $piId)) {
            continue;
        }

        $deliveredIso = fsTimestamp($f, 'deliveredAt');
        $createdIso = fsTimestamp($f, 'createdAt');
        $deliveredTs = $deliveredIso !== '' ? strtotime($deliveredIso) : ($createdIso !== '' ? strtotime($createdIso) : false);
        if ($deliveredTs === false) {
            $deliveredTs = $now;
        }
        $eligibleAtTs = $deliveredTs + $delaySeconds;

        $restoId = trim(fsStr($f, 'restaurantId'));
        if ($restoId !== '' && !isset($restoCache[$restoId])) {
            $rDoc = firestoreGetDocument($firebaseProjectId, 'restaurants', $restoId, $adminToken);
            $restoCache[$restoId] = ($rDoc['httpCode'] === 200 && is_array($rDoc['data']['fields'] ?? null))
                ? $rDoc['data']['fields']
                : [];
        }
        $restoFields = $restoId !== '' ? ($restoCache[$restoId] ?? []) : [];

        $promoId = trim(fsStr($f, 'promoCodeId'));
        if ($promoId !== '' && !isset($promoCache[$promoId])) {
            $pDoc = firestoreGetDocument($firebaseProjectId, 'promo_codes', $promoId, $adminToken);
            $promoCache[$promoId] = ($pDoc['httpCode'] === 200 && is_array($pDoc['data']['fields'] ?? null))
                ? $pDoc['data']['fields']
                : [];
        }
        $promoFields = $promoId !== '' ? ($promoCache[$promoId] ?? []) : [];

        $split = computeAuthoritativeOrderSplit($f, $restoFields, $promoFields);
        if ($split['restaurantCents'] <= 0) {
            continue;
        }

        if (!$bypassDelay && $now < $eligibleAtTs) {
            $skippedNotDueCount++;
            $results[] = [
                'orderId' => $orderId,
                'status' => 'not_due_yet',
                'amountEur' => $split['restaurantEur'],
                'eligibleAt' => gmdate('Y-m-d\TH:i:s\Z', $eligibleAtTs),
            ];
            continue;
        }

        $eligibleCount++;

        $restoStripeId = trim(fsStr($restoFields, 'stripeAccountId'));
        if (!preg_match('/^acct_[A-Za-z0-9]+$/', $restoStripeId)) {
            $skippedNoAccountCount++;
            if (!$previewOnly) {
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
            }
            $results[] = [
                'orderId' => $orderId,
                'status' => 'pending_account',
                'amountEur' => $split['restaurantEur'],
            ];
            continue;
        }

        if ($previewOnly) {
            $results[] = [
                'orderId' => $orderId,
                'status' => 'eligible_preview',
                'restaurantId' => $restoId,
                'destination' => $restoStripeId,
                'amountEur' => $split['restaurantEur'],
                'foodAmountEur' => $split['foodAmountEur'],
                'eligibleAt' => gmdate('Y-m-d\TH:i:s\Z', $eligibleAtTs),
            ];
            continue;
        }

        $piInfo = stripeGetPaymentIntentChargeInfo($piId, $stripeSecretKey);
        if (!$piInfo['ok']) {
            $failedCount++;
            $results[] = ['orderId' => $orderId, 'status' => 'failed', 'error' => $piInfo['error']];
            continue;
        }

        // Guard against legacy Destination Charge PaymentIntents so old orders are NEVER paid twice
        if ($piInfo['hasLegacyTransferData']) {
            $skippedLegacyCount++;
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
            $results[] = ['orderId' => $orderId, 'status' => 'legacy_destination_charge'];
            continue;
        }

        if ($piInfo['status'] !== 'succeeded') {
            $blockedCount++;
            $results[] = ['orderId' => $orderId, 'status' => 'payment_not_succeeded', 'stripeStatus' => $piInfo['status']];
            continue;
        }

        if ($piInfo['amountRefunded'] > 0 || $piInfo['disputed']) {
            $blockedCount++;
            firestorePatchFields(
                $firebaseProjectId,
                'orders',
                $orderId,
                $adminToken,
                ['restaurantTransferStatus' => ['stringValue' => 'blocked_refund_or_dispute']],
                ['restaurantTransferStatus']
            );
            $results[] = ['orderId' => $orderId, 'status' => 'blocked_refund_or_dispute'];
            continue;
        }

        $cleanAlnum = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $orderId));
        $shortId = strlen($cleanAlnum) >= 8 ? substr($cleanAlnum, 0, 8) : strtoupper($orderId);

        $transferFields = [
            'amount' => $split['restaurantCents'],
            'currency' => 'eur',
            'destination' => $restoStripeId,
            'transfer_group' => $piInfo['transferGroup'] !== '' ? $piInfo['transferGroup'] : ('order_' . $orderId),
            'description' => 'OpenFood - Règlement restaurant commande #' . $shortId . ' (J+' . OPENFOOD_RESTAURANT_TRANSFER_DELAY_DAYS . ')',
            'metadata[orderId]' => $orderId,
            'metadata[restaurantId]' => $restoId,
            'metadata[transferType]' => 'restaurant_j5',
            'metadata[foodAmountCents]' => (string) $split['foodAmountCents'],
            'metadata[commissionCents]' => (string) $split['commissionCents'],
            'metadata[promoFundedBy]' => $split['promoFundedBy'],
            'metadata[triggeredBy]' => $triggeredBy,
        ];
        $useSourceTx = ($piInfo['chargeId'] !== '' && empty($split['requiresPlatformBalanceFunding']));
        if ($useSourceTx) {
            $transferFields['source_transaction'] = $piInfo['chargeId'];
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
            $failedCount++;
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
            $results[] = ['orderId' => $orderId, 'status' => 'failed', 'error' => $errMsg];
            continue;
        }

        $transferId = (string) $respData['id'];
        $paidAtIso = gmdate('Y-m-d\TH:i:s\Z');
        firestorePatchFields(
            $firebaseProjectId,
            'orders',
            $orderId,
            $adminToken,
            [
                'restaurantPaid' => ['booleanValue' => true],
                'restaurantPaidAt' => ['timestampValue' => $paidAtIso],
                'restaurantAmount' => ['doubleValue' => floatval($split['restaurantEur'])],
                'platformShareAmount' => ['doubleValue' => floatval($split['platformGrossEur'])],
                'feeShareMode' => ['stringValue' => $split['feeShareMode']],
                'restaurantStripeTransferId' => ['stringValue' => $transferId],
                'restaurantTransferStatus' => ['stringValue' => 'transferred'],
                'restaurantTransferError' => ['stringValue' => ''],
                'restaurantTransferLastAttemptAt' => ['timestampValue' => $paidAtIso],
                'stripeConnectMode' => ['stringValue' => 'separate_charges_and_transfers'],
            ],
            [
                'restaurantPaid',
                'restaurantPaidAt',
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

        $transferredCount++;
        $totalTransferredCents += $split['restaurantCents'];
        $results[] = [
            'orderId' => $orderId,
            'status' => 'transferred',
            'transferId' => $transferId,
            'destination' => $restoStripeId,
            'amountEur' => $split['restaurantEur'],
        ];
    }

    if (!$previewOnly && $singleOrderId === '') {
        $firstError = '';
        foreach ($results as $r) {
            if (!empty($r['error'])) {
                $firstError = (string) $r['error'];
                break;
            }
        }
        $runAtIso = gmdate('Y-m-d\TH:i:s\Z');
        firestorePatchFields(
            $firebaseProjectId,
            'settings',
            'cron_restaurant_transfers',
            $adminToken,
            [
                'lastRunAt' => ['timestampValue' => $runAtIso],
                'triggeredBy' => ['stringValue' => $triggeredBy],
                'phpSapi' => ['stringValue' => $phpSapi],
                'phpVersion' => ['stringValue' => PHP_VERSION],
                'scannedDelivered' => ['integerValue' => (string) $scannedDelivered],
                'eligibleCount' => ['integerValue' => (string) $eligibleCount],
                'transferredCount' => ['integerValue' => (string) $transferredCount],
                'failedCount' => ['integerValue' => (string) $failedCount],
                'lastError' => ['stringValue' => mb_substr($firstError, 0, 500)],
            ],
            [
                'lastRunAt',
                'triggeredBy',
                'phpSapi',
                'phpVersion',
                'scannedDelivered',
                'eligibleCount',
                'transferredCount',
                'failedCount',
                'lastError',
            ]
        );
    }

    return [
        'httpCode' => 200,
        'payload' => [
            'success' => true,
            'previewOnly' => $previewOnly,
            'delayDays' => OPENFOOD_RESTAURANT_TRANSFER_DELAY_DAYS,
            'scannedDelivered' => $scannedDelivered,
            'eligibleCount' => $eligibleCount,
            'transferredCount' => $transferredCount,
            'skippedNotDueCount' => $skippedNotDueCount,
            'skippedLegacyCount' => $skippedLegacyCount,
            'skippedNoAccountCount' => $skippedNoAccountCount,
            'skippedHoldCount' => $skippedHoldCount,
            'blockedCount' => $blockedCount,
            'failedCount' => $failedCount,
            'totalTransferredEur' => round($totalTransferredCents / 100.0, 2),
            'results' => $results,
        ],
    ];
}

// Execute HTTP handler only when invoked directly via web request
if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    require_once __DIR__ . '/_stripe_config.php';

    sendCorsAndJsonHeaders();
    handlePreflight();

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
        sendJsonResponse(200, [
            'status' => 'online',
            'service' => 'OpenFood Restaurant J+5 Transfer API',
            'version' => '1.1',
            'delayDays' => OPENFOOD_RESTAURANT_TRANSFER_DELAY_DAYS,
            'connectMode' => 'separate_charges_and_transfers',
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

    $auth = requireAdminAuth($firebaseWebApiKey, $firebaseProjectId);
    $input = readJsonOrPostInput();
    $action = trim((string) ($input['action'] ?? 'process_due'));

    $options = [
        'previewOnly' => ($action === 'preview'),
        'orderId' => ($action === 'transfer_single') ? trim((string) ($input['orderId'] ?? '')) : '',
        'bypassDelay' => !empty($input['bypassDelay']) && $input['bypassDelay'] !== 'false',
        'triggeredBy' => 'admin:' . $auth['uid'],
    ];

    $res = executeRestaurantTransfersBatch($stripeSecretKey, $firebaseProjectId, $firebaseServiceAccount, $options);
    sendJsonResponse($res['httpCode'], $res['payload']);
}
