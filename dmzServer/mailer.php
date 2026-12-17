<?php
require_once __DIR__ . '/vendor/autoload.php';
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

function sendOtpEmail($to, $code, $debug = false)
{
	$ini  = parse_ini_file(__DIR__ . '/testRabbitMQ.ini', true);
	$user = $ini['gmail']['GMAIL_USER'] ?? '';
	$pass = $ini['gmail']['GMAIL_APP_PASSWORD'] ?? '';

	$mail = new PHPMailer(true);
	try {
		$mail->isSMTP();
		$mail->Host       = 'smtp.gmail.com';
		$mail->SMTPAuth   = true;
		$mail->Username   = $user;
		$mail->Password   = $pass;
		$mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
		$mail->Port       = 587;
		$mail->Timeout    = 10;
		if ($debug) $mail->SMTPDebug = 2;

		$mail->setFrom($user, 'AuxTalks');
		$mail->addAddress($to);
		$mail->Subject = 'Your AuxTalks verification code';
		$mail->Body    = "Your AuxTalks verification code is: $code\n\nIt expires in 10 minutes.";
		$mail->send();
		return ["status" => "success", "message" => "OTP sent"];
	} catch (Exception $e) {
		echo " [DMZ] Mail error: " . $mail->ErrorInfo . PHP_EOL;
		return ["status" => "error", "message" => "Mail error"];
	}
}
