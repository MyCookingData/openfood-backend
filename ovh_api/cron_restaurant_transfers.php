<?php
/**
 * OpenFood - Tache Cron CLI OVH pour virement automatique Stripe Connect J+5 des restaurants.
 * Planifier dans OVH Mutualise (toutes les heures ou 1x/jour) : www/api/cron_restaurant_transfers.php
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
require_once __DIR__ . '/process_restaurant_transfers.php';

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

$res = executeRestaurantTransfersBatch(
    $stripeSecretKey,
    $firebaseProjectId,
    $firebaseServiceAccount,
    [
        'triggeredBy' => 'ovh_cron',
        'phpSapi' => PHP_SAPI,
        'sendReportEmail' => true,
        'reportEmail' => OPENFOOD_TRANSFERS_REPORT_EMAIL,
    ]
);

echo '[' . gmdate('c') . '] ' . json_encode($res['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit(($res['httpCode'] ?? 500) === 200 ? 0 : 1);
