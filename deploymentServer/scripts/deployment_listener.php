<?php
require_once __DIR__ . '/vendor/autoload.php';
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;

// RabbitMQ Login
$rmqUser   = 'AuxTalks_Deploy';
$rmqPass   = 'Aux_Talks_Deploy';
$bundleDir = '/opt/auxtalks_deploy/bundles';

// Makes sure that this folder exists
@mkdir($bundleDir, 0755, true);

// function to make a new connection to the deployment tracking database
function getDb(): mysqli {
    $db = new mysqli("localhost", "deploy_user", "AuxTalks2027", "deployment_db");
    if ($db->connect_error) {
        die("DB Connection failed: " . $db->connect_error . "\n");
    }
    return $db;
}

// Connect to RabbitMQ
$conn = new AMQPStreamConnection('localhost', 5672, $rmqUser, $rmqPass);
$ch   = $conn->channel();

// Declare the Queues
$ch->queue_declare('deploy_rpc_queue', false, true, false, false);
$ch->queue_declare('deploy_control_queue', false, true, false, false);


$ch->basic_consume('deploy_rpc_queue', '', false, false, false, false, function ($req) use ($ch) {
    $data       = json_decode($req->body, true);
    $bundleName = $data['bundle_name'] ?? '';
    $db         = getDb();

    // Finds the latest version of the bundle and adds 1. If none exist, then it will be 1 on default.
    $stmt = $db->prepare("SELECT COALESCE(MAX(version), 0) + 1 AS next_ver FROM bundles WHERE bundle_name = ?");
    $stmt->bind_param("s", $bundleName);
    $stmt->execute();
    $nextVer = (int)$stmt->get_result()->fetch_assoc()['next_ver'];
    $db->close();

    // Sends this version to the bundler.php
    $reply = new AMQPMessage(json_encode(['version' => $nextVer]), [
        'correlation_id' => $req->get('correlation_id')
    ]);
    $ch->basic_publish($reply, '', $req->get('reply_to'));

    // Acknowledge the RPC request so the RabbitMQ removes it from the queue
    $req->ack();
    echo "[RPC] Issued v{$nextVer} for bundle '{$bundleName}'\n";
});

$ch->basic_consume('deploy_control_queue', '', false, false, false, false, function ($msg) use ($ch, $bundleDir) {
    $data   = json_decode($msg->body, true);
    $action = $data['action'] ?? '';
    $db     = getDb();

    if ($action === 'register') {
        // removes everything other than the final file name
        $fileName  = basename($data['file_name']);
        $localPath = "{$bundleDir}/{$fileName}";

        // Decodes the.tar.gz payload from RabbitMQ and write it to the disk
        if (empty($data['file_data']) || file_put_contents($localPath, base64_decode($data['file_data'])) === false) {
            echo "[ERROR] Failed writing bundle archive {$localPath}\n";
            $msg->ack();
            $db->close();
            return;
        }

        // Saves the updated bundle with status "new"
        $stmt = $db->prepare("INSERT INTO bundles (bundle_name, version, file_path, status) VALUES (?, ?, ?, 'new')");
        $stmt->bind_param("sis", $data['bundle_name'], $data['version'], $localPath);
        $stmt->execute();
        echo "[REGISTER] Saved {$localPath} ({$data['bundle_name']} v{$data['version']}) as 'new'\n";

    } elseif ($action === 'mark_status') {
        // Updates a tested bundle with "passed" or "failed"
        $stmt = $db->prepare("UPDATE bundles SET status = ? WHERE bundle_name = ? AND version = ?");
        $stmt->bind_param("ssi", $data['status'], $data['bundle_name'], $data['version']);
        $stmt->execute();
        echo "[STATUS] {$data['bundle_name']} v{$data['version']} -> '{$data['status']}'\n";

        // Automatically goes back to last working version if bundle is tagged "failed"
        if ($data['status'] === 'failed' && !empty($data['target_queues'])) {
            triggerRollback($db, $ch, $data['bundle_name'], $data['target_queues']);
        }

    } elseif ($action === 'install') {
        $env     = $data['env'];
        $name    = $data['bundle_name'];
        $version = (int)$data['version'];

        // Gets the bundle from the database
        $stmt = $db->prepare("SELECT * FROM bundles WHERE bundle_name = ? AND version = ?");
        $stmt->bind_param("si", $name, $version);
        $stmt->execute();
        $bundle = $stmt->get_result()->fetch_assoc();

        // Rules for QA and Prod
        // QA: Allows for new or passed bundles
        // Prod: Only allows for passed bundles
        if (!$bundle) {
            echo "[REJECT] Bundle {$name} v{$version} not found.\n";
        } elseif ($env === 'prod' && $bundle['status'] !== 'passed') {
            echo "[SECURITY BLOCK] Cannot deploy {$name} v{$version} to PROD (status is '{$bundle['status']}', requires 'passed').\n";
        } else {
            dispatchToInstallers($ch, $bundle, $data['target_queues']);
        }

    } elseif ($action === 'rollback') {
        // Rollsback to the most recent passed bundle
        triggerRollback($db, $ch, $data['bundle_name'], $data['target_queues']);
    }

    $db->close();
    // Acknowledges the control command so RabbitMQ removes it from the queue
    $msg->ack();
});

// Goes through the databse for the highest version with status "passed" and sends it to target VMs
function triggerRollback($db, $ch, $bundleName, $targetQueues) {
    $stmt = $db->prepare("SELECT * FROM bundles WHERE bundle_name = ? AND status = 'passed' ORDER BY version DESC LIMIT 1");
    $stmt->bind_param("s", $bundleName);
    $stmt->execute();
    $goodBundle = $stmt->get_result()->fetch_assoc();

    if ($goodBundle) {
        echo "[ROLLBACK] Reverting '{$bundleName}' to last passed version v{$goodBundle['version']}\n";
        dispatchToInstallers($ch, $goodBundle, $targetQueues);
    } else {
        echo "[ROLLBACK ERROR] No previous 'passed' version exists for '{$bundleName}'!\n";
    }
}

// Reads the .tar.gz archive from disk, and publishes it to each target VM queue
function dispatchToInstallers($ch, $bundle, $queues) {
    if (!file_exists($bundle['file_path'])) {
        echo "[DISPATCH ERROR] Archive missing on disk: {$bundle['file_path']}\n";
        return;
    }

    // Makes a JSON payload with the metadata
    $payload = json_encode([
        'bundle_name' => $bundle['bundle_name'],
        'version'     => $bundle['version'],
        'file_name'   => basename($bundle['file_path']),
        'file_data'   => base64_encode(file_get_contents($bundle['file_path']))
    ]);

    // Sends a message to every target QA or Prod installer queue
    foreach ($queues as $q) {
        $ch->queue_declare($q, false, true, false, false);
        $msg = new AMQPMessage($payload, ['delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT]);
        $ch->basic_publish($msg, '', $q);
        echo "[DISPATCH] Pushed {$bundle['bundle_name']} v{$bundle['version']} to queue '{$q}'\n";
    }
}

// Keeps the script running
echo "PHP Deployment Listener (Base64 RabbitMQ Mode) active...\n";
while ($ch->is_consuming()) {
    $ch->wait();
}