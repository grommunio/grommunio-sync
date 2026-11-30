<?php

// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: Copyright 2026 grommunio GmbH

// Exercise the real entry point, provisioning manager and WBXML handler with
// accepted and rejected credentials. Backend, cache and wipe acknowledgements are isolated:
// no mailbox, Redis connection or real Admin API is used.
if (extension_loaded('mapi')) {
	fwrite(STDERR, "Run this isolated fixture with php -n (without the MAPI extension).\n");
	exit(1);
}
if ($argc === 1) {
	foreach (['bearer-wipe', 'bearer-ack', 'bearer-account-wipe', 'bearer-no-wipe', 'bearer-sync', 'bearer-no-user', 'bearer-no-user-ack', 'bearer-no-user-no-wipe', 'bearer-no-user-sync', 'bearer-options', 'bearer-options-user', 'bearer-options-valid', 'bearer-options-user-valid', 'basic-wipe', 'basic-no-wipe'] as $case) {
		passthru(escapeshellarg(PHP_BINARY) . ' -n ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($case), $status);
		if ($status) {
			exit($status);
		}
	}
	exit;
}
$case = $argv[1];
define('GSYNC_CONFIG', __FILE__);
define('OIDC_AUTH_MODE', 'mixed');
define('OIDC_AUTHORIZATION_URI', 'https://login.example.test/adfs/oauth2/authorize');
define('USE_FULLEMAIL_FOR_LOGIN', true);
define('ALLOW_IMPERSONATE', true);
define('PROVISIONING', true);
define('SCRIPT_TIMEOUT', 30);
$fixtureDir = sys_get_temp_dir() . '/gsync-oidc-' . bin2hex(random_bytes(8));
mkdir($fixtureDir, 0700);
define('ADMIN_API_WIPE_ENDPOINT', $fixtureDir . '/');
$fixturePath = $fixtureDir . '/mailbox@example.test?devices=fixture';
$wipeStatus = match ($case) {
	'bearer-no-wipe', 'bearer-no-user-no-wipe', 'basic-no-wipe' => 1,
	'bearer-account-wipe' => 16,
	default => 2,
};
file_put_contents($fixturePath, json_encode(['data' => ['fixture' => ['status' => $wipeStatus]]]));
register_shutdown_function(static function () use ($fixturePath, $fixtureDir) {
	unlink($fixturePath);
	rmdir($fixtureDir);
});
class SLog {
	public static $events = [];
	public static function Initialize() {}
	public static function Write($level, $message, ...$args) {
		if ($message === '-------- Start') {
			self::$events[] = 'start';
		}
	}
	public static function IsWbxmlDebugEnabled() { return false; }
}
class InterProcessData {
	protected static $devid;
	protected $allocate;
	protected $type;

	public function __construct() {}
	protected function initializeParams() { self::$devid = Request::GetDeviceID(); }
	protected function getData($key) { return ['DevicePasswordEnabled' => 0]; }
	protected function getDeviceUserData(...$args) { return null; }
}
class GSync {
	public const COMMAND_SYNC = 0;
	public const COMMAND_PROVISION = 20;
	public static $manager;
	public static $backend;
	public static $input;
	public static $wipeUpdates = [];
	public static $errors = [];
	private static $deviceManager;

	public static function CheckConfig() {}
	public static function CheckAdvancedConfig() {
		(new ReflectionProperty(Request::class, 'input'))->setValue(null, self::$input);
	}
	public static function GetBackend() { return self::$backend; }
	public static function CommandNeedsProvisioning($command) { return false; }
	public static function CommandNeedsAuthentication($command) { return $command !== self::COMMAND_PROVISION; }
	public static function CommandNeedsPlainInput($command) { return false; }
	public static function GetDeviceManager($initialize = true) {
		if ($initialize && !self::$deviceManager) {
			self::$deviceManager = new class {
				public function IsDeviceBlocked() { return false; }
				public function AnnounceASVersion() { return false; }
				public function Save() {}
			};
		}

		return self::$deviceManager;
	}
	public static function GetServerHeader() { return 'MS-Server-ActiveSync: fixture'; }
	public static function GetSupportedProtocolVersions() { return 'MS-ASProtocolVersions: 16.1'; }
	public static function GetSupportedCommands() { return 'MS-ASProtocolCommands: Sync,Provision'; }
	public static function TrackConnection() {}
	public static function GetRequestHandlerForCommand($command) { return new Provisioning(); }
	public static function GetTopCollector() {
		return new class {
			public function AnnounceInformation(...$args) {}
		};
	}
	public static function GetProvisioningManager() {
		if (!self::$manager) {
			self::$manager = new class extends ProvisioningManager {
				public function SetProvisioningWipeStatus($status) {
					$user = (new ReflectionProperty(ProvisioningManager::class, 'provUser'))->getValue($this);
					GSync::$wipeUpdates[] = [$user, $status];

					return true;
				}
			};
		}

		return self::$manager;
	}
	public static function PrintGrommunioSyncLegal(...$args) { self::$errors[] = $args; }
}
require __DIR__ . '/../vendor/autoload.php';
GSync::$backend = new class {
	public $calls = 0;
	public function Logon(...$args) {
		global $case;
		++$this->calls;
		SLog::$events[] = 'authenticate';
		if (str_ends_with($case, '-valid')) {
			Request::SetAuthenticatedUser('mailbox@example.test');

			return true;
		}

		return false;
	}
	public function Logoff() {}
};
$payload = rtrim(strtr(base64_encode(json_encode([
	'preferred_username' => 'MAILBOX@example.test',
	'exp' => str_ends_with($case, '-valid') ? time() + 3600 : 1,
])), '+/', '-_'), '=');
$_GET = ['Cmd' => str_ends_with($case, '-sync') ? 'Sync' : 'Provision', 'User' => 'MAILBOX@example.test', 'DeviceId' => 'fixture', 'DeviceType' => 'iPhone'];
$_SERVER = [
	'REQUEST_METHOD' => str_contains($case, 'options') ? 'OPTIONS' : 'POST',
	'REQUEST_TIME_FLOAT' => microtime(true),
	'REMOTE_ADDR' => '192.0.2.1',
	'HTTP_MS_ASPROTOCOLVERSION' => '16.1',
	'HTTP_USER_AGENT' => 'Apple-iPhone/fixture',
	'HTTP_AUTHORIZATION' => 'Bearer e30.' . $payload . '.c2ln',
	'HTTPS' => 'on',
];
if (str_starts_with($case, 'bearer-no-user') || in_array($case, ['bearer-options', 'bearer-options-valid'], true)) {
	unset($_GET['User']);
}
if (str_starts_with($case, 'basic-')) {
	$_SERVER['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode('mailbox@example.test:wrong');
	$_SERVER['PHP_AUTH_USER'] = 'mailbox@example.test';
	$_SERVER['PHP_AUTH_PW'] = 'wrong';
}
// Use a phase-two policy request for delivery, or a RemoteWipe acknowledgement.
GSync::$input = fopen('php://memory', 'w+');
$encoder = new WBXMLEncoder(GSync::$input);
$encoder->startWBXML();
$encoder->startTag(SYNC_PROVISION_PROVISION);
if (str_ends_with($case, '-ack')) {
	$encoder->startTag(SYNC_PROVISION_REMOTEWIPE);
	$encoder->startTag(SYNC_PROVISION_STATUS);
	$encoder->content(1);
	$encoder->endTag();
	$encoder->endTag();
}
else {
	$encoder->startTag(SYNC_PROVISION_POLICIES);
	$encoder->startTag(SYNC_PROVISION_POLICY);
	foreach ([SYNC_PROVISION_POLICYTYPE => 'MS-EAS-Provisioning-WBXML', SYNC_PROVISION_POLICYKEY => '123456789', SYNC_PROVISION_STATUS => '1'] as $tag => $value) {
		$encoder->startTag($tag);
		$encoder->content($value);
		$encoder->endTag();
	}
	$encoder->endTag();
	$encoder->endTag();
}
$encoder->endTag();
rewind(GSync::$input);
http_response_code(200);
ini_set('memory_limit', '-1');
set_error_handler(static function ($number, $message) {
	throw new ErrorException($message, 0, $number);
});
ob_start();
require __DIR__ . '/../index.php';
$body = ob_get_clean();
restore_error_handler();
$checks = 0;
function check($ok, $why) {
	global $checks;
	++$checks;
	if (!$ok) {
		throw new RuntimeException($why);
	}
}
$delivered = in_array($case, ['bearer-wipe', 'bearer-ack', 'bearer-account-wipe', 'bearer-no-user', 'bearer-no-user-ack', 'basic-wipe'], true);
$authenticated = str_ends_with($case, '-valid');
check(http_response_code() === ($delivered || $authenticated ? 200 : 401), 'expected HTTP result for ' . $case);
check(GSync::$backend->calls === ($delivered ? 0 : 1), 'pending-wipe provisioning bypasses login with or without User');
check(RequestProcessor::isUserAuthenticated() === $authenticated, 'only a verified token authenticates the request');
check(SLog::$events === ($delivered ? ['start'] : ['start', 'authenticate']), 'request start is logged before authentication');
check(GSync::$errors === [], 'no unexpected entry-point exception');
if ($delivered) {
	$expectedStatus = match ($case) {
		'bearer-ack', 'bearer-no-user-ack' => SYNC_PROVISION_RWSTATUS_WIPED,
		'bearer-account-wipe' => SYNC_PROVISION_RWSTATUS_REQUESTED_ACCOUNT_ONLY,
		default => SYNC_PROVISION_RWSTATUS_REQUESTED,
	};
	check(GSync::$wipeUpdates === [['mailbox@example.test', $expectedStatus]], 'wipe delivery or acknowledgement uses the claimed mailbox');
	$response = fopen('php://memory', 'w+');
	fwrite($response, $body);
	rewind($response);
	$decoder = new WBXMLDecoder($response);
	$tags = [];
	while ($element = $decoder->getElement()) {
		if ($element[EN_TYPE] === EN_TYPE_STARTTAG) {
			$tags[] = $element[EN_TAG];
		}
	}
	check(in_array($case === 'bearer-account-wipe' ? SYNC_PROVISION_ACCOUNTONLYREMOTEWIPE : SYNC_PROVISION_REMOTEWIPE, $tags, true), 'response contains the intended wipe command');
	if (Request::IsBearerAuthentication() && !$authenticated) {
		check(Request::GetAuthUser() === 'mailbox@example.test', 'wipe lookup uses the provisional Bearer login name');
	}
}
else {
	check(GSync::$wipeUpdates === [] && $body === '', 'OPTIONS and failed authentication do not deliver wipe or mailbox data');
	if (str_contains($case, 'options')) {
		check(GSync::$manager === null, 'OPTIONS does not reach provisioning');
	}
}
if ($authenticated) {
	check(Request::GetGETUser() === 'mailbox@example.test', 'verified token supplies the mailbox name');
}
echo "{$case}: {$checks} delayed authentication checks passed\n";
