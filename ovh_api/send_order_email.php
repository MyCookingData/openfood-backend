<?php
/**
 * OpenFood - Envoi automatique d'e-mails de confirmation de commande et de facture à la réception.
 */

require_once __DIR__ . '/_stripe_config.php';
require_once __DIR__ . '/_stripe_helpers.php';
require_once __DIR__ . '/_brevo_helpers.php';
require_once __DIR__ . '/_referral_helpers.php';

sendCorsAndJsonHeaders();
handlePreflight();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    sendJsonResponse(200, [
        'status' => 'online',
        'service' => 'OpenFood Order & Invoice Email API',
        'version' => '1.0',
        'types' => ['order_created', 'order_delivered'],
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    sendJsonResponse(405, ['success' => false, 'error' => 'Méthode non autorisée. Utilisez POST.']);
}

$firebaseConfigPath = __DIR__ . '/_firebase_config.php';
if (!is_file($firebaseConfigPath)) {
    sendJsonResponse(500, ['success' => false, 'error' => 'Configuration Firebase Admin absente.']);
}
$firebaseServiceAccount = require $firebaseConfigPath;
if (!is_array($firebaseServiceAccount)) {
    sendJsonResponse(500, ['success' => false, 'error' => 'Configuration Firebase Admin invalide.']);
}

$caller = requireAuthenticatedUser($firebaseWebApiKey);
$callerUid = $caller['uid'];

$input = readJsonOrPostInput();
$orderId = trim((string) ($input['orderId'] ?? ''));
$type = trim((string) ($input['type'] ?? ''));
$forceResend = !empty($input['forceResend']) && $input['forceResend'] !== 'false';

if (!preg_match('/^[A-Za-z0-9_-]{4,128}$/', $orderId)) {
    sendJsonResponse(400, ['success' => false, 'error' => 'Identifiant de commande invalide.']);
}
if (!in_array($type, ['order_created', 'order_delivered'], true)) {
    sendJsonResponse(400, ['success' => false, 'error' => "Type d'e-mail invalide (order_created ou order_delivered requis)."]);
}

$adminTokenResp = getFirebaseAdminAccessToken($firebaseServiceAccount);
if (!$adminTokenResp['ok']) {
    sendJsonResponse(500, ['success' => false, 'error' => $adminTokenResp['error']]);
}
$adminToken = (string) $adminTokenResp['accessToken'];

$orderResp = firestoreGetDocument($firebaseProjectId, 'orders', $orderId, $adminToken);
if ($orderResp['httpCode'] === 404 || !is_array($orderResp['data']['fields'] ?? null)) {
    sendJsonResponse(404, ['success' => false, 'error' => 'Commande introuvable.']);
}
if ($orderResp['httpCode'] !== 200) {
    sendJsonResponse(500, ['success' => false, 'error' => 'Impossible de lire la commande (HTTP ' . $orderResp['httpCode'] . ').']);
}

$f = $orderResp['data']['fields'];
$orderUserId = trim(fsStr($f, 'userId'));
$orderRestaurantId = trim(fsStr($f, 'restaurantId'));
$orderDriverId = trim(fsStr($f, 'driverId'));
$orderStatus = (int) (fsNum($f, 'status') ?? 0);

// Load caller profile & restaurant profile in parallel-like minimal lookups for authorization + invoice header
$callerDoc = firestoreGetDocument($firebaseProjectId, 'users', $callerUid, $adminToken);
$callerFields = is_array($callerDoc['data']['fields'] ?? null) ? $callerDoc['data']['fields'] : [];
$callerRole = strtolower(trim(fsStr($callerFields, 'role')));
$callerRestaurantId = trim(fsStr($callerFields, 'restaurantId'));

$restoFields = [];
if ($orderRestaurantId !== '') {
    $restoDoc = firestoreGetDocument($firebaseProjectId, 'restaurants', $orderRestaurantId, $adminToken);
    if ($restoDoc['httpCode'] === 200 && is_array($restoDoc['data']['fields'] ?? null)) {
        $restoFields = $restoDoc['data']['fields'];
    }
}
$restoOwnerId = trim(fsStr($restoFields, 'ownerId'));

$isAdmin = ($callerRole === 'admin');
$isCustomer = ($orderUserId !== '' && $callerUid === $orderUserId);
$isDriver = ($orderDriverId !== '' && $callerUid === $orderDriverId);
$isRestoOwner = ($orderRestaurantId !== '' && (
    ($callerRestaurantId !== '' && $callerRestaurantId === $orderRestaurantId) ||
    ($restoOwnerId !== '' && $restoOwnerId === $callerUid)
));

if ($type === 'order_created' && !$isCustomer && !$isAdmin) {
    sendJsonResponse(403, ['success' => false, 'error' => 'Accès refusé pour cette confirmation de commande.']);
}
if ($type === 'order_delivered') {
    if (!$isAdmin && !$isDriver && !$isRestoOwner && !$isCustomer) {
        sendJsonResponse(403, ['success' => false, 'error' => 'Accès refusé pour cette facture.']);
    }
    if ($orderStatus !== 3) {
        sendJsonResponse(409, ['success' => false, 'error' => "La commande n'est pas encore marquée comme livrée / réceptionnée."]);
    }
}

$confirmationSentAt = fsTimestamp($f, 'confirmationEmailSentAt');
$invoiceSentAt = fsTimestamp($f, 'invoiceEmailSentAt');
$createdAtIso = fsTimestamp($f, 'createdAt');
$deliveredAtIso = fsTimestamp($f, 'deliveredAt');
$createdTs = $createdAtIso !== '' ? (strtotime($createdAtIso) ?: time()) : time();

$cleanOrderIdAlnum = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $orderId));
$shortId = strlen($cleanOrderIdAlnum) >= 8 ? substr($cleanOrderIdAlnum, 0, 8) : strtoupper($orderId);
$invoiceSuffix = str_pad(substr($cleanOrderIdAlnum, 0, 6), 6, '0', STR_PAD_RIGHT);
$existingInvoiceNumber = trim(fsStr($f, 'invoiceNumber'));
$invoiceNumber = $existingInvoiceNumber !== '' ? $existingInvoiceNumber : ('FAC-' . gmdate('Ymd', $createdTs) . '-' . $invoiceSuffix);

if (!$forceResend) {
    if ($type === 'order_created' && $confirmationSentAt !== '') {
        sendJsonResponse(200, [
            'success' => true,
            'alreadySent' => true,
            'emailSent' => false,
            'orderId' => $orderId,
            'invoiceNumber' => $invoiceNumber,
        ]);
    }
    if ($type === 'order_delivered' && $invoiceSentAt !== '') {
        sendJsonResponse(200, [
            'success' => true,
            'alreadySent' => true,
            'emailSent' => false,
            'orderId' => $orderId,
            'invoiceNumber' => $invoiceNumber,
        ]);
    }
}

// Resolve customer email (order -> users doc -> Firebase Auth Admin -> caller if customer)
$recipientEmail = str_replace(["\r", "\n"], '', trim(fsStr($f, 'customerEmail')));
if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
    $recipientEmail = '';
    if ($orderUserId !== '') {
        $customerDoc = ($orderUserId === $callerUid)
            ? $callerDoc
            : firestoreGetDocument($firebaseProjectId, 'users', $orderUserId, $adminToken);
        if ($customerDoc['httpCode'] === 200 && is_array($customerDoc['data']['fields'] ?? null)) {
            $cand = str_replace(["\r", "\n"], '', trim(fsStr($customerDoc['data']['fields'], 'email')));
            if ($cand !== '' && filter_var($cand, FILTER_VALIDATE_EMAIL)) {
                $recipientEmail = $cand;
            }
        }
        if ($recipientEmail === '') {
            $lookupUrl = 'https://identitytoolkit.googleapis.com/v1/projects/' . rawurlencode($firebaseProjectId) . '/accounts:lookup';
            $lookupResp = httpRequest(
                'POST',
                $lookupUrl,
                [
                    'Authorization: Bearer ' . $adminToken,
                    'Content-Type: application/json',
                ],
                json_encode(['localId' => [$orderUserId]]),
                10
            );
            $authEmail = str_replace(["\r", "\n"], '', trim((string) ($lookupResp['data']['users'][0]['email'] ?? '')));
            if ($authEmail !== '' && filter_var($authEmail, FILTER_VALIDATE_EMAIL)) {
                $recipientEmail = $authEmail;
            }
        }
    }
}
if ($recipientEmail === '' && $isCustomer && filter_var($caller['email'], FILTER_VALIDATE_EMAIL)) {
    $recipientEmail = $caller['email'];
}

if ($recipientEmail === '') {
    sendJsonResponse(200, [
        'success' => true,
        'emailSent' => false,
        'skipped' => true,
        'reason' => 'no_customer_email',
        'orderId' => $orderId,
    ]);
}

function fmtEur(float $amount): string {
    return number_format($amount, 2, ',', ' ') . ' €';
}

function fmtDateMartinique(string $isoOrEmpty, int $fallbackTs): string {
    $tz = new DateTimeZone('America/Martinique');
    try {
        if ($isoOrEmpty !== '') {
            $dt = new DateTimeImmutable($isoOrEmpty);
        } else {
            $dt = (new DateTimeImmutable())->setTimestamp($fallbackTs);
        }
        return $dt->setTimezone($tz)->format('d/m/Y à H:i');
    } catch (Throwable $e) {
        return date('d/m/Y à H:i', $fallbackTs);
    }
}

function formatItemOptions(array $item): string {
    $opts = $item['selectedOptions'] ?? null;
    if (!is_array($opts) || empty($opts)) return '';
    $labels = [];
    foreach ($opts as $opt) {
        if (is_string($opt) && trim($opt) !== '') {
            $labels[] = trim($opt);
        } elseif (is_array($opt)) {
            $label = trim((string) ($opt['name'] ?? $opt['label'] ?? $opt['title'] ?? $opt['value'] ?? ''));
            if ($label !== '') {
                $labels[] = $label;
            }
        }
    }
    return implode(', ', $labels);
}

$restaurantName = trim(fsStr($f, 'restaurantName'));
if ($restaurantName === '') {
    $restaurantName = trim(fsStr($restoFields, 'name')) ?: 'Restaurant Partenaire';
}
$restaurantAddress = trim(fsStr($restoFields, 'address'));
$restaurantPhone = trim(fsStr($restoFields, 'phone'));

$customerName = trim(fsStr($f, 'customerName')) ?: 'Client';
$customerPhone = trim(fsStr($f, 'customerPhone'));
$deliveryAddress = trim(fsStr($f, 'deliveryAddress'));
$isClickAndCollect = ($deliveryAddress === '' || mb_strtolower($deliveryAddress) === 'à emporter');
$driverName = trim(fsStr($f, 'driverName'));

$totalAmount = round((float) (fsNum($f, 'totalAmount') ?? 0.0), 2);
$discountAmount = max(0.0, round((float) (fsNum($f, 'discountAmount') ?? 0.0), 2));
$promoCodeId = trim(fsStr($f, 'promoCodeId'));
$deliveryFee = fsNum($f, 'deliveryFee');
$deliveryFeeVal = $deliveryFee !== null ? max(0.0, round($deliveryFee, 2)) : 0.0;
$managementFee = max(0.0, round((float) (fsNum($f, 'managementFee') ?? 0.0), 2));
$smallOrderFee = max(0.0, round((float) (fsNum($f, 'smallOrderFee') ?? 0.0), 2));
$paymentIntentId = trim(fsStr($f, 'stripePaymentIntentId'));
$paymentStatus = strtolower(trim(fsStr($f, 'paymentStatus')));

$rawItems = isset($f['items']) && is_array($f['items']) ? fsDecodeValue($f['items']) : [];
if (!is_array($rawItems)) $rawItems = [];

$parsedItems = [];
$grossSubtotalTTC = 0.0;
$grossSubtotalHT = 0.0;
$grossTotalVat = 0.0;
$vatByRate = [];

foreach ($rawItems as $rawItem) {
    if (!is_array($rawItem)) continue;
    $name = trim((string) ($rawItem['name'] ?? 'Article'));
    $qty = max(1, (int) ($rawItem['quantity'] ?? 1));
    $vatRate = isset($rawItem['vatRate']) && is_numeric($rawItem['vatRate']) ? max(0.0, (float) $rawItem['vatRate']) : 2.1;
    $unitTTC = isset($rawItem['price']) && is_numeric($rawItem['price']) ? max(0.0, (float) $rawItem['price']) : null;
    $unitHT = isset($rawItem['priceHT']) && is_numeric($rawItem['priceHT']) ? max(0.0, (float) $rawItem['priceHT']) : null;

    if ($unitTTC === null && $unitHT !== null) {
        $unitTTC = $unitHT * (1.0 + $vatRate / 100.0);
    } elseif ($unitHT === null && $unitTTC !== null) {
        $unitHT = $vatRate > 0 ? ($unitTTC / (1.0 + $vatRate / 100.0)) : $unitTTC;
    } elseif ($unitTTC === null && $unitHT === null) {
        $unitTTC = 0.0;
        $unitHT = 0.0;
    }

    $lineTTC = round($unitTTC * $qty, 2);
    $lineHT = round($unitHT * $qty, 2);
    $lineVat = round($lineTTC - $lineHT, 2);

    $grossSubtotalTTC += $lineTTC;
    $grossSubtotalHT += $lineHT;
    $grossTotalVat += $lineVat;

    $rateKey = rtrim(rtrim(number_format($vatRate, 2, '.', ''), '0'), '.');
    if ($rateKey === '') $rateKey = '0';
    if (!isset($vatByRate[$rateKey])) {
        $vatByRate[$rateKey] = ['ht' => 0.0, 'vat' => 0.0];
    }
    $vatByRate[$rateKey]['ht'] += $lineHT;
    $vatByRate[$rateKey]['vat'] += $lineVat;

    $parsedItems[] = [
        'name' => $name,
        'qty' => $qty,
        'options' => formatItemOptions($rawItem),
        'vatRateLabel' => str_replace('.', ',', $rateKey) . '%',
        'lineHT' => $lineHT,
        'lineTTC' => $lineTTC,
    ];
}

$explicitSubtotal = fsNum($f, 'subtotalAmount');
$subtotalTTC = $explicitSubtotal !== null ? round($explicitSubtotal, 2) : round($grossSubtotalTTC, 2);

// Pro-rata scale HT & VAT if a promo discount applies
$scale = ($grossSubtotalTTC > 0 && $discountAmount > 0)
    ? max(0.0, ($subtotalTTC - min($subtotalTTC, $discountAmount)) / $grossSubtotalTTC)
    : 1.0;
$netItemsHT = round($grossSubtotalHT * $scale, 2);
$netItemsVat = round($grossTotalVat * $scale, 2);

$orderDateStr = fmtDateMartinique($createdAtIso, $createdTs);
$deliveredDateStr = fmtDateMartinique($deliveredAtIso, time());

$safeCustName = htmlspecialchars($customerName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$safeRestoName = htmlspecialchars($restaurantName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$safeRestoAddr = htmlspecialchars($restaurantAddress, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$safeRestoPhone = htmlspecialchars($restaurantPhone, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$safeAddress = htmlspecialchars($isClickAndCollect ? 'À emporter (Click & Collect)' : $deliveryAddress, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$safeDriver = htmlspecialchars($driverName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$safeOrderRef = htmlspecialchars('#' . $shortId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$safeInvoiceRef = htmlspecialchars($invoiceNumber, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$safeOrderDate = htmlspecialchars($orderDateStr, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$safeDeliveredDate = htmlspecialchars($deliveredDateStr, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$itemsRowsHtml = '';
foreach ($parsedItems as $row) {
    $n = htmlspecialchars($row['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $q = (int) $row['qty'];
    $optHtml = $row['options'] !== ''
        ? '<br><span style="font-size:12px; color:#718096;">' . htmlspecialchars($row['options'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span>'
        : '';
    if ($type === 'order_delivered') {
        $itemsRowsHtml .= '<tr>'
            . '<td style="padding:10px 8px; border-bottom:1px solid #EDF2F7; font-size:14px;"><strong>' . $q . '×</strong> ' . $n . $optHtml . '</td>'
            . '<td style="padding:10px 8px; border-bottom:1px solid #EDF2F7; font-size:12px; color:#718096; text-align:right; white-space:nowrap;">' . $row['vatRateLabel'] . '</td>'
            . '<td style="padding:10px 8px; border-bottom:1px solid #EDF2F7; font-size:13px; color:#4A5568; text-align:right; white-space:nowrap;">' . fmtEur($row['lineHT']) . '</td>'
            . '<td style="padding:10px 8px; border-bottom:1px solid #EDF2F7; font-size:14px; font-weight:600; text-align:right; white-space:nowrap;">' . fmtEur($row['lineTTC']) . '</td>'
            . '</tr>';
    } else {
        $itemsRowsHtml .= '<tr>'
            . '<td style="padding:10px 8px; border-bottom:1px solid #EDF2F7; font-size:14px;"><strong>' . $q . '×</strong> ' . $n . $optHtml . '</td>'
            . '<td style="padding:10px 8px; border-bottom:1px solid #EDF2F7; font-size:14px; font-weight:600; text-align:right; white-space:nowrap;">' . fmtEur($row['lineTTC']) . '</td>'
            . '</tr>';
    }
}

$summaryRowsHtml = '<tr><td style="padding:5px 0; color:#4A5568; font-size:14px;">Sous-total articles TTC</td><td style="padding:5px 0; text-align:right; font-size:14px;">' . fmtEur($subtotalTTC) . '</td></tr>';
if ($discountAmount > 0) {
    $promoLabel = $promoCodeId !== '' ? ' (' . htmlspecialchars($promoCodeId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ')' : '';
    $summaryRowsHtml .= '<tr><td style="padding:5px 0; color:#2E7D32; font-size:14px;">Remise promo' . $promoLabel . '</td><td style="padding:5px 0; text-align:right; color:#2E7D32; font-weight:600; font-size:14px;">-' . fmtEur($discountAmount) . '</td></tr>';
}
if (!$isClickAndCollect) {
    $summaryRowsHtml .= '<tr><td style="padding:5px 0; color:#4A5568; font-size:14px;">Frais de livraison</td><td style="padding:5px 0; text-align:right; font-size:14px;">' . ($deliveryFeeVal > 0 ? fmtEur($deliveryFeeVal) : 'Offerts') . '</td></tr>';
}
if ($smallOrderFee > 0) {
    $summaryRowsHtml .= '<tr><td style="padding:5px 0; color:#4A5568; font-size:14px;">Frais petite commande</td><td style="padding:5px 0; text-align:right; font-size:14px;">' . fmtEur($smallOrderFee) . '</td></tr>';
}
if ($managementFee > 0) {
    $summaryRowsHtml .= '<tr><td style="padding:5px 0; color:#4A5568; font-size:14px;">Frais de service (5 %)</td><td style="padding:5px 0; text-align:right; font-size:14px;">' . fmtEur($managementFee) . '</td></tr>';
}

$vatDetailHtml = '';
if ($type === 'order_delivered' && $grossSubtotalTTC > 0) {
    $vatLines = [];
    foreach ($vatByRate as $rateKey => $bucket) {
        $adjHt = round($bucket['ht'] * $scale, 2);
        $adjVat = round($bucket['vat'] * $scale, 2);
        $vatLines[] = 'TVA ' . str_replace('.', ',', $rateKey) . '% : base HT ' . fmtEur($adjHt) . ' → ' . fmtEur($adjVat);
    }
    $vatDetailHtml = '<div style="margin-top:12px; padding:10px 12px; background:#F8FAFC; border-radius:8px; font-size:12px; color:#4A5568; line-height:18px;">'
        . '<strong>Détail TVA articles :</strong> Total HT ' . fmtEur($netItemsHT) . ' • Total TVA ' . fmtEur($netItemsVat)
        . (!empty($vatLines) ? '<br>' . htmlspecialchars(implode(' | ', $vatLines), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '')
        . '</div>';
}

$totalLabel = ($type === 'order_delivered') ? 'TOTAL PAYÉ TTC' : 'TOTAL TTC';
$totalRowHtml = '<tr><td style="padding:12px 0 4px 0; border-top:2px solid #1A1A1A; font-size:16px; font-weight:800;">' . $totalLabel . '</td>'
    . '<td style="padding:12px 0 4px 0; border-top:2px solid #1A1A1A; text-align:right; font-size:18px; font-weight:800; color:#2E7D32;">' . fmtEur($totalAmount) . '</td></tr>';

if ($type === 'order_delivered') {
    $subject = "OpenFood — Facture {$invoiceNumber} (Commande #{$shortId})";
    $headerBadge = "FACTURE CLIENT • {$safeInvoiceRef}";
    $introHtml = "<p style=\"font-size:16px; line-height:24px; margin:0 0 12px 0;\">Bonjour <strong>{$safeCustName}</strong>,</p>"
        . "<p style=\"font-size:15px; line-height:23px; margin:0 0 18px 0; color:#4A5568;\">"
        . "Votre commande <strong>{$safeOrderRef}</strong> chez <strong>{$safeRestoName}</strong> a bien été livrée / réceptionnée. Vous trouverez ci-dessous votre récapitulatif de facture."
        . "</p>";
    $metaBlock = "<table width=\"100%\" border=\"0\" cellspacing=\"0\" cellpadding=\"0\" style=\"background:#F8FAFC; border:1px solid #EDF2F7; border-radius:10px; margin-bottom:20px;\">"
        . "<tr><td style=\"padding:14px 16px; font-size:13px; line-height:21px; color:#2D3748;\">"
        . "<strong>N° de facture :</strong> {$safeInvoiceRef}<br>"
        . "<strong>Commande :</strong> {$safeOrderRef} (passée le {$safeOrderDate})<br>"
        . "<strong>Réceptionnée le :</strong> {$safeDeliveredDate}<br>"
        . "<strong>Restaurant :</strong> {$safeRestoName}" . ($safeRestoAddr !== '' ? " — {$safeRestoAddr}" : '') . ($safeRestoPhone !== '' ? " • {$safeRestoPhone}" : '') . "<br>"
        . "<strong>Livraison :</strong> {$safeAddress}" . ($safeDriver !== '' ? "<br><strong>Livreur :</strong> {$safeDriver}" : '')
        . "</td></tr></table>";
    $tableHeader = "<thead><tr>"
        . "<th align=\"left\" style=\"padding:8px; border-bottom:2px solid #E2E8F0; font-size:12px; color:#718096; text-transform:uppercase;\">Article</th>"
        . "<th align=\"right\" style=\"padding:8px; border-bottom:2px solid #E2E8F0; font-size:12px; color:#718096; text-transform:uppercase;\">TVA</th>"
        . "<th align=\"right\" style=\"padding:8px; border-bottom:2px solid #E2E8F0; font-size:12px; color:#718096; text-transform:uppercase;\">HT</th>"
        . "<th align=\"right\" style=\"padding:8px; border-bottom:2px solid #E2E8F0; font-size:12px; color:#718096; text-transform:uppercase;\">TTC</th>"
        . "</tr></thead>";
    $paymentLabel = ($paymentStatus === 'cancelled') ? 'Annulé' : 'Payée par carte / Stripe';
    $paymentRef = ($paymentIntentId !== '' && strpos($paymentIntentId, 'pi_mock') !== 0)
        ? ' • Réf. ' . htmlspecialchars(substr($paymentIntentId, 0, 18) . '…', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        : '';
    $footerNote = "<p style=\"font-size:12px; color:#718096; margin:16px 0 0 0;\">"
        . "Statut du règlement : <strong>{$paymentLabel}</strong>{$paymentRef}<br>"
        . "Conservez cet e-mail comme justificatif de commande."
        . "</p>";
} else {
    $subject = "OpenFood — Confirmation de votre commande #{$shortId}";
    $headerBadge = "COMMANDE CONFIRMÉE • {$safeOrderRef}";
    $introHtml = "<p style=\"font-size:16px; line-height:24px; margin:0 0 12px 0;\">Bonjour <strong>{$safeCustName}</strong>,</p>"
        . "<p style=\"font-size:15px; line-height:23px; margin:0 0 18px 0; color:#4A5568;\">"
        . "Merci pour votre commande sur <strong>OpenFood</strong> ! Elle a bien été transmise à <strong>{$safeRestoName}</strong>."
        . "</p>";
    $metaBlock = "<table width=\"100%\" border=\"0\" cellspacing=\"0\" cellpadding=\"0\" style=\"background:#F8FAFC; border:1px solid #EDF2F7; border-radius:10px; margin-bottom:20px;\">"
        . "<tr><td style=\"padding:14px 16px; font-size:13px; line-height:21px; color:#2D3748;\">"
        . "<strong>Numéro de commande :</strong> {$safeOrderRef}<br>"
        . "<strong>Date :</strong> {$safeOrderDate}<br>"
        . "<strong>Restaurant :</strong> {$safeRestoName}<br>"
        . "<strong>Mode :</strong> {$safeAddress}"
        . "</td></tr></table>";
    $tableHeader = "<thead><tr>"
        . "<th align=\"left\" style=\"padding:8px; border-bottom:2px solid #E2E8F0; font-size:12px; color:#718096; text-transform:uppercase;\">Article</th>"
        . "<th align=\"right\" style=\"padding:8px; border-bottom:2px solid #E2E8F0; font-size:12px; color:#718096; text-transform:uppercase;\">Total TTC</th>"
        . "</tr></thead>";
    $footerNote = "<p style=\"font-size:13px; color:#718096; margin:16px 0 0 0; line-height:20px;\">"
        . "Suivez la préparation et la livraison en direct depuis l'onglet <strong>Mes Commandes</strong> de votre application OpenFood. "
        . "Votre facture complète vous sera envoyée par e-mail dès la réception de votre commande."
        . "</p>";
}

$htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>{$subject}</title>
</head>
<body style="margin:0; padding:0; background-color:#F4F6F8; font-family:-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color:#1A1A1A;">
  <table width="100%" border="0" cellspacing="0" cellpadding="0" style="background-color:#F4F6F8; padding:32px 14px;">
    <tr>
      <td align="center">
        <table width="100%" border="0" cellspacing="0" cellpadding="0" style="max-width:600px; background-color:#FFFFFF; border-radius:16px; overflow:hidden; box-shadow:0 4px 20px rgba(0,0,0,0.06);">
          <tr>
            <td style="background-color:#111A13; padding:26px 24px; text-align:center;">
              <h1 style="color:#FFFFFF; font-size:24px; font-weight:800; margin:0;">OpenFood</h1>
              <p style="color:#A3B899; font-size:12px; margin:6px 0 0 0; letter-spacing:1px; text-transform:uppercase;">{$headerBadge}</p>
            </td>
          </tr>
          <tr>
            <td style="padding:28px 24px;">
              {$introHtml}
              {$metaBlock}
              <table width="100%" border="0" cellspacing="0" cellpadding="0" style="border-collapse:collapse; margin-bottom:16px;">
                {$tableHeader}
                <tbody>
                  {$itemsRowsHtml}
                </tbody>
              </table>
              <table width="100%" border="0" cellspacing="0" cellpadding="0" style="margin-top:8px;">
                {$summaryRowsHtml}
                {$totalRowHtml}
              </table>
              {$vatDetailHtml}
              {$footerNote}
            </td>
          </tr>
          <tr>
            <td style="background-color:#F8FAFC; border-top:1px solid #EDF2F7; padding:18px 24px; text-align:center;">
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

$mailRes = sendOpenFoodTransactionalEmail([
    'toEmail' => $recipientEmail,
    'toName' => $customerName,
    'subject' => $subject,
    'htmlContent' => $htmlBody,
    'tags' => ['openfood', $type],
]);
if (empty($mailRes['sent'])) {
    sendJsonResponse(500, [
        'success' => false,
        'emailSent' => false,
        'provider' => $mailRes['provider'] ?? 'unknown',
        'error' => (string) ($mailRes['error'] ?? "L'envoi automatique de l'e-mail a échoué."),
    ]);
}

brevoUpsertSingleContact(
    'customers',
    $recipientEmail,
    $customerName,
    $customerPhone,
    [
        'OPENFOOD_ROLE' => 'customer',
        'USER_TYPE' => 'client',
        'OPENFOOD_UID' => $orderUserId,
        'DERNIERE_COMMANDE' => gmdate('Y-m-d', $createdTs),
        'LAST_ORDER_DATE' => gmdate('Y-m-d', $createdTs),
    ]
);

$nowIso = gmdate('Y-m-d\TH:i:s\Z');

// Real-time behavioral events via Brevo /v3/events (only on first send to avoid duplicates)
if ($type === 'order_created' && $confirmationSentAt === '') {
    $eventItems = [];
    foreach (array_slice($parsedItems, 0, 20) as $piRow) {
        $eventItems[] = [
            'name' => $piRow['name'],
            'qty' => (int) $piRow['qty'],
            'line_ttc' => round((float) $piRow['lineTTC'], 2),
        ];
    }
    brevoTrackEvent($recipientEmail, 'order_placed', [
        'order_id' => $orderId,
        'short_order_id' => $shortId,
        'total' => $totalAmount,
        'restaurant_id' => $orderRestaurantId,
        'restaurant_name' => $restaurantName,
        'is_click_and_collect' => $isClickAndCollect,
        'items_count' => count($parsedItems),
        'items' => $eventItems,
        'timestamp' => $createdAtIso !== '' ? $createdAtIso : $nowIso,
    ]);
    if ($promoCodeId !== '' || $discountAmount > 0) {
        brevoTrackEvent($recipientEmail, 'promo_used', [
            'promo_code' => $promoCodeId !== '' ? $promoCodeId : 'REMISE',
            'discount_amount' => $discountAmount,
            'order_id' => $orderId,
            'total_after_discount' => $totalAmount,
            'restaurant_name' => $restaurantName,
        ]);
    }
} elseif ($type === 'order_delivered' && $invoiceSentAt === '') {
    $deliveredTs = $deliveredAtIso !== '' ? (strtotime($deliveredAtIso) ?: time()) : time();
    $deliveryDurationMin = max(0, (int) round(($deliveredTs - $createdTs) / 60));
    $completedProps = [
        'order_id' => $orderId,
        'short_order_id' => $shortId,
        'invoice_number' => $invoiceNumber,
        'total' => $totalAmount,
        'points_earned' => (int) floor($totalAmount),
        'restaurant_id' => $orderRestaurantId,
        'restaurant_name' => $restaurantName,
        'driver_name' => $driverName,
        'delivery_duration' => $deliveryDurationMin,
        'timestamp' => $deliveredAtIso !== '' ? $deliveredAtIso : $nowIso,
    ];
    $existingRating = fsNum($f, 'clientRating');
    if ($existingRating !== null && $existingRating >= 1 && $existingRating <= 5) {
        $completedProps['client_rating'] = (int) $existingRating;
    }
    brevoTrackEvent($recipientEmail, 'order_completed', $completedProps);
}

$patchFields = [
    'customerEmail' => ['stringValue' => $recipientEmail],
];
$mask = ['customerEmail'];

if ($type === 'order_delivered') {
    $patchFields['invoiceEmailSentAt'] = ['timestampValue' => $nowIso];
    $patchFields['invoiceNumber'] = ['stringValue' => $invoiceNumber];
    $mask[] = 'invoiceEmailSentAt';
    $mask[] = 'invoiceNumber';
} else {
    $patchFields['confirmationEmailSentAt'] = ['timestampValue' => $nowIso];
    $mask[] = 'confirmationEmailSentAt';
}

firestorePatchFields($firebaseProjectId, 'orders', $orderId, $adminToken, $patchFields, $mask);

if ($type === 'order_delivered' && $orderStatus === 3) {
    try {
        referralEvaluateOrderQualification($firebaseProjectId, $orderId, $adminToken, $f);
    } catch (Throwable $e) {
        error_log('Referral evaluation warning (email): ' . $e->getMessage());
    }
}

sendJsonResponse(200, [
    'success' => true,
    'emailSent' => true,
    'provider' => (string) ($mailRes['provider'] ?? 'ovh'),
    'type' => $type,
    'to' => $recipientEmail,
    'orderId' => $orderId,
    'invoiceNumber' => $invoiceNumber,
]);
