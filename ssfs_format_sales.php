<?php 
@set_time_limit(300);
@ini_set('memory_limit', '512M');

include('db_connection.php');

$con = OpenSrishringarrCon();

// Get filters from parent page
$bill_id = $_GET['bill_id'] ?? '';
$from_date = $_GET['from_date'] ?? '';
$to_date = $_GET['to_date'] ?? '';
$sku = $_GET['sku'] ?? '';
$company_name = $_GET['company_name'] ?? '';

// Build SQL Query with Filters
$where_conditions = ["1=1"];

if (!empty($bill_id)) { 
    $where_conditions[] = "pr.bill_id = '" . mysqli_real_escape_string($con, $bill_id) . "'"; 
}
if (!empty($from_date)) { 
    $where_conditions[] = "pr.bill_date >= '" . mysqli_real_escape_string($con, $from_date) . "'"; 
}
if (!empty($to_date)) { 
    $where_conditions[] = "pr.bill_date <= '" . mysqli_real_escape_string($con, $to_date) . "'"; 
}
if (!empty($sku)) { 
    $escaped_sku = mysqli_real_escape_string($con, $sku);
    $where_conditions[] = "EXISTS (SELECT 1 FROM approval_detail ad_f WHERE ad_f.bill_id = pr.bill_id AND ad_f.item_id LIKE '%$escaped_sku%')"; 
}
if (!empty($company_name)) { 
    $escaped_company = mysqli_real_escape_string($con, $company_name);
    $where_conditions[] = "pr.company_name LIKE '%$escaped_company%'"; 
}

$where_sql = "WHERE " . implode(" AND ", $where_conditions);

// 1. Fetch Parent Records
$sales_sql = mysqli_query($con, "
    SELECT pr.bill_id, pr.bill_date, pr.paid_amount, pr.new_bill_number,
           IFNULL(CONCAT(pp.first_name, ' ', pp.last_name), '-') AS customer_name,
           pr.card_perc, pr.pay_by
    FROM approval pr   
    LEFT JOIN phppos_people pp ON pr.cust_id = pp.person_id
    $where_sql
    ORDER BY pr.bill_id DESC
");

$bills = [];
$billIdsMap = [];
$newBillMap = [];
while ($b = mysqli_fetch_assoc($sales_sql)) {
    $bills[] = $b;
    $billIdsMap[(int)$b['bill_id']] = true;
    if (!empty($b['new_bill_number'])) {
        $newBillMap[$b['new_bill_number']] = true;
    }
}

// 2. Bulk-fetch paid_amount records once (eliminates N+1 full table scans)
$paidByBid = [];
$paidByNewBill = [];
$paid_sql = mysqli_query($con, "SELECT id, bid, new_bill_number, payment_by, amount FROM paid_amount ORDER BY id ASC");
if ($paid_sql) {
    while ($p = mysqli_fetch_assoc($paid_sql)) {
        $bidVal = (int)$p['bid'];
        if ($bidVal > 0 && isset($billIdsMap[$bidVal])) {
            $paidByBid[$bidVal][] = $p;
        }
        $nbnVal = $p['new_bill_number'];
        if (!empty($nbnVal) && isset($newBillMap[$nbnVal])) {
            $paidByNewBill[$nbnVal][] = $p;
        }
    }
}

// 3. Bulk-fetch approval_detail + phppos_items once (eliminates N+1 child queries)
$detailsByBill = [];
$detail_query = "
    SELECT od.bill_id, od.item_id AS sku, pi.category_type, od.qty, od.amount AS single_rent
    FROM approval_detail od
    INNER JOIN approval pr ON od.bill_id = pr.bill_id
    INNER JOIN phppos_items pi ON od.item_id = pi.name
    $where_sql
";
if (!empty($sku)) {
    $escaped_sku = mysqli_real_escape_string($con, $sku);
    $detail_query .= " AND od.item_id LIKE '%$escaped_sku%'";
}
$detail_sql = mysqli_query($con, $detail_query);
if ($detail_sql) {
    while ($od = mysqli_fetch_assoc($detail_sql)) {
        $detailsByBill[(int)$od['bill_id']][] = $od;
    }
}

CloseCon($con);

// Stream worksheet XML directly to a temp file (O(1) memory, ~15x faster than PhpSpreadsheet DOM)
$cols = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N', 'O', 'P', 'Q'];
$colWidths = [13, 14, 24, 13, 10, 14, 16, 10, 12, 14, 10, 11, 11, 12, 14, 18, 18];

function xlsxXmlEsc($val) {
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string)$val);
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function buildXlsxRowXml($rowNum, array $values, $styleIdx, array $cols) {
    $xml = '<row r="' . $rowNum . '">';
    $styleAttr = $styleIdx > 0 ? ' s="' . $styleIdx . '"' : '';
    foreach ($values as $idx => $val) {
        $cellRef = $cols[$idx] . $rowNum;
        if (is_int($val) || is_float($val) || (is_string($val) && preg_match('/^-?(0|[1-9]\d*)(\.\d+)?$/', $val))) {
            $xml .= '<c r="' . $cellRef . '"' . $styleAttr . '><v>' . $val . '</v></c>';
        } else {
            $xml .= '<c r="' . $cellRef . '"' . $styleAttr . ' t="inlineStr"><is><t>' . xlsxXmlEsc($val) . '</t></is></c>';
        }
    }
    $xml .= "</row>\n";
    return $xml;
}

$sheetTmp = tempnam(sys_get_temp_dir(), 'ss_sheet_');
$fp = fopen($sheetTmp, 'wb');

fwrite($fp, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n");
fwrite($fp, '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><cols>');
foreach ($colWidths as $i => $w) {
    $cIdx = $i + 1;
    fwrite($fp, '<col min="' . $cIdx . '" max="' . $cIdx . '" width="' . $w . '" customWidth="1"/>');
}
fwrite($fp, '</cols><sheetData>' . "\n");

$headers = ['Bill Date', 'Invoice No', 'Customer Name', 'Bill Amount', 'GST No', 'Product Type', 'SKU', 'Quantity', 'Amount', 'Total Taxable', 'GST Rate', 'CGST', 'SGST', 'Total GST', 'Total Amount', 'Payment Mode', 'Payment Amount'];
fwrite($fp, buildXlsxRowXml(1, $headers, 1, $cols));

$gstCutoffTs = strtotime('2025-09-22');
$row = 2;
$buffer = '';

foreach ($bills as $bill) {
    $bill_id_int = (int)$bill['bill_id'];
    $bill_date = $bill['bill_date'];
    $bill_date_ts = strtotime($bill_date);
    $customer_name = ucwords(strtolower($bill['customer_name']));
    $paid_amount = $bill['paid_amount'];
    $new_bill_number = $bill['new_bill_number'];
    $new_bill_id = ($new_bill_number ? $new_bill_number : $bill['bill_id']);

    $default_mode = !empty($bill['pay_by']) && trim($bill['pay_by']) !== '' && trim($bill['pay_by']) !== '0'
        ? ucfirst(trim($bill['pay_by']))
        : (($bill['card_perc'] == 1) ? 'Cheque' : (($bill['card_perc'] == 2) ? 'Card' : 'Cash'));

    // Merge matching paid_amount records deduplicated by id, sorted by id ASC
    $matchedPayments = [];
    if (!empty($paidByBid[$bill_id_int])) {
        foreach ($paidByBid[$bill_id_int] as $p) {
            $matchedPayments[(int)$p['id']] = $p;
        }
    }
    if (!empty($new_bill_number) && !empty($paidByNewBill[$new_bill_number])) {
        foreach ($paidByNewBill[$new_bill_number] as $p) {
            $matchedPayments[(int)$p['id']] = $p;
        }
    }
    if (count($matchedPayments) > 1) {
        ksort($matchedPayments);
    }

    $payment_modes = [];
    $payment_amounts = [];
    foreach ($matchedPayments as $payment_row) {
        $p_mode = !empty($payment_row['payment_by']) && trim($payment_row['payment_by']) !== ''
            ? ucfirst(trim($payment_row['payment_by']))
            : $default_mode;

        $payment_modes[] = $p_mode;
        if (isset($payment_row['amount']) && $payment_row['amount'] !== '') {
            $amt_val = floatval($payment_row['amount']);
            $formatted_amt = ($amt_val == intval($amt_val)) ? number_format($amt_val, 0) : number_format($amt_val, 2);
            $payment_amounts[] = '₹ ' . $formatted_amt;
        }
    }

    // Fallback to approval table if no entries found in paid_amount
    if (empty($payment_modes) && empty($payment_amounts)) {
        if (!empty($bill['paid_amount']) && floatval($bill['paid_amount']) > 0) {
            $payment_modes[] = $default_mode;
            $amt_val = floatval($bill['paid_amount']);
            $formatted_amt = ($amt_val == intval($amt_val)) ? number_format($amt_val, 0) : number_format($amt_val, 2);
            $payment_amounts[] = '₹ ' . $formatted_amt;
        } elseif (!empty($bill['pay_by']) && trim($bill['pay_by']) !== '' && trim($bill['pay_by']) !== '0') {
            $payment_modes[] = ucfirst(trim($bill['pay_by']));
            $payment_amounts[] = '₹ 0';
        }
    }

    $payment_by_mode_str = !empty($payment_modes) ? implode(', ', $payment_modes) : "NA";
    $payment_amount_str = !empty($payment_amounts) ? implode(', ', $payment_amounts) : "NA";

    // Process Child Records
    $orderDetails = [];
    $totalGST = 0;
    $totalCGST = 0;
    $totalSGST = 0;

    if (!empty($detailsByBill[$bill_id_int])) {
        foreach ($detailsByBill[$bill_id_int] as $order) {
            $category_type = ($order['category_type'] == 1) ? 'Jewellery' : 'Apparel';
            $qty = $order['qty'];
            $single_rent = $order['single_rent'];
            $total_rent = $single_rent * $qty;

            if ($order['category_type'] == 1) {
                $gst_rate = 3;
                $thisProductTotalTaxable = $single_rent / 1.03;
                $thisProductTotalGst = $thisProductTotalTaxable * 0.03;
                $cgst = $sgst = $thisProductTotalGst / 2;
            } else {
                if ($bill_date_ts < $gstCutoffTs) {
                    $gst_rate = 12;
                    $thisProductTotalTaxable = $single_rent / 1.12;
                    $thisProductTotalGst = $thisProductTotalTaxable * 0.12;
                    $cgst = $sgst = $thisProductTotalGst / 2;
                } else {
                    if ($single_rent > 2500) {
                        $gst_rate = 18;
                        $thisProductTotalTaxable = $single_rent / 1.18;
                        $thisProductTotalGst = $thisProductTotalTaxable * 0.18;
                        $cgst = $sgst = $thisProductTotalGst / 2;
                    } else {
                        $gst_rate = 5;
                        $thisProductTotalTaxable = $single_rent / 1.05;
                        $thisProductTotalGst = $thisProductTotalTaxable * 0.05;
                        $cgst = $sgst = $thisProductTotalGst / 2;
                    }
                }
            }

            $single_taxable = $single_rent - ($cgst + $sgst);
            $total_taxable = $single_taxable * $qty;
            $totalCGST += $cgst;
            $totalSGST += $sgst;
            $totalGST += ($cgst + $sgst);

            $orderDetails[] = [
                $category_type,
                $order['sku'],
                $qty,
                round($single_rent, 2),
                round($total_taxable, 2),
                $gst_rate . '%',
                round($cgst, 2),
                round($sgst, 2),
                round($thisProductTotalGst, 2),
                $total_rent,
                '-',
                '-'
            ];
        }
    }

    $formatted_bill_date = date('d-m-Y', $bill_date_ts);

    // Parent Row (style 2 = #FFFF99)
    $parentRow = [$formatted_bill_date, (string)$new_bill_id, $customer_name, $paid_amount, '-', '-', '-', '-', '-', '-', '-', round($totalCGST, 2), round($totalSGST, 2), round($totalGST, 2), $paid_amount, $payment_by_mode_str, $payment_amount_str];
    $buffer .= buildXlsxRowXml($row, $parentRow, 2, $cols);
    $row++;

    // Child Rows (style 0)
    foreach ($orderDetails as $order) {
        $childRow = array_merge(['-', '-', '-', '-', '-'], $order);
        $buffer .= buildXlsxRowXml($row, $childRow, 0, $cols);
        $row++;
    }

    if (strlen($buffer) >= 65536) {
        fwrite($fp, $buffer);
        $buffer = '';
    }
}

if ($buffer !== '') {
    fwrite($fp, $buffer);
}
fwrite($fp, '</sheetData></worksheet>');
fclose($fp);

$xlsxTmp = tempnam(sys_get_temp_dir(), 'ss_xlsx_');
$zip = new ZipArchive();
$zip->open($xlsxTmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);

$zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
</Types>');

$zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>');

$zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
</Relationships>');

$zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets><sheet name="Worksheet" sheetId="1" r:id="rId1"/></sheets>
</workbook>');

$zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <fonts count="2">
    <font><sz val="11"/><name val="Calibri"/></font>
    <font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>
  </fonts>
  <fills count="4">
    <fill><patternFill patternType="none"/></fill>
    <fill><patternFill patternType="gray125"/></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FF4F81BD"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFFFFF99"/></patternFill></fill>
  </fills>
  <borders count="1">
    <border><left/><right/><top/><bottom/><diagonal/></border>
  </borders>
  <cellStyleXfs count="1">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>
  </cellStyleXfs>
  <cellXfs count="3">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
    <xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>
    <xf numFmtId="0" fontId="0" fillId="3" borderId="0" xfId="0" applyFill="1"/>
  </cellXfs>
</styleSheet>');

$zip->addFile($sheetTmp, 'xl/worksheets/sheet1.xml');
$zip->close();

while (ob_get_level() > 0) {
    ob_end_clean();
}

// Output Excel File
$filename = "sales_orders_" . date('Y-m-d') . ".xlsx";
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . filesize($xlsxTmp));
header('Cache-Control: max-age=0');

readfile($xlsxTmp);
@unlink($sheetTmp);
@unlink($xlsxTmp);
exit();
