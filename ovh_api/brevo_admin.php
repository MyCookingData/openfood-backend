<?php
/**
 * OpenFood - API d'administration Brevo v3 (Configuration clé API, État & Crédits,
 * Test E-mail, Envoi SMS transactionnel, Synchronisation CRM Contacts/Listes).
 * Accès strictement réservé aux administrateurs Firebase authentifiés.
 */

require_once __DIR__ . '/_stripe_config.php';
require_once __DIR__ . '/_stripe_helpers.php';
require_once __DIR__ . '/_brevo_helpers.php';

sendCorsAndJsonHeaders();
handlePreflight();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $cfg = loadBrevoConfig();
    sendJsonResponse(200, [
        'status' => 'online',
        'service' => 'OpenFood Brevo Integration API',
        'version' => '1.0',
        'configured' => $cfg['apiKey'] !== '',
        'enabled' => !empty($cfg['enabled']),
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    sendJsonResponse(405, ['success' => false, 'error' => 'Méthode non autorisée. Utilisez POST.']);
}

$auth = requireAdminAuth($firebaseWebApiKey, $firebaseProjectId);
$adminUid = $auth['uid'];
$adminIdToken = $auth['idToken'];

$input = readJsonOrPostInput();
$action = trim((string) ($input['action'] ?? 'get_status'));

function loadBrevoAdminFirebaseToken(): ?string {
    $path = __DIR__ . '/_firebase_config.php';
    if (!is_file($path)) {
        return null;
    }
    $sa = require $path;
    if (!is_array($sa)) {
        return null;
    }
    $tokResp = getFirebaseAdminAccessToken($sa);
    if (empty($tokResp['ok']) || empty($tokResp['accessToken'])) {
        return null;
    }
    return (string) $tokResp['accessToken'];
}

function patchBrevoFirestoreMetadata(string $projectId, string $token, array $cfg): void {
    $meta = brevoBuildPublicMetadata($cfg);
    $fields = [
        'configured' => ['booleanValue' => (bool) $meta['configured']],
        'enabled' => ['booleanValue' => (bool) $meta['enabled']],
        'transactionalEmailEnabled' => ['booleanValue' => (bool) $meta['transactionalEmailEnabled']],
        'eventsEnabled' => ['booleanValue' => (bool) $meta['eventsEnabled']],
        'crmSyncEnabled' => ['booleanValue' => (bool) $meta['crmSyncEnabled']],
        'smsEnabled' => ['booleanValue' => (bool) $meta['smsEnabled']],
        'senderName' => ['stringValue' => (string) $meta['senderName']],
        'senderEmail' => ['stringValue' => (string) $meta['senderEmail']],
        'replyToEmail' => ['stringValue' => (string) $meta['replyToEmail']],
        'smsSender' => ['stringValue' => (string) $meta['smsSender']],
        'lastSyncAt' => ['stringValue' => (string) $meta['lastSyncAt']],
        'updatedAt' => ['stringValue' => (string) $meta['updatedAt']],
    ];
    firestorePatchFields(
        $projectId,
        'settings',
        'brevo_integration',
        $token,
        $fields,
        array_keys($fields)
    );
}

function buildBrevoStatusPayload(array $cfg, bool $fetchRemote = true): array {
    $hasApiKey = $cfg['apiKey'] !== '';
    $accountConnected = false;
    $accountInfo = null;
    $accountError = null;
    $listStats = brevoFetchListStats('', $cfg);

    if ($hasApiKey && $fetchRemote) {
        $acctResp = brevoFetchAccountInfo($cfg['apiKey']);
        if ($acctResp['ok']) {
            $accountConnected = true;
            $accountInfo = [
                'email' => $acctResp['email'],
                'firstName' => $acctResp['firstName'],
                'lastName' => $acctResp['lastName'],
                'companyName' => $acctResp['companyName'],
                'plans' => $acctResp['plans'],
                'emailCredits' => $acctResp['emailCredits'],
                'smsCredits' => $acctResp['smsCredits'],
            ];
            $listStats = brevoFetchListStats($cfg['apiKey'], $cfg);
        } else {
            $accountError = (string) ($acctResp['error'] ?? 'Connexion Brevo impossible.');
        }
    }

    return [
        'success' => true,
        'hasApiKey' => $hasApiKey,
        'maskedApiKey' => maskBrevoApiKey($cfg['apiKey']),
        'enabled' => !empty($cfg['enabled']),
        'transactionalEmailEnabled' => !empty($cfg['transactionalEmailEnabled']),
        'eventsEnabled' => !empty($cfg['eventsEnabled']),
        'crmSyncEnabled' => !empty($cfg['crmSyncEnabled']),
        'smsEnabled' => !empty($cfg['smsEnabled']),
        'senderName' => (string) $cfg['senderName'],
        'senderEmail' => (string) $cfg['senderEmail'],
        'replyToEmail' => (string) $cfg['replyToEmail'],
        'smsSender' => (string) $cfg['smsSender'],
        'accountConnected' => $accountConnected,
        'account' => $accountInfo,
        'accountError' => $accountError,
        'lists' => $cfg['lists'],
        'listStats' => $listStats,
        'lastSyncAt' => (string) $cfg['lastSyncAt'],
        'lastSyncSummary' => $cfg['lastSyncSummary'],
        'updatedAt' => (string) $cfg['updatedAt'],
    ];
}

if ($action === 'get_status') {
    $cfg = loadBrevoConfig();
    sendJsonResponse(200, buildBrevoStatusPayload($cfg, true));
}

if ($action === 'save_config') {
    $cfg = loadBrevoConfig();
    $clearApiKey = !empty($input['clearApiKey']) && $input['clearApiKey'] !== 'false';
    $nowIso = gmdate('Y-m-d\TH:i:s\Z');

    if ($clearApiKey) {
        $cfg['apiKey'] = '';
        $cfg['enabled'] = false;
        $cfg['updatedAt'] = $nowIso;
        $cfg['updatedByUid'] = $adminUid;
        if (!saveBrevoConfig($cfg)) {
            sendJsonResponse(500, ['success' => false, 'error' => 'Impossible d\'écrire la configuration serveur _brevo_secret.json.']);
        }
        $fsTok = loadBrevoAdminFirebaseToken() ?? $adminIdToken;
        patchBrevoFirestoreMetadata($firebaseProjectId, $fsTok, $cfg);
        sendJsonResponse(200, buildBrevoStatusPayload($cfg, false));
    }

    if (array_key_exists('apiKey', $input)) {
        $candidateKey = trim((string) $input['apiKey']);
        if ($candidateKey !== '' && strpos($candidateKey, '••••') === false) {
            $check = brevoFetchAccountInfo($candidateKey);
            if (!$check['ok']) {
                sendJsonResponse(400, [
                    'success' => false,
                    'error' => 'Clé API Brevo refusée : ' . (string) ($check['error'] ?? 'clé invalide.'),
                ]);
            }
            $cfg['apiKey'] = $candidateKey;
        }
    }

    if (array_key_exists('senderName', $input)) {
        $sName = trim(str_replace(["\r", "\n"], '', (string) $input['senderName']));
        if ($sName !== '') {
            $cfg['senderName'] = mb_substr($sName, 0, 70);
        }
    }

    if (array_key_exists('senderEmail', $input)) {
        $sEmail = trim(str_replace(["\r", "\n"], '', (string) $input['senderEmail']));
        if ($sEmail === '' || !filter_var($sEmail, FILTER_VALIDATE_EMAIL)) {
            sendJsonResponse(400, ['success' => false, 'error' => 'Adresse e-mail expéditeur invalide.']);
        }
        $cfg['senderEmail'] = $sEmail;
    }

    if (array_key_exists('replyToEmail', $input)) {
        $rEmail = trim(str_replace(["\r", "\n"], '', (string) $input['replyToEmail']));
        if ($rEmail === '' || !filter_var($rEmail, FILTER_VALIDATE_EMAIL)) {
            sendJsonResponse(400, ['success' => false, 'error' => 'Adresse e-mail Reply-To invalide.']);
        }
        $cfg['replyToEmail'] = $rEmail;
    }

    if (array_key_exists('smsSender', $input)) {
        $cfg['smsSender'] = sanitizeBrevoSmsSender((string) $input['smsSender']);
    }

    foreach (['enabled', 'transactionalEmailEnabled', 'eventsEnabled', 'crmSyncEnabled', 'smsEnabled'] as $boolKey) {
        if (array_key_exists($boolKey, $input)) {
            $cfg[$boolKey] = filter_var($input[$boolKey], FILTER_VALIDATE_BOOLEAN);
        }
    }

    $cfg['updatedAt'] = $nowIso;
    $cfg['updatedByUid'] = $adminUid;

    if (!saveBrevoConfig($cfg)) {
        sendJsonResponse(500, ['success' => false, 'error' => 'Impossible d\'enregistrer la configuration serveur _brevo_secret.json.']);
    }

    $structureResult = null;
    if ($cfg['apiKey'] !== '' && !empty($cfg['enabled']) && !empty($cfg['crmSyncEnabled'])) {
        $structureResult = brevoEnsureCrmStructure($cfg['apiKey'], $cfg);
    }

    $fsTok = loadBrevoAdminFirebaseToken() ?? $adminIdToken;
    patchBrevoFirestoreMetadata($firebaseProjectId, $fsTok, $cfg);

    $payload = buildBrevoStatusPayload($cfg, true);
    if ($structureResult !== null) {
        $payload['crmStructure'] = $structureResult;
    }
    sendJsonResponse(200, $payload);
}

if ($action === 'send_test_email') {
    $toEmail = trim(str_replace(["\r", "\n"], '', (string) ($input['toEmail'] ?? '')));
    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        sendJsonResponse(400, ['success' => false, 'error' => 'Veuillez saisir une adresse e-mail de destination valide.']);
    }

    $cfg = loadBrevoConfig();
    try {
        $tz = new DateTimeZone('America/Martinique');
    } catch (Throwable $e) {
        $tz = new DateTimeZone('UTC');
    }
    $nowLabel = (new DateTimeImmutable('now', $tz))->format('d/m/Y à H:i:s');
    $safeSender = htmlspecialchars($cfg['senderName'] . ' <' . $cfg['senderEmail'] . '>', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeTime = htmlspecialchars($nowLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $html = <<<HTML
<!DOCTYPE html>
<html lang="fr">
<head><meta charset="UTF-8"><title>Test Brevo OpenFood</title></head>
<body style="margin:0;padding:0;background:#F4F6F8;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;color:#1A1A1A;">
  <table width="100%" border="0" cellspacing="0" cellpadding="0" style="padding:32px 16px;">
    <tr><td align="center">
      <table width="100%" border="0" cellspacing="0" cellpadding="0" style="max-width:560px;background:#FFFFFF;border-radius:14px;overflow:hidden;border:1px solid #E2E8F0;">
        <tr>
          <td style="background:#111A13;padding:24px;text-align:center;">
            <h1 style="margin:0;color:#FFFFFF;font-size:22px;">OpenFood × Brevo</h1>
            <p style="margin:6px 0 0;color:#A3B899;font-size:12px;text-transform:uppercase;letter-spacing:1px;">Validation de la connexion API</p>
          </td>
        </tr>
        <tr>
          <td style="padding:28px 24px;font-size:14.5px;line-height:22px;color:#334155;">
            <p style="margin:0 0 12px;">Bonjour,</p>
            <p style="margin:0 0 14px;">Cet e-mail confirme que la liaison <strong>API Brevo v3</strong> est opérationnelle sur votre portail d'administration <strong>OpenFood</strong>.</p>
            <div style="background:#F0FDF4;border:1px solid #BBF7D0;border-radius:10px;padding:12px 14px;font-size:13px;color:#166534;">
              <strong>Expéditeur configuré :</strong> {$safeSender}<br>
              <strong>Horodatage :</strong> {$safeTime} (heure Martinique)
            </div>
            <p style="margin:16px 0 0;font-size:12.5px;color:#64748B;">Les confirmations de commandes, factures, invitations Stripe Connect et rapports J+5 utiliseront automatiquement ce canal (avec repli OVH en cas d'indisponibilité).</p>
          </td>
        </tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
HTML;

    $res = sendOpenFoodTransactionalEmail([
        'toEmail' => $toEmail,
        'toName' => 'Administrateur OpenFood',
        'subject' => 'OpenFood × Brevo — Test d\'envoi réussi',
        'htmlContent' => $html,
        'tags' => ['openfood', 'admin_test'],
        'forceBrevoOnly' => true,
    ]);

    if (empty($res['sent'])) {
        sendJsonResponse(400, [
            'success' => false,
            'provider' => 'brevo',
            'error' => (string) ($res['error'] ?? 'Échec de l\'envoi du test via Brevo.'),
        ]);
    }

    sendJsonResponse(200, [
        'success' => true,
        'provider' => 'brevo',
        'toEmail' => $toEmail,
        'messageId' => (string) ($res['messageId'] ?? ''),
    ]);
}

if ($action === 'send_sms') {
    $message = trim((string) ($input['message'] ?? ''));
    $tag = trim((string) ($input['tag'] ?? 'openfood_admin')) ?: 'openfood_admin';
    $forceTest = !empty($input['forceTest']) && $input['forceTest'] !== 'false';

    if ($message === '') {
        sendJsonResponse(400, ['success' => false, 'error' => 'Le message SMS est requis.']);
    }
    if (mb_strlen($message) > 640) {
        sendJsonResponse(400, ['success' => false, 'error' => 'Message SMS trop long (maximum 640 caractères).']);
    }

    $targets = [];
    if (is_array($input['recipients'] ?? null)) {
        foreach (array_slice($input['recipients'], 0, 50) as $r) {
            $p = trim((string) $r);
            if ($p !== '') {
                $targets[] = $p;
            }
        }
    } elseif (!empty($input['toPhone'])) {
        $targets[] = trim((string) $input['toPhone']);
    }

    if (empty($targets)) {
        sendJsonResponse(400, ['success' => false, 'error' => 'Aucun numéro de téléphone destinataire fourni.']);
    }

    $sentCount = 0;
    $failedCount = 0;
    $remainingCredits = null;
    $results = [];

    foreach ($targets as $rawPhone) {
        $smsRes = brevoSendTransactionalSms($rawPhone, $message, $tag, $forceTest);
        $results[] = $smsRes;
        if (!empty($smsRes['ok'])) {
            $sentCount++;
            if (isset($smsRes['remainingCredits'])) {
                $remainingCredits = $smsRes['remainingCredits'];
            }
        } else {
            $failedCount++;
        }
    }

    if ($sentCount === 0 && $failedCount > 0) {
        $firstErr = (string) ($results[0]['error'] ?? 'Échec envoi SMS Brevo.');
        sendJsonResponse(400, [
            'success' => false,
            'sentCount' => 0,
            'failedCount' => $failedCount,
            'error' => $firstErr,
            'results' => $results,
        ]);
    }

    sendJsonResponse(200, [
        'success' => true,
        'sentCount' => $sentCount,
        'failedCount' => $failedCount,
        'remainingCredits' => $remainingCredits,
        'results' => $results,
    ]);
}

if ($action === 'sync_contacts') {
    $segmentFilter = trim((string) ($input['segment'] ?? 'all'));
    $adminToken = loadBrevoAdminFirebaseToken();
    if ($adminToken === null) {
        sendJsonResponse(500, ['success' => false, 'error' => 'Configuration Firebase Admin absente ou invalide sur OVH.']);
    }

    $res = executeBrevoCrmSyncBatch($firebaseProjectId, $adminToken, [
        'segment' => $segmentFilter,
        'triggeredBy' => 'admin:' . $adminUid,
    ]);
    if (($res['httpCode'] ?? 500) === 200) {
        $latestCfg = loadBrevoConfig();
        patchBrevoFirestoreMetadata($firebaseProjectId, $adminToken, $latestCfg);
    }
    sendJsonResponse((int) ($res['httpCode'] ?? 200), $res['payload']);
}

if ($action === 'run_weekly_restaurant_invoices') {
    $adminToken = loadBrevoAdminFirebaseToken();
    if ($adminToken === null) {
        sendJsonResponse(500, ['success' => false, 'error' => 'Configuration Firebase Admin absente ou invalide sur OVH.']);
    }
    $forceSend = !empty($input['forceSend']) && $input['forceSend'] !== 'false';
    $previewOnly = !empty($input['previewOnly']) && $input['previewOnly'] !== 'false';
    $res = executeBrevoWeeklyRestaurantInvoices($firebaseProjectId, $adminToken, [
        'forceSend' => $forceSend,
        'previewOnly' => $previewOnly,
        'triggeredBy' => 'admin:' . $adminUid,
    ]);
    sendJsonResponse((int) ($res['httpCode'] ?? 200), $res['payload']);
}

if ($action === 'run_weekly_driver_recaps') {
    $adminToken = loadBrevoAdminFirebaseToken();
    if ($adminToken === null) {
        sendJsonResponse(500, ['success' => false, 'error' => 'Configuration Firebase Admin absente ou invalide sur OVH.']);
    }
    $forceSend = !empty($input['forceSend']) && $input['forceSend'] !== 'false';
    $previewOnly = !empty($input['previewOnly']) && $input['previewOnly'] !== 'false';
    $res = executeBrevoWeeklyDriverRecaps($firebaseProjectId, $adminToken, [
        'forceSend' => $forceSend,
        'previewOnly' => $previewOnly,
        'triggeredBy' => 'admin:' . $adminUid,
    ]);
    sendJsonResponse((int) ($res['httpCode'] ?? 200), $res['payload']);
}

sendJsonResponse(400, ['success' => false, 'error' => 'Action Brevo non supportée : ' . $action]);
