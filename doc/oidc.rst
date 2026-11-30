OIDC authentication
===================

Sync accepts bearer access tokens through Gromox's dedicated
``mapi_logon_oidc`` interface. Install the corresponding PHP-MAPI and zcore
changes before enabling it. The existing password and web SSO interfaces remain
independent.

Configuration
-------------

Enable ``zcore_auth_oidc=yes`` in the ``gromox.cfg`` of the zcore instance
serving Sync and configure the ``oidc_issuer``, ``oidc_audiences`` (including
``gromox-eas``) and ``oidc_userid_claim`` directives there. All Gromox daemons
share that audience list. Gromox's ``doc/oidc-keycloak.rst`` contains the
command-line client and scope provisioning recipe.

In the Sync configuration, set:

.. code-block:: php

   define('OIDC_AUTH_MODE', 'mixed');
   define('OIDC_AUTHORIZATION_URI',
       'https://mail.example.com/adfs/oauth2/authorize');
   define('OIDC_USERID_CLAIM', 'preferred_username');
   define('USE_FULLEMAIL_FOR_LOGIN', true);

``legacy`` preserves password authentication. ``mixed`` accepts passwords and
bearer tokens. ``oidc`` requires bearer tokens. Some clients abort account
setup as soon as a Bearer challenge appears instead of falling back to Basic;
the Gmail app for Android is one. ``OIDC_BASIC_ONLY_USER_AGENTS`` lists user
agent prefixes that receive the legacy policy in ``mixed`` mode. It defaults
to ``['Android-Mail/']``. The ``oidc`` policy still rejects such clients. The authorization URI must be an
HTTPS endpoint configured for the mobile client. The compatibility bridge needs
an explicit client profile with that application's client ID, exact redirects
and EAS scope. Clients supporting ordinary OIDC can use Keycloak directly.

The Bearer challenge has the shape and position Exchange uses: it precedes
the Basic challenge and carries ``client_id``, optionally
``trusted_issuers``, ``token_types`` and ``authorization_uri``, because
Outlook's AutoDetect service decides from this text whether it offers modern
authentication. ``OIDC_CLIENT_ID`` overrides the default
``00000002-0000-0ff1-ce00-000000000000``, which matches gromox-http's
``oauth2_client_id``. ``OIDC_TRUSTED_ISSUERS`` adds the issuer hint, for
example ``http://mail.example.com/adfs/services/trust@example.com``.

The HTTPS frontend must pass the Authorization header and set PHP's ``HTTPS``
server variable. Sync does not trust a client-supplied forwarded-protocol header.
The selected mode applies to every request, including ``OPTIONS``.

Identity and client support
---------------------------

Sync reads the claim configured by ``OIDC_USERID_CLAIM`` from the JWT payload
during request initialization, without verifying the token. The setting defaults
to ``preferred_username``, including when omitted from an existing configuration,
and must match Gromox's ``oidc_userid_claim``. As with the username in Basic
authentication, this is a claimed login name for logging and provisioning
lookups; it does not authenticate the request. An omitted ``User`` parameter
defaults to that name. The token must contain a usable string in the configured
claim.

Authentication follows the original request sequence: after the start log and
configuration checks, ``OPTIONS`` authenticates at its handling point, normal
commands authenticate before processing, and ``Provision`` authenticates only
when no wipe is pending. Pending wipe delivery and acknowledgement can proceed
with an expired or rejected token, provided its claimed username can be parsed.
Wipe delivery requires the device to continue sending ActiveSync requests.

At login, Gromox verifies the token and requires the account's EAS privilege
before Sync opens mailbox data or normal device state. The claimed login name
and any supplied request username must match the verified canonical mailbox.
Bearer requests do not support the password login's impersonation syntax.
Certificate-owner restrictions still apply to the verified identity.

Android and Apple mail applications differ in their custom-provider support.
Gromox's ``doc/oidc-eas.rst`` describes managed Apple profiles and the Android
limitations. Validate sign-in, refresh and synchronization with the deployed
application; accepting bearer requests alone does not configure a device.

Validation
----------

Run ``php tests/oidc.php`` for request, policy, backend lifecycle and delayed
provisioning authentication checks. The provisioning fixture uses the entry
point's Composer autoloader. Fixtures stub mailbox operations and do not require
running mail services; wipe status and acknowledgements are isolated from the
real Admin API.
