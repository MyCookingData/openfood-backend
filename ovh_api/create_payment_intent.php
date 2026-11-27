<?php
/**
 * OpenFood - API Création PaymentIntent Stripe (v2.0 - Stripe Connect direct restaurant split)
 */

require_once __DIR__ . '/_stripe_config.php';
require_once __DIR__ . '/_stripe_helpers.php';

sendCorsAndJsonHeaders();
handlePreflight();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    sendJsonResponse(200, [
        'status' => 'online',
        'service' => 'OpenFood Stripe Payment API',
        'version' => '2.0',
        'stripeConnect' => true,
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

// Authoritative server-side lookup of the restaurant's Stripe Connect account ID in Firestore
$stripeAccountId = '';
$restoResp = firestoreGetDocument($firebaseProjectId, 'restaurants', $restaurantId);
if ($restoResp['httpCode'] === 200 && is_array($restoResp['data']['fields'] ?? null)) {
    $candidate = trim(fsStr($restoResp['data']['fields'], 'stripeAccountId'));
    if (preg_match('/^acct_[A-Za-z0-9]+$/', $candidate)) {
        $stripeAccountId = $candidate;
    }
}

$postFields = [
    'amount' => $amountInCents,
    'currency' => 'eur',
    'capture_method' => 'manual',
    'metadata[restaurantId]' => $restaurantId,
    'metadata[userId]' => $userId,
    'metadata[source]' => 'openfood_mobile_app',
];

$routedToRestaurant = false;
$restaurantCentsUsed = null;

if ($stripeAccountId !== '') {
    if (isset($input['restaurantAmount']) && is_numeric($input['restaurantAmount'])) {
        $restaurantCents = (int) round(floatval($input['restaurantAmount']) * 100);
        $restaurantCents = max(0, min($amountInCents, $restaurantCents));
        $restaurantCentsUsed = $restaurantCents;
        $platformShareCents = $amountInCents - $restaurantCents;

        if ($restaurantCents > 0) {
            $postFields['transfer_data[destination]'] = $stripeAccountId;
            if ($restaurantCents < $amountInCents) {
                $postFields['transfer_data[amount]'] = $restaurantCents;
            }
            $postFields['metadata[restaurantStripeAccountId]'] = $stripeAccountId;
            $postFields['metadata[restaurantAmountCents]'] = (string) $restaurantCents;
            $postFields['metadata[platformShareCents]'] = (string) $platformShareCents;
            $routedToRestaurant = true;
        }
    } else {
        // Legacy mobile build fallback without explicit food subtotal split
        $postFields['transfer_data[destination]'] = $stripeAccountId;
        $postFields['metadata[restaurantStripeAccountId]'] = $stripeAccountId;
        $postFields['metadata[legacySplitFallback]'] = 'true';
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
        'restaurantAmountCents' => $restaurantCentsUsed,
    ]);
}

$errorMsg = $responseData['error']['message'] ?? 'Échec de création du paiement Stripe.';
sendJsonResponse($httpCode ?: 400, [
    'success' => false,
    'error' => $errorMsg,
    'details' => $responseData,
]);
