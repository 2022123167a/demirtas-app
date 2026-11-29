<?php
/**
 * includes/finance.php — Kur, İskonto, KDV (Çoklu Oran), Yaşlandırma ve Stok Hesaplama Yardımcıları
 *
 * Demirtaş Yapı Market ERP — Modül 04 & 05
 * Tüm parasal hesaplamalar kuruş (2 ondalık) hassasiyetinde yapılır.
 */

declare(strict_types=1);

/**
 * Sipariş / Fatura kalemleri için satır iskontosu, fatura altı genel iskonto
 * ve karışık KDV oranlarını (%1, %10, %18, %20) kuruş hassasiyetiyle hesaplar.
 *
 * @param array<int, array{
 *     quantity: float|int|string,
 *     unit_price: float|int|string,
 *     discount_rate?: float|int|string,
 *     vat_rate?: int|string
 * }> $items
 * @param float $generalDiscountRate Fatura altı genel iskonto oranı (0-100)
 * @return array{
 *     subtotal: float,
 *     line_discount_total: float,
 *     general_discount_rate: float,
 *     general_discount_amount: float,
 *     net_total: float,
 *     vat_1_amount: float,
 *     vat_10_amount: float,
 *     vat_18_amount: float,
 *     vat_20_amount: float,
 *     vat_total: float,
 *     grand_total: float,
 *     lines: array<int, array<string, mixed>>
 * }
 */
function calculateDocumentTotals(array $items, float $generalDiscountRate = 0.0): array
{
    $generalDiscountRate = max(0.0, min(100.0, round($generalDiscountRate, 2)));

    $subtotal          = 0.0;
    $lineDiscountTotal = 0.0;
    $netBeforeGeneral  = 0.0;
    $preparedLines     = [];

    foreach ($items as $idx => $item) {
        $qty          = max(0.0, (float) ($item['quantity'] ?? 0));
        $unitPrice    = max(0.0, (float) ($item['unit_price'] ?? 0));
        $discRate     = max(0.0, min(100.0, (float) ($item['discount_rate'] ?? 0)));
        $vatRate      = (int) ($item['vat_rate'] ?? 20);

        $gross        = round($qty * $unitPrice, 2);
        $lineDiscAmt  = round($gross * ($discRate / 100.0), 2);
        $netAfterLine = round($gross - $lineDiscAmt, 2);

        $subtotal          = round($subtotal + $gross, 2);
        $lineDiscountTotal = round($lineDiscountTotal + $lineDiscAmt, 2);
        $netBeforeGeneral  = round($netBeforeGeneral + $netAfterLine, 2);

        $preparedLines[$idx] = array_merge($item, [
            'quantity'        => $qty,
            'unit_price'      => $unitPrice,
            'discount_rate'   => $discRate,
            'vat_rate'        => $vatRate,
            'gross_amount'    => $gross,
            'discount_amount' => $lineDiscAmt,
            'net_after_line'  => $netAfterLine,
        ]);
    }

    $generalDiscountAmount = round($netBeforeGeneral * ($generalDiscountRate / 100.0), 2);
    $netTotal              = round($netBeforeGeneral - $generalDiscountAmount, 2);

    // Genel iskontoyu satırlara oransal dağıtarak her KDV oranı için doğru matrahı bul
    $vatBuckets = [1 => 0.0, 10 => 0.0, 18 => 0.0, 20 => 0.0];
    $vatTotal   = 0.0;

    $distributedGenDisc = 0.0;
    $lastNonZeroIdx     = null;
    foreach ($preparedLines as $idx => $pl) {
        if ($pl['net_after_line'] > 0) {
            $lastNonZeroIdx = $idx;
        }
    }

    foreach ($preparedLines as $idx => &$pl) {
        if ($netBeforeGeneral > 0 && $generalDiscountAmount > 0) {
            if ($idx === $lastNonZeroIdx) {
                $lineGenDisc = round($generalDiscountAmount - $distributedGenDisc, 2);
            } else {
                $ratio       = $pl['net_after_line'] / $netBeforeGeneral;
                $lineGenDisc = round($generalDiscountAmount * $ratio, 2);
                $distributedGenDisc = round($distributedGenDisc + $lineGenDisc, 2);
            }
        } else {
            $lineGenDisc = 0.0;
        }

        $taxableNet = round($pl['net_after_line'] - $lineGenDisc, 2);
        $vatAmount  = round($taxableNet * ($pl['vat_rate'] / 100.0), 2);
        $lineTotal  = round($taxableNet + $vatAmount, 2);

        $pl['net_amount'] = $taxableNet;
        $pl['vat_amount'] = $vatAmount;
        $pl['line_total'] = $lineTotal;

        if (array_key_exists($pl['vat_rate'], $vatBuckets)) {
            $vatBuckets[$pl['vat_rate']] = round($vatBuckets[$pl['vat_rate']] + $vatAmount, 2);
        }
        $vatTotal = round($vatTotal + $vatAmount, 2);
    }
    unset($pl);

    $grandTotal = round($netTotal + $vatTotal, 2);

    return [
        'subtotal'                => $subtotal,
        'line_discount_total'     => $lineDiscountTotal,
        'general_discount_rate'   => $generalDiscountRate,
        'general_discount_amount' => $generalDiscountAmount,
        'net_total'               => $netTotal,
        'vat_1_amount'            => $vatBuckets[1],
        'vat_10_amount'           => $vatBuckets[10],
        'vat_18_amount'           => $vatBuckets[18],
        'vat_20_amount'           => $vatBuckets[20],
        'vat_total'               => $vatTotal,
        'grand_total'             => $grandTotal,
        'lines'                   => $preparedLines,
    ];
}

/**
 * Açık alacak kalemlerini referans tarihe göre 0-30, 31-60, 61-90 ve 90+ gün dilimlerine ayırır.
 *
 * @param array<int, array{due_date:string, remaining_amount:float}> $openItems
 * @return array{b0_30:float, b31_60:float, b61_90:float, b90_plus:float, total:float}
 */
function calculateAgingBuckets(array $openItems, string $referenceDate): array
{
    $buckets = [
        'b0_30'    => 0.0,
        'b31_60'   => 0.0,
        'b61_90'   => 0.0,
        'b90_plus' => 0.0,
        'total'    => 0.0,
    ];

    $refDt = new DateTimeImmutable($referenceDate);

    foreach ($openItems as $item) {
        $amt = round((float) ($item['remaining_amount'] ?? 0), 2);
        if ($amt <= 0) {
            continue;
        }
        $dueDt = new DateTimeImmutable($item['due_date']);
        $days  = (int) $dueDt->diff($refDt)->format('%r%a');
        if ($days <= 30) {
            $buckets['b0_30'] = round($buckets['b0_30'] + $amt, 2);
        } elseif ($days <= 60) {
            $buckets['b31_60'] = round($buckets['b31_60'] + $amt, 2);
        } elseif ($days <= 90) {
            $buckets['b61_90'] = round($buckets['b61_90'] + $amt, 2);
        } else {
            $buckets['b90_plus'] = round($buckets['b90_plus'] + $amt, 2);
        }
        $buckets['total'] = round($buckets['total'] + $amt, 2);
    }

    return $buckets;
}

/**
 * Verilen stok hareketlerinden depo bazlı anlık stok bakiyesini hesaplar.
 *
 * @param array<int, array{warehouse_code:string, quantity_sale_unit:float}> $movements
 * @return array<string, float>
 */
function calculateWarehouseBalances(array $movements): array
{
    $balances = [];
    foreach ($movements as $m) {
        $wh  = (string) ($m['warehouse_code'] ?? 'MERKEZ');
        $qty = (float) ($m['quantity_sale_unit'] ?? 0);
        $balances[$wh] = round(($balances[$wh] ?? 0.0) + $qty, 3);
    }
    return $balances;
}

/**
 * Belirli bir tablo için sıralı belge numarası üretir (örn: SIP-2026-0001).
 */
function generateDocumentNo(PDO $pdo, string $table, string $column, string $prefix): string
{
    $yearPrefix = $prefix . '-' . date('Y') . '-';
    $stmt = $pdo->prepare("SELECT {$column} FROM {$table} WHERE {$column} LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$yearPrefix . '%']);
    $last = $stmt->fetchColumn();

    $nextNum = 1;
    if (is_string($last) && str_starts_with($last, $yearPrefix)) {
        $numPart = (int) substr($last, strlen($yearPrefix));
        $nextNum = $numPart + 1;
    }

    return $yearPrefix . str_pad((string) $nextNum, 4, '0', STR_PAD_LEFT);
}
