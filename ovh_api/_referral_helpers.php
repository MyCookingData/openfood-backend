<?php
/**
 * OpenFood - Helpers serveur pour le programme de parrainage client-à-client.
 * Config Firestore : settings/referral_program
 * Suivi Firestore  : referrals/{refereeUid}
 * Bons générés     : promo_codes/ref_{refereeUid}_referrer (et _referee si activé)
 */

require_once __DIR__ . '/_stripe_helpers.php';

function referralNormalizeCode(string $raw): string {
    $upper = strtoupper(trim($raw));
    $upper = (string) preg_replace('/\s+/', '', $upper);
    return (string) preg_replace('/[^A-Z0-9\-]/', '', $upper);
}

function referralNormalizePhone(string $raw): string {
    $digits = (string) preg_replace('/\D+/', '', $raw);
    if (strlen($digits) > 9) {
        return substr($digits, -9);
    }
    return $digits;
}

function referralNormalizeEmail(string $raw): string {
    return strtolower(trim($raw));
}

function referralFormatAmountFr(float $amount): string {
    return number_format($amount, 2, ',', '') . ' €';
}

function referralExtractDocId(string $docName): string {
    $parts = explode('/', $docName);
    return (string) end($parts);
}

/**
 * Charge la configuration dynamique du parrainage depuis settings/referral_program.
 */
function referralLoadConfig(string $projectId, string $adminToken): array {
    $defaults = [
        'isEnabled' => true,
        'minPurchaseAmount' => 15.0,
        'rewardVoucherAmount' => 2.0,
        'refereeRewardAmount' => 0.0,
        'voucherMinOrderAmount' => 0.0,
        'voucherValidityDays' => 90,
        'maxRewardsPerReferrer' => null,
        'triggerOnStatus' => 'delivered',
        'updatedAt' => null,
        'updatedBy' => '',
    ];

    $resp = firestoreGetDocument($projectId, 'settings', 'referral_program', $adminToken);
    if ($resp['httpCode'] !== 200 || !is_array($resp['data']['fields'] ?? null)) {
        return $defaults;
    }

    $f = $resp['data']['fields'];
    $minPurchase = fsNum($f, 'minPurchaseAmount');
    $rewardAmount = fsNum($f, 'rewardVoucherAmount');
    $refereeReward = fsNum($f, 'refereeRewardAmount');
    $voucherMin = fsNum($f, 'voucherMinOrderAmount');
    $validityDays = fsNum($f, 'voucherValidityDays');
    $maxRewards = fsNum($f, 'maxRewardsPerReferrer');
    $trigger = trim(fsStr($f, 'triggerOnStatus'));
    $updatedAt = fsTimestamp($f, 'updatedAt');

    return [
        'isEnabled' => array_key_exists('isEnabled', $f) ? fsBool($f, 'isEnabled') : true,
        'minPurchaseAmount' => ($minPurchase !== null && $minPurchase >= 0) ? round($minPurchase, 2) : 15.0,
        'rewardVoucherAmount' => ($rewardAmount !== null && $rewardAmount >= 0) ? round($rewardAmount, 2) : 2.0,
        'refereeRewardAmount' => ($refereeReward !== null && $refereeReward >= 0) ? round($refereeReward, 2) : 0.0,
        'voucherMinOrderAmount' => ($voucherMin !== null && $voucherMin >= 0) ? round($voucherMin, 2) : 0.0,
        'voucherValidityDays' => ($validityDays !== null && $validityDays >= 0) ? (int) round($validityDays) : 90,
        'maxRewardsPerReferrer' => ($maxRewards !== null && $maxRewards > 0) ? (int) round($maxRewards) : null,
        'triggerOnStatus' => ($trigger === 'accepted') ? 'accepted' : 'delivered',
        'updatedAt' => $updatedAt !== '' ? $updatedAt : null,
        'updatedBy' => trim(fsStr($f, 'updatedBy')),
    ];
}

function referralRandomCodeChars(int $length = 4): string {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $max = strlen($alphabet) - 1;
    $out = '';
    for ($i = 0; $i < $length; $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }
    return $out;
}

function referralBuildNamePrefix(array $userFields): string {
    $raw = trim(fsStr($userFields, 'firstName'));
    if ($raw === '') {
        $raw = trim(fsStr($userFields, 'displayName'));
    }
    if ($raw === '') {
        $raw = trim(fsStr($userFields, 'name'));
    }
    if ($raw === '') {
        $email = trim(fsStr($userFields, 'email'));
        $raw = explode('@', $email)[0] ?? 'CLI';
    }
    $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $raw);
    if (!is_string($ascii) || $ascii === '') {
        $ascii = $raw;
    }
    $clean = strtoupper((string) preg_replace('/[^A-Za-z]/', '', $ascii));
    if (strlen($clean) < 3) {
        $clean = str_pad($clean, 3, 'X');
    }
    return substr($clean, 0, 3);
}

function referralFindUserByCode(string $projectId, string $code, string $adminToken): ?array {
    $normalized = referralNormalizeCode($code);
    if ($normalized === '') {
        return null;
    }

    $query = [
        'from' => [['collectionId' => 'users']],
        'where' => [
            'fieldFilter' => [
                'field' => ['fieldPath' => 'referralCode'],
                'op' => 'EQUAL',
                'value' => ['stringValue' => $normalized],
            ],
        ],
        'limit' => 1,
    ];
    $resp = firestoreRunQuery($projectId, $query, $adminToken);
    if ($resp['httpCode'] !== 200 || !is_array($resp['data'])) {
        return null;
    }
    foreach ($resp['data'] as $row) {
        if (!empty($row['document']['name']) && is_array($row['document']['fields'] ?? null)) {
            return [
                'uid' => referralExtractDocId((string) $row['document']['name']),
                'fields' => $row['document']['fields'],
            ];
        }
    }
    return null;
}

/**
 * Retourne le code de parrainage existant de l'utilisateur ou en génère un unique.
 */
function referralEnsureUserCode(string $projectId, string $uid, array $userFields, string $adminToken): string {
    $existing = referralNormalizeCode(fsStr($userFields, 'referralCode'));
    if ($existing !== '') {
        return $existing;
    }

    $prefix = referralBuildNamePrefix($userFields);
    $candidate = '';
    for ($attempt = 0; $attempt < 8; $attempt++) {
        $tryCode = 'OF-' . $prefix . referralRandomCodeChars(4);
        $collision = referralFindUserByCode($projectId, $tryCode, $adminToken);
        if ($collision === null) {
            $candidate = $tryCode;
            break;
        }
    }
    if ($candidate === '') {
        $candidate = 'OF-' . strtoupper(substr(hash('sha256', $uid . '|' . microtime(true)), 0, 7));
    }

    firestorePatchFields(
        $projectId,
        'users',
        $uid,
        $adminToken,
        ['referralCode' => ['stringValue' => $candidate]],
        ['referralCode']
    );
    return $candidate;
}

function referralHasNonCancelledOrders(string $projectId, string $uid, string $adminToken): bool {
    $query = [
        'from' => [['collectionId' => 'orders']],
        'where' => [
            'fieldFilter' => [
                'field' => ['fieldPath' => 'userId'],
                'op' => 'EQUAL',
                'value' => ['stringValue' => $uid],
            ],
        ],
        'limit' => 20,
    ];
    $resp = firestoreRunQuery($projectId, $query, $adminToken);
    if ($resp['httpCode'] !== 200 || !is_array($resp['data'])) {
        return false;
    }
    foreach ($resp['data'] as $row) {
        if (!is_array($row['document']['fields'] ?? null)) {
            continue;
        }
        $status = (int) (fsNum($row['document']['fields'], 'status') ?? 0);
        if ($status !== 4) {
            return true;
        }
    }
    return false;
}

function referralCountRewardedForReferrer(string $projectId, string $referrerUid, string $adminToken): int {
    $query = [
        'from' => [['collectionId' => 'referrals']],
        'where' => [
            'compositeFilter' => [
                'op' => 'AND',
                'filters' => [
                    [
                        'fieldFilter' => [
                            'field' => ['fieldPath' => 'referrerUid'],
                            'op' => 'EQUAL',
                            'value' => ['stringValue' => $referrerUid],
                        ],
                    ],
                    [
                        'fieldFilter' => [
                            'field' => ['fieldPath' => 'status'],
                            'op' => 'EQUAL',
                            'value' => ['stringValue' => 'rewarded'],
                        ],
                    ],
                ],
            ],
        ],
        'limit' => 500,
    ];
    $resp = firestoreRunQuery($projectId, $query, $adminToken);
    if ($resp['httpCode'] !== 200 || !is_array($resp['data'])) {
        return 0;
    }
    $count = 0;
    foreach ($resp['data'] as $row) {
        if (!empty($row['document']['name'])) {
            $count++;
        }
    }
    return $count;
}

function referralDisplayNameFromFields(array $fields): string {
    $display = trim(fsStr($fields, 'displayName'));
    if ($display !== '') return $display;
    $full = trim(fsStr($fields, 'firstName') . ' ' . fsStr($fields, 'lastName'));
    if ($full !== '') return $full;
    $name = trim(fsStr($fields, 'name'));
    if ($name !== '') return $name;
    $email = trim(fsStr($fields, 'email'));
    return $email !== '' ? $email : 'Client';
}

function referralDecodeRecord(string $docId, array $fields): array {
    $qualAmount = fsNum($fields, 'qualifyingOrderAmount');
    $minPurchase = fsNum($fields, 'minPurchaseAmount');
    $rewardAmount = fsNum($fields, 'rewardVoucherAmount');
    return [
        'id' => $docId,
        'referrerUid' => trim(fsStr($fields, 'referrerUid')),
        'referrerEmail' => trim(fsStr($fields, 'referrerEmail')),
        'referrerName' => trim(fsStr($fields, 'referrerName')),
        'referralCode' => trim(fsStr($fields, 'referralCode')),
        'refereeUid' => trim(fsStr($fields, 'refereeUid')) ?: $docId,
        'refereeEmail' => trim(fsStr($fields, 'refereeEmail')),
        'refereeName' => trim(fsStr($fields, 'refereeName')),
        'status' => trim(fsStr($fields, 'status')) ?: 'pending',
        'qualifyingOrderId' => trim(fsStr($fields, 'qualifyingOrderId')) ?: null,
        'qualifyingOrderAmount' => $qualAmount !== null ? round($qualAmount, 2) : null,
        'minPurchaseAmount' => $minPurchase !== null ? round($minPurchase, 2) : 15.0,
        'rewardVoucherAmount' => $rewardAmount !== null ? round($rewardAmount, 2) : 2.0,
        'referrerPromoCodeId' => trim(fsStr($fields, 'referrerPromoCodeId')) ?: null,
        'referrerPromoCode' => trim(fsStr($fields, 'referrerPromoCode')) ?: null,
        'refereePromoCodeId' => trim(fsStr($fields, 'refereePromoCodeId')) ?: null,
        'refereePromoCode' => trim(fsStr($fields, 'refereePromoCode')) ?: null,
        'createdAt' => fsTimestamp($fields, 'createdAt') ?: null,
        'rewardedAt' => fsTimestamp($fields, 'rewardedAt') ?: null,
    ];
}

/**
 * Associe un code de parrainage à un nouveau client (anti-fraude inclus).
 */
function referralAttachCodeToUser(
    string $projectId,
    string $refereeUid,
    string $rawCode,
    string $adminToken,
    string $fallbackEmail = ''
): array {
    $config = referralLoadConfig($projectId, $adminToken);
    if (!$config['isEnabled']) {
        return ['ok' => false, 'error' => 'Le programme de parrainage est temporairement désactivé.'];
    }

    $code = referralNormalizeCode($rawCode);
    if (strlen($code) < 4) {
        return ['ok' => false, 'error' => 'Veuillez saisir un code de parrainage valide.'];
    }

    $existingRef = firestoreGetDocument($projectId, 'referrals', $refereeUid, $adminToken);
    if ($existingRef['httpCode'] === 200 && is_array($existingRef['data']['fields'] ?? null)) {
        return ['ok' => false, 'error' => 'Un code de parrainage a déjà été appliqué à votre compte.'];
    }

    $refereeDoc = firestoreGetDocument($projectId, 'users', $refereeUid, $adminToken);
    $refereeFields = ($refereeDoc['httpCode'] === 200 && is_array($refereeDoc['data']['fields'] ?? null))
        ? $refereeDoc['data']['fields']
        : [];
    if (trim(fsStr($refereeFields, 'referredByUid')) !== '') {
        return ['ok' => false, 'error' => 'Un code de parrainage a déjà été appliqué à votre compte.'];
    }

    if (referralHasNonCancelledOrders($projectId, $refereeUid, $adminToken)) {
        return ['ok' => false, 'error' => 'Le parrainage est réservé aux nouveaux clients avant leur première commande.'];
    }

    $referrer = referralFindUserByCode($projectId, $code, $adminToken);
    if ($referrer === null) {
        return ['ok' => false, 'error' => 'Code de parrainage introuvable.'];
    }

    $referrerUid = $referrer['uid'];
    $referrerFields = $referrer['fields'];

    $refereeEmail = referralNormalizeEmail(fsStr($refereeFields, 'email') ?: $fallbackEmail);
    $referrerEmail = referralNormalizeEmail(fsStr($referrerFields, 'email'));
    $refereePhone = referralNormalizePhone(fsStr($refereeFields, 'phone') ?: fsStr($refereeFields, 'phoneNumber'));
    $referrerPhone = referralNormalizePhone(fsStr($referrerFields, 'phone') ?: fsStr($referrerFields, 'phoneNumber'));

    if ($referrerUid === $refereeUid) {
        return ['ok' => false, 'error' => 'Vous ne pouvez pas utiliser votre propre code de parrainage.'];
    }
    if ($refereeEmail !== '' && $referrerEmail !== '' && $refereeEmail === $referrerEmail) {
        return ['ok' => false, 'error' => 'Ce code de parrainage appartient au même compte e-mail.'];
    }
    if (strlen($refereePhone) >= 8 && strlen($referrerPhone) >= 8 && $refereePhone === $referrerPhone) {
        return ['ok' => false, 'error' => 'Ce code de parrainage est déjà associé au même numéro de téléphone.'];
    }

    $referrerName = referralDisplayNameFromFields($referrerFields);
    $refereeName = referralDisplayNameFromFields($refereeFields);
    $nowIso = gmdate('Y-m-d\TH:i:s\Z');

    $refFields = [
        'id' => ['stringValue' => $refereeUid],
        'referrerUid' => ['stringValue' => $referrerUid],
        'referrerEmail' => ['stringValue' => $referrerEmail],
        'referrerName' => ['stringValue' => $referrerName],
        'referralCode' => ['stringValue' => $code],
        'refereeUid' => ['stringValue' => $refereeUid],
        'refereeEmail' => ['stringValue' => $refereeEmail],
        'refereeName' => ['stringValue' => $refereeName],
        'status' => ['stringValue' => 'pending'],
        'minPurchaseAmount' => ['doubleValue' => (float) $config['minPurchaseAmount']],
        'rewardVoucherAmount' => ['doubleValue' => (float) $config['rewardVoucherAmount']],
        'createdAt' => ['stringValue' => $nowIso],
    ];
    $createResp = firestorePatchFields(
        $projectId,
        'referrals',
        $refereeUid,
        $adminToken,
        $refFields,
        array_keys($refFields)
    );
    if ($createResp['httpCode'] < 200 || $createResp['httpCode'] >= 300) {
        return ['ok' => false, 'error' => 'Impossible d\'enregistrer le parrainage pour le moment.'];
    }

    firestorePatchFields(
        $projectId,
        'users',
        $refereeUid,
        $adminToken,
        [
            'referredByUid' => ['stringValue' => $referrerUid],
            'referredByCode' => ['stringValue' => $code],
            'referredAt' => ['stringValue' => $nowIso],
        ],
        ['referredByUid', 'referredByCode', 'referredAt']
    );

    return [
        'ok' => true,
        'config' => $config,
        'referral' => referralDecodeRecord($refereeUid, $refFields),
    ];
}

/**
 * Crée un bon promo unique de manière idempotente (ID déterministe).
 */
function referralCreateVoucherPromoCode(
    string $projectId,
    string $adminToken,
    string $promoDocId,
    string $prefix,
    string $restrictedEmail,
    float $value,
    float $minAmount,
    int $validityDays,
    string $referralId,
    string $successMessage
): array {
    // Idempotence : si le bon existe déjà, on le retourne tel quel
    $existing = firestoreGetDocument($projectId, 'promo_codes', $promoDocId, $adminToken);
    if ($existing['httpCode'] === 200 && is_array($existing['data']['fields'] ?? null)) {
        return [
            'ok' => true,
            'promoId' => $promoDocId,
            'code' => trim(fsStr($existing['data']['fields'], 'code')),
            'alreadyExisted' => true,
        ];
    }

    $hashPart = strtoupper(substr(hash('sha256', $promoDocId . '|' . $restrictedEmail), 0, 6));
    $code = $prefix . '-' . $hashPart;
    $nowIso = gmdate('Y-m-d\TH:i:s\Z');

    $fields = [
        'id' => ['stringValue' => $promoDocId],
        'code' => ['stringValue' => $code],
        'type' => ['stringValue' => 'fixed'],
        'value' => ['doubleValue' => round($value, 2)],
        'isActive' => ['booleanValue' => true],
        'isGlobal' => ['booleanValue' => true],
        'maxUses' => ['integerValue' => '1'],
        'currentUses' => ['integerValue' => '0'],
        'maxUsesPerUser' => ['integerValue' => '1'],
        'firstOrderOnly' => ['booleanValue' => false],
        'discountTarget' => ['stringValue' => 'cart_subtotal'],
        'fundedBy' => ['stringValue' => 'openfood'],
        'restrictedEmail' => ['stringValue' => referralNormalizeEmail($restrictedEmail)],
        'batchId' => ['stringValue' => 'referral'],
        'referralId' => ['stringValue' => $referralId],
        'successMessage' => ['stringValue' => $successMessage],
        'createdAt' => ['stringValue' => $nowIso],
    ];
    if ($minAmount > 0) {
        $fields['minAmount'] = ['doubleValue' => round($minAmount, 2)];
    }
    if ($validityDays > 0) {
        $expTs = time() + ($validityDays * 86400);
        $fields['expirationDate'] = ['stringValue' => gmdate('Y-m-d\TH:i:s\Z', $expTs)];
    }

    $writeResp = firestorePatchFields(
        $projectId,
        'promo_codes',
        $promoDocId,
        $adminToken,
        $fields,
        array_keys($fields)
    );
    if ($writeResp['httpCode'] < 200 || $writeResp['httpCode'] >= 300) {
        return ['ok' => false, 'error' => 'Échec création bon promo (HTTP ' . $writeResp['httpCode'] . ').'];
    }

    return [
        'ok' => true,
        'promoId' => $promoDocId,
        'code' => $code,
        'alreadyExisted' => false,
    ];
}

/**
 * Évalue si une commande valide un parrainage en attente et émet automatiquement
 * le bon récompense (idempotent).
 */
function referralEvaluateOrderQualification(
    string $projectId,
    string $orderId,
    string $adminToken,
    ?array $preloadedOrderFields = null
): array {
    $config = referralLoadConfig($projectId, $adminToken);
    if (!$config['isEnabled']) {
        return ['ok' => true, 'skipped' => true, 'reason' => 'program_disabled'];
    }

    $orderFields = $preloadedOrderFields;
    if (!is_array($orderFields)) {
        $orderResp = firestoreGetDocument($projectId, 'orders', $orderId, $adminToken);
        if ($orderResp['httpCode'] !== 200 || !is_array($orderResp['data']['fields'] ?? null)) {
            return ['ok' => true, 'skipped' => true, 'reason' => 'order_not_found'];
        }
        $orderFields = $orderResp['data']['fields'];
    }

    $orderStatus = (int) (fsNum($orderFields, 'status') ?? 0);
    $statusQualifies = ($config['triggerOnStatus'] === 'accepted')
        ? in_array($orderStatus, [1, 2, 3], true)
        : ($orderStatus === 3);
    if (!$statusQualifies) {
        return ['ok' => true, 'skipped' => true, 'reason' => 'status_not_qualifying', 'status' => $orderStatus];
    }

    $refereeUid = trim(fsStr($orderFields, 'userId'));
    if ($refereeUid === '') {
        return ['ok' => true, 'skipped' => true, 'reason' => 'missing_user_id'];
    }

    $refDoc = firestoreGetDocument($projectId, 'referrals', $refereeUid, $adminToken);
    if ($refDoc['httpCode'] !== 200 || !is_array($refDoc['data']['fields'] ?? null)) {
        return ['ok' => true, 'skipped' => true, 'reason' => 'no_referral'];
    }

    $refFields = $refDoc['data']['fields'];
    $currentStatus = trim(fsStr($refFields, 'status'));
    if ($currentStatus !== 'pending') {
        return ['ok' => true, 'skipped' => true, 'reason' => 'already_' . $currentStatus];
    }

    $subtotal = fsNum($orderFields, 'subtotalAmount');
    $totalAmount = fsNum($orderFields, 'totalAmount');
    $orderAmount = round(($subtotal !== null && $subtotal > 0) ? $subtotal : max(0.0, (float) ($totalAmount ?? 0.0)), 2);

    $minPurchase = (float) $config['minPurchaseAmount'];
    if ($orderAmount < $minPurchase) {
        return [
            'ok' => true,
            'skipped' => true,
            'reason' => 'amount_below_minimum',
            'orderAmount' => $orderAmount,
            'minPurchaseAmount' => $minPurchase,
        ];
    }

    $referrerUid = trim(fsStr($refFields, 'referrerUid'));
    $referrerEmail = referralNormalizeEmail(fsStr($refFields, 'referrerEmail'));
    $refereeEmail = referralNormalizeEmail(fsStr($refFields, 'refereeEmail'));
    if ($referrerUid === '' || $referrerUid === $refereeUid) {
        return ['ok' => true, 'skipped' => true, 'reason' => 'invalid_referrer'];
    }

    // Re-vérifier l'e-mail du parrain dans users/{uid} si manquant
    $referrerDoc = firestoreGetDocument($projectId, 'users', $referrerUid, $adminToken);
    $referrerUserFields = ($referrerDoc['httpCode'] === 200 && is_array($referrerDoc['data']['fields'] ?? null))
        ? $referrerDoc['data']['fields']
        : [];
    if ($referrerEmail === '') {
        $referrerEmail = referralNormalizeEmail(fsStr($referrerUserFields, 'email'));
    }
    if ($referrerEmail === '') {
        return ['ok' => false, 'error' => 'E-mail du parrain introuvable pour émettre le bon.'];
    }

    // Plafond éventuel de récompenses par parrain
    if ($config['maxRewardsPerReferrer'] !== null) {
        $rewardedCount = referralCountRewardedForReferrer($projectId, $referrerUid, $adminToken);
        if ($rewardedCount >= (int) $config['maxRewardsPerReferrer']) {
            return ['ok' => true, 'skipped' => true, 'reason' => 'referrer_cap_reached'];
        }
    }

    $rewardAmount = (float) $config['rewardVoucherAmount'];
    $voucherMin = (float) $config['voucherMinOrderAmount'];
    $validityDays = (int) $config['voucherValidityDays'];

    $referrerPromoRes = null;
    if ($rewardAmount > 0) {
        $referrerPromoRes = referralCreateVoucherPromoCode(
            $projectId,
            $adminToken,
            'ref_' . $refereeUid . '_referrer',
            'PARRAIN',
            $referrerEmail,
            $rewardAmount,
            $voucherMin,
            $validityDays,
            $refereeUid,
            'Bon parrainage de ' . referralFormatAmountFr($rewardAmount) . ' appliqué !'
        );
        if (!$referrerPromoRes['ok']) {
            return $referrerPromoRes;
        }
    }

    $refereePromoRes = null;
    $refereeRewardAmount = (float) $config['refereeRewardAmount'];
    if ($refereeRewardAmount > 0 && $refereeEmail !== '') {
        $refereePromoRes = referralCreateVoucherPromoCode(
            $projectId,
            $adminToken,
            'ref_' . $refereeUid . '_referee',
            'FILLEUL',
            $refereeEmail,
            $refereeRewardAmount,
            $voucherMin,
            $validityDays,
            $refereeUid,
            'Bon filleul de ' . referralFormatAmountFr($refereeRewardAmount) . ' appliqué !'
        );
    }

    $nowIso = gmdate('Y-m-d\TH:i:s\Z');
    $patch = [
        'status' => ['stringValue' => 'rewarded'],
        'qualifyingOrderId' => ['stringValue' => $orderId],
        'qualifyingOrderAmount' => ['doubleValue' => $orderAmount],
        'minPurchaseAmount' => ['doubleValue' => $minPurchase],
        'rewardVoucherAmount' => ['doubleValue' => $rewardAmount],
        'rewardedAt' => ['stringValue' => $nowIso],
    ];
    if ($referrerPromoRes !== null && $referrerPromoRes['ok']) {
        $patch['referrerPromoCodeId'] = ['stringValue' => $referrerPromoRes['promoId']];
        $patch['referrerPromoCode'] = ['stringValue' => $referrerPromoRes['code']];
    }
    if ($refereePromoRes !== null && $refereePromoRes['ok']) {
        $patch['refereePromoCodeId'] = ['stringValue' => $refereePromoRes['promoId']];
        $patch['refereePromoCode'] = ['stringValue' => $refereePromoRes['code']];
    }
    firestorePatchFields($projectId, 'referrals', $refereeUid, $adminToken, $patch, array_keys($patch));

    // Notification push best-effort au parrain
    if ($referrerPromoRes !== null && $referrerPromoRes['ok'] && empty($referrerPromoRes['alreadyExisted'])) {
        $tokens = extractFcmTokensFromUserFields($referrerUserFields);
        $amountStr = referralFormatAmountFr($rewardAmount);
        $refereeLabel = trim(fsStr($refFields, 'refereeName')) ?: 'Votre filleul';
        foreach ($tokens as $tok) {
            fcmSendPushMessage(
                $projectId,
                $adminToken,
                $tok,
                '🎁 Parrainage validé !',
                "{$refereeLabel} a passé commande : votre bon de {$amountStr} ({$referrerPromoRes['code']}) est disponible !",
                [
                    'eventType' => 'referral_rewarded',
                    'promoCode' => $referrerPromoRes['code'],
                    'referralId' => $refereeUid,
                ]
            );
        }
    }

    return [
        'ok' => true,
        'rewarded' => true,
        'referralId' => $refereeUid,
        'referrerPromoCode' => $referrerPromoRes['code'] ?? null,
        'refereePromoCode' => $refereePromoRes['code'] ?? null,
        'rewardAmount' => $rewardAmount,
    ];
}
