grommunio-sync 2.8 (2026-12-17)
===============================

Fixes:

* Search and Find deleting all search folders of the store, including those
  of grommunio-web and Outlook
* HTML body of a contact sent by the device lost
* Umlauts garbled in HTML bodies of items not in UTF-8, when saved on the
  device (e.g. drafts from Outlook) and when appointments, contacts, tasks
  and notes, or emails with only an RTF body, were sent to the device
* Umlauts of the original garbled in SmartReply and SmartForward, and in the
  body of a forwarded calendar item (the latter needs mapi-header-php 2.5)
* Old body still shown by Outlook after it was changed or cleared on the
  device (contacts, tasks, notes and appointments)
* Contacts with a picture above SYNC_CONTACTS_MAXPICTURESIZE not
  synchronized (now synchronized without the picture)
* Requests failing when another request removed the sync states of the
  device at the same time
* All Mailboxes view of Apple Mail forcing a full resync of all folders
* Ping reporting changes in unmonitored folders with an invalid sync state
* Searches without a folder and DeepTraversal (e.g. All Mailboxes of iOS
  Mail) finding nothing
* Searches running side by side, e.g. from Apple Mail, returning no results
  now and then
* Search failing without a Range or when a result was deleted or moved in
  the meantime
* Apple Mail dropping all Find results from the first preview cut within a
  multibyte character
* Appointments saved from the device without a sent time and reminder
  delta, which EWS clients failed to read
* Unauthenticated requests of some clients answered with HTTP 413 instead
  of 401 (needs fastcgi_intercept_errors off, as in the shipped nginx
  configuration)
* Error page listing the arguments of the called functions in its trace,
  e.g. the password of a user disabled for grommunio-sync, unless PHP was
  set to omit them (zend.exception_ignore_args, as in the shipped nginx
  configuration)
* Deprecation notices with PHP 8.2 to 8.5, e.g. for empty requests,
  truncated base64 query strings and dynamic properties of sync objects

Enhancements:

* OIDC bearer token authentication through gromox (requires a gromox newer
  than 3.14 and USE_FULLEMAIL_FOR_LOGIN): OIDC_AUTH_MODE legacy (default),
  mixed or oidc, OIDC_AUTHORIZATION_URI, OIDC_USERID_CLAIM, OIDC_CLIENT_ID,
  OIDC_TRUSTED_ISSUERS and OIDC_BASIC_ONLY_USER_AGENTS for clients that
  only cope with Basic; bearer tokens need HTTPS, and the shipped nginx
  configuration now passes the Authorization header and the HTTPS flag to
  PHP (see doc/oidc.rst)
* Search and Find results returned as soon as the search completes, not
  after a second at least
* Further pages of a Search or Find, and a repeated Search, answered from
  the matches kept in Redis for a day instead of a new search: the first
  100 of the last Search and the first 1000 of each of the last 30 Finds of
  a device

Behavioral changes:

* UNSET_UNDEFINED_PROPERTIES true by default, as on Exchange: a contact,
  task or (before AS 16) appointment changed on a device without a
  Supported list (e.g. iOS) loses the properties the device omitted, except
  body and contact picture; an empty Supported list keeps all properties;
  a kept config.php that still sets it to false keeps the old behaviour
* Search limited to the first 100 results (store status 12 if more
  matched), SEARCH_MAXRESULTS only for a Find without a Range
* Repeated Search with the same criteria as the last one showing new
  messages only after the client asks to rebuild the results or a day
  later
* Search and Find results sorted newest first, not by importance first

grommunio-sync 2.7 (2026-10-10)
===============================

Fixes:

* Yearly recurrences with a wrong interval (now saved and sent in years)
* DST transitions of rules not on the last weekday of a month off by a week
* All-day AS 16 series and exceptions saved and sent at wrong times
* Occurrences of an instanceid not found in the item timezone or on its day
* Exceptions lost when changing an unchanged recurrence or sent without it
* Omitted elements of AS 16 calendar changes cleared stored values
* Attendees not informed of changed or deleted occurrences
* Attendees informed of insignificant AS 16 changes
* Pre-update attendees not matched by SMTP address
* Organizer sent with AttendeeType 0
* Appointment attachments missing in the meeting request
* Draft submission and sending of new drafts
* Emails accepted outside the drafts folder for AS 16
* Moved messages not hard deleted at the source
* Messages leaving the sync window not exported as SoftDelete
* Deleted messages exported as SoftDelete instead of Remove
* Removal of the wrong body preference for MIMESupport 0
* Search: unconsumed Query and Picture end tags, MaxSize and MaxPictures
  of GAL pictures ignored
* FolderSync with folder states that are not SyncParameters
* GetFolderStat taking very long due to search folders
* SmartReply/SmartForward errors answered with the wrong root tag
* Out of office state of time based replies
* Truncated special folder persist data
* Stores without PR_STORE_SUPPORT_MASK
* Passing null to stripos() for impersonation
* Failed merge CAS of the interprocess data not retried

Enhancements:

* Device access rules to allow or block devices by DeviceModel, DeviceType,
  DeviceOS, UserAgent or X-MS-WL header
* EAS 16 compliance: meeting responses for single occurrences, proposed
  times of counter proposals, DisallowNewTimeProposal, compose and draft
  status codes, conversation id and index, AccountOnlyRemoteWipe for 16.1
* Find: GAL search, draft state, range and folder of found items
* Moving a conversation in ItemOperations
* ResolveRecipients: GAL photos, contact search, unresolved status
* External out of office reply
* Status 142 for unprovisioned AS 14+ devices
* Calendar items forwarded to forwardees
* TimezoneUtil of mapi-header-php 2.4 (now required)
* Removal of dead code and outdated TODOs

grommunio-sync 2.6 (2026-09-24)
===============================

Fixes:

* AS 16.0 clients sending a draft with an empty <Send/> tag aborted the Sync
* Wrong attendees after saving a draft
* Sender properties set needlessly before sending

Enhancements:

* Send messages from the ICS importer when the client requests it
* Log auth challenges at INFO level
* Shared MAPI helpers from mapi-header-php 2.3 (now required): property
  streams, timezone definitions, calendar restriction
* Codepage table with iconv-resolvable names, 936 decoded as GB18030

grommunio-sync 2.5 (2026-07-27)
===============================

Fixes:

* Searching for device states in wrong folder
* Calling member funcions on spa when it is not an object
* Wrong total count and sort order
* iOS devices show old emails as new
* Wrong times for all-day exceptions between Android and Outlook
* All-day exception turns into a meeting request
* Wrong exceptionstarttime calculation for deleted occurrences
* Meeting update for an exception without attendees

Enhancements:

* User impersonation
* Use getRootProps in IsMAPIDefaultFolder
* Save impersonatinguser in device data

grommunio-sync 2.4 (2025-12-16)
===============================

Fixes:

* Casting to correct compare type

Enhancements:

* Connection tracking in redis


grommunio-sync 2.3 (2025-09-26)
===============================

Fixes:

* S/MIME signed emails sent from iOS had shown no recipient
* Cleanup search folders from store created by Find operation


grommunio-sync 2.2 (2025-04-15)
===============================

Fixes:

* Allow for successful synchronization when logged in via altname (turning it
  into email address internally)
* TimeZoneStruct wDayOfWeek and wDay were erroneously switched whan calculating
  DST start and end, which has been fixed.
* Adjust all day events to midnight only if a TZ definition was saved with the
  message. The server timezone should not be applied in this case, because if
  no TZ is there, starttime/endtime of an event should be midnight already.
* Apply server TZ to allday appointments with non GMT start times.


grommunio-sync 2.1 (2025-01-28)
===============================

Fixes:

* Fix crashes caused by off-by-one-errors with utf8_truncate calls
* Fix missing response of MR cancellations
* Fix wrong timezone mappings for Android devices

Enhancements:

* Allow custom configuration snippets for nginx config templates
* Better handling of all-day events with PidLidAppointmentTimeZoneDefinition*
* Enhanced robustness for organizer data on GAL without PR_SENT_REPRESENTING_*
* Flicker-free grommunio-sync-top CLI rerendering
* Improve appointment editing with older devices (Android <= 12; EAS 14.1)
* Improvements on PHP 8.2+ support
* More efficient GAL object retrieval
* Prevent organizers double listing to recipients
* Seach improvements (using searchfolder IDs)

Behavioral changes:

* Introduced $isMeeting mnemonic for meeting requests
* Remove RTF body handling (outdated, no clients <5 years uses RTF)
* Respect the USER_PRIVILEGE_SYNC flag of the user account on login
* Undesired folders are ignored for sync operations (Journal, RSS Feeds,...)
