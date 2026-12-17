<?php
session_start();
header('Content-Type: application/json');

require_once('path.inc');
require_once('get_host_info.inc');
require_once('rabbitMQLib.inc');

$currentUser = $_SESSION['user'] ?? '';
$action = $_POST['action'] ?? $_GET['action'] ?? '';

if (empty($currentUser)) {
    echo json_encode([
        "status" => "error",
        "message" => "Authentication required."
    ]);
    exit();
}

$client = new rabbitMQClient("testRabbitMQ.ini", "testServer");

switch ($action) {

    case 'get_marketplace_items':

        $res = $client->send_request([
            'type' => 'get_marketplace_items'
        ]);

        echo json_encode($res);
        break;

    case 'add_marketplace_item':

        $releaseId = (int)($_POST['discogs_release_id'] ?? 0);

        if ($releaseId <= 0) {
            echo json_encode([
                "status" => "error",
                "message" => "Invalid release ID."
            ]);
            break;
        }

        $res = $client->send_request([
            'type' => 'add_marketplace_item',
            'user' => $currentUser,
            'discogs_release_id' => $releaseId
        ]);

        echo json_encode($res);
        break;

    case 'buy_marketplace_item':

        $listingId = (int)($_POST['listing_id'] ?? 0);

        if ($listingId <= 0) {
            echo json_encode([
                "status" => "error",
                "message" => "Invalid listing ID."
            ]);
            break;
        }

        $res = $client->send_request([
            'type' => 'buy_marketplace_item',
            'user' => $currentUser,
            'listing_id' => $listingId
        ]);

        echo json_encode($res);
        break;

    default:

        echo json_encode([
            "status" => "error",
            "message" => "Unknown action."
        ]);

        break;
}
?>