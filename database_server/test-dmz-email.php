<?php
require_once('path.inc');
require_once('get_host_info.inc');
require_once('rabbitMQLib.inc');
$c = new rabbitMQClient("testRabbitMQ.ini", "dmzServer");
print_r($c->send_request(['action' => 'send_otp_email', 'data' => ['email' => 'pdpagdatoon@gmail.com', 'code' => '123456']]));
