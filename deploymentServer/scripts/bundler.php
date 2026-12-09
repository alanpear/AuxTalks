<?php
// Load Composer's autoloader for php-amqplib
require_once __DIR__ . '/vendor/autoload.php';
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;

// Require the path to a feature manifest (.ini) as the first CLI argument
if ($argc < 2) {
    exit("Usage: php bundler.php <path_to_manifest.ini>\n");
}

// Parse the .ini manifest into sections ([bundle], [files], [commands], [services])
$iniPath = $argv[1];
$cfg = parse_ini_file($iniPath, true);
if (!$cfg || !isset($cfg['bundle']['name']) || empty($cfg['files'])) {
    exit("Error: Invalid manifest .ini file (requires [bundle] name and [files]).\n");
}

$bundleName = $cfg['bundle']['name'];
// Resolve the root of the AuxTalks Git repository two levels above /deploymentServer/scripts
$repoRoot   = realpath(__DIR__ . '/../../');

// Deployment Server Account 1 ZeroTier IP and RabbitMQ credentials
$deployHost = "10.4.234.176";
$rmqUser    = "AuxTalks_Deploy";
$rmqPass    = "Aux_Talks_Deploy";

// 1. RPC Request: Connect to RabbitMQ and ask the Deployment Server for the next version number
$conn = new AMQPStreamConnection($deployHost, 5672, $rmqUser, $rmqPass);
$ch   = $conn->channel();

// Create a temporary exclusive callback queue to receive the RPC reply
list($callbackQueue, ,) = $ch->queue_declare("", false, false, true, false);
$corrId   = uniqid('', true); // Unique ID to match our request with its reply
$response = null;

// Listen on the callback queue until the matching correlation_id arrives
$ch->basic_consume($callbackQueue, '', false, true, false, false, function ($msg) use (&$response, $corrId) {
    if ($msg->get('correlation_id') === $corrId) {
        $response = json_decode($msg->body, true);
    }
});

// Publish the next_version RPC request to deploy_rpc_queue
$reqMsg = new AMQPMessage(json_encode([
    'action'      => 'next_version',
    'bundle_name' => $bundleName
]), [
    'correlation_id' => $corrId,
    'reply_to'       => $callbackQueue
]);
$ch->basic_publish($reqMsg, '', 'deploy_rpc_queue');

// Block until the Deployment Server replies with the version number
while ($response === null) {
    $ch->wait();
}

$version     = (int)$response['version'];
$archiveName = "{$bundleName}_v{$version}.tar.gz";
$stageDir    = "/tmp/stage_{$bundleName}_v{$version}";
$localTar    = "/tmp/{$archiveName}";

// 2. Stage bundle.ini + all listed source files in /tmp/ and compress into a .tar.gz archive
shell_exec("rm -rf " . escapeshellarg($stageDir) . " && mkdir -p " . escapeshellarg($stageDir));
copy($iniPath, "{$stageDir}/bundle.ini"); // Include manifest inside archive so installers know where files go

foreach ($cfg['files'] as $relSrc => $destPath) {
    $fullSrc    = "{$repoRoot}/{$relSrc}";
    $stagedFile = "{$stageDir}/{$relSrc}";
    @mkdir(dirname($stagedFile), 0755, true);

    // Abort and clean up if any file listed in the manifest is missing from the repo
    if (!copy($fullSrc, $stagedFile)) {
        shell_exec("rm -rf " . escapeshellarg($stageDir));
        exit("Error: Missing source file {$fullSrc}\n");
    }
}

// Package the staging directory into a compressed gzip tarball
exec(sprintf("tar -czf %s -C %s .", escapeshellarg($localTar), escapeshellarg($stageDir)), $out, $ret);
if ($ret !== 0) {
    exit("Error: Failed to create archive {$localTar}\n");
}

// 3. Base64-encode the .tar.gz archive and publish it directly to deploy_control_queue
$ch->queue_declare('deploy_control_queue', false, true, false, false);
$regMsg = new AMQPMessage(json_encode([
    'action'      => 'register',
    'bundle_name' => $bundleName,
    'version'     => $version,
    'file_name'   => $archiveName,
    'file_data'   => base64_encode(file_get_contents($localTar))
]), ['delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT]);

$ch->basic_publish($regMsg, '', 'deploy_control_queue');

// Clean up temporary staging folder and local tarball, then close RabbitMQ connection
shell_exec("rm -rf " . escapeshellarg($stageDir) . " " . escapeshellarg($localTar));
$ch->close();
$conn->close();

echo "Successfully packaged and sent {$archiveName} over RabbitMQ (status: new)\n";