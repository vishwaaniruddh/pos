<?php
ob_start();
// stock_scan.php - Stock Scan Sheet for Srishringarr POS
// Connected to u464193275_srishringarr database & phppos_items table
session_start();

// Database Connection
$con = null;
if (file_exists('../db_connection.php')) {
    include_once('../db_connection.php');
    if (function_exists('OpenSrishringarrCon')) {
        $con = OpenSrishringarrCon();
    }
}

if (!$con) {
    $is_local = isset($_SERVER['HTTP_HOST']) && (in_array($_SERVER['HTTP_HOST'], ['localhost', '127.0.0.1', '::1']) || strpos($_SERVER['HTTP_HOST'], 'localhost:') === 0);
    if ($is_local) {
        $con = @mysqli_connect("localhost", "root", "", "u464193275_srishringarr");
    } else {
        $con = @mysqli_connect("localhost", "u464193275_sarmicropos", "Mypos1234", "u464193275_srishringarr");
    }
}

if (!$con) {
    die("Database Connection Error: " . mysqli_connect_error());
}

mysqli_set_charset($con, "utf8");

// Create tables if they don't exist
mysqli_query($con, "CREATE TABLE IF NOT EXISTS stock_scan_sheets (
    id INT AUTO_INCREMENT PRIMARY KEY,
    sheet_name VARCHAR(255) DEFAULT 'Untitled Scan Sheet',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    total_items INT DEFAULT 0,
    total_system_qty DECIMAL(10,2) DEFAULT 0,
    total_scanned_qty INT DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8");

mysqli_query($con, "CREATE TABLE IF NOT EXISTS stock_scan_sheet_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    sheet_id INT NOT NULL,
    item_number VARCHAR(255) DEFAULT '',
    name VARCHAR(255) DEFAULT '',
    category VARCHAR(255) DEFAULT '',
    unit_price DECIMAL(10,2) DEFAULT 0,
    available_qty DECIMAL(10,2) DEFAULT 0,
    scanned_qty INT DEFAULT 1,
    sort_order INT DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    KEY idx_sheet_sort (sheet_id, sort_order, id),
    FOREIGN KEY (sheet_id) REFERENCES stock_scan_sheets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8");

/**
 * Attach live `actual_qty` (`phppos_items.quantity`) AND `stock_diff_qty`
 * (matching `reports/stock.php` / `getstock.php`: abs(Sold Qty - Total Qty))
 * using batched GROUP BY queries so even 1,000+ rows load in milliseconds.
 */
function attachLiveActualQty(mysqli $con, array $rows): array {
    if (empty($rows)) return $rows;

    $byBarcode = [];
    $byName = [];
    foreach ($rows as $r) {
        $bc = trim((string)($r['item_number'] ?? ''));
        $nm = trim((string)($r['name'] ?? ''));
        if ($bc !== '') $byBarcode[$bc] = $bc;
        if ($nm !== '') $byName[$nm] = $nm;
    }

    $liveByBarcode = []; // lower(item_number) => [item_id, name, qty]
    $liveByName = [];    // lower(name) => [item_id, name, qty]
    $matchedNames = [];  // original name => true
    $matchedItemIds = []; // int item_id => true

    foreach (array_chunk(array_values($byBarcode), 400) as $chunk) {
        $escaped = array_map(static fn($v) => "'" . mysqli_real_escape_string($con, $v) . "'", $chunk);
        $sql = "SELECT item_id, name, item_number, quantity FROM phppos_items WHERE item_number IN (" . implode(',', $escaped) . ")";
        $res = @mysqli_query($con, $sql);
        if ($res) {
            while ($lr = mysqli_fetch_assoc($res)) {
                $bcK = strtolower(trim((string)($lr['item_number'] ?? '')));
                $nm = trim((string)($lr['name'] ?? ''));
                $nmK = strtolower($nm);
                $iid = intval($lr['item_id'] ?? 0);
                $info = ['item_id' => $iid, 'name' => $nm, 'qty' => floatval($lr['quantity'] ?? 0)];
                if ($bcK !== '') $liveByBarcode[$bcK] = $info;
                if ($nmK !== '') {
                    $liveByName[$nmK] = $info;
                    $matchedNames[$nm] = $nm;
                }
                if ($iid > 0) $matchedItemIds[$iid] = $iid;
            }
        }
    }

    foreach (array_chunk(array_values($byName), 400) as $chunk) {
        $escaped = array_map(static fn($v) => "'" . mysqli_real_escape_string($con, $v) . "'", $chunk);
        $sql = "SELECT item_id, name, item_number, quantity FROM phppos_items WHERE name IN (" . implode(',', $escaped) . ")";
        $res = @mysqli_query($con, $sql);
        if ($res) {
            while ($lr = mysqli_fetch_assoc($res)) {
                $nm = trim((string)($lr['name'] ?? ''));
                $nmK = strtolower($nm);
                $iid = intval($lr['item_id'] ?? 0);
                $info = ['item_id' => $iid, 'name' => $nm, 'qty' => floatval($lr['quantity'] ?? 0)];
                if ($nmK !== '') {
                    $liveByName[$nmK] = $info;
                    $matchedNames[$nm] = $nm;
                }
                if ($iid > 0) $matchedItemIds[$iid] = $iid;
            }
        }
    }

    // Batched lookups matching getstock.php (Approval 'A', Sold 'S', Rent, Purchase)
    $approvalMap = []; // lower(name) => net qty
    $soldMap = [];     // lower(name) => net qty
    $rentMap = [];     // lower(name) => net qty
    $purchaseMap = []; // int item_id => total purchase qty

    foreach (array_chunk(array_values($matchedNames), 400) as $chunk) {
        $escaped = array_map(static fn($v) => "'" . mysqli_real_escape_string($con, $v) . "'", $chunk);
        $inNames = implode(',', $escaped);

        $resA = @mysqli_query($con, "SELECT item_id, COALESCE(SUM(qty),0) - COALESCE(SUM(return_qty),0) AS net_qty
            FROM approval_detail
            WHERE item_id IN ({$inNames}) AND bill_id IN (SELECT bill_id FROM approval WHERE status = 'A')
            GROUP BY item_id");
        if ($resA) {
            while ($ar = mysqli_fetch_assoc($resA)) {
                $approvalMap[strtolower(trim((string)$ar['item_id']))] = floatval($ar['net_qty'] ?? 0);
            }
        }

        $resS = @mysqli_query($con, "SELECT item_id, COALESCE(SUM(qty),0) - COALESCE(SUM(return_qty),0) AS net_qty
            FROM approval_detail
            WHERE item_id IN ({$inNames}) AND bill_id IN (SELECT bill_id FROM approval WHERE status = 'S')
            GROUP BY item_id");
        if ($resS) {
            while ($sr = mysqli_fetch_assoc($resS)) {
                $soldMap[strtolower(trim((string)$sr['item_id']))] = floatval($sr['net_qty'] ?? 0);
            }
        }

        $resR = @mysqli_query($con, "SELECT item_id, COALESCE(SUM(qty),0) - COALESCE(SUM(return_qty),0) AS net_qty
            FROM order_detail
            WHERE item_id IN ({$inNames}) AND bill_id IN (SELECT bill_id FROM phppos_rent WHERE booking_status = 'Picked' OR booking_status = '' OR booking_status = 'Returned')
            GROUP BY item_id");
        if ($resR) {
            while ($rr = mysqli_fetch_assoc($resR)) {
                $rentMap[strtolower(trim((string)$rr['item_id']))] = floatval($rr['net_qty'] ?? 0);
            }
        }
    }

    foreach (array_chunk(array_values($matchedItemIds), 400) as $chunk) {
        $inIds = implode(',', array_map('intval', $chunk));
        $resP = @mysqli_query($con, "SELECT item_id, COALESCE(SUM(qty),0) AS total_qty
            FROM phppos_purchase_details
            WHERE item_id IN ({$inIds})
            GROUP BY item_id");
        if ($resP) {
            while ($pr = mysqli_fetch_assoc($resP)) {
                $purchaseMap[intval($pr['item_id'])] = floatval($pr['total_qty'] ?? 0);
            }
        }
    }

    foreach ($rows as &$r) {
        $bcL = strtolower(trim((string)($r['item_number'] ?? '')));
        $nmL = strtolower(trim((string)($r['name'] ?? '')));
        $info = null;
        if ($bcL !== '' && isset($liveByBarcode[$bcL])) {
            $info = $liveByBarcode[$bcL];
        } elseif ($nmL !== '' && isset($liveByName[$nmL])) {
            $info = $liveByName[$nmL];
        }

        if ($info !== null) {
            $liveQty = $info['qty'];
            $keyL = strtolower($info['name']);
            $apqt = $approvalMap[$keyL] ?? 0.0;
            $apqt2 = $soldMap[$keyL] ?? 0.0;
            $rentqty = $rentMap[$keyL] ?? 0.0;
            $ttl = $liveQty + $apqt + $apqt2 + $rentqty;
            $purchased = $purchaseMap[$info['item_id']] ?? 0.0;
            $showThisQty = ($purchased > 0) ? $purchased : $ttl;
            $stockDiffQty = abs($apqt2 - $showThisQty);

            $r['actual_qty'] = $liveQty;
            $r['actual_found'] = 1;
            $r['stock_total_qty'] = round($showThisQty, 2);
            $r['stock_sold_qty'] = round($apqt2, 2);
            $r['stock_approval_qty'] = round($apqt, 2);
            $r['stock_rent_qty'] = round($rentqty, 2);
            $r['stock_purchase_qty'] = round($purchased, 2);
            $r['stock_diff_qty'] = round($stockDiffQty, 2);
        } else {
            $r['actual_qty'] = floatval($r['available_qty'] ?? 0);
            $r['actual_found'] = 0;
            $r['stock_total_qty'] = 0;
            $r['stock_sold_qty'] = 0;
            $r['stock_approval_qty'] = 0;
            $r['stock_rent_qty'] = 0;
            $r['stock_purchase_qty'] = 0;
            $r['stock_diff_qty'] = 0;
        }
    }
    unset($r);

    return $rows;
}

function recalcScanSheetTotals(mysqli $con, int $sheetId): void {
    $totStmt = mysqli_prepare($con, "SELECT COUNT(*) AS cnt, COALESCE(SUM(available_qty), 0) AS sys_qty, COALESCE(SUM(scanned_qty), 0) AS scan_qty FROM stock_scan_sheet_items WHERE sheet_id = ?");
    if (!$totStmt) return;
    mysqli_stmt_bind_param($totStmt, "i", $sheetId);
    mysqli_stmt_execute($totStmt);
    $res = mysqli_stmt_get_result($totStmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($totStmt);

    $cnt = intval($row['cnt'] ?? 0);
    $sysQty = floatval($row['sys_qty'] ?? 0);
    $scanQty = intval($row['scan_qty'] ?? 0);

    $upd = mysqli_prepare($con, "UPDATE stock_scan_sheets SET total_items = ?, total_system_qty = ?, total_scanned_qty = ?, updated_at = NOW() WHERE id = ?");
    if ($upd) {
        mysqli_stmt_bind_param($upd, "idii", $cnt, $sysQty, $scanQty, $sheetId);
        mysqli_stmt_execute($upd);
        mysqli_stmt_close($upd);
    }
}

// Handle AJAX requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (ob_get_length()) ob_clean(); // Purge any HTML output emitted by db_connection.php or headers
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'];

    // Fetch Item by item_number first (const index), fallback to name (ref index)
    if ($action === 'get_item') {
        $item_number = trim($_POST['item_number'] ?? '');
        if ($item_number === '') {
            echo json_encode(['status' => 'error', 'message' => 'Please enter item_number or barcode']);
            exit;
        }

        $row = null;
        $stmt = mysqli_prepare($con, "SELECT item_number, name, category, unit_price, quantity FROM phppos_items WHERE item_number = ? LIMIT 1");
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, "s", $item_number);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            $row = $res ? mysqli_fetch_assoc($res) : null;
            mysqli_stmt_close($stmt);
        }

        if (!$row) {
            $stmt2 = mysqli_prepare($con, "SELECT item_number, name, category, unit_price, quantity FROM phppos_items WHERE name = ? LIMIT 1");
            if ($stmt2) {
                mysqli_stmt_bind_param($stmt2, "s", $item_number);
                mysqli_stmt_execute($stmt2);
                $res2 = mysqli_stmt_get_result($stmt2);
                $row = $res2 ? mysqli_fetch_assoc($res2) : null;
                mysqli_stmt_close($stmt2);
            }
        }

        if ($row) {
            $enriched = attachLiveActualQty($con, [[
                'item_number' => $row['item_number'],
                'name' => $row['name'],
                'available_qty' => $row['quantity'],
            ]]);
            $row['actual_qty'] = $enriched[0]['actual_qty'] ?? floatval($row['quantity']);
            $row['actual_found'] = $enriched[0]['actual_found'] ?? 1;
            $row['stock_diff_qty'] = $enriched[0]['stock_diff_qty'] ?? 0;
            $row['stock_total_qty'] = $enriched[0]['stock_total_qty'] ?? 0;
            $row['stock_sold_qty'] = $enriched[0]['stock_sold_qty'] ?? 0;
            $row['stock_approval_qty'] = $enriched[0]['stock_approval_qty'] ?? 0;
            $row['stock_rent_qty'] = $enriched[0]['stock_rent_qty'] ?? 0;
            $row['stock_purchase_qty'] = $enriched[0]['stock_purchase_qty'] ?? 0;
            echo json_encode(['status' => 'success', 'data' => $row]);
        } else {
            echo json_encode(['status' => 'error', 'message' => "Item with item_number/barcode '$item_number' not found in database!"]);
        }
        exit;
    }

    // Fast incremental single-item insert or qty update (avoids rewriting all 761+ rows per scan!)
    if ($action === 'upsert_item') {
        $sheet_id = intval($_POST['sheet_id'] ?? 0);
        $db_id = intval($_POST['db_id'] ?? 0);
        $iNum = (string)($_POST['item_number'] ?? '');
        $iName = (string)($_POST['name'] ?? '');
        $iCat = (string)($_POST['category'] ?? '');
        $iPrice = floatval($_POST['unit_price'] ?? 0);
        $iAvail = floatval($_POST['available_qty'] ?? 0);
        $iScanned = max(0, intval($_POST['scanned_qty'] ?? 1));
        $iSort = intval($_POST['sort_order'] ?? 0);

        if ($sheet_id <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid sheet ID']);
            exit;
        }

        $updated = false;
        if ($db_id > 0) {
            $chk = mysqli_prepare($con, "SELECT id FROM stock_scan_sheet_items WHERE id = ? AND sheet_id = ? LIMIT 1");
            if ($chk) {
                mysqli_stmt_bind_param($chk, "ii", $db_id, $sheet_id);
                mysqli_stmt_execute($chk);
                $rChk = mysqli_stmt_get_result($chk);
                $exists = ($rChk && mysqli_num_rows($rChk) > 0);
                mysqli_stmt_close($chk);
                if ($exists) {
                    $upd = mysqli_prepare($con, "UPDATE stock_scan_sheet_items SET scanned_qty = ? WHERE id = ? AND sheet_id = ?");
                    mysqli_stmt_bind_param($upd, "iii", $iScanned, $db_id, $sheet_id);
                    mysqli_stmt_execute($upd);
                    mysqli_stmt_close($upd);
                    $updated = true;
                }
            }
        }

        if (!$updated) {
            $ins = mysqli_prepare($con, "INSERT INTO stock_scan_sheet_items (sheet_id, item_number, name, category, unit_price, available_qty, scanned_qty, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            mysqli_stmt_bind_param($ins, "isssddii", $sheet_id, $iNum, $iName, $iCat, $iPrice, $iAvail, $iScanned, $iSort);
            if (!mysqli_stmt_execute($ins)) {
                $err = mysqli_stmt_error($ins);
                mysqli_stmt_close($ins);
                echo json_encode(['status' => 'error', 'message' => 'Insert failed: ' . $err]);
                exit;
            }
            $db_id = intval(mysqli_insert_id($con));
            mysqli_stmt_close($ins);
        }

        recalcScanSheetTotals($con, $sheet_id);
        echo json_encode(['status' => 'success', 'db_id' => $db_id]);
        exit;
    }

    // Fast incremental single-row delete
    if ($action === 'delete_item') {
        $sheet_id = intval($_POST['sheet_id'] ?? 0);
        $db_id = intval($_POST['db_id'] ?? 0);
        if ($sheet_id <= 0 || $db_id <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid parameters']);
            exit;
        }
        $del = mysqli_prepare($con, "DELETE FROM stock_scan_sheet_items WHERE id = ? AND sheet_id = ? LIMIT 1");
        mysqli_stmt_bind_param($del, "ii", $db_id, $sheet_id);
        mysqli_stmt_execute($del);
        mysqli_stmt_close($del);
        recalcScanSheetTotals($con, $sheet_id);
        echo json_encode(['status' => 'success']);
        exit;
    }

    // Fast clear sheet
    if ($action === 'clear_sheet') {
        $sheet_id = intval($_POST['sheet_id'] ?? 0);
        if ($sheet_id <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid sheet ID']);
            exit;
        }
        $del = mysqli_prepare($con, "DELETE FROM stock_scan_sheet_items WHERE sheet_id = ?");
        mysqli_stmt_bind_param($del, "i", $sheet_id);
        mysqli_stmt_execute($del);
        mysqli_stmt_close($del);
        recalcScanSheetTotals($con, $sheet_id);
        echo json_encode(['status' => 'success']);
        exit;
    }

    // Transactional batch full-sheet save (fallback / recovery)
    if ($action === 'save_sheet') {
        $sheet_id = intval($_POST['sheet_id'] ?? 0);
        $items_json = $_POST['items'] ?? '[]';
        $items = json_decode($items_json, true);

        if ($sheet_id <= 0 || !is_array($items)) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid sheet payload']);
            exit;
        }

        mysqli_begin_transaction($con);
        try {
            $stmtDel = mysqli_prepare($con, "DELETE FROM stock_scan_sheet_items WHERE sheet_id = ?");
            mysqli_stmt_bind_param($stmtDel, "i", $sheet_id);
            mysqli_stmt_execute($stmtDel);
            mysqli_stmt_close($stmtDel);

            $totalSystemQty = 0.0;
            $totalScannedQty = 0;
            $chunks = array_chunk($items, 250, true);
            foreach ($chunks as $chunk) {
                $tuples = [];
                foreach ($chunk as $idx => $item) {
                    $iNum = mysqli_real_escape_string($con, (string)($item['item_number'] ?? ''));
                    $iName = mysqli_real_escape_string($con, (string)($item['name'] ?? ''));
                    $iCat = mysqli_real_escape_string($con, (string)($item['category'] ?? ''));
                    $iPrice = floatval($item['unit_price'] ?? 0);
                    $iAvail = floatval($item['available_qty'] ?? 0);
                    $iScanned = intval($item['scanned_qty'] ?? 0);
                    $iSort = intval($idx);
                    $tuples[] = "($sheet_id, '$iNum', '$iName', '$iCat', $iPrice, $iAvail, $iScanned, $iSort)";
                    $totalSystemQty += $iAvail;
                    $totalScannedQty += $iScanned;
                }
                if (!empty($tuples)) {
                    $sql = "INSERT INTO stock_scan_sheet_items (sheet_id, item_number, name, category, unit_price, available_qty, scanned_qty, sort_order) VALUES " . implode(',', $tuples);
                    if (!mysqli_query($con, $sql)) {
                        throw new Exception(mysqli_error($con));
                    }
                }
            }

            $totalItems = count($items);
            $stmtUpd = mysqli_prepare($con, "UPDATE stock_scan_sheets SET total_items = ?, total_system_qty = ?, total_scanned_qty = ?, updated_at = NOW() WHERE id = ?");
            mysqli_stmt_bind_param($stmtUpd, "idii", $totalItems, $totalSystemQty, $totalScannedQty, $sheet_id);
            mysqli_stmt_execute($stmtUpd);
            mysqli_stmt_close($stmtUpd);

            mysqli_commit($con);
            echo json_encode(['status' => 'success', 'saved_items' => $totalItems]);
        } catch (Throwable $e) {
            mysqli_rollback($con);
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }

    // Load sheet data
    if ($action === 'load_sheet') {
        $sheet_id = intval($_POST['sheet_id'] ?? 0);
        if ($sheet_id <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid sheet ID']);
            exit;
        }

        $stmt = mysqli_prepare($con, "SELECT * FROM stock_scan_sheets WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "i", $sheet_id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $sheet = mysqli_fetch_assoc($res);
        mysqli_stmt_close($stmt);

        if (!$sheet) {
            echo json_encode(['status' => 'error', 'message' => 'Sheet not found']);
            exit;
        }

        $stmt = mysqli_prepare($con, "SELECT id, item_number, name, category, unit_price, available_qty, scanned_qty, sort_order FROM stock_scan_sheet_items WHERE sheet_id = ? ORDER BY sort_order ASC, id ASC");
        mysqli_stmt_bind_param($stmt, "i", $sheet_id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $items = [];
        while ($row = mysqli_fetch_assoc($res)) {
            $items[] = $row;
        }
        mysqli_stmt_close($stmt);

        $items = attachLiveActualQty($con, $items);

        echo json_encode(['status' => 'success', 'sheet' => $sheet, 'items' => $items]);
        exit;
    }

    // Rename sheet
    if ($action === 'rename_sheet') {
        $sheet_id = intval($_POST['sheet_id'] ?? 0);
        $new_name = trim($_POST['sheet_name'] ?? '');
        if ($sheet_id <= 0 || $new_name === '') {
            echo json_encode(['status' => 'error', 'message' => 'Invalid parameters']);
            exit;
        }
        $stmt = mysqli_prepare($con, "UPDATE stock_scan_sheets SET sheet_name = ?, updated_at = NOW() WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "si", $new_name, $sheet_id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        echo json_encode(['status' => 'success']);
        exit;
    }

    // Create new sheet (from scanner page)
    if ($action === 'create_sheet') {
        $name = 'Scan Sheet - ' . date('d M Y, h:i A');
        $stmt = mysqli_prepare($con, "INSERT INTO stock_scan_sheets (sheet_name) VALUES (?)");
        mysqli_stmt_bind_param($stmt, "s", $name);
        mysqli_stmt_execute($stmt);
        $id = mysqli_insert_id($con);
        mysqli_stmt_close($stmt);
        echo json_encode(['status' => 'success', 'sheet_id' => $id, 'sheet_name' => $name]);
        exit;
    }
}

// ─── Sheet ID Handling for Page Rendering ───
$sheet_id = isset($_GET['sheet_id']) ? intval($_GET['sheet_id']) : 0;
$sheet_name = 'Untitled Scan Sheet';

if ($sheet_id > 0) {
    $stmt = mysqli_prepare($con, "SELECT id, sheet_name FROM stock_scan_sheets WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "i", $sheet_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    if ($row = mysqli_fetch_assoc($result)) {
        $sheet_name = $row['sheet_name'];
    } else {
        $sheet_id = 0;
    }
    mysqli_stmt_close($stmt);
}

if ($sheet_id === 0) {
    // Create new sheet and redirect
    $default_name = 'Scan Sheet - ' . date('d M Y, h:i A');
    $stmt = mysqli_prepare($con, "INSERT INTO stock_scan_sheets (sheet_name) VALUES (?)");
    mysqli_stmt_bind_param($stmt, "s", $default_name);
    mysqli_stmt_execute($stmt);
    $sheet_id = mysqli_insert_id($con);
    mysqli_stmt_close($stmt);
    header("Location: stock_scan.php?sheet_id=" . $sheet_id);
    exit;
}

// Preload sheet items inline during SSR to avoid extra AJAX round-trip on load
$preloaded_items = [];
$stmtPre = mysqli_prepare($con, "SELECT id, item_number, name, category, unit_price, available_qty, scanned_qty, sort_order FROM stock_scan_sheet_items WHERE sheet_id = ? ORDER BY sort_order ASC, id ASC");
if ($stmtPre) {
    mysqli_stmt_bind_param($stmtPre, "i", $sheet_id);
    mysqli_stmt_execute($stmtPre);
    $resPre = mysqli_stmt_get_result($stmtPre);
    while ($rPre = mysqli_fetch_assoc($resPre)) {
        $preloaded_items[] = $rPre;
    }
    mysqli_stmt_close($stmtPre);
}
$preloaded_items = attachLiveActualQty($con, $preloaded_items);
$preloaded_items_json = json_encode($preloaded_items, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Stock Scan Sheet - Srishringarr POS</title>

    <!-- Font Awesome & Google Fonts -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">

    <!-- SheetJS for Excel Export (deferred so it never blocks first paint) -->
    <script defer src="https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js"></script>

    <style>
        :root {
            --sheet-green: #0f9d58;
            --sheet-dark-green: #0b8043;
            --sheet-border: #d0d7de;
            --sheet-header-bg: #f6f8fa;
            --sheet-row-hover: #f2f7fe;
            --text-dark: #1f2328;
            --text-muted: #656d76;
            --accent-blue: #0969da;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: 'Inter', system-ui, -apple-system, sans-serif;
            background-color: #f6f8fa;
            color: var(--text-dark);
            height: 100vh;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        /* Top Google Sheet Header Bar */
        .header-bar {
            background-color: #ffffff;
            border-bottom: 1px solid var(--sheet-border);
            padding: 10px 18px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
        }

        .brand-section {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .sheet-icon {
            background-color: var(--sheet-green);
            color: white;
            padding: 8px 10px;
            border-radius: 6px;
            font-size: 18px;
        }

        .title-container h1 {
            font-size: 18px;
            font-weight: 600;
            color: var(--text-dark);
        }

        .title-container p {
            font-size: 12px;
            color: var(--text-muted);
        }

        .header-actions {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 7px 14px;
            font-size: 13px;
            font-weight: 500;
            border-radius: 6px;
            border: 1px solid #d0d7de;
            background: white;
            color: var(--text-dark);
            cursor: pointer;
            transition: all 0.15s ease;
        }

        .btn:hover {
            background-color: #f3f4f6;
            border-color: #b1b8c0;
        }

        .btn-blue {
            background-color: var(--accent-blue);
            color: white;
            border-color: var(--accent-blue);
        }

        .btn-blue:hover {
            background-color: #0856b6;
        }

        /* Toolbar & Barcode Scanner Bar */
        .toolbar {
            background-color: #ffffff;
            border-bottom: 1px solid var(--sheet-border);
            padding: 8px 18px;
            display: flex;
            align-items: center;
            gap: 16px;
            flex-wrap: wrap;
        }

        .scanner-box {
            display: flex;
            align-items: center;
            background: #e6f4ea;
            border: 2px solid var(--sheet-green);
            border-radius: 8px;
            padding: 6px 12px;
            width: 380px;
            transition: all 0.2s ease;
        }

        .scanner-box:focus-within {
            box-shadow: 0 0 0 3px rgba(15, 157, 88, 0.25);
        }

        .scanner-box i {
            color: var(--sheet-green);
            font-size: 18px;
            margin-right: 10px;
        }

        .scanner-input {
            border: none;
            outline: none;
            background: transparent;
            font-family: 'Inter', system-ui, -apple-system, sans-serif;
            font-variant-numeric: tabular-nums;
            font-size: 15px;
            font-weight: 700;
            width: 100%;
            color: var(--text-dark);
        }

        .scanner-shortcut-tag {
            font-size: 10px;
            background: #ceead6;
            color: #0d652d;
            padding: 2px 6px;
            border-radius: 4px;
            font-weight: 600;
        }

        .search-box {
            display: flex;
            align-items: center;
            background: #f6f8fa;
            border: 1px solid #d0d7de;
            border-radius: 6px;
            padding: 4px 10px;
            width: 260px;
        }

        .search-box i {
            color: var(--text-muted);
            margin-right: 8px;
            font-size: 13px;
        }

        .search-input {
            border: none;
            outline: none;
            background: transparent;
            font-size: 13px;
            width: 100%;
        }

        .stats-summary {
            margin-left: auto;
            display: flex;
            gap: 12px;
            font-size: 12px;
        }

        .stat-badge {
            background: #f6f8fa;
            border: 1px solid #e1e4e8;
            padding: 4px 12px;
            border-radius: 20px;
            font-weight: 500;
            color: var(--text-muted);
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .stat-badge strong {
            color: var(--text-dark);
            font-weight: 700;
        }

        /* Sheet Table Container */
        .sheet-container {
            flex: 1;
            overflow: auto;
            background-color: #ffffff;
            position: relative;
        }

        table.sheet-grid {
            border-collapse: separate;
            border-spacing: 0;
            width: 100%;
            table-layout: fixed;
            font-size: 13px;
            font-family: 'Inter', sans-serif;
        }
        table.sheet-grid tbody tr {
            contain: style;
        }

        /* Excel Header Styling */
        table.sheet-grid tr.col-letter-row th {
            background-color: #eaeef2;
            color: #484f58;
            font-weight: 700;
            font-size: 11px;
            text-align: center;
            padding: 4px;
            height: 24px;
            border-right: 1px solid var(--sheet-border);
            border-bottom: 1px solid #d8dee4;
            position: sticky;
            top: 0;
            z-index: 16;
            user-select: none;
        }

        table.sheet-grid tr.col-title-row th {
            background-color: var(--sheet-header-bg);
            color: var(--text-dark);
            font-weight: 600;
            font-size: 12px;
            padding: 6px 10px;
            height: 28px;
            border-right: 1px solid var(--sheet-border);
            border-bottom: 1px solid #cbd5e1;
            position: sticky;
            top: 24px;
            z-index: 15;
            user-select: none;
            text-align: left;
        }

        table.sheet-grid tr.col-title-row th[rowspan="2"] {
            border-bottom: 2px solid #b1b8c0;
            vertical-align: middle;
        }

        table.sheet-grid tr.col-subtitle-row th {
            background-color: #f1f5f9;
            color: #334155;
            font-weight: 600;
            font-size: 11px;
            padding: 4px 8px;
            height: 26px;
            border-right: 1px solid var(--sheet-border);
            border-bottom: 2px solid #b1b8c0;
            position: sticky;
            top: 52px;
            z-index: 14;
            user-select: none;
            text-align: right;
            white-space: nowrap;
        }

        /* Column Filter Row */
        table.sheet-grid tr.col-filter-row th {
            background-color: #fff8e1;
            padding: 4px 6px;
            border-right: 1px solid var(--sheet-border);
            border-bottom: 2px solid #e0c860;
            position: sticky;
            top: 78px;
            z-index: 13;
        }

        td.col-actual-changed {
            background-color: #f8fafc;
            color: #0f172a;
        }

        .actual-drift-dot {
            display: inline-block;
            width: 6px;
            height: 6px;
            border-radius: 9999px;
            background-color: #475569;
            margin-right: 5px;
            vertical-align: middle;
        }

        .col-filter-input {
            width: 100%;
            padding: 4px 8px;
            font-size: 12px;
            font-family: 'Inter', sans-serif;
            border: 1px solid #ddd;
            border-radius: 4px;
            background: #ffffff;
            color: var(--text-dark);
            outline: none;
            transition: border-color 0.15s ease, box-shadow 0.15s ease;
        }

        .col-filter-input::placeholder {
            color: #b0a060;
            font-style: italic;
        }

        .col-filter-input:focus {
            border-color: #d4a017;
            box-shadow: 0 0 0 2px rgba(212, 160, 23, 0.2);
        }

        .col-filter-input:not(:placeholder-shown) {
            background-color: #fffde7;
            border-color: #d4a017;
        }

        table.sheet-grid th.col-row-no {
            width: 50px;
            text-align: center !important;
            background: #e1e5ea !important;
            left: 0;
            z-index: 15 !important;
        }

        table.sheet-grid td {
            padding: 6px 12px;
            border-right: 1px solid var(--sheet-border);
            border-bottom: 1px solid var(--sheet-border);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            height: 34px;
        }

        table.sheet-grid td.cell-row-no {
            background-color: var(--sheet-header-bg);
            color: var(--text-muted);
            text-align: center;
            font-family: 'Inter', system-ui, -apple-system, sans-serif;
            font-variant-numeric: tabular-nums;
            font-size: 11px;
            font-weight: 600;
            position: sticky;
            left: 0;
            z-index: 5;
            border-right: 2px solid #d8dee4;
        }

        table.sheet-grid tr:hover td {
            background-color: var(--sheet-row-hover);
        }

        table.sheet-grid tr.row-just-scanned td {
            animation: pulseGreen 1s cubic-bezier(0.4, 0, 0.2, 1);
        }

        @keyframes pulseGreen {
            0% { background-color: #a8dab5; }
            100% { background-color: #e6f4ea; }
        }

        .mono {
            font-family: 'Inter', system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            font-variant-numeric: tabular-nums;
            font-feature-settings: "tnum" 1;
        }

        .scanned-input {
            width: 85px;
            padding: 4px 8px;
            border: 1px solid #0969da;
            background-color: #f0f7ff;
            border-radius: 4px;
            font-family: 'Inter', system-ui, -apple-system, sans-serif;
            font-variant-numeric: tabular-nums;
            font-weight: 700;
            text-align: center;
            font-size: 14px;
            color: #0969da;
        }

        .scanned-input:focus {
            outline: none;
            border-color: var(--sheet-green);
            background-color: #ffffff;
            box-shadow: 0 0 0 2px rgba(15, 157, 88, 0.3);
            color: var(--text-dark);
        }

        /* Delete Button */
        .btn-delete {
            background: transparent;
            border: none;
            color: #cf222e;
            cursor: pointer;
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 13px;
            transition: all 0.15s ease;
        }

        .btn-delete:hover {
            background-color: #ffebe9;
            color: #a40e26;
        }

        .empty-placeholder {
            text-align: center;
            padding: 80px 20px;
            color: var(--text-muted);
        }

        .empty-placeholder i {
            font-size: 54px;
            color: #d0d7de;
            margin-bottom: 14px;
        }

        /* Toast Notifications */
        .toast-container {
            position: fixed;
            bottom: 20px;
            right: 20px;
            z-index: 1000;
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .toast {
            background: #24292f;
            color: white;
            padding: 12px 20px;
            border-radius: 6px;
            font-size: 14px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15);
            display: flex;
            align-items: center;
            gap: 10px;
            animation: slideUp 0.2s ease-out;
        }

        .toast-success { border-left: 4px solid var(--sheet-green); }
        .toast-error { border-left: 4px solid #cf222e; }

        @keyframes slideUp {
            from { transform: translateY(20px); opacity: 0; }
            to { transform: translateY(0); opacity: 1; }
        }

        /* Save Status Indicator */
        .save-status {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 11px;
            font-weight: 500;
            padding: 3px 10px;
            border-radius: 12px;
            transition: all 0.3s ease;
            white-space: nowrap;
        }

        .save-status.saving {
            color: #b45309;
            background: #fef3c7;
        }

        .save-status.saved {
            color: #047857;
            background: #d1fae5;
        }

        .save-status.error {
            color: #dc2626;
            background: #fee2e2;
        }

        .save-spinner {
            width: 12px;
            height: 12px;
            border: 2px solid #fbbf24;
            border-top-color: transparent;
            border-radius: 50%;
            animation: spin 0.6s linear infinite;
        }

        @keyframes spin { to { transform: rotate(360deg); } }

        /* Editable Sheet Name */
        .sheet-name-input {
            border: 1px solid transparent;
            background: transparent;
            font-size: 18px;
            font-weight: 600;
            font-family: 'Inter', sans-serif;
            color: var(--text-dark);
            padding: 2px 8px;
            border-radius: 4px;
            outline: none;
            max-width: 360px;
            width: 100%;
            transition: all 0.15s ease;
        }

        .sheet-name-input:hover {
            border-color: #d0d7de;
            background: #f6f8fa;
        }

        .sheet-name-input:focus {
            border-color: #0969da;
            background: #ffffff;
            box-shadow: 0 0 0 2px rgba(9, 105, 218, 0.2);
        }

        .btn-back {
            background: transparent;
            border: 1px solid #d0d7de;
            color: var(--text-muted);
            padding: 6px 10px;
            border-radius: 6px;
            cursor: pointer;
            font-size: 14px;
            transition: all 0.15s ease;
            display: flex;
            align-items: center;
        }

        .btn-back:hover {
            background: #f3f4f6;
            color: var(--text-dark);
        }

        /* Print Media Styles */
        @media print {
            .header-bar, .toolbar, .toast-container, .btn-action {
                display: none !important;
            }
            body { background: white; height: auto; overflow: visible; }
            .sheet-container { overflow: visible; }
            table.sheet-grid th, table.sheet-grid td { border: 1px solid #000 !important; font-size: 10pt; }
        }
    </style>
</head>

<body>

    <!-- Top Header Bar -->
    <div class="header-bar">
        <div class="brand-section">
            <button class="btn-back" onclick="window.location.href='stock_scan_records.php'" title="Back to Records">
                <i class="fa-solid fa-arrow-left"></i>
            </button>
            <div class="sheet-icon"><i class="fa-solid fa-file-excel"></i></div>
            <div class="title-container">
                <input type="text" class="sheet-name-input" id="sheetNameInput" 
                       value="<?php echo htmlspecialchars($sheet_name); ?>" 
                       placeholder="Untitled Scan Sheet"
                       onblur="renameSheet()" 
                       onkeydown="if(event.key==='Enter'){this.blur();}">
                <p>
                    <span class="save-status saved" id="saveStatus">
                        <i class="fa-solid fa-cloud-check"></i> Saved
                    </span>
                    &bull; Sheet #<?php echo $sheet_id; ?>
                </p>
            </div>
        </div>
        <div class="header-actions">
            <button class="btn btn-blue" onclick="exportToExcel()">
                <i class="fa-solid fa-file-export"></i> Export Excel
            </button>
            <button class="btn" onclick="exportToCSV()">
                <i class="fa-solid fa-file-csv"></i> CSV
            </button>
            <button class="btn" onclick="window.print()">
                <i class="fa-solid fa-print"></i> Print
            </button>
            <button class="btn" onclick="clearSheet()">
                <i class="fa-solid fa-rotate-left"></i> Clear Sheet
            </button>
        </div>
    </div>

    <!-- Toolbar with Barcode Reader Input & Search -->
    <div class="toolbar">
        <div class="scanner-box">
            <i class="fa-solid fa-barcode"></i>
            <input type="text" id="barcode_input" class="scanner-input" placeholder="Scan or enter item_number..." autofocus autocomplete="off">
            <span class="scanner-shortcut-tag">Ctrl+B</span>
        </div>

        <div class="search-box">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input type="text" id="search_input" class="search-input" placeholder="Filter sheet SKU, barcode...">
        </div>

        <div class="stats-summary">
            <div class="stat-badge">Scanned Rows: <strong id="stat_total_items">0</strong></div>
            <div class="stat-badge">Actual Qty: <strong id="stat_actual_qty">0</strong></div>
            <div class="stat-badge">Diff Qty (stock.php): <strong id="stat_stock_diff_qty" style="color: #334155;">0</strong></div>
            <div class="stat-badge">Scanned Time Qty: <strong id="stat_system_qty">0</strong></div>
            <div class="stat-badge">Scanned Qty: <strong id="stat_scanned_qty" style="color: var(--sheet-green);">0</strong></div>
            <div class="stat-badge">Available - Scanned: <strong id="stat_diff_qty" style="color: #d97706;">0</strong></div>
        </div>
    </div>

    <!-- Spreadsheet Data Container -->
    <div class="sheet-container">
        <table class="sheet-grid" id="stockTable">
            <colgroup>
                <col style="width: 44px;">
                <col style="width: 14%;">
                <col style="width: 8%;">
                <col style="width: 12%;">
                <col style="width: 8%;">
                <col style="width: 8%;">
                <col style="width: 8%;">
                <col style="width: 9%;">
                <col style="width: 9%;">
                <col style="width: 10%;">
                <col style="width: 50px;">
            </colgroup>
            <thead>
                <!-- Row 1: Excel Column Letters -->
                <tr class="col-letter-row">
                    <th class="col-row-no">#</th>
                    <th>A</th>
                    <th>B</th>
                    <th>C</th>
                    <th>D</th>
                    <th>E</th>
                    <th>F</th>
                    <th>G</th>
                    <th>H</th>
                    <th>I</th>
                    <th class="btn-action"></th>
                </tr>
                <!-- Row 2: Table Column Titles (Available Qty spans Actual + Diff Qty + Scanned Time) -->
                <tr class="col-title-row">
                    <th class="col-row-no" rowspan="2"></th>
                    <th rowspan="2">SKU / Item Code</th>
                    <th rowspan="2">Barcode #</th>
                    <th rowspan="2">Category</th>
                    <th rowspan="2" style="text-align: right;">Price (₹)</th>
                    <th colspan="3" style="text-align: center;">Available Qty</th>
                    <th rowspan="2" style="text-align: center;">Scanned Qty</th>
                    <th rowspan="2" style="text-align: right;">Available - Scanned</th>
                    <th rowspan="2" class="btn-action" style="text-align: center;">Action</th>
                </tr>
                <!-- Row 2b: Sub-columns under Available Qty -->
                <tr class="col-subtitle-row">
                    <th title="Live quantity from phppos_items right now">Actual</th>
                    <th title="Difference Qty from reports/stock.php = |Total Qty - Sold Qty|">Diff Qty</th>
                    <th title="Snapshot quantity saved when this item was scanned">Scanned Time</th>
                </tr>
                <!-- Row 3: Column Filters -->
                <tr class="col-filter-row">
                    <th class="col-row-no" style="background: #fff8e1;">
                        <i class="fa-solid fa-filter" style="color: #c9a825; font-size: 11px;" title="Column filters"></i>
                    </th>
                    <th><input type="text" class="col-filter-input" data-col="sku" placeholder="Filter SKU..." autocomplete="off"></th>
                    <th><input type="text" class="col-filter-input" data-col="barcode" placeholder="Filter Barcode..." autocomplete="off"></th>
                    <th><input type="text" class="col-filter-input" data-col="category" placeholder="Filter Category..." autocomplete="off"></th>
                    <th><input type="text" class="col-filter-input" data-col="price" placeholder="Filter Price..." autocomplete="off"></th>
                    <th><input type="text" class="col-filter-input" data-col="actualqty" placeholder="Filter Actual..." autocomplete="off"></th>
                    <th><input type="text" class="col-filter-input" data-col="stockdiff" placeholder="Filter Diff..." autocomplete="off"></th>
                    <th><input type="text" class="col-filter-input" data-col="availqty" placeholder="Filter Scan Qty..." autocomplete="off"></th>
                    <th><input type="text" class="col-filter-input" data-col="scannedqty" placeholder="Filter Scanned..." autocomplete="off"></th>
                    <th><input type="text" class="col-filter-input" data-col="diffqty" placeholder="Filter Diff..." autocomplete="off"></th>
                    <th class="btn-action" style="text-align: center;">
                        <button class="btn-delete" onclick="clearAllColumnFilters()" title="Clear all filters" style="color: #c9a825;">
                            <i class="fa-solid fa-filter-circle-xmark"></i>
                        </button>
                    </th>
                </tr>
            </thead>
            <tbody id="tableBody">
                <tr id="emptyRow">
                    <td colspan="11">
                        <div class="empty-placeholder">
                            <i class="fa-solid fa-barcode"></i>
                            <h3>Ready for Barcode Scanning</h3>
                            <p style="font-size: 13px; margin-top: 4px;">
                                Scan or enter <code>phppos_items.item_number</code> or SKU barcode in the green box above to fetch and add item to this audit sheet.
                            </p>
                        </div>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <!-- Toast Notification Container -->
    <div class="toast-container" id="toastContainer"></div>

    <script>
        const currentSheetId = <?php echo $sheet_id; ?>;
        const PRELOADED_ITEMS = <?php echo $preloaded_items_json ?: '[]'; ?>;

        let rowCounter = 0;
        let rowsList = [];             // Ordered array of row state objects
        const rowById = new Map();     // rid -> rowObj
        let scannedMap = Object.create(null); // clean lowercase sku/barcode -> rid

        let filterTimer = null;
        let renderToken = 0;
        let isLoadingSheet = false;

        // Serialized incremental persistence state
        const pendingUpserts = new Set(); // Set<rid>
        const pendingDeletes = [];        // Array<dbId>
        let pendingClear = false;
        let syncTimer = null;
        let syncInFlight = false;
        let syncWaiters = [];

        // Cached stat DOM elements
        let elStatTotal, elStatActual, elStatStockDiff, elStatSys, elStatScanned, elStatDiff, elTbody, elBarcodeInput, elSearchInput;

        // Lazy-init AudioContext on first user beep (avoids idle overhead)
        let audioCtx = null;
        function getAudioCtx() {
            if (!audioCtx && (window.AudioContext || window.webkitAudioContext)) {
                audioCtx = new (window.AudioContext || window.webkitAudioContext)();
            }
            return audioCtx;
        }

        function playBeep(freq = 880, type = 'sine', duration = 0.08) {
            try {
                const ctx = getAudioCtx();
                if (!ctx) return;
                if (ctx.state === 'suspended') ctx.resume();
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.type = type;
                osc.frequency.setValueAtTime(freq, ctx.currentTime);
                gain.gain.setValueAtTime(0.15, ctx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.00001, ctx.currentTime + duration);
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start();
                osc.stop(ctx.currentTime + duration);
            } catch (e) {}
        }

        function playErrorBeep() {
            playBeep(300, 'sawtooth', 0.15);
            setTimeout(() => playBeep(220, 'sawtooth', 0.15), 100);
        }

        // Shortcuts: Ctrl+B to focus scanner input
        document.addEventListener('keydown', function (e) {
            if (e.ctrlKey && (e.key === 'b' || e.key === 'B')) {
                e.preventDefault();
                if (elBarcodeInput) {
                    elBarcodeInput.focus();
                    elBarcodeInput.select();
                }
            }
        });

        // Warn only if background save queue has pending work
        window.addEventListener('beforeunload', function (e) {
            if (syncInFlight || pendingUpserts.size > 0 || pendingDeletes.length > 0 || pendingClear) {
                e.preventDefault();
                e.returnValue = '';
            }
        });

        document.addEventListener('DOMContentLoaded', function () {
            elStatTotal = document.getElementById('stat_total_items');
            elStatActual = document.getElementById('stat_actual_qty');
            elStatStockDiff = document.getElementById('stat_stock_diff_qty');
            elStatSys = document.getElementById('stat_system_qty');
            elStatScanned = document.getElementById('stat_scanned_qty');
            elStatDiff = document.getElementById('stat_diff_qty');
            elTbody = document.getElementById('tableBody');
            elBarcodeInput = document.getElementById('barcode_input');
            elSearchInput = document.getElementById('search_input');

            // Barcode Machine Reader Handler
            elBarcodeInput.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    const code = this.value.trim();
                    if (code !== '') {
                        handleItemNumberInput(code);
                        this.value = '';
                    }
                }
            });

            // Debounced live Search & Column filter listeners (prevents keystroke stutter on large sheets)
            elSearchInput.addEventListener('input', scheduleFilter);
            document.querySelectorAll('.col-filter-input').forEach(input => {
                input.addEventListener('input', scheduleFilter);
            });

            // Single delegated event handlers for the entire table body (replaces 1,500+ inline handlers)
            elTbody.addEventListener('focusin', function (e) {
                if (e.target && e.target.classList.contains('scanned-input')) {
                    e.target.select();
                }
            });

            elTbody.addEventListener('change', function (e) {
                if (e.target && e.target.classList.contains('scanned-input')) {
                    const tr = e.target.closest('tr');
                    const rid = tr ? parseInt(tr.dataset.rid || '0', 10) : 0;
                    if (rid > 0) updateRowScanned(rid, e.target.value);
                }
            });

            elTbody.addEventListener('click', function (e) {
                const delBtn = e.target ? e.target.closest('.btn-delete') : null;
                if (delBtn) {
                    const tr = delBtn.closest('tr');
                    const rid = tr ? parseInt(tr.dataset.rid || '0', 10) : 0;
                    if (rid > 0) deleteRow(rid);
                }
            });

            // Render SSR preloaded items cleanly without blocking the UI thread
            if (Array.isArray(PRELOADED_ITEMS) && PRELOADED_ITEMS.length > 0) {
                renderBulkItemsNonBlocking(PRELOADED_ITEMS);
                updateSaveStatus('saved');
            } else if (currentSheetId > 0) {
                updateSaveStatus('saved');
            }
        });

        function renderDiffHtml(diff) {
            const num = parseFloat(diff.toFixed(2));
            if (num === 0) return '<span style="color: #059669; font-weight: 600;">0</span>';
            if (num > 0) return `<span style="color: #d97706; font-weight: 600;">+${num}</span>`;
            return `<span style="color: #dc2626; font-weight: 600;">${num}</span>`;
        }

        function createRowState(item, initialScanned, dbId = 0) {
            rowCounter++;
            const rid = rowCounter;
            const sku = String(item.name || '');
            const itemNumber = String(item.item_number || '');
            const category = String(item.category || '');
            const unitPriceNum = parseFloat(item.unit_price || 0) || 0;
            const priceStr = unitPriceNum.toFixed(2);
            const availQty = parseFloat(item.quantity !== undefined ? item.quantity : (item.available_qty || 0)) || 0;
            const actualQty = item.actual_qty !== undefined ? (parseFloat(item.actual_qty) || 0) : availQty;
            const actualFound = item.actual_found !== undefined ? (parseInt(item.actual_found, 10) === 1) : true;
            const stockDiffQty = parseFloat(item.stock_diff_qty || 0) || 0;
            const stockTotalQty = parseFloat(item.stock_total_qty || 0) || 0;
            const stockSoldQty = parseFloat(item.stock_sold_qty || 0) || 0;
            const stockApprovalQty = parseFloat(item.stock_approval_qty || 0) || 0;
            const stockRentQty = parseFloat(item.stock_rent_qty || 0) || 0;
            const stockPurchaseQty = parseFloat(item.stock_purchase_qty || 0) || 0;
            const scannedQty = Math.max(0, parseInt(initialScanned, 10) || 0);
            const diffQty = parseFloat((availQty - scannedQty).toFixed(2));

            const skuL = sku.toLowerCase();
            const barcodeL = itemNumber.toLowerCase();
            const catL = category.toLowerCase();

            if (skuL) scannedMap[skuL] = rid;
            if (barcodeL) scannedMap[barcodeL] = rid;

            const rowObj = {
                rid,
                dbId: parseInt(dbId, 10) || 0,
                sku,
                itemNumber,
                category,
                unitPriceNum,
                priceStr,
                actualQty,
                actualFound,
                stockDiffQty,
                stockTotalQty,
                stockSoldQty,
                stockApprovalQty,
                stockRentQty,
                stockPurchaseQty,
                availQty,
                availStr: String(availQty),
                scannedQty,
                diffQty,
                _skuL: skuL,
                _barcodeL: barcodeL,
                _catL: catL,
                _priceL: priceStr.toLowerCase(),
                _actualL: String(actualQty).toLowerCase(),
                _stockDiffL: String(stockDiffQty).toLowerCase(),
                _availL: String(availQty).toLowerCase(),
                _scannedL: String(scannedQty),
                _diffL: (diffQty > 0 ? '+' : '') + String(diffQty),
                _hidden: false,
                trEl: null
            };
            rowById.set(rid, rowObj);
            rowsList.push(rowObj);
            return rowObj;
        }

        function buildRowTr(rowObj, visualIdx) {
            const tr = document.createElement('tr');
            tr.id = 'row_' + rowObj.rid;
            tr.dataset.rid = String(rowObj.rid);
            if (rowObj._hidden) tr.style.display = 'none';

            const changed = rowObj.actualFound && rowObj.actualQty !== rowObj.availQty;
            const actualClass = changed ? 'mono col-actual-qty col-actual-changed' : 'mono col-actual-qty';
            const actualTitle = !rowObj.actualFound
                ? 'Item not found in live phppos_items; showing scanned-time qty'
                : (changed ? `Live POS qty changed since scan (was ${rowObj.availQty})` : 'Live POS qty matches scanned-time qty');
            const actualInner = changed
                ? `<span class="actual-drift-dot"></span>${rowObj.actualQty}`
                : `${rowObj.actualQty}`;

            const stockDiffTitle = rowObj.actualFound
                ? `stock.php Difference Qty = |Total ${rowObj.stockTotalQty} - Sold ${rowObj.stockSoldQty}| (Purchase: ${rowObj.stockPurchaseQty}, Approval: ${rowObj.stockApprovalQty}, Rent: ${rowObj.stockRentQty})`
                : 'Item not found in live phppos_items';
            const stockDiffDisplay = rowObj.actualFound ? `${rowObj.stockDiffQty}` : '-';

            tr.innerHTML =
                `<td class="cell-row-no">${visualIdx}</td>` +
                `<td class="mono" style="font-weight: 600; color: #0969da;" title="${escapeHtml(rowObj.sku)}">${escapeHtml(rowObj.sku)}</td>` +
                `<td class="mono" style="font-weight: 600;" title="${escapeHtml(rowObj.itemNumber)}">${escapeHtml(rowObj.itemNumber)}</td>` +
                `<td title="${escapeHtml(rowObj.category)}">${escapeHtml(rowObj.category)}</td>` +
                `<td class="mono" style="text-align: right;">${rowObj.priceStr}</td>` +
                `<td class="${actualClass}" style="text-align: right; font-weight: 600;" title="${escapeHtml(actualTitle)}">${actualInner}</td>` +
                `<td class="mono col-stock-diff" style="text-align: right; font-weight: 600; color: #334155;" title="${escapeHtml(stockDiffTitle)}">${stockDiffDisplay}</td>` +
                `<td class="mono col-qty" style="text-align: right; font-weight: 600; color: #475569;" title="Quantity saved when scanned">${rowObj.availQty}</td>` +
                `<td class="mono" style="text-align: center;"><input type="number" class="scanned-input" value="${rowObj.scannedQty}" min="0"></td>` +
                `<td class="mono col-diff" style="text-align: right; font-weight: 600;">${renderDiffHtml(rowObj.diffQty)}</td>` +
                `<td class="btn-action" style="text-align: center;"><button type="button" class="btn-delete" title="Delete row"><i class="fa-solid fa-trash-can"></i></button></td>`;

            rowObj.trEl = tr;
            return tr;
        }

        // Progressive non-blocking chunk renderer using DocumentFragment + rAF
        function renderBulkItemsNonBlocking(items) {
            const token = ++renderToken;
            isLoadingSheet = true;

            rowsList = [];
            rowById.clear();
            scannedMap = Object.create(null);
            rowCounter = 0;

            for (let i = 0; i < items.length; i++) {
                const it = items[i];
                createRowState({
                    name: it.name || '',
                    item_number: it.item_number || '',
                    category: it.category || '',
                    unit_price: it.unit_price || 0,
                    quantity: it.available_qty !== undefined ? it.available_qty : (it.quantity || 0),
                    actual_qty: it.actual_qty !== undefined ? it.actual_qty : (it.available_qty !== undefined ? it.available_qty : (it.quantity || 0)),
                    actual_found: it.actual_found !== undefined ? it.actual_found : 1,
                    stock_diff_qty: it.stock_diff_qty || 0,
                    stock_total_qty: it.stock_total_qty || 0,
                    stock_sold_qty: it.stock_sold_qty || 0,
                    stock_approval_qty: it.stock_approval_qty || 0,
                    stock_rent_qty: it.stock_rent_qty || 0,
                    stock_purchase_qty: it.stock_purchase_qty || 0
                }, it.scanned_qty !== undefined ? it.scanned_qty : 1, it.id || 0);
            }

            // Compute and display totals immediately from in-memory array (< 0.2ms)
            calculateTotals();

            elTbody.innerHTML = '';
            const FIRST_CHUNK = 120;
            const NEXT_CHUNK = 250;
            let cursor = 0;

            function appendBatch(limit) {
                if (token !== renderToken) return;
                const end = Math.min(cursor + limit, rowsList.length);
                const frag = document.createDocumentFragment();
                for (; cursor < end; cursor++) {
                    frag.appendChild(buildRowTr(rowsList[cursor], cursor + 1));
                }
                elTbody.appendChild(frag);

                if (cursor < rowsList.length) {
                    requestAnimationFrame(() => appendBatch(NEXT_CHUNK));
                } else {
                    isLoadingSheet = false;
                }
            }

            appendBatch(FIRST_CHUNK);
            if (cursor >= rowsList.length) {
                isLoadingSheet = false;
            }
        }

        // Handle item_number scan / input
        function handleItemNumberInput(code) {
            const cleanCode = code.toLowerCase();

            // 1. Check if item is already present in sheet (O(1) hash lookup)
            const existingRid = scannedMap[cleanCode];
            if (existingRid && rowById.has(existingRid)) {
                const rowObj = rowById.get(existingRid);
                incrementScan(existingRid);
                playBeep(880, 'sine', 0.1);
                if (rowObj.trEl) {
                    rowObj.trEl.classList.remove('row-just-scanned');
                    void rowObj.trEl.offsetWidth;
                    rowObj.trEl.classList.add('row-just-scanned');
                    rowObj.trEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
                showToast(`Scanned again: <strong>${escapeHtml(rowObj.sku)}</strong> (Item #${escapeHtml(rowObj.itemNumber)})`, 'success');
                elBarcodeInput.focus();
                return;
            }

            // 2. Fetch item from phppos_items
            fetchItemFromDB(code);
        }

        function fetchItemFromDB(itemNumber) {
            const formData = new FormData();
            formData.append('action', 'get_item');
            formData.append('item_number', itemNumber);

            fetch('stock_scan.php', { method: 'POST', body: formData })
                .then(res => res.text())
                .then(text => {
                    const data = parseSafeJson(text);
                    if (data.status === 'success' && data.data) {
                        addItemRowToSheet(data.data, 1);
                        playBeep(880, 'sine', 0.1);
                        showToast(`Loaded: <strong>${escapeHtml(data.data.name)}</strong> (Available Qty: ${data.data.quantity})`, 'success');
                    } else {
                        playErrorBeep();
                        showToast(escapeHtml(data.message || `item_number '${itemNumber}' not found!`), 'error');
                    }
                })
                .catch(err => {
                    playErrorBeep();
                    showToast('Error querying item from database', 'error');
                    console.error(err);
                })
                .finally(() => {
                    elBarcodeInput.focus();
                });
        }

        // Append single newly scanned item to sheet
        function addItemRowToSheet(item, initialScanned = 1) {
            const emptyRow = document.getElementById('emptyRow');
            if (emptyRow) emptyRow.remove();

            const rowObj = createRowState(item, initialScanned, 0);
            const tr = buildRowTr(rowObj, rowsList.length);
            elTbody.appendChild(tr);

            tr.classList.add('row-just-scanned');
            tr.scrollIntoView({ behavior: 'smooth', block: 'center' });

            // Check against active filters if any are typed
            if (hasActiveFilters()) {
                applyRowFilterSingle(rowObj, collectActiveFilters());
            }

            calculateTotals();
            queueItemUpsert(rowObj.rid);
        }

        function incrementScan(rid) {
            const rowObj = rowById.get(rid);
            if (!rowObj) return;

            rowObj.scannedQty++;
            syncRowComputedFields(rowObj);
            calculateTotals();
            queueItemUpsert(rid);
        }

        function updateRowScanned(rid, value) {
            const rowObj = rowById.get(rid);
            if (!rowObj) return;

            let scannedVal = parseInt(value, 10) || 0;
            if (scannedVal < 0) scannedVal = 0;

            rowObj.scannedQty = scannedVal;
            syncRowComputedFields(rowObj);
            calculateTotals();
            queueItemUpsert(rid);
        }

        function syncRowComputedFields(rowObj) {
            rowObj.diffQty = parseFloat((rowObj.availQty - rowObj.scannedQty).toFixed(2));
            rowObj._scannedL = String(rowObj.scannedQty);
            rowObj._diffL = (rowObj.diffQty > 0 ? '+' : '') + String(rowObj.diffQty);

            if (rowObj.trEl) {
                const input = rowObj.trEl.querySelector('.scanned-input');
                if (input && input.value !== rowObj._scannedL) {
                    input.value = rowObj._scannedL;
                }
                const diffCell = rowObj.trEl.querySelector('.col-diff');
                if (diffCell) {
                    diffCell.innerHTML = renderDiffHtml(rowObj.diffQty);
                }
            }
        }

        function deleteRow(rid) {
            const rowObj = rowById.get(rid);
            if (!rowObj) return;

            const idx = rowsList.indexOf(rowObj);
            if (idx !== -1) rowsList.splice(idx, 1);

            if (rowObj._skuL && scannedMap[rowObj._skuL] === rid) delete scannedMap[rowObj._skuL];
            if (rowObj._barcodeL && scannedMap[rowObj._barcodeL] === rid) delete scannedMap[rowObj._barcodeL];
            rowById.delete(rid);
            pendingUpserts.delete(rid);

            if (rowObj.trEl) rowObj.trEl.remove();

            // Update serial numbers only from deleted index onward (fast, avoids touching earlier rows)
            for (let i = Math.max(0, idx); i < rowsList.length; i++) {
                const r = rowsList[i];
                if (r.trEl && r.trEl.cells[0]) {
                    r.trEl.cells[0].textContent = String(i + 1);
                }
            }

            calculateTotals();
            showToast('Row removed from sheet', 'success');

            if (rowsList.length === 0) {
                clearSheet(false);
            } else if (rowObj.dbId > 0) {
                queueItemDelete(rowObj.dbId);
            }

            elBarcodeInput.focus();
        }

        function renumberRows() {
            for (let i = 0; i < rowsList.length; i++) {
                const r = rowsList[i];
                if (r.trEl && r.trEl.cells[0]) {
                    r.trEl.cells[0].textContent = String(i + 1);
                }
            }
        }

        // O(N) pure-memory totals (< 0.2ms for 1,000+ rows, zero DOM queries)
        function calculateTotals() {
            let totalActualQty = 0;
            let totalStockDiffQty = 0;
            let totalSystemQty = 0;
            let totalScannedQty = 0;

            for (let i = 0; i < rowsList.length; i++) {
                const r = rowsList[i];
                totalActualQty += r.actualQty;
                totalStockDiffQty += r.stockDiffQty;
                totalSystemQty += r.availQty;
                totalScannedQty += r.scannedQty;
            }

            const totalDiff = parseFloat((totalSystemQty - totalScannedQty).toFixed(2));
            if (elStatTotal) elStatTotal.textContent = String(rowsList.length);
            if (elStatActual) elStatActual.textContent = String(parseFloat(totalActualQty.toFixed(2)));
            if (elStatStockDiff) elStatStockDiff.textContent = String(parseFloat(totalStockDiffQty.toFixed(2)));
            if (elStatSys) elStatSys.textContent = String(parseFloat(totalSystemQty.toFixed(2)));
            if (elStatScanned) elStatScanned.textContent = String(totalScannedQty);

            if (elStatDiff) {
                elStatDiff.textContent = (totalDiff > 0 ? '+' : '') + totalDiff;
                elStatDiff.style.color = totalDiff === 0 ? '#059669' : (totalDiff > 0 ? '#d97706' : '#dc2626');
            }
        }

        function collectActiveFilters() {
            const filters = {
                search: elSearchInput ? elSearchInput.value.toLowerCase().trim() : '',
                sku: '', barcode: '', category: '', price: '', actualqty: '', stockdiff: '', availqty: '', scannedqty: '', diffqty: ''
            };
            document.querySelectorAll('.col-filter-input').forEach(input => {
                const col = input.getAttribute('data-col');
                if (col) filters[col] = input.value.toLowerCase().trim();
            });
            return filters;
        }

        function hasActiveFilters() {
            const f = collectActiveFilters();
            return !!(f.search || f.sku || f.barcode || f.category || f.price || f.actualqty || f.stockdiff || f.availqty || f.scannedqty || f.diffqty);
        }

        function applyRowFilterSingle(r, f) {
            let show = true;
            if (f.search) {
                show = r._skuL.includes(f.search) || r._barcodeL.includes(f.search) || r._catL.includes(f.search);
            }
            if (show && f.sku && !r._skuL.includes(f.sku)) show = false;
            if (show && f.barcode && !r._barcodeL.includes(f.barcode)) show = false;
            if (show && f.category && !r._catL.includes(f.category)) show = false;
            if (show && f.price && !r._priceL.includes(f.price)) show = false;
            if (show && f.actualqty && !r._actualL.includes(f.actualqty)) show = false;
            if (show && f.stockdiff && !r._stockDiffL.includes(f.stockdiff)) show = false;
            if (show && f.availqty && !r._availL.includes(f.availqty)) show = false;
            if (show && f.scannedqty && !r._scannedL.includes(f.scannedqty)) show = false;
            if (show && f.diffqty && !r._diffL.includes(f.diffqty)) show = false;

            const shouldHide = !show;
            if (r._hidden !== shouldHide) {
                r._hidden = shouldHide;
                if (r.trEl) r.trEl.style.display = shouldHide ? 'none' : '';
            }
        }

        function scheduleFilter() {
            if (filterTimer) clearTimeout(filterTimer);
            filterTimer = setTimeout(applyAllFilters, 90);
        }

        function applyAllFilters() {
            const f = collectActiveFilters();
            for (let i = 0; i < rowsList.length; i++) {
                applyRowFilterSingle(rowsList[i], f);
            }
        }

        function clearAllColumnFilters() {
            document.querySelectorAll('.col-filter-input').forEach(input => {
                input.value = '';
            });
            applyAllFilters();
            showToast('Column filters cleared', 'success');
        }

        function applySearchFilter() {
            applyAllFilters();
        }

        function clearSheet(confirmReq = true) {
            if (confirmReq && !confirm('Are you sure you want to clear the current scan sheet?')) {
                return;
            }
            renderToken++;
            isLoadingSheet = false;
            rowsList = [];
            rowById.clear();
            scannedMap = Object.create(null);
            rowCounter = 0;

            pendingUpserts.clear();
            pendingDeletes.length = 0;
            pendingClear = true;

            elTbody.innerHTML = `
                <tr id="emptyRow">
                    <td colspan="11">
                        <div class="empty-placeholder">
                            <i class="fa-solid fa-barcode"></i>
                            <h3>Ready for Barcode Scanning</h3>
                            <p style="font-size: 13px; margin-top: 4px;">
                                Scan or enter <code>phppos_items.item_number</code> or SKU barcode in the green box above to fetch and add item to this audit sheet.
                            </p>
                        </div>
                    </td>
                </tr>
            `;
            calculateTotals();
            scheduleSyncFlush(50);
            showToast('Sheet cleared.', 'success');
        }

        // Export to Excel using SheetJS (pure-memory read, skips hidden filtered rows)
        function exportToExcel() {
            if (rowsList.length === 0) {
                showToast('No scanned data to export.', 'error');
                return;
            }
            if (typeof XLSX === 'undefined') {
                showToast('Excel exporter still loading, please retry in a moment.', 'error');
                return;
            }

            const data = [
                ['#', 'SKU / Item Code', 'Barcode #', 'Category', 'Price (₹)', 'Available Qty (Actual)', 'Difference Qty (stock.php)', 'Available Qty (Scanned Time)', 'Scanned Qty', 'Available - Scanned']
            ];

            for (let i = 0; i < rowsList.length; i++) {
                const r = rowsList[i];
                if (r._hidden) continue;
                data.push([i + 1, r.sku, r.itemNumber, r.category, r.unitPriceNum, r.actualQty, r.stockDiffQty, r.availQty, r.scannedQty, r.diffQty]);
            }

            const ws = XLSX.utils.aoa_to_sheet(data);
            const wb = XLSX.utils.book_new();
            XLSX.utils.book_append_sheet(wb, ws, "Stock Audit");
            XLSX.writeFile(wb, `Stock_Scan_Audit_${new Date().toISOString().slice(0, 10)}.xlsx`);
            showToast('Excel report downloaded with Scanned Qty!', 'success');
        }

        // Export to CSV (pure-memory read)
        function exportToCSV() {
            if (rowsList.length === 0) {
                showToast('No scanned data to export.', 'error');
                return;
            }

            const csvLines = [
                '"#","SKU / Item Code","Barcode #","Category","Price (₹)","Available Qty (Actual)","Difference Qty (stock.php)","Available Qty (Scanned Time)","Scanned Qty","Available - Scanned"'
            ];

            for (let i = 0; i < rowsList.length; i++) {
                const r = rowsList[i];
                if (r._hidden) continue;
                const sku = r.sku.replace(/"/g, '""');
                const barcode = r.itemNumber.replace(/"/g, '""');
                const cat = r.category.replace(/"/g, '""');
                csvLines.push(`"${i + 1}","${sku}","${barcode}","${cat}","${r.priceStr}","${r.actualQty}","${r.stockDiffQty}","${r.availQty}","${r.scannedQty}","${r.diffQty}"`);
            }

            const blob = new Blob([csvLines.join('\n')], { type: 'text/csv;charset=utf-8;' });
            const link = document.createElement('a');
            link.href = URL.createObjectURL(blob);
            link.setAttribute('download', `Stock_Scan_Report_${new Date().toISOString().slice(0, 10)}.csv`);
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
            showToast('CSV report downloaded.', 'success');
        }

        function showToast(message, type = 'success') {
            const container = document.getElementById('toastContainer');
            const toast = document.createElement('div');
            toast.className = `toast toast-${type}`;
            toast.innerHTML = `<i class="fa-solid ${type === 'success' ? 'fa-circle-check' : 'fa-circle-exclamation'}"></i> ${message}`;
            container.appendChild(toast);

            setTimeout(() => {
                toast.style.opacity = '0';
                toast.style.transform = 'translateY(20px)';
                toast.style.transition = 'all 0.3s ease';
                setTimeout(() => toast.remove(), 300);
            }, 3000);
        }

        function escapeHtml(text) {
            return String(text)
                .replace(/&/g, "&amp;")
                .replace(/</g, "&lt;")
                .replace(/>/g, "&gt;")
                .replace(/"/g, "&quot;")
                .replace(/'/g, "&#039;");
        }

        function parseSafeJson(text) {
            const jsonStart = text.indexOf('{');
            const jsonEnd = text.lastIndexOf('}');
            if (jsonStart !== -1 && jsonEnd !== -1) {
                return JSON.parse(text.substring(jsonStart, jsonEnd + 1));
            }
            return JSON.parse(text);
        }

        // ═══════════════════════════════════════════
        // FAST INCREMENTAL PERSISTENCE QUEUE
        // ═══════════════════════════════════════════

        function queueItemUpsert(rid) {
            pendingUpserts.add(rid);
            updateSaveStatus('saving');
            scheduleSyncFlush(250);
        }

        function queueItemDelete(dbId) {
            pendingDeletes.push(dbId);
            updateSaveStatus('saving');
            scheduleSyncFlush(150);
        }

        function scheduleSyncFlush(delayMs = 250) {
            if (syncTimer) clearTimeout(syncTimer);
            syncTimer = setTimeout(flushSyncQueue, delayMs);
        }

        async function flushSyncQueue() {
            if (syncInFlight) {
                scheduleSyncFlush(150);
                return;
            }
            if (!pendingClear && pendingDeletes.length === 0 && pendingUpserts.size === 0) {
                updateSaveStatus('saved');
                return;
            }

            syncInFlight = true;
            updateSaveStatus('saving');

            try {
                if (pendingClear) {
                    pendingClear = false;
                    const fd = new FormData();
                    fd.append('action', 'clear_sheet');
                    fd.append('sheet_id', currentSheetId);
                    const res = parseSafeJson(await (await fetch('stock_scan.php?sheet_id=' + currentSheetId, { method: 'POST', body: fd })).text());
                    if (res.status !== 'success') throw new Error(res.message || 'Clear failed');
                }

                while (pendingDeletes.length > 0) {
                    const dbId = pendingDeletes.shift();
                    const fd = new FormData();
                    fd.append('action', 'delete_item');
                    fd.append('sheet_id', currentSheetId);
                    fd.append('db_id', dbId);
                    const res = parseSafeJson(await (await fetch('stock_scan.php?sheet_id=' + currentSheetId, { method: 'POST', body: fd })).text());
                    if (res.status !== 'success') throw new Error(res.message || 'Delete failed');
                }

                while (pendingUpserts.size > 0) {
                    const batchRids = Array.from(pendingUpserts);
                    pendingUpserts.clear();

                    for (const rid of batchRids) {
                        const rowObj = rowById.get(rid);
                        if (!rowObj) continue;

                        const sortOrder = rowsList.indexOf(rowObj);
                        const fd = new FormData();
                        fd.append('action', 'upsert_item');
                        fd.append('sheet_id', currentSheetId);
                        fd.append('db_id', rowObj.dbId);
                        fd.append('item_number', rowObj.itemNumber);
                        fd.append('name', rowObj.sku);
                        fd.append('category', rowObj.category);
                        fd.append('unit_price', rowObj.unitPriceNum);
                        fd.append('available_qty', rowObj.availQty);
                        fd.append('scanned_qty', rowObj.scannedQty);
                        fd.append('sort_order', sortOrder >= 0 ? sortOrder : 0);

                        const res = parseSafeJson(await (await fetch('stock_scan.php?sheet_id=' + currentSheetId, { method: 'POST', body: fd })).text());
                        if (res.status !== 'success') throw new Error(res.message || 'Upsert failed');
                        if (res.db_id) rowObj.dbId = parseInt(res.db_id, 10) || rowObj.dbId;
                    }
                }

                if (!pendingClear && pendingDeletes.length === 0 && pendingUpserts.size === 0) {
                    updateSaveStatus('saved');
                } else {
                    scheduleSyncFlush(80);
                }
            } catch (err) {
                console.error('Sync error:', err);
                updateSaveStatus('error');
            } finally {
                syncInFlight = false;
            }
        }

        // Legacy compatibility helper for full transactional batch save
        function triggerAutoSave() {
            scheduleSyncFlush(300);
        }

        function saveSheetToServer() {
            const items = rowsList.map(r => ({
                item_number: r.itemNumber,
                name: r.sku,
                category: r.category,
                unit_price: r.unitPriceNum,
                available_qty: r.availQty,
                scanned_qty: r.scannedQty
            }));
            const fd = new FormData();
            fd.append('action', 'save_sheet');
            fd.append('sheet_id', currentSheetId);
            fd.append('items', JSON.stringify(items));

            updateSaveStatus('saving');
            fetch('stock_scan.php?sheet_id=' + currentSheetId, { method: 'POST', body: fd })
                .then(res => res.text())
                .then(text => {
                    const data = parseSafeJson(text);
                    updateSaveStatus(data.status === 'success' ? 'saved' : 'error');
                })
                .catch(() => updateSaveStatus('error'));
        }

        function loadSheetFromServer() {
            const fd = new FormData();
            fd.append('action', 'load_sheet');
            fd.append('sheet_id', currentSheetId);

            fetch('stock_scan.php?sheet_id=' + currentSheetId, { method: 'POST', body: fd })
                .then(res => res.text())
                .then(text => {
                    const data = parseSafeJson(text);
                    if (data.status === 'success' && Array.isArray(data.items) && data.items.length > 0) {
                        renderBulkItemsNonBlocking(data.items);
                        updateSaveStatus('saved');
                    }
                })
                .catch(err => {
                    console.error('Load error:', err);
                    showToast('Failed to load saved sheet data', 'error');
                });
        }

        // Rename sheet
        function renameSheet() {
            const nameInput = document.getElementById('sheetNameInput');
            const newName = nameInput.value.trim();
            if (!newName) {
                nameInput.value = 'Untitled Scan Sheet';
            }

            const formData = new FormData();
            formData.append('action', 'rename_sheet');
            formData.append('sheet_id', currentSheetId);
            formData.append('sheet_name', nameInput.value.trim());

            updateSaveStatus('saving');

            fetch('stock_scan.php?sheet_id=' + currentSheetId, {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (data.status === 'success') {
                    updateSaveStatus('saved');
                    document.title = nameInput.value.trim() + ' - Stock Scan Sheet';
                } else {
                    updateSaveStatus('error');
                }
            })
            .catch(() => {
                updateSaveStatus('error');
            });
        }

        // Update save status indicator
        function updateSaveStatus(status) {
            const el = document.getElementById('saveStatus');
            if (!el) return;

            el.classList.remove('saving', 'saved', 'error');
            el.classList.add(status);

            switch (status) {
                case 'saving':
                    el.innerHTML = '<div class="save-spinner"></div> Saving...';
                    break;
                case 'saved':
                    el.innerHTML = '<i class="fa-solid fa-cloud-check"></i> All changes saved';
                    break;
                case 'error':
                    el.innerHTML = '<i class="fa-solid fa-triangle-exclamation"></i> Save failed';
                    break;
            }
        }

        // Set page title from sheet name on load
        document.title = document.getElementById('sheetNameInput').value.trim() + ' - Stock Scan Sheet';
    </script>
</body>

</html>