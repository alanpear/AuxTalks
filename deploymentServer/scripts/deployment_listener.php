<?php
require_once __DIR__ . '/vendor/autoload.php';
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;

// function to make a new connection to the deployment tracking database
function getDb(): mysqli {
    $mysqli = new mysqli("localhost", "deploy_user", "AuxTalks2027", "deployment_db");
    if ($mysqli->connect_error) {
        die("DB Connection failed: " . $mysqli->connect_error);
    }
    return $mysqli;
}

// Connect to RabbitMQ
$conn = new AMQPStreamConnection('localhost', 5672, 'deploy_rmq', 'StrongRmqPass123!');
$ch   = $conn->channel();

// Declare RabbitMQ Queues
$ch->queue_declare('deploy_rpc_queue', false, true, false, false);
$ch->queue_declare('deploy_control_queue', false, true, false, false);

$ch->basic_consume('deploy_rpc_queue', '', false, false, false, false, function ($msg) use ($ch) {
    $req = json_decode($msg->body, true);
    $db  = getDb();

    // Finds the latest version of the bundle and adds 1. If none exist it just becomes 1
    $stmt = $db->prepare("SELECT COALESCE(MAX(version), 0) + 1 AS next_ver FROM bundles WHERE bundle_name = ?");
    $stmt->bind_param("s", $req['bundle_name']);
    $stmt->execute();
    $nextVer = (int)$stmt->get_result()->fetch_assoc()['next_ver'];
    $db->close();

    // Sends this version to the bundler.php
    $reply = new AMQPMessage(json_encode(['version' => $nextVer]), [
        'correlation_id' => $msg->get('correlation_id')
    ]);
    $ch->basic_publish($reply, '', $msg->get('reply_to'));

    // Acknowledge the RPC request so RabbitMQ removes it from the queue
    $msg->ack();
});


$ch->basic_consume('deploy_control_queue', '', false, false, false, false, function ($msg) use ($ch) {
    $data   = json_decode($msg->body, true);
    $action = $data['action'] ?? '';
    $db     = getDb();

    // Saves an updated bundle from dev with the status new
    if ($action === 'register') {
        $stmt = $db->prepare("INSERT INTO bundles (bundle_name, version, file_path, status) VALUES (?, ?, ?, 'new')");
        $stmt->bind_param("sis", $data['bundle_name'], $data['version'], $data['file_path']);
        $stmt->execute();
        echo "[REGISTER] {$data['bundle_name']} v{$data['version']} -> status: new\n";

    // Updates the bundle with passed or failed after it is tested
    } elseif ($action === 'mark_status') {
        if (in_array($data['status'], ['passed', 'failed'], true)) {
            $stmt = $db->prepare("UPDATE bundles SET status = ? WHERE bundle_name = ? AND version = ?");
            $stmt->bind_param("ssi", $data['status'], $data['bundle_name'], $data['version']);
            $stmt->execute();
            echo "[STATUS] {$data['bundle_name']} v{$data['version']} -> {$data['status']}\n";
        }

    // Sends an install job to the QA vms or Prod vms 
    } elseif ($action === 'install') {
        $env  = $data['target_env']; // e.g., qa_web, prod_primary_web, prod_standby_web
        $isQa = str_starts_with($env, 'qa');

        // Rules for QA and Prod
        //QA: allows new or passed bundles
        //Prod: allows only passed bundles
        $sql = $isQa
            ? "SELECT * FROM bundles WHERE bundle_name = ? AND version = ? AND status IN ('new', 'passed')"
            : "SELECT * FROM bundles WHERE bundle_name = ? AND version = ? AND status = 'passed'";

        $stmt = $db->prepare($sql);
        $stmt->bind_param("si", $data['bundle_name'], $data['version']);
        $stmt->execute();
        $bundle = $stmt->get_result()->fetch_assoc();

        if ($bundle) {
            $targetQueue = "install_{$env}";
            $ch->queue_declare($targetQueue, false, true, false, false);
            $outMsg = new AMQPMessage(json_encode($bundle), ['delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT]);
            $ch->basic_publish($outMsg, '', $targetQueue);
            echo "[DISPATCH] {$bundle['bundle_name']} v{$bundle['version']} -> {$targetQueue}\n";
        } else {
            // Rejects any unapproved bundles
            echo "[BLOCKED] {$data['bundle_name']} v{$data['version']} failed gate check for {$env}\n";
        }

    // Rollsback to the most recent passed bundle
    } elseif ($action === 'rollback') {
        $env  = $data['target_env'];
        $stmt = $db->prepare("SELECT * FROM bundles WHERE bundle_name = ? AND status = 'passed' ORDER BY version DESC LIMIT 1");
        $stmt->bind_param("s", $data['bundle_name']);
        $stmt->execute();
        $bundle = $stmt->get_result()->fetch_assoc();

        if ($bundle) {
            //Sends last good version to the installed queue
            $targetQueue = "install_{$env}";
            $ch->queue_declare($targetQueue, false, true, false, false);
            $outMsg = new AMQPMessage(json_encode($bundle), ['delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT]);
            $ch->basic_publish($outMsg, '', $targetQueue);
            echo "[ROLLBACK] {$bundle['bundle_name']} v{$bundle['version']} -> {$targetQueue}\n";
        } else {
            echo "[ROLLBACK FAILED] No 'passed' version found for {$data['bundle_name']}\n";
        }
    }

    $db->close();
    $msg->ack();
});

echo "PHP Deployment Listener active...\n";
while ($ch->is_consuming()) {
    $ch->wait();
}