<?php
// the message
$msg = "This is a test message\nfrom AuxTalks";

// use wordwrap() if lines are longer than 70 characters
$msg = wordwrap($msg,70);

// send email
mail("pdpagdatoon@gmail.com","My subject",$msg);
?>
