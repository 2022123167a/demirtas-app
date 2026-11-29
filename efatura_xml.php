<?php
/**
 * efatura_xml.php — GİB UBL-TR 1.2 Standart E-Fatura XML Üretici
 *
 * Modül 04: Seçilen fatura için UBL-TR 1.2 XML belgesi üretir ve indirir.
 * İçerik: Invoice, AccountingSupplierParty, AccountingCustomerParty,
 * TaxTotal (KDV kırılımlı TaxSubtotal), LegalMonetaryTotal ve InvoiceLine.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

requireRole(['patron', 'muhasebe', 'satisci']);

/** @var PDO $pdo */

$invoiceId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$invoiceId || $invoiceId < 1) {
    http_response_code(400);
    exit('Geçersiz fatura numarası.');
}

$invStmt = $pdo->prepare(
    'SELECT i.*, a.code AS cust_code, a.name AS cust_name, a.tax_no AS cust_tax_no,
            a.tax_office AS cust_tax_office, a.city AS cust_city, a.district AS cust_district,
            a.address AS cust_address, a.email AS cust_email, a.phone AS cust_phone
     FROM invoices i
     INNER JOIN accounts a ON a.id = i.account_id
     WHERE i.id = ? LIMIT 1'
);
$invStmt->execute([$invoiceId]);
$inv = $invStmt->fetch(PDO::FETCH_ASSOC);

if (!$inv) {
    http_response_code(404);
    exit('Fatura bulunamadı.');
}

$itemsStmt = $pdo->prepare(
    'SELECT ii.*, p.sku, p.name AS product_name, p.sale_unit
     FROM invoice_items ii
     INNER JOIN products p ON p.id = ii.product_id
     WHERE ii.invoice_id = ?
     ORDER BY ii.id ASC'
);
$itemsStmt->execute([$invoiceId]);
$items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

// KDV oranlarına göre matrah ve KDV toplamlarını grupla
$vatGroups = [];
foreach ($items as $it) {
    $rate = (int) $it['vat_rate'];
    if (!isset($vatGroups[$rate])) {
        $vatGroups[$rate] = ['taxable' => 0.0, 'vat' => 0.0];
    }
    $vatGroups[$rate]['taxable'] = round($vatGroups[$rate]['taxable'] + (float) $it['net_amount'], 2);
    $vatGroups[$rate]['vat']     = round($vatGroups[$rate]['vat'] + (float) $it['vat_amount'], 2);
}

$uuid = sprintf(
    '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
    random_int(0, 0xffff), random_int(0, 0xffff),
    random_int(0, 0xffff),
    random_int(0, 0x0fff) | 0x4000,
    random_int(0, 0x3fff) | 0x8000,
    random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff)
);

$curr = $inv['currency'];
$totalDiscount = round((float) $inv['line_discount_total'] + (float) $inv['general_discount_amount'], 2);
$taxExclusive  = round((float) $inv['subtotal'] - $totalDiscount, 2);

$dom = new DOMDocument('1.0', 'UTF-8');
$dom->formatOutput = true;

$nsInvoice = 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';
$nsCac     = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';
$nsCbc     = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';

$root = $dom->createElementNS($nsInvoice, 'Invoice');
$root->setAttribute('xmlns:cac', $nsCac);
$root->setAttribute('xmlns:cbc', $nsCbc);
$dom->appendChild($root);

$addCbc = function (DOMElement $parent, string $name, string $val, array $attrs = []) use ($dom, $nsCbc): DOMElement {
    $el = $dom->createElementNS($nsCbc, 'cbc:' . $name);
    $el->appendChild($dom->createTextNode($val));
    foreach ($attrs as $k => $v) {
        $el->setAttribute($k, $v);
    }
    $parent->appendChild($el);
    return $el;
};

$addCac = function (DOMElement $parent, string $name) use ($dom, $nsCac): DOMElement {
    $el = $dom->createElementNS($nsCac, 'cac:' . $name);
    $parent->appendChild($el);
    return $el;
};

// UBL-TR 1.2 Üst Bilgiler
$addCbc($root, 'UBLVersionID', '2.1');
$addCbc($root, 'CustomizationID', 'TR1.2');
$addCbc($root, 'ProfileID', 'TEMELFATURA');
$addCbc($root, 'ID', $inv['invoice_no']);
$addCbc($root, 'CopyIndicator', 'false');
$addCbc($root, 'UUID', $uuid);
$addCbc($root, 'IssueDate', $inv['invoice_date']);
$addCbc($root, 'InvoiceTypeCode', 'SATIS');
$addCbc($root, 'DocumentCurrencyCode', $curr);
$addCbc($root, 'LineCountNumeric', (string) count($items));

// Satıcı (Demirtaş Yapı Market)
$supplierParty = $addCac($root, 'AccountingSupplierParty');
$supParty      = $addCac($supplierParty, 'Party');
$supIdWrap     = $addCac($supParty, 'PartyIdentification');
$addCbc($supIdWrap, 'ID', '1234567890', ['schemeID' => 'VKN']);
$supNameWrap = $addCac($supParty, 'PartyName');
$addCbc($supNameWrap, 'Name', 'Demirtaş Yapı Market İnşaat Malzemeleri A.Ş.');
$supAddr = $addCac($supParty, 'PostalAddress');
$addCbc($supAddr, 'CitySubdivisionName', 'Merkez');
$addCbc($supAddr, 'CityName', 'Sivas');
$supCountry = $addCac($supAddr, 'Country');
$addCbc($supCountry, 'Name', 'Türkiye');
$supTaxSchemeWrap = $addCac($supParty, 'PartyTaxScheme');
$supTaxScheme     = $addCac($supTaxSchemeWrap, 'TaxScheme');
$addCbc($supTaxScheme, 'Name', 'Site Vergi Dairesi');

// Alıcı (Müşteri)
$customerParty = $addCac($root, 'AccountingCustomerParty');
$custParty     = $addCac($customerParty, 'Party');
$custTaxNo     = preg_replace('/\D/', '', (string) ($inv['cust_tax_no'] ?? '11111111111')) ?: '11111111111';
$scheme        = strlen($custTaxNo) === 11 ? 'TCKN' : 'VKN';
$custIdWrap    = $addCac($custParty, 'PartyIdentification');
$addCbc($custIdWrap, 'ID', $custTaxNo, ['schemeID' => $scheme]);
$custNameWrap = $addCac($custParty, 'PartyName');
$addCbc($custNameWrap, 'Name', $inv['cust_name']);
$custAddr = $addCac($custParty, 'PostalAddress');
$addCbc($custAddr, 'StreetName', $inv['cust_address'] ?: 'Merkez');
$addCbc($custAddr, 'CitySubdivisionName', $inv['cust_district'] ?: 'Merkez');
$addCbc($custAddr, 'CityName', $inv['cust_city'] ?: 'Sivas');
$custCountry = $addCac($custAddr, 'Country');
$addCbc($custCountry, 'Name', 'Türkiye');
$custTaxSchemeWrap = $addCac($custParty, 'PartyTaxScheme');
$custTaxScheme     = $addCac($custTaxSchemeWrap, 'TaxScheme');
$addCbc($custTaxScheme, 'Name', $inv['cust_tax_office'] ?: 'Vergi Dairesi');

// KDV Toplamı ve Kırılımları
$taxTotal = $addCac($root, 'TaxTotal');
$addCbc($taxTotal, 'TaxAmount', number_format((float) $inv['vat_total'], 2, '.', ''), ['currencyID' => $curr]);

foreach ($vatGroups as $rate => $grp) {
    $sub = $addCac($taxTotal, 'TaxSubtotal');
    $addCbc($sub, 'TaxableAmount', number_format($grp['taxable'], 2, '.', ''), ['currencyID' => $curr]);
    $addCbc($sub, 'TaxAmount', number_format($grp['vat'], 2, '.', ''), ['currencyID' => $curr]);
    $addCbc($sub, 'Percent', (string) $rate);
    $cat = $addCac($sub, 'TaxCategory');
    $ts  = $addCac($cat, 'TaxScheme');
    $addCbc($ts, 'Name', 'KDV');
    $addCbc($ts, 'TaxTypeCode', '0015');
}

// Parasal Toplamlar (LegalMonetaryTotal)
$lmt = $addCac($root, 'LegalMonetaryTotal');
$addCbc($lmt, 'LineExtensionAmount', number_format((float) $inv['subtotal'], 2, '.', ''), ['currencyID' => $curr]);
$addCbc($lmt, 'TaxExclusiveAmount', number_format($taxExclusive, 2, '.', ''), ['currencyID' => $curr]);
$addCbc($lmt, 'TaxInclusiveAmount', number_format((float) $inv['grand_total'], 2, '.', ''), ['currencyID' => $curr]);
$addCbc($lmt, 'AllowanceTotalAmount', number_format($totalDiscount, 2, '.', ''), ['currencyID' => $curr]);
$addCbc($lmt, 'PayableAmount', number_format((float) $inv['grand_total'], 2, '.', ''), ['currencyID' => $curr]);

// Fatura Satırları (InvoiceLine)
foreach ($items as $idx => $it) {
    $line = $addCac($root, 'InvoiceLine');
    $addCbc($line, 'ID', (string) ($idx + 1));
    $addCbc($line, 'InvoicedQuantity', number_format((float) $it['quantity'], 3, '.', ''), ['unitCode' => 'C62']);
    $addCbc($line, 'LineExtensionAmount', number_format((float) $it['net_amount'], 2, '.', ''), ['currencyID' => $curr]);

    $lineTaxTotal = $addCac($line, 'TaxTotal');
    $addCbc($lineTaxTotal, 'TaxAmount', number_format((float) $it['vat_amount'], 2, '.', ''), ['currencyID' => $curr]);
    $lineTaxSub = $addCac($lineTaxTotal, 'TaxSubtotal');
    $addCbc($lineTaxSub, 'TaxableAmount', number_format((float) $it['net_amount'], 2, '.', ''), ['currencyID' => $curr]);
    $addCbc($lineTaxSub, 'TaxAmount', number_format((float) $it['vat_amount'], 2, '.', ''), ['currencyID' => $curr]);
    $addCbc($lineTaxSub, 'Percent', (string) $it['vat_rate']);
    $lCat = $addCac($lineTaxSub, 'TaxCategory');
    $lTs  = $addCac($lCat, 'TaxScheme');
    $addCbc($lTs, 'Name', 'KDV');
    $addCbc($lTs, 'TaxTypeCode', '0015');

    $itemNode = $addCac($line, 'Item');
    $addCbc($itemNode, 'Name', $it['product_name']);
    $sellersId = $addCac($itemNode, 'SellersItemIdentification');
    $addCbc($sellersId, 'ID', $it['sku']);

    $priceNode = $addCac($line, 'Price');
    $addCbc($priceNode, 'PriceAmount', number_format((float) $it['unit_price'], 2, '.', ''), ['currencyID' => $curr]);
}

$filename = preg_replace('/[^A-Za-z0-9_-]/', '_', $inv['invoice_no']) . '_UBL_TR_1_2.xml';
header('Content-Type: application/xml; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
echo $dom->saveXML();
exit;
