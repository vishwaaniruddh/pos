<?php
include('../db_connection.php');
$con = OpenSrishringarrCon();

$nm = isset($_POST["nm"]) ? trim($_POST["nm"]) : '';
$used = isset($_POST["used"]) && is_array($_POST["used"]) ? $_POST["used"] : array();
$usedSet = array();
foreach ($used as $u) {
    $u = strtoupper(trim($u));
    if ($u !== '') {
        $usedSet[$u] = true;
    }
}

function incrementItemCode($itm) {
    $itm = strtoupper(trim($itm));
    if ($itm === '' || $itm === '1A0') {
        return 'AAAA';
    }
    $f = substr($itm, 0, 1);
    $s = substr($itm, 1, 1);
    $t = substr($itm, 2, 1);
    $u = strlen($itm) > 3 ? substr($itm, 3, 1) : '';

    if ($u === '') {
        if ($t === 'Z') {
            $t = 'A';
            if ($s === 'Z') {
                $s = 'A';
                $fc = ord($f);
                $f = ($fc < 90) ? chr($fc + 1) : 'A';
            } else {
                $s = chr(ord($s) + 1);
            }
        } else {
            $t = chr(ord($t) + 1);
        }
        $u = 'A';
    } else {
        $uc = ord($u);
        if ($uc < 90) {
            $u = chr($uc + 1);
        } else {
            $u = 'A';
            if ($t === 'Z') {
                $t = 'A';
                if ($s === 'Z') {
                    $s = 'A';
                    $fc = ord($f);
                    $f = ($fc < 90) ? chr($fc + 1) : 'A';
                } else {
                    $s = chr(ord($s) + 1);
                }
            } else {
                $t = chr(ord($t) + 1);
            }
        }
    }

    return $f . $s . $t . $u;
}

$nmEsc = mysqli_real_escape_string($con, $nm);
$res = mysqli_query($con, "SELECT * FROM phppos_items WHERE name='$nmEsc' LIMIT 1");
$nrws = $res ? mysqli_num_rows($res) : 0;

$itemnum = '';
$category = '';
$costprice = '';
$unitprice = '';
$qty = '';

if ($nrws > 0) {
    $fr = mysqli_fetch_array($res);
    $itemnum = $fr["item_number"];
    $category = $fr["category"];
    $costprice = $fr["cost_price"];
    $unitprice = $fr["unit_price"];
    $qty = $fr["quantity"];
} else {
    // Fetch the actual highest 4-letter alpha item_number (not MAX(item_id), which can be out of order)
    $resf = mysqli_query($con, "SELECT item_number FROM phppos_items WHERE item_number REGEXP '^[A-Z]{4}$' ORDER BY item_number DESC LIMIT 1");
    if ($resf && mysqli_num_rows($resf) > 0) {
        $rowf = mysqli_fetch_row($resf);
        $candidate = incrementItemCode($rowf[0]);
    } else {
        $resFallback = mysqli_query($con, "SELECT item_number FROM phppos_items WHERE item_id=(SELECT MAX(item_id) FROM phppos_items)");
        $rowf = $resFallback ? mysqli_fetch_row($resFallback) : null;
        $candidate = incrementItemCode($rowf ? $rowf[0] : '');
    }

    // Ensure the candidate does not already exist in phppos_items or in the current form's other rows
    $guard = 0;
    while ($guard < 5000) {
        $candEsc = mysqli_real_escape_string($con, $candidate);
        $chk = mysqli_query($con, "SELECT 1 FROM phppos_items WHERE item_number='$candEsc' LIMIT 1");
        $existsInDb = ($chk && mysqli_num_rows($chk) > 0);
        if (!$existsInDb && !isset($usedSet[$candidate])) {
            break;
        }
        $candidate = incrementItemCode($candidate);
        $guard++;
    }
    $itemnum = $candidate;
}

$data = array(
    "numrows" => $nrws,
    "item_num" => $itemnum,
    "category" => $category,
    "costprice" => $costprice,
    "unitprice" => $unitprice,
    "qty" => $qty
);

echo json_encode($data);
CloseCon($con);
?>