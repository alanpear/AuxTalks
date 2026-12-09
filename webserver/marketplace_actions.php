 1 <?php
 2 session_start();
 3 ini_set('display_errors', 0);
 4 header('Content-Type: application/json');
 5
 6 require_once('path.inc');
 7 require_once('get_host_info.inc');
 8 require_once('rabbitMQLib.inc');
 9
10 $currentUser = $_SESSION['user'] ?? '';
11 $action = $_POST['action'] ?? ($_GET['action'] ?? '');
12
13 if (empty($currentUser) && in_array($action, ['create_listing', 'add_post'], true)) {
14     echo json_encode(["status" => "error", "message" => "Please log in to view marketplace."]);
15     exit();
16 }

try {
	$client = new RabbitMQClient("testRabbitMQ.ini", "testServer");

	switch ($action) {
		case ' 

