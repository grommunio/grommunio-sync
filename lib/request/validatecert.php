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

	private $chain = [];
	private $chainFile;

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

		self::$encoder->startWBXML();
		self::$encoder->startTag(SYNC_VALIDATECERT_VALIDATECERT);

		self::$encoder->startTag(SYNC_VALIDATECERT_STATUS);
		self::$encoder->content($status);
		self::$encoder->endTag(); // SYNC_VALIDATECERT_STATUS

		foreach ($certificates as $certificate) {
			self::$encoder->startTag(SYNC_VALIDATECERT_CERTIFICATE);
			self::$encoder->startTag(SYNC_VALIDATECERT_STATUS);
			self::$encoder->content($this->validate($certificate));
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
	 *
	 * @return int SYNC_VALIDATECERTSTATUS_*
	 */
	private function validate($certificate) {
		$pem = $this->toPem($certificate);
		if (!$pem) {
			return SYNC_VALIDATECERTSTATUS_INCORRECTDIGIDINFO;
		}

		$valid = $this->checkPurpose($pem, X509_PURPOSE_SMIME_SIGN);
		if ($valid === true) {
			return SYNC_VALIDATECERTSTATUS_SUCCESS;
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
}
