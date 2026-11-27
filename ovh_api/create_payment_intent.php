<?php
/**
 * OpenFood - API Création PaymentIntent Stripe (v2.2 - 78% restaurant / 22% OpenFood + per-restaurant rules)
 */

require_once __DIR__ . '/_stripe_config.php';
require_once __DIR__ . '/_stripe_helpers.php';

sendCorsAndJsonHeaders();
handlePreflight();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    sendJsonResponse(200, [
        'status' => 'online',
        'service' => 'OpenFood Stripe Payment API',
        'version' => '2.2',
        'stripeConnect' => true,
        'defaultSplit' => '78% restaurant / 22% OpenFood + 100% service fees',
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

$hasExplicitFoodAmount = isset($input['restaurantAmount']) && is_numeric($input['restaurantAmount']);
$foodAmount = $hasExplicitFoodAmount
    ? max(0.0, min($safeTotal, round(floatval($input['restaurantAmount']), 2)))
    : $safeTotal;
$deliveryFee = (isset($input['deliveryFee']) && is_numeric($input['deliveryFee']))
    ? max(0.0, round(floatval($input['deliveryFee']), 2))
    : 0.0;

$estimatedStripeFee = min($safeTotal, round(($safeTotal * 0.015) + 0.25, 2));
if ($stripeFeeMode === 'split_50') {
    $restaurantStripeFee = round($estimatedStripeFee * 0.5, 2);
} elseif ($stripeFeeMode === 'restaurant') {
    $restaurantStripeFee = $estimatedStripeFee;
} else {
    $restaurantStripeFee = 0.0;
}

if ($feeShareMode === 'full_total') {
    $commissionEur = 0.0;
    $baseRestaurant = $safeTotal;
} else {
    $commissionEur = ($feeShareMode === 'commission')
        ? round(($foodAmount * ($platformCommissionPercent / 100.0)) + $platformCommissionFixed, 2)
        : 0.0;
    $baseRestaurant = $foodAmount - $commissionEur + ($restaurantReceivesDeliveryFee ? $deliveryFee : 0.0);
}

$restaurantTransferEur = max(0.0, min($safeTotal, round($baseRestaurant - $restaurantStripeFee, 2)));
$restaurantCents = max(0, min($amountInCents, (int) round($restaurantTransferEur * 100)));
$platformShareCents = $amountInCents - $restaurantCents;
$commissionCents = (int) round($commissionEur * 100);
$restaurantStripeFeeCents = (int) round($restaurantStripeFee * 100);

$postFields = [
    'amount' => $amountInCents,
    'currency' => 'eur',
    'capture_method' => 'manual',
    'metadata[restaurantId]' => $restaurantId,
    'metadata[userId]' => $userId,
    'metadata[source]' => 'openfood_mobile_app',
    'metadata[feeShareMode]' => $feeShareMode,
    'metadata[stripeFeeMode]' => $stripeFeeMode,
    'metadata[commissionCents]' => (string) $commissionCents,
    'metadata[restaurantStripeFeeCents]' => (string) $restaurantStripeFeeCents,
    'metadata[restaurantAmountCents]' => (string) $restaurantCents,
    'metadata[platformShareCents]' => (string) $platformShareCents,
];

$routedToRestaurant = false;
if ($stripeAccountId !== '') {
    $postFields['metadata[restaurantStripeAccountId]'] = $stripeAccountId;
    if (!$hasExplicitFoodAmount) {
        $postFields['metadata[legacySplitFallback]'] = 'true';
    }
    if ($restaurantCents > 0) {
        $postFields['transfer_data[destination]'] = $stripeAccountId;
        if ($restaurantCents < $amountInCents) {
            $postFields['transfer_data[amount]'] = $restaurantCents;
        }
        $routedToRestaurant = true;
    }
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
        'routedToRestaurant' => $routedToRestaurant,
        'restaurantStripeAccountId' => $routedToRestaurant ? $stripeAccountId : null,
        'restaurantAmountCents' => $restaurantCents,
        'platformShareCents' => $platformShareCents,
        'feeShareMode' => $feeShareMode,
        'platformCommissionPercent' => $platformCommissionPercent,
    ]);
}

$errorMsg = $responseData['error']['message'] ?? 'Échec de création du paiement Stripe.';
sendJsonResponse($httpCode ?: 400, [
    'success' => false,
    'error' => $errorMsg,
    'details' => $responseData,
]);
