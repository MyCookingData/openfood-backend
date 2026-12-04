<?php
/**
 * OpenFood - API Création PaymentIntent Stripe (v3.1 - Separate Charges and Transfers + Financement Promo)
 */

require_once __DIR__ . '/_stripe_config.php';
require_once __DIR__ . '/_stripe_helpers.php';

sendCorsAndJsonHeaders();
handlePreflight();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    sendJsonResponse(200, [
        'status' => 'online',
        'service' => 'OpenFood Stripe Payment API',
        'version' => '3.1',
        'stripeConnect' => true,
        'connectMode' => 'separate_charges_and_transfers',
        'promoFundingSupported' => true,
        'defaultSplit' => '78% products restaurant (J+5) / 100% delivery driver (on delivery) / platform remainder',
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    sendJsonResponse(405, ['success' => false, 'error' => 'Méthode non autorisée. Utilisez POST.']);
}

$input = readJsonOrPostInput();
$amount = isset($input['amount']) ? floatval($input['amount']) : 0.0;
$restaurantId = isset($input['restaurantId']) ? trim((string) $input['restaurantId']) : '';
$userId = isset($input['userId']) ? trim((string) $input['userId']) : 'anonymous';
if ($userId === '') {
    $userId = 'anonymous';
}

if ($amount <= 0 || $amount > 10000 || $restaurantId === '') {
    sendJsonResponse(400, ['success' => false, 'error' => 'Montant valide et restaurantId requis.']);
}

$amountInCents = (int) round($amount * 100);
if ($amountInCents <= 0) {
    sendJsonResponse(400, ['success' => false, 'error' => 'Montant invalide.']);
}
$safeTotal = $amountInCents / 100.0;

// Authoritative server-side lookup of the restaurant's Stripe Connect account ID & fee-sharing rule in Firestore
$stripeAccountId = '';
$feeShareMode = 'commission';
$platformCommissionPercent = 22.0;
$platformCommissionFixed = 0.0;
$stripeFeeMode = 'platform';
$restaurantReceivesDeliveryFee = false;

$restoResp = firestoreGetDocument($firebaseProjectId, 'restaurants', $restaurantId);
if ($restoResp['httpCode'] === 200 && is_array($restoResp['data']['fields'] ?? null)) {
    $f = $restoResp['data']['fields'];
    $candidate = trim(fsStr($f, 'stripeAccountId'));
    if (preg_match('/^acct_[A-Za-z0-9]+$/', $candidate)) {
        $stripeAccountId = $candidate;
    }

    $rawMode = trim(fsStr($f, 'feeShareMode'));
    if (in_array($rawMode, ['food_only', 'commission', 'full_total'], true)) {
        $feeShareMode = $rawMode;
    }

    $rawPercent = fsNum($f, 'platformCommissionPercent');
    if ($rawPercent !== null && is_finite($rawPercent)) {
        $platformCommissionPercent = max(0.0, min(100.0, $rawPercent));
    }

    $rawFixed = fsNum($f, 'platformCommissionFixed');
    if ($rawFixed !== null && is_finite($rawFixed)) {
        $platformCommissionFixed = max(0.0, round($rawFixed, 2));
    }

    $rawStripeFeeMode = trim(fsStr($f, 'stripeFeeMode'));
    if (in_array($rawStripeFeeMode, ['platform', 'split_50', 'restaurant'], true)) {
        $stripeFeeMode = $rawStripeFeeMode;
    }

    $restaurantReceivesDeliveryFee = fsBool($f, 'restaurantReceivesDeliveryFee');
}

$deliveryFee = (isset($input['deliveryFee']) && is_numeric($input['deliveryFee']))
    ? max(0.0, round(floatval($input['deliveryFee']), 2))
    : 0.0;
$managementFee = (isset($input['managementFee']) && is_numeric($input['managementFee']))
    ? max(0.0, round(floatval($input['managementFee']), 2))
    : 0.0;
$smallOrderFee = (isset($input['smallOrderFee']) && is_numeric($input['smallOrderFee']))
    ? max(0.0, round(floatval($input['smallOrderFee']), 2))
    : 0.0;
$discountAmount = (isset($input['discountAmount']) && is_numeric($input['discountAmount']))
    ? max(0.0, round(floatval($input['discountAmount']), 2))
    : 0.0;

$promoCodeId = isset($input['promoCodeId']) ? trim((string) $input['promoCodeId']) : '';
$promoTarget = isset($input['promoTarget']) ? trim((string) $input['promoTarget']) : '';
$promoFundedBy = isset($input['promoFundedBy']) ? trim((string) $input['promoFundedBy']) : '';

if ($promoCodeId !== '' && preg_match('/^[A-Za-z0-9_\-]+$/', $promoCodeId)) {
    $promoResp = firestoreGetDocument($firebaseProjectId, 'promo_codes', $promoCodeId);
    if ($promoResp['httpCode'] === 200 && is_array($promoResp['data']['fields'] ?? null)) {
        $pf = $promoResp['data']['fields'];
        $dbTarget = trim(fsStr($pf, 'discountTarget'));
        if ($dbTarget !== '') {
            $promoTarget = $dbTarget;
        }
        $dbFunded = trim(fsStr($pf, 'fundedBy'));
        if ($dbFunded !== '') {
            $promoFundedBy = $dbFunded;
        }
    }
}

$isDeliveryPromo = ($promoTarget === 'delivery_fee');
if ($isDeliveryPromo) {
    $promoFundedBy = 'openfood';
} elseif (!in_array($promoFundedBy, ['openfood', 'shared', 'restaurant'], true)) {
    $promoFundedBy = 'shared';
}

$hasExplicitSubtotal = isset($input['subtotalAmount']) && is_numeric($input['subtotalAmount']) && floatval($input['subtotalAmount']) > 0;
$hasExplicitFoodAmount = isset($input['restaurantAmount']) && is_numeric($input['restaurantAmount']);

if ($hasExplicitSubtotal) {
    $foodGrossAmount = max(0.0, round(floatval($input['subtotalAmount']), 2));
    $foodNetDiscount = $isDeliveryPromo ? 0.0 : min($foodGrossAmount, $discountAmount);
    $foodAmount = max(0.0, round($foodGrossAmount - $foodNetDiscount, 2));
} elseif ($hasExplicitFoodAmount) {
    $foodAmount = max(0.0, min($safeTotal, round(floatval($input['restaurantAmount']), 2)));
    $foodGrossAmount = $isDeliveryPromo ? $foodAmount : round($foodAmount + $discountAmount, 2);
} else {
    $inferredNet = max(0.0, round($safeTotal - $deliveryFee - $managementFee - $smallOrderFee, 2));
    $foodAmount = $inferredNet;
    $foodGrossAmount = $isDeliveryPromo ? $inferredNet : round($inferredNet + $discountAmount, 2);
}

$estimatedStripeFee = min($safeTotal, round(($safeTotal * 0.015) + 0.25, 2));
if ($stripeFeeMode === 'split_50') {
    $restaurantStripeFee = round($estimatedStripeFee * 0.5, 2);
} elseif ($stripeFeeMode === 'restaurant') {
    $restaurantStripeFee = $estimatedStripeFee;
} else {
    $restaurantStripeFee = 0.0;
}

$deliveryToRestaurant = $restaurantReceivesDeliveryFee ? $deliveryFee : 0.0;
if ($feeShareMode === 'full_total') {
    $commissionEur = 0.0;
    $baseRestaurant = $safeTotal;
} elseif ($promoFundedBy === 'openfood' && $discountAmount > 0.0) {
    $commissionEur = ($feeShareMode === 'commission')
        ? round(($foodGrossAmount * ($platformCommissionPercent / 100.0)) + $platformCommissionFixed, 2)
        : 0.0;
    $baseRestaurant = max(0.0, $foodGrossAmount - $commissionEur) + $deliveryToRestaurant;
} elseif ($promoFundedBy === 'restaurant' && $discountAmount > 0.0) {
    $commissionEur = ($feeShareMode === 'commission')
        ? round(($foodGrossAmount * ($platformCommissionPercent / 100.0)) + $platformCommissionFixed, 2)
        : 0.0;
    $baseRestaurant = max(0.0, $foodGrossAmount - $commissionEur - $discountAmount) + $deliveryToRestaurant;
} else {
    $commissionEur = ($feeShareMode === 'commission')
        ? round(($foodAmount * ($platformCommissionPercent / 100.0)) + $platformCommissionFixed, 2)
        : 0.0;
    $baseRestaurant = max(0.0, $foodAmount - $commissionEur) + $deliveryToRestaurant;
}

if ($promoFundedBy === 'openfood') {
    $restaurantTransferEur = max(0.0, round($baseRestaurant - $restaurantStripeFee, 2));
    $restaurantCents = max(0, (int) round($restaurantTransferEur * 100));
} else {
    $restaurantTransferEur = max(0.0, min($safeTotal, round($baseRestaurant - $restaurantStripeFee, 2)));
    $restaurantCents = max(0, min($amountInCents, (int) round($restaurantTransferEur * 100)));
}
$driverDeliveryFeeCents = ($restaurantReceivesDeliveryFee) ? 0 : max(0, (int) round($deliveryFee * 100));
$platformShareCents = $amountInCents - $restaurantCents - $driverDeliveryFeeCents;
if ($promoFundedBy !== 'openfood') {
    $platformShareCents = max(0, $platformShareCents);
}
$requiresPlatformBalanceFunding = (($restaurantCents + $driverDeliveryFeeCents) > $amountInCents);
$commissionCents = (int) round($commissionEur * 100);
$restaurantStripeFeeCents = (int) round($restaurantStripeFee * 100);

$postFields = [
    'amount' => $amountInCents,
    'currency' => 'eur',
    'capture_method' => 'manual',
    'metadata[restaurantId]' => $restaurantId,
    'metadata[userId]' => $userId,
    'metadata[source]' => 'openfood_mobile_app',
    'metadata[connectMode]' => 'separate_charges_and_transfers',
    'metadata[feeShareMode]' => $feeShareMode,
    'metadata[stripeFeeMode]' => $stripeFeeMode,
    'metadata[foodGrossAmountCents]' => (string) ((int) round($foodGrossAmount * 100)),
    'metadata[foodAmountCents]' => (string) ((int) round($foodAmount * 100)),
    'metadata[discountCents]' => (string) ((int) round($discountAmount * 100)),
    'metadata[promoFundedBy]' => $promoFundedBy,
    'metadata[commissionCents]' => (string) $commissionCents,
    'metadata[restaurantStripeFeeCents]' => (string) $restaurantStripeFeeCents,
    'metadata[restaurantAmountCents]' => (string) $restaurantCents,
    'metadata[driverDeliveryFeeCents]' => (string) $driverDeliveryFeeCents,
    'metadata[platformShareCents]' => (string) $platformShareCents,
    'metadata[requiresPlatformBalanceFunding]' => $requiresPlatformBalanceFunding ? 'true' : 'false',
];

if ($promoCodeId !== '') {
    $postFields['metadata[promoCodeId]'] = $promoCodeId;
}
if ($promoTarget !== '') {
    $postFields['metadata[promoTarget]'] = $promoTarget;
}

if ($stripeAccountId !== '') {
    $postFields['metadata[restaurantStripeAccountId]'] = $stripeAccountId;
}
if (!$hasExplicitFoodAmount && !$hasExplicitSubtotal) {
    $postFields['metadata[legacySplitFallback]'] = 'true';
}

foreach (['deliveryFee' => 'deliveryFeeCents', 'managementFee' => 'managementFeeCents', 'smallOrderFee' => 'smallOrderFeeCents'] as $field => $metaKey) {
    if (isset($input[$field]) && is_numeric($input[$field])) {
        $postFields["metadata[$metaKey]"] = (string) max(0, (int) round(floatval($input[$field]) * 100));
    }
}

$stripeResp = stripePost('https://api.stripe.com/v1/payment_intents', $stripeSecretKey, $postFields);
if ($stripeResp['error'] !== null) {
    sendJsonResponse(500, ['success' => false, 'error' => 'Erreur réseau Stripe : ' . $stripeResp['error']]);
}

$httpCode = $stripeResp['httpCode'];
$responseData = $stripeResp['data'] ?? [];
if ($httpCode >= 200 && $httpCode < 300 && isset($responseData['client_secret'])) {
    sendJsonResponse(200, [
        'success' => true,
        'clientSecret' => $responseData['client_secret'],
        'paymentIntentId' => $responseData['id'],
        'connectMode' => 'separate_charges_and_transfers',
        'routedToRestaurant' => false,
        'restaurantTransferScheduled' => ($stripeAccountId !== '' && $restaurantCents > 0),
        'restaurantStripeAccountId' => $stripeAccountId !== '' ? $stripeAccountId : null,
        'restaurantAmountCents' => $restaurantCents,
        'driverDeliveryFeeCents' => $driverDeliveryFeeCents,
        'platformShareCents' => $platformShareCents,
        'feeShareMode' => $feeShareMode,
        'platformCommissionPercent' => $platformCommissionPercent,
        'promoFundedBy' => $promoFundedBy,
        'promoTarget' => $promoTarget,
        'requiresPlatformBalanceFunding' => $requiresPlatformBalanceFunding,
    ]);
}

$errorMsg = $responseData['error']['message'] ?? 'Échec de création du paiement Stripe.';
sendJsonResponse($httpCode ?: 400, [
    'success' => false,
    'error' => $errorMsg,
    'details' => $responseData,
]);
