<?php
/**
 * OpenFood - Transfert Stripe Connect automatique vers le livreur au statut Livré (status == 3).
 * Mode : Separate Charges and Transfers.
 */

require_once __DIR__ . '/_stripe_config.php';
require_once __DIR__ . '/_stripe_helpers.php';

sendCorsAndJsonHeaders();
handlePreflight();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    sendJsonResponse(200, [
        'status' => 'online',
        'service' => 'OpenFood Driver Delivery Transfer API',
        'version' => '1.1',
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

$caller = requireAuthenticatedUser($firebaseWebApiKey);
$callerUid = $caller['uid'];

$input = readJsonOrPostInput();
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
    sendJsonResponse(404, ['success' => false, 'error' => 'Commande introuvable.']);
}
if ($orderResp['httpCode'] !== 200) {
    sendJsonResponse(500, ['success' => false, 'error' => 'Impossible de lire la commande.']);
}

$f = $orderResp['data']['fields'];
$orderStatus = (int) (fsNum($f, 'status') ?? 0);
$driverId = trim(fsStr($f, 'driverId') ?: fsStr($f, 'livreurId'));
$orderRestaurantId = trim(fsStr($f, 'restaurantId'));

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
$isDriver = ($driverId !== '' && $callerUid === $driverId);
$isRestoOwner = ($orderRestaurantId !== '' && (
    ($callerRestaurantId !== '' && $callerRestaurantId === $orderRestaurantId) ||
    ($restoOwnerId !== '' && $restoOwnerId === $callerUid)
));

if (!$isAdmin && !$isDriver && !$isRestoOwner) {
    sendJsonResponse(403, ['success' => false, 'error' => 'Accès refusé pour ce transfert livreur.']);
}
if ($orderStatus !== 3) {
    sendJsonResponse(409, ['success' => false, 'error' => 'La commande doit être au statut Livré (3) pour virer le livreur.']);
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

// Execute J+0 escrow transfer for the restaurant share into its manual-payout Express account
$existingRestoStatus = trim(fsStr($f, 'restaurantTransferStatus'));
$existingRestoPaid = fsBool($f, 'restaurantPaid');
$existingRestoTransferId = trim(fsStr($f, 'restaurantStripeTransferId'));
$piId = trim(fsStr($f, 'stripePaymentIntentId'));
$hasLivePi = ($piId !== '' && preg_match('/^pi_[A-Za-z0-9]+$/', $piId));

$piInfo = null;
$restoEscrowResult = null;
$needsRestoEscrow = (
    !$existingRestoPaid
    && $existingRestoTransferId === ''
    && !fsBool($f, 'payoutHold')
    && $split['restaurantCents'] > 0
    && $hasLivePi
);
if ($needsRestoEscrow) {
    $piInfo = stripeGetPaymentIntentChargeInfo($piId, $stripeSecretKey);
    if ($piInfo['ok']) {
        $restoEscrowResult = executeRestaurantEscrowTransferForOrder(
            $orderId,
            $f,
            $restoFields,
            $promoFields,
            $piInfo,
            $stripeSecretKey,
            $firebaseProjectId,
            $adminToken,
            'delivery_j0:' . $callerUid
        );
    } else {
        $restoEscrowResult = [
            'ok' => false,
            'status' => 'failed',
            'error' => 'Impossible de vérifier le paiement Stripe : ' . $piInfo['error'],
            'amountEur' => $split['restaurantEur'],
        ];
    }
}

$baseOrderPatch = [
    'stripeConnectMode' => ['stringValue' => 'separate_charges_and_transfers'],
    'restaurantAmount' => ['doubleValue' => floatval($split['restaurantEur'])],
    'platformShareAmount' => ['doubleValue' => floatval($split['platformGrossEur'])],
    'feeShareMode' => ['stringValue' => $split['feeShareMode']],
];
$baseMask = ['stripeConnectMode', 'restaurantAmount', 'platformShareAmount', 'feeShareMode'];
if ($promoId !== '' || trim(fsStr($f, 'promoFundedBy')) !== '') {
    $baseOrderPatch['promoFundedBy'] = ['stringValue' => $split['promoFundedBy']];
    $baseMask[] = 'promoFundedBy';
    if ($split['promoTarget'] !== '') {
        $baseOrderPatch['promoTarget'] = ['stringValue' => $split['promoTarget']];
        $baseMask[] = 'promoTarget';
    }
}

if ($restoEscrowResult === null && !$existingRestoPaid && $existingRestoTransferId === '' && $existingRestoStatus === '' && $split['restaurantCents'] > 0) {
    $baseOrderPatch['restaurantTransferStatus'] = ['stringValue' => 'scheduled'];
    $baseMask[] = 'restaurantTransferStatus';
}

$alreadyPaid = fsBool($f, 'driverPaid');
$existingDriverTransferId = trim(fsStr($f, 'driverStripeTransferId'));
if ($alreadyPaid || $existingDriverTransferId !== '') {
    firestorePatchFields($firebaseProjectId, 'orders', $orderId, $adminToken, $baseOrderPatch, $baseMask);
    sendJsonResponse(200, [
        'success' => true,
        'alreadyTransferred' => true,
        'transferred' => false,
        'transferId' => $existingDriverTransferId !== '' ? $existingDriverTransferId : null,
        'amountEur' => $split['driverEur'],
        'restaurantEscrow' => $restoEscrowResult,
    ]);
}

if (fsBool($f, 'payoutHold')) {
    $baseOrderPatch['driverTransferStatus'] = ['stringValue' => 'on_hold'];
    $baseMask[] = 'driverTransferStatus';
    firestorePatchFields($firebaseProjectId, 'orders', $orderId, $adminToken, $baseOrderPatch, $baseMask);
    sendJsonResponse(200, [
        'success' => true,
        'transferred' => false,
        'skipped' => true,
        'reason' => 'order_on_hold',
        'restaurantEscrow' => $restoEscrowResult,
    ]);
}

if ($driverId === '') {
    $baseOrderPatch['driverTransferStatus'] = ['stringValue' => 'skipped'];
    $baseMask[] = 'driverTransferStatus';
    firestorePatchFields($firebaseProjectId, 'orders', $orderId, $adminToken, $baseOrderPatch, $baseMask);
    sendJsonResponse(200, [
        'success' => true,
        'transferred' => false,
        'skipped' => true,
        'reason' => 'no_driver_assigned',
        'restaurantEscrow' => $restoEscrowResult,
    ]);
}

if ($split['driverCents'] <= 0) {
    $baseOrderPatch['driverPayout'] = ['doubleValue' => 0.0];
    $baseOrderPatch['driverTransferStatus'] = ['stringValue' => 'skipped'];
    $baseMask[] = 'driverPayout';
    $baseMask[] = 'driverTransferStatus';
    firestorePatchFields($firebaseProjectId, 'orders', $orderId, $adminToken, $baseOrderPatch, $baseMask);
    sendJsonResponse(200, [
        'success' => true,
        'transferred' => false,
        'skipped' => true,
        'reason' => 'zero_delivery_fee',
        'restaurantEscrow' => $restoEscrowResult,
    ]);
}

if (!$hasLivePi) {
    $baseOrderPatch['driverPayout'] = ['doubleValue' => floatval($split['driverEur'])];
    $baseOrderPatch['driverTransferStatus'] = ['stringValue' => 'skipped'];
    $baseMask[] = 'driverPayout';
    $baseMask[] = 'driverTransferStatus';
    firestorePatchFields($firebaseProjectId, 'orders', $orderId, $adminToken, $baseOrderPatch, $baseMask);
    sendJsonResponse(200, [
        'success' => true,
        'transferred' => false,
        'skipped' => true,
        'reason' => 'mock_or_missing_payment_intent',
        'restaurantEscrow' => $restoEscrowResult,
    ]);
}

$driverDoc = firestoreGetDocument($firebaseProjectId, 'users', $driverId, $adminToken);
$driverFields = ($driverDoc['httpCode'] === 200 && is_array($driverDoc['data']['fields'] ?? null))
    ? $driverDoc['data']['fields']
    : [];
$driverStripeAccountId = trim(fsStr($driverFields, 'stripeAccountId'));

if (!preg_match('/^acct_[A-Za-z0-9]+$/', $driverStripeAccountId)) {
    $baseOrderPatch['driverPayout'] = ['doubleValue' => floatval($split['driverEur'])];
    $baseOrderPatch['driverTransferStatus'] = ['stringValue' => 'pending_account'];
    $baseMask[] = 'driverPayout';
    $baseMask[] = 'driverTransferStatus';
    firestorePatchFields($firebaseProjectId, 'orders', $orderId, $adminToken, $baseOrderPatch, $baseMask);
    sendJsonResponse(200, [
        'success' => true,
        'transferred' => false,
        'skipped' => true,
        'reason' => 'no_driver_stripe_account',
        'amountEur' => $split['driverEur'],
        'restaurantEscrow' => $restoEscrowResult,
    ]);
}

if ($piInfo === null) {
    $piInfo = stripeGetPaymentIntentChargeInfo($piId, $stripeSecretKey);
}
if (!$piInfo['ok']) {
    sendJsonResponse(500, ['success' => false, 'error' => 'Impossible de vérifier le paiement Stripe : ' . $piInfo['error'], 'restaurantEscrow' => $restoEscrowResult]);
}
if ($piInfo['status'] !== 'succeeded' || $piInfo['amountRefunded'] > 0 || $piInfo['disputed']) {
    $baseOrderPatch['driverPayout'] = ['doubleValue' => floatval($split['driverEur'])];
    $baseOrderPatch['driverTransferStatus'] = ['stringValue' => 'skipped'];
    $baseMask[] = 'driverPayout';
    $baseMask[] = 'driverTransferStatus';
    firestorePatchFields($firebaseProjectId, 'orders', $orderId, $adminToken, $baseOrderPatch, $baseMask);
    sendJsonResponse(409, [
        'success' => false,
        'error' => 'Paiement non éligible au virement livreur (statut Stripe : ' . $piInfo['status'] . ').',
    ]);
}

$cleanAlnum = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $orderId));
$shortId = strlen($cleanAlnum) >= 8 ? substr($cleanAlnum, 0, 8) : strtoupper($orderId);

$transferFields = [
    'amount' => $split['driverCents'],
    'currency' => 'eur',
    'destination' => $driverStripeAccountId,
    'transfer_group' => $piInfo['transferGroup'] !== '' ? $piInfo['transferGroup'] : ('order_' . $orderId),
    'description' => 'OpenFood - Livraison commande #' . $shortId,
    'metadata[orderId]' => $orderId,
    'metadata[driverId]' => $driverId,
    'metadata[transferType]' => 'driver_delivery',
    'metadata[deliveryFeeCents]' => (string) $split['driverCents'],
    'metadata[triggeredByUid]' => $callerUid,
];

if (!$piInfo['hasLegacyTransferData'] && $piInfo['chargeId'] !== '' && $split['driverCents'] <= $split['totalCents']) {
    $transferFields['source_transaction'] = $piInfo['chargeId'];
}

$stripeResp = stripePost(
    'https://api.stripe.com/v1/transfers',
    $stripeSecretKey,
    $transferFields,
    ['Idempotency-Key: order_driver_transfer_' . $orderId]
);

if ($stripeResp['error'] !== null) {
    $baseOrderPatch['driverPayout'] = ['doubleValue' => floatval($split['driverEur'])];
    $baseOrderPatch['driverTransferStatus'] = ['stringValue' => 'failed'];
    $baseMask[] = 'driverPayout';
    $baseMask[] = 'driverTransferStatus';
    firestorePatchFields($firebaseProjectId, 'orders', $orderId, $adminToken, $baseOrderPatch, $baseMask);
    sendJsonResponse(500, ['success' => false, 'error' => 'Erreur réseau Stripe : ' . $stripeResp['error']]);
}

$httpCode = $stripeResp['httpCode'];
$respData = $stripeResp['data'] ?? [];
if ($httpCode < 200 || $httpCode >= 300 || empty($respData['id'])) {
    $stripeCode = (string) ($respData['error']['code'] ?? '');
    $stripeMsg = (string) ($respData['error']['message'] ?? 'Échec du transfert livreur Stripe.');
    $friendly = $stripeCode === 'balance_insufficient'
        ? "Solde Stripe insuffisant pour le virement livreur ({$stripeMsg})."
        : ($stripeCode !== '' ? "Erreur Stripe ({$stripeCode}) : {$stripeMsg}" : $stripeMsg);

    $baseOrderPatch['driverPayout'] = ['doubleValue' => floatval($split['driverEur'])];
    $baseOrderPatch['driverTransferStatus'] = ['stringValue' => 'failed'];
    $baseMask[] = 'driverPayout';
    $baseMask[] = 'driverTransferStatus';
    firestorePatchFields($firebaseProjectId, 'orders', $orderId, $adminToken, $baseOrderPatch, $baseMask);

    sendJsonResponse(400, [
        'success' => false,
        'error' => $friendly,
        'stripeCode' => $stripeCode,
    ]);
}

$transferId = (string) $respData['id'];
$paidAtIso = gmdate('Y-m-d\TH:i:s\Z');

$baseOrderPatch['driverPaid'] = ['booleanValue' => true];
$baseOrderPatch['driverPaidAt'] = ['timestampValue' => $paidAtIso];
$baseOrderPatch['driverPayout'] = ['doubleValue' => floatval($split['driverEur'])];
$baseOrderPatch['driverStripeTransferId'] = ['stringValue' => $transferId];
$baseOrderPatch['driverTransferStatus'] = ['stringValue' => 'transferred'];
array_push($baseMask, 'driverPaid', 'driverPaidAt', 'driverPayout', 'driverStripeTransferId', 'driverTransferStatus');

firestorePatchFields($firebaseProjectId, 'orders', $orderId, $adminToken, $baseOrderPatch, $baseMask);

sendJsonResponse(200, [
    'success' => true,
    'transferred' => true,
    'transferId' => $transferId,
    'orderId' => $orderId,
    'driverId' => $driverId,
    'destination' => $driverStripeAccountId,
    'amountEur' => $split['driverEur'],
    'amountCents' => $split['driverCents'],
    'restaurantEscrow' => $restoEscrowResult,
]);
