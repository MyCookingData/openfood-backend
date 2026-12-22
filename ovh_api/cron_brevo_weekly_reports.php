<?php
/**
 * OpenFood - Tâche Cron CLI OVH (lundi 08h00) : rapports hebdomadaires Brevo + Push FCM
 * - Factures hebdomadaires PDF A4 pour les restaurants (>= 1 commande livrée sur 7j)
 * - Récapitulatif hebdomadaire & badges de motivation pour les livreurs
 * Planifier dans OVH Mutualisé : www/api/cron_brevo_weekly_reports.php
 */

$isCli = (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg');
$isOvhCronCgi = (PHP_SAPI === 'cgi-fcgi' && empty($_SERVER['REQUEST_METHOD']) && empty($_SERVER['REMOTE_ADDR']));
if (!$isCli && !$isOvhCronCgi) {
    http_response_code(403);
    echo 'Forbidden';
    exit;
}

require_once __DIR__ . '/_stripe_config.php';
require_once __DIR__ . '/_stripe_helpers.php';
require_once __DIR__ . '/_brevo_helpers.php';

$firebaseConfigPath = __DIR__ . '/_firebase_config.php';
if (!is_file($firebaseConfigPath)) {
    fwrite(STDERR, '[' . gmdate('c') . "] Missing _firebase_config.php\n");
    exit(1);
}
$firebaseServiceAccount = require $firebaseConfigPath;
if (!is_array($firebaseServiceAccount)) {
    fwrite(STDERR, '[' . gmdate('c') . "] Invalid _firebase_config.php\n");
    exit(1);
}

$tokResp = getFirebaseAdminAccessToken($firebaseServiceAccount);
if (empty($tokResp['ok']) || empty($tokResp['accessToken'])) {
    fwrite(STDERR, '[' . gmdate('c') . "] OAuth2 token error: " . ($tokResp['error'] ?? 'unknown') . "\n");
    exit(1);
}

$adminToken = (string) $tokResp['accessToken'];

$restoRes = executeBrevoWeeklyRestaurantInvoices($firebaseProjectId, $adminToken, [
    'triggeredBy' => 'ovh_cron_monday_08h',
]);
$driverRes = executeBrevoWeeklyDriverRecaps($firebaseProjectId, $adminToken, [
    'triggeredBy' => 'ovh_cron_monday_08h',
]);

echo '[' . gmdate('c') . '] ' . json_encode([
    'restaurants' => $restoRes['payload'],
    'drivers' => $driverRes['payload'],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;

$ok = (($restoRes['httpCode'] ?? 500) === 200) && (($driverRes['httpCode'] ?? 500) === 200);
exit($ok ? 0 : 1);
