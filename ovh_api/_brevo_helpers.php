<?php
/**
 * OpenFood - Helpers partagés pour l'intégration API Brevo v3
 * (E-mails transactionnels + PJ PDF, Events temps réel /v3/events,
 *  CRM Contacts/Listes/Métriques/Âge dynamique, SMS, Crons hebdomadaires).
 * La clé API Brevo est stockée exclusivement côté serveur dans _brevo_secret.json (bloqué par .htaccess).
 */

require_once __DIR__ . '/_stripe_helpers.php';

if (!defined('OPENFOOD_BREVO_API_BASE')) {
    define('OPENFOOD_BREVO_API_BASE', 'https://api.brevo.com/v3');
}
if (!defined('OPENFOOD_BREVO_ALERT_EMAIL')) {
    define('OPENFOOD_BREVO_ALERT_EMAIL', 'martot.evans@gmail.com');
}

function brevoSecretFilePath(): string {
    return __DIR__ . '/_brevo_secret.json';
}

function brevoFailedQueuePath(): string {
    return __DIR__ . '/_brevo_failed_queue.json';
}

function brevoDefaultConfig(): array {
    return [
        'apiKey' => '',
        'enabled' => true,
        'transactionalEmailEnabled' => true,
        'eventsEnabled' => true,
        'crmSyncEnabled' => true,
        'smsEnabled' => true,
        'senderName' => 'OpenFood',
        'senderEmail' => 'noreply@openfood.fr',
        'replyToEmail' => 'contact@openfood.fr',
        'smsSender' => 'OpenFood',
        'lists' => [
            'folderId' => null,
            'customers' => null,
            'restaurants' => null,
            'drivers' => null,
        ],
        'nameAttrMode' => '',
        'lastSyncAt' => '',
        'lastSyncSummary' => [],
        'updatedAt' => '',
        'updatedByUid' => '',
    ];
}

function loadBrevoConfig(): array {
    $defaults = brevoDefaultConfig();
    $path = brevoSecretFilePath();
    if (!is_file($path)) {
        return $defaults;
    }
    $raw = @file_get_contents($path);
    if (!is_string($raw) || trim($raw) === '') {
        return $defaults;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return $defaults;
    }

    $cfg = array_merge($defaults, $decoded);
    $lists = is_array($decoded['lists'] ?? null) ? $decoded['lists'] : [];
    $cfg['lists'] = [
        'folderId' => isset($lists['folderId']) && is_numeric($lists['folderId']) ? (int) $lists['folderId'] : null,
        'customers' => isset($lists['customers']) && is_numeric($lists['customers']) ? (int) $lists['customers'] : null,
        'restaurants' => isset($lists['restaurants']) && is_numeric($lists['restaurants']) ? (int) $lists['restaurants'] : null,
        'drivers' => isset($lists['drivers']) && is_numeric($lists['drivers']) ? (int) $lists['drivers'] : null,
    ];
    $cfg['apiKey'] = trim((string) ($cfg['apiKey'] ?? ''));
    $cfg['enabled'] = !empty($cfg['enabled']);
    $cfg['transactionalEmailEnabled'] = !empty($cfg['transactionalEmailEnabled']);
    $cfg['eventsEnabled'] = array_key_exists('eventsEnabled', $decoded) ? !empty($decoded['eventsEnabled']) : true;
    $cfg['crmSyncEnabled'] = !empty($cfg['crmSyncEnabled']);
    $cfg['smsEnabled'] = !empty($cfg['smsEnabled']);
    $cfg['senderName'] = trim((string) ($cfg['senderName'] ?? 'OpenFood')) ?: 'OpenFood';
    $cfg['senderEmail'] = trim((string) ($cfg['senderEmail'] ?? 'noreply@openfood.fr')) ?: 'noreply@openfood.fr';
    $cfg['replyToEmail'] = trim((string) ($cfg['replyToEmail'] ?? 'contact@openfood.fr')) ?: 'contact@openfood.fr';
    $cfg['smsSender'] = sanitizeBrevoSmsSender((string) ($cfg['smsSender'] ?? 'OpenFood'));
    $cfg['nameAttrMode'] = in_array((string) ($cfg['nameAttrMode'] ?? ''), ['fr', 'en'], true)
        ? (string) $cfg['nameAttrMode']
        : '';
    $cfg['lastSyncAt'] = trim((string) ($cfg['lastSyncAt'] ?? ''));
    $cfg['lastSyncSummary'] = is_array($cfg['lastSyncSummary'] ?? null) ? $cfg['lastSyncSummary'] : [];
    $cfg['updatedAt'] = trim((string) ($cfg['updatedAt'] ?? ''));
    $cfg['updatedByUid'] = trim((string) ($cfg['updatedByUid'] ?? ''));

    return $cfg;
}

function saveBrevoConfig(array $config): bool {
    $path = brevoSecretFilePath();
    $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        return false;
    }

    $tmpPath = $path . '.tmp';
    $written = @file_put_contents($tmpPath, $json, LOCK_EX);
    if ($written !== false && @rename($tmpPath, $path)) {
        @chmod($path, 0600);
        return true;
    }
    if (is_file($tmpPath)) {
        @unlink($tmpPath);
    }

    $fallback = @file_put_contents($path, $json, LOCK_EX);
    if ($fallback === false) {
        return false;
    }
    @chmod($path, 0600);
    return true;
}

function maskBrevoApiKey(string $apiKey): string {
    $k = trim($apiKey);
    if ($k === '') {
        return '';
    }
    $len = strlen($k);
    if ($len <= 16) {
        return substr($k, 0, min(4, $len)) . '••••••••';
    }
    return substr($k, 0, 11) . '••••••••' . substr($k, -4);
}

function sanitizeBrevoSmsSender(string $raw): string {
    $clean = (string) preg_replace('/[^A-Za-z0-9]/', '', trim($raw));
    if (strlen($clean) > 11) {
        $clean = substr($clean, 0, 11);
    }
    if (strlen($clean) < 3) {
        return 'OpenFood';
    }
    return $clean;
}

/**
 * Non-sensitive public metadata mirrored into Firestore settings/brevo_integration.
 * NEVER includes the Brevo API key.
 */
function brevoBuildPublicMetadata(array $cfg): array {
    $hasKey = trim((string) ($cfg['apiKey'] ?? '')) !== '';
    return [
        'configured' => $hasKey,
        'enabled' => !empty($cfg['enabled']),
        'transactionalEmailEnabled' => !empty($cfg['transactionalEmailEnabled']),
        'eventsEnabled' => !empty($cfg['eventsEnabled']),
        'crmSyncEnabled' => !empty($cfg['crmSyncEnabled']),
        'smsEnabled' => !empty($cfg['smsEnabled']),
        'senderName' => (string) ($cfg['senderName'] ?? 'OpenFood'),
        'senderEmail' => (string) ($cfg['senderEmail'] ?? 'noreply@openfood.fr'),
        'replyToEmail' => (string) ($cfg['replyToEmail'] ?? 'contact@openfood.fr'),
        'smsSender' => sanitizeBrevoSmsSender((string) ($cfg['smsSender'] ?? 'OpenFood')),
        'lastSyncAt' => (string) ($cfg['lastSyncAt'] ?? ''),
        'updatedAt' => (string) ($cfg['updatedAt'] ?? ''),
    ];
}

function brevoApiRequest(
    string $method,
    string $path,
    string $apiKey,
    ?array $payload = null,
    int $timeout = 20
): array {
    $cleanKey = trim($apiKey);
    if ($cleanKey === '') {
        return ['ok' => false, 'httpCode' => 0, 'data' => null, 'error' => 'Clé API Brevo non configurée.'];
    }

    $url = OPENFOOD_BREVO_API_BASE . '/' . ltrim($path, '/');
    $headers = [
        'accept: application/json',
        'api-key: ' . $cleanKey,
    ];
    $body = null;
    if ($payload !== null) {
        $headers[] = 'content-type: application/json';
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($body)) {
            return ['ok' => false, 'httpCode' => 0, 'data' => null, 'error' => 'Impossible d\'encoder la requête JSON Brevo.'];
        }
    }

    $resp = httpRequest(strtoupper($method), $url, $headers, $body, $timeout);
    if ($resp['error'] !== null) {
        return [
            'ok' => false,
            'httpCode' => (int) ($resp['httpCode'] ?? 0),
            'data' => $resp['data'],
            'error' => 'Erreur réseau Brevo : ' . $resp['error'],
        ];
    }

    $httpCode = (int) ($resp['httpCode'] ?? 0);
    $data = is_array($resp['data'] ?? null) ? $resp['data'] : null;
    if ($httpCode < 200 || $httpCode >= 300) {
        $msg = is_array($data)
            ? trim((string) ($data['message'] ?? $data['error'] ?? ''))
            : '';
        if ($msg === '') {
            $msg = 'HTTP ' . $httpCode;
        }
        return [
            'ok' => false,
            'httpCode' => $httpCode,
            'data' => $data,
            'error' => $msg,
        ];
    }

    return [
        'ok' => true,
        'httpCode' => $httpCode,
        'data' => $data,
        'error' => null,
    ];
}

function brevoFetchAccountInfo(string $apiKey): array {
    $resp = brevoApiRequest('GET', '/account', $apiKey, null, 15);
    if (!$resp['ok'] || !is_array($resp['data'])) {
        return [
            'ok' => false,
            'error' => (string) ($resp['error'] ?? 'Impossible de vérifier le compte Brevo.'),
        ];
    }

    $acct = $resp['data'];
    $plans = is_array($acct['plan'] ?? null) ? $acct['plan'] : [];
    $emailCredits = null;
    $smsCredits = null;
    $planSummary = [];

    foreach ($plans as $plan) {
        if (!is_array($plan)) {
            continue;
        }
        $type = strtolower(trim((string) ($plan['type'] ?? '')));
        $creditsType = trim((string) ($plan['creditsType'] ?? ''));
        $credits = isset($plan['credits']) && is_numeric($plan['credits']) ? (int) $plan['credits'] : null;
        $planSummary[] = [
            'type' => (string) ($plan['type'] ?? ''),
            'creditsType' => $creditsType,
            'credits' => $credits,
        ];
        if ($type === 'sms') {
            $smsCredits = ($smsCredits ?? 0) + ($credits ?? 0);
        } elseif ($credits !== null && in_array($type, ['free', 'payasyougo', 'subscription', 'standard', 'enterprise', 'pro', 'starter', 'business'], true)) {
            $emailCredits = ($emailCredits ?? 0) + $credits;
        }
    }

    return [
        'ok' => true,
        'email' => (string) ($acct['email'] ?? ''),
        'firstName' => (string) ($acct['firstName'] ?? ''),
        'lastName' => (string) ($acct['lastName'] ?? ''),
        'companyName' => (string) ($acct['companyName'] ?? ''),
        'plans' => $planSummary,
        'emailCredits' => $emailCredits,
        'smsCredits' => $smsCredits,
    ];
}

/**
 * Capitalizes names properly across spaces, hyphens, and apostrophes (e.g. "jean-pierre" -> "Jean-Pierre").
 */
function brevoCapitalizeName(string $raw): string {
    $clean = trim((string) preg_replace('/\s+/', ' ', $raw));
    if ($clean === '') {
        return '';
    }
    $lower = mb_strtolower($clean, 'UTF-8');
    return (string) preg_replace_callback('/(?:^|[\s\-\'])\p{L}/u', static function (array $m): string {
        return mb_strtoupper($m[0], 'UTF-8');
    }, $lower);
}

/**
 * Extracts capitalized firstName, lastName, and fullName from Firestore user fields.
 */
function brevoExtractUserNames(array $userFields): array {
    $first = trim(fsStr($userFields, 'firstName'));
    $last = trim(fsStr($userFields, 'lastName'));

    if ($first === '' && $last === '') {
        $combined = trim(fsStr($userFields, 'displayName') ?: fsStr($userFields, 'name'));
        if ($combined !== '') {
            $parts = explode(' ', (string) preg_replace('/\s+/', ' ', $combined), 2);
            $first = trim($parts[0]);
            $last = isset($parts[1]) ? trim($parts[1]) : '';
        }
    }

    $capFirst = brevoCapitalizeName($first);
    $capLast = brevoCapitalizeName($last);
    $full = trim($capFirst . ' ' . $capLast);

    return [
        'firstName' => mb_substr($capFirst, 0, 80),
        'lastName' => mb_substr($capLast, 0, 80),
        'fullName' => mb_substr($full, 0, 120),
    ];
}

/**
 * Parses an ISO date of birth and dynamically calculates current age in America/Martinique.
 * Rejects invalid dates, future dates, and ages > 120 years.
 */
function brevoParseDateOfBirthAndAge(string $rawDob): array {
    $clean = trim($rawDob);
    if ($clean === '') {
        return ['dobYmd' => '', 'age' => null];
    }

    $ymdCandidate = '';
    if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $clean, $m)) {
        $ymdCandidate = $m[1];
    } else {
        $ts = strtotime($clean);
        if ($ts !== false) {
            $ymdCandidate = gmdate('Y-m-d', $ts);
        }
    }

    if ($ymdCandidate === '') {
        return ['dobYmd' => '', 'age' => null];
    }

    $parts = explode('-', $ymdCandidate);
    if (count($parts) !== 3 || !checkdate((int) $parts[1], (int) $parts[2], (int) $parts[0])) {
        return ['dobYmd' => '', 'age' => null];
    }

    try {
        $tz = new DateTimeZone('America/Martinique');
    } catch (Throwable $e) {
        $tz = new DateTimeZone('UTC');
    }

    try {
        $dob = new DateTimeImmutable($ymdCandidate . ' 00:00:00', $tz);
        $today = new DateTimeImmutable('today', $tz);
        if ($dob > $today) {
            return ['dobYmd' => '', 'age' => null];
        }
        $age = (int) $today->format('Y') - (int) $dob->format('Y');
        if ($today->format('md') < $dob->format('md')) {
            $age--;
        }
        if ($age < 0 || $age > 120) {
            return ['dobYmd' => '', 'age' => null];
        }
        return ['dobYmd' => $ymdCandidate, 'age' => $age];
    } catch (Throwable $e) {
        return ['dobYmd' => '', 'age' => null];
    }
}

/**
 * Assigns a weekly driver motivation badge according to OpenFood spec thresholds.
 */
function brevoAssignDriverBadge(int $weeklyDeliveries, ?float $avgRating = null): array {
    if ($weeklyDeliveries >= 50 && ($avgRating === null || $avgRating >= 4.8)) {
        return [
            'badge' => 'Elite',
            'color' => '#F59E0B',
            'message' => 'Performance exceptionnelle cette semaine !',
        ];
    }
    if ($weeklyDeliveries >= 30 && ($avgRating === null || $avgRating >= 4.5)) {
        return [
            'badge' => 'Top Livreur',
            'color' => '#10B981',
            'message' => 'Tu es dans le top de notre réseau !',
        ];
    }
    if ($weeklyDeliveries >= 15) {
        return [
            'badge' => 'En progression',
            'color' => '#3B82F6',
            'message' => 'Beau travail, continue sur cette lancée !',
        ];
    }
    return [
        'badge' => 'Bon départ',
        'color' => '#64748B',
        'message' => 'Chaque livraison compte, tu progresses !',
    ];
}

/**
 * Normalizes DROM-COM (Martinique, Guadeloupe, Guyane, Réunion) and France phone numbers to E.164 (+596..., +33...).
 */
function brevoNormalizePhoneE164(string $rawPhone): string {
    $cleaned = trim((string) preg_replace('/[^0-9+]/', '', trim($rawPhone)));
    if ($cleaned === '') {
        return '';
    }
    if (strpos($cleaned, '00') === 0) {
        $cleaned = '+' . substr($cleaned, 2);
    }

    if ($cleaned[0] !== '+') {
        $digits = (string) preg_replace('/[^0-9]/', '', $cleaned);
        if (strlen($digits) === 10 && $digits[0] === '0') {
            $prefix4 = substr($digits, 0, 4);
            if (in_array($prefix4, ['0696', '0596'], true)) {
                $cleaned = '+596' . substr($digits, 1);
            } elseif (in_array($prefix4, ['0690', '0691', '0590'], true)) {
                $cleaned = '+590' . substr($digits, 1);
            } elseif (in_array($prefix4, ['0694', '0594'], true)) {
                $cleaned = '+594' . substr($digits, 1);
            } elseif (in_array($prefix4, ['0692', '0693', '0262'], true)) {
                $cleaned = '+262' . substr($digits, 1);
            } elseif (preg_match('/^0[1-9][0-9]{8}$/', $digits)) {
                $cleaned = '+33' . substr($digits, 1);
            }
        } elseif (strlen($digits) >= 11 && preg_match('/^(596|590|594|262|33)[0-9]+$/', $digits)) {
            $cleaned = '+' . $digits;
        } else {
            return '';
        }
    } else {
        $cleaned = '+' . preg_replace('/[^0-9]/', '', substr($cleaned, 1));
    }

    return preg_match('/^\+[1-9][0-9]{7,14}$/', $cleaned) ? $cleaned : '';
}

function sendOvhFallbackMail(
    string $toEmail,
    string $subject,
    string $htmlContent,
    string $senderName = 'OpenFood',
    string $senderEmail = 'noreply@openfood.fr',
    string $replyToEmail = 'contact@openfood.fr',
    array $attachments = []
): bool {
    $cleanTo = str_replace(["\r", "\n"], '', trim($toEmail));
    $cleanSenderEmail = str_replace(["\r", "\n"], '', trim($senderEmail));
    $cleanReplyTo = str_replace(["\r", "\n"], '', trim($replyToEmail));
    $cleanSenderName = str_replace(["\r", "\n", '<', '>'], '', trim($senderName)) ?: 'OpenFood';

    if ($cleanTo === '' || !filter_var($cleanTo, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    if (!filter_var($cleanSenderEmail, FILTER_VALIDATE_EMAIL)) {
        $cleanSenderEmail = 'noreply@openfood.fr';
    }
    if (!filter_var($cleanReplyTo, FILTER_VALIDATE_EMAIL)) {
        $cleanReplyTo = 'contact@openfood.fr';
    }

    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $encodedFromName = '=?UTF-8?B?' . base64_encode($cleanSenderName) . '?=';

    $validAttachments = [];
    foreach ($attachments as $att) {
        if (!is_array($att)) {
            continue;
        }
        $aName = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($att['name'] ?? 'document.pdf'));
        $aB64 = trim((string) ($att['contentBase64'] ?? ''));
        if ($aName !== '' && $aB64 !== '') {
            $validAttachments[] = ['name' => $aName, 'contentBase64' => $aB64];
        }
    }

    if (empty($validAttachments)) {
        $headers = implode("\r\n", [
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            "From: {$encodedFromName} <{$cleanSenderEmail}>",
            "Reply-To: {$cleanReplyTo}",
        ]);
        return (bool) @mail($cleanTo, $encodedSubject, $htmlContent, $headers, '-f ' . $cleanSenderEmail);
    }

    $boundary = '==OpenFood_Boundary_' . md5((string) microtime(true) . $cleanTo);
    $headers = implode("\r\n", [
        'MIME-Version: 1.0',
        "From: {$encodedFromName} <{$cleanSenderEmail}>",
        "Reply-To: {$cleanReplyTo}",
        "Content-Type: multipart/mixed; boundary=\"{$boundary}\"",
    ]);

    $body = "--{$boundary}\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($htmlContent)) . "\r\n";

    foreach ($validAttachments as $att) {
        $body .= "--{$boundary}\r\n"
            . "Content-Type: application/pdf; name=\"{$att['name']}\"\r\n"
            . "Content-Disposition: attachment; filename=\"{$att['name']}\"\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split($att['contentBase64']) . "\r\n";
    }
    $body .= "--{$boundary}--\r\n";

    return (bool) @mail($cleanTo, $encodedSubject, $body, $headers, '-f ' . $cleanSenderEmail);
}

/**
 * Unified OpenFood transactional email sender (supports optional PDF attachments).
 * Uses Brevo SMTP API when configured & enabled, with automatic OVH @mail() fallback unless forceBrevoOnly=true.
 */
function sendOpenFoodTransactionalEmail(array $params): array {
    $toEmail = str_replace(["\r", "\n"], '', trim((string) ($params['toEmail'] ?? '')));
    $toName = trim((string) ($params['toName'] ?? ''));
    $subject = trim((string) ($params['subject'] ?? ''));
    $htmlContent = (string) ($params['htmlContent'] ?? '');
    $tags = is_array($params['tags'] ?? null) ? array_values(array_filter(array_map('strval', $params['tags']))) : [];
    $attachments = is_array($params['attachments'] ?? null) ? $params['attachments'] : [];
    $forceBrevoOnly = !empty($params['forceBrevoOnly']);

    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['sent' => false, 'provider' => 'none', 'error' => 'Adresse e-mail destinataire invalide.'];
    }

    $cfg = loadBrevoConfig();
    $senderName = trim((string) ($cfg['senderName'] ?? 'OpenFood')) ?: 'OpenFood';
    $senderEmail = trim((string) ($cfg['senderEmail'] ?? 'noreply@openfood.fr')) ?: 'noreply@openfood.fr';
    $replyToEmail = trim((string) ($params['replyToEmail'] ?? ($cfg['replyToEmail'] ?? 'contact@openfood.fr')));
    if (!filter_var($replyToEmail, FILTER_VALIDATE_EMAIL)) {
        $replyToEmail = 'contact@openfood.fr';
    }

    $brevoActive = (
        $cfg['apiKey'] !== ''
        && !empty($cfg['enabled'])
        && (!empty($cfg['transactionalEmailEnabled']) || $forceBrevoOnly)
    );

    if ($brevoActive) {
        $recipient = ['email' => $toEmail];
        if ($toName !== '') {
            $recipient['name'] = mb_substr($toName, 0, 100);
        }
        $payload = [
            'sender' => [
                'name' => mb_substr($senderName, 0, 100),
                'email' => $senderEmail,
            ],
            'to' => [$recipient],
            'replyTo' => ['email' => $replyToEmail],
            'subject' => $subject,
            'htmlContent' => $htmlContent,
        ];
        if (!empty($tags)) {
            $payload['tags'] = array_slice($tags, 0, 10);
        }
        $brevoAttachments = [];
        foreach ($attachments as $att) {
            if (!is_array($att)) {
                continue;
            }
            $aName = trim((string) ($att['name'] ?? ''));
            $aB64 = trim((string) ($att['contentBase64'] ?? ''));
            if ($aName !== '' && $aB64 !== '') {
                $brevoAttachments[] = ['name' => $aName, 'content' => $aB64];
            }
        }
        if (!empty($brevoAttachments)) {
            $payload['attachment'] = $brevoAttachments;
        }

        $resp = brevoApiRequest('POST', '/smtp/email', $cfg['apiKey'], $payload, 25);
        if ($resp['ok']) {
            return [
                'sent' => true,
                'provider' => 'brevo',
                'messageId' => (string) ($resp['data']['messageId'] ?? ''),
            ];
        }

        if ($forceBrevoOnly) {
            return [
                'sent' => false,
                'provider' => 'brevo',
                'error' => (string) ($resp['error'] ?? 'Échec envoi via Brevo.'),
            ];
        }

        $ovhSent = sendOvhFallbackMail($toEmail, $subject, $htmlContent, $senderName, $senderEmail, $replyToEmail, $attachments);
        return [
            'sent' => $ovhSent,
            'provider' => 'ovh_fallback',
            'brevoError' => (string) ($resp['error'] ?? 'Erreur Brevo'),
            'error' => $ovhSent ? null : "Brevo et OVH ont échoué ({$resp['error']}).",
        ];
    }

    if ($forceBrevoOnly) {
        return [
            'sent' => false,
            'provider' => 'brevo',
            'error' => $cfg['apiKey'] === ''
                ? 'Clé API Brevo non renseignée.'
                : 'Brevo est actuellement désactivé dans les paramètres.',
        ];
    }

    $ovhSent = sendOvhFallbackMail($toEmail, $subject, $htmlContent, $senderName, $senderEmail, $replyToEmail, $attachments);
    return [
        'sent' => $ovhSent,
        'provider' => 'ovh',
        'error' => $ovhSent ? null : "L'envoi automatique de l'e-mail via OVH a échoué.",
    ];
}

/**
 * Sends a transactional SMS via Brevo API v3.
 * Note: Brevo SMS endpoint requires `recipient` in international format WITHOUT the leading '+'.
 */
function brevoSendTransactionalSms(
    string $recipientPhone,
    string $content,
    string $tag = 'openfood_admin',
    bool $forceTest = false
): array {
    $cfg = loadBrevoConfig();
    if ($cfg['apiKey'] === '') {
        return ['ok' => false, 'error' => 'Clé API Brevo non configurée. Configurez-la dans l\'onglet Brevo.'];
    }
    if (!$forceTest && (empty($cfg['enabled']) || empty($cfg['smsEnabled']))) {
        return ['ok' => false, 'error' => 'Les SMS Brevo sont désactivés dans les paramètres Brevo.'];
    }

    $e164 = brevoNormalizePhoneE164($recipientPhone);
    if ($e164 === '') {
        return ['ok' => false, 'error' => 'Numéro de téléphone invalide (format attendu : 0696..., +596..., 06...).'];
    }

    $cleanContent = trim($content);
    if ($cleanContent === '') {
        return ['ok' => false, 'error' => 'Le contenu du SMS est vide.'];
    }
    if (mb_strlen($cleanContent) > 640) {
        $cleanContent = mb_substr($cleanContent, 0, 640);
    }

    $payload = [
        'sender' => sanitizeBrevoSmsSender((string) ($cfg['smsSender'] ?? 'OpenFood')),
        'recipient' => ltrim($e164, '+'),
        'content' => $cleanContent,
        'type' => 'transactional',
        'unicodeEnabled' => true,
        'tag' => mb_substr(trim($tag) ?: 'openfood_admin', 0, 50),
    ];

    $resp = brevoApiRequest('POST', '/transactionalSMS/sms', $cfg['apiKey'], $payload, 20);
    if (!$resp['ok']) {
        return [
            'ok' => false,
            'recipient' => $e164,
            'error' => (string) ($resp['error'] ?? 'Échec de l\'envoi du SMS via Brevo.'),
        ];
    }

    $data = is_array($resp['data']) ? $resp['data'] : [];
    return [
        'ok' => true,
        'recipient' => $e164,
        'messageId' => (string) ($data['messageId'] ?? ($data['reference'] ?? '')),
        'smsCount' => isset($data['smsCount']) ? (int) $data['smsCount'] : null,
        'usedCredits' => isset($data['usedCredits']) ? (float) $data['usedCredits'] : null,
        'remainingCredits' => isset($data['remainingCredits']) ? (float) $data['remainingCredits'] : null,
    ];
}

/**
 * Local failed queue for automatic retry of events/contacts during the nightly cron.
 */
function brevoLoadFailedQueue(): array {
    $path = brevoFailedQueuePath();
    if (!is_file($path)) {
        return [];
    }
    $raw = @file_get_contents($path);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($decoded) ? $decoded : [];
}

function brevoSaveFailedQueue(array $queue): void {
    $path = brevoFailedQueuePath();
    $trimmed = array_slice(array_values($queue), -500);
    $json = json_encode($trimmed, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        return;
    }
    $tmp = $path . '.tmp';
    if (@file_put_contents($tmp, $json, LOCK_EX) !== false && @rename($tmp, $path)) {
        @chmod($path, 0600);
        return;
    }
    if (is_file($tmp)) {
        @unlink($tmp);
    }
    @file_put_contents($path, $json, LOCK_EX);
    @chmod($path, 0600);
}

function brevoEnqueueFailedItem(array $item): void {
    $queue = brevoLoadFailedQueue();
    $item['queuedAt'] = gmdate('Y-m-d\TH:i:s\Z');
    $item['attempts'] = isset($item['attempts']) ? (int) $item['attempts'] : 1;
    $queue[] = $item;
    brevoSaveFailedQueue($queue);
}

function brevoRetryFailedQueue(string $apiKey): array {
    $queue = brevoLoadFailedQueue();
    if (empty($queue) || trim($apiKey) === '') {
        return ['retried' => 0, 'recovered' => 0, 'remaining' => count($queue)];
    }

    $recovered = 0;
    $remaining = [];
    foreach ($queue as $item) {
        if (!is_array($item)) {
            continue;
        }
        $kind = (string) ($item['kind'] ?? '');
        $payload = is_array($item['payload'] ?? null) ? $item['payload'] : null;
        $attempts = (int) ($item['attempts'] ?? 1);
        if ($payload === null || $attempts >= 5) {
            continue;
        }

        if ($kind === 'event') {
            $resp = brevoApiRequest('POST', '/events', $apiKey, $payload, 10);
        } elseif ($kind === 'contact') {
            $resp = brevoApiRequest('POST', '/contacts', $apiKey, $payload, 12);
        } else {
            continue;
        }

        if ($resp['ok']) {
            $recovered++;
        } else {
            $item['attempts'] = $attempts + 1;
            $item['lastError'] = (string) ($resp['error'] ?? '');
            $remaining[] = $item;
        }
    }

    brevoSaveFailedQueue($remaining);
    return [
        'retried' => count($queue),
        'recovered' => $recovered,
        'remaining' => count($remaining),
    ];
}

/**
 * Tracks a real-time custom behavioral event in Brevo via POST /v3/events.
 * Queues network/5xx/429 failures in _brevo_failed_queue.json for automatic retry.
 */
function brevoTrackEvent(
    string $email,
    string $eventName,
    array $eventProperties = [],
    array $contactProperties = []
): array {
    $cleanEmail = strtolower(str_replace(["\r", "\n"], '', trim($email)));
    if ($cleanEmail === '' || !filter_var($cleanEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'skipped' => true, 'reason' => 'invalid_email'];
    }

    $cleanEventName = (string) preg_replace('/[^A-Za-z0-9_-]/', '_', trim($eventName));
    if ($cleanEventName === '') {
        return ['ok' => false, 'skipped' => true, 'reason' => 'invalid_event_name'];
    }

    $cfg = loadBrevoConfig();
    if ($cfg['apiKey'] === '' || empty($cfg['enabled']) || empty($cfg['eventsEnabled'])) {
        return ['ok' => false, 'skipped' => true, 'reason' => 'disabled'];
    }

    $payload = [
        'event_name' => mb_substr($cleanEventName, 0, 255),
        'event_date' => gmdate('Y-m-d\TH:i:s\Z'),
        'identifiers' => ['email_id' => $cleanEmail],
    ];
    if (!empty($eventProperties)) {
        $payload['event_properties'] = $eventProperties;
    }
    if (!empty($contactProperties)) {
        $payload['contact_properties'] = $contactProperties;
    }

    $resp = brevoApiRequest('POST', '/events', $cfg['apiKey'], $payload, 10);
    if (!$resp['ok']) {
        $code = (int) ($resp['httpCode'] ?? 0);
        if ($code === 0 || $code === 429 || $code >= 500) {
            brevoEnqueueFailedItem([
                'kind' => 'event',
                'payload' => $payload,
                'lastError' => (string) ($resp['error'] ?? ''),
            ]);
        }
    }

    return [
        'ok' => $resp['ok'],
        'event' => $cleanEventName,
        'email' => $cleanEmail,
        'error' => $resp['ok'] ? null : $resp['error'],
    ];
}

/**
 * Writes a job execution entry into Firestore brevo_job_logs (best-effort).
 */
function brevoLogJobToFirestore(
    string $projectId,
    string $adminToken,
    string $jobName,
    string $status,
    string $errorMessage = '',
    ?string $targetId = null,
    array $meta = []
): void {
    if ($projectId === '' || $adminToken === '') {
        return;
    }
    $url = 'https://firestore.googleapis.com/v1/projects/' . rawurlencode($projectId)
        . '/databases/(default)/documents/brevo_job_logs';
    $fields = [
        'jobName' => ['stringValue' => mb_substr($jobName, 0, 100)],
        'status' => ['stringValue' => mb_substr($status, 0, 30)],
        'errorMessage' => ['stringValue' => mb_substr($errorMessage, 0, 500)],
        'createdAt' => ['timestampValue' => gmdate('Y-m-d\TH:i:s\Z')],
    ];
    if ($targetId !== null && $targetId !== '') {
        $fields['targetId'] = ['stringValue' => mb_substr($targetId, 0, 128)];
    }
    if (isset($meta['durationMs'])) {
        $fields['durationMs'] = ['integerValue' => (string) (int) $meta['durationMs']];
    }
    if (isset($meta['syncedCount'])) {
        $fields['syncedCount'] = ['integerValue' => (string) (int) $meta['syncedCount']];
    }
    if (isset($meta['failedCount'])) {
        $fields['failedCount'] = ['integerValue' => (string) (int) $meta['failedCount']];
    }
    if (!empty($meta['triggeredBy'])) {
        $fields['triggeredBy'] = ['stringValue' => mb_substr((string) $meta['triggeredBy'], 0, 80)];
    }
    httpRequest(
        'POST',
        $url,
        [
            'Authorization: Bearer ' . $adminToken,
            'Content-Type: application/json',
        ],
        json_encode(['fields' => $fields], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        8
    );
}

/**
 * Paginates through a Firestore collection using the REST API and an Admin OAuth2 token.
 */
function firestoreListCollectionDocuments(
    string $projectId,
    string $collection,
    string $accessToken,
    int $maxDocs = 1500
): array {
    $documents = [];
    $pageToken = '';
    $baseUrl = 'https://firestore.googleapis.com/v1/projects/' . rawurlencode($projectId)
        . '/databases/(default)/documents/' . rawurlencode($collection);

    do {
        $query = 'pageSize=300';
        if ($pageToken !== '') {
            $query .= '&pageToken=' . rawurlencode($pageToken);
        }
        $resp = httpRequest(
            'GET',
            $baseUrl . '?' . $query,
            ['Authorization: Bearer ' . $accessToken],
            null,
            20
        );
        if ($resp['error'] !== null || $resp['httpCode'] !== 200 || !is_array($resp['data'])) {
            $err = (string) ($resp['data']['error']['message'] ?? ($resp['error'] ?? ('HTTP ' . $resp['httpCode'])));
            return ['ok' => false, 'documents' => $documents, 'error' => $err];
        }
        $pageDocs = is_array($resp['data']['documents'] ?? null) ? $resp['data']['documents'] : [];
        foreach ($pageDocs as $doc) {
            if (!is_array($doc) || !is_array($doc['fields'] ?? null)) {
                continue;
            }
            $nameParts = explode('/', (string) ($doc['name'] ?? ''));
            $docId = end($nameParts);
            if ($docId === false || $docId === '') {
                continue;
            }
            $documents[] = ['id' => (string) $docId, 'fields' => $doc['fields']];
            if (count($documents) >= $maxDocs) {
                break 2;
            }
        }
        $pageToken = trim((string) ($resp['data']['nextPageToken'] ?? ''));
    } while ($pageToken !== '');

    return ['ok' => true, 'documents' => $documents, 'error' => null];
}

/**
 * Ensures OpenFood custom attributes (Block 2 complete), folder, and segmented lists exist inside Brevo CRM.
 */
function brevoEnsureCrmStructure(string $apiKey, array &$cfg): array {
    $errors = [];

    $existingAttrs = [];
    $attrResp = brevoApiRequest('GET', '/contacts/attributes', $apiKey, null, 15);
    if ($attrResp['ok'] && is_array($attrResp['data']['attributes'] ?? null)) {
        foreach ($attrResp['data']['attributes'] as $attr) {
            if (is_array($attr) && !empty($attr['name'])) {
                $existingAttrs[strtoupper((string) $attr['name'])] = true;
            }
        }
    }

    if (isset($existingAttrs['PRENOM']) || isset($existingAttrs['NOM'])) {
        $cfg['nameAttrMode'] = 'fr';
    } elseif (isset($existingAttrs['FIRSTNAME']) || isset($existingAttrs['LASTNAME'])) {
        $cfg['nameAttrMode'] = 'en';
    } elseif ($cfg['nameAttrMode'] === '') {
        $cfg['nameAttrMode'] = 'en';
    }

    $requiredCustomAttrs = [
        // Common identity
        'OPENFOOD_ROLE' => 'text',
        'USER_TYPE' => 'text',
        'OPENFOOD_UID' => 'text',
        'DATE_OF_BIRTH' => 'date',
        'AGE' => 'float',
        // Customers
        'NB_COMMANDES' => 'float',
        'TOTAL_ORDERS' => 'float',
        'TOTAL_DEPENSE_EUR' => 'float',
        'LIFETIME_VALUE' => 'float',
        'LOYALTY_POINTS' => 'float',
        'DERNIERE_COMMANDE' => 'date',
        'LAST_ORDER_DATE' => 'date',
        'FAVORITE_RESTAURANT' => 'text',
        // Restaurants
        'RESTAURANT_NAME' => 'text',
        'WEEKLY_ORDERS_COUNT' => 'float',
        'CA_SEMAINE' => 'float',
        'COMMISSION' => 'float',
        'VIREMENT_NET' => 'float',
        'TICKET_MOYEN_30J' => 'float',
        // Drivers
        'WEEKLY_DELIVERIES' => 'float',
        'GAINS_SEMAINE' => 'float',
        'BADGE_CURRENT' => 'text',
        'AVG_RATING' => 'float',
        'TAUX_PONCTUALITE' => 'float',
    ];
    foreach ($requiredCustomAttrs as $attrName => $attrType) {
        if (isset($existingAttrs[$attrName])) {
            continue;
        }
        $createAttrResp = brevoApiRequest(
            'POST',
            '/contacts/attributes/normal/' . rawurlencode($attrName),
            $apiKey,
            ['type' => $attrType],
            12
        );
        if (!$createAttrResp['ok'] && $createAttrResp['httpCode'] !== 400) {
            $errors[] = "Attribut {$attrName} : " . $createAttrResp['error'];
        }
    }

    $folderName = 'OpenFood CRM';
    $folderId = $cfg['lists']['folderId'] ?? null;
    if (is_int($folderId) && $folderId > 0) {
        $chkFolder = brevoApiRequest('GET', '/contacts/folders/' . $folderId, $apiKey, null, 10);
        if (!$chkFolder['ok'] && $chkFolder['httpCode'] === 404) {
            $folderId = null;
        }
    }
    if (!is_int($folderId) || $folderId <= 0) {
        $foldersResp = brevoApiRequest('GET', '/contacts/folders?limit=50', $apiKey, null, 12);
        if ($foldersResp['ok'] && is_array($foldersResp['data']['folders'] ?? null)) {
            foreach ($foldersResp['data']['folders'] as $f) {
                if (is_array($f) && mb_strtolower(trim((string) ($f['name'] ?? ''))) === mb_strtolower($folderName)) {
                    $folderId = (int) ($f['id'] ?? 0);
                    break;
                }
            }
        }
    }
    if (!is_int($folderId) || $folderId <= 0) {
        $createFolder = brevoApiRequest('POST', '/contacts/folders', $apiKey, ['name' => $folderName], 12);
        if ($createFolder['ok'] && !empty($createFolder['data']['id'])) {
            $folderId = (int) $createFolder['data']['id'];
        } else {
            $errors[] = 'Dossier CRM : ' . ($createFolder['error'] ?? 'échec création');
        }
    }
    $cfg['lists']['folderId'] = ($folderId && $folderId > 0) ? $folderId : null;

    $listSpecs = [
        'customers' => 'OpenFood — Clients',
        'restaurants' => 'OpenFood — Restaurants',
        'drivers' => 'OpenFood — Livreurs',
    ];
    $existingListsByName = [];
    $allListsResp = brevoApiRequest('GET', '/contacts/lists?limit=50', $apiKey, null, 12);
    if ($allListsResp['ok'] && is_array($allListsResp['data']['lists'] ?? null)) {
        foreach ($allListsResp['data']['lists'] as $l) {
            if (is_array($l) && !empty($l['name']) && !empty($l['id'])) {
                $existingListsByName[mb_strtolower(trim((string) $l['name']))] = (int) $l['id'];
            }
        }
    }

    foreach ($listSpecs as $segKey => $listName) {
        $curListId = $cfg['lists'][$segKey] ?? null;
        if (is_int($curListId) && $curListId > 0) {
            $chkList = brevoApiRequest('GET', '/contacts/lists/' . $curListId, $apiKey, null, 10);
            if ($chkList['ok']) {
                continue;
            }
            if ($chkList['httpCode'] === 404) {
                $curListId = null;
            }
        }
        $lookupKey = mb_strtolower($listName);
        if (isset($existingListsByName[$lookupKey])) {
            $cfg['lists'][$segKey] = $existingListsByName[$lookupKey];
            continue;
        }
        if ($cfg['lists']['folderId'] !== null) {
            $createList = brevoApiRequest(
                'POST',
                '/contacts/lists',
                $apiKey,
                ['name' => $listName, 'folderId' => (int) $cfg['lists']['folderId']],
                12
            );
            if ($createList['ok'] && !empty($createList['data']['id'])) {
                $cfg['lists'][$segKey] = (int) $createList['data']['id'];
            } else {
                $errors[] = "Liste {$listName} : " . ($createList['error'] ?? 'échec création');
            }
        }
    }

    saveBrevoConfig($cfg);

    return [
        'ok' => empty($errors),
        'lists' => $cfg['lists'],
        'nameAttrMode' => $cfg['nameAttrMode'],
        'errors' => $errors,
    ];
}

function brevoFetchListStats(string $apiKey, array $cfg): array {
    $specs = [
        'customers' => 'OpenFood — Clients',
        'restaurants' => 'OpenFood — Restaurants',
        'drivers' => 'OpenFood — Livreurs',
    ];
    $stats = [];
    foreach ($specs as $key => $defaultName) {
        $listId = isset($cfg['lists'][$key]) && is_numeric($cfg['lists'][$key]) ? (int) $cfg['lists'][$key] : null;
        if ($listId === null || $listId <= 0 || trim($apiKey) === '') {
            $stats[$key] = [
                'id' => null,
                'name' => $defaultName,
                'totalSubscribers' => null,
                'exists' => false,
            ];
            continue;
        }
        $resp = brevoApiRequest('GET', '/contacts/lists/' . $listId, $apiKey, null, 10);
        if ($resp['ok'] && is_array($resp['data'])) {
            $stats[$key] = [
                'id' => $listId,
                'name' => (string) ($resp['data']['name'] ?? $defaultName),
                'totalSubscribers' => (int) ($resp['data']['totalSubscribers'] ?? ($resp['data']['uniqueSubscribers'] ?? 0)),
                'exists' => true,
            ];
        } else {
            $stats[$key] = [
                'id' => $listId,
                'name' => $defaultName,
                'totalSubscribers' => null,
                'exists' => false,
            ];
        }
    }
    return $stats;
}

function brevoBuildContactAttributes(
    string $fullName,
    string $phoneE164,
    array $extra = [],
    string $nameAttrMode = 'en',
    string $explicitFirstName = '',
    string $explicitLastName = ''
): array {
    $attrs = [];
    $first = brevoCapitalizeName($explicitFirstName);
    $last = brevoCapitalizeName($explicitLastName);

    if ($first === '' && $last === '') {
        $cleanName = trim((string) preg_replace('/\s+/', ' ', $fullName));
        if ($cleanName !== '') {
            $parts = explode(' ', $cleanName, 2);
            $first = brevoCapitalizeName($parts[0]);
            $last = isset($parts[1]) ? brevoCapitalizeName($parts[1]) : '';
        }
    }

    if ($nameAttrMode === 'fr') {
        if ($first !== '') {
            $attrs['PRENOM'] = mb_substr($first, 0, 80);
        }
        if ($last !== '') {
            $attrs['NOM'] = mb_substr($last, 0, 80);
        }
    } else {
        if ($first !== '') {
            $attrs['FIRSTNAME'] = mb_substr($first, 0, 80);
        }
        if ($last !== '') {
            $attrs['LASTNAME'] = mb_substr($last, 0, 80);
        }
    }

    // Contact attribute SMS in Brevo requires E.164 WITH leading '+'
    if ($phoneE164 !== '') {
        $attrs['SMS'] = $phoneE164;
    }

    foreach ($extra as $k => $v) {
        if ($v === null || $v === '') {
            continue;
        }
        $attrs[$k] = $v;
    }

    return $attrs;
}

/**
 * Best-effort single contact upsert into Brevo CRM. Never throws or blocks business flows.
 */
function brevoUpsertSingleContact(
    string $segment,
    string $email,
    string $fullName = '',
    string $rawPhone = '',
    array $extraAttrs = [],
    string $explicitFirstName = '',
    string $explicitLastName = ''
): array {
    $cleanEmail = strtolower(str_replace(["\r", "\n"], '', trim($email)));
    if ($cleanEmail === '' || !filter_var($cleanEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'skipped' => true, 'reason' => 'invalid_email'];
    }

    $cfg = loadBrevoConfig();
    if ($cfg['apiKey'] === '' || empty($cfg['enabled']) || empty($cfg['crmSyncEnabled'])) {
        return ['ok' => false, 'skipped' => true, 'reason' => 'disabled'];
    }

    $listId = isset($cfg['lists'][$segment]) && is_numeric($cfg['lists'][$segment]) ? (int) $cfg['lists'][$segment] : null;
    if ($listId === null || $listId <= 0) {
        brevoEnsureCrmStructure($cfg['apiKey'], $cfg);
        $listId = isset($cfg['lists'][$segment]) && is_numeric($cfg['lists'][$segment]) ? (int) $cfg['lists'][$segment] : null;
    }

    $phoneE164 = brevoNormalizePhoneE164($rawPhone);
    $nameMode = $cfg['nameAttrMode'] !== '' ? $cfg['nameAttrMode'] : 'en';
    $attrs = brevoBuildContactAttributes($fullName, $phoneE164, $extraAttrs, $nameMode, $explicitFirstName, $explicitLastName);

    $payload = [
        'email' => $cleanEmail,
        'updateEnabled' => true,
    ];
    if (!empty($attrs)) {
        $payload['attributes'] = $attrs;
    }
    if ($listId !== null && $listId > 0) {
        $payload['listIds'] = [$listId];
    }

    $resp = brevoApiRequest('POST', '/contacts', $cfg['apiKey'], $payload, 12);
    if (!$resp['ok'] && isset($payload['attributes']['SMS'])) {
        $errLower = strtolower((string) ($resp['error'] ?? ''));
        if (
            strpos($errLower, 'sms') !== false
            || strpos($errLower, 'duplicate') !== false
            || strpos($errLower, 'already associated') !== false
            || strpos($errLower, 'phone') !== false
            || $resp['httpCode'] === 400
        ) {
            unset($payload['attributes']['SMS']);
            $resp = brevoApiRequest('POST', '/contacts', $cfg['apiKey'], $payload, 12);
        }
    }

    return [
        'ok' => $resp['ok'],
        'email' => $cleanEmail,
        'error' => $resp['ok'] ? null : $resp['error'],
    ];
}

/**
 * Parallel batch upsert of contacts into Brevo CRM (concurrency 8 via curl_multi).
 * Automatically retries contacts rejected because of duplicate/invalid SMS phone numbers without the SMS attribute.
 */
function brevoUpsertContactsBatch(array $items, string $apiKey, int $concurrency = 8): array {
    $syncedCount = 0;
    $failedCount = 0;
    $retriedWithoutSms = 0;
    $errors = [];
    $failedPayloads = [];

    if (empty($items) || trim($apiKey) === '') {
        return [
            'syncedCount' => 0,
            'failedCount' => 0,
            'retriedWithoutSms' => 0,
            'errors' => [],
            'failedPayloads' => [],
        ];
    }

    $url = OPENFOOD_BREVO_API_BASE . '/contacts';
    $headers = [
        'accept: application/json',
        'content-type: application/json',
        'api-key: ' . trim($apiKey),
    ];

    $chunks = array_chunk(array_values($items), max(1, $concurrency));
    $retryQueue = [];

    foreach ($chunks as $chunk) {
        $mh = curl_multi_init();
        $handles = [];
        foreach ($chunk as $idx => $payload) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_TIMEOUT, 15);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            curl_multi_add_handle($mh, $ch);
            $handles[$idx] = ['ch' => $ch, 'payload' => $payload];
        }

        $running = null;
        do {
            curl_multi_exec($mh, $running);
            if ($running > 0) {
                curl_multi_select($mh, 0.2);
            }
        } while ($running > 0);

        foreach ($handles as $entry) {
            $ch = $entry['ch'];
            $payload = $entry['payload'];
            $raw = curl_multi_getcontent($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);

            if ($curlErr === '' && $httpCode >= 200 && $httpCode < 300) {
                $syncedCount++;
                continue;
            }

            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            $errMsg = is_array($decoded) ? trim((string) ($decoded['message'] ?? '')) : '';
            if ($errMsg === '') {
                $errMsg = $curlErr !== '' ? $curlErr : ('HTTP ' . $httpCode);
            }

            if (isset($payload['attributes']['SMS'])) {
                $errLower = strtolower($errMsg);
                if (
                    strpos($errLower, 'sms') !== false
                    || strpos($errLower, 'duplicate') !== false
                    || strpos($errLower, 'already associated') !== false
                    || strpos($errLower, 'phone') !== false
                    || $httpCode === 400
                ) {
                    unset($payload['attributes']['SMS']);
                    $retryQueue[] = $payload;
                    continue;
                }
            }

            $failedCount++;
            $failedPayloads[] = ['payload' => $payload, 'error' => $errMsg, 'httpCode' => $httpCode];
            if (count($errors) < 10) {
                $errors[] = ($payload['email'] ?? '?') . ' : ' . $errMsg;
            }
        }

        curl_multi_close($mh);
    }

    if (!empty($retryQueue)) {
        $retryChunks = array_chunk($retryQueue, max(1, $concurrency));
        foreach ($retryChunks as $chunk) {
            $mh = curl_multi_init();
            $handles = [];
            foreach ($chunk as $idx => $payload) {
                $ch = curl_init($url);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
                curl_setopt($ch, CURLOPT_TIMEOUT, 15);
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                curl_multi_add_handle($mh, $ch);
                $handles[$idx] = ['ch' => $ch, 'payload' => $payload];
            }

            $running = null;
            do {
                curl_multi_exec($mh, $running);
                if ($running > 0) {
                    curl_multi_select($mh, 0.2);
                }
            } while ($running > 0);

            foreach ($handles as $entry) {
                $ch = $entry['ch'];
                $payload = $entry['payload'];
                $raw = curl_multi_getcontent($ch);
                $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlErr = curl_error($ch);
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);

                if ($curlErr === '' && $httpCode >= 200 && $httpCode < 300) {
                    $syncedCount++;
                    $retriedWithoutSms++;
                } else {
                    $decoded = is_string($raw) ? json_decode($raw, true) : null;
                    $errMsg = is_array($decoded) ? trim((string) ($decoded['message'] ?? '')) : ($curlErr !== '' ? $curlErr : ('HTTP ' . $httpCode));
                    $failedCount++;
                    $failedPayloads[] = ['payload' => $payload, 'error' => $errMsg, 'httpCode' => $httpCode];
                    if (count($errors) < 10) {
                        $errors[] = ($payload['email'] ?? '?') . ' : ' . $errMsg;
                    }
                }
            }

            curl_multi_close($mh);
        }
    }

    return [
        'syncedCount' => $syncedCount,
        'failedCount' => $failedCount,
        'retriedWithoutSms' => $retriedWithoutSms,
        'errors' => $errors,
        'failedPayloads' => $failedPayloads,
    ];
}

/**
 * Full CRM sync batch with Block 2 metrics, dynamic age calculation, failed queue retry,
 * Firestore job logging, and internal alert email if failure rate exceeds 5%.
 */
function executeBrevoCrmSyncBatch(
    string $firebaseProjectId,
    string $adminToken,
    array $options = []
): array {
    $startedMs = (int) round(microtime(true) * 1000);
    $segmentFilter = trim((string) ($options['segment'] ?? 'all'));
    $triggeredBy = trim((string) ($options['triggeredBy'] ?? 'manual'));
    if (!in_array($segmentFilter, ['all', 'customers', 'restaurants', 'drivers'], true)) {
        return ['httpCode' => 400, 'payload' => ['success' => false, 'error' => 'Segment invalide (all, customers, restaurants ou drivers).']];
    }

    $cfg = loadBrevoConfig();
    if ($cfg['apiKey'] === '') {
        return ['httpCode' => 400, 'payload' => ['success' => false, 'error' => 'Clé API Brevo non configurée.']];
    }

    // 1. Replay queued transient failures before running the batch
    $queueRetryRes = brevoRetryFailedQueue($cfg['apiKey']);

    // 2. Ensure Brevo CRM attributes, folder, and lists
    $structRes = brevoEnsureCrmStructure($cfg['apiKey'], $cfg);
    $nameMode = $cfg['nameAttrMode'] !== '' ? $cfg['nameAttrMode'] : 'en';

    // 3. Load Firestore data
    $restaurantsRes = firestoreListCollectionDocuments($firebaseProjectId, 'restaurants', $adminToken, 500);
    $usersRes = firestoreListCollectionDocuments($firebaseProjectId, 'users', $adminToken, 1500);
    $ordersRes = firestoreListCollectionDocuments($firebaseProjectId, 'orders', $adminToken, 3000);

    if (!$usersRes['ok']) {
        $err = 'Erreur lecture utilisateurs Firestore : ' . (string) ($usersRes['error'] ?? '');
        brevoLogJobToFirestore($firebaseProjectId, $adminToken, 'daily_user_sync', 'failed', $err, null, [
            'triggeredBy' => $triggeredBy,
            'durationMs' => (int) round(microtime(true) * 1000) - $startedMs,
        ]);
        return ['httpCode' => 500, 'payload' => ['success' => false, 'error' => $err]];
    }

    $restoMap = [];
    foreach ($restaurantsRes['documents'] as $rDoc) {
        $restoMap[$rDoc['id']] = $rDoc['fields'];
    }

    $now = time();
    $cutoff7d = $now - (7 * 86400);
    $cutoff30d = $now - (30 * 86400);

    $clientStatsByUid = [];
    $clientStatsByEmail = [];
    $orderCustomers = [];
    $restoMetrics = [];
    $driverMetrics = [];

    foreach ($ordersRes['documents'] as $oDoc) {
        $of = $oDoc['fields'];
        $status = (int) (fsNum($of, 'status') ?? 0);
        if ($status === 4) {
            continue;
        }

        $uid = trim(fsStr($of, 'userId'));
        $cEmail = strtolower(str_replace(["\r", "\n"], '', trim(fsStr($of, 'customerEmail'))));
        $cName = trim(fsStr($of, 'customerName'));
        $cPhone = trim(fsStr($of, 'customerPhone'));
        $restoId = trim(fsStr($of, 'restaurantId'));
        $restoNameRaw = trim(fsStr($of, 'restaurantName'));
        if ($restoNameRaw === '' && $restoId !== '' && isset($restoMap[$restoId])) {
            $restoNameRaw = trim(fsStr($restoMap[$restoId], 'name'));
        }
        $restoNameParts = explode('·', $restoNameRaw);
        $cleanRestoName = trim($restoNameParts[0]) !== '' ? trim($restoNameParts[0]) : $restoNameRaw;

        $driverId = trim(fsStr($of, 'driverId') ?: fsStr($of, 'livreurId'));
        $totalEur = max(0.0, round((float) (fsNum($of, 'totalAmount') ?? 0.0), 2));
        $createdIso = fsTimestamp($of, 'createdAt');
        $deliveredIso = fsTimestamp($of, 'deliveredAt');
        $createdTs = $createdIso !== '' ? strtotime($createdIso) : false;
        $orderTs = ($deliveredIso !== '' ? (strtotime($deliveredIso) ?: $createdTs) : $createdTs);
        $ymd = $createdTs !== false ? gmdate('Y-m-d', $createdTs) : '';

        // Customer aggregates (all non-cancelled orders)
        if ($uid !== '') {
            if (!isset($clientStatsByUid[$uid])) {
                $clientStatsByUid[$uid] = ['count' => 0, 'totalEur' => 0.0, 'lastYmd' => '', 'restoCounts' => []];
            }
            $clientStatsByUid[$uid]['count']++;
            $clientStatsByUid[$uid]['totalEur'] += $totalEur;
            if ($ymd !== '' && $ymd > $clientStatsByUid[$uid]['lastYmd']) {
                $clientStatsByUid[$uid]['lastYmd'] = $ymd;
            }
            if ($cleanRestoName !== '') {
                $clientStatsByUid[$uid]['restoCounts'][$cleanRestoName] = ($clientStatsByUid[$uid]['restoCounts'][$cleanRestoName] ?? 0) + 1;
            }
        }
        if ($cEmail !== '' && filter_var($cEmail, FILTER_VALIDATE_EMAIL)) {
            if (!isset($clientStatsByEmail[$cEmail])) {
                $clientStatsByEmail[$cEmail] = ['count' => 0, 'totalEur' => 0.0, 'lastYmd' => '', 'restoCounts' => []];
            }
            $clientStatsByEmail[$cEmail]['count']++;
            $clientStatsByEmail[$cEmail]['totalEur'] += $totalEur;
            if ($ymd !== '' && $ymd > $clientStatsByEmail[$cEmail]['lastYmd']) {
                $clientStatsByEmail[$cEmail]['lastYmd'] = $ymd;
            }
            if ($cleanRestoName !== '') {
                $clientStatsByEmail[$cEmail]['restoCounts'][$cleanRestoName] = ($clientStatsByEmail[$cEmail]['restoCounts'][$cleanRestoName] ?? 0) + 1;
            }
            if (!isset($orderCustomers[$cEmail])) {
                $orderCustomers[$cEmail] = ['uid' => $uid, 'name' => $cName, 'phone' => $cPhone];
            }
        }

        // Delivered order metrics (Restaurants & Drivers)
        if ($status === 3 && $orderTs !== false) {
            $restoFields = ($restoId !== '' && isset($restoMap[$restoId])) ? $restoMap[$restoId] : [];
            $split = computeAuthoritativeOrderSplit($of, $restoFields, []);

            if ($restoId !== '') {
                if (!isset($restoMetrics[$restoId])) {
                    $restoMetrics[$restoId] = [
                        'weeklyOrdersCount' => 0,
                        'caSemaineEur' => 0.0,
                        'commissionSemaineEur' => 0.0,
                        'virementNetSemaineEur' => 0.0,
                        'orders30jCount' => 0,
                        'ca30jEur' => 0.0,
                    ];
                }
                if ($orderTs >= $cutoff7d) {
                    $restoMetrics[$restoId]['weeklyOrdersCount']++;
                    $restoMetrics[$restoId]['caSemaineEur'] += (float) ($split['foodGrossAmountEur'] > 0 ? $split['foodGrossAmountEur'] : $split['totalEur']);
                    $restoMetrics[$restoId]['commissionSemaineEur'] += ((int) $split['commissionCents']) / 100.0;
                    $restoMetrics[$restoId]['virementNetSemaineEur'] += (float) $split['restaurantEur'];
                }
                if ($orderTs >= $cutoff30d) {
                    $restoMetrics[$restoId]['orders30jCount']++;
                    $restoMetrics[$restoId]['ca30jEur'] += (float) ($split['foodGrossAmountEur'] > 0 ? $split['foodGrossAmountEur'] : $split['totalEur']);
                }
            }

            if ($driverId !== '') {
                if (!isset($driverMetrics[$driverId])) {
                    $driverMetrics[$driverId] = [
                        'weeklyDeliveries' => 0,
                        'gainsSemaineEur' => 0.0,
                        'timedCount' => 0,
                        'onTimeCount' => 0,
                        'ratingSum' => 0.0,
                        'ratingCount' => 0,
                    ];
                }
                if ($orderTs >= $cutoff7d) {
                    $driverMetrics[$driverId]['weeklyDeliveries']++;
                    $driverGain = fsNum($of, 'driverPayout');
                    $driverMetrics[$driverId]['gainsSemaineEur'] += ($driverGain !== null && $driverGain >= 0) ? $driverGain : (float) $split['driverEur'];
                }
                // Punctuality check (non Click & Collect delivered orders)
                $delivTs = $deliveredIso !== '' ? strtotime($deliveredIso) : false;
                if (!$split['isClickAndCollect'] && $createdTs !== false && $delivTs !== false && $delivTs >= $createdTs) {
                    $durMin = ($delivTs - $createdTs) / 60.0;
                    $prepMin = (int) (fsNum($of, 'prepTimeMinutes') ?? 20);
                    $slaMin = max(45, $prepMin + 25);
                    $driverMetrics[$driverId]['timedCount']++;
                    if ($durMin <= $slaMin) {
                        $driverMetrics[$driverId]['onTimeCount']++;
                    }
                }
                // Driver rating aggregation (prefer driverRating, fallback clientRating)
                $dRating = fsNum($of, 'driverRating');
                if ($dRating === null || $dRating < 1 || $dRating > 5) {
                    $dRating = fsNum($of, 'clientRating');
                }
                if ($dRating !== null && $dRating >= 1 && $dRating <= 5) {
                    $driverMetrics[$driverId]['ratingSum'] += (float) $dRating;
                    $driverMetrics[$driverId]['ratingCount']++;
                }
            }
        }
    }

    $resolveFavoriteResto = static function (?array $stat): string {
        if ($stat === null || empty($stat['restoCounts'])) {
            return '';
        }
        arsort($stat['restoCounts']);
        $topName = array_key_first($stat['restoCounts']);
        return is_string($topName) ? mb_substr($topName, 0, 100) : '';
    };

    $contactsByKey = [];
    $registerContact = static function (
        string $segment,
        string $email,
        string $fullName,
        string $rawPhone,
        array $extra,
        string $explicitFirst = '',
        string $explicitLast = ''
    ) use (&$contactsByKey, $cfg, $nameMode, $segmentFilter): void {
        if ($segmentFilter !== 'all' && $segmentFilter !== $segment) {
            return;
        }
        $cleanEmail = strtolower(str_replace(["\r", "\n"], '', trim($email)));
        if ($cleanEmail === '' || !filter_var($cleanEmail, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $dedupKey = $segment . '|' . $cleanEmail;
        $listId = isset($cfg['lists'][$segment]) && is_numeric($cfg['lists'][$segment]) ? (int) $cfg['lists'][$segment] : null;
        $phoneE164 = brevoNormalizePhoneE164($rawPhone);

        if (isset($contactsByKey[$dedupKey])) {
            if (empty($contactsByKey[$dedupKey]['attributes']['SMS']) && $phoneE164 !== '') {
                $contactsByKey[$dedupKey]['attributes']['SMS'] = $phoneE164;
            }
            foreach ($extra as $ek => $ev) {
                if ($ev !== null && $ev !== '' && !isset($contactsByKey[$dedupKey]['attributes'][$ek])) {
                    $contactsByKey[$dedupKey]['attributes'][$ek] = $ev;
                }
            }
            return;
        }

        $attrs = brevoBuildContactAttributes($fullName, $phoneE164, $extra, $nameMode, $explicitFirst, $explicitLast);
        $item = [
            'email' => $cleanEmail,
            'updateEnabled' => true,
        ];
        if (!empty($attrs)) {
            $item['attributes'] = $attrs;
        }
        if ($listId !== null && $listId > 0) {
            $item['listIds'] = [$listId];
        }
        $contactsByKey[$dedupKey] = $item;
    };

    // 1. Restaurants from Firestore /restaurants
    foreach ($restoMap as $rId => $rf) {
        $rEmail = trim(fsStr($rf, 'email'));
        $rName = trim(fsStr($rf, 'name'));
        $rPhone = trim(fsStr($rf, 'phone'));
        if ($rEmail !== '') {
            $rm = $restoMetrics[$rId] ?? null;
            $ticket30j = ($rm !== null && $rm['orders30jCount'] > 0) ? round($rm['ca30jEur'] / $rm['orders30jCount'], 2) : 0.0;
            $registerContact('restaurants', $rEmail, $rName, $rPhone, [
                'OPENFOOD_ROLE' => 'restaurant',
                'USER_TYPE' => 'restaurant',
                'OPENFOOD_UID' => $rId,
                'RESTAURANT_NAME' => $rName !== '' ? mb_substr($rName, 0, 100) : null,
                'WEEKLY_ORDERS_COUNT' => $rm !== null ? (int) $rm['weeklyOrdersCount'] : 0,
                'CA_SEMAINE' => $rm !== null ? round((float) $rm['caSemaineEur'], 2) : 0.0,
                'COMMISSION' => $rm !== null ? round((float) $rm['commissionSemaineEur'], 2) : 0.0,
                'VIREMENT_NET' => $rm !== null ? round((float) $rm['virementNetSemaineEur'], 2) : 0.0,
                'TICKET_MOYEN_30J' => $ticket30j,
            ]);
        }
    }

    // 2. Users from Firestore /users
    foreach ($usersRes['documents'] as $uDoc) {
        $uid = $uDoc['id'];
        $uf = $uDoc['fields'];
        $role = strtolower(trim(fsStr($uf, 'role')));
        $email = strtolower(trim(fsStr($uf, 'email')));
        $phone = trim(fsStr($uf, 'phone'));
        $restoId = trim(fsStr($uf, 'restaurantId'));
        $names = brevoExtractUserNames($uf);
        $rawDob = fsTimestamp($uf, 'dateOfBirth') ?: fsStr($uf, 'dateOfBirth');
        $dobInfo = brevoParseDateOfBirthAndAge($rawDob);

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            continue;
        }

        $identityExtra = [];
        if ($dobInfo['dobYmd'] !== '') {
            $identityExtra['DATE_OF_BIRTH'] = $dobInfo['dobYmd'];
        }
        if ($dobInfo['age'] !== null) {
            $identityExtra['AGE'] = (int) $dobInfo['age'];
        }

        if ($role === 'livreur') {
            $dm = $driverMetrics[$uid] ?? [
                'weeklyDeliveries' => 0,
                'gainsSemaineEur' => 0.0,
                'timedCount' => 0,
                'onTimeCount' => 0,
                'ratingSum' => 0.0,
                'ratingCount' => 0,
            ];
            $tauxPonctualite = ($dm['timedCount'] > 0)
                ? round(($dm['onTimeCount'] / $dm['timedCount']) * 100.0, 1)
                : 100.0;
            $avgDriverRating = ($dm['ratingCount'] > 0)
                ? round($dm['ratingSum'] / $dm['ratingCount'], 2)
                : fsNum($uf, 'avgRating');
            $badgeInfo = brevoAssignDriverBadge((int) $dm['weeklyDeliveries'], $avgDriverRating);
            $driverExtra = array_merge($identityExtra, [
                'OPENFOOD_ROLE' => 'livreur',
                'USER_TYPE' => 'driver',
                'OPENFOOD_UID' => $uid,
                'WEEKLY_DELIVERIES' => (int) $dm['weeklyDeliveries'],
                'GAINS_SEMAINE' => round((float) $dm['gainsSemaineEur'], 2),
                'BADGE_CURRENT' => $badgeInfo['badge'],
                'TAUX_PONCTUALITE' => $tauxPonctualite,
            ]);
            if ($avgDriverRating !== null && $avgDriverRating > 0) {
                $driverExtra['AVG_RATING'] = round((float) $avgDriverRating, 2);
            }
            $registerContact(
                'drivers',
                $email,
                $names['fullName'],
                $phone,
                $driverExtra,
                $names['firstName'],
                $names['lastName']
            );
        } elseif ($role === 'restaurant_owner' || $role === 'restaurateur') {
            $restoName = ($restoId !== '' && isset($restoMap[$restoId])) ? trim(fsStr($restoMap[$restoId], 'name')) : '';
            $rm = ($restoId !== '' && isset($restoMetrics[$restoId])) ? $restoMetrics[$restoId] : null;
            $ticket30j = ($rm !== null && $rm['orders30jCount'] > 0) ? round($rm['ca30jEur'] / $rm['orders30jCount'], 2) : 0.0;
            $registerContact(
                'restaurants',
                $email,
                $names['fullName'] !== '' ? $names['fullName'] : $restoName,
                $phone,
                array_merge($identityExtra, [
                    'OPENFOOD_ROLE' => 'restaurant_owner',
                    'USER_TYPE' => 'restaurant',
                    'OPENFOOD_UID' => $uid,
                    'RESTAURANT_NAME' => $restoName !== '' ? mb_substr($restoName, 0, 100) : null,
                    'WEEKLY_ORDERS_COUNT' => $rm !== null ? (int) $rm['weeklyOrdersCount'] : 0,
                    'CA_SEMAINE' => $rm !== null ? round((float) $rm['caSemaineEur'], 2) : 0.0,
                    'COMMISSION' => $rm !== null ? round((float) $rm['commissionSemaineEur'], 2) : 0.0,
                    'VIREMENT_NET' => $rm !== null ? round((float) $rm['virementNetSemaineEur'], 2) : 0.0,
                    'TICKET_MOYEN_30J' => $ticket30j,
                ]),
                $names['firstName'],
                $names['lastName']
            );
        } elseif ($role === 'customer' || $role === 'client' || $role === '') {
            $orderStat = $clientStatsByUid[$uid] ?? ($clientStatsByEmail[$email] ?? null);
            $extra = array_merge($identityExtra, [
                'OPENFOOD_ROLE' => 'customer',
                'USER_TYPE' => 'client',
                'OPENFOOD_UID' => $uid,
            ]);
            if ($orderStat !== null && $orderStat['count'] > 0) {
                $cnt = (int) $orderStat['count'];
                $tot = round((float) $orderStat['totalEur'], 2);
                $fav = $resolveFavoriteResto($orderStat);
                $loyaltyPts = max((int) (fsNum($uf, 'loyaltyPoints') ?? 0), (int) floor($tot));
                $extra['NB_COMMANDES'] = $cnt;
                $extra['TOTAL_ORDERS'] = $cnt;
                $extra['TOTAL_DEPENSE_EUR'] = $tot;
                $extra['LIFETIME_VALUE'] = $tot;
                $extra['LOYALTY_POINTS'] = $loyaltyPts;
                if ($orderStat['lastYmd'] !== '') {
                    $extra['DERNIERE_COMMANDE'] = $orderStat['lastYmd'];
                    $extra['LAST_ORDER_DATE'] = $orderStat['lastYmd'];
                }
                if ($fav !== '') {
                    $extra['FAVORITE_RESTAURANT'] = $fav;
                }
            } else {
                $extra['LOYALTY_POINTS'] = max(0, (int) (fsNum($uf, 'loyaltyPoints') ?? 0));
            }
            $registerContact(
                'customers',
                $email,
                $names['fullName'],
                $phone,
                $extra,
                $names['firstName'],
                $names['lastName']
            );
        }
    }

    // 3. Extra customer emails found directly on orders
    foreach ($orderCustomers as $cEmail => $info) {
        $orderStat = $clientStatsByEmail[$cEmail] ?? null;
        $extra = [
            'OPENFOOD_ROLE' => 'customer',
            'USER_TYPE' => 'client',
            'OPENFOOD_UID' => $info['uid'] !== '' ? $info['uid'] : null,
        ];
        if ($orderStat !== null && $orderStat['count'] > 0) {
            $cnt = (int) $orderStat['count'];
            $tot = round((float) $orderStat['totalEur'], 2);
            $fav = $resolveFavoriteResto($orderStat);
            $extra['NB_COMMANDES'] = $cnt;
            $extra['TOTAL_ORDERS'] = $cnt;
            $extra['TOTAL_DEPENSE_EUR'] = $tot;
            $extra['LIFETIME_VALUE'] = $tot;
            $extra['LOYALTY_POINTS'] = (int) floor($tot);
            if ($orderStat['lastYmd'] !== '') {
                $extra['DERNIERE_COMMANDE'] = $orderStat['lastYmd'];
                $extra['LAST_ORDER_DATE'] = $orderStat['lastYmd'];
            }
            if ($fav !== '') {
                $extra['FAVORITE_RESTAURANT'] = $fav;
            }
        }
        $registerContact('customers', $cEmail, $info['name'], $info['phone'], $extra);
    }

    $segmentCounts = ['customers' => 0, 'restaurants' => 0, 'drivers' => 0];
    foreach (array_keys($contactsByKey) as $dk) {
        $seg = explode('|', $dk, 2)[0];
        if (isset($segmentCounts[$seg])) {
            $segmentCounts[$seg]++;
        }
    }

    $batchRes = brevoUpsertContactsBatch(array_values($contactsByKey), $cfg['apiKey'], 8);

    // Enqueue transient failed contact upserts for next-night retry
    foreach ($batchRes['failedPayloads'] as $fp) {
        $httpCode = (int) ($fp['httpCode'] ?? 0);
        if ($httpCode === 0 || $httpCode === 429 || $httpCode >= 500) {
            brevoEnqueueFailedItem([
                'kind' => 'contact',
                'payload' => $fp['payload'],
                'lastError' => (string) ($fp['error'] ?? ''),
            ]);
        }
    }

    $totalTargeted = count($contactsByKey);
    $durationMs = (int) round(microtime(true) * 1000) - $startedMs;
    $failureRate = $totalTargeted > 0 ? round(($batchRes['failedCount'] / $totalTargeted) * 100.0, 2) : 0.0;
    $nowIso = gmdate('Y-m-d\TH:i:s\Z');

    $summary = [
        'segment' => $segmentFilter,
        'triggeredBy' => $triggeredBy,
        'customersTargeted' => $segmentCounts['customers'],
        'restaurantsTargeted' => $segmentCounts['restaurants'],
        'driversTargeted' => $segmentCounts['drivers'],
        'totalTargeted' => $totalTargeted,
        'syncedCount' => $batchRes['syncedCount'],
        'failedCount' => $batchRes['failedCount'],
        'retriedWithoutSms' => $batchRes['retriedWithoutSms'],
        'failureRatePercent' => $failureRate,
        'durationMs' => $durationMs,
        'queueRetry' => $queueRetryRes,
        'errors' => $batchRes['errors'],
        'structureErrors' => $structRes['errors'] ?? [],
    ];

    $cfg['lastSyncAt'] = $nowIso;
    $cfg['lastSyncSummary'] = $summary;
    $cfg['updatedAt'] = $nowIso;
    saveBrevoConfig($cfg);

    // Mirror cron status in Firestore (non-secret)
    $metaFields = [
        'lastRunAt' => ['timestampValue' => $nowIso],
        'triggeredBy' => ['stringValue' => mb_substr($triggeredBy, 0, 80)],
        'totalTargeted' => ['integerValue' => (string) $totalTargeted],
        'syncedCount' => ['integerValue' => (string) (int) $batchRes['syncedCount']],
        'failedCount' => ['integerValue' => (string) (int) $batchRes['failedCount']],
        'failureRatePercent' => ['doubleValue' => $failureRate],
        'durationMs' => ['integerValue' => (string) $durationMs],
    ];
    firestorePatchFields($firebaseProjectId, 'settings', 'cron_brevo_sync', $adminToken, $metaFields, array_keys($metaFields));
    brevoLogJobToFirestore(
        $firebaseProjectId,
        $adminToken,
        'daily_user_sync',
        $batchRes['failedCount'] > 0 ? ($failureRate > 5.0 ? 'failed' : 'retrying') : 'success',
        !empty($batchRes['errors']) ? implode(' | ', array_slice($batchRes['errors'], 0, 3)) : '',
        null,
        [
            'durationMs' => $durationMs,
            'syncedCount' => $batchRes['syncedCount'],
            'failedCount' => $batchRes['failedCount'],
            'triggeredBy' => $triggeredBy,
        ]
    );

    // Internal alert email if failure rate exceeds 5%
    if ($totalTargeted > 0 && $failureRate > 5.0) {
        $alertTo = defined('OPENFOOD_TRANSFERS_REPORT_EMAIL') ? OPENFOOD_TRANSFERS_REPORT_EMAIL : OPENFOOD_BREVO_ALERT_EMAIL;
        $errListHtml = htmlspecialchars(implode("\n", array_slice($batchRes['errors'], 0, 10)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        sendOpenFoodTransactionalEmail([
            'toEmail' => $alertTo,
            'toName' => 'Tech Lead OpenFood',
            'subject' => "[ALERTE] OpenFood × Brevo — Taux d'échec synchro CRM : {$failureRate}%",
            'htmlContent' => "<p>La synchronisation CRM Brevo ({$triggeredBy}) a enregistré <strong>{$batchRes['failedCount']} échec(s) sur {$totalTargeted}</strong> ({$failureRate}%).</p><pre style=\"background:#F1F5F9;padding:12px;border-radius:8px;\">{$errListHtml}</pre>",
            'tags' => ['openfood', 'brevo_alert'],
        ]);
    }

    $listStats = brevoFetchListStats($cfg['apiKey'], $cfg);

    return [
        'httpCode' => 200,
        'payload' => [
            'success' => true,
            'lastSyncAt' => $nowIso,
            'summary' => $summary,
            'listStats' => $listStats,
        ],
    ];
}

function brevoPdfEscapeText(string $text): string {
    $converted = function_exists('iconv')
        ? @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text)
        : $text;
    if (!is_string($converted)) {
        $converted = $text;
    }
    $converted = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $converted);
    return (string) preg_replace('/[\r\n\t]+/', ' ', $converted);
}

/**
 * Generates a clean, dependency-free %PDF-1.4 A4 portrait summary invoice document.
 */
function generateSimpleA4PdfDocument(
    string $title,
    string $subtitle,
    array $tableRows,
    string $footerLine
): string {
    $ops = [];
    // Dark green OpenFood header band (A4 width = 595 pt, height = 842 pt)
    $ops[] = '0.067 0.102 0.075 rg';
    $ops[] = '0 742 595 100 re f';
    // Header title
    $ops[] = '1 1 1 rg';
    $ops[] = 'BT /F2 22 Tf 45 796 Td (' . brevoPdfEscapeText('OpenFood') . ') Tj ET';
    $ops[] = '0.64 0.72 0.60 rg';
    $ops[] = 'BT /F1 11 Tf 45 774 Td (' . brevoPdfEscapeText($title) . ') Tj ET';
    $ops[] = 'BT /F1 10 Tf 45 758 Td (' . brevoPdfEscapeText($subtitle) . ') Tj ET';

    // Table section
    $y = 695;
    $ops[] = '0.08 0.14 0.10 rg';
    $ops[] = 'BT /F2 13 Tf 45 ' . $y . ' Td (' . brevoPdfEscapeText('Recapitulatif hebdomadaire') . ') Tj ET';
    $y -= 18;
    $ops[] = '0.18 0.49 0.20 RG 1.5 w';
    $ops[] = '45 ' . $y . ' m 550 ' . $y . ' l S';
    $y -= 28;

    $rowIdx = 0;
    foreach ($tableRows as $row) {
        $label = (string) ($row[0] ?? '');
        $value = (string) ($row[1] ?? '');
        $highlight = !empty($row[2]);

        if ($highlight) {
            $ops[] = '0.94 0.99 0.96 rg';
            $ops[] = '45 ' . ($y - 8) . ' 505 28 re f';
        } elseif ($rowIdx % 2 === 1) {
            $ops[] = '0.97 0.98 0.99 rg';
            $ops[] = '45 ' . ($y - 8) . ' 505 28 re f';
        }

        $ops[] = $highlight ? '0.09 0.40 0.20 rg' : '0.20 0.25 0.33 rg';
        $font = $highlight ? '/F2' : '/F1';
        $ops[] = 'BT ' . $font . ' 11 Tf 56 ' . $y . ' Td (' . brevoPdfEscapeText($label) . ') Tj ET';

        $ops[] = $highlight ? '0.09 0.40 0.20 rg' : '0.06 0.09 0.16 rg';
        $ops[] = 'BT /F2 11 Tf 390 ' . $y . ' Td (' . brevoPdfEscapeText($value) . ') Tj ET';

        $ops[] = '0.88 0.91 0.94 RG 0.5 w';
        $ops[] = '45 ' . ($y - 8) . ' m 550 ' . ($y - 8) . ' l S';

        $y -= 30;
        $rowIdx++;
        if ($y < 90) {
            break;
        }
    }

    // Footer divider & legal line
    $ops[] = '0.85 0.88 0.91 RG 0.8 w';
    $ops[] = '45 68 m 550 68 l S';
    $ops[] = '0.45 0.50 0.57 rg';
    $ops[] = 'BT /F1 9 Tf 45 50 Td (' . brevoPdfEscapeText($footerLine) . ') Tj ET';

    $stream = implode("\n", $ops) . "\n";

    $objects = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>',
        4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
        5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        6 => "<< /Length " . strlen($stream) . " >>\nstream\n{$stream}endstream",
    ];

    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $num => $objContent) {
        $offsets[$num] = strlen($pdf);
        $pdf .= "{$num} 0 obj\n{$objContent}\nendobj\n";
    }
    $xrefOffset = strlen($pdf);
    $count = count($objects) + 1;
    $pdf .= "xref\n0 {$count}\n";
    $pdf .= "0000000000 65535 f \n";
    for ($i = 1; $i <= count($objects); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

    return $pdf;
}

/**
 * Generates and sends weekly restaurant invoice summary PDFs (Email + FCM Push) for restaurants with >= 1 delivered order in the last 7 days.
 */
function executeBrevoWeeklyRestaurantInvoices(
    string $firebaseProjectId,
    string $adminToken,
    array $options = []
): array {
    $startedMs = (int) round(microtime(true) * 1000);
    $forceSend = !empty($options['forceSend']);
    $previewOnly = !empty($options['previewOnly']);
    $triggeredBy = trim((string) ($options['triggeredBy'] ?? 'weekly_cron'));

    try {
        $tz = new DateTimeZone('America/Martinique');
    } catch (Throwable $e) {
        $tz = new DateTimeZone('UTC');
    }
    $nowDt = new DateTimeImmutable('now', $tz);
    $weekKey = $nowDt->format('o-\WW');
    $periodEndLabel = $nowDt->format('d/m/Y');
    $periodStartLabel = $nowDt->modify('-7 days')->format('d/m/Y');
    $cutoff7d = time() - (7 * 86400);

    $restaurantsRes = firestoreListCollectionDocuments($firebaseProjectId, 'restaurants', $adminToken, 500);
    $usersRes = firestoreListCollectionDocuments($firebaseProjectId, 'users', $adminToken, 1500);
    $ordersRes = firestoreListCollectionDocuments($firebaseProjectId, 'orders', $adminToken, 3000);

    $restoMap = [];
    foreach ($restaurantsRes['documents'] as $rDoc) {
        $restoMap[$rDoc['id']] = $rDoc['fields'];
    }

    $ownerInfoByResto = [];
    $ownerInfoByUid = [];
    foreach ($usersRes['documents'] as $uDoc) {
        $uf = $uDoc['fields'];
        $uid = $uDoc['id'];
        $entry = [
            'email' => strtolower(trim(fsStr($uf, 'email'))),
            'tokens' => extractFcmTokensFromUserFields($uf),
        ];
        $ownerInfoByUid[$uid] = $entry;
        $rid = trim(fsStr($uf, 'restaurantId'));
        if ($rid !== '') {
            if (!isset($ownerInfoByResto[$rid])) {
                $ownerInfoByResto[$rid] = ['emails' => [], 'tokens' => []];
            }
            if ($entry['email'] !== '' && filter_var($entry['email'], FILTER_VALIDATE_EMAIL)) {
                $ownerInfoByResto[$rid]['emails'][] = $entry['email'];
            }
            foreach ($entry['tokens'] as $tok) {
                $ownerInfoByResto[$rid]['tokens'][$tok] = true;
            }
        }
    }

    $agg = [];
    foreach ($ordersRes['documents'] as $oDoc) {
        $of = $oDoc['fields'];
        if ((int) (fsNum($of, 'status') ?? 0) !== 3) {
            continue;
        }
        $rid = trim(fsStr($of, 'restaurantId'));
        if ($rid === '' || !isset($restoMap[$rid])) {
            continue;
        }
        $tsIso = fsTimestamp($of, 'deliveredAt') ?: fsTimestamp($of, 'createdAt');
        $ts = $tsIso !== '' ? strtotime($tsIso) : false;
        if ($ts === false || $ts < $cutoff7d) {
            continue;
        }
        $split = computeAuthoritativeOrderSplit($of, $restoMap[$rid], []);
        if (!isset($agg[$rid])) {
            $agg[$rid] = [
                'ordersCount' => 0,
                'grossEur' => 0.0,
                'commissionEur' => 0.0,
                'netEur' => 0.0,
                'commissionPct' => $split['platformCommissionPercent'],
            ];
        }
        $agg[$rid]['ordersCount']++;
        $agg[$rid]['grossEur'] += (float) ($split['foodGrossAmountEur'] > 0 ? $split['foodGrossAmountEur'] : $split['totalEur']);
        $agg[$rid]['commissionEur'] += ((int) $split['commissionCents']) / 100.0;
        $agg[$rid]['netEur'] += (float) $split['restaurantEur'];
    }

    $sentCount = 0;
    $skippedCount = 0;
    $failedCount = 0;
    $details = [];

    foreach ($agg as $rid => $stats) {
        $rf = $restoMap[$rid];
        $restoName = trim(fsStr($rf, 'name')) ?: $rid;
        $ownerId = trim(fsStr($rf, 'ownerId'));
        $email = strtolower(trim(fsStr($rf, 'email')));
        if (($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) && !empty($ownerInfoByResto[$rid]['emails'])) {
            $email = (string) $ownerInfoByResto[$rid]['emails'][0];
        }
        if (($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) && $ownerId !== '' && !empty($ownerInfoByUid[$ownerId]['email'])) {
            $email = (string) $ownerInfoByUid[$ownerId]['email'];
        }

        $tokens = array_keys($ownerInfoByResto[$rid]['tokens'] ?? []);
        if ($ownerId !== '' && !empty($ownerInfoByUid[$ownerId]['tokens'])) {
            $tokens = array_values(array_unique(array_merge($tokens, $ownerInfoByUid[$ownerId]['tokens'])));
        }

        $idempDocId = preg_replace('/[^A-Za-z0-9_-]/', '_', "{$weekKey}_resto_{$rid}");
        if (!$forceSend && !$previewOnly) {
            $existing = firestoreGetDocument($firebaseProjectId, 'brevo_weekly_sent', $idempDocId, $adminToken);
            if ($existing['httpCode'] === 200) {
                $skippedCount++;
                $details[] = ['restaurantId' => $rid, 'restaurantName' => $restoName, 'status' => 'already_sent'];
                continue;
            }
        }

        $gross = round($stats['grossEur'], 2);
        $comm = round($stats['commissionEur'], 2);
        $net = round($stats['netEur'], 2);
        $cnt = (int) $stats['ordersCount'];
        $avg = $cnt > 0 ? round($gross / $cnt, 2) : 0.0;

        if ($previewOnly) {
            $details[] = [
                'restaurantId' => $rid,
                'restaurantName' => $restoName,
                'email' => $email,
                'ordersCount' => $cnt,
                'netEur' => $net,
                'status' => 'preview',
            ];
            continue;
        }

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $skippedCount++;
            $details[] = ['restaurantId' => $rid, 'restaurantName' => $restoName, 'status' => 'no_email'];
            continue;
        }

        $fmt = static fn(float $v): string => number_format($v, 2, ',', ' ') . ' €';
        $pdfBytes = generateSimpleA4PdfDocument(
            "Releve / Facture Hebdomadaire Restaurant - {$weekKey}",
            "{$restoName} | Periode du {$periodStartLabel} au {$periodEndLabel}",
            [
                ['Nombre de commandes livrees', (string) $cnt, false],
                ['CA brut produits TTC', $fmt($gross), false],
                ['Commission OpenFood (' . number_format((float) $stats['commissionPct'], 0) . ' %)', '- ' . $fmt($comm), false],
                ['Ticket moyen', $fmt($avg), false],
                ['Virement net restaurant', $fmt($net), true],
            ],
            'OpenFood — Martinique & Caraibes | contact@openfood.fr | Document genere automatiquement'
        );

        $safeName = htmlspecialchars($restoName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = "<p>Bonjour <strong>{$safeName}</strong>,</p>"
            . "<p>Voici votre récapitulatif hebdomadaire pour la période du <strong>{$periodStartLabel}</strong> au <strong>{$periodEndLabel}</strong> (en pièce jointe au format PDF A4) :</p>"
            . "<ul><li><strong>Commandes livrées :</strong> {$cnt}</li>"
            . "<li><strong>CA brut produits :</strong> {$fmt($gross)}</li>"
            . "<li><strong>Commission :</strong> - {$fmt($comm)}</li>"
            . "<li><strong>Virement net :</strong> {$fmt($net)}</li></ul>"
            . "<p>Merci de votre confiance,<br>L'équipe OpenFood</p>";

        $mailRes = sendOpenFoodTransactionalEmail([
            'toEmail' => $email,
            'toName' => $restoName,
            'subject' => "OpenFood — Relevé hebdomadaire {$weekKey} ({$fmt($net)} net)",
            'htmlContent' => $html,
            'tags' => ['openfood', 'weekly_restaurant_invoice'],
            'attachments' => [
                [
                    'name' => 'OpenFood-Facture-' . preg_replace('/[^A-Za-z0-9_-]/', '', $weekKey) . '.pdf',
                    'contentBase64' => base64_encode($pdfBytes),
                ],
            ],
        ]);

        $pushSent = 0;
        foreach ($tokens as $tok) {
            $pr = fcmSendPushMessage(
                $firebaseProjectId,
                $adminToken,
                $tok,
                "Relevé hebdo OpenFood ({$weekKey})",
                "{$cnt} commande(s) • {$fmt($net)} net — envoyé par e-mail.",
                ['eventType' => 'weekly_invoice', 'weekKey' => $weekKey]
            );
            if (!empty($pr['ok'])) {
                $pushSent++;
            }
        }

        if (!empty($mailRes['sent'])) {
            $sentCount++;
            firestorePatchFields(
                $firebaseProjectId,
                'brevo_weekly_sent',
                $idempDocId,
                $adminToken,
                [
                    'sentAt' => ['timestampValue' => gmdate('Y-m-d\TH:i:s\Z')],
                    'type' => ['stringValue' => 'restaurant_invoice'],
                    'weekKey' => ['stringValue' => $weekKey],
                    'targetId' => ['stringValue' => $rid],
                    'email' => ['stringValue' => $email],
                    'netEur' => ['doubleValue' => $net],
                ],
                ['sentAt', 'type', 'weekKey', 'targetId', 'email', 'netEur']
            );
            $details[] = ['restaurantId' => $rid, 'restaurantName' => $restoName, 'status' => 'sent', 'provider' => $mailRes['provider'], 'netEur' => $net, 'pushSent' => $pushSent];
        } else {
            $failedCount++;
            $details[] = ['restaurantId' => $rid, 'restaurantName' => $restoName, 'status' => 'failed', 'error' => (string) ($mailRes['error'] ?? '')];
        }
    }

    $durationMs = (int) round(microtime(true) * 1000) - $startedMs;
    brevoLogJobToFirestore(
        $firebaseProjectId,
        $adminToken,
        'weekly_restaurant_invoices',
        $failedCount > 0 ? 'failed' : 'success',
        $failedCount > 0 ? "{$failedCount} échec(s)" : '',
        null,
        ['durationMs' => $durationMs, 'syncedCount' => $sentCount, 'failedCount' => $failedCount, 'triggeredBy' => $triggeredBy]
    );

    return [
        'httpCode' => 200,
        'payload' => [
            'success' => true,
            'weekKey' => $weekKey,
            'sentCount' => $sentCount,
            'skippedCount' => $skippedCount,
            'failedCount' => $failedCount,
            'durationMs' => $durationMs,
            'details' => $details,
        ],
    ];
}

/**
 * Generates and sends weekly driver recap & motivation badge emails (+ FCM Push).
 */
function executeBrevoWeeklyDriverRecaps(
    string $firebaseProjectId,
    string $adminToken,
    array $options = []
): array {
    $startedMs = (int) round(microtime(true) * 1000);
    $forceSend = !empty($options['forceSend']);
    $previewOnly = !empty($options['previewOnly']);
    $triggeredBy = trim((string) ($options['triggeredBy'] ?? 'weekly_cron'));

    try {
        $tz = new DateTimeZone('America/Martinique');
    } catch (Throwable $e) {
        $tz = new DateTimeZone('UTC');
    }
    $nowDt = new DateTimeImmutable('now', $tz);
    $weekKey = $nowDt->format('o-\WW');
    $periodEndLabel = $nowDt->format('d/m/Y');
    $periodStartLabel = $nowDt->modify('-7 days')->format('d/m/Y');
    $cutoff7d = time() - (7 * 86400);

    $usersRes = firestoreListCollectionDocuments($firebaseProjectId, 'users', $adminToken, 1500);
    $ordersRes = firestoreListCollectionDocuments($firebaseProjectId, 'orders', $adminToken, 3000);

    $driverStats = [];
    foreach ($ordersRes['documents'] as $oDoc) {
        $of = $oDoc['fields'];
        if ((int) (fsNum($of, 'status') ?? 0) !== 3) {
            continue;
        }
        $did = trim(fsStr($of, 'driverId') ?: fsStr($of, 'livreurId'));
        if ($did === '') {
            continue;
        }
        $createdIso = fsTimestamp($of, 'createdAt');
        $deliveredIso = fsTimestamp($of, 'deliveredAt');
        $tsIso = $deliveredIso !== '' ? $deliveredIso : $createdIso;
        $ts = $tsIso !== '' ? strtotime($tsIso) : false;
        if ($ts === false) {
            continue;
        }
        if (!isset($driverStats[$did])) {
            $driverStats[$did] = [
                'deliveries' => 0,
                'gainsEur' => 0.0,
                'timedCount' => 0,
                'onTimeCount' => 0,
                'ratingSum' => 0.0,
                'ratingCount' => 0,
            ];
        }
        $dRating = fsNum($of, 'driverRating');
        if ($dRating === null || $dRating < 1 || $dRating > 5) {
            $dRating = fsNum($of, 'clientRating');
        }
        if ($dRating !== null && $dRating >= 1 && $dRating <= 5) {
            $driverStats[$did]['ratingSum'] += (float) $dRating;
            $driverStats[$did]['ratingCount']++;
        }
        $createdTs = $createdIso !== '' ? strtotime($createdIso) : false;
        $delivTs = $deliveredIso !== '' ? strtotime($deliveredIso) : false;
        $addr = trim(fsStr($of, 'deliveryAddress'));
        $isCC = ($addr === '' || mb_strtolower($addr) === 'à emporter');
        if (!$isCC && $createdTs !== false && $delivTs !== false && $delivTs >= $createdTs) {
            $durMin = ($delivTs - $createdTs) / 60.0;
            $slaMin = max(45, ((int) (fsNum($of, 'prepTimeMinutes') ?? 20)) + 25);
            $driverStats[$did]['timedCount']++;
            if ($durMin <= $slaMin) {
                $driverStats[$did]['onTimeCount']++;
            }
        }
        if ($ts >= $cutoff7d) {
            $driverStats[$did]['deliveries']++;
            $payout = fsNum($of, 'driverPayout');
            $fee = fsNum($of, 'deliveryFee');
            $driverStats[$did]['gainsEur'] += ($payout !== null && $payout >= 0) ? $payout : max(0.0, (float) ($fee ?? 0.0));
        }
    }

    $sentCount = 0;
    $skippedCount = 0;
    $failedCount = 0;
    $details = [];

    foreach ($usersRes['documents'] as $uDoc) {
        $uf = $uDoc['fields'];
        if (strtolower(trim(fsStr($uf, 'role'))) !== 'livreur') {
            continue;
        }
        $uid = $uDoc['id'];
        $email = strtolower(trim(fsStr($uf, 'email')));
        $names = brevoExtractUserNames($uf);
        $displayName = $names['firstName'] !== '' ? $names['firstName'] : ($names['fullName'] ?: 'Livreur');
        $stats = $driverStats[$uid] ?? [
            'deliveries' => 0,
            'gainsEur' => 0.0,
            'timedCount' => 0,
            'onTimeCount' => 0,
            'ratingSum' => 0.0,
            'ratingCount' => 0,
        ];
        $deliveries = (int) $stats['deliveries'];
        $gains = round((float) $stats['gainsEur'], 2);
        $avgRating = ($stats['ratingCount'] > 0)
            ? round($stats['ratingSum'] / $stats['ratingCount'], 2)
            : fsNum($uf, 'avgRating');
        $punctualityPct = ($stats['timedCount'] > 0)
            ? round(($stats['onTimeCount'] / $stats['timedCount']) * 100.0, 1)
            : 100.0;
        $badgeInfo = brevoAssignDriverBadge($deliveries, $avgRating);

        if ($deliveries === 0 && !isset($uf['isActive'])) {
            continue;
        }

        $idempDocId = preg_replace('/[^A-Za-z0-9_-]/', '_', "{$weekKey}_driver_{$uid}");
        if (!$forceSend && !$previewOnly) {
            $existing = firestoreGetDocument($firebaseProjectId, 'brevo_weekly_sent', $idempDocId, $adminToken);
            if ($existing['httpCode'] === 200) {
                $skippedCount++;
                $details[] = ['driverId' => $uid, 'name' => $displayName, 'status' => 'already_sent'];
                continue;
            }
        }

        if ($previewOnly) {
            $details[] = [
                'driverId' => $uid,
                'name' => $displayName,
                'email' => $email,
                'deliveries' => $deliveries,
                'gainsEur' => $gains,
                'badge' => $badgeInfo['badge'],
                'punctualityPct' => $punctualityPct,
                'avgRating' => $avgRating,
                'status' => 'preview',
            ];
            continue;
        }

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $skippedCount++;
            $details[] = ['driverId' => $uid, 'name' => $displayName, 'status' => 'no_email'];
            continue;
        }

        $gainsStr = number_format($gains, 2, ',', ' ') . ' €';
        $punctualityStr = number_format($punctualityPct, 1, ',', ' ') . ' %';
        $ratingRowHtml = ($avgRating !== null && $avgRating > 0)
            ? '<tr><td style="padding:10px;border-bottom:1px solid #E2E8F0;font-size:14px;">Note moyenne</td><td align="right" style="padding:10px;border-bottom:1px solid #E2E8F0;font-size:15px;font-weight:700;">' . number_format((float) $avgRating, 2, ',', ' ') . ' / 5 ⭐</td></tr>'
            : '';
        $safeName = htmlspecialchars($displayName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeBadge = htmlspecialchars($badgeInfo['badge'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeMsg = htmlspecialchars($badgeInfo['message'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $badgeColor = $badgeInfo['color'];

        $html = <<<HTML
<!DOCTYPE html>
<html lang="fr">
<head><meta charset="UTF-8"><title>Récapitulatif Livreur OpenFood</title></head>
<body style="margin:0;padding:0;background:#F4F6F8;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;color:#1A1A1A;">
  <table width="100%" border="0" cellspacing="0" cellpadding="0" style="padding:28px 14px;">
    <tr><td align="center">
      <table width="100%" border="0" cellspacing="0" cellpadding="0" style="max-width:560px;background:#FFFFFF;border-radius:14px;overflow:hidden;border:1px solid #E2E8F0;">
        <tr>
          <td style="background:#111A13;padding:24px;text-align:center;">
            <h1 style="margin:0;color:#FFFFFF;font-size:22px;">OpenFood Livreur</h1>
            <p style="margin:6px 0 0;color:#A3B899;font-size:12px;">Récapitulatif du {$periodStartLabel} au {$periodEndLabel}</p>
          </td>
        </tr>
        <tr>
          <td style="padding:26px 24px;">
            <p style="margin:0 0 12px;font-size:15px;">Bravo <strong>{$safeName}</strong>,</p>
            <div style="text-align:center;margin:18px 0;padding:16px;border-radius:12px;background:#F8FAFC;border:1px solid #E2E8F0;">
              <span style="display:inline-block;padding:6px 14px;border-radius:999px;background:{$badgeColor};color:#FFFFFF;font-weight:700;font-size:14px;">Badge : {$safeBadge}</span>
              <p style="margin:10px 0 0;font-size:13.5px;color:#334155;">{$safeMsg}</p>
            </div>
            <table width="100%" border="0" cellspacing="0" cellpadding="0" style="border-collapse:collapse;">
              <tr>
                <td style="padding:10px;border-bottom:1px solid #E2E8F0;font-size:14px;">Livraisons réalisées (7j)</td>
                <td align="right" style="padding:10px;border-bottom:1px solid #E2E8F0;font-size:15px;font-weight:700;">{$deliveries}</td>
              </tr>
              <tr>
                <td style="padding:10px;border-bottom:1px solid #E2E8F0;font-size:14px;">Taux de ponctualité</td>
                <td align="right" style="padding:10px;border-bottom:1px solid #E2E8F0;font-size:15px;font-weight:700;">{$punctualityStr}</td>
              </tr>
              {$ratingRowHtml}
              <tr>
                <td style="padding:10px;font-size:14px;">Gains cumulés (7 jours)</td>
                <td align="right" style="padding:10px;font-size:16px;font-weight:700;color:#2E7D32;">{$gainsStr}</td>
              </tr>
            </table>
          </td>
        </tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
HTML;

        $mailRes = sendOpenFoodTransactionalEmail([
            'toEmail' => $email,
            'toName' => $names['fullName'] ?: $displayName,
            'subject' => "OpenFood — Ton récap hebdo ({$badgeInfo['badge']} • {$deliveries} livraisons)",
            'htmlContent' => $html,
            'tags' => ['openfood', 'weekly_driver_recap'],
        ]);

        $tokens = extractFcmTokensFromUserFields($uf);
        $pushSent = 0;
        foreach ($tokens as $tok) {
            $pr = fcmSendPushMessage(
                $firebaseProjectId,
                $adminToken,
                $tok,
                "Badge {$badgeInfo['badge']} — Récap hebdo",
                "{$deliveries} livraison(s) • {$gainsStr}. {$badgeInfo['message']}",
                ['eventType' => 'weekly_driver_recap', 'weekKey' => $weekKey, 'badge' => $badgeInfo['badge']]
            );
            if (!empty($pr['ok'])) {
                $pushSent++;
            }
        }

        if (!empty($mailRes['sent'])) {
            $sentCount++;
            firestorePatchFields(
                $firebaseProjectId,
                'brevo_weekly_sent',
                $idempDocId,
                $adminToken,
                [
                    'sentAt' => ['timestampValue' => gmdate('Y-m-d\TH:i:s\Z')],
                    'type' => ['stringValue' => 'driver_recap'],
                    'weekKey' => ['stringValue' => $weekKey],
                    'targetId' => ['stringValue' => $uid],
                    'email' => ['stringValue' => $email],
                    'badge' => ['stringValue' => $badgeInfo['badge']],
                    'deliveries' => ['integerValue' => (string) $deliveries],
                ],
                ['sentAt', 'type', 'weekKey', 'targetId', 'email', 'badge', 'deliveries']
            );
            $details[] = ['driverId' => $uid, 'name' => $displayName, 'status' => 'sent', 'badge' => $badgeInfo['badge'], 'deliveries' => $deliveries, 'pushSent' => $pushSent];
        } else {
            $failedCount++;
            $details[] = ['driverId' => $uid, 'name' => $displayName, 'status' => 'failed', 'error' => (string) ($mailRes['error'] ?? '')];
        }
    }

    $durationMs = (int) round(microtime(true) * 1000) - $startedMs;
    brevoLogJobToFirestore(
        $firebaseProjectId,
        $adminToken,
        'weekly_driver_recap',
        $failedCount > 0 ? 'failed' : 'success',
        $failedCount > 0 ? "{$failedCount} échec(s)" : '',
        null,
        ['durationMs' => $durationMs, 'syncedCount' => $sentCount, 'failedCount' => $failedCount, 'triggeredBy' => $triggeredBy]
    );

    return [
        'httpCode' => 200,
        'payload' => [
            'success' => true,
            'weekKey' => $weekKey,
            'sentCount' => $sentCount,
            'skippedCount' => $skippedCount,
            'failedCount' => $failedCount,
            'durationMs' => $durationMs,
            'details' => $details,
        ],
    ];
}

/**
 * Deletes a contact from Brevo CRM on RGPD account deletion (best-effort, ignores 404).
 */
function brevoDeleteContactIfEnabled(string $email): void {
    $cleanEmail = strtolower(str_replace(["\r", "\n"], '', trim($email)));
    if ($cleanEmail === '' || !filter_var($cleanEmail, FILTER_VALIDATE_EMAIL)) {
        return;
    }
    $cfg = loadBrevoConfig();
    if ($cfg['apiKey'] === '' || empty($cfg['enabled']) || empty($cfg['crmSyncEnabled'])) {
        return;
    }
    brevoApiRequest('DELETE', '/contacts/' . rawurlencode($cleanEmail), $cfg['apiKey'], null, 10);
}
