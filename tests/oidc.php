<?php

// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: Copyright 2026 grommunio GmbH

if ($argc === 1) {
	foreach (['legacy', 'mixed', 'oidc', 'bad-mode', 'bad-uri', 'bad-login-mode'] as $mode) {
		passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($mode), $status);
		if ($status) {
			exit($status);
		}
	}
	passthru(escapeshellarg(PHP_BINARY) . ' -n ' . escapeshellarg(__DIR__ . '/oidc_backend.php'), $status);

	exit($status);
}
$case = $argv[1];
define('OIDC_AUTH_MODE', $case === 'bad-mode' ? 'invalid' : ($case === 'legacy' ? 'legacy' : ($case === 'mixed' ? 'mixed' : 'oidc')));
define('OIDC_AUTHORIZATION_URI', $case === 'bad-uri' ? "https://login.example/\r\nInjected: value" : 'https://login.example/auth/realms/grommunio/protocol/openid-connect/auth');
define('USE_FULLEMAIL_FOR_LOGIN', $case !== 'bad-login-mode');
define('ALLOW_IMPERSONATE', true);
define('CERTIFICATE_OWNER_PARAMETER', 'SSL_CLIENT_S_DN_CN');
class AuthenticationRequiredException extends Exception {}
class FatalMisconfigurationException extends Exception {}
class SLog {
	public static function Write(...$args) {}
}
class Utils {
	public static function IsImpersonatedConnection() {
		return false;
	}
}
class GSync {
	public static $backend;

	public static function GetBackend() {
		return self::$backend;
	}
}
require __DIR__ . '/../lib/request/request.php';
require __DIR__ . '/../lib/request/requestprocessor.php';
$checks = 0;
function check($ok, $why) {
	global $checks;
	++$checks;
	if (!$ok) {
		throw new RuntimeException($why);
	}
}
function reject($call, $class = AuthenticationRequiredException::class) {
	try {
		$call();
	}
	catch (Throwable $e) {
		check($e instanceof $class, 'Expected exception type');

		return;
	}
	check(false, 'Expected rejection');
}
function setRequest($name, $value) {
	$prop = new ReflectionProperty(Request::class, $name);
	$prop->setValue(null, $value);
}
if (str_starts_with($case, 'bad-')) {
	reject(fn () => Request::GetAuthMode(), FatalMisconfigurationException::class);
	echo "{$case}: configuration fails closed\n";

	exit;
}
check(Request::GetAuthMode() === OIDC_AUTH_MODE, 'selected mode');
$headers = implode("\r\n", Request::GetAuthenticationHeaders());
check(str_contains($headers, 'Basic ') === ($case !== 'oidc'), 'Basic challenge policy');
check(str_contains($headers, 'Bearer ') === ($case !== 'legacy'), 'Bearer challenge policy');
check(str_contains($headers, 'Bearer client_id="00000002-0000-0ff1-ce00-000000000000", token_types="app_asserted_user_v1 service_asserted_app_v1", authorization_uri="') === ($case !== 'legacy'), 'Exchange shaped Bearer challenge');
check($case === 'legacy' || str_starts_with($headers, 'WWW-Authenticate: Bearer '), 'Bearer challenge precedes Basic like Exchange');
check(Request::ReadBearerToken([]) === null, 'no header');
$gmail = ['HTTP_USER_AGENT' => 'Android-Mail/2026.10.05.998732664.Release'];
check(Request::GetEffectiveAuthMode($gmail) === ($case === 'mixed' ? 'legacy' : $case), 'Basic-only client gets the legacy policy in mixed mode only');
check(Request::GetEffectiveAuthMode(['HTTP_USER_AGENT' => 'Apple-iPhone17C1/2307.90']) === $case, 'other clients keep the configured policy');
if ($case === 'mixed') {
	reject(fn () => Request::ReadBearerToken($gmail + ['HTTP_AUTHORIZATION' => 'Bearer', 'HTTPS' => 'on']));
	$saved = $_SERVER;
	$_SERVER = $gmail;
	$gmailHeaders = implode("\r\n", Request::GetAuthenticationHeaders());
	$_SERVER = $saved;
	check(str_contains($gmailHeaders, 'Basic ') && !str_contains($gmailHeaders, 'Bearer '), 'Basic-only client is not challenged with Bearer');
}
check(Request::ReadBearerToken(['HTTP_AUTHORIZATION' => 'Basic YTpi']) === null, 'Basic handled separately');
$valid = ['HTTP_AUTHORIZATION' => 'Bearer eyJhbGciOiJSUzI1NiJ9.eyJzdWIiOiIxIn0.c2ln', 'HTTPS' => 'on'];
if ($case === 'legacy') {
	reject(fn () => Request::ReadBearerToken($valid));
}
else {
	$_SERVER = $valid + ['REQUEST_METHOD' => 'POST'];
	$_GET = ['Cmd' => 'Sync', 'DeviceId' => 'fixture', 'DeviceType' => 'Test'];
	set_error_handler(static function ($number, $message) {
		throw new ErrorException($message, 0, $number);
	});

	try {
		Request::Initialize();
	}
	finally {
		restore_error_handler();
	}
	check(Request::IsBearerAuthentication() && Request::GetAuthUser() === false, 'initialize bearer without Basic username, including impersonation-enabled configurations');
	check(Request::GetGETUser() === '' && Request::GetDeviceID() === 'fixture', 'initialize preserves missing user hint and device identity');
	check(Request::ReadBearerToken($valid) === substr($valid['HTTP_AUTHORIZATION'], 7), 'pass token unchanged to verifier');
	foreach (['', 'off', '0'] as $https) {
		reject(fn () => Request::ReadBearerToken(array_replace($valid, ['HTTPS' => $https])));
	}
	reject(fn () => Request::ReadBearerToken(['HTTP_AUTHORIZATION' => $valid['HTTP_AUTHORIZATION'], 'HTTP_X_FORWARDED_PROTO' => 'https']));
	reject(fn () => Request::ReadBearerToken($valid + ['PHP_AUTH_USER' => 'other@example.com']));
	reject(fn () => Request::ReadBearerToken($valid + ['PHP_AUTH_PW' => 'password']));
	reject(fn () => Request::ReadBearerToken($valid + ['REDIRECT_HTTP_AUTHORIZATION' => 'Basic YTpi']));
	foreach (['Bearer ', 'Bearer a.b.c,d.e.f', "Bearer a.b.c\r\nInjected: x", 'Bearer a.b.c=', 'Bearer a b c', 'Bearer a..c', 'Bearer a.b.c d.e.f', 'Digest abc', 'Bearer ' . str_repeat('a', 65536) . '.b.c'] as $bad) {
		reject(fn () => Request::ReadBearerToken(array_replace($valid, ['HTTP_AUTHORIZATION' => $bad])));
	}
	setRequest('bearerToken', Request::ReadBearerToken($valid));
	check(Request::HasAuthenticationInfo(), 'bearer does not require password or username hint');
	check(Request::GetGETUser() === '', 'missing binary-query username can be derived');
	setRequest('getUser', 'other@example.com');
	reject(fn () => Request::SetAuthenticatedUser('mailbox@example.com'));
	setRequest('getUser', '0');
	reject(fn () => Request::SetAuthenticatedUser('mailbox@example.com'));
	setRequest('getUser', 'MAILBOX@example.com');
	Request::SetAuthenticatedUser('mailbox@example.com');
	check(Request::GetAuthUser() === 'mailbox@example.com' && Request::GetGETUser() === 'mailbox@example.com', 'canonical verified identity');
	check(Request::GetAuthPassword() === false && !Request::GetImpersonatedUser(), 'bearer has no password or impersonation');
	GSync::$backend = new class {
		public $accept = true;
		public $calls = 0;

		public function Logon($user, $domain, $password) {
			++$this->calls;

			return $this->accept;
		}
	};
	$_SERVER['SSL_CLIENT_S_DN_CN'] = 'other@example.com';
	reject(fn () => RequestProcessor::Authenticate());
	check(!RequestProcessor::isUserAuthenticated(), 'certificate mismatch leaves request unauthenticated');
	$_SERVER['SSL_CLIENT_S_DN_CN'] = 'MAILBOX@example.com';
	RequestProcessor::Authenticate();
	check(RequestProcessor::isUserAuthenticated(), 'verified identity and certificate owner accepted');
	GSync::$backend->accept = false;
	reject(fn () => RequestProcessor::Authenticate());
	check(!RequestProcessor::isUserAuthenticated(), 'failed subsequent login cannot reuse authentication');
}
setRequest('bearerToken', null);
setRequest('authUser', 'mailbox@example.com');
setRequest('authPassword', 'password');
check(Request::HasAuthenticationInfo() === ($case !== 'oidc'), 'password policy cannot bypass OIDC');
if ($case === 'oidc') {
	reject(fn () => RequestProcessor::Authenticate());
}
else {
	GSync::$backend = new class {
		public $calls = 0;

		public function Logon(...$args) {
			++$this->calls;

			return true;
		}
	};
	$_SERVER['SSL_CLIENT_S_DN_CN'] = 'different@example.com';
	reject(fn () => RequestProcessor::Authenticate());
	check(GSync::$backend->calls === 0, 'Basic certificate mismatch rejected before any backend login');
	$_SERVER['SSL_CLIENT_S_DN_CN'] = 'MAILBOX@example.com';
	RequestProcessor::Authenticate();
	check(GSync::$backend->calls === 1 && RequestProcessor::isUserAuthenticated(), 'matching Basic certificate allows backend login');
}
echo "{$case}: {$checks} OIDC request checks passed\n";
