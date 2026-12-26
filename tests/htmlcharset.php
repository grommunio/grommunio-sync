<?php

// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: Copyright 2026 grommunio GmbH

// MAPIUtils::ConvertHtmlToUtf8() with HTML that does not fit the code page of
// its item. No mailbox is accessed. Run with: php tests/htmlcharset.php
require __DIR__ . '/../lib/core/gsyncdefs.php';
class SLog {
	public static $lines = [];

	public static function Write($level, $message) {
		self::$lines[] = $message;
	}
}
class Utils {
	public static function GetCodepageCharset($codepage) {
		return [932 => "shift_jis", 1252 => "windows-1252", 20127 => "us-ascii", 28591 => "iso-8859-1", 65001 => "utf-8"][$codepage] ?? "iso-8859-15";
	}
}
require __DIR__ . '/../lib/grommunio/mapiutils.php';
$checks = 0;
function check($ok, $why) {
	global $checks;
	++$checks;
	if (!$ok) {
		throw new RuntimeException($why);
	}
}
function page($body, $charset = false, $before = '') {
	return '<html><head>' . $before . ($charset ? '<meta http-equiv="Content-Type" content="text/html; charset=' . $charset . '">' : '') . '</head><body><p>' . $body . '</p></body></html>';
}
// a PHP error of iconv() must not get out of the conversion
set_error_handler(static function ($number, $message) {
	throw new ErrorException($message, 0, $number);
});
// code page of the item, HTML as stored, what the device has to get, whether the fallback is logged
$cases = [
	'text that is valid in its code page' => [28591, page("f\xFCr"), page("für"), false],
	'us-ascii without special characters' => [20127, page("plain"), page("plain"), false],
	'UTF-8 in another code page is passed on' => [20127, page("für €"), page("für €"), false],
	'the UTF-8 code page is passed on' => [65001, page("f\xFCr"), page("f\xFCr"), false],
	'no text' => [20127, "", "", false],
	'charset of the meta tag' => [20127, page("f\xFCr Gr\xFC\xDFe", 'iso-8859-1'), page("für Grüße", 'iso-8859-1'), true],
	'iso-8859-1 in the meta tag is windows-1252' => [20127, page("5 \x80 \x93x\x94", 'ISO-8859-1'), page("5 € “x”", 'ISO-8859-1'), true],
	'short form of the meta tag' => [20127, "<meta charset='koi8-r'>\xF0\xD2\xC9\xD7\xC5\xD4", "<meta charset='koi8-r'>Привет", true],
	'windows-1252 without a meta tag' => [20127, page("5 \x80 \x93x\x94"), page("5 € “x”"), true],
	'meta tag that names UTF-16' => [20127, page("f\xFCr", 'utf-16'), page("für", 'utf-16'), true],
	'meta tag that names the wrong charset' => [20127, page("f\xFCr", 'utf-8'), page("für", 'utf-8'), true],
	'meta tag that names no charset' => [20127, page("f\xFCr", 'no-such-charset'), page("für", 'no-such-charset'), true],
	'meta tag behind the first 1024 bytes' => [20127, page("\xF0", 'koi8-r', '<!--' . str_repeat('-', 1024) . '-->'), page("ð", 'koi8-r', '<!--' . str_repeat('-', 1024) . '-->'), true],
	'invalid characters of a declared charset' => [932, page("\x82\xB1\x87\x40\x82\xF1"), page("こん"), true],
	'undefined byte of windows-1252' => [1252, page("caf\xE9 \x81"), page("café "), true],
	'undefined byte without a declaration' => [20127, page("caf\xE9 \x93\x81"), page("café “"), true],
];
foreach ($cases as $name => [$cpid, $html, $expected, $logged]) {
	SLog::$lines = [];
	$utf8 = MAPIUtils::ConvertHtmlToUtf8($cpid, $html);
	check($utf8 === $expected, $name . ': got ' . var_export($utf8, true));
	check(count(SLog::$lines) === ($logged ? 1 : 0), $name . ': ' . count(SLog::$lines) . ' log lines');
}
// whatever the bytes and the code page, there is a body and it is UTF-8
$bytes = '';
for ($i = 1; $i < 256; ++$i) {
	$bytes .= chr($i);
}
foreach ([932, 936, 949, 950, 1252, 20127, 28591, 28597, 50220, 51932, 65000, 0] as $cpid) {
	$utf8 = MAPIUtils::ConvertHtmlToUtf8($cpid, page($bytes));
	check(is_string($utf8) && $utf8 !== '' && preg_match('//u', $utf8) === 1, 'code page ' . $cpid . ' with every byte: ' . var_export($utf8, true));
}

// the error handler of the caller is in place again
try {
	iconv("us-ascii", "utf-8", "\xFF");
	check(false, 'iconv() error did not reach the handler');
}
catch (ErrorException $e) {
	check(true, '');
}
restore_error_handler();
echo "htmlcharset: {$checks} conversion checks passed\n";
