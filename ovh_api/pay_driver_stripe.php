<?php
/**
 * OpenFood - API Virement Stripe Connect vers Livreur (Admin uniquement)
 */

require_once __DIR__ . '/_stripe_config.php';
require_once __DIR__ . '/_stripe_helpers.php';

sendCorsAndJsonHeaders();
handlePreflight();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    sendJsonResponse(200, [
        'status' => 'online',
        'service' => 'OpenFood Stripe Driver Payout API',
        'version' => '1.3',
        'connectMode' => 'separate_charges_and_transfers',
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    sendJsonResponse(405, ['success' => false, 'error' => 'Méthode non autorisée. Utilisez POST.']);
}

// 1. Verify Firebase Admin Auth Token
$auth = requireAdminAuth($firebaseWebApiKey, $firebaseProjectId);
$callerUid = $auth['uid'];
$idToken = $auth['idToken'];

// 2. Validate request body
$input = readJsonOrPostInput();
$driverId = isset($input['driverId']) ? trim((string) $input['driverId']) : '';
$rawOrderIds = isset($input['orderIds']) && is_array($input['orderIds']) ? $input['orderIds'] : [];

$orderIds = [];
foreach ($rawOrderIds as $oid) {
    $clean = trim((string) $oid);
    if ($clean !== '' && !in_array($clean, $orderIds, true)) {
        $orderIds[] = $clean;
    }
}

if ($driverId === '' || count($orderIds) === 0 || count($orderIds) > 100) {
    sendJsonResponse(400, ['success' => false, 'error' => 'driverId et 1 à 100 orderIds valides sont requis.']);
}

// 3. Read driver's Stripe Connect account ID server-side
$driverDoc = firestoreGetDocument($firebaseProjectId, 'users', $driverId, $idToken);
if ($driverDoc['httpCode'] !== 200 || !is_array($driverDoc['data']['fields'] ?? null)) {
    sendJsonResponse(404, ['success' => false, 'error' => 'Livreur introuvable dans Firestore.']);
}
$stripeAccountId = trim(fsStr($driverDoc['data']['fields'], 'stripeAccountId'));
if (!preg_match('/^acct_[A-Za-z0-9]+$/', $stripeAccountId)) {
    sendJsonResponse(400, [
        'success' => false,
        'error' => 'Aucun ID Compte Stripe Connect valide (acct_...) configuré pour ce livreur.',
    ]);
}

// 4. Verify each delivered unpaid order server-side
$validOrders = [];
$totalCents = 0;

foreach ($orderIds as $orderId) {
    $orderDoc = firestoreGetDocument($firebaseProjectId, 'orders', $orderId, $idToken);
    if ($orderDoc['httpCode'] !== 200 || !is_array($orderDoc['data']['fields'] ?? null)) {
        continue;
    }
    $f = $orderDoc['data']['fields'];
    $assignedDriverId = fsStr($f, 'driverId') ?: fsStr($f, 'livreurId');
    $status = fsNum($f, 'status');
    $alreadyPaid = fsBool($f, 'driverPaid');
    $existingTransfer = trim(fsStr($f, 'driverStripeTransferId'));

    if ($assignedDriverId !== $driverId || $status === null || (int) $status !== 3 || $alreadyPaid || $existingTransfer !== '') {
        continue;
    }

    // Always prioritize deliveryFee so stale/inflated legacy driverPayout (+10%) is never paid out
    $deliveryFee = fsNum($f, 'deliveryFee');
    $customPayout = fsNum($f, 'driverPayout');
    if ($deliveryFee !== null) {
        $payoutEur = round(max(0.0, $deliveryFee), 2);
    } elseif ($customPayout !== null && $customPayout > 0) {
        $orderTotal = round((float) (fsNum($f, 'totalAmount') ?? 0.0), 2);
        $expectedLegacyInflated = round(2.50 + ($orderTotal * 0.10), 2);
        if ($orderTotal > 0 && abs($customPayout - $expectedLegacyInflated) <= 0.02) {
            $payoutEur = 2.50;
        } else {
            $payoutEur = round($customPayout, 2);
        }
    } else {
        // Repli uniquement pour les anciennes commandes sans deliveryFee enregistré
        $payoutEur = 2.50;
    }

    $payoutCents = (int) round($payoutEur * 100);
    if ($payoutCents <= 0) {
        continue;
    }

    $validOrders[] = [
        'id' => $orderId,
        'payoutEur' => $payoutEur,
        'payoutCents' => $payoutCents,
        'paymentIntentId' => trim(fsStr($f, 'stripePaymentIntentId')),
    ];
    $totalCents += $payoutCents;
}

if (count($validOrders) === 0 || $totalCents <= 0) {
    sendJsonResponse(400, [
        'success' => false,
        'error' => 'Aucune course livrée impayée éligible pour ce livreur.',
    ]);
}

// 5. Create idempotent Stripe Transfer to driver's Connected account
$validOrderIds = array_map(fn($o) => $o['id'], $validOrders);
$sortedIds = $validOrderIds;
sort($sortedIds, SORT_STRING);
$idempotencyKey = (count($validOrders) === 1)
    ? ('order_driver_transfer_' . $validOrders[0]['id'])
    : ('driver_payout_' . hash('sha256', $driverId . '|' . implode(',', $sortedIds)));

$transferFields = [
    'amount' => $totalCents,
    'currency' => 'eur',
    'destination' => $stripeAccountId,
    'description' => 'OpenFood - Règlement livreur (' . count($validOrders) . ' course(s))',
    'metadata[driverId]' => $driverId,
    'metadata[ordersCount]' => (string) count($validOrders),
    'metadata[orderIds]' => substr(implode(',', $sortedIds), 0, 450),
    'metadata[initiatedByAdmin]' => $callerUid,
];

if (count($validOrders) === 1) {
    $singlePi = $validOrders[0]['paymentIntentId'] ?? '';
    $transferFields['transfer_group'] = 'order_' . $validOrders[0]['id'];
    if ($singlePi !== '' && preg_match('/^pi_[A-Za-z0-9]+$/', $singlePi)) {
        $piInfo = stripeGetPaymentIntentChargeInfo($singlePi, $stripeSecretKey);
        if ($piInfo['ok'] && !$piInfo['hasLegacyTransferData'] && $piInfo['status'] === 'succeeded' && $piInfo['chargeId'] !== '') {
            $transferFields['source_transaction'] = $piInfo['chargeId'];
            if ($piInfo['transferGroup'] !== '') {
                $transferFields['transfer_group'] = $piInfo['transferGroup'];
            }
        }
    }
}

$stripeResp = stripePost(
    'https://api.stripe.com/v1/transfers',
    $stripeSecretKey,
    $transferFields,
    ['Idempotency-Key: ' . $idempotencyKey]
);

if ($stripeResp['error'] !== null) {
    sendJsonResponse(500, ['success' => false, 'error' => 'Erreur réseau Stripe : ' . $stripeResp['error']]);
}

$httpCode = $stripeResp['httpCode'];
$respData = $stripeResp['data'] ?? [];
if ($httpCode < 200 || $httpCode >= 300 || empty($respData['id'])) {
    $stripeCode = (string) ($respData['error']['code'] ?? '');
    $stripeMsg = (string) ($respData['error']['message'] ?? 'Échec du transfert Stripe.');
    if ($stripeCode === 'balance_insufficient') {
        $friendly = "Solde Stripe disponible insuffisant : les paiements clients récents sont peut-être encore en attente de disponibilité sur Stripe. ({$stripeMsg})";
    } else {
        $friendly = $stripeCode !== '' ? "Erreur Stripe ({$stripeCode}) : {$stripeMsg}" : $stripeMsg;
    }
    sendJsonResponse(400, [
        'success' => false,
        'error' => $friendly,
        'stripeCode' => $stripeCode,
        'details' => $respData,
    ]);
}

// 6. Mark paid orders in Firestore only after Stripe Transfer succeeds
$transferId = (string) $respData['id'];
$paidAtIso = gmdate('Y-m-d\TH:i:s\Z');
$firestoreUpdatedCount = 0;

foreach ($validOrders as $o) {
    $patchResp = firestorePatchFields(
        $firebaseProjectId,
        'orders',
        $o['id'],
        $idToken,
        [
            'driverPaid' => ['booleanValue' => true],
            'driverPaidAt' => ['timestampValue' => $paidAtIso],
            'driverPayout' => ['doubleValue' => floatval($o['payoutEur'])],
            'driverStripeTransferId' => ['stringValue' => $transferId],
            'driverTransferStatus' => ['stringValue' => 'transferred'],
        ],
        ['driverPaid', 'driverPaidAt', 'driverPayout', 'driverStripeTransferId', 'driverTransferStatus']
    );
    if ($patchResp['httpCode'] >= 200 && $patchResp['httpCode'] < 300) {
        $firestoreUpdatedCount++;
    }
}

sendJsonResponse(200, [
    'success' => true,
    'transferId' => $transferId,
    'amountEur' => round($totalCents / 100, 2),
    'amountCents' => $totalCents,
    'destination' => $stripeAccountId,
    'paidOrdersCount' => count($validOrders),
    'orderIds' => $validOrderIds,
    'firestoreUpdatedCount' => $firestoreUpdatedCount,
]);
