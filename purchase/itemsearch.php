<?php
// include("config.php");
include('../db_connection.php') ;
$con=OpenSrishringarrCon();


$name = isset($_GET['qu']) ? mysqli_real_escape_string($con, trim($_GET['qu'])) : '';

$sql=mysqli_query($con,"select name from phppos_items where name='".$name."' ");
if(mysqli_num_rows($sql) > 0)
{
echo "taken";
}
else{echo "ok";};
CloseCon($con);

?>