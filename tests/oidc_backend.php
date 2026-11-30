<?php

// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: Copyright 2026 grommunio GmbH

// Run with php -n: every MAPI operation below is a stub; no mailbox is accessed.
if (extension_loaded('mapi')) {
	fwrite(STDERR, "Run this isolated fixture with php -n (without the MAPI extension).\n");

	exit(1);
}
define('OIDC_AUTH_MODE', 'mixed');
define('OIDC_AUTHORIZATION_URI', 'https://login.example.test/auth/realms/mail/protocol/openid-connect/auth');
define('USE_FULLEMAIL_FOR_LOGIN', true);
define('ALLOW_IMPERSONATE', true);
define('CERTIFICATE_OWNER_PARAMETER', 'SSL_CLIENT_S_DN_CN');
define('LOGBACKEND_CLASS', 'RecordingLog');
require __DIR__ . '/../lib/core/gsyncdefs.php';
define('LOGLEVEL', LOGLEVEL_OFF);
define('LOGUSERLEVEL', LOGLEVEL_OFF);
class AuthenticationRequiredException extends Exception {}
class FatalMisconfigurationException extends Exception {}
class ServiceUnavailableException extends Exception {}
class MAPIException extends Exception {}
class StoreAccessReached extends Exception {}
class InterProcessData {
	protected $allocate;
	protected $type;

	public function __construct() {}
}
class Utils {
	public static function SplitDomainUser($user) {
		return [$user, ''];
	}
}
require __DIR__ . '/../lib/log/log.php';
require __DIR__ . '/../lib/log/filelog.php';
class RecordingLog extends Log {
	protected function Write($level, $message) {}

	public function WriteForUser($level, $message) {}
}
$specialLogUsers = ['mailbox@example.test'];
require __DIR__ . '/../lib/core/slog.php';
require __DIR__ . '/../lib/request/request.php';
require __DIR__ . '/../lib/interface/ibackend.php';
require __DIR__ . '/../lib/interface/isearchprovider.php';
require __DIR__ . '/../lib/interface/istatemachine.php';
$loginMode = 'accept';
$storeCalls = 0;
$loginCalls = 0;
$lastHint = null;
$hresult = 0;
if (!extension_loaded('mapi')) {
	function mapi_load_mapidefs($unused) {
		define('MAPI_E_NETWORK_ERROR', 0x80040115);
	}
	function mapi_prop_tag($type, $id) {
		return ($id << 16) | $type;
	}
	function mapi_logon_oidc($token, $hint, &$canonical) {
		global $loginMode, $loginCalls, $lastHint;
		++$loginCalls;
		$lastHint = $hint;
		if ($loginMode === 'exception') {
			throw new MAPIException('fixture detail must not escape');
		}
		if ($loginMode === 'reject') {
			return false;
		}
		$canonical = 'mailbox@example.test';

		return true;
	}
	function mapi_last_hresult() {
		global $hresult;

		return $hresult;
	}
	function mapi_getmsgstorestable($session) {
		global $storeCalls;
		++$storeCalls;

		throw new StoreAccessReached();
	}
}
require __DIR__ . '/../lib/grommunio/grommunio.php';
$checks = 0;
function check($ok, $why) {
	global $checks;
	++$checks;
	if (!$ok) {
		throw new RuntimeException($why);
	}
}
function expect($type, $call) {
	try {
		$call();
	}
	catch (Throwable $e) {
		check($e instanceof $type, 'Expected ' . $type . ', got ' . get_class($e));

		return $e;
	}

	throw new RuntimeException('Expected ' . $type);
}
function requestField($field, $value) {
	(new ReflectionProperty(Request::class, $field))->setValue(null, $value);
}
ini_set('memory_limit', '-1');
$_GET = ['Cmd' => 'Sync', 'DeviceId' => 'fixture', 'DeviceType' => 'Test'];
$payload = rtrim(strtr(base64_encode(json_encode(['preferred_username' => 'MAILBOX@example.test'])), '+/', '-_'), '=');
$_SERVER = ['REQUEST_METHOD' => 'POST', 'HTTP_AUTHORIZATION' => 'Bearer e30.' . $payload . '.c2ln', 'HTTPS' => 'on'];
set_error_handler(static function ($number, $message) {
	throw new ErrorException($message, 0, $number);
});
Request::Initialize();
SLog::Initialize();
$logger = (new ReflectionProperty(SLog::class, 'logger'))->getValue();
check($logger->GetAuthUser() === 'mailbox@example.test' && $logger->GetUser() === 'mailbox@example.test', 'logger starts with the provisional token identity');
$_SERVER['SSL_CLIENT_S_DN_CN'] = 'other@example.test';
expect(AuthenticationRequiredException::class, fn () => (new Grommunio())->Logon(false, false, false));
check($loginCalls === 1 && $storeCalls === 0, 'canonical token identity checked against certificate before any store access');
check($lastHint === 'mailbox@example.test', 'derived username is sent as a consistency hint to the verifier');
check($logger->GetAuthUser() === 'mailbox@example.test', 'certificate rejection leaves the provisional log name unchanged');
$_SERVER['SSL_CLIENT_S_DN_CN'] = 'MAILBOX@example.test';
requestField('getUser', null);
expect(StoreAccessReached::class, fn () => (new Grommunio())->Logon(false, false, false));
check($storeCalls === 1, 'matching certificate permits first mailbox operation');
check(Request::GetAuthUser() === 'mailbox@example.test' && Request::GetGETUser() === 'mailbox@example.test', 'canonical identity precedes mailbox access');
check($logger->GetAuthUser() === 'mailbox@example.test' && $logger->GetUser() === 'mailbox@example.test', 'logger identity refreshed from verifier');
check($logger->IsAuthUserInSpecialLogUsers(), 'canonical special-user logging is enabled');
foreach (['other@example.test', '0'] as $hint) {
	requestField('getUser', $hint);
	expect(AuthenticationRequiredException::class, fn () => (new Grommunio())->Logon(false, false, false));
	check($lastHint === $hint && $storeCalls === 1, 'mismatching user hint cannot cause mailbox access');
}
requestField('getUser', 'mailbox@example.test');
requestField('authUserString', 'other@example.test');
expect(AuthenticationRequiredException::class, fn () => (new Grommunio())->Logon(false, false, false));
check($storeCalls === 1, 'a different provisional login name cannot cause mailbox access');
requestField('authUserString', 'mailbox@example.test');
requestField('getUser', null);
$loginMode = 'reject';
check((new Grommunio())->Logon(false, false, false) === false && $storeCalls === 1, 'rejected token never opens a mailbox');
$hresult = MAPI_E_NETWORK_ERROR;
expect(ServiceUnavailableException::class, fn () => (new Grommunio())->Logon(false, false, false));
$loginMode = 'exception';
$e = expect(AuthenticationRequiredException::class, fn () => (new Grommunio())->Logon(false, false, false));
check($e->getMessage() === 'Bearer authentication failed', 'backend exception details are not returned');
check(array_reduce($e->getTrace(), static fn ($safe, $frame) => $safe && !isset($frame['args']), true), 'exception traces omit bearer function arguments');
$fileLogger = new FileLog();
(new ReflectionProperty(FileLog::class, 'log_to_user_file'))->setValue($fileLogger, 'old.log');
$fileLogger->SetAuthUser('mailbox@example.test');
check((new ReflectionProperty(FileLog::class, 'log_to_user_file'))->getValue($fileLogger) === false, 'canonical identity invalidates cached log filename');
restore_error_handler();
echo "backend: {$checks} OIDC lifecycle checks passed\n";
