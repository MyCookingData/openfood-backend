<?php
/**
 * OpenFood - API Capture / Annulation PaymentIntent Stripe
 */

require_once __DIR__ . '/_stripe_config.php';
require_once __DIR__ . '/_stripe_helpers.php';

sendCorsAndJsonHeaders();
handlePreflight();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    sendJsonResponse(405, ['success' => false, 'error' => 'Méthode non autorisée. Utilisez POST.']);
}

$input = readJsonOrPostInput();
$paymentIntentId = isset($input['paymentIntentId']) ? trim((string) $input['paymentIntentId']) : '';
$action = isset($input['action']) ? trim((string) $input['action']) : 'capture';

if ($paymentIntentId === '' || !preg_match('/^pi_[A-Za-z0-9]+$/', $paymentIntentId)) {
    sendJsonResponse(400, ['success' => false, 'error' => 'paymentIntentId invalide ou manquant.']);
}

$verb = ($action === 'cancel') ? 'cancel' : 'capture';
$endpoint = "https://api.stripe.com/v1/payment_intents/" . rawurlencode($paymentIntentId) . "/{$verb}";

$stripeResp = stripePost($endpoint, $stripeSecretKey);
if ($stripeResp['error'] !== null) {
    sendJsonResponse(500, ['success' => false, 'error' => 'Erreur réseau Stripe : ' . $stripeResp['error']]);
}

$httpCode = $stripeResp['httpCode'];
$responseData = $stripeResp['data'] ?? [];
if ($httpCode >= 200 && $httpCode < 300) {
    sendJsonResponse(200, [
        'success' => true,
        'action' => $verb,
        'status' => $responseData['status'] ?? 'succeeded',
        'paymentIntentId' => $responseData['id'] ?? $paymentIntentId,
    ]);
}

$errorMsg = $responseData['error']['message'] ?? "Échec de l'action Stripe ($verb).";
sendJsonResponse($httpCode ?: 400, [
    'success' => false,
    'error' => $errorMsg,
    'details' => $responseData,
]);
