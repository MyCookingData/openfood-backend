<?php
/**
 * OpenFood - Tâche Cron CLI OVH (02h00) : synchronisation nocturne CRM Brevo
 * (identités, calcul dynamique de l'âge, métriques 7j/30j, badges livreurs, retry file d'attente).
 * Planifier dans OVH Mutualisé : www/api/cron_brevo_daily_sync.php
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

$res = executeBrevoCrmSyncBatch(
    $firebaseProjectId,
    (string) $tokResp['accessToken'],
    [
        'segment' => 'all',
        'triggeredBy' => 'ovh_cron_02h00',
    ]
);

echo '[' . gmdate('c') . '] ' . json_encode($res['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit(($res['httpCode'] ?? 500) === 200 ? 0 : 1);
