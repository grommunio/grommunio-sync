<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 * SPDX-FileCopyrightText: Copyright 2007-2016 Zarafa Deutschland GmbH
 * SPDX-FileCopyrightText: Copyright 2020-2022 grommunio GmbH
 *
 * Provides the ValidateCert command
 */

class ValidateCert extends RequestProcessor {
	private const MAXCERTIFICATES = 20;
	private const MAXCHAINLENGTH = 10;
	private const CRLTIMEOUT = 15; // seconds per request
	private const CRLMAXSIZE = 10485760;

	private $chain = [];
	private $chainFile;
	private $deadline;

	/**
	 * Handles the ValidateCert command.
	 *
	 * @param int $commandCode
	 *
	 * @return bool
	 */
	public function Handle($commandCode) {
		// Parse input
		if (!self::$decoder->getElementStartTag(SYNC_VALIDATECERT_VALIDATECERT)) {
			return false;
		}

		$validateCert = new SyncValidateCert();
		$validateCert->Decode(self::$decoder);

		if (!self::$decoder->getElementEndTag()) {
			return false;
		} // SYNC_VALIDATECERT_VALIDATECERT

		$certificates = $validateCert->certificates ?? [];
		$chain = $validateCert->certificatechain ?? [];
		$status = SYNC_VALIDATECERTSTATUS_SUCCESS;
		if (empty($certificates) || max(count($certificates), count($chain)) > self::MAXCERTIFICATES) {
			$status = SYNC_VALIDATECERTSTATUS_PROTOCOLLERROR;
			$certificates = [];
		}
		elseif (!$this->setChain($chain)) {
			$status = SYNC_VALIDATECERTSTATUS_SERVERERROR;
			$certificates = [];
		}
		$this->deadline = time() + self::CRLTIMEOUT;

		self::$encoder->startWBXML();
		self::$encoder->startTag(SYNC_VALIDATECERT_VALIDATECERT);

		self::$encoder->startTag(SYNC_VALIDATECERT_STATUS);
		self::$encoder->content($status);
		self::$encoder->endTag(); // SYNC_VALIDATECERT_STATUS

		foreach ($certificates as $certificate) {
			self::$encoder->startTag(SYNC_VALIDATECERT_CERTIFICATE);
			self::$encoder->startTag(SYNC_VALIDATECERT_STATUS);
			self::$encoder->content($this->validate($certificate, !empty($validateCert->checkCRL)));
			self::$encoder->endTag(); // SYNC_VALIDATECERT_STATUS
			self::$encoder->endTag(); // SYNC_VALIDATECERT_CERTIFICATE
		}

		self::$encoder->endTag(); // SYNC_VALIDATECERT_VALIDATECERT

		return true;
	}

	/**
	 * Stores the chain in a file, as needed by checkPurpose().
	 *
	 * @param array $certificates
	 *
	 * @return bool
	 */
	private function setChain($certificates) {
		$this->chain = array_filter(array_map([$this, 'toPem'], $certificates));
		if (empty($this->chain)) {
			return true;
		}
		$this->chainFile = tmpfile();
		$data = implode('', $this->chain);

		return $this->chainFile && fwrite($this->chainFile, $data) === strlen($data) && fflush($this->chainFile);
	}

	/**
	 * Converts a base64 encoded certificate to PEM.
	 *
	 * @param string $certificate
	 *
	 * @return false|string
	 */
	private function toPem($certificate) {
		$pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode(base64_decode((string) $certificate)), 64, "\n") . "-----END CERTIFICATE-----\n";

		return @openssl_x509_read($pem) ? $pem : false;
	}

	/**
	 * Validates a certificate.
	 *
	 * @param string $certificate base64 encoded
	 * @param bool   $checkCRL
	 *
	 * @return int SYNC_VALIDATECERTSTATUS_*
	 */
	private function validate($certificate, $checkCRL) {
		$pem = $this->toPem($certificate);
		if (!$pem) {
			return SYNC_VALIDATECERTSTATUS_INCORRECTDIGIDINFO;
		}

		$valid = $this->checkPurpose($pem, X509_PURPOSE_SMIME_SIGN);
		if ($valid === true) {
			return $checkCRL ? $this->checkRevocation($pem) : SYNC_VALIDATECERTSTATUS_SUCCESS;
		}
		if ($valid !== false) {
			return SYNC_VALIDATECERTSTATUS_SERVERERROR;
		}

		$info = openssl_x509_parse($pem);
		if (time() < $info['validFrom_time_t'] || time() > $info['validTo_time_t']) {
			return SYNC_VALIDATECERTSTATUS_DIGIDNOTVALID;
		}
		if (!$info['purposes'][X509_PURPOSE_SMIME_SIGN][0]) {
			return SYNC_VALIDATECERTSTATUS_DIGIDNOTVALIDFORSIGN;
		}

		return SYNC_VALIDATECERTSTATUS_DIGIDUNTRUSTED;
	}

	/**
	 * Verifies a certificate up to a trusted root.
	 *
	 * @param string $pem
	 * @param int    $purpose
	 *
	 * @return bool|int -1 on error
	 */
	private function checkPurpose($pem, $purpose) {
		return openssl_x509_checkpurpose(
			$pem,
			$purpose,
			defined('CAINFO') && CAINFO ? [CAINFO] : [],
			$this->chainFile ? stream_get_meta_data($this->chainFile)['uri'] : null
		);
	}

	/**
	 * Checks a certificate and its issuers for revocation.
	 *
	 * @param string $pem
	 *
	 * @return int SYNC_VALIDATECERTSTATUS_*
	 */
	private function checkRevocation($pem) {
		for ($depth = 0; $depth < self::MAXCHAINLENGTH; ++$depth) {
			// root
			if (openssl_x509_verify($pem, $pem) === 1) {
				return SYNC_VALIDATECERTSTATUS_SUCCESS;
			}
			$issuer = $this->findIssuer($pem);
			if (!$issuer) {
				return SYNC_VALIDATECERTSTATUS_DIGIDREVSTATUSUNVALIDATED;
			}

			$status = SYNC_VALIDATECERTSTATUS_DIGIDREVSTATUSUNVALIDATED;
			$revoked = null;
			$extensions = openssl_x509_parse($pem)['extensions'] ?? [];
			preg_match_all('/URI:(https?:\/\/\S+)/i', $extensions['crlDistributionPoints'] ?? '', $matches);
			foreach ($matches[1] as $url) {
				$data = $this->download($url);
				if ($data === false) {
					$status = SYNC_VALIDATECERTSTATUS_DIGIDSERVERUNAVAILABLE;

					continue;
				}
				$revoked = Crl::IsRevoked($data, $url, $pem, $issuer);
				if ($revoked !== null) {
					break;
				}
			}
			if ($revoked === null) {
				return $status;
			}
			if ($revoked) {
				return $depth == 0 ? SYNC_VALIDATECERTSTATUS_DIGIDREVOKED : SYNC_VALIDATECERTSTATUS_DIGIDINCHAINREVOKED;
			}
			$pem = $issuer;
		}

		return SYNC_VALIDATECERTSTATUS_DIGIDREVSTATUSUNVALIDATED;
	}

	/**
	 * Finds the issuer in the chain or the trusted roots.
	 *
	 * @param string $pem
	 *
	 * @return false|string
	 */
	private function findIssuer($pem) {
		foreach ($this->chain as $candidate) {
			// do not open URLs of untrusted certificates
			if (openssl_x509_verify($pem, $candidate) === 1 && $this->checkPurpose($candidate, X509_PURPOSE_ANY) === true) {
				return $candidate;
			}
		}

		$locations = openssl_get_cert_locations();
		$paths = [$locations['default_cert_file'], $locations['default_cert_dir']];
		if (defined('CAINFO') && CAINFO) {
			array_unshift($paths, CAINFO);
		}
		foreach ($paths as $path) {
			foreach (is_dir($path) ? glob($path . '/*.[0-9]') : [$path] as $file) {
				preg_match_all('/-----BEGIN ((?:TRUSTED )?CERTIFICATE)-----[^-]+-----END \1-----/', (string) @file_get_contents($file), $matches);
				foreach ($matches[0] as $candidate) {
					if (openssl_x509_verify($pem, $candidate) === 1 && openssl_x509_export($candidate, $issuer)) {
						return $issuer;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Downloads a CRL.
	 *
	 * @param string $url
	 *
	 * @return false|string
	 */
	private function download($url) {
		$data = '';
		$remaining = $this->deadline - time();
		$context = stream_context_create(['http' => ['timeout' => max(1, $remaining), 'follow_location' => 0]]);
		$stream = $remaining > 0 ? @fopen($url, 'r', false, $context) : false;
		while ($stream && !feof($stream) && time() < $this->deadline && strlen($data) <= self::CRLMAXSIZE) {
			$data .= fread($stream, 65536);
		}
		if (!$stream || !feof($stream) || $data === '') {
			SLog::Write(LOGLEVEL_WARN, sprintf("ValidateCert->download(): Unable to download the CRL from '%s'", $url));

			return false;
		}

		return $data;
	}
}
