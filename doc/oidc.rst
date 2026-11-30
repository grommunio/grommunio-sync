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

Gromox verifies the token before Sync uses its mailbox identity or opens device
state. The account must have the EAS privilege. A supplied request username must
match the verified canonical mailbox; when omitted, Sync obtains it from
Gromox. Bearer requests do not support the password login's impersonation syntax.
Certificate-owner restrictions still apply.

Android and Apple mail applications differ in their custom-provider support.
Gromox's ``doc/oidc-eas.rst`` describes managed Apple profiles and the Android
limitations. Validate sign-in, refresh and synchronization with the deployed
application; accepting bearer requests alone does not configure a device.

Validation
----------

Run ``php tests/oidc.php`` for request, policy and backend lifecycle checks. The
fixtures stub mailbox operations and do not require running mail services.
