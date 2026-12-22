<?php
/**
 * OpenFood - Gestion Admin des litiges (gel J+5), remboursements Stripe,
 * virements restaurant ajustes et annulations de transferts (Transfer Reversals).
 */

require_once __DIR__ . '/_stripe_config.php';
require_once __DIR__ . '/_stripe_helpers.php';

sendCorsAndJsonHeaders();
handlePreflight();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    sendJsonResponse(200, [
        'status' => 'online',
        'service' => 'OpenFood Dispute, Refund & Reversal API',
        'version' => '1.0',
        'actions' => [
            'get_financial_state',
            'set_hold',
            'refund_customer',
            'transfer_restaurant_adjusted',
            'reverse_transfer',
        ],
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
$adminUid = $auth['uid'];

$input = readJsonOrPostInput();
$action = trim((string) ($input['action'] ?? 'get_financial_state'));
$orderId = trim((string) ($input['orderId'] ?? ''));

if (!preg_match('/^[A-Za-z0-9_-]{4,128}$/', $orderId)) {
    sendJsonResponse(400, ['success' => false, 'error' => 'Identifiant de commande invalide.']);
}

$adminTokenResp = getFirebaseAdminAccessToken($firebaseServiceAccount);
if (!$adminTokenResp['ok']) {
    sendJsonResponse(500, ['success' => false, 'error' => $adminTokenResp['error']]);
}
$adminToken = (string) $adminTokenResp['accessToken'];

$orderResp = firestoreGetDocument($firebaseProjectId, 'orders', $orderId, $adminToken);
if ($orderResp['httpCode'] === 404 || !is_array($orderResp['data']['fields'] ?? null)) {
    sendJsonResponse(404, ['success' => false, 'error' => 'Commande introuvable dans Firestore.']);
}
if ($orderResp['httpCode'] !== 200) {
    sendJsonResponse(500, ['success' => false, 'error' => 'Impossible de lire la commande Firestore.']);
}

$f = $orderResp['data']['fields'];
$restoId = trim(fsStr($f, 'restaurantId'));
$restoFields = [];
if ($restoId !== '') {
    $restoDoc = firestoreGetDocument($firebaseProjectId, 'restaurants', $restoId, $adminToken);
    if ($restoDoc['httpCode'] === 200 && is_array($restoDoc['data']['fields'] ?? null)) {
        $restoFields = $restoDoc['data']['fields'];
    }
}

$promoId = trim(fsStr($f, 'promoCodeId'));
$promoFields = [];
if ($promoId !== '') {
    $promoDoc = firestoreGetDocument($firebaseProjectId, 'promo_codes', $promoId, $adminToken);
    if ($promoDoc['httpCode'] === 200 && is_array($promoDoc['data']['fields'] ?? null)) {
        $promoFields = $promoDoc['data']['fields'];
    }
}

$split = computeAuthoritativeOrderSplit($f, $restoFields, $promoFields);
$piId = trim(fsStr($f, 'stripePaymentIntentId'));
$hasLivePi = ($piId !== '' && preg_match('/^pi_[A-Za-z0-9]+$/', $piId));

$piInfo = null;
if ($hasLivePi) {
    $piInfo = stripeGetPaymentIntentChargeInfo($piId, $stripeSecretKey);
    if (!$piInfo['ok']) {
        sendJsonResponse(500, ['success' => false, 'error' => 'Erreur Stripe PaymentIntent : ' . $piInfo['error']]);
    }
}

$restoAcctId = trim(fsStr($restoFields, 'stripeAccountId'));
$hasValidRestoAcct = (bool) preg_match('/^acct_[A-Za-z0-9]+$/', $restoAcctId);

$restoPaid = fsBool($f, 'restaurantPaid');
$restoTransferId = trim(fsStr($f, 'restaurantStripeTransferId'));
$restoTransferStatus = trim(fsStr($f, 'restaurantTransferStatus'));
$driverPaid = fsBool($f, 'driverPaid');
$driverTransferId = trim(fsStr($f, 'driverStripeTransferId'));
$driverTransferStatus = trim(fsStr($f, 'driverTransferStatus'));
$payoutHold = fsBool($f, 'payoutHold');
$payoutHoldReason = trim(fsStr($f, 'payoutHoldReason'));

function inspectStripeTransfer(string $transferId, string $stripeSecretKey): array {
    if ($transferId === '' || !preg_match('/^tr_[A-Za-z0-9]+$/', $transferId)) {
        return ['exists' => false, 'amountCents' => 0, 'reversedCents' => 0, 'reversibleCents' => 0];
    }
    $resp = stripeGet('https://api.stripe.com/v1/transfers/' . rawurlencode($transferId), $stripeSecretKey);
    if ($resp['error'] !== null || $resp['httpCode'] < 200 || $resp['httpCode'] >= 300 || !is_array($resp['data'])) {
        return ['exists' => false, 'amountCents' => 0, 'reversedCents' => 0, 'reversibleCents' => 0];
    }
    $amountCents = max(0, (int) ($resp['data']['amount'] ?? 0));
    $reversedCents = max(0, (int) ($resp['data']['amount_reversed'] ?? 0));
    return [
        'exists' => true,
        'amountCents' => $amountCents,
        'reversedCents' => $reversedCents,
        'reversibleCents' => max(0, $amountCents - $reversedCents),
    ];
}

if ($action === 'get_financial_state') {
    $restoTrInfo = inspectStripeTransfer($restoTransferId, $stripeSecretKey);
    $driverTrInfo = inspectStripeTransfer($driverTransferId, $stripeSecretKey);

    $amountReceivedCents = $piInfo ? (int) $piInfo['amountReceived'] : 0;
    $amountRefundedCents = $piInfo ? (int) $piInfo['amountRefunded'] : (int) round((fsNum($f, 'refundedAmount') ?? 0.0) * 100);
    $refundableCents = ($piInfo && $piInfo['status'] === 'succeeded')
        ? max(0, $amountReceivedCents - $amountRefundedCents)
        : 0;

    sendJsonResponse(200, [
        'success' => true,
        'orderId' => $orderId,
        'orderStatus' => (int) (fsNum($f, 'status') ?? 0),
        'orderTotalEur' => $split['totalEur'],
        'foodAmountEur' => $split['foodAmountEur'],
        'deliveryFeeEur' => $split['driverEur'],
        'hasLivePaymentIntent' => $hasLivePi,
        'piStatus' => $piInfo['status'] ?? ($piId !== '' ? 'mock' : 'none'),
        'hasLegacyTransferData' => $piInfo ? (bool) $piInfo['hasLegacyTransferData'] : false,
        'amountReceivedEur' => round($amountReceivedCents / 100.0, 2),
        'amountRefundedEur' => round($amountRefundedCents / 100.0, 2),
        'refundableRemainingEur' => round($refundableCents / 100.0, 2),
        'disputed' => $piInfo ? (bool) $piInfo['disputed'] : false,
        'payoutHold' => $payoutHold,
        'payoutHoldReason' => $payoutHoldReason,
        'restaurantDefaultEur' => $split['restaurantEur'],
        'restaurantPaid' => $restoPaid,
        'restaurantHasStripeAccount' => $hasValidRestoAcct,
        'restaurantStripeAccountId' => $hasValidRestoAcct ? $restoAcctId : null,
        'restaurantStripeTransferId' => $restoTransferId !== '' ? $restoTransferId : null,
        'restaurantTransferredEur' => round($restoTrInfo['amountCents'] / 100.0, 2),
        'restaurantReversedEur' => round($restoTrInfo['reversedCents'] / 100.0, 2),
        'restaurantReversibleRemainingEur' => round($restoTrInfo['reversibleCents'] / 100.0, 2),
        'restaurantTransferStatus' => $restoTransferStatus !== '' ? $restoTransferStatus : null,
        'driverDefaultEur' => $split['driverEur'],
        'driverPaid' => $driverPaid,
        'driverStripeTransferId' => $driverTransferId !== '' ? $driverTransferId : null,
        'driverTransferredEur' => round($driverTrInfo['amountCents'] / 100.0, 2),
        'driverReversedEur' => round($driverTrInfo['reversedCents'] / 100.0, 2),
        'driverReversibleRemainingEur' => round($driverTrInfo['reversibleCents'] / 100.0, 2),
        'driverTransferStatus' => $driverTransferStatus !== '' ? $driverTransferStatus : null,
        'platformCommissionPercent' => $split['platformCommissionPercent'],
    ]);
}

if ($action === 'set_hold') {
    $hold = !empty($input['hold']) && $input['hold'] !== 'false';
    $reason = mb_substr(trim((string) ($input['reason'] ?? '')), 0, 300);

    $fields = [
        'payoutHold' => ['booleanValue' => $hold],
        'payoutHoldReason' => $hold ? ['stringValue' => $reason] : ['nullValue' => null],
        'payoutHoldAt' => $hold ? ['timestampValue' => gmdate('Y-m-d\TH:i:s\Z')] : ['nullValue' => null],
    ];
    $mask = ['payoutHold', 'payoutHoldReason', 'payoutHoldAt'];

    if (!$restoPaid) {
        if ($hold) {
            $fields['restaurantTransferStatus'] = ['stringValue' => 'on_hold'];
            $mask[] = 'restaurantTransferStatus';
        } elseif ($restoTransferStatus === 'on_hold') {
            $fields['restaurantTransferStatus'] = ['stringValue' => ($restoTransferId !== '' ? 'transferred_escrow' : 'scheduled')];
            $mask[] = 'restaurantTransferStatus';
        }
    }

    $patchResp = firestorePatchFields($firebaseProjectId, 'orders', $orderId, $adminToken, $fields, $mask);
    if ($patchResp['httpCode'] < 200 || $patchResp['httpCode'] >= 300) {
        sendJsonResponse(500, ['success' => false, 'error' => 'Échec mise à jour du gel dans Firestore.']);
    }

    sendJsonResponse(200, [
        'success' => true,
        'orderId' => $orderId,
        'payoutHold' => $hold,
        'payoutHoldReason' => $hold ? $reason : '',
    ]);
}

if ($action === 'refund_customer') {
    if (!$hasLivePi || $piInfo === null) {
        sendJsonResponse(400, ['success' => false, 'error' => 'Aucun paiement Stripe réel associé à cette commande.']);
    }
    if ($piInfo['status'] !== 'succeeded') {
        sendJsonResponse(409, [
            'success' => false,
            'error' => 'Impossible de rembourser : le paiement n\'est pas encaissé (statut Stripe : ' . $piInfo['status'] . ').',
        ]);
    }

    $amountReceivedCents = (int) $piInfo['amountReceived'];
    $alreadyRefundedCents = (int) $piInfo['amountRefunded'];
    $refundableCents = max(0, $amountReceivedCents - $alreadyRefundedCents);
    if ($refundableCents <= 0) {
        sendJsonResponse(409, ['success' => false, 'error' => 'Cette commande a déjà été intégralement remboursée.']);
    }

    $requestedEur = isset($input['amountEur']) && is_numeric($input['amountEur'])
        ? round(floatval($input['amountEur']), 2)
        : 0.0;
    $refundCents = ($requestedEur > 0.0) ? (int) round($requestedEur * 100) : $refundableCents;
    if ($refundCents <= 0 || $refundCents > $refundableCents) {
        sendJsonResponse(400, [
            'success' => false,
            'error' => 'Montant de remboursement invalide (restant remboursable : '
                . number_format($refundableCents / 100.0, 2, ',', ' ') . ' €).',
        ]);
    }

    $rawReason = trim((string) ($input['reason'] ?? 'requested_by_customer'));
    $reason = in_array($rawReason, ['requested_by_customer', 'duplicate', 'fraudulent'], true)
        ? $rawReason
        : 'requested_by_customer';
    $note = mb_substr(trim((string) ($input['note'] ?? '')), 0, 300);
    $holdResto = !array_key_exists('holdRestaurantPayout', $input) || ($input['holdRestaurantPayout'] !== false && $input['holdRestaurantPayout'] !== 'false');

    $refundParams = [
        'payment_intent' => $piId,
        'amount' => $refundCents,
        'reason' => $reason,
        'metadata[orderId]' => $orderId,
        'metadata[adminUid]' => $adminUid,
    ];
    if ($note !== '') {
        $refundParams['metadata[note]'] = $note;
    }

    $stripeResp = stripePost('https://api.stripe.com/v1/refunds', $stripeSecretKey, $refundParams);
    $respData = $stripeResp['data'] ?? [];
    if ($stripeResp['error'] !== null || $stripeResp['httpCode'] < 200 || $stripeResp['httpCode'] >= 300 || empty($respData['id'])) {
        $msg = (string) ($respData['error']['message'] ?? ($stripeResp['error'] ?? 'Échec du remboursement Stripe.'));
        sendJsonResponse(400, ['success' => false, 'error' => $msg]);
    }

    $refundId = (string) $respData['id'];
    $newTotalRefundedCents = $alreadyRefundedCents + $refundCents;
    $newTotalRefundedEur = round($newTotalRefundedCents / 100.0, 2);
    $isFullRefund = ($newTotalRefundedCents >= $amountReceivedCents);

    $fields = [
        'refundedAmount' => ['doubleValue' => floatval($newTotalRefundedEur)],
        'refundedAt' => ['timestampValue' => gmdate('Y-m-d\TH:i:s\Z')],
        'stripeRefundId' => ['stringValue' => $refundId],
        'paymentStatus' => ['stringValue' => $isFullRefund ? 'refunded' : 'partially_refunded'],
    ];
    $mask = ['refundedAmount', 'refundedAt', 'stripeRefundId', 'paymentStatus'];

    if ($holdResto && !$restoPaid) {
        $holdMsg = $note !== ''
            ? $note
            : ('Remboursement client (' . number_format($newTotalRefundedEur, 2, ',', ' ') . ' €)');
        $fields['payoutHold'] = ['booleanValue' => true];
        $fields['payoutHoldReason'] = ['stringValue' => $holdMsg];
        $fields['payoutHoldAt'] = ['timestampValue' => gmdate('Y-m-d\TH:i:s\Z')];
        $fields['restaurantTransferStatus'] = ['stringValue' => 'blocked_refund_or_dispute'];
        array_push($mask, 'payoutHold', 'payoutHoldReason', 'payoutHoldAt', 'restaurantTransferStatus');
    }

    firestorePatchFields($firebaseProjectId, 'orders', $orderId, $adminToken, $fields, $mask);

    sendJsonResponse(200, [
        'success' => true,
        'orderId' => $orderId,
        'refundId' => $refundId,
        'refundedNowEur' => round($refundCents / 100.0, 2),
        'totalRefundedEur' => $newTotalRefundedEur,
        'isFullRefund' => $isFullRefund,
    ]);
}

if ($action === 'transfer_restaurant_adjusted') {
    if ($restoPaid || $restoTransferId !== '') {
        sendJsonResponse(409, ['success' => false, 'error' => 'Un transfert restaurant existe déjà pour cette commande.']);
    }
    if (!$hasValidRestoAcct) {
        sendJsonResponse(400, ['success' => false, 'error' => 'Ce restaurant n\'a pas de compte Stripe Connect valide (acct_...).']);
    }
    if (!$hasLivePi || $piInfo === null) {
        sendJsonResponse(400, ['success' => false, 'error' => 'Aucun PaymentIntent Stripe réel sur cette commande.']);
    }
    if ($piInfo['hasLegacyTransferData']) {
        sendJsonResponse(409, ['success' => false, 'error' => 'Ancien paiement Destination Charge déjà routé vers le restaurant.']);
    }
    if ($piInfo['status'] !== 'succeeded') {
        sendJsonResponse(409, ['success' => false, 'error' => 'Le paiement client n\'est pas au statut succeeded.']);
    }

    $requestedEur = isset($input['amountEur']) && is_numeric($input['amountEur'])
        ? round(floatval($input['amountEur']), 2)
        : 0.0;
    $amountCents = (int) round($requestedEur * 100);
    $driverTrInfo = inspectStripeTransfer($driverTransferId, $stripeSecretKey);
    $driverNetCents = max(0, $driverTrInfo['amountCents'] - $driverTrInfo['reversedCents']);
    $maxAllowedCents = max(0, ((int) $piInfo['amountReceived']) - ((int) $piInfo['amountRefunded']) - $driverNetCents);

    if ($amountCents <= 0 || $amountCents > $maxAllowedCents) {
        sendJsonResponse(400, [
            'success' => false,
            'error' => 'Montant ajusté invalide (maximum disponible après remboursement et livreur : '
                . number_format($maxAllowedCents / 100.0, 2, ',', ' ') . ' €).',
        ]);
    }

    $schedResp = ensureRestaurantManualPayoutSchedule($restoAcctId, $stripeSecretKey);
    if (!$schedResp['ok']) {
        sendJsonResponse(400, [
            'success' => false,
            'error' => 'Impossible de verrouiller le mode manuel sur le compte restaurant : ' . (string) ($schedResp['error'] ?? 'erreur inconnue'),
        ]);
    }

    $note = mb_substr(trim((string) ($input['note'] ?? '')), 0, 300);
    $cleanAlnum = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $orderId));
    $shortId = strlen($cleanAlnum) >= 8 ? substr($cleanAlnum, 0, 8) : strtoupper($orderId);

    $transferFields = [
        'amount' => $amountCents,
        'currency' => 'eur',
        'destination' => $restoAcctId,
        'transfer_group' => $piInfo['transferGroup'] !== '' ? $piInfo['transferGroup'] : ('order_' . $orderId),
        'description' => 'OpenFood - Règlement ajusté restaurant commande #' . $shortId . ' (séquestre J+5)',
        'metadata[orderId]' => $orderId,
        'metadata[restaurantId]' => $restoId,
        'metadata[transferType]' => 'restaurant_adjusted',
        'metadata[adminUid]' => $adminUid,
    ];
    if ($piInfo['chargeId'] !== '') {
        $transferFields['source_transaction'] = $piInfo['chargeId'];
    }
    if ($note !== '') {
        $transferFields['metadata[note]'] = $note;
    }

    $stripeResp = stripePost(
        'https://api.stripe.com/v1/transfers',
        $stripeSecretKey,
        $transferFields,
        ['Idempotency-Key: order_restaurant_adjusted_' . $orderId . '_' . $amountCents]
    );
    $respData = $stripeResp['data'] ?? [];
    if ($stripeResp['error'] !== null || $stripeResp['httpCode'] < 200 || $stripeResp['httpCode'] >= 300 || empty($respData['id'])) {
        $msg = (string) ($respData['error']['message'] ?? ($stripeResp['error'] ?? 'Échec du transfert ajusté Stripe.'));
        sendJsonResponse(400, ['success' => false, 'error' => $msg]);
    }

    $transferId = (string) $respData['id'];
    $adjustedEur = round($amountCents / 100.0, 2);
    $nowIso = gmdate('Y-m-d\TH:i:s\Z');

    firestorePatchFields(
        $firebaseProjectId,
        'orders',
        $orderId,
        $adminToken,
        [
            'restaurantPaid' => ['booleanValue' => false],
            'restaurantTransferredAt' => ['timestampValue' => $nowIso],
            'restaurantAmount' => ['doubleValue' => floatval($adjustedEur)],
            'restaurantStripeTransferId' => ['stringValue' => $transferId],
            'restaurantTransferStatus' => ['stringValue' => 'transferred_escrow'],
            'payoutHold' => ['booleanValue' => false],
            'payoutHoldReason' => ['nullValue' => null],
            'payoutHoldAt' => ['nullValue' => null],
            'stripeConnectMode' => ['stringValue' => 'separate_charges_and_transfers'],
        ],
        [
            'restaurantPaid',
            'restaurantTransferredAt',
            'restaurantAmount',
            'restaurantStripeTransferId',
            'restaurantTransferStatus',
            'payoutHold',
            'payoutHoldReason',
            'payoutHoldAt',
            'stripeConnectMode',
        ]
    );

    sendJsonResponse(200, [
        'success' => true,
        'orderId' => $orderId,
        'transferId' => $transferId,
        'status' => 'transferred_escrow',
        'amountEur' => $adjustedEur,
        'destination' => $restoAcctId,
    ]);
}

if ($action === 'reverse_transfer') {
    $target = trim((string) ($input['target'] ?? 'restaurant'));
    if (!in_array($target, ['restaurant', 'driver'], true)) {
        sendJsonResponse(400, ['success' => false, 'error' => 'Cible invalide (restaurant ou driver requis).']);
    }

    $targetTransferId = ($target === 'restaurant') ? $restoTransferId : $driverTransferId;
    if ($targetTransferId === '' || !preg_match('/^tr_[A-Za-z0-9]+$/', $targetTransferId)) {
        sendJsonResponse(400, ['success' => false, 'error' => 'Aucun transfert Stripe Connect enregistrable pour cette cible.']);
    }

    $trInfo = inspectStripeTransfer($targetTransferId, $stripeSecretKey);
    if (!$trInfo['exists']) {
        sendJsonResponse(404, ['success' => false, 'error' => 'Transfert Stripe introuvable (' . $targetTransferId . ').']);
    }
    if ($trInfo['reversibleCents'] <= 0) {
        sendJsonResponse(409, ['success' => false, 'error' => 'Ce transfert a déjà été entièrement repris.']);
    }

    $requestedEur = isset($input['amountEur']) && is_numeric($input['amountEur'])
        ? round(floatval($input['amountEur']), 2)
        : 0.0;
    $reverseCents = ($requestedEur > 0.0) ? (int) round($requestedEur * 100) : $trInfo['reversibleCents'];
    if ($reverseCents <= 0 || $reverseCents > $trInfo['reversibleCents']) {
        sendJsonResponse(400, [
            'success' => false,
            'error' => 'Montant de reprise invalide (maximum réversible : '
                . number_format($trInfo['reversibleCents'] / 100.0, 2, ',', ' ') . ' €).',
        ]);
    }

    $note = mb_substr(trim((string) ($input['note'] ?? '')), 0, 300);
    $revParams = [
        'amount' => $reverseCents,
        'description' => 'OpenFood - Reprise litige/remboursement commande ' . $orderId,
        'metadata[orderId]' => $orderId,
        'metadata[target]' => $target,
        'metadata[adminUid]' => $adminUid,
    ];
    if ($note !== '') {
        $revParams['metadata[note]'] = $note;
    }

    $stripeResp = stripePost(
        'https://api.stripe.com/v1/transfers/' . rawurlencode($targetTransferId) . '/reversals',
        $stripeSecretKey,
        $revParams
    );
    $respData = $stripeResp['data'] ?? [];
    if ($stripeResp['error'] !== null || $stripeResp['httpCode'] < 200 || $stripeResp['httpCode'] >= 300 || empty($respData['id'])) {
        $msg = (string) ($respData['error']['message'] ?? ($stripeResp['error'] ?? 'Échec de la reprise du transfert Stripe.'));
        sendJsonResponse(400, ['success' => false, 'error' => $msg]);
    }

    $reversalId = (string) $respData['id'];
    $newTotalReversedCents = $trInfo['reversedCents'] + $reverseCents;
    $newTotalReversedEur = round($newTotalReversedCents / 100.0, 2);
    $isFullReversal = ($newTotalReversedCents >= $trInfo['amountCents']);
    $newStatus = $isFullReversal ? 'reversed' : 'partially_reversed';

    if ($target === 'restaurant') {
        $fields = [
            'restaurantReversedAmount' => ['doubleValue' => floatval($newTotalReversedEur)],
            'restaurantTransferReversalId' => ['stringValue' => $reversalId],
            'restaurantTransferStatus' => ['stringValue' => $newStatus],
        ];
        $mask = ['restaurantReversedAmount', 'restaurantTransferReversalId', 'restaurantTransferStatus'];
    } else {
        $fields = [
            'driverReversedAmount' => ['doubleValue' => floatval($newTotalReversedEur)],
            'driverTransferReversalId' => ['stringValue' => $reversalId],
            'driverTransferStatus' => ['stringValue' => $newStatus],
        ];
        $mask = ['driverReversedAmount', 'driverTransferReversalId', 'driverTransferStatus'];
    }

    firestorePatchFields($firebaseProjectId, 'orders', $orderId, $adminToken, $fields, $mask);

    sendJsonResponse(200, [
        'success' => true,
        'orderId' => $orderId,
        'target' => $target,
        'reversalId' => $reversalId,
        'reversedNowEur' => round($reverseCents / 100.0, 2),
        'totalReversedEur' => $newTotalReversedEur,
        'isFullReversal' => $isFullReversal,
    ]);
}

sendJsonResponse(400, ['success' => false, 'error' => 'Action non supportée : ' . $action]);
