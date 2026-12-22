<?php
/**
 * OpenFood - Transferts Stripe Connect J+5 vers les restaurants (Separate Charges and Transfers).
 * Peut etre appele par l'Admin en HTTP POST ou par cron_restaurant_transfers.php en CLI.
 */

if (!defined('OPENFOOD_RESTAURANT_TRANSFER_DELAY_DAYS')) {
    define('OPENFOOD_RESTAURANT_TRANSFER_DELAY_DAYS', 5);
}
if (!defined('OPENFOOD_TRANSFERS_REPORT_EMAIL')) {
    define('OPENFOOD_TRANSFERS_REPORT_EMAIL', 'martot.evans@gmail.com');
}

require_once __DIR__ . '/_stripe_helpers.php';
require_once __DIR__ . '/_brevo_helpers.php';

function formatTransfersShortOrderId(string $orderId): string {
    $cleanAlnum = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $orderId));
    if (strlen($cleanAlnum) >= 8) {
        return substr($cleanAlnum, 0, 8);
    }
    return strtoupper($orderId);
}

function sendRestaurantTransfersReportEmail(
    string $recipientEmail,
    array $batchResult,
    array $meta = []
): bool {
    $cleanEmail = trim(str_replace(["\r", "\n"], '', $recipientEmail));
    if ($cleanEmail === '' || !filter_var($cleanEmail, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $payload = is_array($batchResult['payload'] ?? null) ? $batchResult['payload'] : [];
    $success = !empty($payload['success']);
    $delayDays = (int) ($payload['delayDays'] ?? OPENFOOD_RESTAURANT_TRANSFER_DELAY_DAYS);
    $scanned = (int) ($payload['scannedDelivered'] ?? 0);
    $eligible = (int) ($payload['eligibleCount'] ?? 0);
    $transferred = (int) ($payload['transferredCount'] ?? 0);
    $escrowed = (int) ($payload['escrowedCount'] ?? 0);
    $notDue = (int) ($payload['skippedNotDueCount'] ?? 0);
    $legacy = (int) ($payload['skippedLegacyCount'] ?? 0);
    $noAccount = (int) ($payload['skippedNoAccountCount'] ?? 0);
    $onHold = (int) ($payload['skippedHoldCount'] ?? 0);
    $blocked = (int) ($payload['blockedCount'] ?? 0);
    $failed = (int) ($payload['failedCount'] ?? 0);
    $totalEur = number_format((float) ($payload['totalTransferredEur'] ?? 0.0), 2, ',', ' ');
    $totalEscrowedEur = number_format((float) ($payload['totalEscrowedEur'] ?? 0.0), 2, ',', ' ');
    $results = is_array($payload['results'] ?? null) ? $payload['results'] : [];
    $fatalError = trim((string) ($payload['error'] ?? ''));

    try {
        $tz = new DateTimeZone('America/Martinique');
    } catch (Throwable $e) {
        $tz = new DateTimeZone('UTC');
    }
    $nowDt = new DateTimeImmutable('now', $tz);
    $dateTitle = $nowDt->format('d/m/Y');
    $dateTimeFull = $nowDt->format('d/m/Y à H:i:s');

    $hasAlert = (!$success || $failed > 0 || $fatalError !== '');
    $subjectPrefix = $hasAlert ? '[ALERTE] ' : '';
    $subject = "{$subjectPrefix}OpenFood — Récapitulatif virements Stripe J+{$delayDays} ({$dateTitle}) : {$transferred} viré(s), {$totalEur} €";

    $statusLabels = [
        'transferred' => ['Virement IBAN effectué', '#166534', '#DCFCE7'],
        'escrowed_waiting_j5' => ['Isolé en séquestre (< J+5)', '#0369A1', '#E0F2FE'],
        'awaiting_stripe_settlement' => ['En attente dispo Stripe', '#92400E', '#FEF3C7'],
        'pending_kyc_iban' => ['KYC / IBAN incomplet', '#9A3412', '#FFEDD5'],
        'reversed' => ['Repris (annulé)', '#64748B', '#F1F5F9'],
        'not_due_yet' => ['En attente (< J+5)', '#475569', '#F1F5F9'],
        'on_hold' => ['Gelé (litige)', '#9A3412', '#FFEDD5'],
        'pending_account' => ['Compte Stripe manquant', '#991B1B', '#FEE2E2'],
        'failed' => ['Échec virement Stripe', '#991B1B', '#FEE2E2'],
        'blocked_refund_or_dispute' => ['Bloqué (remboursement/litige)', '#991B1B', '#FEE2E2'],
        'payment_not_succeeded' => ['Paiement non capturé', '#92400E', '#FEF3C7'],
        'legacy_destination_charge' => ['Ancien paiement direct (déjà réglé)', '#475569', '#F1F5F9'],
        'eligible_preview' => ['Éligible (aperçu)', '#0369A1', '#E0F2FE'],
    ];

    $rowsHtml = '';
    if (empty($results)) {
        $rowsHtml = '<tr><td colspan="5" style="padding:16px;text-align:center;color:#64748B;font-size:13px;border-bottom:1px solid #E2E8F0;">Aucune opération de virement J+5 à traiter lors de ce passage.</td></tr>';
    } else {
        foreach ($results as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $orderId = (string) ($entry['orderId'] ?? '');
            $shortId = htmlspecialchars(formatTransfersShortOrderId($orderId), ENT_QUOTES, 'UTF-8');
            $restoName = htmlspecialchars((string) ($entry['restaurantName'] ?? ($entry['restaurantId'] ?? '—')), ENT_QUOTES, 'UTF-8');
            $stKey = (string) ($entry['status'] ?? '');
            $stMeta = $statusLabels[$stKey] ?? [($stKey !== '' ? $stKey : 'Inconnu'), '#334155', '#F1F5F9'];
            $stText = htmlspecialchars($stMeta[0], ENT_QUOTES, 'UTF-8');
            $stColor = $stMeta[1];
            $stBg = $stMeta[2];

            $amtVal = isset($entry['amountEur']) ? (number_format((float) $entry['amountEur'], 2, ',', ' ') . ' €') : '—';
            $amtSafe = htmlspecialchars($amtVal, ENT_QUOTES, 'UTF-8');

            $detailParts = [];
            if (!empty($entry['payoutId'])) {
                $detailParts[] = 'Payout: ' . (string) $entry['payoutId'];
            }
            if (!empty($entry['transferId'])) {
                $detailParts[] = 'Transfer: ' . (string) $entry['transferId'];
            }
            if (!empty($entry['destination'])) {
                $detailParts[] = 'Compte: ' . (string) $entry['destination'];
            }
            if (!empty($entry['eligibleAt'])) {
                try {
                    $elDt = (new DateTimeImmutable((string) $entry['eligibleAt']))->setTimezone($tz);
                    $detailParts[] = 'Éligible le ' . $elDt->format('d/m/Y à H:i');
                } catch (Throwable $e) {
                    $detailParts[] = 'Éligible le ' . (string) $entry['eligibleAt'];
                }
            }
            if (!empty($entry['reason'])) {
                $detailParts[] = 'Motif: ' . (string) $entry['reason'];
            }
            if (!empty($entry['stripeStatus'])) {
                $detailParts[] = 'Statut Stripe: ' . (string) $entry['stripeStatus'];
            }
            if (!empty($entry['error'])) {
                $detailParts[] = 'Erreur: ' . (string) $entry['error'];
            }
            $detailSafe = htmlspecialchars(!empty($detailParts) ? implode(' • ', $detailParts) : '—', ENT_QUOTES, 'UTF-8');

            $rowsHtml .= '<tr>'
                . '<td style="padding:10px 8px;border-bottom:1px solid #E2E8F0;font-size:12.5px;font-weight:700;color:#0F172A;">#' . $shortId . '</td>'
                . '<td style="padding:10px 8px;border-bottom:1px solid #E2E8F0;font-size:12.5px;color:#334155;">' . $restoName . '</td>'
                . '<td style="padding:10px 8px;border-bottom:1px solid #E2E8F0;font-size:12px;"><span style="display:inline-block;padding:3px 8px;border-radius:999px;background-color:' . $stBg . ';color:' . $stColor . ';font-weight:700;">' . $stText . '</span></td>'
                . '<td style="padding:10px 8px;border-bottom:1px solid #E2E8F0;font-size:12.5px;font-weight:700;color:#0F172A;text-align:right;white-space:nowrap;">' . $amtSafe . '</td>'
                . '<td style="padding:10px 8px;border-bottom:1px solid #E2E8F0;font-size:11.5px;color:#475569;">' . $detailSafe . '</td>'
                . '</tr>';
        }
    }

    $fatalBannerHtml = '';
    if ($fatalError !== '') {
        $fatalBannerHtml = '<div style="margin:0 0 16px;padding:12px 14px;border-radius:10px;background-color:#FEE2E2;border:1px solid #FCA5A5;color:#991B1B;font-size:13px;">'
            . '<strong>Erreur générale :</strong> ' . htmlspecialchars($fatalError, ENT_QUOTES, 'UTF-8')
            . '</div>';
    }

    $triggeredBy = htmlspecialchars((string) ($meta['triggeredBy'] ?? 'ovh_cron'), ENT_QUOTES, 'UTF-8');
    $phpSapi = htmlspecialchars((string) ($meta['phpSapi'] ?? PHP_SAPI), ENT_QUOTES, 'UTF-8');
    $phpVer = htmlspecialchars(PHP_VERSION, ENT_QUOTES, 'UTF-8');
    $totalSafe = htmlspecialchars($totalEur, ENT_QUOTES, 'UTF-8');
    $totalEscrowedSafe = htmlspecialchars($totalEscrowedEur, ENT_QUOTES, 'UTF-8');
    $headerBg = $hasAlert ? '#B45309' : '#1E8B3A';

    $htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="fr">
<head><meta charset="UTF-8"><title>Récapitulatif virements J+{$delayDays}</title></head>
<body style="margin:0;padding:0;background-color:#F1F5F9;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#0F172A;">
  <table width="100%" border="0" cellspacing="0" cellpadding="0" style="background-color:#F1F5F9;padding:28px 12px;">
    <tr>
      <td align="center">
        <table width="680" border="0" cellspacing="0" cellpadding="0" style="max-width:680px;width:100%;background-color:#FFFFFF;border-radius:14px;overflow:hidden;border:1px solid #E2E8F0;">
          <tr>
            <td style="background-color:{$headerBg};padding:22px 24px;">
              <div style="font-size:12px;letter-spacing:1px;text-transform:uppercase;color:#DCFCE7;font-weight:700;">OpenFood — Exécution automatique Stripe Connect</div>
              <h1 style="margin:6px 0 0;font-size:20px;color:#FFFFFF;font-weight:800;">Récapitulatif des règlements J+{$delayDays}</h1>
              <div style="margin-top:4px;font-size:13px;color:#F0FDF4;">Exécuté le {$dateTimeFull} (heure Martinique)</div>
            </td>
          </tr>
          <tr>
            <td style="padding:22px 24px;">
              {$fatalBannerHtml}
              <table width="100%" border="0" cellspacing="0" cellpadding="0" style="margin-bottom:18px;border-collapse:collapse;">
                <tr>
                  <td style="padding:10px 12px;background-color:#F8FAFC;border:1px solid #E2E8F0;font-size:13px;">
                    <strong>Virements effectués :</strong> {$transferred} ({$totalSafe} €)
                  </td>
                  <td style="padding:10px 12px;background-color:#F8FAFC;border:1px solid #E2E8F0;font-size:13px;">
                    <strong>Éligibles J+{$delayDays} :</strong> {$eligible} / {$scanned} livrées
                  </td>
                </tr>
                <tr>
                  <td style="padding:10px 12px;background-color:#F8FAFC;border:1px solid #E2E8F0;font-size:12.5px;color:#475569;">
                    Séquestre J+0 : {$escrowed} ({$totalEscrowedSafe} €) • En attente &lt; J+{$delayDays} : {$notDue} • Gelées : {$onHold}
                  </td>
                  <td style="padding:10px 12px;background-color:#F8FAFC;border:1px solid #E2E8F0;font-size:12.5px;color:#475569;">
                    Compte manquant : {$noAccount} • Bloquées : {$blocked} • Anciens : {$legacy} • <strong style="color:#991B1B;">Échecs : {$failed}</strong>
                  </td>
                </tr>
              </table>

              <h2 style="margin:0 0 10px;font-size:15px;color:#0F172A;">Détail des opérations</h2>
              <table width="100%" border="0" cellspacing="0" cellpadding="0" style="border-collapse:collapse;border:1px solid #E2E8F0;">
                <thead>
                  <tr style="background-color:#F8FAFC;">
                    <th align="left" style="padding:9px 8px;font-size:11.5px;color:#475569;border-bottom:1px solid #E2E8F0;">Commande</th>
                    <th align="left" style="padding:9px 8px;font-size:11.5px;color:#475569;border-bottom:1px solid #E2E8F0;">Restaurant</th>
                    <th align="left" style="padding:9px 8px;font-size:11.5px;color:#475569;border-bottom:1px solid #E2E8F0;">Statut</th>
                    <th align="right" style="padding:9px 8px;font-size:11.5px;color:#475569;border-bottom:1px solid #E2E8F0;">Montant</th>
                    <th align="left" style="padding:9px 8px;font-size:11.5px;color:#475569;border-bottom:1px solid #E2E8F0;">Détails</th>
                  </tr>
                </thead>
                <tbody>
                  {$rowsHtml}
                </tbody>
              </table>
            </td>
          </tr>
          <tr>
            <td style="background-color:#F8FAFC;border-top:1px solid #E2E8F0;padding:14px 24px;font-size:11.5px;color:#64748B;text-align:center;">
              Déclencheur : {$triggeredBy} • PHP {$phpVer} ({$phpSapi}) • Portail Admin : https://openfood.fr/admin/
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
        'toEmail' => $cleanEmail,
        'toName' => 'Administration OpenFood',
        'subject' => $subject,
        'htmlContent' => $htmlBody,
        'tags' => ['openfood', 'j5_transfers_report'],
    ]);
    return !empty($mailRes['sent']);
}

function executeRestaurantTransfersBatch(
    string $stripeSecretKey,
    string $firebaseProjectId,
    array $firebaseServiceAccount,
    array $options = []
): array {
    $previewOnly = !empty($options['previewOnly']);
    $singleOrderId = isset($options['orderId']) ? trim((string) $options['orderId']) : '';
    $bypassDelay = !empty($options['bypassDelay']);
    $triggeredBy = trim((string) ($options['triggeredBy'] ?? 'cron'));
    $phpSapi = trim((string) ($options['phpSapi'] ?? PHP_SAPI));
    $sendReportEmail = !empty($options['sendReportEmail']);
    $reportEmail = trim((string) ($options['reportEmail'] ?? OPENFOOD_TRANSFERS_REPORT_EMAIL));
    $delaySeconds = OPENFOOD_RESTAURANT_TRANSFER_DELAY_DAYS * 86400;

    $adminTokenResp = getFirebaseAdminAccessToken($firebaseServiceAccount);
    if (!$adminTokenResp['ok']) {
        $errRes = ['httpCode' => 500, 'payload' => ['success' => false, 'error' => $adminTokenResp['error']]];
        if ($sendReportEmail && $reportEmail !== '') {
            $errRes['payload']['reportEmailSent'] = sendRestaurantTransfersReportEmail(
                $reportEmail,
                $errRes,
                ['triggeredBy' => $triggeredBy, 'phpSapi' => $phpSapi]
            );
        }
        return $errRes;
    }
    $adminToken = (string) $adminTokenResp['accessToken'];

    $docs = [];
    if ($singleOrderId !== '') {
        if (!preg_match('/^[A-Za-z0-9_-]{4,128}$/', $singleOrderId)) {
            return ['httpCode' => 400, 'payload' => ['success' => false, 'error' => 'orderId invalide.']];
        }
        $singleResp = firestoreGetDocument($firebaseProjectId, 'orders', $singleOrderId, $adminToken);
        if ($singleResp['httpCode'] === 404 || !is_array($singleResp['data']['fields'] ?? null)) {
            return ['httpCode' => 404, 'payload' => ['success' => false, 'error' => 'Commande introuvable.']];
        }
        $docs[] = ['id' => $singleOrderId, 'fields' => $singleResp['data']['fields']];
    } else {
        $queryResp = firestoreRunQuery(
            $firebaseProjectId,
            [
                'from' => [['collectionId' => 'orders']],
                'where' => [
                    'fieldFilter' => [
                        'field' => ['fieldPath' => 'status'],
                        'op' => 'EQUAL',
                        'value' => ['integerValue' => '3'],
                    ],
                ],
                'limit' => 1000,
            ],
            $adminToken
        );
        if ($queryResp['httpCode'] !== 200 || !is_array($queryResp['data'])) {
            return ['httpCode' => 500, 'payload' => ['success' => false, 'error' => 'Erreur lecture Firestore commandes livrées.']];
        }
        foreach ($queryResp['data'] as $row) {
            if (!is_array($row['document'] ?? null) || !is_array($row['document']['fields'] ?? null)) {
                continue;
            }
            $nameParts = explode('/', (string) ($row['document']['name'] ?? ''));
            $oid = end($nameParts);
            if ($oid !== false && $oid !== '') {
                $docs[] = ['id' => (string) $oid, 'fields' => $row['document']['fields']];
            }
        }
    }

    $now = time();
    $restoCache = [];
    $promoCache = [];
    $manualScheduleCache = [];
    $accountPayoutsEnabledCache = [];
    $accountBalanceCache = [];
    $scannedDelivered = 0;
    $eligibleCount = 0;
    $transferredCount = 0;
    $escrowedCount = 0;
    $skippedNotDueCount = 0;
    $skippedLegacyCount = 0;
    $skippedNoAccountCount = 0;
    $skippedHoldCount = 0;
    $blockedCount = 0;
    $failedCount = 0;
    $totalTransferredCents = 0;
    $totalEscrowedCents = 0;
    $results = [];

    foreach ($docs as $entry) {
        $orderId = $entry['id'];
        $f = $entry['fields'];
        $status = (int) (fsNum($f, 'status') ?? 0);
        if ($status !== 3) {
            continue;
        }
        $scannedDelivered++;

        if (fsBool($f, 'restaurantPaid')) {
            continue;
        }

        if (fsBool($f, 'payoutHold')) {
            $skippedHoldCount++;
            $holdRestoName = trim(fsStr($f, 'restaurantName')) ?: trim(fsStr($f, 'restaurantId'));
            $results[] = [
                'orderId' => $orderId,
                'restaurantName' => $holdRestoName,
                'status' => 'on_hold',
                'reason' => trim(fsStr($f, 'payoutHoldReason')),
            ];
            continue;
        }

        $piId = trim(fsStr($f, 'stripePaymentIntentId'));
        if ($piId === '' || !preg_match('/^pi_[A-Za-z0-9]+$/', $piId)) {
            continue;
        }

        $deliveredIso = fsTimestamp($f, 'deliveredAt');
        $createdIso = fsTimestamp($f, 'createdAt');
        $deliveredTs = $deliveredIso !== '' ? strtotime($deliveredIso) : ($createdIso !== '' ? strtotime($createdIso) : false);
        if ($deliveredTs === false) {
            $deliveredTs = $now;
        }
        $eligibleAtTs = $deliveredTs + $delaySeconds;

        $restoId = trim(fsStr($f, 'restaurantId'));
        if ($restoId !== '' && !isset($restoCache[$restoId])) {
            $rDoc = firestoreGetDocument($firebaseProjectId, 'restaurants', $restoId, $adminToken);
            $restoCache[$restoId] = ($rDoc['httpCode'] === 200 && is_array($rDoc['data']['fields'] ?? null))
                ? $rDoc['data']['fields']
                : [];
        }
        $restoFields = $restoId !== '' ? ($restoCache[$restoId] ?? []) : [];
        $restoName = trim(fsStr($restoFields, 'name'));
        if ($restoName === '') {
            $restoName = trim(fsStr($f, 'restaurantName')) ?: $restoId;
        }

        $promoId = trim(fsStr($f, 'promoCodeId'));
        if ($promoId !== '' && !isset($promoCache[$promoId])) {
            $pDoc = firestoreGetDocument($firebaseProjectId, 'promo_codes', $promoId, $adminToken);
            $promoCache[$promoId] = ($pDoc['httpCode'] === 200 && is_array($pDoc['data']['fields'] ?? null))
                ? $pDoc['data']['fields']
                : [];
        }
        $promoFields = $promoId !== '' ? ($promoCache[$promoId] ?? []) : [];

        $split = computeAuthoritativeOrderSplit($f, $restoFields, $promoFields);
        if ($split['restaurantCents'] <= 0) {
            continue;
        }

        $existingTransferId = trim(fsStr($f, 'restaurantStripeTransferId'));
        $restoStripeId = trim(fsStr($restoFields, 'stripeAccountId'));
        $isDueForPayout = ($bypassDelay || $now >= $eligibleAtTs);

        // Preview mode avoids all Stripe mutations
        if ($previewOnly) {
            if (!$isDueForPayout) {
                $skippedNotDueCount++;
                $results[] = [
                    'orderId' => $orderId,
                    'restaurantName' => $restoName,
                    'status' => ($existingTransferId !== '') ? 'escrowed_waiting_j5' : 'not_due_yet',
                    'transferId' => $existingTransferId !== '' ? $existingTransferId : null,
                    'destination' => $restoStripeId !== '' ? $restoStripeId : null,
                    'amountEur' => $split['restaurantEur'],
                    'eligibleAt' => gmdate('Y-m-d\TH:i:s\Z', $eligibleAtTs),
                ];
                continue;
            }
            $eligibleCount++;
            if ($existingTransferId === '' && !preg_match('/^acct_[A-Za-z0-9]+$/', $restoStripeId)) {
                $skippedNoAccountCount++;
                $results[] = [
                    'orderId' => $orderId,
                    'restaurantName' => $restoName,
                    'status' => 'pending_account',
                    'amountEur' => $split['restaurantEur'],
                ];
                continue;
            }
            $results[] = [
                'orderId' => $orderId,
                'restaurantId' => $restoId,
                'restaurantName' => $restoName,
                'transferId' => $existingTransferId !== '' ? $existingTransferId : null,
                'destination' => $restoStripeId !== '' ? $restoStripeId : null,
                'status' => 'eligible_preview',
                'amountEur' => $split['restaurantEur'],
                'foodAmountEur' => $split['foodAmountEur'],
                'eligibleAt' => gmdate('Y-m-d\TH:i:s\Z', $eligibleAtTs),
            ];
            continue;
        }

        // Phase A: Catch-up J+0 escrow transfer into the restaurant's manual-payout Express account (even if < J+5)
        if ($existingTransferId === '') {
            if (!preg_match('/^acct_[A-Za-z0-9]+$/', $restoStripeId)) {
                if ($isDueForPayout) {
                    $eligibleCount++;
                }
                $skippedNoAccountCount++;
                firestorePatchFields(
                    $firebaseProjectId,
                    'orders',
                    $orderId,
                    $adminToken,
                    [
                        'restaurantAmount' => ['doubleValue' => floatval($split['restaurantEur'])],
                        'restaurantTransferStatus' => ['stringValue' => 'pending_account'],
                    ],
                    ['restaurantAmount', 'restaurantTransferStatus']
                );
                $results[] = [
                    'orderId' => $orderId,
                    'restaurantName' => $restoName,
                    'status' => 'pending_account',
                    'amountEur' => $split['restaurantEur'],
                ];
                continue;
            }

            $piInfo = stripeGetPaymentIntentChargeInfo($piId, $stripeSecretKey);
            if (!$piInfo['ok']) {
                $failedCount++;
                $results[] = [
                    'orderId' => $orderId,
                    'restaurantName' => $restoName,
                    'amountEur' => $split['restaurantEur'],
                    'status' => 'failed',
                    'error' => $piInfo['error'],
                ];
                continue;
            }

            if (empty($piInfo['hasLegacyTransferData']) && !isset($manualScheduleCache[$restoStripeId])) {
                $manualScheduleCache[$restoStripeId] = ensureRestaurantManualPayoutSchedule($restoStripeId, $stripeSecretKey);
            }
            if (empty($piInfo['hasLegacyTransferData']) && empty($manualScheduleCache[$restoStripeId]['ok'])) {
                $failedCount++;
                $attemptIso = gmdate('Y-m-d\TH:i:s\Z');
                $errMsg = 'Mode manuel non activé sur le compte restaurant : ' . (string) ($manualScheduleCache[$restoStripeId]['error'] ?? 'erreur inconnue');
                firestorePatchFields(
                    $firebaseProjectId,
                    'orders',
                    $orderId,
                    $adminToken,
                    [
                        'restaurantAmount' => ['doubleValue' => floatval($split['restaurantEur'])],
                        'restaurantTransferStatus' => ['stringValue' => 'failed'],
                        'restaurantTransferError' => ['stringValue' => mb_substr($errMsg, 0, 500)],
                        'restaurantTransferLastAttemptAt' => ['timestampValue' => $attemptIso],
                    ],
                    ['restaurantAmount', 'restaurantTransferStatus', 'restaurantTransferError', 'restaurantTransferLastAttemptAt']
                );
                $results[] = [
                    'orderId' => $orderId,
                    'restaurantName' => $restoName,
                    'amountEur' => $split['restaurantEur'],
                    'status' => 'failed',
                    'error' => $errMsg,
                ];
                continue;
            }

            $escrowRes = executeRestaurantEscrowTransferForOrder(
                $orderId,
                $f,
                $restoFields,
                $promoFields,
                $piInfo,
                $stripeSecretKey,
                $firebaseProjectId,
                $adminToken,
                $triggeredBy,
                true
            );

            if (!empty($escrowRes['transferred']) && !empty($escrowRes['transferId'])) {
                $existingTransferId = (string) $escrowRes['transferId'];
                $escrowedCount++;
                $totalEscrowedCents += (int) ($escrowRes['amountCents'] ?? $split['restaurantCents']);
                unset($accountBalanceCache[$restoStripeId]);
            } else {
                $escStatus = (string) ($escrowRes['status'] ?? 'failed');
                if ($escStatus === 'legacy_destination_charge') {
                    $skippedLegacyCount++;
                } elseif ($escStatus === 'blocked_refund_or_dispute' || $escStatus === 'payment_not_succeeded') {
                    $blockedCount++;
                } elseif ($escStatus === 'pending_account') {
                    $skippedNoAccountCount++;
                } else {
                    $failedCount++;
                }
                $entryOut = [
                    'orderId' => $orderId,
                    'restaurantName' => $restoName,
                    'status' => $escStatus,
                    'amountEur' => $escrowRes['amountEur'] ?? $split['restaurantEur'],
                ];
                if (!empty($escrowRes['stripeStatus'])) {
                    $entryOut['stripeStatus'] = $escrowRes['stripeStatus'];
                }
                if (!empty($escrowRes['error'])) {
                    $entryOut['error'] = $escrowRes['error'];
                }
                $results[] = $entryOut;
                continue;
            }
        }

        // Wait until J+5 before releasing escrowed funds to the restaurant's bank account (IBAN)
        if (!$isDueForPayout) {
            $skippedNotDueCount++;
            $results[] = [
                'orderId' => $orderId,
                'restaurantName' => $restoName,
                'status' => 'escrowed_waiting_j5',
                'transferId' => $existingTransferId,
                'destination' => $restoStripeId !== '' ? $restoStripeId : null,
                'amountEur' => $split['restaurantEur'],
                'eligibleAt' => gmdate('Y-m-d\TH:i:s\Z', $eligibleAtTs),
            ];
            continue;
        }

        // Phase B: J+5 IBAN Payout Release from the restaurant's manual-payout Express account
        $eligibleCount++;

        $trResp = stripeGet('https://api.stripe.com/v1/transfers/' . rawurlencode($existingTransferId), $stripeSecretKey);
        if ($trResp['error'] !== null || $trResp['httpCode'] < 200 || $trResp['httpCode'] >= 300 || !is_array($trResp['data'])) {
            $failedCount++;
            $errMsg = 'Lecture transfert impossible : ' . (string) ($trResp['data']['error']['message'] ?? ($trResp['error'] ?? ('HTTP ' . $trResp['httpCode'])));
            $results[] = [
                'orderId' => $orderId,
                'restaurantName' => $restoName,
                'transferId' => $existingTransferId,
                'amountEur' => $split['restaurantEur'],
                'status' => 'failed',
                'error' => $errMsg,
            ];
            continue;
        }

        $trData = $trResp['data'];
        $trAmountCents = max(0, (int) ($trData['amount'] ?? 0));
        $trReversedCents = max(0, (int) ($trData['amount_reversed'] ?? 0));
        $netOrderCents = max(0, $trAmountCents - $trReversedCents);
        if (!preg_match('/^acct_[A-Za-z0-9]+$/', $restoStripeId) && !empty($trData['destination'])) {
            $restoStripeId = (string) $trData['destination'];
        }

        if ($netOrderCents <= 0) {
            firestorePatchFields(
                $firebaseProjectId,
                'orders',
                $orderId,
                $adminToken,
                [
                    'restaurantPaid' => ['booleanValue' => true],
                    'restaurantReversedAmount' => ['doubleValue' => round($trReversedCents / 100.0, 2)],
                    'restaurantTransferStatus' => ['stringValue' => 'reversed'],
                    'restaurantTransferError' => ['stringValue' => ''],
                ],
                ['restaurantPaid', 'restaurantReversedAmount', 'restaurantTransferStatus', 'restaurantTransferError']
            );
            $results[] = [
                'orderId' => $orderId,
                'restaurantName' => $restoName,
                'transferId' => $existingTransferId,
                'destination' => $restoStripeId,
                'status' => 'reversed',
                'amountEur' => 0.0,
            ];
            continue;
        }

        $netOrderEur = round($netOrderCents / 100.0, 2);

        if (!preg_match('/^acct_[A-Za-z0-9]+$/', $restoStripeId)) {
            $skippedNoAccountCount++;
            $results[] = [
                'orderId' => $orderId,
                'restaurantName' => $restoName,
                'transferId' => $existingTransferId,
                'status' => 'pending_account',
                'amountEur' => $netOrderEur,
            ];
            continue;
        }

        if (!isset($accountPayoutsEnabledCache[$restoStripeId])) {
            $acctResp = stripeGet('https://api.stripe.com/v1/accounts/' . rawurlencode($restoStripeId), $stripeSecretKey);
            if ($acctResp['error'] !== null || $acctResp['httpCode'] < 200 || $acctResp['httpCode'] >= 300 || !is_array($acctResp['data'])) {
                $accountPayoutsEnabledCache[$restoStripeId] = [
                    'ok' => false,
                    'error' => (string) ($acctResp['data']['error']['message'] ?? ($acctResp['error'] ?? ('HTTP ' . $acctResp['httpCode']))),
                ];
            } else {
                $accountPayoutsEnabledCache[$restoStripeId] = [
                    'ok' => true,
                    'payoutsEnabled' => ($acctResp['data']['payouts_enabled'] ?? false) === true,
                ];
            }
        }
        $acctCheck = $accountPayoutsEnabledCache[$restoStripeId];
        if (empty($acctCheck['ok'])) {
            $failedCount++;
            $results[] = [
                'orderId' => $orderId,
                'restaurantName' => $restoName,
                'transferId' => $existingTransferId,
                'destination' => $restoStripeId,
                'amountEur' => $netOrderEur,
                'status' => 'failed',
                'error' => 'Lecture compte Express impossible : ' . (string) ($acctCheck['error'] ?? ''),
            ];
            continue;
        }
        if (empty($acctCheck['payoutsEnabled'])) {
            firestorePatchFields(
                $firebaseProjectId,
                'orders',
                $orderId,
                $adminToken,
                [
                    'restaurantTransferStatus' => ['stringValue' => 'pending_kyc_iban'],
                    'restaurantTransferError' => ['stringValue' => 'KYC ou IBAN restaurant non encore validé sur Stripe.'],
                ],
                ['restaurantTransferStatus', 'restaurantTransferError']
            );
            $results[] = [
                'orderId' => $orderId,
                'restaurantName' => $restoName,
                'transferId' => $existingTransferId,
                'destination' => $restoStripeId,
                'status' => 'pending_kyc_iban',
                'amountEur' => $netOrderEur,
                'reason' => 'payouts_enabled = false',
            ];
            continue;
        }

        if (!isset($manualScheduleCache[$restoStripeId])) {
            $manualScheduleCache[$restoStripeId] = ensureRestaurantManualPayoutSchedule($restoStripeId, $stripeSecretKey);
        }

        if (!isset($accountBalanceCache[$restoStripeId])) {
            $accountBalanceCache[$restoStripeId] = getConnectedAccountAvailableEurCents($restoStripeId, $stripeSecretKey);
        }
        $bal = $accountBalanceCache[$restoStripeId];
        if (empty($bal['ok'])) {
            $failedCount++;
            $results[] = [
                'orderId' => $orderId,
                'restaurantName' => $restoName,
                'transferId' => $existingTransferId,
                'destination' => $restoStripeId,
                'amountEur' => $netOrderEur,
                'status' => 'failed',
                'error' => 'Lecture solde compte restaurant impossible : ' . (string) ($bal['error'] ?? ''),
            ];
            continue;
        }

        if ((int) $bal['availableCents'] < $netOrderCents) {
            $availStr = number_format(((int) $bal['availableCents']) / 100.0, 2, ',', ' ');
            $pendStr = number_format(((int) $bal['pendingCents']) / 100.0, 2, ',', ' ');
            $reasonMsg = "Solde dispo {$availStr} € (en attente {$pendStr} €)";
            firestorePatchFields(
                $firebaseProjectId,
                'orders',
                $orderId,
                $adminToken,
                [
                    'restaurantTransferStatus' => ['stringValue' => 'awaiting_stripe_settlement'],
                    'restaurantTransferError' => ['stringValue' => mb_substr($reasonMsg, 0, 500)],
                ],
                ['restaurantTransferStatus', 'restaurantTransferError']
            );
            $results[] = [
                'orderId' => $orderId,
                'restaurantName' => $restoName,
                'transferId' => $existingTransferId,
                'destination' => $restoStripeId,
                'status' => 'awaiting_stripe_settlement',
                'amountEur' => $netOrderEur,
                'reason' => $reasonMsg,
            ];
            continue;
        }

        $shortId = formatTransfersShortOrderId($orderId);
        $payoutFields = [
            'amount' => $netOrderCents,
            'currency' => 'eur',
            'description' => 'OpenFood - Virement J+' . OPENFOOD_RESTAURANT_TRANSFER_DELAY_DAYS . ' commande #' . $shortId,
            'metadata[orderId]' => $orderId,
            'metadata[restaurantId]' => $restoId,
            'metadata[transferId]' => $existingTransferId,
            'metadata[payoutType]' => 'restaurant_j5_payout',
            'metadata[triggeredBy]' => $triggeredBy,
        ];
        $payoutIdempotencyKey = 'order_restaurant_payout_' . $orderId . '_' . $netOrderCents;

        $poResp = stripePost(
            'https://api.stripe.com/v1/payouts',
            $stripeSecretKey,
            $payoutFields,
            [
                'Stripe-Account: ' . $restoStripeId,
                'Idempotency-Key: ' . $payoutIdempotencyKey,
            ]
        );
        $poData = $poResp['data'] ?? [];
        if ($poResp['error'] !== null || $poResp['httpCode'] < 200 || $poResp['httpCode'] >= 300 || empty($poData['id'])) {
            $failedCount++;
            $attemptIso = gmdate('Y-m-d\TH:i:s\Z');
            $errMsg = (string) ($poData['error']['message'] ?? ($poResp['error'] ?? ('HTTP ' . $poResp['httpCode'])));
            firestorePatchFields(
                $firebaseProjectId,
                'orders',
                $orderId,
                $adminToken,
                [
                    'restaurantAmount' => ['doubleValue' => floatval($netOrderEur)],
                    'restaurantTransferStatus' => ['stringValue' => 'failed'],
                    'restaurantTransferError' => ['stringValue' => mb_substr($errMsg, 0, 500)],
                    'restaurantTransferLastAttemptAt' => ['timestampValue' => $attemptIso],
                ],
                ['restaurantAmount', 'restaurantTransferStatus', 'restaurantTransferError', 'restaurantTransferLastAttemptAt']
            );
            $results[] = [
                'orderId' => $orderId,
                'restaurantName' => $restoName,
                'transferId' => $existingTransferId,
                'destination' => $restoStripeId,
                'amountEur' => $netOrderEur,
                'status' => 'failed',
                'error' => $errMsg,
            ];
            continue;
        }

        $accountBalanceCache[$restoStripeId]['availableCents'] -= $netOrderCents;
        $payoutId = (string) $poData['id'];
        $paidAtIso = gmdate('Y-m-d\TH:i:s\Z');
        firestorePatchFields(
            $firebaseProjectId,
            'orders',
            $orderId,
            $adminToken,
            [
                'restaurantPaid' => ['booleanValue' => true],
                'restaurantPaidAt' => ['timestampValue' => $paidAtIso],
                'restaurantAmount' => ['doubleValue' => floatval($netOrderEur)],
                'platformShareAmount' => ['doubleValue' => floatval($split['platformGrossEur'])],
                'feeShareMode' => ['stringValue' => $split['feeShareMode']],
                'restaurantStripePayoutId' => ['stringValue' => $payoutId],
                'restaurantTransferStatus' => ['stringValue' => 'transferred'],
                'restaurantTransferError' => ['stringValue' => ''],
                'restaurantTransferLastAttemptAt' => ['timestampValue' => $paidAtIso],
                'stripeConnectMode' => ['stringValue' => 'separate_charges_and_transfers'],
            ],
            [
                'restaurantPaid',
                'restaurantPaidAt',
                'restaurantAmount',
                'platformShareAmount',
                'feeShareMode',
                'restaurantStripePayoutId',
                'restaurantTransferStatus',
                'restaurantTransferError',
                'restaurantTransferLastAttemptAt',
                'stripeConnectMode',
            ]
        );

        $transferredCount++;
        $totalTransferredCents += $netOrderCents;
        $results[] = [
            'orderId' => $orderId,
            'restaurantName' => $restoName,
            'status' => 'transferred',
            'transferId' => $existingTransferId,
            'payoutId' => $payoutId,
            'destination' => $restoStripeId,
            'amountEur' => $netOrderEur,
        ];
    }

    $payload = [
        'success' => true,
        'previewOnly' => $previewOnly,
        'delayDays' => OPENFOOD_RESTAURANT_TRANSFER_DELAY_DAYS,
        'scannedDelivered' => $scannedDelivered,
        'eligibleCount' => $eligibleCount,
        'transferredCount' => $transferredCount,
        'escrowedCount' => $escrowedCount,
        'skippedNotDueCount' => $skippedNotDueCount,
        'skippedLegacyCount' => $skippedLegacyCount,
        'skippedNoAccountCount' => $skippedNoAccountCount,
        'skippedHoldCount' => $skippedHoldCount,
        'blockedCount' => $blockedCount,
        'failedCount' => $failedCount,
        'totalTransferredEur' => round($totalTransferredCents / 100.0, 2),
        'totalEscrowedEur' => round($totalEscrowedCents / 100.0, 2),
        'results' => $results,
    ];

    $reportEmailSent = null;
    if ($sendReportEmail && !$previewOnly && $reportEmail !== '') {
        $reportEmailSent = sendRestaurantTransfersReportEmail(
            $reportEmail,
            ['httpCode' => 200, 'payload' => $payload],
            ['triggeredBy' => $triggeredBy, 'phpSapi' => $phpSapi]
        );
        $payload['reportEmailSent'] = $reportEmailSent;
    }

    if (!$previewOnly && $singleOrderId === '') {
        $firstError = '';
        foreach ($results as $r) {
            if (!empty($r['error'])) {
                $firstError = (string) $r['error'];
                break;
            }
        }
        $runAtIso = gmdate('Y-m-d\TH:i:s\Z');
        $cronPatch = [
            'lastRunAt' => ['timestampValue' => $runAtIso],
            'triggeredBy' => ['stringValue' => $triggeredBy],
            'phpSapi' => ['stringValue' => $phpSapi],
            'phpVersion' => ['stringValue' => PHP_VERSION],
            'scannedDelivered' => ['integerValue' => (string) $scannedDelivered],
            'eligibleCount' => ['integerValue' => (string) $eligibleCount],
            'transferredCount' => ['integerValue' => (string) $transferredCount],
            'escrowedCount' => ['integerValue' => (string) $escrowedCount],
            'failedCount' => ['integerValue' => (string) $failedCount],
            'lastError' => ['stringValue' => mb_substr($firstError, 0, 500)],
        ];
        $cronMask = [
            'lastRunAt',
            'triggeredBy',
            'phpSapi',
            'phpVersion',
            'scannedDelivered',
            'eligibleCount',
            'transferredCount',
            'escrowedCount',
            'failedCount',
            'lastError',
        ];
        if ($reportEmailSent !== null) {
            $cronPatch['reportEmailSent'] = ['booleanValue' => (bool) $reportEmailSent];
            $cronMask[] = 'reportEmailSent';
            if ($reportEmailSent) {
                $cronPatch['reportEmailSentAt'] = ['timestampValue' => $runAtIso];
                $cronMask[] = 'reportEmailSentAt';
            }
        }
        firestorePatchFields(
            $firebaseProjectId,
            'settings',
            'cron_restaurant_transfers',
            $adminToken,
            $cronPatch,
            $cronMask
        );
    }

    return [
        'httpCode' => 200,
        'payload' => $payload,
    ];
}

// Execute HTTP handler only when invoked directly via web request
if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    require_once __DIR__ . '/_stripe_config.php';

    sendCorsAndJsonHeaders();
    handlePreflight();

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
        sendJsonResponse(200, [
            'status' => 'online',
            'service' => 'OpenFood Restaurant J+5 Transfer API',
            'version' => '2.0',
            'delayDays' => OPENFOOD_RESTAURANT_TRANSFER_DELAY_DAYS,
            'connectMode' => 'separate_charges_and_transfers',
            'payoutArchitecture' => 'j0_escrow_j5_payout',
            'dailyEmailReport' => true,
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

    $auth = requireAdminAuth($firebaseWebApiKey, $firebaseProjectId);
    $input = readJsonOrPostInput();
    $action = trim((string) ($input['action'] ?? 'process_due'));

    $options = [
        'previewOnly' => ($action === 'preview'),
        'orderId' => ($action === 'transfer_single') ? trim((string) ($input['orderId'] ?? '')) : '',
        'bypassDelay' => !empty($input['bypassDelay']) && $input['bypassDelay'] !== 'false',
        'triggeredBy' => 'admin:' . $auth['uid'],
    ];

    $res = executeRestaurantTransfersBatch($stripeSecretKey, $firebaseProjectId, $firebaseServiceAccount, $options);
    sendJsonResponse($res['httpCode'], $res['payload']);
}
