<?php 
include('../db_connection.php');
$con = OpenSrishringarrCon();

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

function incrementItemCodeServer($itm) {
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

function getNextFreeItemNumber($con, $preferred) {
    $candidate = strtoupper(trim($preferred));
    if ($candidate === '') {
        $resf = mysqli_query($con, "SELECT item_number FROM phppos_items WHERE item_number REGEXP '^[A-Z]{4}$' ORDER BY item_number DESC LIMIT 1");
        if ($resf && mysqli_num_rows($resf) > 0) {
            $rowf = mysqli_fetch_row($resf);
            $candidate = incrementItemCodeServer($rowf[0]);
        } else {
            $candidate = 'AAAA';
        }
    }

    $guard = 0;
    while ($guard < 5000) {
        $candEsc = mysqli_real_escape_string($con, $candidate);
        $chk = mysqli_query($con, "SELECT 1 FROM phppos_items WHERE item_number='$candEsc' LIMIT 1");
        if (!$chk || mysqli_num_rows($chk) == 0) {
            return $candidate;
        }
        // Jump to max 4-letter code if preferred collided with an older/lower code
        if ($guard === 0) {
            $resf = mysqli_query($con, "SELECT item_number FROM phppos_items WHERE item_number REGEXP '^[A-Z]{4}$' ORDER BY item_number DESC LIMIT 1");
            if ($resf && mysqli_num_rows($resf) > 0) {
                $rowf = mysqli_fetch_row($resf);
                $candidate = incrementItemCodeServer($rowf[0]);
                $guard++;
                continue;
            }
        }
        $candidate = incrementItemCodeServer($candidate);
        $guard++;
    }
    return $candidate;
}

$bill_id = mysqli_real_escape_string($con, trim($_POST['bill_id']));
$bill_date = mysqli_real_escape_string($con, trim($_POST['bill_date']));
$supp_id = mysqli_real_escape_string($con, trim($_POST['supp_id']));

$myitemid = $_POST['myitemid']; // name of item
$item_cat = $_POST['item_cat'];
$item_no = $_POST['item_no'];
$cprice = $_POST['cprice'];
$uprice = $_POST['uprice'];
$qty = $_POST['qty'];
$totalqty = (float)$_POST['totalqty'];
$totalamt = (float)$_POST['totalamt'];
$payamt = (float)$_POST['payamt'];
$distype = mysqli_real_escape_string($con, trim($_POST['distype']));
$discount = (float)$_POST['per'];

$errors = 0;
$errorMsg = '';

mysqli_query($con, "BEGIN;");

$qrypur = mysqli_query($con, "INSERT INTO `phppos_purchase`(`bill_id`, `supp_id`, `date`, `totalqty`, `totalamt`, `outstanding`, `discount`, `payamt`, `dis_type`) VALUES ('$bill_id','$supp_id',STR_TO_DATE('$bill_date','%d/%m/%Y'),'$totalqty','$totalamt','$payamt','$discount','$payamt','$distype')");

if ($qrypur) {
    $pur_id = mysqli_insert_id($con);
    for ($i = 0; $i < count($myitemid); $i++) {
        $itemName = trim($myitemid[$i]);
        if ($itemName === '') {
            continue;
        }
        $itemNameEsc = mysqli_real_escape_string($con, $itemName);
        $itemCatEsc = mysqli_real_escape_string($con, trim($item_cat[$i]));
        $itemNoRaw = trim($item_no[$i]);
        $cpriceVal = (float)$cprice[$i];
        $upriceVal = (float)$uprice[$i];
        $qtyVal = (float)$qty[$i];

        $res = mysqli_query($con, "SELECT * FROM phppos_items WHERE name='$itemNameEsc' LIMIT 1");
        $productsql = mysqli_query($con, "SELECT typ FROM categories WHERE category='$itemCatEsc' LIMIT 1");
        $productsql_result = $productsql ? mysqli_fetch_assoc($productsql) : null;
        $productType = $productsql_result ? mysqli_real_escape_string($con, $productsql_result['typ']) : '';

        if ($res && mysqli_num_rows($res) > 0) {
            $row = mysqli_fetch_array($res);
            $orgqt = (float)$row["quantity"];
            $newqtry = $qtyVal + $orgqt;
            $myautoid = (int)$row["item_id"];

            $str = "UPDATE phppos_items SET category='$itemCatEsc', supplier_id='$supp_id', description='$bill_date', cost_price='$cpriceVal', unit_price='$upriceVal', quantity='$newqtry', category_type='$productType', is_deleted=0, deleted_at=NULL WHERE item_id='$myautoid'";
            $qryitm = mysqli_query($con, $str);
            if (!$qryitm) {
                $errors++;
                $errorMsg .= mysqli_error($con) . "<br>";
            }
        } else {
            $itemNumber = getNextFreeItemNumber($con, $itemNoRaw);
            $itemNumberEsc = mysqli_real_escape_string($con, $itemNumber);

            $qryitm = mysqli_query($con, "INSERT INTO `phppos_items`(`name`, `category`, `supplier_id`, `item_number`, `description`, `cost_price`, `unit_price`, `quantity`, `category_type`) VALUES ('$itemNameEsc','$itemCatEsc', '$supp_id','$itemNumberEsc','$bill_date', '$cpriceVal', '$upriceVal', '$qtyVal','$productType')");
            if (!$qryitm) {
                $errors++;
                $errorMsg .= mysqli_error($con) . "<br>";
            }
            $myautoid = mysqli_insert_id($con);
        }

        // -----------Insert data phppos_purchase_details table-----------------
        $det = mysqli_query($con, "INSERT INTO `phppos_purchase_details`(`pur_id`, `item_id`, `qty`, `price`) VALUES ('$pur_id', '$myautoid', '$qtyVal', '$cpriceVal')");
        if (!$det) {
            $errors++;
            $errorMsg .= mysqli_error($con) . "<br>";
        }
    }
} else {
    $errors++;
    $errorMsg .= mysqli_error($con) . "<br>";
}

if ($errors == 0) {
    mysqli_query($con, "COMMIT;");
    echo "<center>Entries Done Successfully.<br> <<==<a href='purchase_entry.php'>GO BACK <<==</a> <a href='/pos/home_dashboard.php'>HOME <<==</a> </center>";
} else {
    mysqli_query($con, "ROLLBACK;");
    echo "<center style='color:red;'>Error in Inserting: " . $errorMsg . "<br><a href='purchase_entry.php'>GO BACK <<==</a></center>";
}

CloseCon($con);
?>