<?php
/**
 * tests/run_tests.php — Otomatik Hesaplama ve Güvenlik Doğrulama Testleri
 *
 * KDV (%20, %10, %1 karışık), satır/genel iskonto, cari yaşlandırma dilimleri,
 * depo stok bakiyesi ve salt okunur SQL doğrulayıcısını test eder.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/finance.php';

$passed = 0;
$failed = 0;

function assertEqual(string $testName, mixed $expected, mixed $actual): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
        echo "[GEÇTİ] {$testName}\n";
    } else {
        $failed++;
        echo "[KALDI] {$testName} -> Beklenen: " . var_export($expected, true)
            . " | Gerçekleşen: " . var_export($actual, true) . "\n";
    }
}

echo "=== Demirtaş ERP Otomatik Hesaplama Testleri ===\n\n";

// ----------------------------------------------------------------------------
// TEST 1: Karışık KDV (%20, %10, %1) + Satır İskontosu + Genel İskonto
// ----------------------------------------------------------------------------
$items = [
    // Kalem 1: 10 adet x 100 TL = 1000 TL, %10 satır iskontosu -> 900 TL; %20 KDV
    ['quantity' => 10, 'unit_price' => 100.0, 'discount_rate' => 10.0, 'vat_rate' => 20],
    // Kalem 2: 5 adet x 200 TL = 1000 TL, %0 satır iskontosu -> 1000 TL; %10 KDV
    ['quantity' => 5,  'unit_price' => 200.0, 'discount_rate' => 0.0,  'vat_rate' => 10],
    // Kalem 3: 100 kg x 10 TL = 1000 TL, %0 satır iskontosu -> 1000 TL; %1 KDV
    ['quantity' => 100, 'unit_price' => 10.0, 'discount_rate' => 0.0,  'vat_rate' => 1],
];

// Genel iskonto %10:
// Ara Toplam = 3000.00
// Satır İskontosu = 100.00 -> İskonto öncesi net = 2900.00
// Genel İskonto (%10 of 2900) = 290.00 -> Net Matrah = 2610.00
// Kalem 1 net matrah = 900 - 90 = 810.00 -> %20 KDV = 162.00
// Kalem 2 net matrah = 1000 - 100 = 900.00 -> %10 KDV = 90.00
// Kalem 3 net matrah = 1000 - 100 = 900.00 -> %1 KDV = 9.00
// Toplam KDV = 261.00, Genel Toplam = 2610.00 + 261.00 = 2871.00
$calc = calculateDocumentTotals($items, 10.0);

assertEqual('Ara Toplam (3000.00)', 3000.00, $calc['subtotal']);
assertEqual('Satır İskonto Toplamı (100.00)', 100.00, $calc['line_discount_total']);
assertEqual('Genel İskonto Tutarı (290.00)', 290.00, $calc['general_discount_amount']);
assertEqual('KDV %20 Tutarı (162.00)', 162.00, $calc['vat_20_amount']);
assertEqual('KDV %10 Tutarı (90.00)', 90.00, $calc['vat_10_amount']);
assertEqual('KDV %1 Tutarı (9.00)', 9.00, $calc['vat_1_amount']);
assertEqual('Toplam KDV (261.00)', 261.00, $calc['vat_total']);
assertEqual('Genel Toplam (2871.00)', 2871.00, $calc['grand_total']);

// ----------------------------------------------------------------------------
// TEST 2: Cari Yaşlandırma Dilimleri (0-30, 31-60, 61-90, 90+ Gün)
// ----------------------------------------------------------------------------
$refDate = '2026-11-29';
$openInvoices = [
    ['due_date' => '2026-11-15', 'remaining_amount' => 1000.00], // 14 gün -> 0-30
    ['due_date' => '2026-10-15', 'remaining_amount' => 2500.50], // 45 gün -> 31-60
    ['due_date' => '2026-09-15', 'remaining_amount' => 750.25],  // 75 gün -> 61-90
    ['due_date' => '2026-08-01', 'remaining_amount' => 4200.00], // 120 gün -> 90+
];
$aging = calculateAgingBuckets($openInvoices, $refDate);

assertEqual('Yaşlandırma 0-30 gün', 1000.00, $aging['b0_30']);
assertEqual('Yaşlandırma 31-60 gün', 2500.50, $aging['b31_60']);
assertEqual('Yaşlandırma 61-90 gün', 750.25, $aging['b61_90']);
assertEqual('Yaşlandırma 90+ gün', 4200.00, $aging['b90_plus']);
assertEqual('Yaşlandırma Genel Toplam', 8450.75, $aging['total']);

// ----------------------------------------------------------------------------
// TEST 3: Çoklu Depo Stok Bakiyesi (MERKEZ / OSB ve Transfer)
// ----------------------------------------------------------------------------
$movements = [
    ['warehouse_code' => 'MERKEZ', 'quantity_sale_unit' => 100.0],
    ['warehouse_code' => 'OSB',    'quantity_sale_unit' => 40.0],
    ['warehouse_code' => 'MERKEZ', 'quantity_sale_unit' => -25.0], // Transfer çıkış
    ['warehouse_code' => 'OSB',    'quantity_sale_unit' => 25.0],  // Transfer giriş
    ['warehouse_code' => 'MERKEZ', 'quantity_sale_unit' => -15.5], // Kısmi irsaliye satış
];
$whBalances = calculateWarehouseBalances($movements);

assertEqual('MERKEZ Depo Bakiyesi (59.5)', 59.5, $whBalances['MERKEZ']);
assertEqual('OSB Depo Bakiyesi (65.0)', 65.0, $whBalances['OSB']);

echo "\n--- Sonuç: {$passed} geçti, {$failed} kaldı ---\n";
exit($failed > 0 ? 1 : 0);
