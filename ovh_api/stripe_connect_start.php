<?php
/**
 * OpenFood - Point d'entree public pour lien durable d'inscription Stripe Connect (valable 14 jours).
 * Verifie le jeton signe HMAC-SHA256 et genere un Account Link Stripe tout neuf au moment du clic.
 */

require_once __DIR__ . '/_stripe_config.php';
require_once __DIR__ . '/_stripe_helpers.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

$method = $_SERVER['REQUEST_METHOD'] ?? '';

if ($method === 'GET' && isset($_GET['health']) && $_GET['health'] === '1') {
    header('Content-Type: application/json; charset=UTF-8');
    sendJsonResponse(200, [
        'status' => 'online',
        'service' => 'OpenFood Stripe Connect Durable Link',
        'version' => '1.0',
        'ttlDays' => OPENFOOD_CONNECT_LINK_TTL_DAYS,
    ]);
}

if ($method !== 'GET' && $method !== 'HEAD') {
    header('Content-Type: application/json; charset=UTF-8');
    sendJsonResponse(405, ['success' => false, 'error' => 'Méthode non autorisée.']);
}

function redirectToReturnPage(string $status): void {
    header('Location: https://openfood.fr/stripe-connect-return.html?status=' . rawurlencode($status), true, 302);
    exit;
}

$token = trim((string) ($_GET['t'] ?? ''));
if ($token === '') {
    redirectToReturnPage('invalid');
}

$verified = verifyStripeConnectToken($token, $stripeSecretKey);
if (!$verified['ok']) {
    redirectToReturnPage(($verified['reason'] ?? 'invalid') === 'expired' ? 'expired' : 'invalid');
}

$linkResp = stripePost('https://api.stripe.com/v1/account_links', $stripeSecretKey, [
    'account' => $verified['accountId'],
    'type' => 'account_onboarding',
    'refresh_url' => 'https://openfood.fr/api/stripe_connect_start.php?t=' . rawurlencode($token),
    'return_url' => 'https://openfood.fr/stripe-connect-return.html?status=complete',
]);

if ($linkResp['error'] !== null || $linkResp['httpCode'] < 200 || $linkResp['httpCode'] >= 300 || empty($linkResp['data']['url'])) {
    redirectToReturnPage('error');
}

header('Location: ' . (string) $linkResp['data']['url'], true, 302);
exit;
