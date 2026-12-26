<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 * SPDX-FileCopyrightText: Copyright 2026 grommunio GmbH
 *
 * Reads certificate revocation lists (RFC 5280)
 */

class Crl {
	private const DIGESTS = [
		'2a864886f70d01010b' => 'sha256', // RSA
		'2a864886f70d01010c' => 'sha384',
		'2a864886f70d01010d' => 'sha512',
		'2a8648ce3d040302' => 'sha256', // ECDSA
		'2a8648ce3d040303' => 'sha384',
		'2a8648ce3d040304' => 'sha512',
	];
	private const OID_ISSUINGDISTRIBUTIONPOINT = '551d1c';

	/**
	 * Checks if a certificate is revoked.
	 *
	 * @param string $crl         DER or PEM
	 * @param string $url         source of the CRL
	 * @param string $certificate PEM
	 * @param string $issuer      PEM
	 *
	 * @return null|bool null if unknown
	 */
	public static function IsRevoked($crl, $url, $certificate, $issuer) {
		try {
			return self::check(self::toDer($crl), $url, $certificate, $issuer);
		}
		catch (UnexpectedValueException $e) {
			SLog::Write(LOGLEVEL_WARN, sprintf("Crl::IsRevoked(): CRL from '%s' not usable: %s", $url, $e->getMessage()));
		}

		return null;
	}

	private static function check($crl, $url, $certificate, $issuer) {
		$pos = 0;
		$list = self::read($crl, $pos, strlen($crl), 0x30);
		$pos = $list['start'];
		$tbs = self::read($crl, $pos, $list['end'], 0x30);
		$tbsEnd = $pos;
		$algorithm = self::read($crl, $pos, $list['end'], 0x30);
		$signature = self::read($crl, $pos, $list['end'], 0x03);

		$pos = $algorithm['start'];
		$digest = self::DIGESTS[bin2hex(self::content($crl, self::read($crl, $pos, $algorithm['end'], 0x06)))] ?? null;
		$keyUsage = openssl_x509_parse($issuer)['extensions']['keyUsage'] ?? 'CRL Sign';
		// skip the unused bits byte of the signature
		if (!$digest || !str_contains($keyUsage, 'CRL Sign') ||
				openssl_verify(substr($crl, $list['start'], $tbsEnd - $list['start']), substr(self::content($crl, $signature), 1), $issuer, $digest) !== 1) {
			throw new UnexpectedValueException('invalid signature');
		}

		[$serial, $issuerName] = self::getSerialAndIssuer(self::toDer($certificate));
		$pos = $tbs['start'];
		$field = self::read($crl, $pos, $tbs['end']);
		if ($field['tag'] == 0x02) { // version
			self::read($crl, $pos, $tbs['end'], 0x30);
		}
		if (self::content($crl, self::read($crl, $pos, $tbs['end'], 0x30)) !== $issuerName) {
			throw new UnexpectedValueException('other issuer');
		}
		if (self::readTime($crl, $pos, $tbs['end']) > time() || self::readTime($crl, $pos, $tbs['end']) < time()) {
			throw new UnexpectedValueException('not valid at this time');
		}

		$revoked = false;
		while ($pos < $tbs['end']) {
			$field = self::read($crl, $pos, $tbs['end']);
			if ($field['tag'] == 0x30) { // revokedCertificates
				$entryPos = $field['start'];
				while (!$revoked && $entryPos < $field['end']) {
					$entry = self::read($crl, $entryPos, $field['end'], 0x30);
					$serialPos = $entry['start'];
					$revoked = self::content($crl, self::read($crl, $serialPos, $entry['end'], 0x02)) === $serial;
				}
			}
			elseif ($field['tag'] == 0xA0) { // crlExtensions
				$isCA = str_contains(openssl_x509_parse($certificate)['extensions']['basicConstraints'] ?? '', 'CA:TRUE');
				self::checkExtensions($crl, $field, $url, $isCA);
			}
		}

		return $revoked;
	}

	/**
	 * Checks if the CRL covers the certificate.
	 *
	 * @param string $crl
	 * @param array  $field
	 * @param string $url
	 * @param bool   $isCA
	 */
	private static function checkExtensions($crl, $field, $url, $isCA) {
		$pos = $field['start'];
		$extensions = self::read($crl, $pos, $field['end'], 0x30);
		$pos = $extensions['start'];
		while ($pos < $extensions['end']) {
			$extension = self::read($crl, $pos, $extensions['end'], 0x30);
			$valuePos = $extension['start'];
			$oid = bin2hex(self::content($crl, self::read($crl, $valuePos, $extension['end'], 0x06)));
			$value = self::read($crl, $valuePos, $extension['end']);
			$critical = $value['tag'] == 0x01 && self::content($crl, $value) !== "\x00";
			if ($oid !== self::OID_ISSUINGDISTRIBUTIONPOINT) {
				if ($critical) { // e.g. delta CRL
					throw new UnexpectedValueException('unknown critical extension');
				}

				continue;
			}
			if ($value['tag'] == 0x01) {
				$value = self::read($crl, $valuePos, $extension['end'], 0x04);
			}
			$valuePos = $value['start'];
			$scope = self::read($crl, $valuePos, $value['end'], 0x30);
			$valuePos = $scope['start'];
			while ($valuePos < $scope['end']) {
				$part = self::read($crl, $valuePos, $scope['end']);
				$matches = match ($part['tag']) {
					0xA0 => str_contains(self::content($crl, $part), $url),
					0x81 => !$isCA, // onlyContainsUserCerts
					0x82 => $isCA, // onlyContainsCACerts
					default => false,
				};
				if (!$matches) {
					throw new UnexpectedValueException('not for this certificate');
				}
			}
		}
	}

	private static function getSerialAndIssuer($der) {
		$pos = 0;
		$certificate = self::read($der, $pos, strlen($der), 0x30);
		$pos = $certificate['start'];
		$tbs = self::read($der, $pos, $certificate['end'], 0x30);
		$pos = $tbs['start'];
		$field = self::read($der, $pos, $tbs['end']);
		if ($field['tag'] == 0xA0) { // version
			$field = self::read($der, $pos, $tbs['end'], 0x02);
		}
		self::read($der, $pos, $tbs['end'], 0x30); // signature algorithm

		return [self::content($der, $field), self::content($der, self::read($der, $pos, $tbs['end'], 0x30))];
	}

	/**
	 * Reads a DER element and moves $pos behind it.
	 *
	 * @param string   $der
	 * @param int      $pos
	 * @param int      $end
	 * @param null|int $tag expected tag
	 *
	 * @return array
	 */
	private static function read($der, &$pos, $end, $tag = null) {
		if ($pos + 2 > $end || ($tag !== null && ord($der[$pos]) != $tag)) {
			throw new UnexpectedValueException('malformed');
		}
		$found = ord($der[$pos]);
		$length = ord($der[$pos + 1]);
		$pos += 2;
		if ($length > 0x80) {
			$bytes = $length & 0x7F;
			if ($bytes > 4 || $pos + $bytes > $end) {
				throw new UnexpectedValueException('malformed');
			}
			$length = hexdec(bin2hex(substr($der, $pos, $bytes)));
			$pos += $bytes;
		}
		elseif ($length == 0x80) {
			throw new UnexpectedValueException('malformed');
		}
		if ($length > $end - $pos) {
			throw new UnexpectedValueException('malformed');
		}
		$start = $pos;
		$pos += $length;

		return ['tag' => $found, 'start' => $start, 'end' => $pos];
	}

	private static function content($der, $element) {
		return substr($der, $element['start'], $element['end'] - $element['start']);
	}

	private static function readTime($der, &$pos, $end) {
		$element = self::read($der, $pos, $end);
		$format = [0x17 => 'ymdHis\Z', 0x18 => 'YmdHis\Z'][$element['tag']] ?? null;
		$time = $format ? DateTime::createFromFormat($format, self::content($der, $element), new DateTimeZone('UTC')) : false;
		if (!$time) {
			throw new UnexpectedValueException('invalid time');
		}

		return $time->getTimestamp();
	}

	private static function toDer($data) {
		if (preg_match('/^-----BEGIN [A-Z0-9 ]+-----([^-]+)-----END/', $data, $matches)) {
			return base64_decode($matches[1]);
		}

		return $data;
	}
}
