<?php
/**
 * OpenFood - API Stripe Connect Express Onboarding & Statut (Admin uniquement)
 */

require_once __DIR__ . '/_stripe_config.php';
require_once __DIR__ . '/_stripe_helpers.php';
require_once __DIR__ . '/_brevo_helpers.php';

sendCorsAndJsonHeaders();
handlePreflight();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    sendJsonResponse(200, [
        'status' => 'online',
        'service' => 'OpenFood Stripe Connect Onboarding API',
        'version' => '1.1',
        'linkValidDays' => OPENFOOD_CONNECT_LINK_TTL_DAYS,
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    sendJsonResponse(405, ['success' => false, 'error' => 'Méthode non autorisée. Utilisez POST.']);
}

$auth = requireAdminAuth($firebaseWebApiKey, $firebaseProjectId);
$callerUid = $auth['uid'];
$idToken = $auth['idToken'];

$input = readJsonOrPostInput();
$action = trim((string) ($input['action'] ?? ''));

function translateStripeConnectError(array $stripeResp, string $fallback): string {
    $data = $stripeResp['data'] ?? [];
    $msg = (string) ($data['error']['message'] ?? $fallback);
    $code = (string) ($data['error']['code'] ?? '');
    if (stripos($msg, 'signed up for Connect') !== false || stripos($msg, 'connect platform') !== false) {
        return "Stripe Connect n'est pas encore activé sur votre compte Stripe OpenFood (activez Connect Express sur dashboard.stripe.com).";
    }
    return $code !== '' ? "Erreur Stripe ({$code}) : {$msg}" : $msg;
}

function ensureConnectExpressAccount(
    string $entityType,
    string $entityId,
    string $providedEmail,
    string $providedName,
    string $callerUid,
    string $idToken,
    string $stripeSecretKey,
    string $firebaseProjectId
): array {
    $collectionMap = [
        'restaurant' => 'restaurants',
        'driver' => 'users',
    ];
    if (!isset($collectionMap[$entityType]) || $entityId === '') {
        sendJsonResponse(400, ['success' => false, 'error' => 'entityType (restaurant ou driver) et entityId requis.']);
    }
    $collection = $collectionMap[$entityType];

    $docResp = firestoreGetDocument($firebaseProjectId, $collection, $entityId, $idToken);
    if ($docResp['httpCode'] !== 200 || !is_array($docResp['data']['fields'] ?? null)) {
        sendJsonResponse(404, ['success' => false, 'error' => 'Partenaire introuvable dans Firestore.']);
    }
    $fields = $docResp['data']['fields'];

    $existingAcct = trim(fsStr($fields, 'stripeAccountId'));
    if (preg_match('/^acct_[A-Za-z0-9]+$/', $existingAcct)) {
        $checkResp = stripeGet('https://api.stripe.com/v1/accounts/' . rawurlencode($existingAcct), $stripeSecretKey);
        if ($checkResp['httpCode'] >= 200 && $checkResp['httpCode'] < 300 && !empty($checkResp['data']['id'])) {
            $verifiedAccountId = (string) $checkResp['data']['id'];
            if ($entityType === 'restaurant') {
                ensureRestaurantManualPayoutSchedule($verifiedAccountId, $stripeSecretKey);
            }
            return [
                'accountId' => $verifiedAccountId,
                'created' => false,
                'partnerName' => $providedName !== '' ? $providedName : fsStr($fields, 'name'),
                'partnerEmail' => $providedEmail !== '' ? $providedEmail : fsStr($fields, 'email'),
            ];
        }
    }

    $partnerName = trim($providedName !== '' ? $providedName : fsStr($fields, 'name'));
    $rawEmail = trim($providedEmail !== '' ? $providedEmail : fsStr($fields, 'email'));
    $cleanEmail = str_replace(["\r", "\n"], '', $rawEmail);

    $accountFields = [
        'type' => 'express',
        'country' => 'FR',
        'business_type' => ($entityType === 'restaurant') ? 'company' : 'individual',
        'capabilities[transfers][requested]' => 'true',
        'capabilities[card_payments][requested]' => 'true',
        'metadata[entityType]' => $entityType,
        'metadata[entityId]' => $entityId,
        'metadata[platform]' => 'openfood',
        'metadata[createdByAdmin]' => $callerUid,
    ];
    if ($entityType === 'restaurant') {
        $accountFields['settings[payouts][schedule][interval]'] = 'manual';
    }
    if ($cleanEmail !== '' && filter_var($cleanEmail, FILTER_VALIDATE_EMAIL)) {
        $accountFields['email'] = $cleanEmail;
    }
    if ($entityType === 'restaurant' && $partnerName !== '') {
        $accountFields['business_profile[name]'] = mb_substr($partnerName, 0, 100);
    }

    $createResp = stripePost('https://api.stripe.com/v1/accounts', $stripeSecretKey, $accountFields);
    if ($createResp['error'] !== null) {
        sendJsonResponse(500, ['success' => false, 'error' => 'Erreur réseau Stripe : ' . $createResp['error']]);
    }
    if ($createResp['httpCode'] < 200 || $createResp['httpCode'] >= 300 || empty($createResp['data']['id'])) {
        sendJsonResponse(400, [
            'success' => false,
            'error' => translateStripeConnectError($createResp, 'Impossible de créer le compte Stripe Connect Express.'),
        ]);
    }

    $newAccountId = (string) $createResp['data']['id'];
    $patchResp = firestorePatchFields(
        $firebaseProjectId,
        $collection,
        $entityId,
        $idToken,
        ['stripeAccountId' => ['stringValue' => $newAccountId]],
        ['stripeAccountId']
    );
    if ($patchResp['httpCode'] < 200 || $patchResp['httpCode'] >= 300) {
        sendJsonResponse(500, [
            'success' => false,
            'accountId' => $newAccountId,
            'error' => "Compte Stripe {$newAccountId} créé, mais échec d'enregistrement dans Firestore.",
        ]);
    }

    return [
        'accountId' => $newAccountId,
        'created' => true,
        'partnerName' => $partnerName,
        'partnerEmail' => $cleanEmail,
    ];
}

function createOnboardingLink(string $accountId, string $stripeSecretKey, bool $verifyAccountOnStripe = true): array {
    if (!preg_match('/^acct_[A-Za-z0-9]+$/', $accountId)) {
        sendJsonResponse(400, ['success' => false, 'error' => 'ID de compte Stripe invalide (acct_... attendu).']);
    }

    if ($verifyAccountOnStripe) {
        $checkResp = stripeGet('https://api.stripe.com/v1/accounts/' . rawurlencode($accountId), $stripeSecretKey);
        if ($checkResp['error'] !== null) {
            sendJsonResponse(500, ['success' => false, 'error' => 'Erreur réseau Stripe : ' . $checkResp['error']]);
        }
        if ($checkResp['httpCode'] < 200 || $checkResp['httpCode'] >= 300 || empty($checkResp['data']['id'])) {
            sendJsonResponse(400, [
                'success' => false,
                'error' => translateStripeConnectError($checkResp, "Ce compte Stripe n'est pas rattaché au compte plateforme Stripe Connect d'OpenFood."),
            ]);
        }
    }

    $signed = signStripeConnectToken($accountId, $stripeSecretKey);
    return [
        'onboardingUrl' => $signed['onboardingUrl'],
        'expiresAt' => $signed['expiresAt'],
        'validDays' => $signed['validDays'],
    ];
}

function buildOnboardingEmailHtml(
    string $partnerName,
    string $entityType,
    string $onboardingUrl,
    int $validDays = OPENFOOD_CONNECT_LINK_TTL_DAYS
): string {
    $safeName = htmlspecialchars(trim($partnerName) !== '' ? $partnerName : 'Partenaire', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeUrl = htmlspecialchars($onboardingUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $roleLabel = ($entityType === 'restaurant') ? 'votre restaurant' : 'votre compte livreur';

    return <<<HTML
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Activation de vos paiements Stripe Connect — OpenFood</title>
</head>
<body style="margin:0; padding:0; background-color:#F4F6F8; font-family:-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color:#1A1A1A;">
  <table width="100%" border="0" cellspacing="0" cellpadding="0" style="background-color:#F4F6F8; padding:36px 16px;">
    <tr>
      <td align="center">
        <table width="100%" border="0" cellspacing="0" cellpadding="0" style="max-width:580px; background-color:#FFFFFF; border-radius:16px; overflow:hidden; box-shadow:0 4px 20px rgba(0,0,0,0.06);">
          <tr>
            <td style="background-color:#111A13; padding:28px 24px; text-align:center;">
              <h1 style="color:#FFFFFF; font-size:24px; font-weight:800; margin:0;">OpenFood</h1>
              <p style="color:#A3B899; font-size:12px; margin:6px 0 0 0; text-transform:uppercase; letter-spacing:1px;">Paiements directs Stripe Connect</p>
            </td>
          </tr>
          <tr>
            <td style="padding:32px 28px;">
              <p style="font-size:16px; line-height:24px; margin:0 0 16px 0;">
                Bonjour <strong>{$safeName}</strong>,
              </p>
              <p style="font-size:15px; line-height:23px; margin:0 0 18px 0; color:#4A5568;">
                Afin de relier {$roleLabel} à <strong>OpenFood</strong> et recevoir automatiquement vos règlements sur votre compte bancaire via Stripe Connect, merci de finaliser votre vérification d'identité et votre IBAN en cliquant sur le bouton ci-dessous :
              </p>
              <div style="text-align:center; margin:28px 0;">
                <a href="{$safeUrl}" style="background-color:#2E7D32; color:#FFFFFF; font-size:15px; font-weight:700; text-decoration:none; padding:14px 28px; border-radius:10px; display:inline-block;">
                  Configurer mon compte Stripe Connect
                </a>
              </div>
              <p style="font-size:13px; line-height:20px; color:#718096; margin:0 0 12px 0;">
                Ce lien sécurisé OpenFood est valable pendant <strong>{$validDays} jours</strong>. Un accès Stripe neuf est généré automatiquement à chaque clic pour vous permettre de finaliser votre vérification d'identité et votre IBAN à votre rythme.
              </p>
              <p style="font-size:12px; line-height:18px; color:#718096; word-break:break-all; background:#F8FAFC; padding:10px 12px; border-radius:8px;">
                Lien direct : <a href="{$safeUrl}" style="color:#2E7D32;">{$safeUrl}</a>
              </p>
            </td>
          </tr>
          <tr>
            <td style="background-color:#F8FAFC; border-top:1px solid #EDF2F7; padding:18px 28px; text-align:center;">
              <p style="font-size:12px; color:#A0AEC0; margin:0;">
                OpenFood — Martinique &amp; Caraïbes • <a href="mailto:contact@openfood.fr" style="color:#2E7D32; text-decoration:none;">contact@openfood.fr</a>
              </p>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
}

if ($action === 'create_and_link') {
    $entityType = trim((string) ($input['entityType'] ?? ''));
    $entityId = trim((string) ($input['entityId'] ?? ''));
    $email = trim((string) ($input['email'] ?? ''));
    $name = trim((string) ($input['name'] ?? ''));

    $acctInfo = ensureConnectExpressAccount($entityType, $entityId, $email, $name, $callerUid, $idToken, $stripeSecretKey, $firebaseProjectId);
    $linkInfo = createOnboardingLink($acctInfo['accountId'], $stripeSecretKey, false);

    sendJsonResponse(200, [
        'success' => true,
        'accountId' => $acctInfo['accountId'],
        'created' => $acctInfo['created'],
        'onboardingUrl' => $linkInfo['onboardingUrl'],
        'expiresAt' => $linkInfo['expiresAt'],
        'validDays' => $linkInfo['validDays'],
    ]);
} elseif ($action === 'create_onboarding_link') {
    $accountId = trim((string) ($input['accountId'] ?? ''));
    $linkInfo = createOnboardingLink($accountId, $stripeSecretKey, true);

    sendJsonResponse(200, [
        'success' => true,
        'accountId' => $accountId,
        'onboardingUrl' => $linkInfo['onboardingUrl'],
        'expiresAt' => $linkInfo['expiresAt'],
        'validDays' => $linkInfo['validDays'],
    ]);
} elseif ($action === 'get_status') {
    $accountId = trim((string) ($input['accountId'] ?? ''));
    if (!preg_match('/^acct_[A-Za-z0-9]+$/', $accountId)) {
        sendJsonResponse(400, ['success' => false, 'error' => 'ID Compte Stripe invalide (acct_... attendu).']);
    }

    $resp = stripeGet('https://api.stripe.com/v1/accounts/' . rawurlencode($accountId), $stripeSecretKey);
    if ($resp['error'] !== null) {
        sendJsonResponse(500, ['success' => false, 'error' => 'Erreur réseau Stripe : ' . $resp['error']]);
    }
    if ($resp['httpCode'] < 200 || $resp['httpCode'] >= 300 || empty($resp['data']['id'])) {
        sendJsonResponse(200, [
            'success' => true,
            'connectedToPlatform' => false,
            'accountId' => $accountId,
            'error' => "Ce compte Stripe n'est pas rattaché au compte plateforme Stripe Connect d'OpenFood.",
        ]);
    }

    $acct = $resp['data'];
    $caps = is_array($acct['capabilities'] ?? null) ? $acct['capabilities'] : [];
    $reqs = is_array($acct['requirements'] ?? null) ? $acct['requirements'] : [];
    $currentlyDue = is_array($reqs['currently_due'] ?? null) ? $reqs['currently_due'] : [];

    sendJsonResponse(200, [
        'success' => true,
        'connectedToPlatform' => true,
        'accountId' => (string) $acct['id'],
        'type' => (string) ($acct['type'] ?? ''),
        'email' => (string) ($acct['email'] ?? ''),
        'detailsSubmitted' => ($acct['details_submitted'] ?? false) === true,
        'chargesEnabled' => ($acct['charges_enabled'] ?? false) === true,
        'payoutsEnabled' => ($acct['payouts_enabled'] ?? false) === true,
        'transfersStatus' => (string) ($caps['transfers'] ?? 'inactive'),
        'cardPaymentsStatus' => (string) ($caps['card_payments'] ?? 'inactive'),
        'currentlyDue' => array_values(array_map('strval', $currentlyDue)),
    ]);
} elseif ($action === 'send_onboarding_email') {
    $rawEmail = trim((string) ($input['email'] ?? ''));
    $cleanEmail = str_replace(["\r", "\n"], '', $rawEmail);
    if ($cleanEmail === '' || !filter_var($cleanEmail, FILTER_VALIDATE_EMAIL)) {
        sendJsonResponse(400, ['success' => false, 'error' => 'Adresse e-mail destinataire valide requise.']);
    }

    $entityType = trim((string) ($input['entityType'] ?? ''));
    $entityId = trim((string) ($input['entityId'] ?? ''));
    $partnerName = str_replace(["\r", "\n"], '', trim((string) ($input['partnerName'] ?? '')));

    $acctInfo = ensureConnectExpressAccount($entityType, $entityId, $cleanEmail, $partnerName, $callerUid, $idToken, $stripeSecretKey, $firebaseProjectId);
    $linkInfo = createOnboardingLink($acctInfo['accountId'], $stripeSecretKey, false);

    $effectiveName = $partnerName !== '' ? $partnerName : (string) ($acctInfo['partnerName'] ?? 'Partenaire');
    $subject = 'OpenFood — Activez vos paiements Stripe Connect';
    $htmlBody = buildOnboardingEmailHtml($effectiveName, $entityType, $linkInfo['onboardingUrl'], $linkInfo['validDays']);

    $mailRes = sendOpenFoodTransactionalEmail([
        'toEmail' => $cleanEmail,
        'toName' => $effectiveName,
        'subject' => $subject,
        'htmlContent' => $htmlBody,
        'tags' => ['openfood', 'stripe_connect', $entityType],
    ]);

    brevoUpsertSingleContact(
        $entityType === 'restaurant' ? 'restaurants' : 'drivers',
        $cleanEmail,
        $effectiveName,
        '',
        [
            'OPENFOOD_ROLE' => $entityType,
            'OPENFOOD_UID' => $entityId,
        ]
    );

    if (empty($mailRes['sent'])) {
        sendJsonResponse(500, [
            'success' => false,
            'emailSent' => false,
            'provider' => (string) ($mailRes['provider'] ?? 'unknown'),
            'accountId' => $acctInfo['accountId'],
            'onboardingUrl' => $linkInfo['onboardingUrl'],
            'expiresAt' => $linkInfo['expiresAt'],
            'validDays' => $linkInfo['validDays'],
            'error' => "L'envoi automatique de l'e-mail a échoué, mais vous pouvez copier le lien ci-dessous.",
        ]);
    }

    sendJsonResponse(200, [
        'success' => true,
        'emailSent' => true,
        'provider' => (string) ($mailRes['provider'] ?? 'ovh'),
        'to' => $cleanEmail,
        'accountId' => $acctInfo['accountId'],
        'created' => $acctInfo['created'],
        'onboardingUrl' => $linkInfo['onboardingUrl'],
        'expiresAt' => $linkInfo['expiresAt'],
        'validDays' => $linkInfo['validDays'],
    ]);
} else {
    sendJsonResponse(400, ['success' => false, 'error' => 'Action non supportée.']);
}
