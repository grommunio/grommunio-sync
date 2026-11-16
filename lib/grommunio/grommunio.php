<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 * SPDX-FileCopyrightText: Copyright 2007-2016 Zarafa Deutschland GmbH
 * SPDX-FileCopyrightText: Copyright 2020-2026 grommunio GmbH
 *
 * This is a backend for grommunio. It is an implementation of IBackend and also
 * implements ISearchProvider to search in the grommunio system. The backend
 * implements IStateMachine as well to save the devices' information in the
 * user's store and extends InterProcessData to access Redis.
 */

// include PHP-MAPI classes
define('UMAPI_PATH', '/usr/share/php-mapi');
require_once UMAPI_PATH . '/mapi.util.php';
require_once UMAPI_PATH . '/mapidefs.php';
require_once UMAPI_PATH . '/mapitags.php';
require_once UMAPI_PATH . '/mapiguid.php';

// setlocale to UTF-8 in order to support properties containing Unicode characters
setlocale(LC_CTYPE, "en_US.UTF-8");

class Grommunio extends InterProcessData implements IBackend, ISearchProvider, IStateMachine {
	private $mainUser;
	private $session;
	private $defaultstore;
	private $store;
	private $storeName;
	private $storeCache;
	private $changesSink;
	private $changesSinkFolders;
	private $changesSinkHierarchyHash;
	private $changesSinkStores;
	private $wastebasket;
	private $addressbook;
	private $folderStatCache;
	private $impersonateUser;
	private $removeRequestOnResponse;
	private $stateFolder;
	private $userDeviceData;

	public const MAXAMBIGUOUSRECIPIENTS = 9999;
	public const FREEBUSYENUMBLOCKS = 50;
	public const MAXFREEBUSYSLOTS = 32767; // max length of 32k for the MergedFreeBusy element is allowed
	public const HALFHOURSECONDS = 1800;
	public const MAXSEARCHRESULTS = 100; // the most results of a Search
	public const SEARCHRESULTSLIFETIME = 86400;
	public const MAXFINDLIST = 1000; // the most Find matches kept for further pages
	public const MAXFINDSEARCHES = 30; // the Finds of a device whose matches are kept
	public const SEARCHFOLDERMAXAGE = 3600; // a search folder unchanged for longer is left from a broken request

	/**
	 * Constructor of the grommunio Backend.
	 */
	public function __construct() {
		$this->session = false;
		$this->store = false;
		$this->storeName = false;
		$this->storeCache = [];
		$this->changesSink = false;
		$this->changesSinkFolders = [];
		$this->changesSinkStores = [];
		$this->changesSinkHierarchyHash = false;
		$this->wastebasket = false;
		$this->session = false;
		$this->folderStatCache = [];
		$this->impersonateUser = false;
		$this->stateFolder = null;

		SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio using PHP-MAPI version: %s - PHP version: %s", phpversion("mapi"), phpversion()));

		# Interprocessdata
		$this->allocate = 0;
		$this->type = "grommunio-sync:userdevices";
		$this->userDeviceData = "grommunio-sync:statefoldercache";
		parent::__construct();
	}

	/**
	 * Indicates which StateMachine should be used.
	 *
	 * @return bool Grommunio uses own state machine
	 */
	public function GetStateMachine() {
		return $this;
	}

	/**
	 * Returns the Grommunio as it implements the ISearchProvider interface
	 * This could be overwritten by the global configuration.
	 *
	 * @return object Implementation of ISearchProvider
	 */
	public function GetSearchProvider() {
		return $this;
	}

	/**
	 * Indicates which AS version is supported by the backend.
	 *
	 * @return string AS version constant
	 */
	public function GetSupportedASVersion() {
		return GSync::ASV_161;
	}

	/**
	 * Authenticates the user with the configured grommunio server.
	 *
	 * @param string $domain
	 * @param mixed  $user
	 * @param mixed  $pass
	 *
	 * @return bool
	 *
	 * @throws AuthenticationRequiredException
	 */
	public function Logon($user, $domain, $pass) {
		$bearer = Request::GetBearerToken();
		SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->Logon(): Trying to authenticate user '%s' using %s..", $user, $bearer !== null ? 'Bearer token' : 'password'));

		if ($bearer !== null) {
			if (!function_exists('mapi_logon_oidc')) {
				throw new FatalMisconfigurationException('OIDC requires PHP-MAPI with mapi_logon_oidc');
			}

			try {
				$canonical = null;
				$this->session = @mapi_logon_oidc($bearer, (string) Request::GetGETUser(), $canonical);
			}
			catch (MAPIException $ex) {
				throw new AuthenticationRequiredException('Bearer authentication failed');
			}
			if (!$this->session) {
				if (mapi_last_hresult() == MAPI_E_NETWORK_ERROR) {
					throw new ServiceUnavailableException('Error connecting to gromox-zcore (OIDC login)');
				}

				return false;
			}
			Request::SetAuthenticatedUser($canonical);
			Request::CheckCertificateOwner();
			SLog::RefreshAuthenticatedUser();
			$user = $canonical;
		}
		elseif (Request::GetAuthMode() === 'oidc') {
			return false;
		}

		$this->mainUser = strtolower((string) $user);
		// IBackend->Logon() has no parameter for it, so the impersonated user is taken from the request
		if (Request::GetImpersonatedUser()) {
			$this->impersonateUser = strtolower(Request::GetImpersonatedUser());
		}

		// check if we are impersonating someone
		// $defaultUser will be used for $this->defaultStore
		if ($this->impersonateUser !== false) {
			SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->Logon(): Impersonation active - authenticating: '%s' - impersonating '%s'", $this->mainUser, $this->impersonateUser));
			$defaultUser = $this->impersonateUser;
		}
		else {
			$defaultUser = $this->mainUser;
		}

		$deviceId = Request::GetDeviceID();

		try {
			if ($bearer === null) {
				$this->session = @mapi_logon_zarafa($this->mainUser, $pass, MAPI_SERVER);
			}

			if (mapi_last_hresult()) {
				SLog::Write(LOGLEVEL_ERROR, sprintf("Grommunio->Logon(): login failed with error code: 0x%X", mapi_last_hresult()));
				if (mapi_last_hresult() == MAPI_E_NETWORK_ERROR) {
					throw new ServiceUnavailableException("Error connecting to gromox-zcore (login)");
				}
			}
		}
		catch (MAPIException $ex) {
			throw new AuthenticationRequiredException($ex->getDisplayMessage());
		}

		if (!$this->session) {
			SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->Logon(): logon failed for user '%s'", $this->mainUser));
			$this->defaultstore = false;

			return false;
		}

		// Get/open default store
		$this->defaultstore = $this->openMessageStore($this->mainUser);

		// To impersonate, we overwrite the defaultstore. We still need to open it before we can do that.
		if ($this->impersonateUser) {
			SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->Logon(): Impersonating user '%s'", $defaultUser));
			$this->defaultstore = $this->openMessageStore($defaultUser);
		}

		if (mapi_last_hresult() == MAPI_E_FAILONEPROVIDER) {
			throw new ServiceUnavailableException("Error connecting to gromox-zcore (open store)");
		}

		if ($this->defaultstore === false) {
			throw new AuthenticationRequiredException(sprintf("Grommunio->Logon(): User '%s' has no default store", $defaultUser));
		}

		$this->store = $this->defaultstore;
		$this->storeName = $defaultUser;

		SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->Logon(): User '%s' is authenticated%s", $this->mainUser, $this->impersonateUser ? " impersonating '" . $this->impersonateUser . "'" : ''));

		$this->isGSyncEnabled();

		// check if this is a Zarafa 7 store with unicode support
		MAPIUtils::IsUnicodeStore($this->store);

		// open the state folder
		$this->getStateFolder($deviceId);

		return true;
	}

	/**
	 * Setup the backend to work on a specific store or checks ACLs there.
	 * If only the $store is submitted, all Import/Export/Fetch/Etc operations should be
	 * performed on this store (switch operations store).
	 * If the ACL check is enabled, this operation should just indicate the ACL status on
	 * the submitted store, without changing the store for operations.
	 * For the ACL status, the currently logged on user MUST have access rights on
	 *  - the entire store - admin access if no folderid is sent, or
	 *  - on a specific folderid in the store (secretary/full access rights).
	 *
	 * The ACLcheck MUST fail if a folder of the authenticated user is checked!
	 *
	 * @param string $store        target store, could contain a "domain\user" value
	 * @param bool   $checkACLonly if set to true, Setup() should just check ACLs
	 * @param string $folderid     if set, only ACLs on this folderid are relevant
	 *
	 * @return bool
	 */
	public function Setup($store, $checkACLonly = false, $folderid = false) {
		[$user, $domain] = Utils::SplitDomainUser($store);

		if (!isset($this->mainUser)) {
			return false;
		}

		$mainUser = $this->mainUser;
		// when impersonating we need to check against the impersonated user
		if ($this->impersonateUser) {
			$mainUser = $this->impersonateUser;
		}

		if ($user === false) {
			$user = $mainUser;
		}

		// This is a special case. A user will get his entire folder structure by the foldersync by default.
		// The ACL check is executed when an additional folder is going to be sent to the mobile.
		// Configured that way the user could receive the same folderid twice, with two different names.
		if ($mainUser == $user && $checkACLonly && $folderid && !$this->impersonateUser) {
			SLog::Write(LOGLEVEL_DEBUG, "Grommunio->Setup(): Checking ACLs for folder of the users defaultstore. Fail is forced to avoid folder duplications on mobile.");

			return false;
		}

		// get the users store
		$userstore = $this->openMessageStore($user);

		// only proceed if a store was found, else return false
		if ($userstore) {
			// only check permissions
			if ($checkACLonly === true) {
				// check for admin rights
				if (!$folderid) {
					if ($user != $this->mainUser) {
						if ($this->impersonateUser) {
							$storeProps = mapi_getprops($userstore, [PR_IPM_SUBTREE_ENTRYID]);
							$rights = $this->HasSecretaryACLs($userstore, '', $storeProps[PR_IPM_SUBTREE_ENTRYID]);
							SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->Setup(): Checking for secretary ACLs on root folder of impersonated store '%s': '%s'", $user, Utils::PrintAsString($rights)));
						}
						else {
							$zarafauserinfo = @nsp_getuserinfo($this->mainUser);
							$rights = (isset($zarafauserinfo['admin']) && $zarafauserinfo['admin']) ? true : false;
							SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->Setup(): Checking for admin ACLs on store '%s': '%s'", $user, Utils::PrintAsString($rights)));
						}
					}
					// the user has always full access to his own store
					else {
						$rights = true;
						SLog::Write(LOGLEVEL_DEBUG, "Grommunio->Setup(): the user has always full access to his own store");
					}

					return $rights;
				}
				// check permissions on this folder

				$rights = $this->HasSecretaryACLs($userstore, $folderid);
				SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->Setup(): Checking for secretary ACLs on '%s' of store '%s': '%s'", $folderid, $user, Utils::PrintAsString($rights)));

				return $rights;
			}

			// switch operations store
			// this should also be done if called with user = mainuser or user = false
			// which means to switch back to the default store

			// switch active store
			$this->store = $userstore;
			$this->storeName = $user;

			return true;
		}

		return false;
	}

	/**
	 * Logs off
	 * Free/Busy information is updated for modified calendars
	 * This is done after the synchronization process is completed.
	 *
	 * @return bool
	 */
	public function Logoff() {
		return true;
	}

	/**
	 * Returns an array of SyncFolder types with the entire folder hierarchy
	 * on the server (the array itself is flat, but refers to parents via the 'parent' property.
	 *
	 * provides AS 1.0 compatibility
	 *
	 * @return array SYNC_FOLDER
	 */
	public function GetHierarchy() {
		$folders = [];
		$mapiprovider = new MAPIProvider($this->session, $this->store);
		$storeProps = $mapiprovider->GetStoreProps();

		// for SYSTEM user open the public folders
		if (strtoupper($this->storeName) == "SYSTEM") {
			$rootfolder = mapi_msgstore_openentry($this->store, $storeProps[PR_IPM_PUBLIC_FOLDERS_ENTRYID]);
		}
		else {
			$rootfolder = mapi_msgstore_openentry($this->store);
		}

		$rootfolderprops = mapi_getprops($rootfolder, [PR_SOURCE_KEY]);

		$hierarchy = mapi_folder_gethierarchytable($rootfolder, CONVENIENT_DEPTH);
		$rows = mapi_table_queryallrows($hierarchy, [PR_DISPLAY_NAME, PR_PARENT_ENTRYID, PR_ENTRYID, PR_SOURCE_KEY, PR_PARENT_SOURCE_KEY, PR_CONTAINER_CLASS, PR_ATTR_HIDDEN, PR_EXTENDED_FOLDER_FLAGS, PR_FOLDER_TYPE]);
		SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->GetHierarchy(): fetched %d folders from MAPI", count($rows)));

		foreach ($rows as $row) {
			// do not display hidden and search folders
			if ((isset($row[PR_ATTR_HIDDEN]) && $row[PR_ATTR_HIDDEN]) ||
				(isset($row[PR_FOLDER_TYPE]) && $row[PR_FOLDER_TYPE] == FOLDER_SEARCH) ||
				// for SYSTEM user $row[PR_PARENT_SOURCE_KEY] == $rootfolderprops[PR_SOURCE_KEY] is true, but we need those folders
				(isset($row[PR_PARENT_SOURCE_KEY]) && $row[PR_PARENT_SOURCE_KEY] == $rootfolderprops[PR_SOURCE_KEY] && strtoupper($this->storeName) != "SYSTEM")) {
				SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->GetHierarchy(): ignoring folder '%s' as it's a hidden/search/root folder", $row[PR_DISPLAY_NAME] ?? "unknown"));

				continue;
			}
			$folder = $mapiprovider->GetFolder($row);
			if ($folder) {
				$folders[] = $folder;
			}
			else {
				SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->GetHierarchy(): ignoring folder '%s' as MAPIProvider->GetFolder() did not return a SyncFolder object", $row[PR_DISPLAY_NAME] ?? "unknown"));
			}
		}

		SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->GetHierarchy(): processed %d folders, starting parent remap", count($folders)));
		// reloop the folders to make sure all parentids are mapped correctly
		$dm = GSync::GetDeviceManager();
		foreach ($folders as $folder) {
			if ($folder->parentid !== "0") {
				// SYSTEM user's parentid points to $rootfolderprops[PR_SOURCE_KEY], but they need to be on the top level
				$folder->parentid = (strtoupper($this->storeName) == "SYSTEM" && $folder->parentid == bin2hex((string) $rootfolderprops[PR_SOURCE_KEY])) ? '0' : $dm->GetFolderIdForBackendId($folder->parentid);
			}
		}

		return $folders;
	}

	/**
	 * Returns the importer to process changes from the mobile
	 * If no $folderid is given, hierarchy importer is expected.
	 *
	 * @param string $folderid (opt)
	 *
	 * @return object(ImportChanges)
	 */
	public function GetImporter($folderid = false) {
		SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->GetImporter() folderid: '%s'", Utils::PrintAsString($folderid)));
		if ($folderid !== false) {
			// check if the user of the current store has permissions to import to this folderid
			if ($this->storeName != $this->mainUser && !$this->hasSecretaryACLs($this->store, $folderid)) {
				SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->GetImporter(): missing permissions on folderid: '%s'.", Utils::PrintAsString($folderid)));

				return false;
			}

			return new ImportChangesICS($this->session, $this->store, hex2bin($folderid));
		}

		return new ImportChangesICS($this->session, $this->store);
	}

	/**
	 * Returns the exporter to send changes to the mobile
	 * If no $folderid is given, hierarchy exporter is expected.
	 *
	 * @param string $folderid (opt)
	 *
	 * @return object(ExportChanges)
	 *
	 * @throws StatusException
	 */
	public function GetExporter($folderid = false) {
		if ($folderid !== false) {
			// check if the user of the current store has permissions to export from this folderid
			if ($this->storeName != $this->mainUser && !$this->hasSecretaryACLs($this->store, $folderid)) {
				SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->GetExporter(): missing permissions on folderid: '%s'.", Utils::PrintAsString($folderid)));

				return false;
			}

			return new ExportChangesICS($this->session, $this->store, hex2bin($folderid));
		}

		return new ExportChangesICS($this->session, $this->store);
	}

	/**
	 * Sends an e-mail
	 * This messages needs to be saved into the 'sent items' folder.
	 *
	 * @param SyncSendMail $sm SyncSendMail object
	 *
	 * @return bool
	 *
	 * @throws StatusException
	 */
	public function SendMail($sm) {
		// AS 16: SmartForward of a calendar item to forwardees without MIME
		if (isset($sm->forwardees) || isset($sm->asbody)) {
			return $this->forwardCalendarItem($sm);
		}

		// Check if imtomapi function is available and use it to send the mime message.
		// It is available since ZCP 7.0.6
		if (!(function_exists('mapi_feature') && mapi_feature('INETMAPI_IMTOMAPI'))) {
			throw new StatusException("Grommunio->SendMail(): ZCP/KC version is too old, INETMAPI_IMTOMAPI is not available. Install at least ZCP version 7.0.6 or later.", SYNC_COMMONSTATUS_MAILSUBMISSIONFAILED, null, LOGLEVEL_FATAL);

			return false;
		}
		$mimeLength = strlen((string) $sm->mime);
		SLog::Write(LOGLEVEL_DEBUG, sprintf(
			"Grommunio->SendMail(): RFC822: %d bytes  forward-id: '%s' reply-id: '%s' parent-id: '%s' SaveInSent: '%s' ReplaceMIME: '%s'",
			$mimeLength,
			Utils::PrintAsString($sm->forwardflag),
			Utils::PrintAsString($sm->replyflag),
			Utils::PrintAsString($sm->source->folderid ?? false),
			Utils::PrintAsString($sm->saveinsent),
			Utils::PrintAsString(isset($sm->replacemime))
		));
		if ($mimeLength == 0) {
			throw new StatusException("Grommunio->SendMail(): empty mail data", SYNC_COMMONSTATUS_MAILSUBMISSIONFAILED);
		}

		$sendMailProps = MAPIMapping::GetSendMailProperties();
		$sendMailProps = getPropIdsFromStrings($this->defaultstore, $sendMailProps);

		// Open the outbox and create the message there
		$storeprops = mapi_getprops($this->defaultstore, [$sendMailProps["outboxentryid"], $sendMailProps["ipmsentmailentryid"]]);
		if (isset($storeprops[$sendMailProps["outboxentryid"]])) {
			$outbox = mapi_msgstore_openentry($this->defaultstore, $storeprops[$sendMailProps["outboxentryid"]]);
		}

		if (!$outbox) {
			throw new StatusException(sprintf("Grommunio->SendMail(): No Outbox found or unable to create message: 0x%X", mapi_last_hresult()), SYNC_COMMONSTATUS_SERVERERROR);
		}

		$mapimessage = mapi_folder_createmessage($outbox);

		// message properties to be set
		$mapiprops = [];
		// only save the outgoing in sent items folder if the mobile requests it
		$mapiprops[$sendMailProps["sentmailentryid"]] = $storeprops[$sendMailProps["ipmsentmailentryid"]];

		$ab = $this->getAddressbook();
		if (!$ab) {
			throw new StatusException(sprintf("Grommunio->SendMail(): unable to open addressbook: 0x%X", mapi_last_hresult()), SYNC_COMMONSTATUS_SERVERERROR);
		}
		mapi_inetmapi_imtomapi($this->session, $this->defaultstore, $ab, $mapimessage, $sm->mime, []);

		// Set the appSeqNr so that tracking tab can be updated for meeting request updates
		$meetingRequestProps = MAPIMapping::GetMeetingRequestProperties();
		$meetingRequestProps = getPropIdsFromStrings($this->defaultstore, $meetingRequestProps);
		$props = mapi_getprops($mapimessage, [PR_MESSAGE_CLASS, $meetingRequestProps["goidtag"], $sendMailProps["internetcpid"], $sendMailProps["body"], $sendMailProps["html"]]);

		// Convert sent message's body to UTF-8 if it was a HTML message.
		if (isset($props[$sendMailProps["internetcpid"]]) && $props[$sendMailProps["internetcpid"]] != INTERNET_CPID_UTF8 && MAPIUtils::GetNativeBodyType($props) == SYNC_BODYPREFERENCE_HTML) {
			SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->SendMail(): Sent email cpid is not unicode (%d). Set it to unicode and convert email html body.", $props[$sendMailProps["internetcpid"]]));
			$mapiprops[$sendMailProps["internetcpid"]] = INTERNET_CPID_UTF8;

			$bodyHtml = readMapiPropStream($mapimessage, PR_HTML);
			$bodyHtml = MAPIUtils::ConvertHtmlToUtf8($props[$sendMailProps["internetcpid"]], $bodyHtml);
			$mapiprops[$sendMailProps["html"]] = $bodyHtml;

			mapi_setprops($mapimessage, $mapiprops);
		}
		if (stripos((string) $props[PR_MESSAGE_CLASS], "IPM.Schedule.Meeting.Resp.") === 0) {
			// search for calendar items using goid
			$mr = new Meetingrequest($this->defaultstore, $mapimessage);
			$appointments = $mr->findCalendarItems($props[$meetingRequestProps["goidtag"]]);
			if (is_array($appointments) && !empty($appointments)) {
				$app = mapi_msgstore_openentry($this->defaultstore, $appointments[0]);
				$appprops = mapi_getprops($app, [$meetingRequestProps["appSeqNr"]]);
				if (isset($appprops[$meetingRequestProps["appSeqNr"]]) && $appprops[$meetingRequestProps["appSeqNr"]]) {
					$mapiprops[$meetingRequestProps["appSeqNr"]] = $appprops[$meetingRequestProps["appSeqNr"]];
					SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->SendMail(): Set sequence number to:%d", $appprops[$meetingRequestProps["appSeqNr"]]));
				}
			}
		}

		// Delete the PR_SENT_REPRESENTING_* properties because some android devices
		// do not send neither From nor Sender header causing empty PR_SENT_REPRESENTING_NAME and
		// PR_SENT_REPRESENTING_EMAIL_ADDRESS properties and "broken" PR_SENT_REPRESENTING_ENTRYID
		// which results in spooler not being able to send the message.
		mapi_deleteprops(
			$mapimessage,
			[
				$sendMailProps["sentrepresentingname"],
				$sendMailProps["sentrepresentingemail"],
				$sendMailProps["representingentryid"],
				$sendMailProps["sentrepresentingaddt"],
				$sendMailProps["sentrepresentinsrchk"],
			]
		);

		if (isset($sm->source->itemid) && $sm->source->itemid) {
			// answering an email in a public/shared folder
			// $this->store is only used to read the source item, the mail itself was created
			// in the outbox of the default store, a shared store may have no outbox
			if (!$this->Setup(GSync::GetAdditionalSyncFolderStore($sm->source->folderid))) {
				throw new StatusException(sprintf("Grommunio->SendMail() could not Setup() the backend for folder id '%s'", $sm->source->folderid), SYNC_COMMONSTATUS_SERVERERROR);
			}

			$entryid = mapi_msgstore_entryidfromsourcekey($this->store, hex2bin($sm->source->folderid), hex2bin((string) $sm->source->itemid));
			if ($entryid) {
				$fwmessage = mapi_msgstore_openentry($this->store, $entryid);
			}

			if (isset($fwmessage) && $fwmessage) {
				// update icon and last_verb when forwarding or replying message
				// reply-all (verb 103) is not supported, as we cannot really detect this case
				if ($sm->forwardflag) {
					$updateProps = [
						PR_ICON_INDEX => 262,
						PR_LAST_VERB_EXECUTED => 104,
					];
				}
				elseif ($sm->replyflag) {
					$updateProps = [
						PR_ICON_INDEX => 261,
						PR_LAST_VERB_EXECUTED => 102,
					];
				}
				if (isset($updateProps)) {
					$updateProps[PR_LAST_VERB_EXECUTION_TIME] = time();
					mapi_setprops($fwmessage, $updateProps);
					mapi_savechanges($fwmessage);
				}

				// only attach the original message if the mobile does not send it itself
				if (!isset($sm->replacemime)) {
					// get message's body in order to append forward or reply text
					$body = readMapiPropStream($mapimessage, PR_BODY);
					if (!isset($bodyHtml)) {
						$bodyHtml = readMapiPropStream($mapimessage, PR_HTML);
					}
					$cpid = mapi_getprops($fwmessage, [$sendMailProps["internetcpid"]]);
					if ($sm->forwardflag) {
						// attach the original attachments to the outgoing message
						$this->copyAttachments($mapimessage, $fwmessage);
					}

					// PR_BODY is UTF-8 in any code page
					if (strlen($body) > 0) {
						$mapiprops[$sendMailProps["body"]] = $body . "\r\n\r\n" . readMapiPropStream($fwmessage, PR_BODY);
					}

					if (strlen($bodyHtml) > 0) {
						$fwbodyHtml = MAPIUtils::ConvertHtmlToUtf8($cpid[$sendMailProps["internetcpid"]] ?? INTERNET_CPID_UTF8, readMapiPropStream($fwmessage, PR_HTML));
						$mapiprops[$sendMailProps["html"]] = $bodyHtml . "<br><br>" . $fwbodyHtml;
						$mapiprops[$sendMailProps["internetcpid"]] = INTERNET_CPID_UTF8;
					}
				}
			}
			else {
				// no fwmessage could be opened and we need it because we do not replace mime
				if (!isset($sm->replacemime) || $sm->replacemime == false) {
					throw new StatusException(sprintf("Grommunio->SendMail(): Could not open message id '%s' in folder id '%s' to be replied/forwarded: 0x%X", $sm->source->itemid, $sm->source->folderid, mapi_last_hresult()), SYNC_COMMONSTATUS_ITEMNOTFOUND);
				}
			}
		}

		mapi_setprops($mapimessage, $mapiprops);
		mapi_savechanges($mapimessage);
		mapi_message_submitmessage($mapimessage);
		$hr = mapi_last_hresult();

		if ($hr) {
			$code = match ($hr) {
				MAPI_E_STORE_FULL => SYNC_COMMONSTATUS_MAILBOXQUOTAEXCEEDED,
				default => SYNC_COMMONSTATUS_MAILSUBMISSIONFAILED,
			};

			throw new StatusException(sprintf("Grommunio->SendMail(): Error saving/submitting the message to the Outbox: 0x%X", $hr), $code);
		}

		SLog::Write(LOGLEVEL_DEBUG, "Grommunio->SendMail(): email submitted");

		return true;
	}

	/**
	 * Returns all available data of a single message.
	 *
	 * @param string            $folderid
	 * @param string            $id
	 * @param ContentParameters $contentparameters flag
	 *
	 * @return object(SyncObject)
	 *
	 * @throws StatusException
	 */
	public function Fetch($folderid, $id, $contentparameters) {
		// SEARCH fetches with folderid == false and PR_ENTRYID as ID
		if (!$folderid) {
			$entryid = hex2bin($id);
			$sk = $id;
		}
		else {
			// id might be in the new longid format, so we have to split it here
			[$fsk, $sk] = Utils::SplitMessageId($id);
			// get the entry id of the message
			$entryid = mapi_msgstore_entryidfromsourcekey($this->store, hex2bin($folderid), hex2bin((string) $sk));
		}
		if (!$entryid) {
			throw new StatusException(sprintf("Grommunio->Fetch('%s','%s'): Error getting entryid: 0x%X", $folderid, $sk, mapi_last_hresult()), SYNC_STATUS_OBJECTNOTFOUND);
		}

		// open the message
		$message = mapi_msgstore_openentry($this->store, $entryid);
		if (!$message) {
			throw new StatusException(sprintf("Grommunio->Fetch('%s','%s'): Error, unable to open message: 0x%X", $folderid, $sk, mapi_last_hresult()), SYNC_STATUS_OBJECTNOTFOUND);
		}

		// convert the mapi message into a SyncObject and return it
		$mapiprovider = new MAPIProvider($this->session, $this->store);

		// override truncation
		$contentparameters->SetTruncation(SYNC_TRUNCATION_ALL);

		// body preferences are applied by MAPIProvider->GetMessage()
		return $mapiprovider->GetMessage($message, $contentparameters);
	}

	/**
	 * Returns the waste basket.
	 *
	 * @return string
	 */
	public function GetWasteBasket() {
		if ($this->wastebasket) {
			return $this->wastebasket;
		}

		$storeprops = mapi_getprops($this->defaultstore, [PR_IPM_WASTEBASKET_ENTRYID]);
		if (isset($storeprops[PR_IPM_WASTEBASKET_ENTRYID])) {
			$wastebasket = mapi_msgstore_openentry($this->defaultstore, $storeprops[PR_IPM_WASTEBASKET_ENTRYID]);
			$wastebasketprops = mapi_getprops($wastebasket, [PR_SOURCE_KEY]);
			if (isset($wastebasketprops[PR_SOURCE_KEY])) {
				$this->wastebasket = bin2hex((string) $wastebasketprops[PR_SOURCE_KEY]);
				SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->GetWasteBasket(): Got waste basket with id '%s'", $this->wastebasket));

				return $this->wastebasket;
			}
		}

		return false;
	}

	/**
	 * Returns the content of the named attachment as stream.
	 *
	 * @param string $attname
	 *
	 * @return SyncItemOperationsAttachment
	 *
	 * @throws StatusException
	 */
	public function GetAttachmentData($attname) {
		SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->GetAttachmentData('%s')", $attname));

		if (!strpos($attname, ":")) {
			throw new StatusException(sprintf("Grommunio->GetAttachmentData('%s'): Error, attachment requested for non-existing item", $attname), SYNC_ITEMOPERATIONSSTATUS_INVALIDATT);
		}

		[$id, $attachnum, $parentSourceKey, $exceptionBasedate] = explode(":", $attname);
		$this->Setup(GSync::GetAdditionalSyncFolderStore($parentSourceKey));

		$entryid = hex2bin($id);
		$message = mapi_msgstore_openentry($this->store, $entryid);
		if (!$message) {
			throw new StatusException(sprintf("Grommunio->GetAttachmentData('%s'): Error, unable to open item for attachment data for id '%s' with: 0x%X", $attname, $id, mapi_last_hresult()), SYNC_ITEMOPERATIONSSTATUS_INVALIDATT);
		}

		MAPIUtils::ParseSmime($this->session, $this->defaultstore, $this->getAddressbook(), $message);
		$attach = mapi_message_openattach($message, $attachnum);
		if (!$attach) {
			throw new StatusException(sprintf("Grommunio->GetAttachmentData('%s'): Error, unable to open attachment number '%s' with: 0x%X", $attname, $attachnum, mapi_last_hresult()), SYNC_ITEMOPERATIONSSTATUS_INVALIDATT);
		}

		// attachment of a recurring appointment exception
		if (strlen($exceptionBasedate) > 1) {
			$recurrence = new Recurrence($this->store, $message);
			$exceptionatt = $recurrence->getExceptionAttachment(hex2bin($exceptionBasedate));
			$exceptionobj = mapi_attach_openobj($exceptionatt, 0);
			$attach = mapi_message_openattach($exceptionobj, $attachnum);
		}

		// get necessary attachment props
		$attprops = mapi_getprops($attach, [PR_ATTACH_MIME_TAG, PR_ATTACH_METHOD]);
		$attachment = new SyncItemOperationsAttachment();
		// check if it's an embedded message and open it in such a case
		if (isset($attprops[PR_ATTACH_METHOD]) && $attprops[PR_ATTACH_METHOD] == ATTACH_EMBEDDED_MSG) {
			$embMessage = mapi_attach_openobj($attach);
			$addrbook = $this->getAddressbook();
			$stream = mapi_inetmapi_imtoinet($this->session, $addrbook, $embMessage, ['use_tnef' => -1]);
			// set the default contenttype for this kind of messages
			$attachment->contenttype = "message/rfc822";
		}
		else {
			$stream = mapi_openproperty($attach, PR_ATTACH_DATA_BIN, IID_IStream, 0, 0);
		}

		if (!$stream) {
			throw new StatusException(sprintf("Grommunio->GetAttachmentData('%s'): Error, unable to open attachment data stream: 0x%X", $attname, mapi_last_hresult()), SYNC_ITEMOPERATIONSSTATUS_INVALIDATT);
		}

		// put the mapi stream into a wrapper to get a standard stream
		$attachment->data = MAPIStreamWrapper::Open($stream);
		if (!empty($attprops[PR_ATTACH_MIME_TAG])) {
			$attachment->contenttype = $attprops[PR_ATTACH_MIME_TAG];
		}
		elseif (empty($attachment->contenttype)) {
			$attachment->contenttype = "application/octet-stream";
		}

		return $attachment;
	}

	/**
	 * Deletes all contents of the specified folder.
	 * This is generally used to empty the trash (wastebasked), but could also be used on any
	 * other folder.
	 *
	 * @param string $folderid
	 * @param bool   $includeSubfolders (opt) also delete sub folders, default true
	 *
	 * @return bool
	 *
	 * @throws StatusException
	 */
	public function EmptyFolder($folderid, $includeSubfolders = true) {
		$folderentryid = mapi_msgstore_entryidfromsourcekey($this->store, hex2bin($folderid));
		if (!$folderentryid) {
			throw new StatusException(sprintf("Grommunio->EmptyFolder('%s','%s'): Error, unable to open folder (no entry id)", $folderid, Utils::PrintAsString($includeSubfolders)), SYNC_ITEMOPERATIONSSTATUS_SERVERERROR);
		}
		$folder = mapi_msgstore_openentry($this->store, $folderentryid);

		if (!$folder) {
			throw new StatusException(sprintf("Grommunio->EmptyFolder('%s','%s'): Error, unable to open parent folder (open entry)", $folderid, Utils::PrintAsString($includeSubfolders)), SYNC_ITEMOPERATIONSSTATUS_SERVERERROR);
		}

		$flags = 0;
		if ($includeSubfolders) {
			$flags = DEL_ASSOCIATED;
		}

		SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->EmptyFolder('%s','%s'): emptying folder", $folderid, Utils::PrintAsString($includeSubfolders)));

		// empty folder!
		mapi_folder_emptyfolder($folder, $flags);
		if (mapi_last_hresult()) {
			throw new StatusException(sprintf("Grommunio->EmptyFolder('%s','%s'): Error, mapi_folder_emptyfolder() failed: 0x%X", $folderid, Utils::PrintAsString($includeSubfolders), mapi_last_hresult()), SYNC_ITEMOPERATIONSSTATUS_SERVERERROR);
		}

		return true;
	}

	/**
	 * Processes a response to a meeting request.
	 * CalendarID is a reference and has to be set if a new calendar item is created.
	 *
	 * @param string $folderid id of the parent folder of $requestid
	 * @param array  $request
	 *
	 * @return string id of the created/updated calendar obj
	 *
	 * @throws StatusException
	 */
	public function MeetingResponse($folderid, $request) {
		$requestid = $calendarid = $request['requestid'];
		$response = $request['response'];
		// Use standard meeting response code to process meeting request
		[$fid, $requestid] = Utils::SplitMessageId($requestid);
		$reqentryid = mapi_msgstore_entryidfromsourcekey($this->store, hex2bin($folderid), hex2bin((string) $requestid));
		if (!$reqentryid) {
			throw new StatusException(sprintf("Grommunio->MeetingResponse('%s', '%s', '%s'): Error, unable to entryid of the message 0x%X", $requestid, $folderid, $response, mapi_last_hresult()), SYNC_MEETRESPSTATUS_INVALIDMEETREQ);
		}

		$mapimessage = mapi_msgstore_openentry($this->store, $reqentryid);
		if (!$mapimessage) {
			throw new StatusException(sprintf("Grommunio->MeetingResponse('%s','%s', '%s'): Error, unable to open request message for response 0x%X", $requestid, $folderid, $response, mapi_last_hresult()), SYNC_MEETRESPSTATUS_INVALIDMEETREQ);
		}

		$searchForResultCalendarItem = false;
		$basedate = false;
		$folderClass = GSync::GetDeviceManager()->GetFolderClassFromCacheByID($fid);
		if ($folderClass == 'Email') {
			// the meeting request already identifies the occurrence it is for
			if (!empty($request['instanceid'])) {
				SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->MeetingResponse('%s','%s', '%s'): ignoring InstanceId '%s' of a meeting request", $requestid, $folderid, $response, $request['instanceid']));
			}
			// The mobile requested this on a MR, when finishing we need to search for the resulting calendar item!
			$searchForResultCalendarItem = true;
		}
		// a single occurrence is answered on the calendar item itself
		elseif (!empty($request['instanceid'])) {
			$basedate = $this->getOccurrenceBasedate($mapimessage, $request['instanceid']);
		}
		// we are operating on the calendar item - try searching for the corresponding meeting request first
		else {
			$props = MAPIMapping::GetMeetingRequestProperties();
			$props = getPropIdsFromStrings($this->store, $props);

			$messageprops = mapi_getprops($mapimessage, [$props["goidtag"]]);
			$goid = $messageprops[$props["goidtag"]];

			$mapiprovider = new MAPIProvider($this->session, $this->store);
			$inboxprops = $mapiprovider->GetInboxProps();
			$folder = mapi_msgstore_openentry($this->store, $inboxprops[PR_ENTRYID]);

			// Find the item by restricting all items to the correct ID
			$restrict = [RES_AND, [
				[RES_PROPERTY,
					[
						RELOP => RELOP_EQ,
						ULPROPTAG => $props["goidtag"],
						VALUE => $goid,
					],
				],
			]];

			$inboxcontents = mapi_folder_getcontentstable($folder);

			$rows = mapi_table_queryallrows($inboxcontents, [PR_ENTRYID, PR_SOURCE_KEY, PR_MESSAGE_CLASS, $props["appSeqNr"], $props["ownercriticalchange"]], $restrict);

			// a changed meeting has several requests, answer the latest one
			$rank = fn ($row) => [
				stripos($row[PR_MESSAGE_CLASS] ?? '', 'IPM.Schedule.Meeting.Request') === 0,
				$row[$props["appSeqNr"]] ?? 0,
				$row[$props["ownercriticalchange"]] ?? 0,
			];
			usort($rows, fn ($a, $b) => $rank($b) <=> $rank($a));

			// AS 14.0 and older can only respond to a MR in the Inbox!
			if (empty($rows) && Request::GetProtocolVersion() <= 14.0) {
				throw new StatusException(sprintf("Grommunio->MeetingResponse('%s','%s', '%s'): Error, meeting request not found in the inbox. Can't proceed, aborting!", $requestid, $folderid, $response), SYNC_MEETRESPSTATUS_INVALIDMEETREQ);
			}
			if (!empty($rows)) {
				SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->MeetingResponse found meeting request in the inbox with ID: %s", bin2hex((string) $rows[0][PR_SOURCE_KEY])));
				$inboxmessage = mapi_msgstore_openentry($this->store, $rows[0][PR_ENTRYID]);

				// an outdated request can't be answered, use the calendar item (AS 14.0 and older need the request)
				if (Request::GetProtocolVersion() <= 14.0 || !(new Meetingrequest($this->store, $inboxmessage, $this->session))->isMeetingOutOfDate()) {
					$reqentryid = $rows[0][PR_ENTRYID];
					$mapimessage = $inboxmessage;

					// As we are using an MR from the inbox, when finishing we need to search for the resulting calendar item!
					$searchForResultCalendarItem = true;
				}
			}
		}

		// a response from the calendar leaves the request in the inbox, unless the user wants it removed as well
		$removeRequest = $folderClass != 'Email' && $this->removeRequestOnCalendarResponse();
		$meetingrequest = new Meetingrequest($this->store, $mapimessage, $this->session, true, $removeRequest);

		if (Request::GetProtocolVersion() <= 14.0 && !$meetingrequest->isMeetingRequest() && !$meetingrequest->isMeetingRequestResponse() && !$meetingrequest->isMeetingCancellation()) {
			throw new StatusException(sprintf("Grommunio->MeetingResponse('%s','%s', '%s'): Error, attempt to respond to non-meeting request", $requestid, $folderid, $response), SYNC_MEETRESPSTATUS_INVALIDMEETREQ);
		}

		if ($meetingrequest->isLocalOrganiser()) {
			throw new StatusException(sprintf("Grommunio->MeetingResponse('%s','%s', '%s'): Error, attempt to response to meeting request that we organized", $requestid, $folderid, $response), SYNC_MEETRESPSTATUS_INVALIDMEETREQ);
		}

		// AS-16.1: did the attendee propose a new time ?
		if (!empty($request['proposedstarttime'])) {
			$request['proposedstarttime'] = Utils::ParseDate($request['proposedstarttime']);
		}
		else {
			$request['proposedstarttime'] = false;
		}
		if (!empty($request['proposedendtime'])) {
			$request['proposedendtime'] = Utils::ParseDate($request['proposedendtime']);
		}
		else {
			$request['proposedendtime'] = false;
		}
		$body = false;
		// AS-16.0: a response mail is only sent if the client requested it, with the body it sent
		if (Request::GetProtocolVersion() >= 16.0) {
			$sendresponse = !empty($request['sendresponse']);
			if ($sendresponse) {
				$body = $this->setMeetingResponseBody($meetingrequest, $request);
			}
		}
		// from AS-14.0 we have to take care of sending out meeting request responses
		elseif (Request::GetProtocolVersion() >= 14.0) {
			$sendresponse = true;
		}
		else {
			// Old AS versions send MR updates by themselves - so our MR processing doesn't need to do this
			$sendresponse = false;
		}

		// the Meetingrequest class throws e.g. without write access to the calendar
		try {
			switch ($response) {
				case 1:     // accept
				default:
					$entryid = $meetingrequest->doAccept(false, $sendresponse, false, false, false, $body, true, false, $basedate); // the last true is the $userAction
					break;

				case 2:        // tentative
					$entryid = $meetingrequest->doAccept(true, $sendresponse, false, $request['proposedstarttime'], $request['proposedendtime'], $body, true, false, $basedate); // the last true is the $userAction
					break;

				case 3:        // decline
					if ($request['proposedstarttime'] !== false) {
						SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->MeetingResponse('%s','%s', '%s'): a new time proposal can not be sent with a decline, declining without it", $requestid, $folderid, $response));
					}
					$meetingrequest->doDecline($sendresponse, $basedate, $body);
					break;
			}
		}
		catch (MAPIException $e) {
			$e->setHandled();

			throw new StatusException(sprintf("Grommunio->MeetingResponse('%s','%s', '%s'): Error, the response failed: %s (0x%X)", $requestid, $folderid, $response, $e->getMessage(), $e->getCode()), SYNC_MEETRESPSTATUS_SERVERERROR);
		}

		// We have to return the ID of the new calendar item if it was created from an email
		if ($searchForResultCalendarItem) {
			$calendarid = "";
			$calFolderId = "";
			if (isset($entryid)) {
				$newitem = mapi_msgstore_openentry($this->store, $entryid);
				// new item might be in a delegator's store. ActiveSync does not support accepting them.
				if (!$newitem) {
					throw new StatusException(sprintf("Grommunio->MeetingResponse('%s','%s', '%s'): Object with entryid '%s' was not found in user's store (0x%X). It might be in a delegator's store.", $requestid, $folderid, $response, bin2hex($entryid), mapi_last_hresult()), SYNC_MEETRESPSTATUS_SERVERERROR, null, LOGLEVEL_WARN);
				}

				$newprops = mapi_getprops($newitem, [PR_SOURCE_KEY, PR_PARENT_SOURCE_KEY]);
				$calendarid = bin2hex((string) $newprops[PR_SOURCE_KEY]);
				$calFolderId = bin2hex((string) $newprops[PR_PARENT_SOURCE_KEY]);
			}

			// on recurring items, the MeetingRequest class responds with a wrong entryid
			if ($requestid == $calendarid) {
				SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->MeetingResponse('%s','%s', '%s'): returned calendar id is the same as the requestid - re-searching", $requestid, $folderid, $response));

				if (empty($props)) {
					$props = MAPIMapping::GetMeetingRequestProperties();
					$props = getPropIdsFromStrings($this->store, $props);
				}

				$messageprops = mapi_getprops($mapimessage, [$props["goidtag"]]);
				$goid = $messageprops[$props["goidtag"]];
				$items = $meetingrequest->findCalendarItems($goid);

				if (is_array($items)) {
					$newitem = mapi_msgstore_openentry($this->store, $items[0]);
					$newprops = mapi_getprops($newitem, [PR_SOURCE_KEY, PR_PARENT_SOURCE_KEY]);
					$calendarid = bin2hex((string) $newprops[PR_SOURCE_KEY]);
					$calFolderId = bin2hex((string) $newprops[PR_PARENT_SOURCE_KEY]);
					SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->MeetingResponse('%s','%s', '%s'): found other calendar id: %s", $requestid, $folderid, $response, $calendarid));
				}

				if ($requestid == $calendarid) {
					throw new StatusException(sprintf("Grommunio->MeetingResponse('%s','%s', '%s'): Error finding the accepted meeting response in the calendar", $requestid, $folderid, $response), SYNC_MEETRESPSTATUS_INVALIDMEETREQ);
				}
			}

			// delete meeting request from Inbox
			if (isset($folderClass) && $folderClass == 'Email') {
				$folderentryid = mapi_msgstore_entryidfromsourcekey($this->store, hex2bin($folderid));
				$folder = mapi_msgstore_openentry($this->store, $folderentryid);
				mapi_folder_deletemessages($folder, [$reqentryid], 0);
			}
			// Meetingrequest removes the request by itself when it answers on the calendar item. Here it was
			// given the request found in the inbox instead, and only a decline takes that one out of there.
			elseif ($removeRequest && !empty($entryid) && $meetingrequest->isMeetingRequest()) {
				$meetingrequest->removeRequestFromInbox();
			}

			$prefix = '';
			// prepend the short folderid of the target calendar: if available and short ids are used
			if ($calFolderId) {
				$shortFolderId = GSync::GetDeviceManager()->GetFolderIdForBackendId($calFolderId);
				if ($calFolderId != $shortFolderId) {
					$prefix = $shortFolderId . ':';
				}
			}
			$calendarid = $prefix . $calendarid;
		}

		return $calendarid;
	}

	/**
	 * Returns the basedate of the occurrence of a recurring calendar item for an InstanceId.
	 * The basedate is the start of the local day of the original start of the occurrence.
	 *
	 * @param mixed  $mapimessage the calendar item
	 * @param string $instanceid  original start of the occurrence, UTC or local for an all-day series
	 * @param int    $status      status if the series has no such occurrence
	 *
	 * @return int
	 *
	 * @throws StatusException
	 */
	private function getOccurrenceBasedate($mapimessage, $instanceid, $status = SYNC_MEETRESPSTATUS_INVALIDMEETREQ) {
		$props = getPropIdsFromStrings($this->store, MAPIMapping::GetMeetingRequestProperties());
		$messageprops = mapi_getprops($mapimessage, [$props["isrecurringtag"]]);
		if (empty($messageprops[$props["isrecurringtag"]])) {
			throw new StatusException(sprintf("Grommunio->getOccurrenceBasedate('%s'): Error, the calendar item is not recurring", $instanceid), SYNC_COMMONSTATUS_NORECURRINCAL);
		}

		$start = Utils::ParseDate($instanceid);
		if (!$start) {
			throw new StatusException(sprintf("Grommunio->getOccurrenceBasedate('%s'): Error, invalid InstanceId", $instanceid), SYNC_COMMONSTATUS_INVALIDDATETIME);
		}

		$recurrence = new Recurrence($this->store, $mapimessage);
		// the InstanceId of an all-day series is the local start, see MAPIProvider->getRecurrence()
		$allday = !empty($recurrence->messageprops[$recurrence->proptags["alldayevent"]]) ||
			(isset($recurrence->recur["endocc"], $recurrence->recur["startocc"]) && $recurrence->recur["endocc"] - $recurrence->recur["startocc"] >= 1440);
		$basedate = $recurrence->dayStartOf($allday ? $start : $recurrence->fromGMT($recurrence->tz, $start));
		if (!MAPIUtils::IsOccurrence($recurrence, $basedate)) {
			throw new StatusException(sprintf("Grommunio->getOccurrenceBasedate('%s'): Error, the series has no such occurrence", $instanceid), $status);
		}
		if ($recurrence->isDeleteException($basedate)) {
			throw new StatusException(sprintf("Grommunio->getOccurrenceBasedate('%s'): Error, the occurrence was deleted", $instanceid), $status);
		}

		return $basedate;
	}

	/**
	 * Prepares the body of a meeting response mail from the SendResponse of a MeetingResponse request.
	 * A HTML body is passed as meeting time info, which the Meetingrequest class writes to PR_HTML.
	 *
	 * @param Meetingrequest $meetingrequest
	 * @param array          $request
	 *
	 * @return null|string plain text body, null if there is none or it was passed as HTML
	 */
	private function setMeetingResponseBody($meetingrequest, $request) {
		if (!isset($request['body']) || $request['body'] === false) {
			return null;
		}
		$bodytype = $request['bodytype'] ?? SYNC_BODYPREFERENCE_PLAIN;
		if ($bodytype == SYNC_BODYPREFERENCE_HTML) {
			$meetingrequest->setMeetingTimeInfo($request['body'], true);

			return null;
		}
		if ($bodytype != SYNC_BODYPREFERENCE_PLAIN) {
			SLog::Write(LOGLEVEL_INFO, sprintf("Grommunio->setMeetingResponseBody(): body type %d is not supported for meeting responses, sending the response without a body", $bodytype));

			return null;
		}

		return $request['body'];
	}

	/**
	 * Indicates if the backend has a ChangesSink.
	 * A sink is an active notification mechanism which does not need polling.
	 * Since Zarafa 7.0.5 such a sink is available.
	 * The grommunio backend uses this method to initialize the sink with mapi.
	 *
	 * @return bool
	 */
	public function HasChangesSink() {
		$this->changesSink = @mapi_sink_create();

		if (!$this->changesSink || mapi_last_hresult()) {
			SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->HasChangesSink(): sink could not be created with  0x%X", mapi_last_hresult()));

			return false;
		}

		$this->changesSinkHierarchyHash = $this->getHierarchyHash();
		SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->HasChangesSink(): created - HierarchyHash: %s", $this->changesSinkHierarchyHash));

		// advise the main store and also to check if the connection supports it
		return $this->adviseStoreToSink($this->defaultstore);
	}

	/**
	 * The folder should be considered by the sink.
	 * Folders which were not initialized should not result in a notification
	 * of IBackend->ChangesSink().
	 *
	 * @param string $folderid
	 *
	 * @return bool false if entryid can not be found for that folder
	 */
	public function ChangesSinkInitialize($folderid) {
		SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->ChangesSinkInitialize(): folderid '%s'", $folderid));

		$entryid = mapi_msgstore_entryidfromsourcekey($this->store, hex2bin($folderid));
		if (!$entryid) {
			return false;
		}

		// add entryid to the monitored folders
		$this->changesSinkFolders[$entryid] = $folderid;

		// advise the current store to the sink
		return $this->adviseStoreToSink($this->store);
	}

	/**
	 * The actual ChangesSink.
	 * For max. the $timeout value this method should block and if no changes
	 * are available return an empty array.
	 * If changes are available a list of folderids is expected.
	 *
	 * @param int $timeout max. amount of seconds to block
	 *
	 * @return array
	 */
	public function ChangesSink($timeout = 30) {
		// clear the folder stats cache
		unset($this->folderStatCache);

		$notifications = [];
		$hierarchyNotifications = [];
		$sinkresult = @mapi_sink_timedwait($this->changesSink, $timeout * 1000);

		if (!is_array($sinkresult) || !$this->checkAdvisedSinkStores()) {
			throw new StatusException("Grommunio->ChangesSink(): Sink returned invalid notification, aborting", SyncCollections::OBSOLETE_CONNECTION);
		}

		// reverse array so that the changes on folders are before changes on messages and
		// it's possible to filter such notifications
		$sinkresult = array_reverse($sinkresult, true);
		foreach ($sinkresult as $sinknotif) {
			if (isset($sinknotif['objtype'])) {
				// add a notification on a folder
				if ($sinknotif['objtype'] == MAPI_FOLDER) {
					$hierarchyNotifications[$sinknotif['entryid']] = IBackend::HIERARCHYNOTIFICATION;
				}
				// change on a message, remove hierarchy notification
				if (isset($sinknotif['parentid']) && $sinknotif['objtype'] == MAPI_MESSAGE && isset($notifications[$sinknotif['parentid']])) {
					unset($hierarchyNotifications[$sinknotif['parentid']]);
				}
			}

			// check if something in the monitored folders changed
			// 'objtype' is not set when mail is received, so we don't check for it
			if (isset($sinknotif['parentid']) && array_key_exists($sinknotif['parentid'], $this->changesSinkFolders)) {
				// grommunio-sync #113: workaround blocking notifications on this item
				if (!GSync::ReplyCatchHasChange(bin2hex((string) $sinknotif['entryid']))) {
					$notifications[] = $this->changesSinkFolders[$sinknotif['parentid']];
				}
			}
			// deletes and moves
			if (isset($sinknotif['oldparentid']) && array_key_exists($sinknotif['oldparentid'], $this->changesSinkFolders)) {
				$notifications[] = $this->changesSinkFolders[$sinknotif['oldparentid']];
			}
		}

		// validate hierarchy notifications by comparing the hierarchy hashes (too many false positives otherwise)
		if (!empty($hierarchyNotifications)) {
			$hash = $this->getHierarchyHash();
			if ($hash !== $this->changesSinkHierarchyHash) {
				SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->ChangesSink() Hierarchy notification, pending validation. New hierarchyHash: %s", $hash));
				$notifications[] = IBackend::HIERARCHYNOTIFICATION;
				$this->changesSinkHierarchyHash = $hash;
			}
		}
		// Wait one second before returning notifications, because in some cases
		// the ICS exporter is not yet aware of the change.
		if (count($notifications) > 0) {
			sleep(1);
		}

		return $notifications;
	}

	/**
	 * Applies settings to and gets information from the device.
	 *
	 * @param SyncObject $settings (SyncOOF, SyncUserInformation, SyncRightsManagementTemplates possible)
	 *
	 * @return SyncObject $settings
	 */
	public function Settings($settings) {
		if ($settings instanceof SyncOOF) {
			$this->settingsOOF($settings);
		}

		if ($settings instanceof SyncUserInformation) {
			$this->settingsUserInformation($settings);
		}

		if ($settings instanceof SyncRightsManagementTemplates) {
			$this->settingsRightsManagementTemplates($settings);
		}

		return $settings;
	}

	/**
	 * Resolves recipients.
	 *
	 * @param SyncObject $resolveRecipients
	 *
	 * @return SyncObject $resolveRecipients
	 */
	public function ResolveRecipients($resolveRecipients) {
		if ($resolveRecipients instanceof SyncResolveRecipients) {
			$resolveRecipients->status = SYNC_RESOLVERECIPSSTATUS_SUCCESS;
			$resolveRecipients->response = [];
			$resolveRecipientsOptions = new SyncResolveRecipientsOptions();
			$maxAmbiguousRecipients = self::MAXAMBIGUOUSRECIPIENTS;

			if (isset($resolveRecipients->options)) {
				$resolveRecipientsOptions = $resolveRecipients->options;
				// only limit ambiguous recipients if the client requests it.

				if (isset($resolveRecipientsOptions->maxambiguousrecipients) &&
						$resolveRecipientsOptions->maxambiguousrecipients >= 0 &&
						$resolveRecipientsOptions->maxambiguousrecipients <= self::MAXAMBIGUOUSRECIPIENTS) {
					$maxAmbiguousRecipients = $resolveRecipientsOptions->maxambiguousrecipients;
					SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->ResolveRecipients(): The client requested %d max ambiguous recipients to resolve.", $maxAmbiguousRecipients));
				}

				// StartTime is required with Availability
				if (isset($resolveRecipientsOptions->availability) &&
						(empty($resolveRecipientsOptions->availability->starttime) || strtotime((string) $resolveRecipientsOptions->availability->starttime) === false)) {
					SLog::Write(LOGLEVEL_WARN, "Grommunio->ResolveRecipients(): Availability requested without a valid StartTime.");
					$resolveRecipients->status = SYNC_RESOLVERECIPSSTATUS_PROTOCOLERROR;

					return $resolveRecipients;
				}
			}

			// 1 means no certificates
			$certificatesRequested = (int) ($resolveRecipientsOptions->certificateretrieval ?? 1) > 1;

			// MaxPictures limits the photos of the whole response
			$pictureCount = 0;
			foreach ($resolveRecipients->to as $i => $to) {
				$response = new SyncResolveRecipientsResponse();
				$response->to = $to;
				$response->status = SYNC_RESOLVERECIPSSTATUS_SUCCESS;

				// do not expand distlists here
				$recipient = $this->resolveRecipient($to, $maxAmbiguousRecipients, false, $certificatesRequested);
				if (is_array($recipient) && !empty($recipient)) {
					$response->recipientcount = 0;
					foreach ($recipient as $entry) {
						if ($entry instanceof SyncResolveRecipient) {
							// certificates are already set. Unset them if they weren't required.
							if (!isset($resolveRecipientsOptions->certificateretrieval)) {
								unset($entry->certificates);
							}
							if (isset($resolveRecipientsOptions->availability)) {
								$entry->availability = $this->getAvailability($to, $entry, $resolveRecipientsOptions);
							}
							if (isset($resolveRecipientsOptions->picture)) {
								$entry->picture = $this->getRecipientPicture($entry, $resolveRecipientsOptions->picture, $pictureCount);
							}
							++$response->recipientcount;
							$response->recipient[] = $entry;
						}
					}
				}
				elseif (is_int($recipient)) {
					$response->status = $recipient;
				}

				$resolveRecipients->response[$i] = $response;
			}

			return $resolveRecipients;
		}

		SLog::Write(LOGLEVEL_WARN, "Grommunio->ResolveRecipients(): Not a valid SyncResolveRecipients object.");
		// return a SyncResolveRecipients object so that sync doesn't fail
		$r = new SyncResolveRecipients();
		$r->status = SYNC_RESOLVERECIPSSTATUS_PROTOCOLERROR;

		return $r;
	}

	/*----------------------------------------------------------------------------------------------------------
	 * Implementation of the ISearchProvider interface
	 */

	/**
	 * Indicates if a search type is supported by this SearchProvider
	 * Currently only the type ISearchProvider::SEARCH_GAL (Global Address List) is implemented.
	 *
	 * @param string $searchtype
	 *
	 * @return bool
	 */
	public function SupportsType($searchtype) {
		return ($searchtype == ISearchProvider::SEARCH_GAL) || ($searchtype == ISearchProvider::SEARCH_MAILBOX);
	}

	/**
	 * Searches the GAB of Grommunio
	 * Can be overwritten globally by configuring a SearchBackend.
	 *
	 * @param string                       $searchquery   string to be searched for
	 * @param string                       $searchrange   specified searchrange
	 * @param SyncResolveRecipientsPicture $searchpicture limitations for picture
	 *
	 * @return array search results
	 *
	 * @throws StatusException
	 */
	public function GetGALSearchResults($searchquery, $searchrange, $searchpicture) {
		// only return users whose displayName or the username starts with $name
		// no PR_ANR: gromox matches it against PR_ACCOUNT and PR_DISPLAY_NAME only,
		// GetSearchRestriction() also matches PR_SMTP_ADDRESS
		$table = null;
		$ab_dir = $this->getAddressbookDir();
		if ($ab_dir) {
			$table = mapi_folder_getcontentstable($ab_dir);
		}

		if (!$table) {
			throw new StatusException(sprintf("Grommunio->GetGALSearchResults(): could not open addressbook: 0x%08X", mapi_last_hresult()), SYNC_SEARCHSTATUS_STORE_CONNECTIONFAILED);
		}

		$restriction = MAPIUtils::GetSearchRestriction($searchquery);
		mapi_table_restrict($table, $restriction);
		mapi_table_sort($table, [PR_DISPLAY_NAME => TABLE_SORT_ASCEND]);

		if (mapi_last_hresult()) {
			throw new StatusException(sprintf("Grommunio->GetGALSearchResults(): could not apply restriction: 0x%08X", mapi_last_hresult()), SYNC_SEARCHSTATUS_STORE_TOOCOMPLEX);
		}

		// range for the search results, default symbian range end is 50, wm 99,
		// so we'll use that of nokia
		$rangestart = 0;
		$rangeend = 50;

		if ($searchrange != '0') {
			$pos = strpos($searchrange, '-');
			$rangestart = substr($searchrange, 0, $pos);
			$rangeend = substr($searchrange, $pos + 1);
		}
		$items = [];

		$querycnt = mapi_table_getrowcount($table);
		// do not return more results as requested in range
		$querylimit = (($rangeend + 1) < $querycnt) ? ($rangeend + 1) : $querycnt;

		if ($querycnt > 0) {
			$abentries = mapi_table_queryrows($table, [PR_ENTRYID, PR_ACCOUNT, PR_DISPLAY_NAME, PR_SMTP_ADDRESS, PR_BUSINESS_TELEPHONE_NUMBER, PR_GIVEN_NAME, PR_SURNAME, PR_MOBILE_TELEPHONE_NUMBER, PR_HOME_TELEPHONE_NUMBER, PR_TITLE, PR_COMPANY_NAME, PR_OFFICE_LOCATION, PR_EMS_AB_THUMBNAIL_PHOTO], $rangestart, $querylimit);
		}

		$picturecount = 0;
		for ($i = 0; $i < $querylimit; ++$i) {
			if (!isset($abentries[$i][PR_SMTP_ADDRESS])) {
				SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->GetGALSearchResults(): The GAL entry '%s' does not have an email address and will be ignored.", $abentries[$i][PR_DISPLAY_NAME]));

				continue;
			}

			$items[$i][SYNC_GAL_DISPLAYNAME] = $abentries[$i][PR_DISPLAY_NAME];

			if (strlen(trim((string) $items[$i][SYNC_GAL_DISPLAYNAME])) == 0) {
				$items[$i][SYNC_GAL_DISPLAYNAME] = $abentries[$i][PR_ACCOUNT];
			}

			$items[$i][SYNC_GAL_ALIAS] = $abentries[$i][PR_ACCOUNT];
			// it's not possible not get first and last name of an user
			// from the gab and user functions, so we just set lastname
			// to displayname and leave firstname unset
			// this was changed in Zarafa 6.40, so we try to get first and
			// last name and fall back to the old behaviour if these values are not set
			if (isset($abentries[$i][PR_GIVEN_NAME])) {
				$items[$i][SYNC_GAL_FIRSTNAME] = $abentries[$i][PR_GIVEN_NAME];
			}
			if (isset($abentries[$i][PR_SURNAME])) {
				$items[$i][SYNC_GAL_LASTNAME] = $abentries[$i][PR_SURNAME];
			}

			if (!isset($items[$i][SYNC_GAL_LASTNAME])) {
				$items[$i][SYNC_GAL_LASTNAME] = $items[$i][SYNC_GAL_DISPLAYNAME];
			}

			$items[$i][SYNC_GAL_EMAILADDRESS] = $abentries[$i][PR_SMTP_ADDRESS];
			// check if an user has an office number or it might produce warnings in the log
			if (isset($abentries[$i][PR_BUSINESS_TELEPHONE_NUMBER])) {
				$items[$i][SYNC_GAL_PHONE] = $abentries[$i][PR_BUSINESS_TELEPHONE_NUMBER];
			}
			// check if an user has a mobile number or it might produce warnings in the log
			if (isset($abentries[$i][PR_MOBILE_TELEPHONE_NUMBER])) {
				$items[$i][SYNC_GAL_MOBILEPHONE] = $abentries[$i][PR_MOBILE_TELEPHONE_NUMBER];
			}
			// check if an user has a home number or it might produce warnings in the log
			if (isset($abentries[$i][PR_HOME_TELEPHONE_NUMBER])) {
				$items[$i][SYNC_GAL_HOMEPHONE] = $abentries[$i][PR_HOME_TELEPHONE_NUMBER];
			}

			if (isset($abentries[$i][PR_COMPANY_NAME])) {
				$items[$i][SYNC_GAL_COMPANY] = $abentries[$i][PR_COMPANY_NAME];
			}

			if (isset($abentries[$i][PR_TITLE])) {
				$items[$i][SYNC_GAL_TITLE] = $abentries[$i][PR_TITLE];
			}

			if (isset($abentries[$i][PR_OFFICE_LOCATION])) {
				$items[$i][SYNC_GAL_OFFICE] = $abentries[$i][PR_OFFICE_LOCATION];
			}

			if ($searchpicture !== false) {
				$photo = (string) ($abentries[$i][PR_EMS_AB_THUMBNAIL_PHOTO] ?? '');
				if ($photo === '') {
					$items[$i][SYNC_GAL_STATUS] = SYNC_SEARCHSTATUS_PICTURE_NOFOTO;
				}
				elseif (!empty($searchpicture->maxsize) && strlen($photo) > (int) $searchpicture->maxsize) {
					$items[$i][SYNC_GAL_STATUS] = SYNC_SEARCHSTATUS_PICTURE_MAXSIZEEXCEEDED;
				}
				elseif (!empty($searchpicture->maxpictures) && $picturecount >= (int) $searchpicture->maxpictures) {
					$items[$i][SYNC_GAL_STATUS] = SYNC_SEARCHSTATUS_PICTURE_MAXPICTURESEXCEEDED;
				}
				else {
					$items[$i][SYNC_GAL_STATUS] = SYNC_SEARCHSTATUS_PICTURE_SUCCESS;
					$items[$i][SYNC_GAL_PICTURE] = StringStreamWrapper::Open($photo);
					++$picturecount;
				}
			}
		}
		$nrResults = count($items);
		$items['range'] = ($nrResults > 0) ? $rangestart . '-' . ($nrResults - 1) : '0-0';
		$items['searchtotal'] = $nrResults;

		return $items;
	}

	/**
	 * Searches for the emails on the server.
	 *
	 * @param ContentParameter $cpo
	 *
	 * @return array
	 */
	public function GetMailboxSearchResults($cpo) {
		$items = [];
		$flags = 0;
		$searchFolders = [];

		if ($cpo->GetFindSearchId()) {
			SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->GetMailboxSearchResults(): Do FIND"));
			$searchRange = explode('-', (string) $cpo->GetFindRange());

			$searchRestriction = $this->getFindRestriction($cpo);
			$searchFolderId = $cpo->GetFindFolderId();
			$range = $cpo->GetFindRange();

			// if subfolders are required, do a recursive search
			if ($cpo->GetFindDeepTraversal()) {
				$flags |= SEARCH_RECURSIVE;
			}
		}
		else {
			SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->GetMailboxSearchResults(): Do SEARCH"));
			$searchRange = self::parseSearchRange($cpo->GetSearchRange());
			if ($searchRange === false) {
				throw new StatusException(sprintf("Grommunio->GetMailboxSearchResults(): invalid range '%s'", $cpo->GetSearchRange()), SYNC_SEARCHSTATUS_STORE_REQINVALID);
			}
			$searchRestriction = $this->getSearchRestriction($cpo);
			$searchFolderId = $cpo->GetSearchFolderid();

			// if subfolders are required, do a recursive search
			if ($cpo->GetSearchDeepTraversal()) {
				$flags |= SEARCH_RECURSIVE;
			}
		}

		// search only in required folders
		if (!empty($searchFolderId)) {
			$searchFolderEntryId = mapi_msgstore_entryidfromsourcekey($this->store, hex2bin((string) $searchFolderId));
			$searchFolders[] = $searchFolderEntryId;
		}
		// if no folder was required then search in the entire store
		else {
			$tmp = mapi_getprops($this->store, [PR_ENTRYID, PR_DISPLAY_NAME, PR_IPM_SUBTREE_ENTRYID]);
			$searchFolders[] = $tmp[PR_IPM_SUBTREE_ENTRYID];
			// the subtree's root holds folders, not messages: a search without a folder has to be recursive (iOS
			// Mail's "All Mailboxes" sends neither a folder nor DeepTraversal and found nothing)
			$flags |= SEARCH_RECURSIVE;
		}
		if (!$cpo->GetFindSearchId()) {
			[$matches, $total] = $this->getMatches("search", $searchRestriction, $searchFolders, $flags, $searchRange, self::MAXSEARCHRESULTS, (bool) $cpo->GetSearchRebuildResults(), null);

			return $this->getSearchResultPage($matches, $total > self::MAXSEARCHRESULTS, $searchRange);
		}

		// if the search range is set limit the result to it, otherwise return the first found messages
		if (is_array($searchRange) && isset($searchRange[0], $searchRange[1])) {
			$start = (int) $searchRange[0];
			$end = (int) $searchRange[1];
		}
		else {
			$start = 0;
			$end = SEARCH_MAXRESULTS - 1;
		}
		[$matches, $total] = $this->getMatches("find", $searchRestriction, $searchFolders, $flags, [$start, $end], self::MAXFINDLIST, false, $cpo->GetFindSearchId());
		if ($end >= self::MAXFINDLIST && $total > self::MAXFINDLIST) {
			// beyond the kept matches
			[$page, $total] = $this->searchMatches($searchRestriction, $searchFolders, $flags, $start, $end - $start + 1);
			$matches = [];
			foreach ($page as $i => $match) {
				$matches[$start + $i] = $match;
			}
		}

		$items['searchtotal'] = $total;
		$items["range"] = $range;
		for ($i = $start; $i <= $end && isset($matches[$i]); ++$i) {
			$items[$i - $start]['class'] = 'Email';
			$items[$i - $start]['longid'] = $matches[$i][0];
			$items[$i - $start]['serverid'] = $matches[$i][1];
		}

		return $items;
	}

	/**
	 * Parses the Range of a Search request.
	 *
	 * @param mixed $range
	 *
	 * @return null|array|bool start and end index, null without a Range, false if it is invalid
	 */
	private static function parseSearchRange($range) {
		if ($range === null || $range === false) {
			return null;
		}
		if (!preg_match('/^(\d+)-(\d+)$/', (string) $range, $m) || (int) $m[1] > (int) $m[2]) {
			return false;
		}

		return [(int) $m[1], (int) $m[2]];
	}

	/**
	 * Returns the entry ids and source keys of the first $limit matches of a
	 * Search or Find, and the number of all matches. The
	 * matches of the last Search of a device are kept, and a Search with the
	 * same criteria gets them again, without searching, unless it asks to
	 * rebuild the results. So new messages only show up after a rebuild.
	 * The matches of the last MAXFINDSEARCHES Finds are kept separately, by
	 * their SearchId, for further pages of the same Find. A further page
	 * with another SearchId gets the latest Find with the same criteria.
	 * Kept matches in the requested range whose message is gone are
	 * removed, and the following matches move up.
	 *
	 * @param string      $kind        "search" or "find"
	 * @param array       $restriction
	 * @param array       $folders
	 * @param int         $flags
	 * @param null|array  $range       start and end index
	 * @param int         $limit
	 * @param bool        $rebuild     if kept matches must not be used
	 * @param null|string $searchid    the SearchId of a Find
	 *
	 * @return array
	 */
	private function getMatches($kind, $restriction, $folders, $flags, $range, $limit, $rebuild, $searchid) {
		$key = $this->getMatchesKey($kind, $searchid);
		$criteria = md5(serialize([$restriction, $folders, $flags]));
		[$start, $end] = $range ?? [0, $limit - 1];
		$kept = $rebuild ? null : $this->getData($key);
		$usable = fn ($kept) => is_array($kept) && ($kept['criteria'] ?? null) === $criteria && is_array($kept['matches'] ?? null) && is_int($kept['total'] ?? null);
		if ($kind === "find" && !$usable($kept) && $start > 0) {
			foreach ($this->getData($this->getFindSearchesKey()) ?? [] as $find) {
				if (($find['criteria'] ?? null) === $criteria) {
					$key = $this->getMatchesKey($kind, $find['searchid']);
					$kept = $this->getData($key);

					break;
				}
			}
		}
		if ($usable($kept)) {
			$matches = $kept['matches'];
			$gone = 0;
			for ($i = $start; $i <= $end && $i < count($matches);) {
				if ($this->messageExists($matches[$i][0])) {
					++$i;

					continue;
				}
				array_splice($matches, $i, 1);
				++$gone;
			}
			if ($gone > 0) {
				$kept['matches'] = $matches;
				$kept['total'] -= $gone;
				$this->setData($kept, $key, self::SEARCHRESULTSLIFETIME);
			}
			SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->getMatches(): %d %s matches from the list of an earlier request, %d of them gone", count($matches) + $gone, $kind, $gone));

			return [$matches, $kept['total']];
		}

		[$matches, $total] = $this->searchMatches($restriction, $folders, $flags, 0, $limit);
		$this->setData(['criteria' => $criteria, 'matches' => $matches, 'total' => $total], $key, self::SEARCHRESULTSLIFETIME);
		if ($kind === "find") {
			$this->addFindSearch($searchid, $criteria);
		}

		return [$matches, $total];
	}

	/**
	 * Puts a Find first in the list of the kept Finds of this device, and
	 * removes the matches of the Finds beyond MAXFINDSEARCHES.
	 *
	 * @param null|string $searchid
	 * @param string      $criteria
	 */
	private function addFindSearch($searchid, $criteria) {
		$finds = [['searchid' => $searchid, 'criteria' => $criteria]];
		foreach ($this->getData($this->getFindSearchesKey()) ?? [] as $find) {
			if (($find['searchid'] ?? null) === $searchid) {
				continue;
			}
			if (count($finds) < self::MAXFINDSEARCHES) {
				$finds[] = $find;
			}
			elseif ($this->getRedis()) {
				$this->getRedis()->delKey($this->getMatchesKey("find", $find['searchid'] ?? null));
			}
		}
		$this->setData($finds, $this->getFindSearchesKey(), self::SEARCHRESULTSLIFETIME);
	}

	/**
	 * Returns the key of the kept matches of the Search or of a Find of this
	 * device.
	 *
	 * @param string      $kind     "search" or "find"
	 * @param null|string $searchid the SearchId of a Find
	 *
	 * @return string
	 */
	private function getMatchesKey($kind, $searchid = null) {
		$key = sprintf("grommunio-sync:%sresults:%s:%s", $kind, Request::GetDeviceID(), Request::GetAuthUserString());

		return $kind === "find" ? $key . ":" . $searchid : $key;
	}

	/**
	 * Returns the key of the list of the kept Finds of this device.
	 *
	 * @return string
	 */
	private function getFindSearchesKey() {
		return sprintf("grommunio-sync:findsearches:%s:%s", Request::GetDeviceID(), Request::GetAuthUserString());
	}

	/**
	 * Checks if a message still exists.
	 *
	 * @param string $entryid hex entry id
	 *
	 * @return bool
	 */
	private function messageExists($entryid) {
		try {
			return (bool) @mapi_msgstore_openentry($this->store, hex2bin($entryid));
		}
		catch (MAPIException) {
			return false;
		}
	}

	/**
	 * Returns the requested part of the search results.
	 * Without a Range, all results are returned without Range and Total.
	 * The Range is limited to the results, and when it reaches the end of
	 * the MAXSEARCHRESULTS retrievable results while more messages matched,
	 * the store status is SYNC_SEARCHSTATUS_STORE_ENDOFRETRANGE. Range and
	 * Total are only set when results are returned.
	 *
	 * @param array      $matches entry id and source key of the first matches
	 * @param bool       $more    if more messages matched
	 * @param null|array $range   start and end index
	 *
	 * @return array
	 */
	private function getSearchResultPage($matches, $more, $range) {
		$items = [];
		$page = $matches;
		if ($range !== null) {
			[$start, $end] = $range;
			if ($more && $end >= self::MAXSEARCHRESULTS - 1) {
				$items['storestatus'] = SYNC_SEARCHSTATUS_STORE_ENDOFRETRANGE;
			}
			$page = array_slice($matches, $start, $end - $start + 1);
			if (!empty($page)) {
				$items['range'] = sprintf("%d-%d", $start, $start + count($page) - 1);
				$items['searchtotal'] = count($matches);
			}
		}
		foreach ($page as $i => [$entryid, $sourcekey]) {
			$items[$i]['class'] = 'Email';
			$items[$i]['longid'] = $entryid;
			$items[$i]['serverid'] = $sourcekey;
		}

		return $items;
	}

	/**
	 * Searches in a search folder of this process and returns the entry ids
	 * and source keys of $count matches from $offset on, and the number of
	 * all matches. The search folder is removed again right away, since the
	 * matches are kept elsewhere and no other request may use the folder.
	 *
	 * @param array $restriction
	 * @param array $folders
	 * @param int   $flags
	 * @param int   $offset
	 * @param int   $count
	 *
	 * @return array
	 */
	private function searchMatches($restriction, $folders, $flags, $offset, $count) {
		$searchFolder = $this->getSearchFolder();
		$table = $this->runSearch($searchFolder, $restriction, $folders, $flags);
		$matches = [];
		foreach (mapi_table_queryrows($table, [PR_ENTRYID, PR_SOURCE_KEY], $offset, $count) as $row) {
			$matches[] = [bin2hex((string) $row[PR_ENTRYID]), bin2hex((string) $row[PR_SOURCE_KEY])];
		}
		$total = mapi_table_getrowcount($table);
		unset($table, $searchFolder);
		$this->TerminateSearch(@getmypid());

		return [$matches, $total];
	}

	/**
	 * Starts the search, waits until the search folder is filled, at most
	 * SEARCH_WAIT seconds, and returns its sorted contents table.
	 *
	 * @param mapiFolderObject $searchFolder
	 * @param array            $restriction
	 * @param array            $folders
	 * @param int              $flags
	 *
	 * @return mapiTableObject
	 */
	private function runSearch($searchFolder, $restriction, $folders, $flags) {
		$entryid = mapi_getprops($searchFolder, [PR_ENTRYID])[PR_ENTRYID] ?? false;
		// subscribe before the search starts, so that its completion can not be missed
		$sink = @mapi_sink_create();
		$subscription = ($sink && $entryid) ? @mapi_msgstore_advise($this->store, $entryid, fnevSearchComplete, $sink) : false;
		mapi_folder_setsearchcriteria($searchFolder, $restriction, $folders, $flags);

		$start = microtime(true);
		$completed = false;
		while (!$completed && microtime(true) - $start < SEARCH_WAIT) {
			$searchcriteria = mapi_folder_getsearchcriteria($searchFolder);
			if (($searchcriteria["searchstate"] & SEARCH_REBUILD) == 0) {
				$completed = true;

				break;
			}
			// the notification comes before the rebuild flag is cleared,
			// without a subscription this waits one second
			$notifications = $sink ? @mapi_sink_timedwait($sink, 1000) : sleep(1);
			foreach (is_array($notifications) ? $notifications : [] as $notification) {
				if ($notification['eventtype'] == fnevSearchComplete && ($notification['entryid'] ?? false) === $entryid) {
					$completed = true;
				}
			}
		}
		if ($subscription !== false) {
			@mapi_msgstore_unadvise($this->store, $subscription);
		}
		SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->runSearch(): search %s after %.3f s", $completed ? "completed" : "timed out", microtime(true) - $start));

		// a table opened during the search only gets all rows a little after the completion notification
		$table = mapi_folder_getcontentstable($searchFolder);
		mapi_table_sort($table, [
			PR_MESSAGE_DELIVERY_TIME => TABLE_SORT_DESCEND,
		]);

		return $table;
	}

	/**
	 * Terminates a search for a given PID. Search folders left over from
	 * broken requests are removed with it, but only those unchanged for
	 * SEARCHFOLDERMAXAGE, since the others might belong to running requests,
	 * of any device of the store.
	 *
	 * @param int $pid
	 *
	 * @return bool
	 */
	public function TerminateSearch($pid) {
		SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->TerminateSearch(): terminating search for pid %d", $pid));
		if (!isset($this->store) || $this->store === false) {
			SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->TerminateSearch(): The store is not available. It is not possible to remove search folder with pid %d", $pid));

			return false;
		}

		$storeProps = mapi_getprops($this->store, [PR_STORE_SUPPORT_MASK, PR_FINDER_ENTRYID]);
		if (isset($storeProps[PR_STORE_SUPPORT_MASK]) && (($storeProps[PR_STORE_SUPPORT_MASK] & STORE_SEARCH_OK) != STORE_SEARCH_OK)) {
			SLog::Write(LOGLEVEL_WARN, "Grommunio->TerminateSearch(): Store doesn't support search folders. Public store doesn't have FINDER_ROOT folder");

			return false;
		}

		if (!isset($storeProps[PR_FINDER_ENTRYID])) {
			SLog::Write(LOGLEVEL_WARN, "Grommunio->TerminateSearch(): Unable to open search folder - finder entryid not found");

			return false;
		}
		$finderfolder = mapi_msgstore_openentry($this->store, $storeProps[PR_FINDER_ENTRYID]);
		if (mapi_last_hresult() != NOERROR) {
			SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->TerminateSearch(): Unable to open search folder (0x%X)", mapi_last_hresult()));

			return false;
		}

		$this->terminateSearchDeleteFolders($finderfolder, $pid, 0);

		return $this->terminateSearchDeleteFolders($finderfolder, "", time() - self::SEARCHFOLDERMAXAGE);
	}

	/**
	 * Deletes obsolete Search-Folder with given parameters.
	 *
	 * @param resource $finderfolder
	 * @param int      $pid
	 * @param int      $since
	 */
	private function terminateSearchDeleteFolders($finderfolder, $pid, $since) {
		$hierarchytable = mapi_folder_gethierarchytable($finderfolder);

		// the folder of a PID by its full name, so that it does not match the PIDs starting with it
		$restriction = [
			RES_CONTENT,
			[
				FUZZYLEVEL => $pid === "" ? FL_PREFIX : FL_FULLSTRING,
				ULPROPTAG => PR_DISPLAY_NAME,
				VALUE => [PR_DISPLAY_NAME => "grommunio-sync Search Folder " . $pid],
			],
		];

		if ($since > 0) {
			$restriction = [
				RES_AND,
				[
					$restriction,
					[RES_PROPERTY,
						[
							RELOP => RELOP_LE,
							ULPROPTAG => PR_LAST_MODIFICATION_TIME,
							VALUE => [PR_LAST_MODIFICATION_TIME => $since],
						],
					],
				],
			];
		}
		if (!mapi_table_restrict($hierarchytable, $restriction, TBL_BATCH)) {
			SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->terminateSearchDeleteFolders(): Unable to restrict the search folder list (0x%X)", mapi_last_hresult()));

			return false;
		}

		foreach (mapi_table_queryallrows($hierarchytable, [PR_ENTRYID]) as $folder) {
			mapi_folder_deletefolder($finderfolder, $folder[PR_ENTRYID]);
		}

		return true;
	}

	/**
	 * Disconnects from the current search provider.
	 *
	 * @return bool
	 */
	public function Disconnect() {
		return true;
	}

	/**
	 * Returns the MAPI store resource for a folderid
	 * This is not part of IBackend but necessary for the ImportChangesICS->MoveMessage() operation if
	 * the destination folder is not in the default store
	 * Note: The current backend store might be changed as IBackend->Setup() is executed.
	 *
	 * @param string $store    target store, could contain a "domain\user" value - if empty default store is returned
	 * @param string $folderid
	 *
	 * @return bool|resource
	 */
	public function GetMAPIStoreForFolderId($store, $folderid) {
		if ($store == false) {
			SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->GetMAPIStoreForFolderId('%s', '%s'): no store specified, returning default store", $store, $folderid));

			return $this->defaultstore;
		}

		// setup the correct store
		if ($this->Setup($store, false, $folderid)) {
			return $this->store;
		}

		SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->GetMAPIStoreForFolderId('%s', '%s'): store is not available", $store, $folderid));

		return false;
	}

	/**
	 * Returns the email address and the display name of the user. Used by autodiscover.
	 *
	 * @param string $username The username
	 *
	 * @return array
	 */
	public function GetUserDetails($username) {
		SLog::Write(LOGLEVEL_WBXML, sprintf("Grommunio->GetUserDetails for '%s'.", $username));
		$zarafauserinfo = @nsp_getuserinfo($username);
		$userDetails['emailaddress'] = (isset($zarafauserinfo['primary_email']) && $zarafauserinfo['primary_email']) ? $zarafauserinfo['primary_email'] : false;
		$userDetails['fullname'] = (isset($zarafauserinfo['fullname']) && $zarafauserinfo['fullname']) ? $zarafauserinfo['fullname'] : false;

		return $userDetails;
	}

	/**
	 * Returns the username of the currently active user.
	 *
	 * @return string
	 */
	public function GetCurrentUsername() {
		return $this->storeName;
	}

	/**
	 * Returns the impersonated user name.
	 *
	 * @return string or false if no user is impersonated
	 */
	public function GetImpersonatedUser() {
		return $this->impersonateUser;
	}

	/**
	 * Returns the authenticated user name.
	 *
	 * @return string
	 */
	public function GetMainUser() {
		return $this->mainUser;
	}

	/**
	 * Indicates if the Backend supports folder statistics.
	 *
	 * @return bool
	 */
	public function HasFolderStats() {
		return true;
	}

	/**
	 * Returns a status indication of the folder.
	 * If there are changes in the folder, the returned value must change.
	 * The returned values are compared with '===' to determine if a folder needs synchronization or not.
	 *
	 * @param string $store    the store where the folder resides
	 * @param string $folderid the folder id
	 *
	 * @return string
	 */
	public function GetFolderStat($store, $folderid) {
		[$user, $domain] = Utils::SplitDomainUser($store);
		if ($user === false) {
			$user = $this->mainUser;
			if ($this->impersonateUser) {
				$user = $this->impersonateUser;
			}
		}

		if (!isset($this->folderStatCache[$user])) {
			$this->folderStatCache[$user] = [];
		}

		// if there is nothing in the cache for a store, load the data for all folders of it
		if (empty($this->folderStatCache[$user])) {
			// get the store
			$userstore = $this->openMessageStore($user);
			$rootfolder = mapi_msgstore_openentry($userstore);
			$hierarchy = mapi_folder_gethierarchytable($rootfolder, CONVENIENT_DEPTH);
			// Search folders are never synchronized, but their content counts are calculated from the search results
			// on every query, which gets very expensive with many (stale) search folders. Leave them out of the table.
			$restriction = [
				RES_PROPERTY,
				[
					RELOP => RELOP_NE,
					ULPROPTAG => PR_FOLDER_TYPE,
					VALUE => [PR_FOLDER_TYPE => FOLDER_SEARCH],
				],
			];
			mapi_table_restrict($hierarchy, $restriction, TBL_BATCH);
			$rows = mapi_table_queryallrows($hierarchy, [PR_SOURCE_KEY, PR_LOCAL_COMMIT_TIME_MAX, PR_CONTENT_COUNT, PR_CONTENT_UNREAD]);

			if (count($rows) == 0) {
				SLog::Write(LOGLEVEL_INFO, sprintf("Grommunio->GetFolderStat(): could not access folder statistics for user '%s'. Probably missing 'read' permissions on the root folder! Folders of this store will be synchronized ONCE per hour only!", $user));
			}

			foreach ($rows as $folder) {
				$commit_time = $folder[PR_LOCAL_COMMIT_TIME_MAX] ?? "0000000000";
				$content_count = $folder[PR_CONTENT_COUNT] ?? -1;
				$content_unread = $folder[PR_CONTENT_UNREAD] ?? -1;

				$this->folderStatCache[$user][bin2hex((string) $folder[PR_SOURCE_KEY])] = $commit_time . "/" . $content_count . "/" . $content_unread;
			}
			SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->GetFolderStat() fetched status information of %d folders for store '%s'", count($this->folderStatCache[$user]), $user));
		}

		// a timestamp that changes once per hour is returned in case there is no data found for this folder. It will be synchronized only once per hour.
		return $this->folderStatCache[$user][$folderid] ?? gmdate("Y-m-d-H");
	}

	/**
	 * Get a list of all folders in the public store that have PR_SYNC_TO_MOBILE set.
	 *
	 * @return array
	 */
	public function GetPublicSyncEnabledFolders() {
		$store = $this->openMessageStore("SYSTEM");
		$pubStore = mapi_msgstore_openentry($store);
		$hierarchyTable = mapi_folder_gethierarchytable($pubStore, CONVENIENT_DEPTH);

		$properties = getPropIdsFromStrings($store, ["synctomobile" => "PT_BOOLEAN:PSETID_GROMOX:synctomobile"]);

		$restriction = [RES_AND, [
			[RES_EXIST,
				[ULPROPTAG => $properties['synctomobile']],
			],
			[RES_PROPERTY,
				[
					RELOP => RELOP_EQ,
					ULPROPTAG => $properties['synctomobile'],
					VALUE => [$properties['synctomobile'] => true],
				],
			],
		]];
		mapi_table_restrict($hierarchyTable, $restriction, TBL_BATCH);
		$rows = mapi_table_queryallrows($hierarchyTable, [PR_DISPLAY_NAME, PR_CONTAINER_CLASS, PR_SOURCE_KEY]);
		$f = [];
		foreach ($rows as $row) {
			$folderid = bin2hex((string) $row[PR_SOURCE_KEY]);
			$f[$folderid] = [
				'store' => 'SYSTEM',
				'flags' => DeviceManager::FLD_FLAGS_NONE,
				'folderid' => $folderid,
				'parentid' => '0',
				'name' => $row[PR_DISPLAY_NAME],
				'type' => MAPIUtils::GetFolderTypeFromContainerClass($row[PR_CONTAINER_CLASS]),
			];
		}

		return $f;
	}

	/*----------------------------------------------------------------------------------------------------------
	 * Implementation of the IStateMachine interface
	 */

	/**
	 * Gets a hash value indicating the latest dataset of the named
	 * state with a specified key and counter.
	 * If the state is changed between two calls of this method
	 * the returned hash should be different.
	 *
	 * @param string $devid   the device id
	 * @param string $type    the state type
	 * @param string $key     (opt)
	 * @param string $counter (opt)
	 *
	 * @return string
	 *
	 * @throws StateNotFoundException
	 */
	public function GetStateHash($devid, $type, $key = false, $counter = false) {
		try {
			$stateMessage = $this->getStateMessage($devid, $type, $key, $counter);
			$stateMessageProps = mapi_getprops($stateMessage, [PR_LAST_MODIFICATION_TIME]);
			if (isset($stateMessageProps[PR_LAST_MODIFICATION_TIME])) {
				return $stateMessageProps[PR_LAST_MODIFICATION_TIME];
			}
		}
		catch (StateNotFoundException) {
		}

		return "0";
	}

	/**
	 * Gets a state for a specified key and counter.
	 * This method should call IStateMachine->CleanStates()
	 * to remove older states (same key, previous counters).
	 *
	 * @param string $devid       the device id
	 * @param string $type        the state type
	 * @param string $key         (opt)
	 * @param string $counter     (opt)
	 * @param string $cleanstates (opt)
	 *
	 * @return mixed
	 *
	 * @throws StateNotFoundException, StateInvalidException, UnavailableException
	 */
	public function GetState($devid, $type, $key = false, $counter = false, $cleanstates = true) {
		if ($counter && $cleanstates) {
			$this->CleanStates($devid, $type, $key, $counter);
			// also clean failsafe state for previous counter
			if ($key == false) {
				$this->CleanStates($devid, $type, IStateMachine::FAILSAFE, $counter);
			}
		}
		$stateMessage = $this->getStateMessage($devid, $type, $key, $counter);

		try {
			$state = base64_decode(readMapiPropStream($stateMessage, PR_BODY));
		}
		catch (MAPIException $ex) {
			$ex->setHandled();

			throw new StateNotFoundException(sprintf("Grommunio->GetState(): Could not read the state message of '%s' (counter: %s): 0x%08X", $key, Utils::PrintAsString($counter), $ex->getCode()));
		}

		if ($state && $state[0] === '{') {
			$jsonDec = json_decode($state);
			if (isset($jsonDec->gsSyncStateClass)) {
				$gsObj = new $jsonDec->gsSyncStateClass();
				$gsObj->jsonDeserialize($jsonDec);
				$gsObj->postUnserialize();
			}
		}

		return isset($gsObj) && is_object($gsObj) ? $gsObj : $state;
	}

	/**
	 * Writes ta state to for a key and counter.
	 *
	 * @param mixed  $state
	 * @param string $devid   the device id
	 * @param string $type    the state type
	 * @param string $key     (opt)
	 * @param int    $counter (opt)
	 *
	 * @return bool
	 *
	 * @throws StateInvalidException, UnavailableException
	 */
	public function SetState($state, $devid, $type, $key = false, $counter = false) {
		return $this->setStateMessage($state, $devid, $type, $key, $counter);
	}

	/**
	 * Cleans up all older states.
	 * If called with a $counter, all states previous state counter can be removed.
	 * If additionally the $thisCounterOnly flag is true, only that specific counter will be removed.
	 * If called without $counter, all keys (independently from the counter) can be removed.
	 *
	 * @param string $devid           the device id
	 * @param string $type            the state type
	 * @param string $key
	 * @param string $counter         (opt)
	 * @param string $thisCounterOnly (opt) if provided, the exact counter only will be removed
	 *
	 * @throws StateInvalidException
	 */
	public function CleanStates($devid, $type, $key, $counter = false, $thisCounterOnly = false) {
		if (!$this->stateFolder) {
			$this->getStateFolder($devid);
			if (!$this->stateFolder) {
				throw new StateNotFoundException(sprintf(
					"Grommunio->getStateMessage(): Could not locate the state folder for device '%s'",
					$devid
				));
			}
		}
		if ($type == IStateMachine::FAILSAFE && $counter && $counter > 1) {
			--$counter;
		}
		$messageName = rtrim((($key !== false) ? $key . "-" : "") . (($type !== "") ? $type : ""), "-");
		$restriction = $this->getStateMessageRestriction($messageName, $counter, $thisCounterOnly);
		$stateFolderContents = mapi_folder_getcontentstable($this->stateFolder, MAPI_ASSOCIATED);
		if ($stateFolderContents) {
			mapi_table_restrict($stateFolderContents, $restriction);
			$rowCnt = mapi_table_getrowcount($stateFolderContents);
			SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->CleanStates(): Found %d states to clean (%s) %s", $rowCnt, $messageName, Utils::PrintAsString($counter)));
			if ($rowCnt > 0) {
				$rows = mapi_table_queryallrows($stateFolderContents, [PR_ENTRYID]);
				$entryids = [];
				foreach ($rows as $row) {
					$entryids[] = $row[PR_ENTRYID];
				}
				mapi_folder_deletemessages($this->stateFolder, $entryids, DELETE_HARD_DELETE);
			}
		}
	}

	/**
	 * Links a user to a device.
	 *
	 * @param string $username
	 * @param string $devid
	 *
	 * @return bool indicating if the user was added or not (existed already)
	 */
	public function LinkUserDevice($username, $devid) {
		$device = [$devid => time()];
		$this->setDeviceUserData($this->type, $device, $username, -1, $subkey = -1, $doCas = "merge");

		return false;
	}

	/**
	 * Returns the current version of the state files
	 * grommunio:  This is not relevant atm. IStateMachine::STATEVERSION_02 will match GSync::GetLatestStateVersion().
	 *          If it might be required to update states in the future, this could be implemented on a store level,
	 *          where states are then migrated "on-the-fly"
	 *          or
	 *          in a global settings where all states in all stores are migrated once.
	 *
	 * @return int
	 */
	public function GetStateVersion() {
		return IStateMachine::STATEVERSION_02;
	}

	/**
	 * Sets the current version of the state files.
	 *
	 * @param int $version the new supported version
	 *
	 * @return bool
	 */
	public function SetStateVersion($version) {
		return true;
	}

	/**
	 * Returns MAPIFolder object which contains the state information.
	 * Creates this folder if it is not available yet.
	 *
	 * @param string $devid the device id
	 *
	 * @return MAPIFolder
	 */
	private function getStateFolder($devid) {
		// Options request doesn't send device id
		if (strlen($devid) == 0) {
			return false;
		}
		// Try to get the state folder id from redis
		if (!$this->stateFolder) {
			$folderentryid = $this->getDeviceUserData($this->userDeviceData, $devid, $this->storeName, "statefolder");
			if ($folderentryid) {
				$this->stateFolder = mapi_msgstore_openentry($this->defaultstore, hex2bin((string) $folderentryid));
			}
		}

		// fallback code
		if (!$this->stateFolder && $this->defaultstore) {
			SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->getStateFolder(): state folder for device not set in cache - search/create it"));
			$rootfolder = mapi_msgstore_openentry($this->defaultstore);
			$stateRootFolder = false;
			if ($rootfolder) {
				$hierarchy = mapi_folder_gethierarchytable($rootfolder, CONVENIENT_DEPTH);
				if ($hierarchy) {
					$restriction = $this->getStateFolderRestriction(STORE_STATE_FOLDER);
					mapi_table_restrict($hierarchy, $restriction);
					$rowCnt = mapi_table_getrowcount($hierarchy);
					if ($rowCnt > 1) {
						SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->getStateFolder(): expected 1 store state folder, found %d", $rowCnt));
					}
					if ($rowCnt > 0) {
						$hierarchyRows = mapi_table_queryrows($hierarchy, [PR_ENTRYID], 0, 1);
						if ($hierarchyRows) {
							$stateRootFolder = mapi_msgstore_openentry($this->defaultstore, $hierarchyRows[0][PR_ENTRYID]);
						}
					}
				}
			}
			if (!$stateRootFolder && $rootfolder) {
				$stateRootFolder = mapi_folder_createfolder($rootfolder, STORE_STATE_FOLDER, "");
				if ($stateRootFolder) {
					mapi_setprops($stateRootFolder, [PR_ATTR_HIDDEN => true]);
				}
				else {
					SLog::Write(LOGLEVEL_ERROR, sprintf("Grommunio->getStateFolder(): unable to create the store state folder: 0x%08X", mapi_last_hresult()));
				}
			}

			if ($stateRootFolder) {
				$hierarchy = mapi_folder_gethierarchytable($stateRootFolder, CONVENIENT_DEPTH);
				$restriction = $this->getStateFolderRestriction($devid);
				mapi_table_restrict($hierarchy, $restriction);
				$rowCnt = mapi_table_getrowcount($hierarchy);
				SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->getStateFolder(): found %d device state folders", $rowCnt));
				if ($rowCnt > 1) {
					SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->getStateFolder(): expected 1 state folder for device '%s', found %d - using the first one", $devid, $rowCnt));
				}
				if ($rowCnt > 0) {
					$hierarchyRows = mapi_table_queryrows($hierarchy, [PR_ENTRYID], 0, 1);
					$this->stateFolder = mapi_msgstore_openentry($this->defaultstore, $hierarchyRows[0][PR_ENTRYID]);
					SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->getStateFolder(): %s", bin2hex((string) $hierarchyRows[0][PR_ENTRYID])));
					// put found id in redis
					if ($devid) {
						$this->setDeviceUserData($this->userDeviceData, bin2hex((string) $hierarchyRows[0][PR_ENTRYID]), $devid, $this->storeName, "statefolder");
					}
				}
				else {
					$devStateFolder = mapi_folder_createfolder($stateRootFolder, $devid, "");
					if ($devStateFolder) {
						// we don't cache the entryid in redis, because this will happen on the next request anyway
						$devStateFolderProps = mapi_getprops($devStateFolder);
						$this->stateFolder = mapi_msgstore_openentry($this->defaultstore, $devStateFolderProps[PR_ENTRYID]);
						mapi_setprops($this->stateFolder, [PR_ATTR_HIDDEN => true]);
					}
					else {
						// the state folder stays unset, the state functions throw StateNotFoundException
						SLog::Write(LOGLEVEL_ERROR, sprintf("Grommunio->getStateFolder(): unable to create the state folder for device '%s': 0x%08X", $devid, mapi_last_hresult()));
					}
				}
			}
		}

		return $this->stateFolder;
	}

	/**
	 * Returns the associated MAPIMessage which contains the state information.
	 *
	 * @param string $devid            the device id
	 * @param string $type             the state type
	 * @param string $key              (opt)
	 * @param string $counter          state counter
	 * @param mixed  $logStateNotFound
	 *
	 * @return MAPIMessage
	 *
	 * @throws StateNotFoundException
	 */
	private function getStateMessage($devid, $type, $key, $counter, $logStateNotFound = true) {
		if (!$this->stateFolder) {
			$this->getStateFolder(Request::GetDeviceID());
			if (!$this->stateFolder) {
				throw new StateNotFoundException(sprintf(
					"Grommunio->getStateMessage(): Could not locate the state folder for device '%s'",
					$devid
				));
			}
		}
		$messageName = rtrim((($key !== false) ? $key . "-" : "") . (($type !== "") ? $type : ""), "-");
		$restriction = $this->getStateMessageRestriction($messageName, $counter, true);
		$stateFolderContents = mapi_folder_getcontentstable($this->stateFolder, MAPI_ASSOCIATED);
		if ($stateFolderContents) {
			mapi_table_restrict($stateFolderContents, $restriction);
			// another request may remove the state meanwhile, so the rows are
			// read at once, and an empty entry id would open the store root
			$stateFolderRows = mapi_table_queryrows($stateFolderContents, [PR_ENTRYID], 0, 2) ?: [];
			if (count($stateFolderRows) == 1 && !empty($stateFolderRows[0][PR_ENTRYID])) {
				try {
					$stateMessage = mapi_msgstore_openentry($this->defaultstore, $stateFolderRows[0][PR_ENTRYID]);
					if ($stateMessage) {
						return $stateMessage;
					}
				}
				catch (MAPIException $ex) {
					$ex->setHandled();
				}
			}
			elseif (count($stateFolderRows) > 1) {
				SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->getStateMessage(): Cleaning up duplicated state messages '%s' (%d)", $messageName, mapi_table_getrowcount($stateFolderContents)));
				$this->CleanStates($devid, $type, $key, $counter, true);
			}
		}

		throw new StateNotFoundException(
			sprintf(
				"Grommunio->getStateMessage(): Could not locate the state message '%s' (counter: %s)",
				$messageName,
				Utils::PrintAsString($counter)
			),
			0,
			null,
			$logStateNotFound ? false : LOGLEVEL_WBXMLSTACK
		);
	}

	/**
	 * Writes ta state to for a key and counter.
	 *
	 * @param mixed  $state
	 * @param string $devid   the device id
	 * @param string $type    the state type
	 * @param string $key     (opt)
	 * @param int    $counter (opt)
	 *
	 * @return bool
	 *
	 * @throws StateInvalidException, UnavailableException
	 */
	private function setStateMessage($state, $devid, $type, $key = false, $counter = false) {
		if (!$this->stateFolder) {
			throw new StateNotFoundException(sprintf("Grommunio->setStateMessage(): Could not locate the state folder for device '%s'", $devid));
		}

		try {
			$stateMessage = $this->getStateMessage($devid, $type, $key, $counter, false);
		}
		catch (StateNotFoundException) {
			// if message is not available, try to create a new one
			$stateMessage = mapi_folder_createmessage($this->stateFolder, MAPI_ASSOCIATED);
			if (mapi_last_hresult()) {
				SLog::Write(LOGLEVEL_ERROR, sprintf("Grommunio->setStateMessage(): Could not create new state message, mapi_folder_createmessage: 0x%08X", mapi_last_hresult()));

				return false;
			}

			$messageName = rtrim((($key !== false) ? $key . "-" : "") . (($type !== "") ? $type : ""), "-");
			SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->setStateMessage(): creating new state message '%s' (counter: %s)", $messageName, Utils::PrintAsString($counter)));
			mapi_setprops($stateMessage, [PR_DISPLAY_NAME => $messageName, PR_MESSAGE_CLASS => 'IPM.Note.GrommunioState']);
		}
		if ($stateMessage) {
			$jsonEncodedState = is_object($state) || is_array($state) ? json_encode($state, JSON_INVALID_UTF8_IGNORE | JSON_UNESCAPED_UNICODE) : $state;

			$encodedState = base64_encode((string) $jsonEncodedState);
			$encodedStateLength = strlen($encodedState);

			try {
				mapi_setprops($stateMessage, [PR_LAST_VERB_EXECUTED => is_int($counter) ? $counter : 0]);
				writeMapiPropStream($stateMessage, PR_BODY, $encodedState);
				$saved = mapi_savechanges($stateMessage);
			}
			catch (MAPIException $ex) {
				$ex->setHandled();
				$saved = false;
			}
			// another request removed the state, it is not created again
			if (!$saved) {
				SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->setStateMessage(): Could not save the state message of '%s' (counter: %s): 0x%08X", $key, Utils::PrintAsString($counter), mapi_last_hresult()));

				return false;
			}

			return $encodedStateLength;
		}

		return false;
	}

	/**
	 * Returns the restriction for the state folder name.
	 *
	 * @param string $folderName the state folder name
	 *
	 * @return array
	 */
	private function getStateFolderRestriction($folderName) {
		return [RES_AND, [
			[RES_PROPERTY,
				[RELOP => RELOP_EQ,
					ULPROPTAG => PR_DISPLAY_NAME,
					VALUE => $folderName,
				],
			],
			[RES_PROPERTY,
				[RELOP => RELOP_EQ,
					ULPROPTAG => PR_ATTR_HIDDEN,
					VALUE => true,
				],
			],
		]];
	}

	/**
	 * Returns the restriction for the associated message in the state folder.
	 *
	 * @param string $messageName     the message name
	 * @param string $counter         counter
	 * @param string $thisCounterOnly (opt) if provided, restrict to the exact counter
	 *
	 * @return array
	 */
	private function getStateMessageRestriction($messageName, $counter, $thisCounterOnly = false) {
		return [RES_AND, [
			[RES_PROPERTY,
				[RELOP => RELOP_EQ,
					ULPROPTAG => PR_DISPLAY_NAME,
					VALUE => $messageName,
				],
			],
			[RES_PROPERTY,
				[RELOP => RELOP_EQ,
					ULPROPTAG => PR_MESSAGE_CLASS,
					VALUE => 'IPM.Note.GrommunioState',
				],
			],
			[RES_PROPERTY,
				[RELOP => $thisCounterOnly ? RELOP_EQ : RELOP_LT,
					ULPROPTAG => PR_LAST_VERB_EXECUTED,
					VALUE => $counter,
				],
			],
		]];
	}

	/*----------------------------------------------------------------------------------------------------------
	 * Private methods
	 */

	/**
	 * Checks if all stores check in the changes sink are still available.
	 *
	 * @return bool
	 */
	private function checkAdvisedSinkStores() {
		foreach ($this->changesSinkStores as $store) {
			$error_state = false;
			$stateFolderCount = 0;

			try {
				$stateFolderContents = @mapi_folder_getcontentstable($this->stateFolder, MAPI_ASSOCIATED);
				if ($stateFolderContents) {
					$stateFolderCount = mapi_table_getrowcount($stateFolderContents);
				}
				else {
					$error_state = true;
				}
			}
			catch (Exception|TypeError) {
				$error_state = true;
			}
			if ($error_state || (isset($stateFolderContents) && $stateFolderContents === false) || $stateFolderCount == 0 || mapi_last_hresult()) {
				SLog::Write(LOGLEVEL_INFO, sprintf("Grommunio->checkAdvisedSinkStores(): could not access advised store store '%s' - failed with code 0x%08X", $store, mapi_last_hresult()));

				return false;
			}
		}

		return true;
	}

	/**
	 * Returns a hash representing changes in the hierarchy of the main user.
	 * It changes if a folder is added, renamed or deleted.
	 *
	 * @return string
	 */
	private function getHierarchyHash() {
		$storeProps = mapi_getprops($this->defaultstore, [PR_IPM_SUBTREE_ENTRYID]);
		$rootfolder = mapi_msgstore_openentry($this->defaultstore, $storeProps[PR_IPM_SUBTREE_ENTRYID]);
		$hierarchy = mapi_folder_gethierarchytable($rootfolder, CONVENIENT_DEPTH);

		return md5(serialize(mapi_table_queryallrows($hierarchy, [PR_DISPLAY_NAME, PR_PARENT_ENTRYID])));
	}

	/**
	 * Advises a store to the changes sink.
	 *
	 * @param mapistore $store store to be advised
	 *
	 * @return bool
	 */
	private function adviseStoreToSink($store) {
		// check if we already advised the store
		if (!in_array($store, $this->changesSinkStores)) {
			// an empty entryid advises the whole store
			mapi_msgstore_advise($store, '', fnevNewMail | fnevObjectModified | fnevObjectCreated | fnevObjectMoved | fnevObjectDeleted, $this->changesSink);

			if (mapi_last_hresult()) {
				SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->adviseStoreToSink(): failed to advised store '%s' with code 0x%08X. Polling will be performed.", $store, mapi_last_hresult()));

				return false;
			}

			SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->adviseStoreToSink(): advised store '%s'", $store));
			$this->changesSinkStores[] = $store;
		}

		return true;
	}

	/**
	 * Open the store marked with PR_DEFAULT_STORE = TRUE
	 * if $return_public is set, the public store is opened.
	 *
	 * @param string $user User which store should be opened
	 *
	 * @return bool
	 */
	private function openMessageStore($user) {
		// During PING requests the operations store has to be switched constantly
		// the cache prevents the same store opened several times
		if (isset($this->storeCache[$user])) {
			return $this->storeCache[$user];
		}

		$entryid = false;
		$return_public = false;

		if (strtoupper($user) == 'SYSTEM') {
			$return_public = true;
		}

		// loop through the storestable if authenticated user of public folder
		if ($user == $this->mainUser || $return_public === true) {
			// Find the default store
			$storestables = mapi_getmsgstorestable($this->session);
			$result = mapi_last_hresult();

			if ($result == NOERROR) {
				$rows = mapi_table_queryallrows($storestables, [PR_ENTRYID, PR_DEFAULT_STORE, PR_MDB_PROVIDER]);
				$result = mapi_last_hresult();
				if ($result != NOERROR || !is_array($rows)) {
					SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->openMessageStore('%s'): Could not get storestables information 0x%08X", $user, $result));

					return false;
				}

				foreach ($rows as $row) {
					if (!$return_public && isset($row[PR_DEFAULT_STORE]) && $row[PR_DEFAULT_STORE] == true) {
						$entryid = $row[PR_ENTRYID];

						break;
					}
					if ($return_public && isset($row[PR_MDB_PROVIDER]) && $row[PR_MDB_PROVIDER] == ZARAFA_STORE_PUBLIC_GUID) {
						$entryid = $row[PR_ENTRYID];

						break;
					}
				}
			}
		}
		else {
			if (!$this->defaultstore) {
				SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->openMessageStore('%s'): default store is not available", $user));

				return false;
			}
			$entryid = @mapi_msgstore_createentryid($this->defaultstore, $user);
		}

		if ($entryid) {
			$store = @mapi_openmsgstore($this->session, $entryid);

			if (!$store) {
				SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->openMessageStore('%s'): Could not open store", $user));

				return false;
			}

			// add this store to the cache
			if (!isset($this->storeCache[$user])) {
				$this->storeCache[$user] = $store;
			}

			// g-sync135: always use SMTP address (issue with altnames)
			if (!$return_public) {
				$addressbook = $this->getAddressbook();
				$storeProps = mapi_getprops($store, [PR_MAILBOX_OWNER_ENTRYID]);
				$mailuser = mapi_ab_openentry($addressbook, $storeProps[PR_MAILBOX_OWNER_ENTRYID]);
				$smtpProps = mapi_getprops($mailuser, [PR_SMTP_ADDRESS]);
				if (isset($smtpProps[PR_SMTP_ADDRESS])) {
					Request::SetUserIdentifier($smtpProps[PR_SMTP_ADDRESS]);
				}
			}

			SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->openMessageStore('%s'): Found '%s' store: '%s'", $user, ($return_public) ? 'PUBLIC' : 'DEFAULT', $store));

			return $store;
		}

		SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->openMessageStore('%s'): No store found for this user", $user));

		return false;
	}

	/**
	 * Checks if the logged in user has secretary permissions on a folder.
	 *
	 * @param resource $store
	 * @param string   $folderid
	 * @param mixed    $entryid
	 *
	 * @return bool
	 */
	public function HasSecretaryACLs($store, $folderid, $entryid = false) {
		if (!$entryid) {
			$entryid = mapi_msgstore_entryidfromsourcekey($store, hex2bin($folderid));
			if (!$entryid) {
				SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->HasSecretaryACLs(): error, no entryid resolved for %s on store %s", $folderid, $store));

				return false;
			}
		}

		$folder = mapi_msgstore_openentry($store, $entryid);
		if (!$folder) {
			SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->HasSecretaryACLs(): error, could not open folder with entryid %s on store %s", bin2hex((string) $entryid), $store));

			return false;
		}

		$props = mapi_getprops($folder, [PR_RIGHTS]);
		if (isset($props[PR_RIGHTS]) &&
			($props[PR_RIGHTS] & ecRightsReadAny) &&
			($props[PR_RIGHTS] & ecRightsCreate) &&
			($props[PR_RIGHTS] & ecRightsEditOwned) &&
			($props[PR_RIGHTS] & ecRightsDeleteOwned) &&
			($props[PR_RIGHTS] & ecRightsEditAny) &&
			($props[PR_RIGHTS] & ecRightsDeleteAny) &&
			($props[PR_RIGHTS] & ecRightsFolderVisible)) {
			return true;
		}

		return false;
	}

	/**
	 * The meta function for out of office settings.
	 *
	 * @param SyncObject $oof
	 */
	private function settingsOOF(&$oof) {
		// if oof state is set it must be set of oof and get otherwise
		if (isset($oof->oofstate)) {
			$this->settingsOofSet($oof);
		}
		else {
			$this->settingsOofGet($oof);
		}
	}

	/**
	 * Gets the out of office settings.
	 *
	 * @param SyncObject $oof
	 */
	private function settingsOofGet(&$oof) {
		$oofprops = mapi_getprops($this->defaultstore, [PR_EC_OUTOFOFFICE, PR_EC_OUTOFOFFICE_MSG, PR_EC_OUTOFOFFICE_SUBJECT, PR_EC_OUTOFOFFICE_FROM, PR_EC_OUTOFOFFICE_UNTIL, PR_EC_ALLOW_EXTERNAL, PR_EC_EXTERNAL_AUDIENCE, PR_EC_EXTERNAL_REPLY]);
		$oof->oofstate = SYNC_SETTINGSOOF_DISABLED;
		$oof->Status = SYNC_SETTINGSSTATUS_SUCCESS;
		if ($oofprops != false) {
			// 1 replies always, 2 only between from and until
			$oofstate = (int) ($oofprops[PR_EC_OUTOFOFFICE] ?? 0);
			$oof->oofstate = $oofstate ? SYNC_SETTINGSOOF_GLOBAL : SYNC_SETTINGSOOF_DISABLED;
			$oof->oofmessage[] = $this->createOofMessage("appliesToInternal", $oof->oofstate, $oofprops[PR_EC_OUTOFOFFICE_MSG] ?? "", $oof->bodytype);

			// gromox has one reply for all external senders, PR_EC_EXTERNAL_AUDIENCE
			// restricts it to known senders (contacts) - like EWS ExternalAudience "Known"
			$allowExternal = !empty($oofprops[PR_EC_ALLOW_EXTERNAL]);
			$knownOnly = !empty($oofprops[PR_EC_EXTERNAL_AUDIENCE]);
			$externalReply = $oofprops[PR_EC_EXTERNAL_REPLY] ?? "";
			$oof->oofmessage[] = $this->createOofMessage("appliesToExternal", $allowExternal ? 1 : 0, $externalReply, $oof->bodytype);
			$oof->oofmessage[] = $this->createOofMessage("appliesToExternalUnknown", ($allowExternal && !$knownOnly) ? 1 : 0, $externalReply, $oof->bodytype);

			// check whether time based out of office is set
			if ($oofstate == 2 && isset($oofprops[PR_EC_OUTOFOFFICE_FROM], $oofprops[PR_EC_OUTOFOFFICE_UNTIL])) {
				$now = time();
				if ($now > $oofprops[PR_EC_OUTOFOFFICE_FROM] && $now > $oofprops[PR_EC_OUTOFOFFICE_UNTIL]) {
					// Out of office is set but the date is in the past. Set the state to disabled.
					$oof->oofstate = SYNC_SETTINGSOOF_DISABLED;
					@mapi_setprops($this->defaultstore, [PR_EC_OUTOFOFFICE => false]);
					@mapi_deleteprops($this->defaultstore, [PR_EC_OUTOFOFFICE_FROM, PR_EC_OUTOFOFFICE_UNTIL]);
					SLog::Write(LOGLEVEL_INFO, "Grommunio->settingsOofGet(): Out of office is set but the from and until are in the past. Disabling out of office.");
				}
				elseif ($oofprops[PR_EC_OUTOFOFFICE_FROM] < $oofprops[PR_EC_OUTOFOFFICE_UNTIL]) {
					$oof->oofstate = SYNC_SETTINGSOOF_TIMEBASED;
					$oof->starttime = $oofprops[PR_EC_OUTOFOFFICE_FROM];
					$oof->endtime = $oofprops[PR_EC_OUTOFOFFICE_UNTIL];
				}
				else {
					SLog::Write(LOGLEVEL_WARN, sprintf(
						"Grommunio->settingsOofGet(): Time based out of office set but end time ('%s') is before startime ('%s').",
						date("Y-m-d H:i:s", $oofprops[PR_EC_OUTOFOFFICE_FROM]),
						date("Y-m-d H:i:s", $oofprops[PR_EC_OUTOFOFFICE_UNTIL])
					));
					$oof->Status = SYNC_SETTINGSSTATUS_PROTOCOLLERROR;
				}
			}
			elseif ($oofstate == 2) {
				SLog::Write(LOGLEVEL_WARN, sprintf(
					"Grommunio->settingsOofGet(): Time based out of office set but either start time ('%s') or end time ('%s') is missing.",
					isset($oofprops[PR_EC_OUTOFOFFICE_FROM]) ? date("Y-m-d H:i:s", $oofprops[PR_EC_OUTOFOFFICE_FROM]) : 'empty',
					isset($oofprops[PR_EC_OUTOFOFFICE_UNTIL]) ? date("Y-m-d H:i:s", $oofprops[PR_EC_OUTOFOFFICE_UNTIL]) : 'empty'
				));
				$oof->Status = SYNC_SETTINGSSTATUS_PROTOCOLLERROR;
			}
		}
		else {
			SLog::Write(LOGLEVEL_WARN, "Grommunio->Unable to get out of office information");
		}

		// unset body type for oof in order not to stream it
		unset($oof->bodytype);
	}

	/**
	 * Sets the out of office settings.
	 *
	 * @param SyncObject $oof
	 */
	private function settingsOofSet(&$oof) {
		$oof->Status = SYNC_SETTINGSSTATUS_SUCCESS;
		$props = [];
		if ($oof->oofstate == SYNC_SETTINGSOOF_GLOBAL || $oof->oofstate == SYNC_SETTINGSOOF_TIMEBASED) {
			// gromox only honours the from/until dates with state 2
			$props[PR_EC_OUTOFOFFICE] = $oof->oofstate == SYNC_SETTINGSOOF_TIMEBASED ? 2 : 1;
			$externalKnown = $externalUnknown = null;
			foreach ($oof->oofmessage as $oofmessage) {
				if (isset($oofmessage->appliesToInternal)) {
					$props[PR_EC_OUTOFOFFICE_MSG] = $oofmessage->replymessage ?? "";
					$props[PR_EC_OUTOFOFFICE_SUBJECT] = "Out of office";
				}
				elseif (isset($oofmessage->appliesToExternal)) {
					$externalKnown = $oofmessage;
				}
				elseif (isset($oofmessage->appliesToExternalUnknown)) {
					$externalUnknown = $oofmessage;
				}
			}
			if ($externalKnown !== null || $externalUnknown !== null) {
				// gromox has one reply for all external senders: replying to unknown
				// senders means all of them, known senders only sets PR_EC_EXTERNAL_AUDIENCE
				$knownEnabled = !empty($externalKnown->enabled);
				$unknownEnabled = !empty($externalUnknown->enabled);
				$props[PR_EC_ALLOW_EXTERNAL] = $knownEnabled || $unknownEnabled;
				if ($props[PR_EC_ALLOW_EXTERNAL]) {
					$props[PR_EC_EXTERNAL_AUDIENCE] = !$unknownEnabled;
				}
				$replySource = $knownEnabled ? $externalKnown : ($unknownEnabled ? $externalUnknown : null);
				if (isset($replySource->replymessage)) {
					$props[PR_EC_EXTERNAL_REPLY] = $replySource->replymessage;
				}
			}
			if ($oof->oofstate == SYNC_SETTINGSOOF_TIMEBASED) {
				if (isset($oof->starttime, $oof->endtime)) {
					$props[PR_EC_OUTOFOFFICE_FROM] = $oof->starttime;
					$props[PR_EC_OUTOFOFFICE_UNTIL] = $oof->endtime;
				}
				else {
					// a time based out of office requires both dates, keep the current settings
					SLog::Write(LOGLEVEL_WARN, "Grommunio->settingsOofSet(): time based out of office without start and end time");
					$oof->Status = SYNC_SETTINGSSTATUS_PROTOCOLLERROR;

					return false;
				}
			}
			else {
				$deleteProps = [PR_EC_OUTOFOFFICE_FROM, PR_EC_OUTOFOFFICE_UNTIL];
			}
		}
		elseif ($oof->oofstate == SYNC_SETTINGSOOF_DISABLED) {
			$props[PR_EC_OUTOFOFFICE] = false;
			$deleteProps = [PR_EC_OUTOFOFFICE_FROM, PR_EC_OUTOFOFFICE_UNTIL];
		}

		if (!empty($props)) {
			@mapi_setprops($this->defaultstore, $props);
			$result = mapi_last_hresult();
			if ($result != NOERROR) {
				SLog::Write(LOGLEVEL_ERROR, sprintf("Grommunio->settingsOofSet(): Setting oof information failed (%X)", $result));

				return false;
			}
		}

		if (!empty($deleteProps)) {
			@mapi_deleteprops($this->defaultstore, $deleteProps);
		}

		return true;
	}

	/**
	 * Creates an out of office message for one audience.
	 *
	 * @param string $appliesTo    appliesToInternal, appliesToExternal or appliesToExternalUnknown
	 * @param int    $enabled
	 * @param string $replymessage
	 * @param string $bodytype
	 *
	 * @return SyncOOFMessage
	 */
	private function createOofMessage($appliesTo, $enabled, $replymessage, $bodytype) {
		$oofmessage = new SyncOOFMessage();
		$oofmessage->{$appliesTo} = "";
		$oofmessage->enabled = $enabled;
		$oofmessage->replymessage = $replymessage;
		$oofmessage->bodytype = $bodytype;

		return $oofmessage;
	}

	/**
	 * Gets the user's email address from server.
	 *
	 * @param SyncObject $userinformation
	 */
	private function settingsUserInformation(&$userinformation) {
		if (!isset($this->defaultstore) || !isset($this->mainUser)) {
			SLog::Write(LOGLEVEL_ERROR, "Grommunio->settingsUserInformation(): The store or user are not available for getting user information");

			return false;
		}
		$user = nsp_getuserinfo(Request::GetUserIdentifier());
		if ($user != false) {
			$userinformation->Status = SYNC_SETTINGSSTATUS_USERINFO_SUCCESS;
			if (Request::GetProtocolVersion() >= 14.1) {
				$account = new SyncAccount();
				$emailaddresses = new SyncEmailAddresses();
				$emailaddresses->smtpaddress[] = $user["primary_email"];
				$emailaddresses->primarysmtpaddress = $user["primary_email"];
				$account->emailaddresses = $emailaddresses;
				$userinformation->accounts[] = $account;
			}
			else {
				$userinformation->emailaddresses[] = $user["primary_email"];
			}

			return true;
		}
		SLog::Write(LOGLEVEL_ERROR, sprintf("Grommunio->settingsUserInformation(): Getting user information failed: nsp_getuserinfo(%X)", mapi_last_hresult()));

		return false;
	}

	/**
	 * Gets the rights management templates from the server.
	 *
	 * @param SyncObject $rmTemplates
	 */
	private function settingsRightsManagementTemplates(&$rmTemplates) {
		/* Currently there is no information rights management feature in
		 * the grommunio backend, so just return the status and empty
		 * SyncRightsManagementTemplates tag.
		 * Once it's available, it would be something like:

		$rmTemplate = new SyncRightsManagementTemplate();
		$rmTemplate->id = "some-template-id-eg-guid";
		$rmTemplate->name = "Template name";
		$rmTemplate->description = "What does the template do. E.g. it disables forward and reply.";
		$rmTemplates->rmtemplates[] = $rmTemplate;
		 */
		$rmTemplates->Status = SYNC_COMMONSTATUS_IRMFEATUREDISABLED;
		$rmTemplates->rmtemplates = [];
	}

	/**
	 * Sets the importance and priority of a message from a RFC822 message headers.
	 *
	 * @param int   $xPriority
	 * @param array $mapiprops
	 * @param mixed $sendMailProps
	 */
	private function getImportanceAndPriority($xPriority, &$mapiprops, $sendMailProps) {
		switch ($xPriority) {
			case 1:
			case 2:
				$priority = PRIO_URGENT;
				$importance = IMPORTANCE_HIGH;
				break;

			case 4:
			case 5:
				$priority = PRIO_NONURGENT;
				$importance = IMPORTANCE_LOW;
				break;

			case 3:
			default:
				$priority = PRIO_NORMAL;
				$importance = IMPORTANCE_NORMAL;
				break;
		}
		$mapiprops[$sendMailProps["importance"]] = $importance;
		$mapiprops[$sendMailProps["priority"]] = $priority;
	}

	/**
	 * Forwards a calendar item as meeting request to the forwardees of a
	 * SmartForward (AS 16.0+), with the body of the request prepended.
	 *
	 * @param SyncSendMail $sm
	 *
	 * @return bool
	 *
	 * @throws StatusException
	 */
	private function forwardCalendarItem($sm) {
		if (empty($sm->forwardees) || empty($sm->source->itemid) || empty($sm->source->folderid)) {
			throw new StatusException("Grommunio->forwardCalendarItem(): forwardees and the source item are required", SYNC_COMMONSTATUS_INVALIDSMARTFORWARDPARAMETERS);
		}
		// a single occurrence is sent as exception by forwardMeetingRequest()
		$forward = method_exists('Meetingrequest', 'forwardMeetingRequest');
		if (!empty($sm->source->instanceid) && !$forward) {
			throw new StatusException(sprintf("Grommunio->forwardCalendarItem(): forwarding the occurrence '%s' is not supported", $sm->source->instanceid), SYNC_COMMONSTATUS_INVALIDSMARTFORWARDPARAMETERS);
		}

		$recipients = [];
		$ab = $this->getAddressbook();
		foreach ($sm->forwardees as $forwardee) {
			$email = trim((string) ($forwardee->email ?? ''));
			if (!($forwardee instanceof SyncForwardee) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
				throw new StatusException(sprintf("Grommunio->forwardCalendarItem(): invalid forwardee '%s'", $email), SYNC_COMMONSTATUS_INVALIDSMARTFORWARDPARAMETERS);
			}
			$name = !empty($forwardee->name) ? $forwardee->name : $email;
			$recip = [
				PR_DISPLAY_NAME => $name,
				PR_EMAIL_ADDRESS => $email,
				PR_SMTP_ADDRESS => $email,
				PR_ADDRTYPE => "SMTP",
				PR_SEARCH_KEY => "SMTP:" . strtoupper($email) . "\0",
				PR_ENTRYID => mapi_createoneoff($name, "SMTP", $email),
				PR_RECIPIENT_TYPE => MAPI_TO,
				PR_RECIPIENT_FLAGS => recipSendable,
			];

			// use the address book entry of a local recipient
			try {
				$userinfo = mapi_ab_resolvename($ab, [[PR_DISPLAY_NAME => $email]], EMS_AB_ADDRESS_LOOKUP);
				if (mapi_last_hresult() == NOERROR && isset($userinfo[0][PR_ENTRYID])) {
					$recip[PR_DISPLAY_NAME] = $userinfo[0][PR_DISPLAY_NAME] ?? $name;
					$recip[PR_EMAIL_ADDRESS] = $userinfo[0][PR_EMAIL_ADDRESS] ?? $email;
					$recip[PR_SEARCH_KEY] = $userinfo[0][PR_SEARCH_KEY] ?? $recip[PR_SEARCH_KEY];
					$recip[PR_ADDRTYPE] = $userinfo[0][PR_ADDRTYPE] ?? "SMTP";
					$recip[PR_ENTRYID] = $userinfo[0][PR_ENTRYID];
				}
			}
			catch (MAPIException $e) {
				$e->setHandled();
			}
			$recipients[] = $recip;
		}

		// the calendar item might be in a shared folder
		if (!$this->Setup(GSync::GetAdditionalSyncFolderStore($sm->source->folderid))) {
			throw new StatusException(sprintf("Grommunio->forwardCalendarItem(): could not Setup() the backend for folder id '%s'", $sm->source->folderid), SYNC_COMMONSTATUS_SERVERERROR);
		}
		$entryid = mapi_msgstore_entryidfromsourcekey($this->store, hex2bin((string) $sm->source->folderid), hex2bin((string) $sm->source->itemid));
		$item = $entryid ? mapi_msgstore_openentry($this->store, $entryid) : false;
		if (!$item) {
			throw new StatusException(sprintf("Grommunio->forwardCalendarItem(): could not open item '%s' in folder '%s': 0x%X", $sm->source->itemid, $sm->source->folderid, mapi_last_hresult()), SYNC_COMMONSTATUS_ITEMNOTFOUND);
		}
		$itemprops = mapi_getprops($item, [PR_MESSAGE_CLASS]);
		$messageclass = (string) ($itemprops[PR_MESSAGE_CLASS] ?? "");
		if (stripos($messageclass, "IPM.Appointment") !== 0 && stripos($messageclass, "IPM.Schedule.Meeting.Request") !== 0) {
			throw new StatusException(sprintf("Grommunio->forwardCalendarItem(): item of class '%s' is no calendar item", $messageclass), SYNC_COMMONSTATUS_INVALIDSMARTFORWARDPARAMETERS);
		}
		$basedate = !empty($sm->source->instanceid) ? $this->getOccurrenceBasedate($item, $sm->source->instanceid, SYNC_COMMONSTATUS_INVALIDSMARTFORWARDPARAMETERS) : false;

		try {
			$mr = new Meetingrequest($this->store, $item, $this->session);
			if (isset($sm->asbody->data)) {
				$html = isset($sm->asbody->type) && $sm->asbody->type == SYNC_BODYPREFERENCE_HTML;
				$body = stream_get_contents($sm->asbody->data);
				$itembody = readMapiPropStream($item, $html ? PR_HTML : PR_BODY);
				if ($html) {
					$itembody = MAPIUtils::ConvertHtmlToUtf8(mapi_getprops($item, [PR_INTERNET_CPID])[PR_INTERNET_CPID] ?? INTERNET_CPID_UTF8, $itembody);
				}
				$mr->setMeetingTimeInfo($body . ($html ? "<br><br>" : "\r\n\r\n") . $itembody, $html);
			}
			// keeps the organizer and notifies them of the forward
			if ($forward) {
				$mr->forwardMeetingRequest($recipients, "FW: ", $basedate);
			}
			else {
				// sends the request only to the forwardees, the changes to the calendar item are not saved
				$mr->submitMeetingRequest($item, false, "FW: ", false, false, true, $recipients);
			}
		}
		catch (MAPIException $e) {
			$e->setHandled();
			$code = $e->getCode() == MAPI_E_STORE_FULL ? SYNC_COMMONSTATUS_MAILBOXQUOTAEXCEEDED : SYNC_COMMONSTATUS_MAILSUBMISSIONFAILED;

			throw new StatusException(sprintf("Grommunio->forwardCalendarItem(): forwarding failed: %s (0x%X)", $e->getMessage(), $e->getCode()), $code);
		}

		SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->forwardCalendarItem(): calendar item forwarded to %d recipients", count($recipients)));

		return true;
	}

	/**
	 * Copies attachments from one message to another.
	 *
	 * @param MAPIMessage $toMessage
	 * @param MAPIMessage $fromMessage
	 */
	private function copyAttachments(&$toMessage, $fromMessage) {
		$attachtable = mapi_message_getattachmenttable($fromMessage);
		$rows = mapi_table_queryallrows($attachtable, [PR_ATTACH_NUM]);

		foreach ($rows as $row) {
			if (isset($row[PR_ATTACH_NUM])) {
				$attach = mapi_message_openattach($fromMessage, $row[PR_ATTACH_NUM]);
				$newattach = mapi_message_createattach($toMessage);
				mapi_copyto($attach, [], [], $newattach, 0);
				mapi_savechanges($newattach);
			}
		}
	}

	/**
	 * Function will create a search folder in FINDER_ROOT folder
	 * if folder exists then it will open it.
	 *
	 * @see createSearchFolder($store, $openIfExists = true) function in the webaccess
	 *
	 * @return mapiFolderObject $folder created search folder
	 */
	private function getSearchFolder() {
		// create new or open existing search folder
		$searchFolderRoot = $this->getSearchFoldersRoot();
		if ($searchFolderRoot === false) {
			// error in finding search root folder
			// or store doesn't support search folders
			return false;
		}

		$searchFolder = $this->createSearchFolder($searchFolderRoot);

		if ($searchFolder !== false && mapi_last_hresult() == NOERROR) {
			return $searchFolder;
		}

		return false;
	}

	/**
	 * Function will open FINDER_ROOT folder in root container
	 * public folder's don't have FINDER_ROOT folder.
	 *
	 * @see getSearchFoldersRoot($store) function in the webaccess
	 *
	 * @return mapiFolderObject root folder for search folders
	 */
	private function getSearchFoldersRoot() {
		// check if we can create search folders
		$storeProps = mapi_getprops($this->store, [PR_STORE_SUPPORT_MASK, PR_FINDER_ENTRYID]);
		if (isset($storeProps[PR_STORE_SUPPORT_MASK]) && (($storeProps[PR_STORE_SUPPORT_MASK] & STORE_SEARCH_OK) != STORE_SEARCH_OK)) {
			SLog::Write(LOGLEVEL_WARN, "Grommunio->getSearchFoldersRoot(): Store doesn't support search folders. Public store doesn't have FINDER_ROOT folder");

			return false;
		}

		// open search folders root
		$searchRootFolder = mapi_msgstore_openentry($this->store, $storeProps[PR_FINDER_ENTRYID]);
		if (mapi_last_hresult() != NOERROR) {
			SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->getSearchFoldersRoot(): Unable to open search folder (0x%X)", mapi_last_hresult()));

			return false;
		}

		return $searchRootFolder;
	}

	/**
	 * Creates a search folder if it not exists or opens an existing one
	 * and returns it.
	 *
	 * @param mapiFolderObject $searchFolderRoot
	 *
	 * @return mapiFolderObject
	 */
	private function createSearchFolder($searchFolderRoot) {
		$folderName = "grommunio-sync Search Folder " . @getmypid();
		$searchFolders = mapi_folder_gethierarchytable($searchFolderRoot);
		$restriction = [
			RES_CONTENT,
			[
				FUZZYLEVEL => FL_FULLSTRING,
				ULPROPTAG => PR_DISPLAY_NAME,
				VALUE => [PR_DISPLAY_NAME => $folderName],
			],
		];
		// restrict the hierarchy to the grommunio-sync search folder only
		mapi_table_restrict($searchFolders, $restriction);
		if (mapi_table_getrowcount($searchFolders)) {
			$searchFolder = mapi_table_queryrows($searchFolders, [PR_ENTRYID], 0, 1);

			return mapi_msgstore_openentry($this->store, $searchFolder[0][PR_ENTRYID]);
		}

		return mapi_folder_createfolder($searchFolderRoot, $folderName, '', 0, FOLDER_SEARCH);
	}

	/**
	 * Creates a search restriction.
	 *
	 * @param ContentParameter $cpo
	 *
	 * @return array
	 */
	private function getSearchRestriction($cpo) {
		$searchText = $cpo->GetSearchFreeText();

		$searchGreater = strtotime((string) $cpo->GetSearchValueGreater());
		$searchLess = strtotime((string) $cpo->GetSearchValueLess());

		// split the search on whitespache and look for every word
		$searchText = preg_split("/\\W+/u", (string) $searchText);
		$searchProps = [PR_BODY, PR_SUBJECT, PR_DISPLAY_TO, PR_DISPLAY_CC, PR_SENDER_NAME, PR_SENDER_EMAIL_ADDRESS, PR_SENT_REPRESENTING_NAME, PR_SENT_REPRESENTING_EMAIL_ADDRESS];
		$resAnd = [];
		foreach ($searchText as $term) {
			$resOr = [];

			foreach ($searchProps as $property) {
				array_push(
					$resOr,
					[RES_CONTENT,
						[
							FUZZYLEVEL => FL_SUBSTRING | FL_IGNORECASE,
							ULPROPTAG => $property,
							VALUE => $term,
						],
					]
				);
			}
			array_push($resAnd, [RES_OR, $resOr]);
		}

		// add time range restrictions
		if ($searchGreater) {
			array_push($resAnd, [RES_PROPERTY, [RELOP => RELOP_GE, ULPROPTAG => PR_MESSAGE_DELIVERY_TIME, VALUE => [PR_MESSAGE_DELIVERY_TIME => $searchGreater]]]); // RES_AND;
		}
		if ($searchLess) {
			array_push($resAnd, [RES_PROPERTY, [RELOP => RELOP_LE, ULPROPTAG => PR_MESSAGE_DELIVERY_TIME, VALUE => [PR_MESSAGE_DELIVERY_TIME => $searchLess]]]);
		}

		return [RES_AND, $resAnd];
	}

	/**
	 * Creates a FIND restriction.
	 *
	 * @param ContentParameter $cpo
	 *
	 * @return array
	 */
	private function getFindRestriction($cpo) {
		$findText = $cpo->GetFindFreeText();

		$findFor = "";
		if (!(stripos((string) $findText, ":") && (stripos((string) $findText, "OR") || stripos((string) $findText, "AND")))) {
			$findFor = $findText;
		}
		else {
			// just extract a list of words we search for ignoring the fields to be searched in
			// this list of words is then passed to getSearchRestriction()
			$words = [];
			foreach (explode(" OR ", (string) $findText) as $search) {
				if (stripos($search, ':')) {
					$value = explode(":", $search)[1];
				}
				else {
					$value = $search;
				}
				$words[str_replace('"', '', $value)] = true;
			}
			$findFor = implode(" ", array_keys($words));
		}
		SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->getFindRestriction(): extracted words: %s", $findFor));
		$cpo->SetSearchFreeText($findFor);

		return $this->getSearchRestriction($cpo);
	}

	/**
	 * Resolve recipient based on his email address.
	 *
	 * @param string $to
	 * @param int    $maxAmbiguousRecipients
	 * @param bool   $expandDistlist
	 * @param bool   $certificatesRequested
	 *
	 * @return array|int the recipients or a status if none was found
	 */
	private function resolveRecipient($to, $maxAmbiguousRecipients, $expandDistlist = true, $certificatesRequested = false) {
		$recipient = $this->resolveRecipientGAL($to, $maxAmbiguousRecipients, $expandDistlist);

		if ($recipient !== false) {
			if ($certificatesRequested) {
				$recipient = $this->addCertificatesFromContacts($to, $recipient);
			}

			return $recipient;
		}

		$recipient = $this->resolveRecipientContact($to, $maxAmbiguousRecipients);

		if ($recipient !== false) {
			return $recipient;
		}

		return SYNC_RESOLVERECIPSSTATUS_RESPONSE_UNRESOLVEDRECIP;
	}

	/**
	 * Adds the certificates of a contact to a GAL recipient without any.
	 *
	 * @param string $to
	 * @param array  $recipients
	 *
	 * @return array
	 */
	private function addCertificatesFromContacts($to, $recipients) {
		foreach ($recipients as $recipient) {
			if (strcasecmp((string) $recipient->emailaddress, $to) !== 0 ||
					$recipient->certificates->status == SYNC_RESOLVERECIPSSTATUS_CERTIFICATES_SUCCESS) {
				continue;
			}
			// not every contact with this address has a certificate
			$contacts = $this->resolveRecipientContact($to, self::MAXAMBIGUOUSRECIPIENTS);
			foreach ($contacts ?: [] as $contact) {
				if ($contact->certificates->status == SYNC_RESOLVERECIPSSTATUS_CERTIFICATES_SUCCESS) {
					SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->addCertificatesFromContacts(): Using the certificate of a contact for '%s'", $to));
					$recipient->certificates = $contact->certificates;

					break;
				}
			}

			break;
		}

		return $recipients;
	}

	/**
	 * Resolves recipient from the GAL and gets his certificates.
	 *
	 * @param string $to
	 * @param int    $maxAmbiguousRecipients
	 * @param bool   $expandDistlist
	 *
	 * @return array|false the recipients, false if none was found or the GAL could not be opened
	 */
	private function resolveRecipientGAL($to, $maxAmbiguousRecipients, $expandDistlist = true) {
		SLog::Write(LOGLEVEL_WBXML, sprintf("Grommunio->resolveRecipientGAL(): Resolving recipient '%s' in GAL", $to));
		$table = null;
		$addrbook = $this->getAddressbook();
		$ab_dir = $this->getAddressbookDir();
		if ($ab_dir) {
			$table = mapi_folder_getcontentstable($ab_dir);
		}
		if (!$table) {
			SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->resolveRecipientGAL(): Unable to open addressbook:0x%X", mapi_last_hresult()));

			return false;
		}

		$restriction = MAPIUtils::GetSearchRestriction($to);
		mapi_table_restrict($table, $restriction);

		$querycnt = mapi_table_getrowcount($table);
		if ($querycnt > 0) {
			$recipientGal = [];
			$rowsToQuery = $maxAmbiguousRecipients;
			// some devices request 0 ambiguous recipients
			if ($querycnt == 1 && $maxAmbiguousRecipients == 0) {
				$rowsToQuery = 1;
			}
			elseif ($querycnt > 1 && $maxAmbiguousRecipients == 0) {
				SLog::Write(LOGLEVEL_INFO, sprintf("Grommunio->resolveRecipientGAL(): GAL search found %d recipients but the device hasn't requested ambiguous recipients", $querycnt));

				return $recipientGal;
			}
			elseif ($querycnt > 1 && $maxAmbiguousRecipients == 1) {
				$rowsToQuery = $querycnt;
			}
			// get the certificate every time because caching the certificate is less expensive than opening addressbook entry again
			$abentries = mapi_table_queryrows($table, [PR_ENTRYID, PR_DISPLAY_NAME, PR_EMS_AB_X509_CERT, PR_OBJECT_TYPE, PR_SMTP_ADDRESS], 0, $rowsToQuery);
			for ($i = 0, $nrEntries = count($abentries); $i < $nrEntries; ++$i) {
				if (strcasecmp((string) $abentries[$i][PR_SMTP_ADDRESS], $to) !== 0 && $maxAmbiguousRecipients == 1) {
					SLog::Write(LOGLEVEL_INFO, sprintf("Grommunio->resolveRecipientGAL(): maxAmbiguousRecipients is 1 and found non-matching user (to '%s' found: '%s')", $to, $abentries[$i][PR_SMTP_ADDRESS]));

					continue;
				}
				if ($abentries[$i][PR_OBJECT_TYPE] == MAPI_DISTLIST) {
					// check whether to expand dist list
					if ($expandDistlist) {
						SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->resolveRecipientGAL(): '%s' is a dist list. Expand it to members.", $to));
						$distList = mapi_ab_openentry($addrbook, $abentries[$i][PR_ENTRYID]);
						$distListContent = mapi_folder_getcontentstable($distList);
						$distListMembers = mapi_table_queryallrows($distListContent, [PR_ENTRYID, PR_DISPLAY_NAME, PR_EMS_AB_X509_CERT]);
						for ($j = 0, $nrDistListMembers = mapi_table_getrowcount($distListContent); $j < $nrDistListMembers; ++$j) {
							SLog::Write(LOGLEVEL_WBXML, sprintf("Grommunio->resolveRecipientGAL(): distlist's '%s' member: '%s'", $to, $distListMembers[$j][PR_DISPLAY_NAME]));
							$recipientGal[] = $this->createResolveRecipient(SYNC_RESOLVERECIPIENTS_TYPE_GAL, $to, $distListMembers[$j], $nrDistListMembers);
						}
					}
					else {
						SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->resolveRecipientGAL(): '%s' is a dist list, but return it as is.", $to));
						$recipientGal[] = $this->createResolveRecipient(SYNC_RESOLVERECIPIENTS_TYPE_GAL, $abentries[$i][PR_SMTP_ADDRESS], $abentries[$i]);
					}
				}
				elseif ($abentries[$i][PR_OBJECT_TYPE] == MAPI_MAILUSER) {
					$recipientGal[] = $this->createResolveRecipient(SYNC_RESOLVERECIPIENTS_TYPE_GAL, $abentries[$i][PR_SMTP_ADDRESS], $abentries[$i]);
				}
			}

			SLog::Write(LOGLEVEL_WBXML, "Grommunio->resolveRecipientGAL(): Found a recipient in GAL");

			return $recipientGal;
		}

		SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->resolveRecipientGAL(): No recipient found for: '%s' in GAL", $to));

		return false;
	}

	/**
	 * Resolves recipient from the contact list and gets his certificates.
	 *
	 * @param string $to
	 * @param int    $maxAmbiguousRecipients
	 *
	 * @return array|false
	 */
	private function resolveRecipientContact($to, $maxAmbiguousRecipients) {
		SLog::Write(LOGLEVEL_WBXML, sprintf("Grommunio->resolveRecipientContact(): Resolving recipient '%s' in user's contacts", $to));
		// go through all contact folders of the user and
		// check if there's a contact with the given email address
		$root = mapi_msgstore_openentry($this->defaultstore);
		if (!$root) {
			SLog::Write(LOGLEVEL_ERROR, sprintf("Grommunio->resolveRecipientContact(): Unable to open default store: 0x%X", mapi_last_hresult()));
		}
		$rootprops = mapi_getprops($root, [PR_IPM_CONTACT_ENTRYID]);
		// contacts are matched by the exact address, so even with 0 ambiguous
		// recipients requested one of them is returned, as for a single GAL match
		$limit = max(1, $maxAmbiguousRecipients);
		$contacts = $this->getContactsFromFolder($this->defaultstore, $rootprops[PR_IPM_CONTACT_ENTRYID], $to, $limit);
		$recipients = [];

		if ($contacts !== false) {
			SLog::Write(LOGLEVEL_WBXML, sprintf("Grommunio->resolveRecipientContact(): Found %d contacts in main contacts folder.", count($contacts)));
			// create resolve recipient object
			foreach ($contacts as $contact) {
				$recipients[] = $this->createResolveRecipient(SYNC_RESOLVERECIPIENTS_TYPE_CONTACT, $to, $contact);
			}
		}

		$contactfolder = mapi_msgstore_openentry($this->defaultstore, $rootprops[PR_IPM_CONTACT_ENTRYID]);
		$subfolders = MAPIUtils::GetSubfoldersForType($contactfolder, "IPF.Contact");
		if ($subfolders !== false) {
			foreach ($subfolders as $folder) {
				$contacts = $this->getContactsFromFolder($this->defaultstore, $folder[PR_ENTRYID], $to, $limit - count($recipients));
				if ($contacts !== false) {
					SLog::Write(LOGLEVEL_WBXML, sprintf("Grommunio->resolveRecipientContact(): Found %d contacts in contacts' subfolder.", count($contacts)));
					foreach ($contacts as $contact) {
						$recipients[] = $this->createResolveRecipient(SYNC_RESOLVERECIPIENTS_TYPE_CONTACT, $to, $contact);
					}
				}
			}
		}

		// search contacts in public folders
		$publicstore = $this->openMessageStore("SYSTEM");
		if ($publicstore) {
			$publicfolder = mapi_msgstore_openentry($publicstore);

			$subfolders = MAPIUtils::GetSubfoldersForType($publicfolder, "IPF.Contact");
			if ($subfolders !== false) {
				foreach ($subfolders as $folder) {
					$contacts = $this->getContactsFromFolder($publicstore, $folder[PR_ENTRYID], $to, $limit - count($recipients));
					if ($contacts !== false) {
						SLog::Write(LOGLEVEL_WBXML, sprintf("Grommunio->resolveRecipientContact(): Found %d contacts in public contacts folder.", count($contacts)));
						foreach ($contacts as $contact) {
							$recipients[] = $this->createResolveRecipient(SYNC_RESOLVERECIPIENTS_TYPE_CONTACT, $to, $contact);
						}
					}
				}
			}
		}
		else {
			SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->resolveRecipientContact(): Unable to open public store: 0x%X", mapi_last_hresult()));
		}

		if (empty($recipients)) {
			SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->resolveRecipientContact(): No recipient found for: '%s' in contacts", $to));

			return false;
		}

		return $recipients;
	}

	/**
	 * Creates SyncResolveRecipientsCertificates object for ResolveRecipients.
	 *
	 * @param array|false $certificates
	 * @param int         $recipientCount
	 *
	 * @return SyncResolveRecipientsCertificates
	 */
	private function getCertificates($certificates, $recipientCount = 0) {
		$cert = new SyncResolveRecipientsCertificates();
		$certificates = array_filter(array_map([$this, 'unwrapCertificate'], $certificates ?: []));
		if (empty($certificates)) {
			$cert->status = SYNC_RESOLVERECIPSSTATUS_CERTIFICATES_NOVALIDCERT;

			return $cert;
		}
		$cert->status = SYNC_RESOLVERECIPSSTATUS_SUCCESS;
		$cert->certificatecount = count($certificates);
		$cert->recipientcount = $recipientCount;
		$cert->certificate = [];
		foreach ($certificates as $certificate) {
			$cert->certificate[] = base64_encode($certificate);
		}

		return $cert;
	}

	/**
	 * Returns the DER certificate of a certificate property value. Outlook
	 * wraps it in a list of settings, see MS-OXOABK 2.2.4.36.
	 *
	 * @param string $value
	 *
	 * @return false|string
	 */
	private function unwrapCertificate($value) {
		$value = (string) $value;
		// not wrapped
		if (str_starts_with($value, "\x30")) {
			return $value;
		}

		$pos = 0;
		while ($pos + 4 <= strlen($value)) {
			['tag' => $tag, 'length' => $length] = unpack('vtag/vlength', $value, $pos);
			if ($length < 4 || $pos + $length > strlen($value)) {
				break;
			}
			// KeyExchangeCertificate
			if ($tag == 0x0003) {
				return substr($value, $pos + 4, $length - 4);
			}
			$pos += $length;
		}
		SLog::Write(LOGLEVEL_WARN, "Grommunio->unwrapCertificate(): No encryption certificate found in the stored value");

		return false;
	}

	/**
	 * Creates SyncResolveRecipient object for ResolveRecipientsResponse.
	 *
	 * @param int    $type
	 * @param string $email
	 * @param array  $recipientProperties
	 * @param int    $recipientCount
	 *
	 * @return SyncResolveRecipient
	 */
	private function createResolveRecipient($type, $email, $recipientProperties, $recipientCount = 0) {
		$recipient = new SyncResolveRecipient();
		$recipient->type = $type;
		$recipient->displayname = $recipientProperties[PR_DISPLAY_NAME];
		$recipient->emailaddress = $email;

		if ($type == SYNC_RESOLVERECIPIENTS_TYPE_GAL) {
			$certificateProp = PR_EMS_AB_X509_CERT;
		}
		elseif ($type == SYNC_RESOLVERECIPIENTS_TYPE_CONTACT) {
			$certificateProp = PR_USER_X509_CERTIFICATE;
		}
		else {
			$certificateProp = null;
		}

		if (isset($recipientProperties[$certificateProp]) && is_array($recipientProperties[$certificateProp]) && !empty($recipientProperties[$certificateProp])) {
			$certificates = $this->getCertificates($recipientProperties[$certificateProp], $recipientCount);
		}
		else {
			$certificates = $this->getCertificates(false);
			SLog::Write(LOGLEVEL_INFO, sprintf("Grommunio->createResolveRecipient(): No certificate found for '%s' (requested email address: '%s')", $recipientProperties[PR_DISPLAY_NAME], $email));
		}
		$recipient->certificates = $certificates;

		if (isset($recipientProperties[PR_ENTRYID])) {
			$recipient->id = $recipientProperties[PR_ENTRYID];
		}

		return $recipient;
	}

	/**
	 * Gets the availability of a user for the given time window.
	 *
	 * @param string                       $to
	 * @param SyncResolveRecipient         $resolveRecipient
	 * @param SyncResolveRecipientsOptions $resolveRecipientsOptions
	 *
	 * @return SyncResolveRecipientsAvailability
	 */
	private function getAvailability($to, $resolveRecipient, $resolveRecipientsOptions) {
		$availability = new SyncResolveRecipientsAvailability();
		$availability->status = SYNC_RESOLVERECIPSSTATUS_AVAILABILITY_SUCCESS;

		// a recipient made up from the address only (no GAL entry or contact) has no entryid to look up
		if (!isset($resolveRecipient->id)) {
			SLog::Write(LOGLEVEL_INFO, sprintf("Grommunio->getAvailability(): no entryid for '%s', free/busy is not available", $to));
			$availability->status = SYNC_RESOLVERECIPSSTATUS_AVAILABILITY_FAILED;

			return $availability;
		}

		$start = strtotime((string) $resolveRecipientsOptions->availability->starttime);
		$end = strtotime((string) $resolveRecipientsOptions->availability->endtime);
		// Each digit in the MergedFreeBusy indicates the free/busy status for the user for every 30 minute interval.
		$timeslots = intval(ceil(($end - $start) / self::HALFHOURSECONDS));

		if ($timeslots > self::MAXFREEBUSYSLOTS) {
			throw new StatusException("Grommunio->getAvailability(): the requested free busy range is too large.", SYNC_RESOLVERECIPSSTATUS_PROTOCOLERROR);
		}

		$mergedFreeBusy = str_pad(fbNoData, $timeslots, fbNoData);

		$fbdata = mapi_getuserfreebusy($this->session, $resolveRecipient->id, $start, $end);

		if (!empty($fbdata['fbevents'])) {
			$mergedFreeBusy = str_pad(fbFree, $timeslots, fbFree);
			foreach ($fbdata['fbevents'] as $event) {
				// calculate which timeslot of mergedFreeBusy should be replaced.
				$startSlot = intval(floor(($event['start'] - $start) / self::HALFHOURSECONDS));
				$endSlot = intval(floor(($event['end'] - $start) / self::HALFHOURSECONDS));
				// if event started at a multiple of half an hour from requested freebusy time and
				// its duration is also a multiple of half an hour
				// then it's necessary to reduce endSlot by one
				if ((($event['start'] - $start) % self::HALFHOURSECONDS == 0) && (($event['end'] - $event['start']) % self::HALFHOURSECONDS == 0)) {
					--$endSlot;
				}
				for ($i = $startSlot; $i <= $endSlot && $i < $timeslots; ++$i) {
					// only set the new slot's free busy status if it's higher than the current one (fbFree < fbTentative < fbBusy < fbOutOfOffice)
					if ($event['busystatus'] > $mergedFreeBusy[$i]) {
						$mergedFreeBusy[$i] = $event['busystatus'];
					}
				}
			}
		}
		$availability->mergedfreebusy = $mergedFreeBusy;

		return $availability;
	}

	/**
	 * Gets the photo of a GAL recipient for ResolveRecipients.
	 *
	 * @param SyncResolveRecipient         $resolveRecipient
	 * @param SyncResolveRecipientsPicture $pictureOptions   MaxSize and MaxPictures of the request
	 * @param int                          $pictureCount     photos already in the response
	 *
	 * @return SyncResolveRecipientsPicture
	 */
	private function getRecipientPicture($resolveRecipient, $pictureOptions, &$pictureCount) {
		$picture = new SyncResolveRecipientsPicture();
		$photo = '';
		// only GAL entries have a photo, an entryid of a contact is a message
		$addrbook = $this->getAddressbook();
		if ($addrbook && $resolveRecipient->type == SYNC_RESOLVERECIPIENTS_TYPE_GAL && isset($resolveRecipient->id)) {
			$abentry = @mapi_ab_openentry($addrbook, $resolveRecipient->id);
			if ($abentry) {
				$props = mapi_getprops($abentry, [PR_EMS_AB_THUMBNAIL_PHOTO]);
				$photo = (string) ($props[PR_EMS_AB_THUMBNAIL_PHOTO] ?? '');
			}
		}

		if ($photo === '') {
			$picture->status = SYNC_RESOLVERECIPSSTATUS_PICTURE_NOFOTO;
		}
		elseif (!empty($pictureOptions->maxsize) && strlen($photo) > (int) $pictureOptions->maxsize) {
			$picture->status = SYNC_RESOLVERECIPSSTATUS_PICTURE_MAXSIZEEXCEEDED;
		}
		elseif (!empty($pictureOptions->maxpictures) && $pictureCount >= (int) $pictureOptions->maxpictures) {
			$picture->status = SYNC_RESOLVERECIPSSTATUS_PICTURE_MAXPICTURESEXCEEDED;
		}
		else {
			$picture->status = SYNC_RESOLVERECIPSSTATUS_PICTURE_SUCCESS;
			$picture->data = StringStreamWrapper::Open($photo);
			++$pictureCount;
		}

		return $picture;
	}

	/**
	 * Returns contacts matching given email address from a folder.
	 *
	 * @param MAPIStore $store
	 * @param binary    $folderEntryid
	 * @param string    $email
	 * @param int       $limit         maximum number of contacts to return
	 *
	 * @return array|bool
	 */
	private function getContactsFromFolder($store, $folderEntryid, $email, $limit) {
		if ($limit <= 0) {
			return false;
		}
		$folder = mapi_msgstore_openentry($store, $folderEntryid);
		$folderContent = mapi_folder_getcontentstable($folder);
		mapi_table_restrict($folderContent, MAPIUtils::GetEmailAddressRestriction($store, $email));
		if (mapi_table_getrowcount($folderContent) > 0) {
			return mapi_table_queryrows($folderContent, [PR_DISPLAY_NAME, PR_USER_X509_CERTIFICATE, PR_ENTRYID], 0, $limit);
		}

		return false;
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
			SLog::Write(LOGLEVEL_ERROR, sprintf("Grommunio->getAddressbook error opening addressbook 0x%X", $result));

			return false;
		}

		return $this->addressbook;
	}

	/**
	 * Returns the adressbook dir entry.
	 *
	 * @return mixed addressbook dir entry or false on error
	 */
	private function getAddressbookDir() {
		try {
			$addrbook = $this->getAddressbook();
			$ab_entryid = mapi_ab_getdefaultdir($addrbook);

			return mapi_ab_openentry($addrbook, $ab_entryid);
		}
		catch (MAPIException $e) {
			SLog::Write(LOGLEVEL_ERROR, sprintf("Grommunio->getAddressbookDir(): Unable to open addressbook: %s", $e));
		}

		return false;
	}

	/**
	 * Checks if the user is not disabled for grommunio-sync.
	 *
	 * @return bool
	 *
	 * @throws FatalException if user is disabled for grommunio-sync
	 */
	private function isGSyncEnabled() {
		// this check needs to be performed on the store of the main (authenticated) user
		$storeProps = mapi_getprops($this->storeCache[$this->mainUser], [PR_EC_ENABLED_FEATURES_L]);
		if (!($storeProps[PR_EC_ENABLED_FEATURES_L] & UP_EAS)) {
			throw new FatalException("User is disabled for grommunio-sync.");
		}

		return true;
	}

	/**
	 * Moves all messages of a conversation in the user's mailbox to a folder.
	 * Messages in the destination folder, Deleted Items, Sent Items and the
	 * Outbox are left untouched. Messages arriving later are not moved.
	 *
	 * @param string $conversationid the PR_CONVERSATION_ID of the conversation
	 * @param string $folderid       backend id of the destination folder
	 *
	 * @return int number of moved messages
	 *
	 * @throws StatusException
	 */
	public function MoveConversation($conversationid, $folderid) {
		$dstentryid = mapi_msgstore_entryidfromsourcekey($this->defaultstore, hex2bin($folderid));
		$dstfolder = $dstentryid ? mapi_msgstore_openentry($this->defaultstore, $dstentryid) : false;
		if (!$dstfolder) {
			throw new StatusException(sprintf("Grommunio->MoveConversation('%s','%s'): Error, unable to open destination folder: 0x%X", bin2hex($conversationid), $folderid, mapi_last_hresult()), SYNC_ITEMOPERATIONSSTATUS_SERVERERROR);
		}

		$storeprops = mapi_getprops($this->defaultstore, [PR_IPM_SUBTREE_ENTRYID, PR_IPM_WASTEBASKET_ENTRYID, PR_IPM_SENTMAIL_ENTRYID, PR_IPM_OUTBOX_ENTRYID]);
		$skip = [];
		foreach ([PR_IPM_WASTEBASKET_ENTRYID, PR_IPM_SENTMAIL_ENTRYID, PR_IPM_OUTBOX_ENTRYID] as $prop) {
			if (isset($storeprops[$prop])) {
				$skip[] = $storeprops[$prop];
			}
		}

		// php-mapi has no conversation members table, so the content table of each mail folder is searched
		$root = isset($storeprops[PR_IPM_SUBTREE_ENTRYID]) ? mapi_msgstore_openentry($this->defaultstore, $storeprops[PR_IPM_SUBTREE_ENTRYID]) : false;
		if (!$root) {
			throw new StatusException(sprintf("Grommunio->MoveConversation('%s','%s'): Error, unable to open the IPM subtree: 0x%X", bin2hex($conversationid), $folderid, mapi_last_hresult()), SYNC_ITEMOPERATIONSSTATUS_SERVERERROR);
		}
		$hierarchy = mapi_folder_gethierarchytable($root, CONVENIENT_DEPTH);
		mapi_table_restrict($hierarchy, [
			RES_PROPERTY,
			[
				RELOP => RELOP_NE,
				ULPROPTAG => PR_FOLDER_TYPE,
				VALUE => [PR_FOLDER_TYPE => FOLDER_SEARCH],
			],
		], TBL_BATCH);
		$folders = mapi_table_queryallrows($hierarchy, [PR_ENTRYID, PR_SOURCE_KEY, PR_CONTAINER_CLASS]);

		$restriction = [
			RES_PROPERTY,
			[
				RELOP => RELOP_EQ,
				ULPROPTAG => PR_CONVERSATION_ID,
				VALUE => [PR_CONVERSATION_ID => $conversationid],
			],
		];
		$moved = 0;
		$failed = false;
		foreach ($folders as $row) {
			if (bin2hex((string) ($row[PR_SOURCE_KEY] ?? '')) === strtolower($folderid) || in_array($row[PR_ENTRYID], $skip, true) ||
				(isset($row[PR_CONTAINER_CLASS]) && !str_starts_with((string) $row[PR_CONTAINER_CLASS], "IPF.Note"))) {
				continue;
			}

			try {
				$folder = mapi_msgstore_openentry($this->defaultstore, $row[PR_ENTRYID]);
				$contents = $folder ? mapi_folder_getcontentstable($folder, MAPI_DEFERRED_ERRORS) : false;
				if (!$contents) {
					throw new MAPIException(sprintf("unable to open the folder contents: 0x%X", mapi_last_hresult()));
				}
				mapi_table_restrict($contents, $restriction, TBL_BATCH);
				$messages = mapi_table_queryallrows($contents, [PR_ENTRYID]);
				if (empty($messages)) {
					continue;
				}
				$entryids = array_column($messages, PR_ENTRYID);
				mapi_folder_copymessages($folder, $entryids, $dstfolder, MESSAGE_MOVE);
				if (mapi_last_hresult()) {
					throw new MAPIException(sprintf("mapi_folder_copymessages() failed: 0x%X", mapi_last_hresult()));
				}
				$moved += count($entryids);
			}
			catch (MAPIException $e) {
				SLog::Write(LOGLEVEL_WARN, sprintf("Grommunio->MoveConversation('%s','%s'): Error moving messages of folder '%s': %s", bin2hex($conversationid), $folderid, bin2hex((string) $row[PR_ENTRYID]), $e->getMessage()));
				$failed = true;
			}
		}

		SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->MoveConversation('%s','%s'): moved %d messages", bin2hex($conversationid), $folderid, $moved));
		if ($failed) {
			throw new StatusException(sprintf("Grommunio->MoveConversation('%s','%s'): not all messages could be moved, %d moved", bin2hex($conversationid), $folderid, $moved), $moved > 0 ? SYNC_ITEMOPERATIONSSTATUS_EMPTYFOLDER : SYNC_ITEMOPERATIONSSTATUS_SERVERERROR);
		}

		return $moved;
	}

	/**
	 * Returns whether the request mail is to be removed from the inbox as well
	 * when the user answers a meeting from the calendar.
	 *
	 * This is an option of the mailbox, not of the device. It is kept in a named
	 * property of the LocalFreebusy message of the user's own store, where
	 * grommunio-web sets it from its calendar settings. Unset means no.
	 *
	 * @return bool
	 */
	private function removeRequestOnCalendarResponse() {
		if ($this->removeRequestOnResponse !== null) {
			return $this->removeRequestOnResponse;
		}
		$this->removeRequestOnResponse = false;

		try {
			$localFreebusy = FreeBusy::getLocalFreeBusyMessage($this->defaultstore);
			if ($localFreebusy) {
				$props = getPropIdsFromStrings($this->defaultstore, ["removerequest" => "PT_BOOLEAN:PSETID_GROMOX:delete_meeting_request_on_respond"]);
				$values = mapi_getprops($localFreebusy, [$props["removerequest"]]);
				$this->removeRequestOnResponse = ($values[$props["removerequest"]] ?? false) === true;
			}
		}
		catch (MAPIException $e) {
			$e->setHandled();
		}
		SLog::Write(LOGLEVEL_DEBUG, sprintf("Grommunio->removeRequestOnCalendarResponse(): %s", Utils::PrintAsString($this->removeRequestOnResponse)));

		return $this->removeRequestOnResponse;
	}
}
