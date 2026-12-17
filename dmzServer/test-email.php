<?php
require_once __DIR__ . '/mailer.php';
print_r(sendOtpEmail('pdpagdatoon@gmail.com', '123456', true));
