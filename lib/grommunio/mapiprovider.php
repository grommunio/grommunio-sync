<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 * SPDX-FileCopyrightText: Copyright 2007-2016 Zarafa Deutschland GmbH
 * SPDX-FileCopyrightText: Copyright 2020-2026 grommunio GmbH
 */

class MAPIProvider {
	private $zRFC822;
	private $addressbook;
	private $storeProps;
	private $inboxProps;
	private $rootProps;
	private $specialFoldersData;

	/**
	 * Constructor of the MAPI Provider
	 * Almost all methods of this class require a MAPI session and/or store.
	 *
	 * @param resource $session
	 * @param resource $store
	 */
	public function __construct(private $session, private $store) {}

	/*----------------------------------------------------------------------------------------------------------
	 * GETTER
	 */

	/**
	 * Reads a message from MAPI
	 * Depending on the message class, a contact, appointment, task or email is read.
	 *
	 * @param mixed             $mapimessage
	 * @param ContentParameters $contentparameters
	 *
	 * @return SyncObject
	 */
	public function GetMessage($mapimessage, $contentparameters) {
		// Gets the Sync object from a MAPI object according to its message class

		$props = mapi_getprops($mapimessage, [PR_MESSAGE_CLASS]);
		if (isset($props[PR_MESSAGE_CLASS])) {
			$messageclass = $props[PR_MESSAGE_CLASS];
		}
		else {
			$messageclass = "IPM";
		}

		if (str_starts_with((string) $messageclass, "IPM.Contact")) {
			return $this->getContact($mapimessage, $contentparameters);
		}
		if (str_starts_with((string) $messageclass, "IPM.Appointment")) {
			return $this->getAppointment($mapimessage, $contentparameters);
		}
		if (str_starts_with((string) $messageclass, "IPM.Task") && !str_contains((string) $messageclass, "IPM.TaskRequest")) {
			return $this->getTask($mapimessage, $contentparameters);
		}
		if (str_starts_with((string) $messageclass, "IPM.StickyNote")) {
			return $this->getNote($mapimessage, $contentparameters);
		}

		return $this->getEmail($mapimessage, $contentparameters);
	}

	/**
	 * Reads a contact object from MAPI.
	 *
	 * @param mixed             $mapimessage
	 * @param ContentParameters $contentparameters
	 *
	 * @return SyncContact
	 */
	private function getContact($mapimessage, $contentparameters) {
		$message = new SyncContact();

		// Standard one-to-one mappings first
		$this->getPropsFromMAPI($message, $mapimessage, MAPIMapping::GetContactMapping());

		// Contact specific props
		$contactproperties = MAPIMapping::GetContactProperties();
		$messageprops = $this->getProps($mapimessage, $contactproperties);

		// set the body according to contentparameters and supported AS version
		$this->setMessageBody($mapimessage, $contentparameters, $message);

		// check the picture
		if (isset($messageprops[$contactproperties["haspic"]]) && $messageprops[$contactproperties["haspic"]]) {
			// Add attachments
			$attachtable = mapi_message_getattachmenttable($mapimessage);
			mapi_table_restrict($attachtable, MAPIUtils::GetContactPicRestriction());
			$rows = mapi_table_queryallrows($attachtable, [PR_ATTACH_NUM]);

			foreach ($rows as $row) {
				if (isset($row[PR_ATTACH_NUM])) {
					$mapiattach = mapi_message_openattach($mapimessage, $row[PR_ATTACH_NUM]);
					$stream = mapi_openproperty($mapiattach, PR_ATTACH_DATA_BIN, IID_IStream, 0, 0);
					if (!$stream) {
						continue;
					}
					// PR_ATTACH_SIZE covers the whole attachment, so take the size of the data itself
					$size = mapi_stream_stat($stream)['cb'];
					$b64size = 4 * intdiv($size + 2, 3);
					// a picture above the limit would make SyncObject->Check() drop the whole contact
					if ($b64size > SYNC_CONTACTS_MAXPICTURESIZE) {
						SLog::Write(LOGLEVEL_WARN, sprintf("MAPIProvider->getContact(): contact picture is %d bytes (base64), above SYNC_CONTACTS_MAXPICTURESIZE (%d). Contact is synchronized without picture.", $b64size, SYNC_CONTACTS_MAXPICTURESIZE));

						continue;
					}
					$message->picture = base64_encode(mapi_stream_read($stream, $size));
				}
			}
		}

		return $message;
	}

	/**
	 * Reads a task object from MAPI.
	 *
	 * @param mixed             $mapimessage
	 * @param ContentParameters $contentparameters
	 *
	 * @return SyncTask
	 */
	private function getTask($mapimessage, $contentparameters) {
		$message = new SyncTask();

		// Standard one-to-one mappings first
		$this->getPropsFromMAPI($message, $mapimessage, MAPIMapping::GetTaskMapping());

		// Task specific props
		$taskproperties = MAPIMapping::GetTaskProperties();
		$messageprops = $this->getProps($mapimessage, $taskproperties);

		// set the body according to contentparameters and supported AS version
		$this->setMessageBody($mapimessage, $contentparameters, $message);

		// task with deadoccur is an occurrence of a recurring task and does not need to be handled as recurring
		// webaccess does not set deadoccur for the initial recurring task
		if (isset($messageprops[$taskproperties["isrecurringtag"]]) &&
			$messageprops[$taskproperties["isrecurringtag"]] &&
			(!isset($messageprops[$taskproperties["deadoccur"]]) ||
			(isset($messageprops[$taskproperties["deadoccur"]]) &&
			!$messageprops[$taskproperties["deadoccur"]]))) {
			// Process recurrence
			$message->recurrence = new SyncTaskRecurrence();
			$this->getRecurrence($mapimessage, $messageprops, $message, $message->recurrence, false, $taskproperties);
		}

		// when set the task to complete using the WebAccess, the dateComplete property is not set correctly
		if ($message->complete == 1 && !isset($message->datecompleted)) {
			$message->datecompleted = time();
		}

		// if no reminder is set, announce that to the mobile
		if (!isset($message->reminderset)) {
			$message->reminderset = 0;
		}

		return $message;
	}

	/**
	 * Reads an appointment object from MAPI.
	 *
	 * @param mixed             $mapimessage
	 * @param ContentParameters $contentparameters
	 *
	 * @return SyncAppointment
	 */
	private function getAppointment($mapimessage, $contentparameters) {
		$message = new SyncAppointment();

		// Standard one-to-one mappings first
		$this->getPropsFromMAPI($message, $mapimessage, MAPIMapping::GetAppointmentMapping());

		// Appointment specific props
		$appointmentprops = MAPIMapping::GetAppointmentProperties();
		$messageprops = $this->getProps($mapimessage, $appointmentprops);

		// set the body according to contentparameters and supported AS version
		$this->setMessageBody($mapimessage, $contentparameters, $message);

		// Set reminder time if reminderset is true
		if (isset($messageprops[$appointmentprops["reminderset"]]) && $messageprops[$appointmentprops["reminderset"]] == true) {
			if (!isset($messageprops[$appointmentprops["remindertime"]]) || $messageprops[$appointmentprops["remindertime"]] == 0x5AE980E1) {
				$message->reminder = 15;
			}
			else {
				$message->reminder = $messageprops[$appointmentprops["remindertime"]];
			}
		}

		if (!isset($message->uid)) {
			$message->uid = bin2hex((string) $messageprops[$appointmentprops["sourcekey"]]);
		}
		else {
			$message->uid = $this->getUidOfGoid($message->uid);
		}

		// Always set organizer information because some devices do not work properly without it
		if (isset($messageprops[$appointmentprops["representingentryid"]], $messageprops[$appointmentprops["representingname"]])) {
			$message->organizeremail = $this->getSMTPAddressFromEntryID($messageprops[$appointmentprops["representingentryid"]]);
			// if the email address can't be resolved, fall back to PR_SENT_REPRESENTING_SEARCH_KEY
			if ($message->organizeremail == "" && isset($messageprops[$appointmentprops["sentrepresentinsrchk"]])) {
				$message->organizeremail = $this->getEmailAddressFromSearchKey($messageprops[$appointmentprops["sentrepresentinsrchk"]]);
			}
			$message->organizername = $messageprops[$appointmentprops["representingname"]];
		}

		$tz = $this->getAppointmentTz($messageprops, $appointmentprops, $tzStored);
		if ($tzStored) {
			$message->timezone = base64_encode(TimezoneUtil::GetSyncBlobFromTZ($tz));
		}

		if (isset($messageprops[$appointmentprops["isrecurring"]]) && $messageprops[$appointmentprops["isrecurring"]]) {
			// Process recurrence
			$message->recurrence = new SyncRecurrence();
			$this->getRecurrence($mapimessage, $messageprops, $message, $message->recurrence, $tz, $appointmentprops);

			if (empty($message->alldayevent)) {
				$message->timezone = base64_encode(TimezoneUtil::GetSyncBlobFromTZ($tz));
			}
		}

		// Do attendees
		$reciptable = mapi_message_getrecipienttable($mapimessage);
		// Only get first 256 recipients, to prevent possible load issues.
		$rows = mapi_table_queryrows($reciptable, [PR_DISPLAY_NAME, PR_EMAIL_ADDRESS, PR_SMTP_ADDRESS, PR_ADDRTYPE, PR_RECIPIENT_TRACKSTATUS, PR_RECIPIENT_TYPE, PR_SEARCH_KEY, PR_RECIPIENT_PROPOSED, PR_RECIPIENT_PROPOSEDSTARTTIME, PR_RECIPIENT_PROPOSEDENDTIME], 0, 256);

		// Exception: we do not synchronize appointments with more than 250 attendees
		if (count($rows) > 250) {
			$message->id = bin2hex((string) $messageprops[$appointmentprops["sourcekey"]]);
			$mbe = new SyncObjectBrokenException("Appointment has too many attendees");
			$mbe->SetSyncObject($message);

			throw $mbe;
		}

		if (count($rows) > 0) {
			$message->attendees = [];
		}

		foreach ($rows as $row) {
			$attendee = new SyncAttendee();

			$attendee->name = $row[PR_DISPLAY_NAME];
			// smtp address is always a proper email address
			if (isset($row[PR_SMTP_ADDRESS])) {
				$attendee->email = $row[PR_SMTP_ADDRESS];
			}
			elseif (isset($row[PR_ADDRTYPE], $row[PR_EMAIL_ADDRESS])) {
				// if address type is SMTP, it's also a proper email address
				if ($row[PR_ADDRTYPE] == "SMTP") {
					$attendee->email = $row[PR_EMAIL_ADDRESS];
				}
				// if address type is ZARAFA, the PR_EMAIL_ADDRESS contains username
				elseif ($row[PR_ADDRTYPE] == "ZARAFA") {
					$userinfo = @nsp_getuserinfo($row[PR_EMAIL_ADDRESS]);
					if (is_array($userinfo) && isset($userinfo["primary_email"])) {
						$attendee->email = $userinfo["primary_email"];
					}
					// if the user was not found, do a fallback to PR_SEARCH_KEY
					elseif (isset($row[PR_SEARCH_KEY])) {
						$attendee->email = $this->getEmailAddressFromSearchKey($row[PR_SEARCH_KEY]);
					}
					else {
						SLog::Write(LOGLEVEL_DEBUG, sprintf("MAPIProvider->getAppointment: The attendee '%s' of type ZARAFA can not be resolved. Code: 0x%X", $row[PR_EMAIL_ADDRESS], mapi_last_hresult()));
					}
				}
			}

			// set attendee's status and type if they're available and if we are the organizer
			$storeprops = $this->GetStoreProps();
			if (isset($row[PR_RECIPIENT_TRACKSTATUS], $messageprops[$appointmentprops["representingentryid"]], $storeprops[PR_MAILBOX_OWNER_ENTRYID]) &&
					$messageprops[$appointmentprops["representingentryid"]] == $storeprops[PR_MAILBOX_OWNER_ENTRYID]) {
				$attendee->attendeestatus = $row[PR_RECIPIENT_TRACKSTATUS];
			}
			if (isset($row[PR_RECIPIENT_TYPE])) {
				// the organizer row has MAPI_ORIG (0), which is no valid AttendeeType
				$attendee->attendeetype = $row[PR_RECIPIENT_TYPE] == MAPI_ORIG ? MAPI_TO : $row[PR_RECIPIENT_TYPE];
			}
			// the attendee proposed a new time
			if (!empty($row[PR_RECIPIENT_PROPOSED]) && isset($row[PR_RECIPIENT_PROPOSEDSTARTTIME], $row[PR_RECIPIENT_PROPOSEDENDTIME])) {
				$attendee->proposedstarttime = $row[PR_RECIPIENT_PROPOSEDSTARTTIME];
				$attendee->proposedendtime = $row[PR_RECIPIENT_PROPOSEDENDTIME];
			}
			// Some attendees have no email or name (eg resources), and if you
			// don't send one of those fields, the phone will give an error ... so
			// we don't send it in that case.
			// also ignore the "attendee" if the email is equal to the organizers' email
			if (isset($attendee->name, $attendee->email) && $attendee->email != "" && (!isset($message->organizeremail) || (isset($message->organizeremail) && $attendee->email != $message->organizeremail))) {
				array_push($message->attendees, $attendee);
			}
		}

		// Status 0 = no meeting, status 1 = organizer, status 2/3/4/5 = tentative/accepted/declined/notresponded
		if (isset($messageprops[$appointmentprops["meetingstatus"]]) && $messageprops[$appointmentprops["meetingstatus"]] > 1) {
			if (!isset($message->attendees) || !is_array($message->attendees)) {
				$message->attendees = [];
			}
			// Work around iOS6 cancellation issue when there are no attendees for this meeting. Just add ourselves as the sole attendee.
			if (count($message->attendees) == 0) {
				SLog::Write(LOGLEVEL_DEBUG, sprintf("MAPIProvider->getAppointment: adding ourself as an attendee for iOS6 workaround"));
				$attendee = new SyncAttendee();

				$meinfo = nsp_getuserinfo(Request::GetUserIdentifier());

				if (is_array($meinfo)) {
					$attendee->email = $meinfo["primary_email"];
					$attendee->name = $meinfo["fullname"];
					$attendee->attendeetype = MAPI_TO;

					array_push($message->attendees, $attendee);
				}
			}
		}

		// always send the response status, also 1 for the organizer of the meeting
		if (isset($messageprops[$appointmentprops["responsestatus"]])) {
			$message->responsetype = $messageprops[$appointmentprops["responsestatus"]];
		}
		if (isset($messageprops[$appointmentprops["appointmentreplytime"]])) {
			$message->appointmentreplytime = $messageprops[$appointmentprops["appointmentreplytime"]];
		}
		// new time proposals are allowed if the property is missing
		if (!isset($message->disallownewtimeprop)) {
			$message->disallownewtimeprop = 0;
		}

		// If it's an appointment which doesn't have any attendees, we have to make sure that
		// the user is the owner or it will not work properly with android devices
		if (isset($messageprops[$appointmentprops["meetingstatus"]]) && $messageprops[$appointmentprops["meetingstatus"]] == olNonMeeting && empty($message->attendees)) {
			$meinfo = nsp_getuserinfo(Request::GetUserIdentifier());

			if (is_array($meinfo)) {
				$message->organizeremail = $meinfo["primary_email"];
				$message->organizername = $meinfo["fullname"];
				SLog::Write(LOGLEVEL_DEBUG, "MAPIProvider->getAppointment(): setting ourself as the organizer for an appointment without attendees.");
			}
		}

		if (!isset($message->nativebodytype)) {
			$message->nativebodytype = MAPIUtils::GetNativeBodyType($messageprops);
		}
		elseif ($message->nativebodytype == SYNC_BODYPREFERENCE_UNDEFINED) {
			$nbt = MAPIUtils::GetNativeBodyType($messageprops);
			SLog::Write(LOGLEVEL_INFO, sprintf("MAPIProvider->getAppointment(): native body type is undefined. Set it to %d.", $nbt));
			$message->nativebodytype = $nbt;
		}

		// If the user is working from a location other than the office the busystatus should be interpreted as free.
		// AS 16 supports working elsewhere (MS-ASCAL 2.2.2.9)
		if (isset($message->busystatus) && $message->busystatus == fbWorkingElsewhere && Request::GetProtocolVersion() < 16.0) {
			$message->busystatus = fbFree;
		}

		// If the busystatus has the value of -1, we should be interpreted as tentative (1)
		if (isset($message->busystatus) && $message->busystatus == -1) {
			$message->busystatus = fbTentative;
		}

		// All-day events might appear as 24h (or multiple of it) long when they start not exactly at midnight (+/- bias of the timezone)
		if (isset($message->alldayevent) && $message->alldayevent) {
			// Adjust all day events for the appointments timezone
			$duration = $message->endtime - $message->starttime;
			// AS pre 16: time in local timezone - convert if it isn't on midnight
			if (Request::GetProtocolVersion() < 16.0) {
				$localStartTime = localtime($message->starttime, 1);
				if ($localStartTime['tm_hour'] || $localStartTime['tm_min']) {
					SLog::Write(LOGLEVEL_DEBUG, "MAPIProvider->getAppointment(): all-day event starting not midnight - convert to local time");
					$serverTz = TimezoneUtil::GetFullTZ();
					$message->starttime = TimezoneUtil::GetUtcTimeByTz(TimezoneUtil::GetLocalTimeByTz($message->starttime, $tz), $serverTz);
					if (!$message->timezone) {
						$message->timezone = base64_encode(TimezoneUtil::GetSyncBlobFromTZ($tz));
					}
				}
			}
			else {
				// AS 16: apply timezone as this MUST result in midnight (to be sent to the client)
				// Adjust for TZ only if a timezone was saved with the message.
				// If the starttime is not at midnight and if there is no saved timezone with the message, try applying the server TZ as well.
				if ($message->timezone || boolval(intval(gmdate("H", $message->starttime))) || boolval(intval(gmdate("i", $message->starttime)))) {
					$message->starttime = TimezoneUtil::GetLocalTimeByTz($message->starttime, $tz);
				}
			}
			$message->endtime = $message->starttime + $duration;
			if (Request::GetProtocolVersion() >= 16.0) {
				// no timezone information should be sent
				unset($message->timezone);
			}
		}

		// Add attachments to message for AS 16.0 and higher
		if (Request::GetProtocolVersion() >= 16.0) {
			// add attachments
			$entryid = bin2hex((string) $messageprops[$appointmentprops["entryid"]]);
			$parentSourcekey = bin2hex((string) $messageprops[$appointmentprops["parentsourcekey"]]);
			$this->setAttachment($mapimessage, $message, $entryid, $parentSourcekey);
			// add location
			$message->location2 = new SyncLocation();
			$this->getASlocation($mapimessage, $message->location2, $appointmentprops);
		}

		return $message;
	}

	/**
	 * Returns the timezone of an appointment as it is sent to the device.
	 *
	 * @param array $messageprops     properties of the appointment
	 * @param array $appointmentprops property definitions
	 * @param bool  $stored           set to false if the server timezone is used
	 *
	 * @return array
	 */
	private function getAppointmentTz($messageprops, $appointmentprops, &$stored = false) {
		$stored = true;
		if (!empty($messageprops[$appointmentprops["timezonetag"]])) {
			return TimezoneUtil::GetTzFromTimezoneStruct($messageprops[$appointmentprops["timezonetag"]]);
		}
		if (!empty($messageprops[$appointmentprops["tzdefstart"]])) {
			$tzDefStart = parseTimezoneDefinition($messageprops[$appointmentprops["tzdefstart"]]);

			return TimezoneUtil::GetTzFromTimezoneDef($tzDefStart);
		}
		if (!empty($messageprops[$appointmentprops["timezonedesc"]])) {
			return TimezoneUtil::GetFullTZFromTZName(TimezoneUtil::GetTZNameFromWinTZ($messageprops[$appointmentprops["timezonedesc"]]));
		}

		// set server default timezone (correct timezone should be configured!)
		$stored = false;

		return TimezoneUtil::GetFullTZ();
	}

	/**
	 * Returns the UID of an appointment as it is sent to the device.
	 *
	 * @param string $goid PidLidGlobalObjectId
	 *
	 * @return string
	 */
	private function getUidOfGoid($goid) {
		// if no embedded vCal-Uid is found use hexed GOID
		return getUidFromGoid((string) $goid) ?? strtoupper(bin2hex((string) $goid));
	}

	/**
	 * Creates an Outlook compatible PidLidGlobalObjectId.
	 *
	 * @return string
	 */
	private function createGoid() {
		// MS-OXOCAL 2.2.1.27: class id, instance date (none), creation time, reserved, size and random data
		$filetime = (time() + 11644473600) * 10000000;

		return hex2bin("040000008200E00074C5B7101A82E00800000000") .
			pack("VV", $filetime & 0xFFFFFFFF, $filetime >> 32) . str_repeat("\0", 8) .
			pack("V", 16) . random_bytes(16);
	}

	/**
	 * Reads recurrence information from MAPI.
	 *
	 * @param mixed      $mapimessage
	 * @param array      $recurprops
	 * @param SyncObject &$syncMessage     the message
	 * @param SyncObject &$syncRecurrence  the  recurrence message
	 * @param array      $tz               timezone information
	 * @param array      $appointmentprops property definitions
	 */
	private function getRecurrence($mapimessage, $recurprops, &$syncMessage, &$syncRecurrence, $tz, $appointmentprops) {
		if ($syncRecurrence instanceof SyncTaskRecurrence) {
			$recurrence = new TaskRecurrence($this->store, $mapimessage);
		}
		else {
			$recurrence = new Recurrence($this->store, $mapimessage);
		}

		$this->getRecurrencePattern($recurrence, $recurprops, $syncRecurrence);

		// Correct 'alldayevent' because outlook fails to set it on recurring items of 24 hours or longer
		if (isset($recurrence->recur["endocc"], $recurrence->recur["startocc"]) && ($recurrence->recur["endocc"] - $recurrence->recur["startocc"] >= 1440)) {
			$syncMessage->alldayevent = true;
		}

		// All changed exceptions are appointments within the 'exceptions' array. They contain the same items as a normal appointment
		foreach ($recurrence->recur["changed_occurrences"] as $change) {
			$exceptIsAllday = (isset($change["alldayevent"])) ?
				$change["alldayevent"] : $syncMessage->alldayevent;

			$exception = new SyncAppointmentException();

			// start, end, basedate, subject, remind_before, reminderset, location, busystatus, alldayevent, label
			if (isset($change["start"])) {
				$exception->starttime = $exceptIsAllday ?
					$change["start"] : TimezoneUtil::GetUtcTimeByTz($change["start"], $tz);
			}
			if (isset($change["end"])) {
				$exception->endtime = $exceptIsAllday ?
					$change["end"] : TimezoneUtil::GetUtcTimeByTz($change["end"], $tz);
			}
			if (isset($change["basedate"])) {
				// depending on the AS version the streamer is going to send the correct value
				// the original start follows the series, also for an all-day exception of a timed series
				$exception->exceptionstarttime = $exception->instanceid = $syncMessage->alldayevent ?
					$this->getDayStartOfTimestamp($change["basedate"]) + $recurrence->recur["startocc"] * 60 :
					TimezoneUtil::GetUtcTimeByTz($this->getDayStartOfTimestamp($change["basedate"]) + $recurrence->recur["startocc"] * 60, $tz);

				// open body because getting only property might not work because of memory limit
				$exceptionatt = $recurrence->getExceptionAttachment($change["basedate"]);
				if ($exceptionatt) {
					$exceptionobj = mapi_attach_openobj($exceptionatt, 0);
					$this->setMessageBodyForType($exceptionobj, SYNC_BODYPREFERENCE_PLAIN, $exception);
					if (Request::GetProtocolVersion() >= 16.0) {
						// add attachment
						$data = mapi_message_getprops($mapimessage, [PR_ENTRYID, PR_PARENT_SOURCE_KEY]);
						$this->setAttachment($exceptionobj, $exception, bin2hex((string) $data[PR_ENTRYID]), bin2hex((string) $data[PR_PARENT_SOURCE_KEY]), bin2hex($change["basedate"]));
						// add location
						$exception->location2 = new SyncLocation();
						$this->getASlocation($exceptionobj, $exception->location2, $appointmentprops);
					}
				}
			}
			if (isset($change["subject"])) {
				$exception->subject = $change["subject"];
			}
			if (isset($change["reminder_before"]) && $change["reminder_before"]) {
				$exception->reminder = $change["remind_before"];
			}
			if (isset($change["location"])) {
				$exception->location = $change["location"];
			}
			if (isset($change["busystatus"])) {
				$exception->busystatus = $change["busystatus"];
			}
			if (isset($change["alldayevent"])) {
				$exception->alldayevent = $change["alldayevent"];
			}

			// set some data from the original appointment, an exception only has these in AS 2.5 (MS-ASCAL 2.2.2.21)
			if (Request::GetProtocolVersion() < 12.0) {
				if (isset($syncMessage->uid)) {
					$exception->uid = $syncMessage->uid;
				}
				if (isset($syncMessage->organizername)) {
					$exception->organizername = $syncMessage->organizername;
				}
				if (isset($syncMessage->organizeremail)) {
					$exception->organizeremail = $syncMessage->organizeremail;
				}
			}

			if (!isset($syncMessage->exceptions)) {
				$syncMessage->exceptions = [];
			}

			// If the user is working from a location other than the office the busystatus should be interpreted as free.
			if (isset($exception->busystatus) && $exception->busystatus == fbWorkingElsewhere && Request::GetProtocolVersion() < 16.0) {
				$exception->busystatus = fbFree;
			}

			// If the busystatus has the value of -1, we should be interpreted as tentative (1)
			if (isset($exception->busystatus) && $exception->busystatus == -1) {
				$exception->busystatus = fbTentative;
			}

			// if an exception lasts 24 hours and the series are an allday events, set also the exception to allday event,
			// otherwise it will be a 24 hour long event on some mobiles.
			if (isset($exception->starttime, $exception->endtime) && ($exception->endtime - $exception->starttime == 86400) && $syncMessage->alldayevent) {
				$exception->alldayevent = 1;
			}
			array_push($syncMessage->exceptions, $exception);
		}

		// Deleted appointments contain only the original date (basedate) and a 'deleted' tag
		foreach ($recurrence->recur["deleted_occurrences"] as $deleted) {
			$exception = new SyncAppointmentException();

			// depending on the AS version the streamer is going to send the correct value
			$exception->exceptionstarttime = $exception->instanceid = $syncMessage->alldayevent ?
				$this->getDayStartOfTimestamp($deleted) + $recurrence->recur["startocc"] * 60 :
				TimezoneUtil::GetUtcTimeByTz($this->getDayStartOfTimestamp($deleted) + $recurrence->recur["startocc"] * 60, $tz);
			$exception->deleted = "1";

			if (!isset($syncMessage->exceptions)) {
				$syncMessage->exceptions = [];
			}

			array_push($syncMessage->exceptions, $exception);
		}

		if (isset($syncMessage->complete) && $syncMessage->complete) {
			$syncRecurrence->complete = $syncMessage->complete;
		}
	}

	/**
	 * Reads the recurrence pattern from MAPI.
	 *
	 * @param BaseRecurrence $recurrence
	 * @param array          $recurprops
	 * @param SyncObject     $syncRecurrence the recurrence message
	 */
	private function getRecurrencePattern($recurrence, $recurprops, $syncRecurrence) {
		switch ($recurrence->recur["type"]) {
			case 10: // daily
				switch ($recurrence->recur["subtype"]) {
					default:
						$syncRecurrence->type = 0;
						break;

					case 1:
						$syncRecurrence->type = 0;
						$syncRecurrence->dayofweek = 62; // mon-fri
						$syncRecurrence->interval = 1;
						break;
				}
				break;

			case 11: // weekly
				$syncRecurrence->type = 1;
				break;

			case 12: // monthly
				$syncRecurrence->type = match ($recurrence->recur["subtype"]) {
					3 => 3,
					default => 2,
				};
				break;

			case 13: // yearly
				$syncRecurrence->type = match ($recurrence->recur["subtype"]) {
					2 => 5,
					3 => 6,
					default => 4,
				};
		}

		// Termination
		switch ($recurrence->recur["term"]) {
			case 0x21:
				$syncRecurrence->until = $recurrence->recur["end"];
				// fixes Mantis #350 : recur-end does not consider timezones - use ClipEnd if available
				if (isset($recurprops[$recurrence->proptags["enddate_recurring"]])) {
					$syncRecurrence->until = $recurprops[$recurrence->proptags["enddate_recurring"]];
				}
				// add one day (minus 1 sec) to the end time to make sure the last occurrence is covered
				$syncRecurrence->until += 86399;
				break;

			case 0x22:
				$syncRecurrence->occurrences = $recurrence->recur["numoccur"];
				break;

			case 0x23:
				// never ends
				break;
		}

		// Interval is different according to the type/subtype
		switch ($recurrence->recur["type"]) {
			case 10:
				if ($recurrence->recur["subtype"] == 0) {
					$syncRecurrence->interval = (int) ($recurrence->recur["everyn"] / 1440);
				}  // minutes
				break;

			case 11:
			case 12:
				$syncRecurrence->interval = $recurrence->recur["everyn"];
				break; // months / weeks

			case 13:
				// mapi-header-php keeps the period of a yearly recurrence in years
				$syncRecurrence->interval = (int) $recurrence->recur["everyn"];
				break;
		}

		if (isset($recurrence->recur["weekdays"])) {
			$syncRecurrence->dayofweek = $recurrence->recur["weekdays"];
		} // bitmask of days (1 == sunday, 128 == saturday
		if (isset($recurrence->recur["nday"])) {
			$syncRecurrence->weekofmonth = $recurrence->recur["nday"];
		} // N'th {DAY} of {X} (0-5)
		if (isset($recurrence->recur["month"])) {
			$syncRecurrence->monthofyear = (int) ($recurrence->recur["month"] / (60 * 24 * 29)) + 1;
		} // works ok due to rounding. see also $monthminutes below (1-12)
		if (isset($recurrence->recur["monthday"])) {
			$syncRecurrence->dayofmonth = $recurrence->recur["monthday"];
		} // day of month (1-31)
	}

	/**
	 * Reads an email object from MAPI.
	 *
	 * @param mixed             $mapimessage
	 * @param ContentParameters $contentparameters
	 *
	 * @return SyncEmail
	 */
	private function getEmail($mapimessage, $contentparameters) {
		// a signed message is unwrapped only if it is not sent as MIME,
		// which has to be generated from the original message
		$bodyPreference = $this->getBodyPreferenceType($mapimessage, $contentparameters);
		$sendsMime = $bodyPreference === false ?
			$contentparameters->GetMimeSupport() == SYNC_MIMESUPPORT_ALWAYS :
			$bodyPreference[0] == SYNC_BODYPREFERENCE_MIME;
		if (!$sendsMime) {
			MAPIUtils::ParseSmime($this->session, $this->store, $this->getAddressbook(), $mapimessage);
		}

		$message = new SyncMail();

		$this->getPropsFromMAPI($message, $mapimessage, MAPIMapping::GetEmailMapping());

		$emailproperties = MAPIMapping::GetEmailProperties();
		$messageprops = $this->getProps($mapimessage, $emailproperties);

		if (isset($messageprops[PR_SOURCE_KEY])) {
			$sourcekey = $messageprops[PR_SOURCE_KEY];
		}
		else {
			$mbe = new SyncObjectBrokenException("The message doesn't have a sourcekey");
			$mbe->SetSyncObject($message);

			throw $mbe;
		}

		// set the body according to contentparameters and supported AS version
		$this->setMessageBody($mapimessage, $contentparameters, $message, $bodyPreference);

		$fromname = $fromaddr = "";

		if (isset($messageprops[$emailproperties["representingname"]])) {
			// remove encapsulating double quotes from the representingname
			$fromname = preg_replace('/^\"(.*)\"$/', "\${1}", $messageprops[$emailproperties["representingname"]]);
		}
		if (isset($messageprops[$emailproperties["representingsendersmtpaddress"]])) {
			$fromaddr = $messageprops[$emailproperties["representingsendersmtpaddress"]];
		}
		if ($fromaddr == "" && isset($messageprops[$emailproperties["representingentryid"]])) {
			$fromaddr = $this->getSMTPAddressFromEntryID($messageprops[$emailproperties["representingentryid"]]);
		}

		// if the email address can't be resolved, fall back to PR_SENT_REPRESENTING_SEARCH_KEY
		if ($fromaddr == "" && isset($messageprops[$emailproperties["representingsearchkey"]])) {
			$fromaddr = $this->getEmailAddressFromSearchKey($messageprops[$emailproperties["representingsearchkey"]]);
		}

		// if we couldn't still not get any $fromaddr, fall back to PR_SENDER_EMAIL_ADDRESS
		if ($fromaddr == "" && isset($messageprops[$emailproperties["senderemailaddress"]])) {
			$fromaddr = $messageprops[$emailproperties["senderemailaddress"]];
		}

		// there is some name, but no email address (e.g. mails from System Administrator) - use a generic invalid address
		if ($fromname != "" && $fromaddr == "") {
			$fromaddr = "invalid@invalid";
		}

		if ($fromname == $fromaddr) {
			$fromname = "";
		}

		if ($fromname) {
			$from = "\"" . $fromname . "\" <" . $fromaddr . ">";
		}
		else { // START CHANGED dw2412 HTC shows "error" if sender name is unknown
			$from = "\"" . $fromaddr . "\" <" . $fromaddr . ">";
		}
		// END CHANGED dw2412 HTC shows "error" if sender name is unknown

		$message->from = $from;

		// process Meeting Requests
		if (isset($message->messageclass) && str_starts_with($message->messageclass, "IPM.Schedule.Meeting")) {
			$message->meetingrequest = new SyncMeetingRequest();
			$this->getPropsFromMAPI($message->meetingrequest, $mapimessage, MAPIMapping::GetMeetingRequestMapping());

			$meetingrequestproperties = MAPIMapping::GetMeetingRequestProperties();
			$props = $this->getProps($mapimessage, $meetingrequestproperties);

			// Get the GOID
			if (isset($props[$meetingrequestproperties["goidtag"]])) {
				$message->meetingrequest->globalobjid = base64_encode($props[$meetingrequestproperties["goidtag"]]);
			}

			// AS 16.0: calendar:UID and airsyncbase:Location replace GlobalObjId and Location
			if (Request::GetProtocolVersion() >= 16.0) {
				// the clean GOID is the same for all occurrences, like the UID of the calendar item
				$goid = $props[$meetingrequestproperties["goid2tag"]] ?? $props[$meetingrequestproperties["goidtag"]] ?? null;
				if (isset($goid)) {
					$message->meetingrequest->uid = getUidFromGoid($goid) ?? strtoupper(bin2hex((string) $goid));
				}
				$locationprops = array_intersect_key(MAPIMapping::GetAppointmentProperties(), ["location" => true, "locations" => true]);
				$locationprops = $this->getPropIdsFromStrings($locationprops);
				$message->meetingrequest->location2 = new SyncLocation();
				$this->getASlocation($mapimessage, $message->meetingrequest->location2, $locationprops);
			}

			// AS 16.1: the new time an attendee proposed with the response
			if (!empty($props[$meetingrequestproperties["counterproposal"]]) && isset($props[$meetingrequestproperties["proposedstarttime"]], $props[$meetingrequestproperties["proposedendtime"]])) {
				$message->meetingrequest->proposedstarttime = $props[$meetingrequestproperties["proposedstarttime"]];
				$message->meetingrequest->proposedendtime = $props[$meetingrequestproperties["proposedendtime"]];
			}

			// Set Timezone
			if (isset($props[$meetingrequestproperties["timezonetag"]])) {
				$tz = TimezoneUtil::GetTzFromTimezoneStruct($props[$meetingrequestproperties["timezonetag"]]);
			}
			else {
				$tz = TimezoneUtil::GetFullTZ();
			}

			$message->meetingrequest->timezone = base64_encode(TimezoneUtil::GetSyncBlobFromTZ($tz));

			// send basedate if exception
			if (isset($props[$meetingrequestproperties["recReplTime"]]) ||
				(isset($props[$meetingrequestproperties["lidIsException"]]) && $props[$meetingrequestproperties["lidIsException"]] == true)) {
				if (isset($props[$meetingrequestproperties["recReplTime"]])) {
					$basedate = $props[$meetingrequestproperties["recReplTime"]];
					$message->meetingrequest->recurrenceid = TimezoneUtil::GetUtcTimeByTz($basedate, TimezoneUtil::GetGMTTz());
				}
				else {
					if (!isset($props[$meetingrequestproperties["goidtag"]]) || !isset($props[$meetingrequestproperties["recurStartTime"]]) || !isset($props[$meetingrequestproperties["timezonetag"]])) {
						SLog::Write(LOGLEVEL_WARN, "Missing property to set correct basedate for exception");
					}
					else {
						$basedate = Utils::ExtractBaseDate($props[$meetingrequestproperties["goidtag"]], $props[$meetingrequestproperties["recurStartTime"]]);
						$message->meetingrequest->recurrenceid = TimezoneUtil::GetUtcTimeByTz($basedate, $tz);
					}
				}
			}

			// Organizer is the sender
			if (str_starts_with($message->messageclass, "IPM.Schedule.Meeting.Resp")) {
				$message->meetingrequest->organizer = $message->to;
			}
			else {
				$message->meetingrequest->organizer = $message->from;
			}

			// Process recurrence
			if (isset($props[$meetingrequestproperties["isrecurringtag"]]) && $props[$meetingrequestproperties["isrecurringtag"]]) {
				$myrec = new SyncMeetingRequestRecurrence();
				// get recurrence -> put $message->meetingrequest as message so the 'alldayevent' is set correctly
				$this->getRecurrence($mapimessage, $props, $message->meetingrequest, $myrec, $tz, $meetingrequestproperties);
				$message->meetingrequest->recurrences = [$myrec];
			}

			// Force the 'alldayevent' in the object at all times. (non-existent == 0)
			if (!isset($message->meetingrequest->alldayevent) || $message->meetingrequest->alldayevent == "") {
				$message->meetingrequest->alldayevent = 0;
			}

			// Instancetype
			// 0 = single appointment
			// 1 = master recurring appointment
			// 2 = single instance of recurring appointment
			// 3 = exception of recurring appointment
			$message->meetingrequest->instancetype = 0;
			if (isset($props[$meetingrequestproperties["isrecurringtag"]]) && $props[$meetingrequestproperties["isrecurringtag"]] == 1) {
				$message->meetingrequest->instancetype = 1;
			}
			elseif ((!isset($props[$meetingrequestproperties["isrecurringtag"]]) || $props[$meetingrequestproperties["isrecurringtag"]] == 0) && isset($message->meetingrequest->recurrenceid)) {
				if (isset($props[$meetingrequestproperties["appSeqNr"]]) && $props[$meetingrequestproperties["appSeqNr"]] == 0) {
					$message->meetingrequest->instancetype = 2;
				}
				else {
					$message->meetingrequest->instancetype = 3;
				}
			}

			// Disable reminder if it is off
			if (!isset($props[$meetingrequestproperties["reminderset"]]) || $props[$meetingrequestproperties["reminderset"]] == false) {
				$message->meetingrequest->reminder = "";
			}
			// the property saves reminder in minutes, but we need it in secs
			else {
				// /set the default reminder time to seconds
				if ($props[$meetingrequestproperties["remindertime"]] == 0x5AE980E1) {
					$message->meetingrequest->reminder = 900;
				}
				else {
					$message->meetingrequest->reminder = $props[$meetingrequestproperties["remindertime"]] * 60;
				}
			}

			// Set sensitivity to 0 if missing
			if (!isset($message->meetingrequest->sensitivity)) {
				$message->meetingrequest->sensitivity = 0;
			}

			// If the user is working from a location other than the office the busystatus should be interpreted as free.
			if (isset($message->meetingrequest->busystatus) && $message->meetingrequest->busystatus == fbWorkingElsewhere) {
				$message->meetingrequest->busystatus = fbFree;
			}

			// If the busystatus has the value of -1, we should be interpreted as tentative (1)
			if (isset($message->meetingrequest->busystatus) && $message->meetingrequest->busystatus == -1) {
				$message->meetingrequest->busystatus = fbTentative;
			}

			// if a meeting request response hasn't been processed yet,
			// do it so that the attendee status is updated on the mobile
			if (!isset($messageprops[$emailproperties["processed"]])) {
				// check if we are not sending the MR so we can process it
				$cuser = GSync::GetBackend()->GetUserDetails(Request::GetUserIdentifier());
				if (isset($cuser["emailaddress"]) && $cuser["emailaddress"] != $fromaddr) {
					if (!isset($req)) {
						$req = new Meetingrequest($this->store, $mapimessage, $this->session);
					}
					if ($req->isMeetingRequest() && !$req->isLocalOrganiser() && !$req->isMeetingOutOfDate()) {
						$req->doAccept(true, false, false);
					}
					if ($req->isMeetingRequestResponse()) {
						$req->processMeetingRequestResponse();
					}
					if ($req->isMeetingCancellation()) {
						$req->processMeetingCancellation();
					}
				}
			}
			$message->contentclass = DEFAULT_CALENDAR_CONTENTCLASS;

			// MeetingMessageType values
			// 0 = A silent update was performed, or the message type is unspecified.
			// 1 = Initial meeting request.
			// 2 = Full update.
			// 3 = Informational update.
			// 4 = Outdated. A newer meeting request or meeting update was received after this message.
			// 5 = Identifies the delegator's copy of the meeting request.
			// 6 = Identifies that the meeting request has been delegated and the meeting request cannot be responded to.
			$message->meetingrequest->meetingmessagetype = mtgEmpty;

			if (isset($props[$meetingrequestproperties["meetingType"]])) {
				switch ($props[$meetingrequestproperties["meetingType"]]) {
					case mtgRequest:
						$message->meetingrequest->meetingmessagetype = 1;
						break;

					case mtgFull:
						$message->meetingrequest->meetingmessagetype = 2;
						break;

					case mtgInfo:
						$message->meetingrequest->meetingmessagetype = 3;
						break;

					case mtgOutOfDate:
						$message->meetingrequest->meetingmessagetype = 4;
						break;

					case mtgDelegatorCopy:
						$message->meetingrequest->meetingmessagetype = 5;
						break;
				}
			}
		}

		// Add attachments to message
		$entryid = bin2hex((string) $messageprops[$emailproperties["entryid"]]);
		$parentSourcekey = bin2hex((string) $messageprops[$emailproperties["parentsourcekey"]]);
		$this->setAttachment($mapimessage, $message, $entryid, $parentSourcekey);

		// Get To/Cc as SMTP addresses (this is different from displayto and displaycc because we are putting
		// in the SMTP addresses as well, while displayto and displaycc could just contain the display names
		$message->to = [];
		$message->cc = [];
		$message->bcc = [];

		$reciptable = mapi_message_getrecipienttable($mapimessage);
		$rows = mapi_table_queryallrows($reciptable, [PR_RECIPIENT_TYPE, PR_DISPLAY_NAME, PR_ADDRTYPE, PR_EMAIL_ADDRESS, PR_SMTP_ADDRESS, PR_ENTRYID, PR_SEARCH_KEY]);

		foreach ($rows as $row) {
			$address = "";
			$fulladdr = "";

			$addrtype = $row[PR_ADDRTYPE] ?? "";

			if (isset($row[PR_SMTP_ADDRESS])) {
				$address = $row[PR_SMTP_ADDRESS];
			}
			elseif ($addrtype == "SMTP" && isset($row[PR_EMAIL_ADDRESS])) {
				$address = $row[PR_EMAIL_ADDRESS];
			}
			elseif ($addrtype == "ZARAFA" && isset($row[PR_ENTRYID])) {
				$address = $this->getSMTPAddressFromEntryID($row[PR_ENTRYID]);
			}

			// if the user was not found, do a fallback to PR_SEARCH_KEY
			if (empty($address) && isset($row[PR_SEARCH_KEY])) {
				$address = $this->getEmailAddressFromSearchKey($row[PR_SEARCH_KEY]);
			}

			$name = $row[PR_DISPLAY_NAME] ?? "";

			if ($name == "" || $name == $address) {
				$fulladdr = $address;
			}
			else {
				if (!str_starts_with((string) $name, '"') && !str_ends_with((string) $name, '"')) {
					$fulladdr = "\"" . $name . "\" <" . $address . ">";
				}
				else {
					$fulladdr = $name . "<" . $address . ">";
				}
			}

			if ($row[PR_RECIPIENT_TYPE] == MAPI_TO) {
				array_push($message->to, $fulladdr);
			}
			elseif ($row[PR_RECIPIENT_TYPE] == MAPI_CC) {
				array_push($message->cc, $fulladdr);
			}
			elseif ($row[PR_RECIPIENT_TYPE] == MAPI_BCC) {
				array_push($message->bcc, $fulladdr);
			}
		}

		if (is_array($message->to) && !empty($message->to)) {
			$message->to = implode(", ", $message->to);
		}
		if (is_array($message->cc) && !empty($message->cc)) {
			$message->cc = implode(", ", $message->cc);
		}
		if (is_array($message->bcc) && !empty($message->bcc)) {
			$message->bcc = implode(", ", $message->bcc);
		}

		// without importance some mobiles assume "0" (low) - Mantis #439
		if (!isset($message->importance)) {
			$message->importance = IMPORTANCE_NORMAL;
		}

		if (!isset($message->internetcpid)) {
			$message->internetcpid = (defined('STORE_INTERNET_CPID')) ? constant('STORE_INTERNET_CPID') : INTERNET_CPID_WINDOWS1252;
		}
		$this->setFlag($mapimessage, $message);
		if (!isset($message->contentclass)) {
			$message->contentclass = DEFAULT_EMAIL_CONTENTCLASS;
		}

		if (!isset($message->nativebodytype)) {
			$message->nativebodytype = MAPIUtils::GetNativeBodyType($messageprops);
		}
		elseif ($message->nativebodytype == SYNC_BODYPREFERENCE_UNDEFINED) {
			$nbt = MAPIUtils::GetNativeBodyType($messageprops);
			SLog::Write(LOGLEVEL_INFO, sprintf("MAPIProvider->getEmail(): native body type is undefined. Set it to %d.", $nbt));
			$message->nativebodytype = $nbt;
		}

		// reply, reply to all, forward flags
		if (isset($message->lastverbexecuted) && $message->lastverbexecuted) {
			$message->lastverbexecuted = Utils::GetLastVerbExecuted($message->lastverbexecuted);
		}

		if ($messageprops[$emailproperties["messageflags"]] & MSGFLAG_UNSENT) {
			$message->isdraft = true;
		}

		// Empty datereceived causes iOS devices to show the sync time as the delivery time
		if (!isset($message->datereceived) && isset($messageprops[$emailproperties["clientsubmittime"]])) {
			$message->datereceived = $messageprops[$emailproperties["clientsubmittime"]];
		}

		return $message;
	}

	/**
	 * Reads a note object from MAPI.
	 *
	 * @param mixed             $mapimessage
	 * @param ContentParameters $contentparameters
	 *
	 * @return SyncNote
	 */
	private function getNote($mapimessage, $contentparameters) {
		$message = new SyncNote();

		// Standard one-to-one mappings first
		$this->getPropsFromMAPI($message, $mapimessage, MAPIMapping::GetNoteMapping());

		// set the body according to contentparameters and supported AS version
		$this->setMessageBody($mapimessage, $contentparameters, $message);

		return $message;
	}

	/**
	 * Creates a SyncFolder from MAPI properties.
	 *
	 * @param mixed $folderprops
	 *
	 * @return SyncFolder
	 */
	public function GetFolder($folderprops) {
		$folder = new SyncFolder();

		$storeprops = $this->GetStoreProps();

		// For ZCP 7.0.x we need to retrieve more properties explicitly
		if (isset($folderprops[PR_SOURCE_KEY]) && !isset($folderprops[PR_ENTRYID]) && !isset($folderprops[PR_CONTAINER_CLASS])) {
			$entryid = mapi_msgstore_entryidfromsourcekey($this->store, $folderprops[PR_SOURCE_KEY]);
			$mapifolder = mapi_msgstore_openentry($this->store, $entryid);
			$folderprops = mapi_getprops($mapifolder, [PR_DISPLAY_NAME, PR_PARENT_ENTRYID, PR_ENTRYID, PR_SOURCE_KEY, PR_PARENT_SOURCE_KEY, PR_CONTAINER_CLASS, PR_ATTR_HIDDEN, PR_EXTENDED_FOLDER_FLAGS]);
			SLog::Write(LOGLEVEL_DEBUG, "MAPIProvider->GetFolder(): received insufficient of data from ICS. Fetching required data.");
		}

		if (!isset(
			$folderprops[PR_DISPLAY_NAME],
			$folderprops[PR_PARENT_ENTRYID],
			$folderprops[PR_SOURCE_KEY],
			$folderprops[PR_ENTRYID],
			$folderprops[PR_PARENT_SOURCE_KEY],
			$storeprops[PR_IPM_SUBTREE_ENTRYID]
		)) {
			SLog::Write(LOGLEVEL_ERROR, "MAPIProvider->GetFolder(): invalid folder. Missing properties");

			return false;
		}

		// ignore hidden folders
		if (isset($folderprops[PR_ATTR_HIDDEN]) && $folderprops[PR_ATTR_HIDDEN] != false) {
			SLog::Write(LOGLEVEL_DEBUG, sprintf("MAPIProvider->GetFolder(): invalid folder '%s' as it is a hidden folder (PR_ATTR_HIDDEN)", $folderprops[PR_DISPLAY_NAME]));

			return false;
		}

		// ignore certain undesired folders, like "RSS Feeds", "Suggested contacts" and Journal
		if ((isset($folderprops[PR_CONTAINER_CLASS]) && (
			$folderprops[PR_CONTAINER_CLASS] == "IPF.Note.OutlookHomepage" || $folderprops[PR_CONTAINER_CLASS] == "IPF.Journal"
		)) ||
			in_array($folderprops[PR_ENTRYID], $this->getSpecialFoldersData())
		) {
			SLog::Write(LOGLEVEL_DEBUG, sprintf("MAPIProvider->GetFolder(): folder '%s' should not be synchronized", $folderprops[PR_DISPLAY_NAME]));

			return false;
		}

		$folder->BackendId = bin2hex($folderprops[PR_SOURCE_KEY]);
		$folderOrigin = DeviceManager::FLD_ORIGIN_USER;
		if (GSync::GetBackend()->GetImpersonatedUser()) {
			$folderOrigin = DeviceManager::FLD_ORIGIN_IMPERSONATED;
		}
		$folder->serverid = GSync::GetDeviceManager()->GetFolderIdForBackendId($folder->BackendId, true, $folderOrigin, $folderprops[PR_DISPLAY_NAME]);
		if ($folderprops[PR_PARENT_ENTRYID] == $storeprops[PR_IPM_SUBTREE_ENTRYID] || $folderprops[PR_PARENT_ENTRYID] == $storeprops[PR_IPM_PUBLIC_FOLDERS_ENTRYID]) {
			$folder->parentid = "0";
		}
		else {
			$folder->parentid = GSync::GetDeviceManager()->GetFolderIdForBackendId(bin2hex($folderprops[PR_PARENT_SOURCE_KEY]));
		}
		$folder->displayname = $folderprops[PR_DISPLAY_NAME];
		$folder->type = $this->GetFolderType($folderprops[PR_ENTRYID], $folderprops[PR_CONTAINER_CLASS] ?? false);

		return $folder;
	}

	/**
	 * Returns the foldertype for an entryid
	 * Gets the folder type by checking the default folders in MAPI.
	 *
	 * @param string $entryid
	 * @param string $class   (opt)
	 *
	 * @return long
	 */
	public function GetFolderType($entryid, $class = false) {
		$storeprops = $this->GetStoreProps();
		$inboxprops = $this->GetInboxProps();

		if ($entryid == $storeprops[PR_IPM_WASTEBASKET_ENTRYID]) {
			return SYNC_FOLDER_TYPE_WASTEBASKET;
		}
		if ($entryid == $storeprops[PR_IPM_SENTMAIL_ENTRYID]) {
			return SYNC_FOLDER_TYPE_SENTMAIL;
		}
		if ($entryid == $storeprops[PR_IPM_OUTBOX_ENTRYID]) {
			return SYNC_FOLDER_TYPE_OUTBOX;
		}

		// Public folders do not have inboxprops
		if (!empty($inboxprops)) {
			if ($entryid == $inboxprops[PR_ENTRYID]) {
				return SYNC_FOLDER_TYPE_INBOX;
			}
			if ($entryid == $inboxprops[PR_IPM_DRAFTS_ENTRYID]) {
				return SYNC_FOLDER_TYPE_DRAFTS;
			}
			if ($entryid == $inboxprops[PR_IPM_TASK_ENTRYID]) {
				return SYNC_FOLDER_TYPE_TASK;
			}
			if ($entryid == $inboxprops[PR_IPM_APPOINTMENT_ENTRYID]) {
				return SYNC_FOLDER_TYPE_APPOINTMENT;
			}
			if ($entryid == $inboxprops[PR_IPM_CONTACT_ENTRYID]) {
				return SYNC_FOLDER_TYPE_CONTACT;
			}
			if ($entryid == $inboxprops[PR_IPM_NOTE_ENTRYID]) {
				return SYNC_FOLDER_TYPE_NOTE;
			}
			if ($entryid == $inboxprops[PR_IPM_JOURNAL_ENTRYID]) {
				return SYNC_FOLDER_TYPE_JOURNAL;
			}
		}

		// user created folders
		if ($class == "IPF.Note") {
			return SYNC_FOLDER_TYPE_USER_MAIL;
		}
		if ($class == "IPF.Task") {
			return SYNC_FOLDER_TYPE_USER_TASK;
		}
		if ($class == "IPF.Appointment") {
			return SYNC_FOLDER_TYPE_USER_APPOINTMENT;
		}
		if ($class == "IPF.Contact") {
			return SYNC_FOLDER_TYPE_USER_CONTACT;
		}
		if ($class == "IPF.StickyNote") {
			return SYNC_FOLDER_TYPE_USER_NOTE;
		}
		if ($class == "IPF.Journal") {
			return SYNC_FOLDER_TYPE_USER_JOURNAL;
		}

		return SYNC_FOLDER_TYPE_OTHER;
	}

	/**
	 * Indicates if the entry id is a default MAPI folder.
	 *
	 * @param string $entryid
	 *
	 * @return bool
	 */
	public function IsMAPIDefaultFolder($entryid) {
		$msgstore_props = mapi_getprops($this->store, [PR_ENTRYID, PR_DISPLAY_NAME, PR_IPM_SUBTREE_ENTRYID, PR_IPM_OUTBOX_ENTRYID, PR_IPM_SENTMAIL_ENTRYID, PR_IPM_WASTEBASKET_ENTRYID, PR_MDB_PROVIDER, PR_IPM_PUBLIC_FOLDERS_ENTRYID, PR_IPM_FAVORITES_ENTRYID, PR_MAILBOX_OWNER_ENTRYID]);

		$inboxProps = [];
		$inbox = mapi_msgstore_getreceivefolder($this->store);
		if (!mapi_last_hresult()) {
			$inboxProps = mapi_getprops($inbox, [PR_ENTRYID]);
		}

		$rootProps = $this->getRootProps();
		$additional_ren_entryids = [];
		if (isset($rootProps[PR_ADDITIONAL_REN_ENTRYIDS])) {
			$additional_ren_entryids = $rootProps[PR_ADDITIONAL_REN_ENTRYIDS];
		}

		$defaultfolders = [
			"inbox" => ["inbox" => PR_ENTRYID],
			"outbox" => ["store" => PR_IPM_OUTBOX_ENTRYID],
			"sent" => ["store" => PR_IPM_SENTMAIL_ENTRYID],
			"wastebasket" => ["store" => PR_IPM_WASTEBASKET_ENTRYID],
			"favorites" => ["store" => PR_IPM_FAVORITES_ENTRYID],
			"publicfolders" => ["store" => PR_IPM_PUBLIC_FOLDERS_ENTRYID],
			"calendar" => ["root" => PR_IPM_APPOINTMENT_ENTRYID],
			"contact" => ["root" => PR_IPM_CONTACT_ENTRYID],
			"drafts" => ["root" => PR_IPM_DRAFTS_ENTRYID],
			"journal" => ["root" => PR_IPM_JOURNAL_ENTRYID],
			"note" => ["root" => PR_IPM_NOTE_ENTRYID],
			"task" => ["root" => PR_IPM_TASK_ENTRYID],
			"junk" => ["additional" => 4],
			"syncissues" => ["additional" => 1],
			"conflicts" => ["additional" => 0],
			"localfailures" => ["additional" => 2],
			"serverfailures" => ["additional" => 3],
		];

		foreach ($defaultfolders as $key => $prop) {
			$tag = reset($prop);
			$from = key($prop);

			switch ($from) {
				case "inbox":
					if (isset($inboxProps[$tag]) && $entryid == $inboxProps[$tag]) {
						SLog::Write(LOGLEVEL_DEBUG, sprintf("MAPIProvider->IsMAPIFolder(): Inbox found, key '%s'", $key));

						return true;
					}
					break;

				case "store":
					if (isset($msgstore_props[$tag]) && $entryid == $msgstore_props[$tag]) {
						SLog::Write(LOGLEVEL_DEBUG, sprintf("MAPIProvider->IsMAPIFolder(): Store folder found, key '%s'", $key));

						return true;
					}
					break;

				case "root":
					if (isset($rootProps[$tag]) && $entryid == $rootProps[$tag]) {
						SLog::Write(LOGLEVEL_DEBUG, sprintf("MAPIProvider->IsMAPIFolder(): Root folder found, key '%s'", $key));

						return true;
					}
					break;

				case "additional":
					if (isset($additional_ren_entryids[$tag]) && $entryid == $additional_ren_entryids[$tag]) {
						SLog::Write(LOGLEVEL_DEBUG, sprintf("MAPIProvider->IsMAPIFolder(): Additional folder found, key '%s'", $key));

						return true;
					}
					break;
			}
		}

		return false;
	}

	/*----------------------------------------------------------------------------------------------------------
	 * PreDeleteMessage
	 */

	/**
	 * Performs any actions before a message is imported for deletion.
	 *
	 * @param mixed $mapimessage
	 */
	public function PreDeleteMessage($mapimessage) {
		if ($mapimessage === false) {
			return;
		}
		// Currently this is relevant only for MeetingRequests so cancellation emails can be sent to attendees.
		$props = mapi_getprops($mapimessage, [PR_MESSAGE_CLASS]);
		$messageClass = $props[PR_MESSAGE_CLASS] ?? false;

		if ($messageClass !== false && stripos((string) $messageClass, 'ipm.appointment') === 0) {
			SLog::Write(LOGLEVEL_DEBUG, "MAPIProvider->PreDeleteMessage(): Appointment message");
			$mr = new Meetingrequest($this->store, $mapimessage, $this->session);
			$mr->doCancelInvitation();
		}
	}

	/*----------------------------------------------------------------------------------------------------------
	 * SETTER
	 */

	/**
	 * Writes a SyncObject to MAPI
	 * Depending on the message class, a contact, appointment, task or email is written.
	 *
	 * @param mixed      $mapimessage
	 * @param SyncObject $message
	 *
	 * @return SyncObject
	 */
	public function SetMessage($mapimessage, $message) {
		return match (strtolower($message::class)) {
			"synccontact" => $this->setContact($mapimessage, $message),
			"syncappointment" => $this->setAppointment($mapimessage, $message),
			"synctask" => $this->setTask($mapimessage, $message),
			"syncnote" => $this->setNote($mapimessage, $message),
			// for emails only flag (read and todo) changes are possible
			default => $this->setEmail($mapimessage, $message),
		};
	}

	/**
	 * Writes SyncMail to MAPI (actually flags only).
	 *
	 * @param mixed    $mapimessage
	 * @param SyncMail $message
	 *
	 * @return SyncObject
	 */
	private function setEmail($mapimessage, $message) {
		$response = new SyncMailResponse();
		// update categories
		if (!isset($message->categories)) {
			$message->categories = [];
		}
		$emailmap = MAPIMapping::GetEmailMapping();
		$emailprops = MAPIMapping::GetEmailProperties();
		$this->setPropsInMAPI($mapimessage, $message, ["categories" => $emailmap["categories"]]);

		$flagmapping = MAPIMapping::GetMailFlagsMapping();
		$flagprops = MAPIMapping::GetMailFlagsProperties();
		$flagprops = array_merge($this->getPropIdsFromStrings($flagmapping), $this->getPropIdsFromStrings($flagprops));
		// flag specific properties to be set
		$props = $delprops = [];

		// AS 16: a new draft or a draft change may come without a body, e.g. only changing the recipients
		$hasBody = isset($message->asbody) && $message->asbody instanceof SyncBaseBody;
		$isNew = isset($message->flags) && $message->flags === SYNC_NEWMESSAGE;
		$isDraft = $hasBody;
		if (!$isDraft && Request::GetProtocolVersion() >= 16.0) {
			$draftprops = mapi_getprops($mapimessage, [$emailprops["messageflags"]]);
			$isDraft = $isNew || (($draftprops[$emailprops["messageflags"]] ?? 0) & MSGFLAG_UNSENT);
		}

		// save DRAFTs
		if ($isDraft) {
			// iOS+Nine send a RFC822 message
			if ($hasBody && isset($message->asbody->type) && $message->asbody->type == SYNC_BODYPREFERENCE_MIME) {
				SLog::Write(LOGLEVEL_DEBUG, "MAPIProvider->setEmail(): Use the mapi_inetmapi_imtomapi function to save draft email");
				$mime = stream_get_contents($message->asbody->data);
				$ab = mapi_openaddressbook($this->session);
				mapi_inetmapi_imtomapi($this->session, $this->store, $ab, $mapimessage, $mime, []);
			}
			elseif ($hasBody || $isNew) {
				$props[$emailmap["messageclass"]] = "IPM.Note";
				// the conversation properties are set by the server
				$this->setPropsInMAPI($mapimessage, $message, array_diff_key($emailmap, ["conversationid" => 0, "conversationindex" => 0]));
			}
			else {
				// only the header fields of an existing draft are changed
				$this->setPropsInMAPI($mapimessage, $message, ["subject" => $emailmap["subject"], "importance" => $emailmap["importance"]]);
			}
			$props[$emailprops["messageflags"]] = MSGFLAG_UNSENT | MSGFLAG_READ;

			if ($hasBody && isset($message->asbody->type) && $message->asbody->type == SYNC_BODYPREFERENCE_HTML && isset($message->asbody->data)) {
				$props[$emailprops["html"]] = stream_get_contents($message->asbody->data);
				// the device sends UTF-8
				$props[$emailmap["internetcpid"]] = INTERNET_CPID_UTF8;
			}
			elseif ($hasBody && isset($message->asbody->type) && $message->asbody->type == SYNC_BODYPREFERENCE_PLAIN && isset($message->asbody->data)) {
				$props[$emailprops["body"]] = stream_get_contents($message->asbody->data);
			}

			// Android devices send the recipients in to, cc and bcc tags
			if (isset($message->to) || isset($message->cc) || isset($message->bcc)) {
				$reciptable = mapi_message_getrecipienttable($mapimessage);
				$origRecips = mapi_table_queryallrows($reciptable, [
					PR_RECIPIENT_TYPE,
					PR_DISPLAY_NAME,
					PR_ADDRTYPE,
					PR_EMAIL_ADDRESS,
					PR_SMTP_ADDRESS,
					PR_ENTRYID,
					PR_SEARCH_KEY,
					PR_ROWID
				]);
				$typesToRemove = $newRecipients = $removeRecipients = [];
				foreach (['to' => MAPI_TO, 'cc' => MAPI_CC, 'bcc' => MAPI_BCC] as $recipType => $mapiRecipType) {
					// The device hasn't sent any information for this recipient type, so leave it unchanged
					if (!isset($message->{$recipType})) {
						continue;
					}
					// Remove the recipients for this type and add the ones sent by the devices
					$typesToRemove[] = $mapiRecipType;
					if (!empty(array_filter($message->{$recipType}))) {
						$this->addRecips($message->{$recipType}, $mapiRecipType, $newRecipients);
					}
				}
				if (!empty($typesToRemove)) {
					$this->removeRecips($typesToRemove, $origRecips, $removeRecipients);
					if (!empty($removeRecipients)) {
						mapi_message_modifyrecipients($mapimessage, MODRECIP_REMOVE, $removeRecipients);
					}
				}

				if (!empty($newRecipients)) {
					mapi_message_modifyrecipients($mapimessage, MODRECIP_ADD, $newRecipients);
				}
			}
			// remove PR_CLIENT_SUBMIT_TIME
			mapi_deleteprops(
				$mapimessage,
				[
					$emailprops["clientsubmittime"],
				]
			);
		}

		// save DRAFTs attachments
		if (!empty($message->asattachments)) {
			$this->editAttachments($mapimessage, $message->asattachments, $response);
		}

		// unset message flags if:
		// flag is not set
		if (empty($message->flag) ||
			// flag status is not set
			!isset($message->flag->flagstatus) ||
			// flag status is 0 or empty
			(isset($message->flag->flagstatus) && ($message->flag->flagstatus == 0 || $message->flag->flagstatus == ""))) {
			// if message flag is empty, some properties need to be deleted
			// and some set to 0 or false

			$props[$flagprops["todoitemsflags"]] = 0;
			$props[$flagprops["status"]] = 0;
			$props[$flagprops["completion"]] = 0.0;
			$props[$flagprops["flagtype"]] = "";
			$props[$flagprops["ordinaldate"]] = 0x7FFFFFFF; // ordinal date is 12am 1.1.4501, set it to max possible value
			$props[$flagprops["subordinaldate"]] = "";
			$props[$flagprops["replyrequested"]] = false;
			$props[$flagprops["responserequested"]] = false;
			$props[$flagprops["reminderset"]] = false;
			$props[$flagprops["complete"]] = false;

			$delprops[] = $flagprops["todotitle"];
			$delprops[] = $flagprops["duedate"];
			$delprops[] = $flagprops["startdate"];
			$delprops[] = $flagprops["datecompleted"];
			$delprops[] = $flagprops["utcstartdate"];
			$delprops[] = $flagprops["utcduedate"];
			$delprops[] = $flagprops["completetime"];
			$delprops[] = $flagprops["flagstatus"];
			$delprops[] = $flagprops["flagicon"];
		}
		else {
			$this->setPropsInMAPI($mapimessage, $message->flag, $flagmapping);
			$props[$flagprops["todoitemsflags"]] = 1;
			if (isset($message->subject) && strlen($message->subject) > 0) {
				$props[$flagprops["todotitle"]] = $message->subject;
			}
			// ordinal date is utc current time
			if (!isset($message->flag->ordinaldate) || empty($message->flag->ordinaldate)) {
				$props[$flagprops["ordinaldate"]] = time();
			}
			// the default value
			if (!isset($message->flag->subordinaldate) || empty($message->flag->subordinaldate)) {
				$props[$flagprops["subordinaldate"]] = "5555555";
			}
			$props[$flagprops["flagicon"]] = 6; // red flag icon
			$props[$flagprops["replyrequested"]] = true;
			$props[$flagprops["responserequested"]] = true;

			if ($message->flag->flagstatus == SYNC_FLAGSTATUS_COMPLETE) {
				$props[$flagprops["status"]] = olTaskComplete;
				$props[$flagprops["completion"]] = 1.0;
				$props[$flagprops["complete"]] = true;
				$props[$flagprops["replyrequested"]] = false;
				$props[$flagprops["responserequested"]] = false;
				unset($props[$flagprops["flagicon"]]);
				$delprops[] = $flagprops["flagicon"];
			}
		}

		if (!empty($props)) {
			mapi_setprops($mapimessage, $props);
		}
		if (!empty($delprops)) {
			mapi_deleteprops($mapimessage, $delprops);
		}

		return $response;
	}

	/**
	 * Writes a SyncAppointment to MAPI.
	 *
	 * @param mixed $mapimessage
	 * @param mixed $appointment
	 *
	 * @return SyncObject
	 */
	private function setAppointment($mapimessage, $appointment) {
		$response = new SyncAppointmentResponse();

		$isAs16 = Request::GetProtocolVersion() >= 16.0;
		// AS 16: an element omitted in a change keeps its stored value
		$isGhosted = $appointment->IsGhosted();
		$hasAttendees = isset($appointment->attendees) && is_array($appointment->attendees);

		$appointmentmapping = MAPIMapping::GetAppointmentMapping();
		$appointmentprops = MAPIMapping::GetAppointmentProperties();
		$appointmentprops = array_merge($this->getPropIdsFromStrings($appointmentmapping), $this->getPropIdsFromStrings($appointmentprops));

		// AS 16: incoming instanceid means we need to create/update an appointment exception
		if ($isAs16 && isset($appointment->instanceid) && $appointment->instanceid) {
			return $this->setAppointmentOccurrence($mapimessage, $appointment, $appointmentprops, $response);
		}

		// Save OldProps to later check which data is being changed
		$oldProps = $this->getProps($mapimessage, $appointmentprops);

		$isAllday = isset($appointment->alldayevent) ?
			(bool) $appointment->alldayevent :
			$isGhosted && !empty($oldProps[$appointmentprops["alldayevent"]]);
		$isMeeting = isset($appointment->meetingstatus) ?
			$appointment->meetingstatus > 0 :
			$isGhosted && !empty($oldProps[$appointmentprops["meetingstatus"]]);
		// the stored timezone properties are kept if the device did not send one
		$keepTimezone = $isGhosted && !isset($appointment->timezone);

		// Get timezone info
		if (isset($appointment->timezone)) {
			$tz = TimezoneUtil::GetTzFromSyncBlob(base64_decode($appointment->timezone));
		}
		// AS 16: doesn't sent a timezone - use the stored or the server TZ
		elseif ($isAs16 && $isAllday) {
			$tz = $this->getAppointmentTz($oldProps, $appointmentprops);
		}
		elseif ($keepTimezone) {
			$tz = $this->getAppointmentTz($oldProps, $appointmentprops, $tzStored);
			if (!$tzStored) {
				$tz = false;
			}
		}
		else {
			$tz = false;
		}

		// AS 16: the times of an all-day event are dates without timezone, a series
		// is saved at the local midnight of its timezone like the ones of other clients
		$floatingSeries = $isAs16 && $isAllday && $tz && (isset($appointment->recurrence) ||
			($isGhosted && !$appointment->IsEmptyContainer("recurrence") && !empty($oldProps[$appointmentprops["isrecurring"]])));
		if ($floatingSeries) {
			foreach (["starttime", "endtime"] as $var) {
				if (isset($appointment->{$var})) {
					// all-day times have no time component in AS 16, only the day counts
					$appointment->{$var} = TimezoneUtil::GetUtcTimeByTz($this->getDayStartOfTimestamp($appointment->{$var}), $tz);
				}
			}
		}

		// start and end time may not be set - try to get them from the existing appointment for further calculation.
		if (!isset($appointment->starttime) || !isset($appointment->endtime)) {
			$amapping = MAPIMapping::GetAppointmentMapping();
			$amapping = $this->getPropIdsFromStrings($amapping);
			$existingstartendpropsmap = [$amapping["starttime"], $amapping["endtime"]];
			$existingstartendprops = $this->getProps($mapimessage, $existingstartendpropsmap);

			if (isset($existingstartendprops[$amapping["starttime"]]) && !isset($appointment->starttime)) {
				$appointment->starttime = $existingstartendprops[$amapping["starttime"]];
				SLog::Write(LOGLEVEL_WBXML, sprintf("MAPIProvider->setAppointment(): Parameter 'starttime' was not set, using value from MAPI %d (%s).", $appointment->starttime, Utils::FormatDate($appointment->starttime)));
			}
			if (isset($existingstartendprops[$amapping["endtime"]]) && !isset($appointment->endtime)) {
				$appointment->endtime = $existingstartendprops[$amapping["endtime"]];
				SLog::Write(LOGLEVEL_WBXML, sprintf("MAPIProvider->setAppointment(): Parameter 'endtime' was not set, using value from MAPI %d (%s).", $appointment->endtime, Utils::FormatDate($appointment->endtime)));
			}
		}
		if (!isset($appointment->starttime) || !isset($appointment->endtime)) {
			throw new StatusException("MAPIProvider->setAppointment(): Error, start and/or end time not set and can not be retrieved from MAPI.", SYNC_STATUS_SYNCCANNOTBECOMPLETED);
		}
		// AS 16: Check() could not compare a time with the omitted stored one
		if ($isGhosted && $appointment->starttime > $appointment->endtime) {
			throw new StatusException(sprintf("MAPIProvider->setAppointment(): Error, the start %s is after the end %s.", Utils::FormatDate($appointment->starttime), Utils::FormatDate($appointment->endtime)), SYNC_STATUS_CLIENTSERVERCONVERSATIONERROR);
		}

		// calculate duration because without it some webaccess views are broken. duration is in min
		$localstart = TimezoneUtil::GetLocalTimeByTz($appointment->starttime, $tz);
		$localend = TimezoneUtil::GetLocalTimeByTz($appointment->endtime, $tz);
		$duration = ($localend - $localstart) / 60;

		// nokia sends an yearly event with 0 mins duration but as all day event,
		// so make it end next day
		if ($appointment->starttime == $appointment->endtime && $isAllday) {
			$duration = 1440;
			$appointment->endtime = $appointment->starttime + 24 * 60 * 60;
			$localend = $localstart + 24 * 60 * 60;
		}

		// use clientUID if set
		if ($appointment->clientuid && !$appointment->uid) {
			$appointment->uid = $appointment->clientuid;
			// Facepalm: iOS sends weird ids (without dashes and a trailing null character)
			if (strlen($appointment->uid) == 33) {
				$appointment->uid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($appointment->uid, 4));
			}
		}
		// AS 16: the server creates the UID of a new item
		$createdUid = false;
		if ($isAs16 && $appointment->flags === SYNC_NEWMESSAGE && !$appointment->uid) {
			$appointment->uid = $this->createGoid();
			$createdUid = true;
		}
		// a hex encoded GOID, as sent by getAppointment(), is saved as it is
		elseif ($appointment->uid && stripos((string) $appointment->uid, "040000008200E000") === 0 &&
				ctype_xdigit((string) $appointment->uid) && strlen((string) $appointment->uid) % 2 == 0) {
			$appointment->uid = hex2bin((string) $appointment->uid);
		}
		// encapsulate the transmitted uid
		elseif ($appointment->uid) {
			$appointment->uid = getGoidFromUid($appointment->uid);
		}
		// the UID of a new item is sent as the device receives it later
		if ($appointment->clientuid || $createdUid) {
			$response->uid = $this->getUidOfGoid($appointment->uid);
			$response->hasResponse = true;
		}

		mapi_setprops($mapimessage, [PR_MESSAGE_CLASS => "IPM.Appointment"]);

		$this->setPropsInMAPI($mapimessage, $appointment, $appointmentmapping);

		// appointment specific properties to be set
		$props = [];

		// sensitivity is not enough to mark an appointment as private, so we use another mapi tag
		$private = (isset($appointment->sensitivity) && $appointment->sensitivity >= SENSITIVITY_PRIVATE) ? true : false;

		// Set commonstart/commonend to start/end and remindertime to start, duration, private and cleanGlobalObjectId
		$props[$appointmentprops["commonstart"]] = $appointment->starttime;
		$props[$appointmentprops["commonend"]] = $appointment->endtime;
		$props[$appointmentprops["reminderstart"]] = $appointment->starttime;
		$props[$appointmentprops["duration"]] = $duration;
		if (isset($appointment->sensitivity) || !$isGhosted) {
			$props[$appointmentprops["private"]] = $private;
		}
		if (isset($appointment->uid) || !$isGhosted) {
			$props[$appointmentprops["uid"]] = $appointment->uid;
		}
		// Set named prop 8510, unknown property, but enables deleting a single occurrence of a recurring
		// type in OLK2003.
		$props[$appointmentprops["sideeffects"]] = 369;

		if (isset($appointment->reminder) && $appointment->reminder >= 0) {
			$props[$appointmentprops["reminderset"]] = true;
			// Set 'flagdueby' to correct value (start - reminderminutes)
			$props[$appointmentprops["flagdueby"]] = $appointment->starttime - $appointment->reminder * 60;
			$props[$appointmentprops["remindertime"]] = $appointment->reminder;
		}
		// AS 16: keep the reminder, it moves with the start
		elseif ($isGhosted && !isset($appointment->reminder)) {
			if (!empty($oldProps[$appointmentprops["reminderset"]]) && isset($oldProps[$appointmentprops["remindertime"]])) {
				$props[$appointmentprops["flagdueby"]] = $appointment->starttime - $oldProps[$appointmentprops["remindertime"]] * 60;
			}
		}
		// unset the reminder
		else {
			$props[$appointmentprops["reminderset"]] = false;
			if (!isset($oldProps[$appointmentprops["remindertime"]])) {
				$props[$appointmentprops["remindertime"]] = 0;
			}
		}

		if (isset($appointment->asbody)) {
			$this->setASbody($appointment->asbody, $props, $appointmentprops);
		}

		if (isset($appointment->location2)) {
			$this->setASlocation($appointment->location2, $props, $appointmentprops);
		}
		// AS 16: an empty Location element removes the location
		elseif ($appointment->IsEmptyContainer("location2")) {
			$props[$appointmentprops["location"]] = "";
			mapi_deleteprops($mapimessage, [$appointmentprops["locations"]]);
		}
		if ($tz !== false && !$keepTimezone) {
			if (!($isAs16 && $isAllday)) {
				$props[$appointmentprops["timezonetag"]] = TimezoneUtil::GetTimezoneStructFromTz($tz);
			}
			// all-day events keep their tzdef* properties at UTC, see below
			if (!$isAllday) {
				$this->setTimezoneDefinitions($mapimessage, $appointment, $tz, $props, $appointmentprops, $oldProps);
			}
		}

		// AS 16: an omitted recurrence is kept, an empty one removes it
		$keepRecurrence = $isGhosted && !isset($appointment->recurrence) && !$appointment->IsEmptyContainer("recurrence");
		if ($isGhosted && !empty($oldProps[$appointmentprops["isrecurring"]]) && ($keepRecurrence || (isset($appointment->recurrence) && !isset($appointment->recurrence->type)))) {
			$storedRecurrence = new SyncRecurrence();
			$this->getRecurrencePattern(new Recurrence($this->store, $mapimessage), $oldProps, $storedRecurrence);
			// a series moved to other times is saved again
			if ($keepRecurrence && !$this->hasSeriesTimes($appointment, $oldProps, $appointmentprops, $floatingSeries, $tz)) {
				$appointment->recurrence = $storedRecurrence;
				$keepRecurrence = false;
			}
			// complete a recurrence sent without its type
			elseif (isset($appointment->recurrence)) {
				foreach ($storedRecurrence->GetStreamerVars() as $var) {
					$appointment->recurrence->{$var} ??= $storedRecurrence->{$var};
				}
			}
		}
		if (isset($appointment->recurrence) && !isset($appointment->recurrence->type)) {
			$appointment->recurrence->type = 0;
		}

		$recurChanged = false;
		$exceptionsChanged = false;
		if ($keepRecurrence) {
			SLog::Write(LOGLEVEL_DEBUG, "MAPIProvider->setAppointment(): recurrence not sent, keeping the stored one");
			// exceptions sent without the recurrence change the stored one
			if (!empty($appointment->exceptions)) {
				if (empty($oldProps[$appointmentprops["isrecurring"]])) {
					throw new StatusException("MAPIProvider->setAppointment(): Exceptions sent for an appointment which is not recurring.", SYNC_STATUS_OBJECTNOTFOUND);
				}
				$recur = [];
				$this->setAppointmentExceptions($appointment, new Recurrence($this->store, $mapimessage), $recur, $tz, $isAllday, $appointmentprops, $exceptionsChanged);
			}
		}
		elseif (isset($appointment->recurrence)) {
			// Set PR_ICON_INDEX to 1025 to show correct icon in category view
			$props[$appointmentprops["icon"]] = 1025;

			// if there aren't any exceptions, use the 'old style' set recurrence
			$noexceptions = true;

			$recurrence = new Recurrence($this->store, $mapimessage);
			$recur = [];
			$this->setRecurrence($appointment, $recur);

			// set the recurrence type to that of the MAPI
			$props[$appointmentprops["recurrencetype"]] = $recur["recurrencetype"];

			$starttime = $this->gmtime($localstart);

			// set recurrence start here because it's calculated differently for tasks and appointments
			// the recurrence starts on the local day of the first occurrence
			$recur["start"] = $this->getDayStartOfTimestamp($localstart);

			$recur["startocc"] = (($localstart % 86400) == 3600) && ($duration % 1440) == 0 ?
				0 : $starttime["tm_hour"] * 60 + $starttime["tm_min"];
			$recur["endocc"] = $recur["startocc"] + $duration; // Note that this may be > 24*60 if multi-day

			// only tasks can regenerate
			$recur["regen"] = false;

			// saving the recurrence removes the exceptions, keep them if the series did not change
			$recurChanged = !$this->isRecurrenceUnchanged($appointment, $recurrence, $recur, $oldProps, $appointmentprops, $floatingSeries, $tz);
			if (!$recurChanged) {
				SLog::Write(LOGLEVEL_DEBUG, "MAPIProvider->setAppointment(): recurrence did not change, keeping the stored one");
			}
			// a new or, with AS 16, changed recurrence is saved before the exceptions sent with it
			$recurrenceSaved = $recurChanged && (empty($oldProps[$appointmentprops["isrecurring"]]) || $isGhosted);
			if ($recurrenceSaved) {
				$recurrence->setRecurrence($tz, $recur);
			}

			// Process exceptions. The PDA will send all exceptions for this recurring item.
			if (isset($appointment->exceptions) && $this->setAppointmentExceptions($appointment, $recurrence, $recur, $tz, $isAllday, $appointmentprops, $exceptionsChanged)) {
				$noexceptions = false;
			}

			// setRecurrence deletes the attachments from an appointment
			if ($noexceptions && $recurChanged && !$recurrenceSaved) {
				$recurrence->setRecurrence($tz, $recur);
			}
		}
		else {
			$recurChanged = !empty($oldProps[$appointmentprops["isrecurring"]]);
			$props[$appointmentprops["isrecurring"]] = false;
			// remove recurringstate
			mapi_deleteprops($mapimessage, [$appointmentprops["recurringstate"]]);
		}
		// an unchanged all-day series keeps its times, the device only sent the days
		if ($floatingSeries && !$recurChanged) {
			$props[$appointmentprops["starttime"]] = $props[$appointmentprops["commonstart"]] = $oldProps[$appointmentprops["starttime"]];
			$props[$appointmentprops["endtime"]] = $props[$appointmentprops["commonend"]] = $oldProps[$appointmentprops["endtime"]];
		}

		// always set the PR_SENT_REPRESENTING_* props so that the attendee status update also works with the webaccess
		$p = [$appointmentprops["representingentryid"], $appointmentprops["representingname"], $appointmentprops["sentrepresentingaddt"],
			$appointmentprops["sentrepresentingemail"], $appointmentprops["sentrepresentinsrchk"], $appointmentprops["responsestatus"], ];
		$representingprops = $this->getProps($mapimessage, $p);

		$storeProps = $this->GetStoreProps();
		$abEntryProps = $this->getAbPropsFromEntryID($storeProps[PR_MAILBOX_OWNER_ENTRYID]);
		if (!isset($representingprops[$appointmentprops["representingentryid"]])) {
			$displayname = $sentrepresentingemail = Request::GetUser();
			$sentrepresentingaddt = 'SMPT';
			if ($abEntryProps !== false) {
				$displayname = $abEntryProps[PR_DISPLAY_NAME] ?? $displayname;
				$sentrepresentingemail = $abEntryProps[PR_EMAIL_ADDRESS] ?? $abEntryProps[PR_SMTP_ADDRESS] ?? $sentrepresentingemail;
				$sentrepresentingaddt = $abEntryProps[PR_ADDRTYPE] ?? $sentrepresentingaddt;
			}
			$props[$appointmentprops["representingentryid"]] = $storeProps[PR_MAILBOX_OWNER_ENTRYID];
			$props[$appointmentprops["representingname"]] = $displayname;
			$props[$appointmentprops["sentrepresentingemail"]] = $sentrepresentingemail;
			$props[$appointmentprops["sentrepresentingaddt"]] = $sentrepresentingaddt;
			$props[$appointmentprops["sentrepresentinsrchk"]] = $props[$appointmentprops["sentrepresentingaddt"]] . ":" . $props[$appointmentprops["sentrepresentingemail"]];

			if ($hasAttendees && !empty($appointment->attendees)) {
				$props[$appointmentprops["icon"]] = 1026;
				// the user is the organizer
				// set these properties to show tracking tab in webapp
				$props[$appointmentprops["responsestatus"]] = olResponseOrganized;
				$props[$appointmentprops["meetingstatus"]] = olMeeting;
			}
		}
		// we also have to set the responsestatus and not only meetingstatus, so we use another mapi tag
		if (!isset($props[$appointmentprops["responsestatus"]])) {
			if (isset($appointment->responsetype)) {
				$props[$appointmentprops["responsestatus"]] = $appointment->responsetype;
			}
			// only set responsestatus to none if it is not set on the server
			elseif (!isset($representingprops[$appointmentprops["responsestatus"]])) {
				$props[$appointmentprops["responsestatus"]] = olResponseNone;
			}
		}

		// when updating a normal appointment to a MR we need to send MR emails
		$forceMRUpdateSend = false;

		// Do attendees
		// For AS-16 get a list of the current attendees (pre update), only sent attendees can be removed
		$old_receips = [];
		$old_receipkeys = [];
		if ($isAs16 && $isMeeting && $hasAttendees) {
			$old_recipienttable = mapi_message_getrecipienttable($mapimessage);
			$old_receipstable = mapi_table_queryallrows(
				$old_recipienttable,
				[
					PR_ENTRYID,
					PR_DISPLAY_NAME,
					PR_EMAIL_ADDRESS,
					PR_SMTP_ADDRESS,
					PR_RECIPIENT_ENTRYID,
					PR_RECIPIENT_TYPE,
					PR_SEND_INTERNET_ENCODING,
					PR_SEND_RICH_INFO,
					PR_RECIPIENT_DISPLAY_NAME,
					PR_ADDRTYPE,
					PR_DISPLAY_TYPE,
					PR_DISPLAY_TYPE_EX,
					PR_RECIPIENT_TRACKSTATUS,
					PR_RECIPIENT_TRACKSTATUS_TIME,
					PR_RECIPIENT_FLAGS,
					PR_ROWID,
					PR_OBJECT_TYPE,
					PR_SEARCH_KEY,
				]
			);
			foreach ($old_receipstable as $idx => $oldrec) {
				foreach ([PR_SMTP_ADDRESS, PR_EMAIL_ADDRESS] as $tag) {
					if (!empty($oldrec[$tag])) {
						$old_receips[$idx] = $oldrec;
						$old_receipkeys[strtolower((string) $oldrec[$tag])][] = $idx;
					}
				}
			}
		}

		if ($hasAttendees) {
			$recips = [];

			// Outlook XP requires organizer in the attendee list as well
			// Only add organizer if it's a meeting
			if ($isMeeting) {
				$org = [];
				$org[PR_ENTRYID] = $representingprops[$appointmentprops["representingentryid"]] ?? $props[$appointmentprops["representingentryid"]];
				$org[PR_DISPLAY_NAME] = $representingprops[$appointmentprops["representingname"]] ?? $props[$appointmentprops["representingname"]];
				$org[PR_ADDRTYPE] = $representingprops[$appointmentprops["sentrepresentingaddt"]] ?? $props[$appointmentprops["sentrepresentingaddt"]];
				$org[PR_SMTP_ADDRESS] = $org[PR_EMAIL_ADDRESS] = $representingprops[$appointmentprops["sentrepresentingemail"]] ?? $props[$appointmentprops["sentrepresentingemail"]];
				$org[PR_SEARCH_KEY] = $representingprops[$appointmentprops["sentrepresentinsrchk"]] ?? $props[$appointmentprops["sentrepresentinsrchk"]];
				$org[PR_RECIPIENT_FLAGS] = recipOrganizer | recipSendable;
				$org[PR_RECIPIENT_TYPE] = MAPI_ORIG;
				$org[PR_RECIPIENT_TRACKSTATUS] = olResponseOrganized;
				if ($abEntryProps !== false && isset($abEntryProps[PR_SMTP_ADDRESS])) {
					$org[PR_SMTP_ADDRESS] = $abEntryProps[PR_SMTP_ADDRESS];
				}

				array_push($recips, $org);
				// remove organizer from old_receips
				$this->removeOldRecipient($old_receips, $old_receipkeys, $org);
			}

			// Open address book for user resolve
			$addrbook = $this->getAddressbook();
			foreach ($appointment->attendees as $attendee) {
				$recip = [];
				$recip[PR_EMAIL_ADDRESS] = $recip[PR_SMTP_ADDRESS] = $attendee->email;

				// lookup information in GAB if possible so we have up-to-date name for given address
				$userinfo = [[PR_DISPLAY_NAME => $recip[PR_EMAIL_ADDRESS]]];
				$userinfo = mapi_ab_resolvename($addrbook, $userinfo, EMS_AB_ADDRESS_LOOKUP);
				if (mapi_last_hresult() == NOERROR) {
					$recip[PR_DISPLAY_NAME] = $userinfo[0][PR_DISPLAY_NAME];
					$recip[PR_EMAIL_ADDRESS] = $userinfo[0][PR_EMAIL_ADDRESS];
					$recip[PR_SEARCH_KEY] = $userinfo[0][PR_SEARCH_KEY];
					$recip[PR_ADDRTYPE] = $userinfo[0][PR_ADDRTYPE];
					$recip[PR_ENTRYID] = $userinfo[0][PR_ENTRYID];
					$recip[PR_RECIPIENT_TYPE] = $attendee->attendeetype ?? MAPI_TO;
					$recip[PR_RECIPIENT_FLAGS] = recipSendable;
					$recip[PR_RECIPIENT_TRACKSTATUS] = $attendee->attendeestatus ?? olResponseNone;
				}
				else {
					$recip[PR_DISPLAY_NAME] = $attendee->name;
					$recip[PR_SEARCH_KEY] = "SMTP:" . $recip[PR_EMAIL_ADDRESS] . "\0";
					$recip[PR_ADDRTYPE] = "SMTP";
					$recip[PR_RECIPIENT_TYPE] = $attendee->attendeetype ?? MAPI_TO;
					$recip[PR_RECIPIENT_FLAGS] = recipSendable;
					$recip[PR_RECIPIENT_TRACKSTATUS] = $attendee->attendeestatus ?? olResponseNone;
					$recip[PR_ENTRYID] = mapi_createoneoff($recip[PR_DISPLAY_NAME], $recip[PR_ADDRTYPE], $recip[PR_EMAIL_ADDRESS]);
				}

				// remove still existing attendees from the list of pre-update attendees - remaining pre-update are considered deleted attendees
				// if there is a new attendee a MR update must be send -> Appointment to MR update
				if (!$this->removeOldRecipient($old_receips, $old_receipkeys, $recip)) {
					$forceMRUpdateSend = true;
				}
				// the organizer is already in the recipient list, no need to add him again
				if (isset($org[PR_EMAIL_ADDRESS]) && strcasecmp($org[PR_EMAIL_ADDRESS], (string) $recip[PR_EMAIL_ADDRESS]) == 0) {
					continue;
				}
				array_push($recips, $recip);
			}

			mapi_message_modifyrecipients($mapimessage, ($appointment->clientuid) ? MODRECIP_ADD : MODRECIP_MODIFY, $recips);
		}

		// AS 16: the attendees are only informed of significant changes, not e.g. of a new reminder
		$significant = !$isGhosted || $recurChanged || $exceptionsChanged || !empty($old_receips) ||
			!$this->hasSeriesTimes($appointment, $oldProps, $appointmentprops, $floatingSeries, $tz) ||
			(isset($appointment->alldayevent) && (bool) $appointment->alldayevent !== !empty($oldProps[$appointmentprops["alldayevent"]])) ||
			(isset($appointment->subject) && $appointment->subject != ($oldProps[$appointmentprops["subject"]] ?? "")) ||
			(isset($props[$appointmentprops["location"]]) && $props[$appointmentprops["location"]] != ($oldProps[$appointmentprops["location"]] ?? "")) ||
			$this->isBodyChanged($mapimessage, $props, $oldProps, $appointmentprops);

		$times = mapi_getprops($mapimessage, [PR_CLIENT_SUBMIT_TIME, PR_CREATION_TIME]);
		if (!isset($times[PR_CLIENT_SUBMIT_TIME])) {
			$props[PR_CLIENT_SUBMIT_TIME] = $times[PR_CREATION_TIME] ?? time();
		}

		$this->deleteStaleRtf($mapimessage, $props, $appointmentprops);
		mapi_setprops($mapimessage, $props);

		// update attachments send by the mobile, before they are sent with a meeting request
		if (!empty($appointment->asattachments)) {
			$this->editAttachments($mapimessage, $appointment->asattachments, $response);
		}

		// Since AS 16 we have to take care of MeetingRequest updates
		if ($isAs16 && $isMeeting) {
			$mr = new Meetingrequest($this->store, $mapimessage, $this->session);
			// Only send updates if this is a new MR or we are the organizer
			if (!$significant && !$forceMRUpdateSend) {
				SLog::Write(LOGLEVEL_DEBUG, "MAPIProvider->setAppointment(): no significant change, the attendees are not informed");
			}
			elseif ($appointment->clientuid || $mr->isLocalOrganiser() || $forceMRUpdateSend) {
				try {
					// initialize MR and/or update internal counters
					$mr->updateMeetingRequest();
					// when updating, check for significant changes and if needed will clear the existing recipient responses
					if (!isset($appointment->clientuid) && !$forceMRUpdateSend) {
						$mr->checkSignificantChanges($oldProps, false, $recurChanged);
					}
					$mr->sendMeetingRequest(false, false, false, false, array_values($old_receips));
				}
				catch (MAPIException $e) {
					throw $this->getMeetingRequestStatusException($e, "setAppointment");
				}
			}
		}

		// Existing allday events may have tzdef* properties set,
		// so it's necessary to set them to UTC in order for other clients
		// to display such events properly.
		if ($isAllday && (
			isset($oldProps[$appointmentprops['tzdefstart']]) ||
			isset($oldProps[$appointmentprops['tzdefend']])
		)) {
			$utc = TimezoneUtil::GetBinaryTZ('Etc/Utc');
			if ($utc !== false) {
				mapi_setprops($mapimessage, [
					$appointmentprops['tzdefstart'] => $utc,
					$appointmentprops['tzdefend'] => $utc,
				]);
			}
		}

		return $response;
	}

	/**
	 * Saves the exceptions of a series sent by the device.
	 *
	 * @param SyncAppointment $appointment
	 * @param Recurrence      $recurrence
	 * @param array           $recur            the recurrence to be saved
	 * @param mixed           $tz               timezone of the series
	 * @param bool            $isAllday         all-day series
	 * @param array           $appointmentprops
	 * @param bool            $significant      set to true if the attendees are to be informed
	 *
	 * @return bool true if an exception was saved
	 */
	private function setAppointmentExceptions($appointment, $recurrence, &$recur, $tz, $isAllday, $appointmentprops, &$significant) {
		$saved = false;
		foreach ($appointment->exceptions as $exception) {
			// we always need the base date, AS 16 has the InstanceId instead of the ExceptionStartTime
			$exceptionstart = $exception->exceptionstarttime ?? $exception->instanceid ?? null;
			if (!isset($exceptionstart)) {
				continue;
			}

			// the basedate is the local day of the occurrence, see getRecurrence()
			$basedate = $this->getDayStartOfTimestamp($isAllday ? $exceptionstart : TimezoneUtil::GetLocalTimeByTz($exceptionstart, $tz));
			if (isset($exception->deleted) && $exception->deleted) {
				$saved = true;
				$significant = $significant || !$recurrence->isDeleteException($basedate);
				// Delete exception
				$recurrence->createException([], $basedate, true);
			}
			else {
				// Change exception
				$mapiexception = ["basedate" => $basedate];
				// other exception properties which are not handled in recurrence
				$exceptionprops = [];

				// AS 16: the times of an all-day exception are local, see setAppointmentOccurrence()
				$floatingException = Request::GetProtocolVersion() >= 16.0 && (isset($exception->alldayevent) ? (bool) $exception->alldayevent : $isAllday);
				if (isset($exception->starttime)) {
					$mapiexception["start"] = $floatingException ? $this->getDayStartOfTimestamp($exception->starttime) : TimezoneUtil::GetLocalTimeByTz($exception->starttime, $tz);
					$exceptionprops[$appointmentprops["starttime"]] = $floatingException ? TimezoneUtil::GetUtcTimeByTz($this->getDayStartOfTimestamp($exception->starttime), $tz) : $exception->starttime;
				}
				if (isset($exception->endtime)) {
					$mapiexception["end"] = $floatingException ? $this->getDayStartOfTimestamp($exception->endtime) : TimezoneUtil::GetLocalTimeByTz($exception->endtime, $tz);
					$exceptionprops[$appointmentprops["endtime"]] = $floatingException ? TimezoneUtil::GetUtcTimeByTz($this->getDayStartOfTimestamp($exception->endtime), $tz) : $exception->endtime;
				}
				if (isset($exception->subject)) {
					$exceptionprops[$appointmentprops["subject"]] = $mapiexception["subject"] = $exception->subject;
				}
				if (isset($exception->location)) {
					$exceptionprops[$appointmentprops["location"]] = $mapiexception["location"] = $exception->location;
				}
				if (isset($exception->busystatus)) {
					$exceptionprops[$appointmentprops["busystatus"]] = $mapiexception["busystatus"] = $exception->busystatus;
				}
				if (isset($exception->reminder)) {
					$exceptionprops[$appointmentprops["reminderset"]] = $mapiexception["reminder_set"] = 1;
					$exceptionprops[$appointmentprops["remindertime"]] = $mapiexception["remind_before"] = $exception->reminder;
				}
				if (isset($exception->alldayevent)) {
					$exceptionprops[$appointmentprops["alldayevent"]] = $mapiexception["alldayevent"] = $exception->alldayevent;
				}

				if (!isset($recur["changed_occurrences"])) {
					$recur["changed_occurrences"] = [];
				}

				if (isset($exception->body)) {
					$exceptionprops[$appointmentprops["body"]] = $exception->body;
				}

				if (isset($exception->asbody)) {
					$this->setASbody($exception->asbody, $exceptionprops, $appointmentprops);
					$mapiexception["body"] = ($exceptionprops[$appointmentprops["body"]] ??= $exceptionprops[$appointmentprops["html"]] ?? "");
				}

				array_push($recur["changed_occurrences"], $mapiexception);

				// the occurrence as the attendees know it
				$current = $recurrence->getChangeException($basedate) ?: [
					"start" => $recurrence->fromGMT($recurrence->tz, $recurrence->getOccurrenceStart($basedate)),
					"end" => $recurrence->fromGMT($recurrence->tz, $recurrence->getOccurrenceEnd($basedate)),
				];
				foreach (["subject", "location"] as $key) {
					$current[$key] ??= $recurrence->messageprops[$recurrence->proptags[$key]] ?? "";
				}
				foreach (["start", "end", "subject", "location"] as $key) {
					if (isset($mapiexception[$key]) && $mapiexception[$key] != $current[$key]) {
						$significant = true;
					}
				}

				if (!empty($exceptionprops)) {
					$saved = true;
					if ($recurrence->isException($basedate)) {
						$recurrence->modifyException($exceptionprops, $basedate);
					}
					else {
						$recurrence->createException($exceptionprops, $basedate);
					}
				}
			}
		}

		return $saved;
	}

	/**
	 * Changes or deletes an occurrence of a recurring appointment identified
	 * by the InstanceId of an AS 16 Change or Delete.
	 *
	 * @param mixed                   $mapimessage
	 * @param SyncAppointment         $appointment
	 * @param array                   $appointmentprops
	 * @param SyncAppointmentResponse $response
	 *
	 * @return SyncAppointmentResponse
	 *
	 * @throws StatusException if the appointment is not recurring
	 */
	private function setAppointmentOccurrence($mapimessage, $appointment, $appointmentprops, $response) {
		$messageprops = $this->getProps($mapimessage, $appointmentprops);
		if (empty($messageprops[$appointmentprops["isrecurring"]])) {
			throw new StatusException(sprintf("MAPIProvider->setAppointmentOccurrence(): Cannot modify exception instanceId '%s' as target appointment is not recurring.", $appointment->instanceid), SYNC_STATUS_OBJECTNOTFOUND);
		}

		$recurrence = new Recurrence($this->store, $mapimessage);
		$tz = $this->getAppointmentTz($messageprops, $appointmentprops);
		$seriesAllday = !empty($messageprops[$appointmentprops["alldayevent"]]) ||
			(isset($recurrence->recur["endocc"], $recurrence->recur["startocc"]) && $recurrence->recur["endocc"] - $recurrence->recur["startocc"] >= 1440);

		// this property wasn't decoded so use Utils->ParseDate to convert it into a timestamp
		$instanceid = Utils::ParseDate($appointment->instanceid);
		// without a basedate the whole series would be changed or cancelled
		if (!$instanceid) {
			throw new StatusException(sprintf("MAPIProvider->setAppointmentOccurrence(): Invalid instanceId '%s'.", $appointment->instanceid), SYNC_COMMONSTATUS_INVALIDDATETIME);
		}
		// the basedate is the local day of the occurrence, see getRecurrence()
		$basedate = $this->getDayStartOfTimestamp($seriesAllday ? $instanceid : TimezoneUtil::GetLocalTimeByTz($instanceid, $tz));
		if (!MAPIUtils::IsOccurrence($recurrence, $basedate)) {
			throw new StatusException(sprintf("MAPIProvider->setAppointmentOccurrence(): The series has no occurrence with instanceId '%s'.", $appointment->instanceid), SYNC_STATUS_OBJECTNOTFOUND);
		}

		// the attendees of a meeting organized by the user are informed
		$notify = false;
		if (!empty($messageprops[$appointmentprops["meetingstatus"]])) {
			$mr = new Meetingrequest($this->store, $mapimessage, $this->session);
			$notify = $mr->isLocalOrganiser();
		}

		// check if the exception is to be deleted
		if (isset($appointment->instanceiddelete) && $appointment->instanceiddelete === true) {
			// the attendees were already informed
			if ($recurrence->isDeleteException($basedate)) {
				SLog::Write(LOGLEVEL_DEBUG, sprintf("MAPIProvider->setAppointmentOccurrence(): occurrence '%s' is already deleted", $appointment->instanceid));

				return $response;
			}
			if ($notify) {
				// creates the deleted exception and sends the cancellation
				try {
					$mr->doCancelInvitation($basedate);
				}
				catch (MAPIException $e) {
					throw $this->getMeetingRequestStatusException($e, "setAppointmentOccurrence");
				}
			}
			else {
				$recurrence->createException([], $basedate, true);
			}

			return $response;
		}

		if ($recurrence->isDeleteException($basedate)) {
			throw new StatusException(sprintf("MAPIProvider->setAppointmentOccurrence(): Cannot modify the deleted occurrence '%s'.", $appointment->instanceid), SYNC_STATUS_OBJECTNOTFOUND);
		}

		// the times of an all-day exception are local, the timezone of the series applies
		$isAllday = isset($appointment->alldayevent) ? (bool) $appointment->alldayevent : $seriesAllday;
		$exceptionprops = [];
		if (isset($appointment->starttime)) {
			$exceptionprops[$appointmentprops["starttime"]] = $isAllday ?
				TimezoneUtil::GetUtcTimeByTz($this->getDayStartOfTimestamp($appointment->starttime), $tz) :
				$appointment->starttime;
		}
		if (isset($appointment->endtime)) {
			$exceptionprops[$appointmentprops["endtime"]] = $isAllday ?
				TimezoneUtil::GetUtcTimeByTz($this->getDayStartOfTimestamp($appointment->endtime), $tz) :
				$appointment->endtime;
		}
		if (isset($appointment->subject)) {
			$exceptionprops[$appointmentprops["subject"]] = $appointment->subject;
		}
		if (isset($appointment->busystatus)) {
			$exceptionprops[$appointmentprops["busystatus"]] = $appointment->busystatus;
		}
		if (isset($appointment->reminder)) {
			$exceptionprops[$appointmentprops["reminderset"]] = 1;
			$exceptionprops[$appointmentprops["remindertime"]] = $appointment->reminder;
		}
		if (isset($appointment->alldayevent)) {
			$exceptionprops[$appointmentprops["alldayevent"]] = $appointment->alldayevent;
		}
		if (isset($appointment->asbody)) {
			$this->setASbody($appointment->asbody, $exceptionprops, $appointmentprops);
		}
		if (isset($appointment->location2)) {
			$this->setASlocation($appointment->location2, $exceptionprops, $appointmentprops);
		}
		elseif ($appointment->IsEmptyContainer("location2")) {
			$exceptionprops[$appointmentprops["location"]] = "";
			$exceptionprops[$appointmentprops["locations"]] = "";
		}

		// the occurrence before the change
		$oldExceptionProps = [
			$appointmentprops["starttime"] => $recurrence->getOccurrenceStart($basedate),
			$appointmentprops["endtime"] => $recurrence->getOccurrenceEnd($basedate),
			$appointmentprops["subject"] => $messageprops[$appointmentprops["subject"]] ?? "",
			$appointmentprops["location"] => $messageprops[$appointmentprops["location"]] ?? "",
			$appointmentprops["alldayevent"] => $seriesAllday,
		];
		$oldMessage = $mapimessage;
		$isException = $recurrence->isException($basedate);
		if ($isException) {
			$exceptionatt = $recurrence->getExceptionAttachment($basedate);
			if ($exceptionatt) {
				$oldMessage = mapi_attach_openobj($exceptionatt, 0);
				$oldExceptionProps = mapi_getprops($oldMessage, array_keys($oldExceptionProps)) + $oldExceptionProps;
			}
		}
		// the attendees are only informed of significant changes, not e.g. of a new reminder
		$significant = $this->isBodyChanged($oldMessage, $exceptionprops, mapi_getprops($oldMessage, [$appointmentprops["body"], $appointmentprops["html"]]), $appointmentprops);
		foreach (["starttime", "endtime", "subject", "location", "alldayevent"] as $key) {
			if (isset($exceptionprops[$appointmentprops[$key]]) && $exceptionprops[$appointmentprops[$key]] != $oldExceptionProps[$appointmentprops[$key]]) {
				$significant = true;
			}
		}
		// a time sent alone is compared with the stored one of the occurrence
		$start = $exceptionprops[$appointmentprops["starttime"]] ?? $oldExceptionProps[$appointmentprops["starttime"]];
		$end = $exceptionprops[$appointmentprops["endtime"]] ?? $oldExceptionProps[$appointmentprops["endtime"]];
		if ($start > $end) {
			throw new StatusException(sprintf("MAPIProvider->setAppointmentOccurrence(): Error, the start %s is after the end %s.", Utils::FormatDate($start), Utils::FormatDate($end)), SYNC_STATUS_CLIENTSERVERCONVERSATIONERROR);
		}

		// modify if exists else create exception
		if ($isException) {
			$recurrence->modifyException($exceptionprops, $basedate);
		}
		else {
			$recurrence->createException($exceptionprops, $basedate);
		}

		if ($notify && !$significant) {
			SLog::Write(LOGLEVEL_DEBUG, "MAPIProvider->setAppointmentOccurrence(): no significant change, the attendees are not informed");
		}
		elseif ($notify) {
			try {
				$mr->updateMeetingRequest($basedate);
				// clears the responses of the attendees if the time changed
				$mr->checkSignificantChanges($oldExceptionProps, $basedate);
				$mr->sendMeetingRequest(false, false, $basedate);
			}
			catch (MAPIException $e) {
				throw $this->getMeetingRequestStatusException($e, "setAppointmentOccurrence");
			}
		}

		return $response;
	}

	/**
	 * Checks if the recurrence and the times of a series sent by the device
	 * are the stored ones, as the device sends the unchanged recurrence with
	 * every change.
	 *
	 * @param SyncAppointment $appointment
	 * @param Recurrence      $recurrence       the stored recurrence
	 * @param array           $recur            the recurrence to be saved
	 * @param array           $oldProps         properties before the update
	 * @param array           $appointmentprops
	 * @param bool            $allday           AS 16 all-day series
	 * @param mixed           $tz               timezone of the series
	 *
	 * @return bool
	 */
	private function isRecurrenceUnchanged($appointment, $recurrence, $recur, $oldProps, $appointmentprops, $allday, $tz) {
		if (empty($oldProps[$appointmentprops["isrecurring"]]) || empty($recurrence->recur) ||
				!$this->hasSeriesTimes($appointment, $oldProps, $appointmentprops, $allday, $tz) ||
				$recur["startocc"] != ($recurrence->recur["startocc"] ?? null) ||
				$recur["endocc"] != ($recurrence->recur["endocc"] ?? null)) {
			return false;
		}

		$stored = new SyncRecurrence();
		$this->getRecurrencePattern($recurrence, $oldProps, $stored);
		$sent = $appointment->recurrence;
		foreach (["type", "occurrences", "dayofweek", "dayofmonth", "weekofmonth", "monthofyear"] as $var) {
			if ((isset($sent->{$var}) ? (int) $sent->{$var} : null) !== (isset($stored->{$var}) ? (int) $stored->{$var} : null)) {
				return false;
			}
		}
		if ((int) ($sent->interval ?? 1) !== (int) ($stored->interval ?? 1)) {
			return false;
		}
		// the device may send another time of the last day
		if (isset($sent->until) !== isset($stored->until) ||
				(isset($sent->until) && $this->getDayStartOfTimestamp($sent->until) != $this->getDayStartOfTimestamp($stored->until))) {
			return false;
		}

		return true;
	}

	/**
	 * Returns the status of a failed meeting request update, the Meetingrequest
	 * class throws a MAPIException e.g. without write access to the calendar.
	 *
	 * @param MAPIException $e
	 * @param string        $method calling method
	 *
	 * @return StatusException
	 */
	private function getMeetingRequestStatusException($e, $method) {
		$e->setHandled();

		return new StatusException(
			sprintf("MAPIProvider->%s(): Error, the attendees could not be informed: %s (0x%X)", $method, $e->getMessage(), $e->getCode()),
			$e->getCode() == MAPI_E_NO_ACCESS ? SYNC_STATUS_CLIENTSERVERCONVERSATIONERROR : SYNC_STATUS_SERVERERROR
		);
	}

	/**
	 * Checks if the body to be saved differs from the stored one.
	 *
	 * @param mixed $mapimessage      message with the stored body
	 * @param array $props            properties to be saved
	 * @param array $oldProps         stored properties
	 * @param array $appointmentprops
	 *
	 * @return bool
	 */
	private function isBodyChanged($mapimessage, $props, $oldProps, $appointmentprops) {
		foreach (["body", "html"] as $key) {
			$tag = $appointmentprops[$key];
			if (isset($props[$tag]) && $props[$tag] !== (string) readMapiProp($mapimessage, $tag, $oldProps)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Checks if the start and end sent by the device are the stored ones.
	 * The days of an AS 16 all-day series are compared, as its stored times
	 * may differ from the local midnight, e.g. in a daylight saving change.
	 *
	 * @param SyncAppointment $appointment
	 * @param array           $oldProps         properties before the update
	 * @param array           $appointmentprops
	 * @param bool            $allday           AS 16 all-day series
	 * @param mixed           $tz               timezone of the series
	 *
	 * @return bool
	 */
	private function hasSeriesTimes($appointment, $oldProps, $appointmentprops, $allday, $tz) {
		foreach (["starttime", "endtime"] as $var) {
			$stored = $oldProps[$appointmentprops[$var]] ?? null;
			if (!isset($stored)) {
				return false;
			}
			if ($allday ?
					$this->getDayStartOfTimestamp(TimezoneUtil::GetLocalTimeByTz($appointment->{$var}, $tz)) != $this->getDayStartOfTimestamp(TimezoneUtil::GetLocalTimeByTz($stored, $tz)) :
					$appointment->{$var} != $stored) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Sets the PidLidAppointmentTimeZoneDefinition* properties to the timezone
	 * the device sent, so that other clients show and export the appointment
	 * in that timezone. The display timezones are only set for a new
	 * appointment or new times, the one of a series also when the timezone
	 * changed. A definition the appointment already has is kept if its
	 * effective rule is the same, and the end keeps its own timezone unless
	 * the start's is replaced.
	 *
	 * @param mixed $mapimessage
	 * @param mixed $appointment
	 * @param array $tz
	 * @param array $props            properties to be set
	 * @param array $appointmentprops
	 * @param array $oldProps         properties before the update
	 */
	private function setTimezoneDefinitions($mapimessage, $appointment, $tz, &$props, $appointmentprops, $oldProps) {
		// unusable Timezone element of the device
		if (!is_array($tz) || !isset($tz["bias"])) {
			return;
		}
		$timesChanged = !isset($oldProps[$appointmentprops["starttime"]], $oldProps[$appointmentprops["endtime"]]) ||
			$oldProps[$appointmentprops["starttime"]] != $appointment->starttime ||
			$oldProps[$appointmentprops["endtime"]] != $appointment->endtime;
		// the series follows PidLidTimeZoneStruct, which is set from every update of the device
		$recurChanged = isset($appointment->recurrence) && ($timesChanged ||
			($oldProps[$appointmentprops["timezonetag"]] ?? null) !== ($props[$appointmentprops["timezonetag"]] ?? null));
		if (!$timesChanged && !$recurChanged) {
			return;
		}

		$old = [];
		$tzdef = null;
		foreach (["tzdefstart", "tzdefend", "tzdefrecur"] as $prop) {
			$old[$prop] = readMapiProp($mapimessage, $appointmentprops[$prop], $oldProps);
			if ($tzdef === null && TimezoneUtil::IsTimezoneDefinitionOf($old[$prop], $tz)) {
				$tzdef = $old[$prop];
			}
		}
		$tzdef ??= TimezoneUtil::GetTimezoneDefinitionForTz($tz);

		$tzdefdisplay = TimezoneUtil::SetTimezoneDefinitionFlags($tzdef, TZRULE_FLAG_EFFECTIVE_TZREG);
		if ($tzdefdisplay === false) {
			return;
		}
		if ($timesChanged) {
			if (!TimezoneUtil::IsTimezoneDefinitionOf($old["tzdefstart"], $tz)) {
				$props[$appointmentprops["tzdefstart"]] = $tzdefdisplay;
				if (!TimezoneUtil::IsTimezoneDefinitionOf($old["tzdefend"], $tz)) {
					$props[$appointmentprops["tzdefend"]] = $tzdefdisplay;
				}
			}
			elseif (empty($old["tzdefend"])) {
				$props[$appointmentprops["tzdefend"]] = $tzdefdisplay;
			}
		}

		// MS-OXOCAL 2.2.1.41.2: the effective rule, which matches PidLidTimeZoneStruct, is flagged for the series
		if ($recurChanged) {
			$tzdefrecur = TimezoneUtil::SetTimezoneDefinitionFlags($tzdef, TZRULE_FLAG_EFFECTIVE_TZREG | TZRULE_FLAG_RECUR_CURRENT_TZREG);
			if ($tzdefrecur !== $old["tzdefrecur"]) {
				$props[$appointmentprops["tzdefrecur"]] = $tzdefrecur;
			}
		}
	}

	/**
	 * Drops the pre-update attendee rows matching the SMTP or email address
	 * of $recip.
	 *
	 * @return bool true if a row was found
	 */
	private function removeOldRecipient(array &$old_receips, array $old_receipkeys, array $recip): bool {
		$found = false;
		foreach ([PR_SMTP_ADDRESS, PR_EMAIL_ADDRESS] as $tag) {
			$key = strtolower((string) ($recip[$tag] ?? ''));
			if ($key === '' || !isset($old_receipkeys[$key])) {
				continue;
			}
			foreach ($old_receipkeys[$key] as $idx) {
				unset($old_receips[$idx]);
			}
			$found = true;
		}

		return $found;
	}

	/**
	 * Writes a SyncContact to MAPI.
	 *
	 * @param mixed       $mapimessage
	 * @param SyncContact $contact
	 *
	 * @return bool
	 */
	private function setContact($mapimessage, $contact) {
		$response = new SyncContactResponse();
		mapi_setprops($mapimessage, [PR_MESSAGE_CLASS => "IPM.Contact"]);

		// normalize email addresses
		if (isset($contact->email1address) && (($contact->email1address = $this->extractEmailAddress($contact->email1address)) === false)) {
			unset($contact->email1address);
		}

		if (isset($contact->email2address) && (($contact->email2address = $this->extractEmailAddress($contact->email2address)) === false)) {
			unset($contact->email2address);
		}

		if (isset($contact->email3address) && (($contact->email3address = $this->extractEmailAddress($contact->email3address)) === false)) {
			unset($contact->email3address);
		}

		$contactmapping = MAPIMapping::GetContactMapping();
		$contactprops = MAPIMapping::GetContactProperties();
		$this->setPropsInMAPI($mapimessage, $contact, $contactmapping);

		// /set display name from contact's properties
		$cname = $this->composeDisplayName($contact);

		// get contact specific mapi properties and merge them with the AS properties
		$contactprops = array_merge($this->getPropIdsFromStrings($contactmapping), $this->getPropIdsFromStrings($contactprops));

		// contact specific properties to be set
		$props = [];

		// need to be set in order to show contacts properly in outlook and wa
		$nremails = [];
		$abprovidertype = 0;

		if (isset($contact->email1address)) {
			$this->setEmailAddress($contact->email1address, $cname, 1, $props, $contactprops, $nremails, $abprovidertype);
		}
		if (isset($contact->email2address)) {
			$this->setEmailAddress($contact->email2address, $cname, 2, $props, $contactprops, $nremails, $abprovidertype);
		}
		if (isset($contact->email3address)) {
			$this->setEmailAddress($contact->email3address, $cname, 3, $props, $contactprops, $nremails, $abprovidertype);
		}

		$props[$contactprops["addressbooklong"]] = $abprovidertype;
		$props[$contactprops["displayname"]] = $props[$contactprops["subject"]] = $cname;

		// pda multiple e-mail addresses bug fix for the contact
		if (!empty($nremails)) {
			$props[$contactprops["addressbookmv"]] = $nremails;
		}

		// set addresses
		$this->setAddress("home", $contact->homecity, $contact->homecountry, $contact->homepostalcode, $contact->homestate, $contact->homestreet, $props, $contactprops);
		$this->setAddress("business", $contact->businesscity, $contact->businesscountry, $contact->businesspostalcode, $contact->businessstate, $contact->businessstreet, $props, $contactprops);
		$this->setAddress("other", $contact->othercity, $contact->othercountry, $contact->otherpostalcode, $contact->otherstate, $contact->otherstreet, $props, $contactprops);

		// set the mailing address and its type
		if (isset($props[$contactprops["businessaddress"]])) {
			$props[$contactprops["mailingaddress"]] = 2;
			$this->setMailingAddress($contact->businesscity, $contact->businesscountry, $contact->businesspostalcode, $contact->businessstate, $contact->businessstreet, $props[$contactprops["businessaddress"]], $props, $contactprops);
		}
		elseif (isset($props[$contactprops["homeaddress"]])) {
			$props[$contactprops["mailingaddress"]] = 1;
			$this->setMailingAddress($contact->homecity, $contact->homecountry, $contact->homepostalcode, $contact->homestate, $contact->homestreet, $props[$contactprops["homeaddress"]], $props, $contactprops);
		}
		elseif (isset($props[$contactprops["otheraddress"]])) {
			$props[$contactprops["mailingaddress"]] = 3;
			$this->setMailingAddress($contact->othercity, $contact->othercountry, $contact->otherpostalcode, $contact->otherstate, $contact->otherstreet, $props[$contactprops["otheraddress"]], $props, $contactprops);
		}

		if (isset($contact->picture)) {
			$picbinary = base64_decode($contact->picture);
			$picsize = strlen($picbinary);
			$props[$contactprops["haspic"]] = false;

			// check if contact has already got a picture. delete it first in that case
			// delete it also if it was removed on a mobile
			$picprops = mapi_getprops($mapimessage, [$contactprops["haspic"]]);
			if (isset($picprops[$contactprops["haspic"]]) && $picprops[$contactprops["haspic"]]) {
				SLog::Write(LOGLEVEL_DEBUG, "Contact already has a picture. Delete it");

				$attachtable = mapi_message_getattachmenttable($mapimessage);
				mapi_table_restrict($attachtable, MAPIUtils::GetContactPicRestriction());
				$rows = mapi_table_queryallrows($attachtable, [PR_ATTACH_NUM]);
				if (isset($rows) && is_array($rows)) {
					foreach ($rows as $row) {
						mapi_message_deleteattach($mapimessage, $row[PR_ATTACH_NUM]);
					}
				}
			}

			// only set picture if there's data in the request
			if ($picbinary !== false && $picsize > 0) {
				$props[$contactprops["haspic"]] = true;
				$pic = mapi_message_createattach($mapimessage);
				// Set properties of the attachment
				$picprops = [
					PR_ATTACH_LONG_FILENAME => "ContactPicture.jpg",
					PR_DISPLAY_NAME => "ContactPicture.jpg",
					0x7FFF000B => true,
					PR_ATTACHMENT_HIDDEN => false,
					PR_ATTACHMENT_FLAGS => 1,
					PR_ATTACH_METHOD => ATTACH_BY_VALUE,
					PR_ATTACH_EXTENSION => ".jpg",
					PR_ATTACH_NUM => 1,
					PR_ATTACH_SIZE => $picsize,
					PR_ATTACH_DATA_BIN => $picbinary,
				];

				mapi_setprops($pic, $picprops);
				mapi_savechanges($pic);
			}
		}

		if (isset($contact->asbody)) {
			$this->setASbody($contact->asbody, $props, $contactprops);
		}

		// set fileas
		if (defined('FILEAS_ORDER')) {
			$lastname = $contact->lastname ?? "";
			$firstname = $contact->firstname ?? "";
			$middlename = $contact->middlename ?? "";
			$company = $contact->companyname ?? "";
			$props[$contactprops["fileas"]] = Utils::BuildFileAs($lastname, $firstname, $middlename, $company);
		}
		else {
			SLog::Write(LOGLEVEL_DEBUG, "FILEAS_ORDER not defined");
		}

		$this->deleteStaleRtf($mapimessage, $props, $contactprops);
		mapi_setprops($mapimessage, $props);

		return $response;
	}

	/**
	 * Writes a SyncTask to MAPI.
	 *
	 * @param mixed    $mapimessage
	 * @param SyncTask $task
	 *
	 * @return bool
	 */
	private function setTask($mapimessage, $task) {
		$response = new SyncTaskResponse();
		mapi_setprops($mapimessage, [PR_MESSAGE_CLASS => "IPM.Task"]);

		$taskmapping = MAPIMapping::GetTaskMapping();
		$taskprops = MAPIMapping::GetTaskProperties();
		$this->setPropsInMAPI($mapimessage, $task, $taskmapping);
		$taskprops = array_merge($this->getPropIdsFromStrings($taskmapping), $this->getPropIdsFromStrings($taskprops));

		// task specific properties to be set
		$props = [];

		if (isset($task->asbody)) {
			$this->setASbody($task->asbody, $props, $taskprops);
		}

		if (isset($task->complete)) {
			if ($task->complete) {
				// Set completion to 100%
				// Set status to 'complete'
				$props[$taskprops["completion"]] = 1.0;
				$props[$taskprops["status"]] = 2;
				$props[$taskprops["reminderset"]] = false;
			}
			else {
				// Set completion to 0%
				// Set status to 'not started'
				$props[$taskprops["completion"]] = 0.0;
				$props[$taskprops["status"]] = 0;
			}
		}
		if (isset($task->recurrence) && class_exists('TaskRecurrence')) {
			$deadoccur = false;
			if ((isset($task->recurrence->occurrences) && $task->recurrence->occurrences == 1) ||
				(isset($task->recurrence->deadoccur) && $task->recurrence->deadoccur == 1)) { // ios5 sends deadoccur inside the recurrence
				$deadoccur = true;
			}

			// Set PR_ICON_INDEX to 1281 to show correct icon in category view
			$props[$taskprops["icon"]] = 1281;
			// dead occur - false if new occurrences should be generated from the task
			// true - if it is the last occurrence of the task
			$props[$taskprops["deadoccur"]] = $deadoccur;
			$props[$taskprops["isrecurringtag"]] = true;

			$recurrence = new TaskRecurrence($this->store, $mapimessage);
			$recur = [];
			$this->setRecurrence($task, $recur);

			// task specific recurrence properties which we need to set here
			// "start" and "end" are in GMT when passing to class.recurrence
			// set recurrence start here because it's calculated differently for tasks and appointments
			$recur["start"] = $task->recurrence->start;
			$recur["regen"] = (isset($task->recurrence->regenerate) && $task->recurrence->regenerate) ? 1 : 0;
			// OL regenerates recurring task itself, but setting deleteOccurrence is required so that PHP-MAPI doesn't regenerate
			// completed occurrence of a task.
			if ($recur["regen"] == 0) {
				$recur["deleteOccurrence"] = 0;
			}
			// Also add dates to $recur
			$recur["duedate"] = $task->duedate;
			$recur["complete"] = (isset($task->complete) && $task->complete) ? 1 : 0;
			if (isset($task->datecompleted)) {
				$recur["datecompleted"] = $task->datecompleted;
			}
			$recurrence->setRecurrence($recur);
		}

		$props[$taskprops["private"]] = (isset($task->sensitivity) && $task->sensitivity >= SENSITIVITY_PRIVATE) ? true : false;

		// Open address book for user resolve to set the owner
		$addrbook = $this->getAddressbook();

		// check if there is already an owner for the task, set current user if not
		$p = [$taskprops["owner"]];
		$owner = $this->getProps($mapimessage, $p);
		if (!isset($owner[$taskprops["owner"]])) {
			$userinfo = nsp_getuserinfo(Request::GetUserIdentifier());
			if (mapi_last_hresult() == NOERROR && isset($userinfo["fullname"])) {
				$props[$taskprops["owner"]] = $userinfo["fullname"];
			}
		}
		$this->deleteStaleRtf($mapimessage, $props, $taskprops);
		mapi_setprops($mapimessage, $props);

		return $response;
	}

	/**
	 * Writes a SyncNote to MAPI.
	 *
	 * @param mixed    $mapimessage
	 * @param SyncNote $note
	 *
	 * @return bool
	 */
	private function setNote($mapimessage, $note) {
		$response = new SyncNoteResponse();
		// Touchdown does not send categories if all are unset or there is none.
		// Setting it to an empty array will unset the property in gromox as well
		if (!isset($note->categories)) {
			$note->categories = [];
		}

		// update icon index to correspond to the color
		if (isset($note->Color) && $note->Color > -1 && $note->Color < 5) {
			$note->Iconindex = 768 + $note->Color;
		}

		$this->setPropsInMAPI($mapimessage, $note, MAPIMapping::GetNoteMapping());

		$noteprops = MAPIMapping::GetNoteProperties();
		$noteprops = $this->getPropIdsFromStrings($noteprops);

		// note specific properties to be set
		$props = [];
		$props[$noteprops["messageclass"]] = "IPM.StickyNote";
		// set body otherwise the note will be "broken" when editing it in outlook
		if (isset($note->asbody)) {
			$this->setASbody($note->asbody, $props, $noteprops);
		}

		$props[$noteprops["internetcpid"]] = INTERNET_CPID_UTF8;
		$this->deleteStaleRtf($mapimessage, $props, $noteprops);
		mapi_setprops($mapimessage, $props);

		return $response;
	}

	/*----------------------------------------------------------------------------------------------------------
	 * HELPER
	 */

	/**
	 * UTC time of the timestamp, with the keys of localtime($time, true).
	 *
	 * @param int $time
	 *
	 * @return array
	 */
	private function gmtime($time) {
		// shifting the timestamp by the server offset for localtime() is
		// wrong around the daylight saving changes of the server timezone
		[$sec, $min, $hour, $mday, $mon, $year, $wday, $yday] = array_map('intval', explode(' ', gmdate('s i G j n Y w z', $time)));

		return [
			'tm_sec' => $sec,
			'tm_min' => $min,
			'tm_hour' => $hour,
			'tm_mday' => $mday,
			'tm_mon' => $mon - 1,
			'tm_year' => $year - 1900,
			'tm_wday' => $wday,
			'tm_yday' => $yday,
			'tm_isdst' => 0,
		];
	}

	/**
	 * Sets the properties in a MAPI object according to an Sync object and a property mapping.
	 *
	 * @param mixed      $mapimessage
	 * @param SyncObject $message
	 * @param array      $mapping
	 */
	private function setPropsInMAPI($mapimessage, $message, $mapping) {
		$mapiprops = $this->getPropIdsFromStrings($mapping);
		$unsetVars = $message->getUnsetVars();
		$propsToDelete = [];
		$propsToSet = [];

		foreach ($mapiprops as $asprop => $mapiprop) {
			if (isset($message->{$asprop})) {
				$value = $message->{$asprop};

				// Make sure the php values are the correct type
				switch (mapi_prop_type($mapiprop)) {
					case PT_BINARY:
					case PT_STRING8:
						settype($value, "string");
						break;

					case PT_BOOLEAN:
						settype($value, "boolean");
						break;

					case PT_SYSTIME:
					case PT_LONG:
						settype($value, "integer");
						break;
				}

				// if an "empty array" is to be saved, it the mvprop should be deleted - fixes Mantis #468
				if (is_array($value) && empty($value)) {
					$propsToDelete[] = $mapiprop;
					SLog::Write(LOGLEVEL_DEBUG, sprintf("MAPIProvider->setPropsInMAPI(): Property '%s' to be deleted as it is an empty array", $asprop));
				}
				else {
					// all properties will be set at once
					$propsToSet[$mapiprop] = $value;
				}
			}
			elseif (in_array($asprop, $unsetVars)) {
				$propsToDelete[] = $mapiprop;
			}
		}

		mapi_setprops($mapimessage, $propsToSet);
		if (mapi_last_hresult()) {
			SLog::Write(LOGLEVEL_WARN, sprintf("Failed to set properties, trying to set them separately. Error code was:%x", mapi_last_hresult()));
			$this->setPropsIndividually($mapimessage, $propsToSet, $mapiprops);
		}

		mapi_deleteprops($mapimessage, $propsToDelete);

		// clean up
		unset($unsetVars, $propsToDelete);
	}

	/**
	 * Sets the properties one by one in a MAPI object.
	 *
	 * @param mixed &$mapimessage
	 * @param array &$propsToSet
	 * @param array &$mapiprops
	 */
	private function setPropsIndividually(&$mapimessage, &$propsToSet, &$mapiprops) {
		foreach ($propsToSet as $prop => $value) {
			mapi_setprops($mapimessage, [$prop => $value]);
			if (mapi_last_hresult()) {
				SLog::Write(LOGLEVEL_ERROR, sprintf("Failed setting property [%s] with value [%s], error code was:%x", array_search($prop, $mapiprops), $value, mapi_last_hresult()));
			}
		}
	}

	/**
	 * Gets the properties from a MAPI object and sets them in the Sync object according to mapping.
	 *
	 * @param SyncObject &$message
	 * @param mixed      $mapimessage
	 * @param array      $mapping
	 */
	private function getPropsFromMAPI(&$message, $mapimessage, $mapping) {
		$messageprops = $this->getProps($mapimessage, $mapping);
		if (!is_array($messageprops)) {
			return;
		}
		foreach ($mapping as $asprop => $mapiprop) {
			// Mappings also hold tags the object has no field for, like the html body
			if (!property_exists($message, $asprop)) {
				continue;
			}
			// Get long strings via openproperty
			if (propIsTooLarge($mapiprop, $messageprops)) {
				$messageprops[$mapiprop] = readMapiPropStream($mapimessage, $mapiprop);
			}

			if (isset($messageprops[$mapiprop])) {
				if (mapi_prop_type($mapiprop) == PT_BOOLEAN) {
					// Force to actual '0' or '1'
					if ($messageprops[$mapiprop]) {
						$message->{$asprop} = 1;
					}
					else {
						$message->{$asprop} = 0;
					}
				}
				else {
					// Special handling for PR_MESSAGE_FLAGS
					if ($mapiprop == PR_MESSAGE_FLAGS) {
						$message->{$asprop} = $messageprops[$mapiprop] & 1;
					} // only look at 'read' flag
					else {
						$message->{$asprop} = $messageprops[$mapiprop];
					}
				}
			}
		}
	}

	/**
	 * Wraps getPropIdsFromStrings() calls.
	 *
	 * @param mixed &$mapiprops
	 */
	private function getPropIdsFromStrings(&$mapiprops) {
		return getPropIdsFromStrings($this->store, $mapiprops);
	}

	/**
	 * Wraps mapi_getprops() calls.
	 *
	 * @param mixed $mapimessage
	 * @param mixed $mapiproperties
	 */
	protected function getProps($mapimessage, &$mapiproperties) {
		$mapiproperties = $this->getPropIdsFromStrings($mapiproperties);

		return mapi_getprops($mapimessage, $mapiproperties);
	}

	/**
	 * Normalize the given timestamp to the start of the day.
	 *
	 * @param long $timestamp
	 *
	 * @return long
	 */
	private function getDayStartOfTimestamp($timestamp) {
		return $timestamp - ($timestamp % (60 * 60 * 24));
	}

	/**
	 * Returns an SMTP address from an entry id.
	 *
	 * @param string $entryid
	 *
	 * @return string
	 */
	private function getSMTPAddressFromEntryID($entryid) {
		$addrbook = $this->getAddressbook();

		$mailuser = mapi_ab_openentry($addrbook, $entryid);
		if (!$mailuser) {
			return "";
		}

		$props = mapi_getprops($mailuser, [PR_ADDRTYPE, PR_SMTP_ADDRESS, PR_EMAIL_ADDRESS]);

		$addrtype = $props[PR_ADDRTYPE] ?? "";

		if (isset($props[PR_SMTP_ADDRESS])) {
			return $props[PR_SMTP_ADDRESS];
		}

		if ($addrtype == "SMTP" && isset($props[PR_EMAIL_ADDRESS])) {
			return $props[PR_EMAIL_ADDRESS];
		}

		return "";
	}

	/**
	 * Returns AB data from an entryid.
	 *
	 * @param string $entryid
	 *
	 * @return mixed
	 */
	private function getAbPropsFromEntryID($entryid) {
		$addrbook = $this->getAddressbook();
		$mailuser = mapi_ab_openentry($addrbook, $entryid);
		if ($mailuser) {
			return mapi_getprops($mailuser, [PR_DISPLAY_NAME, PR_ADDRTYPE, PR_SMTP_ADDRESS, PR_EMAIL_ADDRESS]);
		}

		SLog::Write(LOGLEVEL_ERROR, sprintf("MAPIProvider->getAbPropsFromEntryID(): Unable to get mailuser (0x%X)", mapi_last_hresult()));

		return false;
	}

	/**
	 * Builds a displayname from several separated values.
	 *
	 * @param SyncContact $contact
	 *
	 * @return string
	 */
	private function composeDisplayName(&$contact) {
		// Set display name and subject to a combined value of firstname and lastname
		$cname = (isset($contact->prefix)) ? $contact->prefix . " " : "";
		$cname .= $contact->firstname;
		$cname .= (isset($contact->middlename)) ? " " . $contact->middlename : "";
		$cname .= " " . $contact->lastname;
		$cname .= (isset($contact->suffix)) ? " " . $contact->suffix : "";

		return trim($cname);
	}

	/**
	 * Sets all dependent properties for an email address.
	 *
	 * @param string $emailAddress
	 * @param string $displayName
	 * @param int    $cnt
	 * @param array  &$props
	 * @param array  &$properties
	 * @param array  &$nremails
	 * @param int    &$abprovidertype
	 */
	private function setEmailAddress($emailAddress, $displayName, $cnt, &$props, &$properties, &$nremails, &$abprovidertype) {
		if (isset($emailAddress)) {
			$name = $displayName ?? $emailAddress;

			$props[$properties["emailaddress{$cnt}"]] = $emailAddress;
			$props[$properties["emailaddressdemail{$cnt}"]] = $emailAddress;
			$props[$properties["emailaddressdname{$cnt}"]] = $name;
			$props[$properties["emailaddresstype{$cnt}"]] = "SMTP";
			$props[$properties["emailaddressentryid{$cnt}"]] = mapi_createoneoff($name, "SMTP", $emailAddress);
			$nremails[] = $cnt - 1;
			$abprovidertype |= 2 ^ ($cnt - 1);
		}
	}

	/**
	 * Sets the properties for an address string.
	 *
	 * @param string $type        which address is being set
	 * @param string $city
	 * @param string $country
	 * @param string $postalcode
	 * @param string $state
	 * @param string $street
	 * @param array  &$props
	 * @param array  &$properties
	 */
	private function setAddress($type, &$city, &$country, &$postalcode, &$state, &$street, &$props, &$properties) {
		if (isset($city)) {
			$props[$properties[$type . "city"]] = $city;
		}

		if (isset($country)) {
			$props[$properties[$type . "country"]] = $country;
		}

		if (isset($postalcode)) {
			$props[$properties[$type . "postalcode"]] = $postalcode;
		}

		if (isset($state)) {
			$props[$properties[$type . "state"]] = $state;
		}

		if (isset($street)) {
			$props[$properties[$type . "street"]] = $street;
		}

		// set composed address
		$address = Utils::BuildAddressString($street, $postalcode, $city, $state, $country);
		if ($address) {
			$props[$properties[$type . "address"]] = $address;
		}
	}

	/**
	 * Sets the properties for a mailing address.
	 *
	 * @param string $city
	 * @param string $country
	 * @param string $postalcode
	 * @param string $state
	 * @param string $street
	 * @param string $address
	 * @param array  &$props
	 * @param array  &$properties
	 */
	private function setMailingAddress($city, $country, $postalcode, $state, $street, $address, &$props, &$properties) {
		if (isset($city)) {
			$props[$properties["city"]] = $city;
		}
		if (isset($country)) {
			$props[$properties["country"]] = $country;
		}
		if (isset($postalcode)) {
			$props[$properties["postalcode"]] = $postalcode;
		}
		if (isset($state)) {
			$props[$properties["state"]] = $state;
		}
		if (isset($street)) {
			$props[$properties["street"]] = $street;
		}
		if (isset($address)) {
			$props[$properties["postaladdress"]] = $address;
		}
	}

	/**
	 * Sets data in a recurrence array.
	 *
	 * @param SyncObject $message
	 * @param array      &$recur
	 */
	private function setRecurrence($message, &$recur) {
		if (isset($message->complete)) {
			$recur["complete"] = $message->complete;
		}

		if (!isset($message->recurrence->interval)) {
			$message->recurrence->interval = 1;
		}

		// set the default value of numoccur
		$recur["numoccur"] = 0;
		// a place holder for recurrencetype property
		$recur["recurrencetype"] = 0;

		switch ($message->recurrence->type) {
			case 0:
				$recur["type"] = 10;
				if (isset($message->recurrence->dayofweek)) {
					$recur["subtype"] = 1;
				}
				else {
					$recur["subtype"] = 0;
				}

				$recur["everyn"] = $message->recurrence->interval * (60 * 24);
				$recur["recurrencetype"] = 1;
				break;

			case 1:
				$recur["type"] = 11;
				$recur["subtype"] = 1;
				$recur["everyn"] = $message->recurrence->interval;
				$recur["recurrencetype"] = 2;
				break;

			case 2:
				$recur["type"] = 12;
				$recur["subtype"] = 2;
				$recur["everyn"] = $message->recurrence->interval;
				$recur["recurrencetype"] = 3;
				break;

			case 3:
				$recur["type"] = 12;
				$recur["subtype"] = 3;
				$recur["everyn"] = $message->recurrence->interval;
				$recur["recurrencetype"] = 3;
				break;

			case 4:
				// mapi-header-php keeps the period of a yearly recurrence in years
				$recur["type"] = 13;
				$recur["subtype"] = 1;
				$recur["everyn"] = $message->recurrence->interval;
				$recur["recurrencetype"] = 4;
				break;

			case 5:
				$recur["type"] = 13;
				$recur["subtype"] = 2;
				$recur["everyn"] = $message->recurrence->interval;
				$recur["recurrencetype"] = 4;
				break;

			case 6:
				$recur["type"] = 13;
				$recur["subtype"] = 3;
				$recur["everyn"] = $message->recurrence->interval;
				$recur["recurrencetype"] = 4;
				break;
		}

		// "start" and "end" are in GMT when passing to class.recurrence
		$recur["end"] = $this->getDayStartOfTimestamp(0x7FFFFFFF); // Maximum GMT value for end by default

		if (isset($message->recurrence->until)) {
			$recur["term"] = 0x21;
			$recur["end"] = $message->recurrence->until;
		}
		elseif (isset($message->recurrence->occurrences)) {
			$recur["term"] = 0x22;
			$recur["numoccur"] = $message->recurrence->occurrences;
		}
		else {
			$recur["term"] = 0x23;
		}

		if (isset($message->recurrence->dayofweek)) {
			$recur["weekdays"] = $message->recurrence->dayofweek;
		}
		if (isset($message->recurrence->weekofmonth)) {
			$recur["nday"] = $message->recurrence->weekofmonth;
		}
		if (isset($message->recurrence->monthofyear)) {
			// MAPI stores months as the amount of minutes until the beginning of the month in a
			// non-leapyear. Why this is, is totally unclear.
			$monthminutes = [0, 44640, 84960, 129600, 172800, 217440, 260640, 305280, 348480, 393120, 437760, 480960];
			$recur["month"] = $monthminutes[$message->recurrence->monthofyear - 1];
		}
		if (isset($message->recurrence->dayofmonth)) {
			$recur["monthday"] = $message->recurrence->dayofmonth;
		}
	}

	/**
	 * Extracts the email address (mailbox@host) from an email address because
	 * some devices send email address as "Firstname Lastname" <email@me.com>.
	 *
	 *  @see http://developer.berlios.de/mantis/view.php?id=486
	 *
	 * @param string $email
	 *
	 * @return string or false on error
	 */
	private function extractEmailAddress($email) {
		if (!isset($this->zRFC822)) {
			$this->zRFC822 = new Mail_RFC822();
		}
		$parsedAddress = $this->zRFC822->parseAddressList($email);
		if (!isset($parsedAddress[0]->mailbox) || !isset($parsedAddress[0]->host)) {
			return false;
		}

		return $parsedAddress[0]->mailbox . '@' . $parsedAddress[0]->host;
	}

	/**
	 * Returns the message body for a required format.
	 *
	 * @param mixed      $mapimessage
	 * @param int        $bpReturnType
	 * @param SyncObject $message
	 *
	 * @return bool
	 */
	private function setMessageBodyForType($mapimessage, $bpReturnType, &$message) {
		$truncateHtmlSafe = false;
		// default value is PR_BODY
		$property = PR_BODY;

		switch ($bpReturnType) {
			case SYNC_BODYPREFERENCE_HTML:
				$property = PR_HTML;
				$truncateHtmlSafe = true;
				break;

			case SYNC_BODYPREFERENCE_MIME:
				$stat = $this->imtoinet($mapimessage, $message);
				if (isset($message->asbody)) {
					$message->asbody->type = $bpReturnType;
				}

				return $stat;
		}

		$stream = mapi_openproperty($mapimessage, $property, IID_IStream, 0, 0);
		if ($stream) {
			$stat = mapi_stream_stat($stream);
			$streamsize = $stat['cb'];
		}
		else {
			$streamsize = 0;
		}

		// set the properties according to supported AS version
		if (Request::GetProtocolVersion() >= 12.0) {
			$message->asbody = new SyncBaseBody();
			$message->asbody->type = $bpReturnType;
			$cpid = null;
			if ($bpReturnType == SYNC_BODYPREFERENCE_HTML) {
				$cpid = $message instanceof SyncMail ? $message->internetcpid : (mapi_getprops($mapimessage, [PR_INTERNET_CPID])[PR_INTERNET_CPID] ?? null);
			}
			if (isset($cpid)) {
				// if PR_HTML is UTF-8 we can stream it directly, else we have to convert to UTF-8 & wrap it
				if ($cpid == INTERNET_CPID_UTF8) {
					$message->asbody->data = MAPIStreamWrapper::Open($stream, $truncateHtmlSafe);
				}
				else {
					$body = $this->mapiReadStream($stream, $streamsize);
					$message->asbody->data = StringStreamWrapper::Open(MAPIUtils::ConvertHtmlToUtf8($cpid, $body), $truncateHtmlSafe);
					if ($message instanceof SyncMail) {
						$message->internetcpid = INTERNET_CPID_UTF8;
					}
				}
			}
			else {
				$message->asbody->data = MAPIStreamWrapper::Open($stream);
			}
			$message->asbody->estimatedDataSize = $streamsize;
		}
		else {
			$body = $this->mapiReadStream($stream, $streamsize);
			$message->body = str_replace("\n", "\r\n", str_replace("\r", "", $body));
			$message->bodysize = $streamsize;
			$message->bodytruncated = 0;
		}

		return true;
	}

	/**
	 * Reads from a mapi stream, if it's set. If not, returns an empty string.
	 *
	 * @param resource $stream
	 * @param int      $size
	 *
	 * @return string
	 */
	private function mapiReadStream($stream, $size) {
		if (!$stream || $size == 0) {
			return "";
		}

		return mapi_stream_read($stream, $size);
	}

	/**
	 * Build a filereference key by the clientid.
	 *
	 * @param mixed $mapimessage
	 * @param mixed $clientid
	 * @param mixed $entryid
	 * @param mixed $parentSourcekey
	 * @param mixed $exceptionBasedate
	 *
	 * @return false|string
	 */
	private function getFileReferenceForClientId($mapimessage, $clientid, $entryid = 0, $parentSourcekey = 0, $exceptionBasedate = 0) {
		if (!$entryid || !$parentSourcekey) {
			$props = mapi_getprops($mapimessage, [PR_ENTRYID, PR_PARENT_SOURCE_KEY]);
			if (!$entryid && isset($props[PR_ENTRYID])) {
				$entryid = bin2hex((string) $props[PR_ENTRYID]);
			}
			if (!$parentSourcekey && isset($props[PR_PARENT_SOURCE_KEY])) {
				$parentSourcekey = bin2hex((string) $props[PR_PARENT_SOURCE_KEY]);
			}
		}

		$attachtable = mapi_message_getattachmenttable($mapimessage);
		$rows = mapi_table_queryallrows($attachtable, [PR_EC_WA_ATTACHMENT_ID, PR_ATTACH_NUM]);
		foreach ($rows as $row) {
			if ($row[PR_EC_WA_ATTACHMENT_ID] == $clientid) {
				return sprintf("%s:%s:%s:%s", $entryid, $row[PR_ATTACH_NUM], $parentSourcekey, $exceptionBasedate);
			}
		}

		return false;
	}

	/**
	 * A wrapper for mapi_inetmapi_imtoinet function.
	 *
	 * @param mixed      $mapimessage
	 * @param SyncObject $message
	 *
	 * @return bool
	 */
	private function imtoinet($mapimessage, &$message) {
		$addrbook = $this->getAddressbook();
		$stream = mapi_inetmapi_imtoinet($this->session, $addrbook, $mapimessage, ['use_tnef' => -1, 'ignore_missing_attachments' => 1]);
		// is_resource($stream) returns false in PHP8
		if ($stream !== null && mapi_last_hresult() === ecSuccess) {
			$mstreamstat = mapi_stream_stat($stream);
			$streamsize = $mstreamstat["cb"];
			if (isset($streamsize)) {
				if (Request::GetProtocolVersion() >= 12.0) {
					if (!isset($message->asbody)) {
						$message->asbody = new SyncBaseBody();
					}
					$message->asbody->data = MAPIStreamWrapper::Open($stream);
					$message->asbody->estimatedDataSize = $streamsize;
					$message->asbody->truncated = 0;
				}
				else {
					$message->mimedata = MAPIStreamWrapper::Open($stream);
					$message->mimesize = $streamsize;
					$message->mimetruncated = 0;
				}
				unset($message->body, $message->bodytruncated);

				return true;
			}
		}
		SLog::Write(LOGLEVEL_ERROR, sprintf("MAPIProvider->imtoinet(): got no stream or content from mapi_inetmapi_imtoinet(): 0x%08X", mapi_last_hresult()));

		return false;
	}

	/**
	 * Returns the body preference type to send a message with.
	 *
	 * @param mixed             $mapimessage
	 * @param ContentParameters $contentparameters
	 *
	 * @return array|false the type and the BodyPreference options to apply,
	 *                     false if the client did not send a body preference
	 */
	private function getBodyPreferenceType($mapimessage, $contentparameters) {
		// get the available body preference types
		$bpTypes = $contentparameters->GetBodyPreference();
		if ($bpTypes === false) {
			return false;
		}
		SLog::Write(LOGLEVEL_DEBUG, sprintf("BodyPreference types: %s", implode(', ', $bpTypes)));
		// do not send mime data if the client requests it
		if (($contentparameters->GetMimeSupport() == SYNC_MIMESUPPORT_NEVER) && (($key = array_search(SYNC_BODYPREFERENCE_MIME, $bpTypes)) !== false)) {
			unset($bpTypes[$key]);
			SLog::Write(LOGLEVEL_DEBUG, sprintf("Remove mime body preference type because the device required no mime support. BodyPreference types: %s", implode(', ', $bpTypes)));
		}
		// get the best fitting preference type
		$bpReturnType = Utils::GetBodyPreferenceBestMatch($bpTypes);
		SLog::Write(LOGLEVEL_DEBUG, sprintf("GetBodyPreferenceBestMatch: %d", $bpReturnType));
		// do not add a type the device did not request to the saved body preferences
		$bpo = in_array($bpReturnType, $bpTypes) ? $contentparameters->BodyPreference($bpReturnType) : new BodyPreference();

		// Android Blackberry expects a full mime message for signed emails
		if ($bpReturnType != SYNC_BODYPREFERENCE_MIME && in_array(SYNC_BODYPREFERENCE_MIME, $bpTypes)) {
			$props = mapi_getprops($mapimessage, [PR_MESSAGE_CLASS]);
			if (isset($props[PR_MESSAGE_CLASS]) &&
					stripos((string) $props[PR_MESSAGE_CLASS], 'IPM.Note.SMIME.MultipartSigned') !== false) {
				SLog::Write(LOGLEVEL_DEBUG, sprintf("MAPIProvider->getBodyPreferenceType(): enforcing SYNC_BODYPREFERENCE_MIME type for a signed message"));
				$bpReturnType = SYNC_BODYPREFERENCE_MIME;
			}
		}

		return [$bpReturnType, $bpo];
	}

	/**
	 * Sets the message body.
	 *
	 * @param mixed             $mapimessage
	 * @param ContentParameters $contentparameters
	 * @param SyncObject        $message
	 * @param null|array|false  $bodyPreference    result of getBodyPreferenceType(), determined if null
	 */
	private function setMessageBody($mapimessage, $contentparameters, &$message, $bodyPreference = null) {
		if ($bodyPreference === null) {
			$bodyPreference = $this->getBodyPreferenceType($mapimessage, $contentparameters);
		}
		if ($bodyPreference !== false) {
			[$bpReturnType, $bpo] = $bodyPreference;
			SLog::Write(LOGLEVEL_DEBUG, sprintf("bpo: truncation size:'%d', allornone:'%d', preview:'%d'", $bpo->GetTruncationSize(), $bpo->GetAllOrNone(), $bpo->GetPreview()));

			$this->setMessageBodyForType($mapimessage, $bpReturnType, $message);
			// only set the truncation size data if device set it in request
			if ($bpo->GetTruncationSize() != false &&
					$bpReturnType != SYNC_BODYPREFERENCE_MIME &&
					$message->asbody->estimatedDataSize > $bpo->GetTruncationSize()
			) {
				// Truncated plaintext requests are used on iOS for the preview in the email list. All images and links should be removed.
				if ($bpReturnType == SYNC_BODYPREFERENCE_PLAIN) {
					SLog::Write(LOGLEVEL_DEBUG, "MAPIProvider->setMessageBody(): truncated plain-text body requested, stripping all links and images");
					// Get more data because of the filtering it's most probably going down in size. It's going to be truncated to the correct size below.
					$plainbody = stream_get_contents($message->asbody->data, $bpo->GetTruncationSize() * 5);
					$message->asbody->data = StringStreamWrapper::Open(preg_replace('/<http(s){0,1}:\/\/.*?>/i', '', $plainbody));
				}

				// truncate data stream
				ftruncate($message->asbody->data, $bpo->GetTruncationSize());
				$message->asbody->truncated = 1;
			}
			// set the preview or windows phones won't show the preview of an email
			if (Request::GetProtocolVersion() >= 14.0 && $bpo->GetPreview()) {
				$message->asbody->preview = Utils::Utf8_truncate(readMapiPropStream($mapimessage, PR_BODY), $bpo->GetPreview());
			}
		}
		else {
			// Override 'body' for truncation
			$truncsize = Utils::GetTruncSize($contentparameters->GetTruncation());
			$this->setMessageBodyForType($mapimessage, SYNC_BODYPREFERENCE_PLAIN, $message);

			if ($message->bodysize > $truncsize) {
				$message->body = Utils::Utf8_truncate($message->body, $truncsize);
				$message->bodytruncated = 1;
			}

			if (!isset($message->body) || strlen($message->body) == 0) {
				$message->body = " ";
			}

			if ($contentparameters->GetMimeSupport() == SYNC_MIMESUPPORT_ALWAYS) {
				// set the html body for iphone in AS 2.5 version
				$this->imtoinet($mapimessage, $message);
			}
		}
	}

	/**
	 * Sets properties for an email message.
	 *
	 * @param mixed    $mapimessage
	 * @param SyncMail $message
	 */
	private function setFlag($mapimessage, &$message) {
		// do nothing if protocol version is lower than 12.0 as flags haven't been defined before
		if (Request::GetProtocolVersion() < 12.0) {
			return;
		}

		$message->flag = new SyncMailFlags();

		$this->getPropsFromMAPI($message->flag, $mapimessage, MAPIMapping::GetMailFlagsMapping());
	}

	/**
	 * Deletes the RTF body of a MAPI message if the device sent a plain or
	 * HTML body. gromox keeps a native RTF body (e.g. written by Outlook)
	 * when PR_BODY or PR_HTML are set, so Outlook would still show the old
	 * body after it was changed or cleared on the device.
	 *
	 * @param mixed $mapimessage
	 * @param array $props       properties to be saved
	 * @param array $mapping     properties of the item type, with "body" and "html"
	 */
	private function deleteStaleRtf($mapimessage, $props, $mapping) {
		$html = isset($mapping["html"]) && isset($props[$mapping["html"]]);
		if (isset($props[$mapping["body"]]) || $html) {
			mapi_deleteprops($mapimessage, [PR_RTF_COMPRESSED]);
		}
	}

	/**
	 * Sets information from SyncBaseBody type for a MAPI message.
	 *
	 * @param SyncBaseBody $asbody
	 * @param array        $props
	 * @param array        $appointmentprops
	 */
	private function setASbody($asbody, &$props, $appointmentprops) {
		// data is a stream, an empty one results in an empty body
		if (isset($asbody->type, $asbody->data)) {
			switch ($asbody->type) {
				case SYNC_BODYPREFERENCE_PLAIN:
				default:
					// set plain body if the type is not in valid range
					$props[$appointmentprops["body"]] = stream_get_contents($asbody->data);
					break;

				case SYNC_BODYPREFERENCE_HTML:
					$props[$appointmentprops["html"]] = stream_get_contents($asbody->data);
					// the device sends UTF-8
					$props[PR_INTERNET_CPID] = INTERNET_CPID_UTF8;
					break;

				case SYNC_BODYPREFERENCE_MIME:
					break;
			}
		}
		else {
			SLog::Write(LOGLEVEL_DEBUG, "MAPIProvider->setASbody either type or data are not set. Setting to empty body");
			$props[$appointmentprops["body"]] = "";
		}
	}

	/**
	 * Sets attachments from an email message to a SyncObject.
	 *
	 * @param mixed      $mapimessage
	 * @param SyncObject $message
	 * @param string     $entryid
	 * @param string     $parentSourcekey
	 * @param mixed      $exceptionBasedate
	 */
	private function setAttachment($mapimessage, &$message, $entryid, $parentSourcekey, $exceptionBasedate = 0) {
		// Add attachments
		$attachtable = mapi_message_getattachmenttable($mapimessage);
		$rows = mapi_table_queryallrows($attachtable, [PR_ATTACH_NUM]);

		foreach ($rows as $row) {
			if (isset($row[PR_ATTACH_NUM])) {
				if (Request::GetProtocolVersion() >= 12.0) {
					$attach = new SyncBaseAttachment();
				}
				else {
					$attach = new SyncAttachment();
				}

				$mapiattach = mapi_message_openattach($mapimessage, $row[PR_ATTACH_NUM]);
				$attachprops = mapi_getprops($mapiattach, [PR_ATTACH_LONG_FILENAME, PR_ATTACH_FILENAME, PR_ATTACHMENT_HIDDEN, PR_ATTACH_CONTENT_ID, PR_ATTACH_CONTENT_ID_A, PR_ATTACH_CONTENT_LOCATION, PR_ATTACH_MIME_TAG, PR_ATTACH_METHOD, PR_DISPLAY_NAME, PR_ATTACH_SIZE, PR_ATTACH_FLAGS]);
				if (isset($attachprops[PR_ATTACH_MIME_TAG]) && str_contains(strtolower((string) $attachprops[PR_ATTACH_MIME_TAG]), 'signed')) {
					continue;
				}

				// the displayname is handled equally for all AS versions
				$attach->displayname = $attachprops[PR_ATTACH_LONG_FILENAME] ?? $attachprops[PR_ATTACH_FILENAME] ?? $attachprops[PR_DISPLAY_NAME] ?? "attachment.bin";
				// fix attachment name in case of inline images
				if (($attach->displayname == "inline.txt" && isset($attachprops[PR_ATTACH_MIME_TAG])) ||
						(substr_compare((string) $attach->displayname, "attachment", 0, 10, true) === 0 && substr_compare((string) $attach->displayname, ".dat", -4, 4, true) === 0)) {
					$mimetype = $attachprops[PR_ATTACH_MIME_TAG] ?? 'application/octet-stream';
					$mime = explode("/", (string) $mimetype);

					if (count($mime) == 2 && $mime[0] == "image") {
						$attach->displayname = "inline." . $mime[1];
					}
				}

				// set AS version specific parameters
				if (Request::GetProtocolVersion() >= 12.0) {
					$attach->filereference = sprintf("%s:%s:%s:%s", $entryid, $row[PR_ATTACH_NUM], $parentSourcekey, $exceptionBasedate);
					$attach->method = $attachprops[PR_ATTACH_METHOD] ?? ATTACH_BY_VALUE;

					// if displayname does not have the eml extension for embedde messages, android and WP devices won't open it
					if ($attach->method == ATTACH_EMBEDDED_MSG) {
						if (strtolower(substr((string) $attach->displayname, -4)) != '.eml') {
							$attach->displayname .= '.eml';
						}
					}
					// android devices require attachment size in order to display an attachment properly
					if (!isset($attachprops[PR_ATTACH_SIZE])) {
						$stream = mapi_openproperty($mapiattach, PR_ATTACH_DATA_BIN, IID_IStream, 0, 0);
						// It's not possible to open some (embedded only?) messages, so we need to open the attachment object itself to get the data
						if (mapi_last_hresult()) {
							$embMessage = mapi_attach_openobj($mapiattach);
							$addrbook = $this->getAddressbook();
							$stream = mapi_inetmapi_imtoinet($this->session, $addrbook, $embMessage, ['use_tnef' => -1]);
						}
						$stat = mapi_stream_stat($stream);
						$attach->estimatedDataSize = $stat['cb'];
					}
					else {
						$attach->estimatedDataSize = $attachprops[PR_ATTACH_SIZE];
					}

					if (isset($attachprops[PR_ATTACH_CONTENT_ID]) && $attachprops[PR_ATTACH_CONTENT_ID]) {
						$attach->contentid = $attachprops[PR_ATTACH_CONTENT_ID];
					}

					if (!isset($attach->contentid) && isset($attachprops[PR_ATTACH_CONTENT_ID_A]) && $attachprops[PR_ATTACH_CONTENT_ID_A]) {
						$attach->contentid = $attachprops[PR_ATTACH_CONTENT_ID_A];
					}

					if (isset($attachprops[PR_ATTACH_CONTENT_LOCATION]) && $attachprops[PR_ATTACH_CONTENT_LOCATION]) {
						$attach->contentlocation = $attachprops[PR_ATTACH_CONTENT_LOCATION];
					}

					if (isset($attachprops[PR_ATTACHMENT_HIDDEN]) && $attachprops[PR_ATTACHMENT_HIDDEN]) {
						$attach->isinline = 1;
					}

					if (isset($attach->contentid, $attachprops[PR_ATTACH_FLAGS]) && $attachprops[PR_ATTACH_FLAGS] & 4) {
						$attach->isinline = 1;
					}

					if (!isset($message->asattachments)) {
						$message->asattachments = [];
					}

					array_push($message->asattachments, $attach);
				}
				else {
					$attach->attsize = $attachprops[PR_ATTACH_SIZE];
					$attach->attname = sprintf("%s:%s:%s", $entryid, $row[PR_ATTACH_NUM], $parentSourcekey);
					if (!isset($message->attachments)) {
						$message->attachments = [];
					}

					array_push($message->attachments, $attach);
				}
			}
		}
	}

	/**
	 * Update attachments of a mapimessage based on asattachments received.
	 *
	 * @param mixed      $mapimessage
	 * @param array      $asattachments
	 * @param SyncObject $response
	 *
	 * @throws StatusException
	 */
	public function editAttachments($mapimessage, $asattachments, &$response) {
		foreach ($asattachments as $att) {
			// new attachment to be saved
			if ($att instanceof SyncBaseAttachmentAdd) {
				if (!isset($att->content)) {
					SLog::Write(LOGLEVEL_WARN, sprintf("MAPIProvider->editAttachments(): Ignoring attachment %s to be added as it has no content: %s", $att->clientid, $att->displayname));

					continue;
				}

				SLog::Write(LOGLEVEL_DEBUG, sprintf("MAPIProvider->editAttachments(): Saving attachment %s with name: %s", $att->clientid, $att->displayname));
				// only create if the attachment does not already exist
				if ($this->getFileReferenceForClientId($mapimessage, $att->clientid, 0, 0) === false) {
					$props = [
						PR_ATTACH_LONG_FILENAME => $att->displayname,
						PR_DISPLAY_NAME => $att->displayname,
						PR_ATTACH_METHOD => $att->method ?? ATTACH_BY_VALUE,
						PR_ATTACH_DATA_BIN => "",
						PR_ATTACHMENT_HIDDEN => false,
						PR_ATTACH_EXTENSION => pathinfo((string) $att->displayname, PATHINFO_EXTENSION),
						PR_EC_WA_ATTACHMENT_ID => $att->clientid,
					];
					if (!empty($att->contenttype)) {
						$props[PR_ATTACH_MIME_TAG] = $att->contenttype;
					}
					if (!empty($att->contentid)) {
						$props[PR_ATTACH_CONTENT_ID] = $att->contentid;
					}
					if (!empty($att->contentlocation)) {
						$props[PR_ATTACH_CONTENT_LOCATION] = $att->contentlocation;
					}

					$attachment = mapi_message_createattach($mapimessage);
					mapi_setprops($attachment, $props);

					// Stream the file to the PR_ATTACH_DATA_BIN property
					writeMapiPropStream($attachment, PR_ATTACH_DATA_BIN, stream_get_contents($att->content));
					mapi_savechanges($attachment);
				}
				if (!isset($response->asattachments)) {
					$response->asattachments = [];
				}
				// respond linking the clientid with the newly created filereference
				$attResp = new SyncBaseAttachment();
				$attResp->clientid = $att->clientid;
				$attResp->filereference = $this->getFileReferenceForClientId($mapimessage, $att->clientid, 0, 0);
				$response->asattachments[] = $attResp;
				$response->hasResponse = true;
			}
			// attachment to be removed
			elseif ($att instanceof SyncBaseAttachmentDelete) {
				$fileref = explode(":", (string) $att->filereference);
				if (!isset($messageEntryid)) {
					$messageprops = mapi_getprops($mapimessage, [PR_ENTRYID]);
					$messageEntryid = isset($messageprops[PR_ENTRYID]) ? bin2hex((string) $messageprops[PR_ENTRYID]) : "";
				}
				// the file reference has to point to an attachment of this message, not of an exception
				if (count($fileref) != 4 || strcasecmp($fileref[0], $messageEntryid) != 0 || !ctype_digit($fileref[1]) || !empty($fileref[3])) {
					throw new StatusException(sprintf("MAPIProvider->editAttachments(): attachment '%s' to be deleted does not belong to this message", $att->filereference), SYNC_STATUS_CLIENTSERVERCONVERSATIONERROR);
				}
				SLog::Write(LOGLEVEL_DEBUG, sprintf("MAPIProvider->editAttachments(): Deleting attachment with num: %s", $fileref[1]));
				mapi_message_deleteattach($mapimessage, (int) $fileref[1]);
			}
		}
	}

	/**
	 * Sets information from SyncLocation type for a MAPI message.
	 *
	 * @param SyncBaseBody $aslocation
	 * @param array        $props
	 * @param array        $appointmentprops
	 */
	private function setASlocation($aslocation, &$props, $appointmentprops) {
		$fullAddress = "";
		if ($aslocation->street || $aslocation->city || $aslocation->state || $aslocation->country || $aslocation->postalcode) {
			$fullAddress = $aslocation->street . ", " . $aslocation->city . "-" . $aslocation->state . "," . $aslocation->country . "," . $aslocation->postalcode;
		}

		// Determine which data to use as DisplayName. This is also set to the traditional location property for backwards compatibility (this is currently displayed in OL).
		$useStreet = false;
		if ($aslocation->displayname) {
			$props[$appointmentprops["location"]] = $aslocation->displayname;
		}
		elseif ($aslocation->street) {
			$useStreet = true;
			$props[$appointmentprops["location"]] = $fullAddress;
		}
		elseif ($aslocation->city) {
			$props[$appointmentprops["location"]] = $aslocation->city;
		}
		else {
			$props[$appointmentprops["location"]] = "";
		}
		$loc = [];
		$loc["DisplayName"] = ($useStreet) ? $aslocation->street : $props[$appointmentprops["location"]];
		$loc["LocationAnnotation"] = $aslocation->annotation ?: "";
		$loc["LocationSource"] = "None";
		$loc["Unresolved"] = ($aslocation->locationuri) ? false : true;
		$loc["LocationUri"] = $aslocation->locationuri ?? "";
		$loc["Latitude"] = ($aslocation->latitude) ? floatval($aslocation->latitude) : null;
		$loc["Longitude"] = ($aslocation->longitude) ? floatval($aslocation->longitude) : null;
		$loc["Altitude"] = ($aslocation->altitude) ? floatval($aslocation->altitude) : null;
		$loc["Accuracy"] = ($aslocation->accuracy) ? floatval($aslocation->accuracy) : null;
		$loc["AltitudeAccuracy"] = ($aslocation->altitudeaccuracy) ? floatval($aslocation->altitudeaccuracy) : null;
		$loc["LocationStreet"] = $aslocation->street ?? "";
		$loc["LocationCity"] = $aslocation->city ?? "";
		$loc["LocationState"] = $aslocation->state ?? "";
		$loc["LocationCountry"] = $aslocation->country ?? "";
		$loc["LocationPostalCode"] = $aslocation->postalcode ?? "";
		$loc["LocationFullAddress"] = $fullAddress;

		$props[$appointmentprops["locations"]] = json_encode([$loc], JSON_UNESCAPED_UNICODE);
	}

	/**
	 * Gets information from a MAPI message and applies it to a SyncLocation object.
	 *
	 * @param mixed      $mapimessage
	 * @param SyncObject $aslocation
	 * @param array      $appointmentprops
	 */
	private function getASlocation($mapimessage, &$aslocation, $appointmentprops) {
		$props = mapi_getprops($mapimessage, [$appointmentprops["locations"], $appointmentprops["location"]]);
		// set the old location as displayname - this is also the "correct" approach if there is more than one location in the "locations" property json
		if (isset($props[$appointmentprops["location"]])) {
			$aslocation->displayname = $props[$appointmentprops["location"]];
		}

		if (isset($props[$appointmentprops["locations"]])) {
			$loc = json_decode((string) $props[$appointmentprops["locations"]], true);
			// a location changed by a client not knowing the locations is used alone
			if (is_array($loc) && count($loc) == 1 && (empty($aslocation->displayname) ||
					in_array($aslocation->displayname, [$loc[0]['DisplayName'] ?? null, $loc[0]['LocationFullAddress'] ?? null], true))) {
				$l = $loc[0];
				if (!empty($l['DisplayName'])) {
					$aslocation->displayname = $l['DisplayName'];
				}
				if (!empty($l['LocationAnnotation'])) {
					$aslocation->annotation = $l['LocationAnnotation'];
				}
				if (!empty($l['LocationStreet'])) {
					$aslocation->street = $l['LocationStreet'];
				}
				if (!empty($l['LocationCity'])) {
					$aslocation->city = $l['LocationCity'];
				}
				if (!empty($l['LocationState'])) {
					$aslocation->state = $l['LocationState'];
				}
				if (!empty($l['LocationCountry'])) {
					$aslocation->country = $l['LocationCountry'];
				}
				if (!empty($l['LocationPostalCode'])) {
					$aslocation->postalcode = $l['LocationPostalCode'];
				}
				if (isset($l['Latitude']) && is_numeric($l['Latitude'])) {
					$aslocation->latitude = floatval($l['Latitude']);
				}
				if (isset($l['Longitude']) && is_numeric($l['Longitude'])) {
					$aslocation->longitude = floatval($l['Longitude']);
				}
				if (isset($l['Accuracy']) && is_numeric($l['Accuracy'])) {
					$aslocation->accuracy = floatval($l['Accuracy']);
				}
				if (isset($l['Altitude']) && is_numeric($l['Altitude'])) {
					$aslocation->altitude = floatval($l['Altitude']);
				}
				if (isset($l['AltitudeAccuracy']) && is_numeric($l['AltitudeAccuracy'])) {
					$aslocation->altitudeaccuracy = floatval($l['AltitudeAccuracy']);
				}
				if (!empty($l['LocationUri'])) {
					$aslocation->locationuri = $l['LocationUri'];
				}
			}
		}
	}

	/**
	 * Get MAPI addressbook object.
	 *
	 * @return MAPIAddressbook object to be used with mapi_ab_* or false on failure
	 */
	private function getAddressbook() {
		if (isset($this->addressbook) && $this->addressbook) {
			return $this->addressbook;
		}
		$this->addressbook = mapi_openaddressbook($this->session);
		$result = mapi_last_hresult();
		if ($result && $this->addressbook === false) {
			SLog::Write(LOGLEVEL_ERROR, sprintf("MAPIProvider->getAddressbook error opening addressbook 0x%X", $result));

			return false;
		}

		return $this->addressbook;
	}

	/**
	 * Gets the required store properties.
	 *
	 * @return array
	 */
	public function GetStoreProps() {
		if (!isset($this->storeProps) || empty($this->storeProps)) {
			SLog::Write(LOGLEVEL_DEBUG, "MAPIProvider->GetStoreProps(): Getting store properties.");
			$this->storeProps = mapi_getprops($this->store, [PR_IPM_SUBTREE_ENTRYID, PR_IPM_OUTBOX_ENTRYID, PR_IPM_WASTEBASKET_ENTRYID, PR_IPM_SENTMAIL_ENTRYID, PR_ENTRYID, PR_IPM_PUBLIC_FOLDERS_ENTRYID, PR_IPM_FAVORITES_ENTRYID, PR_MAILBOX_OWNER_ENTRYID]);
			// make sure all properties are set
			if (!isset($this->storeProps[PR_IPM_WASTEBASKET_ENTRYID])) {
				$this->storeProps[PR_IPM_WASTEBASKET_ENTRYID] = false;
			}
			if (!isset($this->storeProps[PR_IPM_SENTMAIL_ENTRYID])) {
				$this->storeProps[PR_IPM_SENTMAIL_ENTRYID] = false;
			}
			if (!isset($this->storeProps[PR_IPM_OUTBOX_ENTRYID])) {
				$this->storeProps[PR_IPM_OUTBOX_ENTRYID] = false;
			}
			if (!isset($this->storeProps[PR_IPM_PUBLIC_FOLDERS_ENTRYID])) {
				$this->storeProps[PR_IPM_PUBLIC_FOLDERS_ENTRYID] = false;
			}
		}

		return $this->storeProps;
	}

	/**
	 * Gets the required inbox properties.
	 *
	 * @return array
	 */
	public function GetInboxProps() {
		if (!isset($this->inboxProps) || empty($this->inboxProps)) {
			SLog::Write(LOGLEVEL_DEBUG, "MAPIProvider->GetInboxProps(): Getting inbox properties.");
			$this->inboxProps = [];
			$inbox = mapi_msgstore_getreceivefolder($this->store);
			if ($inbox) {
				$this->inboxProps = mapi_getprops($inbox, [PR_ENTRYID, PR_IPM_DRAFTS_ENTRYID, PR_IPM_TASK_ENTRYID, PR_IPM_APPOINTMENT_ENTRYID, PR_IPM_CONTACT_ENTRYID, PR_IPM_NOTE_ENTRYID, PR_IPM_JOURNAL_ENTRYID]);
				// make sure all properties are set
				if (!isset($this->inboxProps[PR_ENTRYID])) {
					$this->inboxProps[PR_ENTRYID] = false;
				}
				if (!isset($this->inboxProps[PR_IPM_DRAFTS_ENTRYID])) {
					$this->inboxProps[PR_IPM_DRAFTS_ENTRYID] = false;
				}
				if (!isset($this->inboxProps[PR_IPM_TASK_ENTRYID])) {
					$this->inboxProps[PR_IPM_TASK_ENTRYID] = false;
				}
				if (!isset($this->inboxProps[PR_IPM_APPOINTMENT_ENTRYID])) {
					$this->inboxProps[PR_IPM_APPOINTMENT_ENTRYID] = false;
				}
				if (!isset($this->inboxProps[PR_IPM_CONTACT_ENTRYID])) {
					$this->inboxProps[PR_IPM_CONTACT_ENTRYID] = false;
				}
				if (!isset($this->inboxProps[PR_IPM_NOTE_ENTRYID])) {
					$this->inboxProps[PR_IPM_NOTE_ENTRYID] = false;
				}
				if (!isset($this->inboxProps[PR_IPM_JOURNAL_ENTRYID])) {
					$this->inboxProps[PR_IPM_JOURNAL_ENTRYID] = false;
				}
			}
		}

		return $this->inboxProps;
	}

	/**
	 * Gets the required store root properties.
	 *
	 * @return array
	 */
	private function getRootProps() {
		if (!isset($this->rootProps)) {
			$root = mapi_msgstore_openentry($this->store);
			$this->rootProps = mapi_getprops($root, [PR_IPM_APPOINTMENT_ENTRYID, PR_IPM_CONTACT_ENTRYID, PR_IPM_DRAFTS_ENTRYID, PR_IPM_JOURNAL_ENTRYID, PR_IPM_NOTE_ENTRYID, PR_IPM_TASK_ENTRYID, PR_ADDITIONAL_REN_ENTRYIDS, PR_ADDITIONAL_REN_ENTRYIDS_EX]);
		}

		return $this->rootProps;
	}

	/**
	 * Returns an array with entryids of some special folders.
	 *
	 * @return array
	 */
	private function getSpecialFoldersData() {
		// The persist data of an entry in PR_ADDITIONAL_REN_ENTRYIDS_EX consists of:
		//      PersistId - e.g. RSF_PID_SUGGESTED_CONTACTS (2 bytes)
		//      DataElementsSize - size of DataElements field (2 bytes)
		//      DataElements - array of PersistElement structures (variable size)
		//          PersistElement Structure consists of
		//              ElementID - e.g. RSF_ELID_ENTRYID (2 bytes)
		//              ElementDataSize - size of ElementData (2 bytes)
		//              ElementData - The data for the special folder identified by the PersistID (variable size)
		if (empty($this->specialFoldersData)) {
			$this->specialFoldersData = [];
			$rootProps = $this->getRootProps();
			if (isset($rootProps[PR_ADDITIONAL_REN_ENTRYIDS_EX])) {
				$persistData = $rootProps[PR_ADDITIONAL_REN_ENTRYIDS_EX];
				while (strlen($persistData) > 0) {
					// PERSIST_SENTINEL marks the end of the persist data
					if (strlen($persistData) == 4 && intval($persistData) == PERSIST_SENTINEL) {
						break;
					}
					if (strlen($persistData) < 8) {
						SLog::Write(LOGLEVEL_INFO, "MAPIProvider->getSpecialFoldersData(): persistent data is truncated");

						break;
					}
					$unpackedData = unpack("vdataSize/velementID/velDataSize", substr($persistData, 2, 6));
					if (isset($unpackedData['dataSize'], $unpackedData['elementID']) && $unpackedData['elementID'] == RSF_ELID_ENTRYID && isset($unpackedData['elDataSize'])) {
						$this->specialFoldersData[] = substr($persistData, 8, $unpackedData['elDataSize']);
						// Add PersistId and DataElementsSize lengths to the data size as they're not part of it
						$persistData = substr($persistData, $unpackedData['dataSize'] + 4);
					}
					else {
						SLog::Write(LOGLEVEL_INFO, "MAPIProvider->getSpecialFoldersData(): persistent data is not valid");
						break;
					}
				}
			}
		}

		return $this->specialFoldersData;
	}

	/**
	 * Extracts email address from PR_SEARCH_KEY property if possible.
	 *
	 * @param string $searchKey
	 *
	 * @return string
	 */
	private function getEmailAddressFromSearchKey($searchKey) {
		if (str_contains($searchKey, ':') && str_contains($searchKey, '@')) {
			SLog::Write(LOGLEVEL_INFO, "MAPIProvider->getEmailAddressFromSearchKey(): fall back to PR_SEARCH_KEY or PR_SENT_REPRESENTING_SEARCH_KEY to resolve user and get email address");

			return trim(strtolower(explode(':', $searchKey)[1]));
		}

		return "";
	}

	/**
	 * Returns categories for a message.
	 *
	 * @param binary $parentsourcekey
	 * @param binary $sourcekey
	 *
	 * @return array or false on failure
	 */
	public function GetMessageCategories($parentsourcekey, $sourcekey) {
		$entryid = mapi_msgstore_entryidfromsourcekey($this->store, $parentsourcekey, $sourcekey);
		if (!$entryid) {
			SLog::Write(LOGLEVEL_INFO, sprintf("MAPIProvider->GetMessageCategories(): Couldn't retrieve message, sourcekey: '%s', parentsourcekey: '%s'", bin2hex($sourcekey), bin2hex($parentsourcekey)));

			return false;
		}
		$mapimessage = mapi_msgstore_openentry($this->store, $entryid);
		$emailMapping = MAPIMapping::GetEmailMapping();
		$emailMapping = ["categories" => $emailMapping["categories"]];
		$messageCategories = $this->getProps($mapimessage, $emailMapping);
		if (isset($messageCategories[$emailMapping["categories"]]) && is_array($messageCategories[$emailMapping["categories"]])) {
			return $messageCategories[$emailMapping["categories"]];
		}

		return false;
	}

	/**
	 * Adds recipients to the newRecipients array.
	 *
	 * @param array $recip
	 * @param int   $type
	 * @param array $newRecipients
	 */
	private function addRecips(array $recip, int $type, array &$newRecipients) {
		if (!empty($recip) && is_array($recip)) {
			$emails = $recip;
			// Recipients should be comma separated, but android devices separate
			// them with semicolon, hence the additional processing
			if (count($recip) === 1 && str_contains($recip[0], ';')) {
				$emails = explode(';', $recip[0]);
			}

			foreach ($emails as $email) {
				$extEmail = $this->extractEmailAddress($email);
				if ($extEmail !== false) {
					$r = $this->createMapiRecipient($extEmail, $type);
					$newRecipients[] = $r;
				}
			}
		}
	}

	/**
	 * Creates a MAPI recipient to use with mapi_message_modifyrecipients().
	 *
	 * @param string $email
	 * @param int    $type
	 *
	 * @return array
	 */
	private function createMapiRecipient($email, $type) {
		// Open address book for user resolve
		$addrbook = $this->getAddressbook();
		$recip = [];
		$recip[PR_EMAIL_ADDRESS] = $email;
		$recip[PR_SMTP_ADDRESS] = $email;

		// lookup information in GAB if possible so we have up-to-date name for given address
		$userinfo = [[PR_DISPLAY_NAME => $recip[PR_EMAIL_ADDRESS]]];
		$userinfo = mapi_ab_resolvename($addrbook, $userinfo, EMS_AB_ADDRESS_LOOKUP);
		if (mapi_last_hresult() == NOERROR) {
			$recip[PR_DISPLAY_NAME] = $userinfo[0][PR_DISPLAY_NAME];
			$recip[PR_EMAIL_ADDRESS] = $userinfo[0][PR_EMAIL_ADDRESS];
			$recip[PR_SEARCH_KEY] = $userinfo[0][PR_SEARCH_KEY];
			$recip[PR_ADDRTYPE] = $userinfo[0][PR_ADDRTYPE];
			$recip[PR_ENTRYID] = $userinfo[0][PR_ENTRYID];
			$recip[PR_RECIPIENT_TYPE] = $type;
		}
		else {
			$recip[PR_DISPLAY_NAME] = $email;
			$recip[PR_SEARCH_KEY] = "SMTP:" . $recip[PR_EMAIL_ADDRESS] . "\0";
			$recip[PR_ADDRTYPE] = "SMTP";
			$recip[PR_RECIPIENT_TYPE] = $type;
			$recip[PR_ENTRYID] = mapi_createoneoff($recip[PR_DISPLAY_NAME], $recip[PR_ADDRTYPE], $recip[PR_EMAIL_ADDRESS]);
		}

		return $recip;
	}

	/**
	 * Gathers the types of recipients to be removed.
	 *
	 * @param array $typesToRemove
	 * @param array $origRecips
	 * @param array $removeRecipients
	 */
	private function removeRecips(array $typesToRemove, array $origRecips, array &$removeRecipients) {
		foreach ($origRecips as $origRecip) {
			if (in_array($origRecip[PR_RECIPIENT_TYPE], $typesToRemove)) {
				$removeRecipients[] = $origRecip;
			}
		}
	}

	/**
	 * Submits a message for sending.
	 *
	 * A copy of the message is submitted from the outbox, the message itself
	 * is not changed, so a draft is kept if the submission fails.
	 *
	 * @throws StatusException
	 */
	public function SubmitMessage(mixed $store = null, mixed $mapimessage = null): bool {
		if ($mapimessage === null) {
			throw new StatusException("MAPIProvider->SubmitMessage(): mapimessage must not be null", SYNC_COMMONSTATUS_MAILSUBMISSIONFAILED);
		}
		if ($store === null) {
			$store = $this->store;
		}

		// a mail without or with an invalid recipient can not be sent
		$recipienttable = mapi_message_getrecipienttable($mapimessage);
		$recipients = $recipienttable ? mapi_table_queryallrows($recipienttable, [PR_ADDRTYPE, PR_EMAIL_ADDRESS, PR_SMTP_ADDRESS]) : false;
		if ($recipients === false) {
			throw new StatusException(sprintf("MAPIProvider->SubmitMessage(): the recipients could not be read: 0x%X", mapi_last_hresult()), SYNC_COMMONSTATUS_MAILSUBMISSIONFAILED);
		}
		if (empty($recipients)) {
			throw new StatusException("MAPIProvider->SubmitMessage(): the message has no recipients", SYNC_COMMONSTATUS_INVALIDRECIPIENTS);
		}
		foreach ($recipients as $recipient) {
			$smtp = $recipient[PR_SMTP_ADDRESS] ?? null;
			if ($smtp === null && isset($recipient[PR_ADDRTYPE]) && $recipient[PR_ADDRTYPE] == "SMTP") {
				$smtp = $recipient[PR_EMAIL_ADDRESS] ?? "";
			}
			if ($smtp !== null && filter_var($smtp, FILTER_VALIDATE_EMAIL) === false) {
				throw new StatusException(sprintf("MAPIProvider->SubmitMessage(): the recipient address '%s' is invalid", $smtp), SYNC_COMMONSTATUS_INVALIDRECIPIENTS);
			}
		}

		$outbox = $out = false;
		$hr = NOERROR;

		try {
			// without exceptions enabled in php-mapi a failed call returns false
			$storeProps = $this->GetStoreProps();
			$outbox = isset($storeProps[PR_IPM_OUTBOX_ENTRYID]) ? mapi_msgstore_openentry($store, $storeProps[PR_IPM_OUTBOX_ENTRYID]) : false;
			$out = $outbox ? mapi_folder_createmessage($outbox) : false;
			$ok = $out && mapi_copyto($mapimessage, [], [], $out, 0);
			// move the sent mail to the sent items folder
			if ($ok && !empty($storeProps[PR_IPM_SENTMAIL_ENTRYID])) {
				$ok = mapi_setprops($out, [PR_SENTMAIL_ENTRYID => $storeProps[PR_IPM_SENTMAIL_ENTRYID]]);
			}
			$ok = $ok && mapi_savechanges($out) && mapi_message_submitmessage($out);
			$hr = $ok ? NOERROR : (mapi_last_hresult() ?: MAPI_E_CALL_FAILED);
		}
		catch (Exception $e) {
			$hr = $e->getCode() ?: mapi_last_hresult();
			if ($e instanceof MAPIException) {
				$e->setHandled();
			}
			$props = mapi_getprops($mapimessage, [PR_SUBJECT]);
			SLog::Write(LOGLEVEL_ERROR, sprintf(
				"MAPIProvider->SubmitMessage(): caught exception (0x%X) when submitting message '%s': %s",
				$hr,
				$props[PR_SUBJECT] ?? '<empty subject>',
				$e->getMessage()
			));
			if (!$hr) {
				$hr = MAPI_E_CALL_FAILED;
			}
		}

		if ($hr) {
			// do not leave the unsent copy in the outbox
			if ($outbox && $out) {
				$outProps = mapi_getprops($out, [PR_ENTRYID]);
				if (is_array($outProps) && isset($outProps[PR_ENTRYID])) {
					mapi_folder_deletemessages($outbox, [$outProps[PR_ENTRYID]]);
				}
			}
			$code = match ($hr) {
				MAPI_E_STORE_FULL => SYNC_COMMONSTATUS_MAILBOXQUOTAEXCEEDED,
				default => SYNC_COMMONSTATUS_MAILSUBMISSIONFAILED,
			};

			throw new StatusException(sprintf("MAPIProvider->SubmitMessage(): Error saving/submitting the message to the Outbox: 0x%X", $hr), $code);
		}

		return true;
	}
}
