## Changelog

6.2.0
- Added optional support for OAuth Client ID Metadata Documents (CIMD), so clients such as ChatGPT and Codex can connect without a client created by hand. It is off by default and only accepts clients on the hosts you allow. These clients get at most the admin scope
- The authorization server metadata now lists the `none` token endpoint authentication method of public clients, and every authorization response carries the `iss` parameter (RFC 9207)
- An authorization request without a `scope` now offers every scope the client and the user can have, instead of failing
- An authorization request with an empty `client_id` now shows an error message as text with HTTP 400, instead of a JSON error
- The consent screen now says that a super user can revoke access, instead of the account settings
- New event `OAuth2.addCimdClient.end`: it is triggered when a client metadata document client is added to the client list
- Listeners of `OAuth2.authorizationServerMetadata` must not change `issuer`, because the `iss` parameter of authorization responses always comes from the Matomo URL
- API: `getClients` and `getClient` return the type `cimd` and the new fields `metadata_fetched_at` and `metadata_expires_at`. `getClient`, `setClientActive` and `deleteClient` accept the URL of a `cimd` client. `updateClient` and `rotateSecret` do not accept it

6.1.4 - 2026-12-21
- Hardened refresh token validation: a refresh token is only accepted while the access token it was issued with still exists. Clients holding such a token need to be authorized again

6.1.3 - 2026-11-30
- Hardened the consent screen: an application can only be authorized by the user signed in to Matomo in the browser, and the consent form is tied to that user
- Updated dependencies

6.1.2 - 2026-11-23
- Updated dependencies

6.1.1 - 2026-11-16
- Answered requests for an unknown client with HTTP 404, invalid client settings with HTTP 400 and refused token, user update and preference requests of OAuth 2.0 tokens with HTTP 403, instead of HTTP 200 with an error message
- Deleting an unknown OAuth 2.0 client now fails with HTTP 404 instead of reporting it as deleted

6.1.0 - 2026-11-09
- OAuth 2.0 clients such as MCP integrations can now discover the authorization server on root installs without a web server rewrite rule. The plugin writes the discovery document to `.well-known/oauth-authorization-server` in the Matomo directory and keeps it up to date, and the new `oauth2:write-discovery-file` command writes it by hand. It is only written for an `https` Matomo URL; set `force_ssl = 1` if Matomo is also reachable over `http`.
- Instances using a host specific config don't write the discovery file, as they share it with the other instances of the codebase; others can turn it off with `[OAuth2] write_discovery_file = 0`. Such setups use a web server rule instead.
- Added an **OAuth 2.0 discovery endpoint** check to the System Check. It reports whether clients can discover the authorization server and whether the document is sent as JSON, and shows the web server configuration to add if not.
- Added IIS instructions for the discovery endpoint to the README, and an nginx block that sends the static file as JSON.
- The discovery document reports the Matomo base URL as `issuer` when it is requested as `index.php?module=OAuth2&action=metadata`, instead of a URL ending in `index.php`.
- The discovery document served by `index.php?module=OAuth2&action=metadata` is now sent with `Cache-Control: private`, so only clients cache it and shared caches such as proxies don't, as its URLs come from the request.
- Added code to harden client validation
- OAuth 2.0 clients without a grant type can no longer obtain tokens until one is selected
- Deleting a user now pauses the OAuth 2.0 clients they created instead of deleting them, and records this in the activity log. Such clients are listed as "Disabled, owner deleted" and can't be resumed; delete them and create a new client instead
- Clients whose creator was deleted before this change are paused on update instead of being listed as active. The new `oauth2:pause-clients-without-owner` command does the same by hand
- The `OAuth2.deleteClientWithOwner.end` event is no longer triggered; use `OAuth2.pauseClientOfDeletedOwner.end` instead
- Updated dependencies

6.0.4 - 2026-11-02
- OAuth 2.0 clients can be selected in the activity log's "Filter by item" filter

6.0.3 - 2026-10-26
- Updated dependencies

6.0.2 - 2026-09-07
- Deleting a user now removes the OAuth 2.0 clients they own, together with the access tokens, refresh tokens and authorization codes issued for those clients. The credentials the deleted user was granted for clients owned by somebody else are removed as well, while those clients themselves are kept.
- Clients whose owner no longer exists are no longer accepted in any grant and their tokens no longer authenticate, so credentials left behind by an incomplete cleanup cannot start acting as a different user that is later given the same login.
- Clients removed because their owner was deleted are now reported in the activity log, and the new `OAuth2.deleteClientWithOwner.end` event reports them to other plugins.
- The access token and authorization code tables are now indexed by `user_login`, so deleting a user no longer scans them in full.
- A plugin listening to `OAuth2.deleteClientWithOwner.end` that throws no longer stops the remaining removed clients from being reported. The clients themselves were already deleted before the event was posted, so only their activity log entries were affected.

6.0.1 - 2026-09-07
- Re-designed client authorization screen

6.0.0 - 2026-08-11
- Compatibility with Matomo 6

5.3.1 - 2026-08-06
- Added code to harden authentication checks when a password confirmation is requested for an OAuth2 authenticated request

5.3.0 - 2026-08-03
- Authorize requests may now carry multiple scopes; the consent screen shows a radio group and the user grants exactly one scope (defaulting to the least privileged). Issued tokens still carry a single scope.
- Scopes offered on the consent screen are limited to those the authorizing user can actually grant. If the user's access level is too low for every requested scope, the error now says so and names the scopes, instead of reporting an invalid client scope mapping.
- Clients with an empty scope list now fall back to the globally allowed scopes during authorization (previously rejected), matching the token endpoint behaviour.
- The scope configured for a client is now applied as the maximum access level a user can grant it, as the setting has always been documented. A client configured with `matomo:admin` can therefore be granted `matomo:write` or `matomo:read` as well, which is what lets the user choose a scope on the consent screen. Clients can never be granted more than their configured scope. The client credentials grant is unchanged and still requires the exact configured scope, as no user is involved to choose a lower one.
- Added code to harden the consent decision handling on the authorize endpoint
- The `OAuth2.authorize.decision.end` event and the authorize activity keep reporting the granted scope in `scopes`, which is now empty when the request was denied, and add `requestedScopes` with everything the client asked for.
- The activity log entry for an authorization decision now names the granted scope and the scopes the client requested, instead of only naming the client.
- The activity log descriptions for OAuth 2.0 clients are now translatable, where they were previously always shown in English.

5.2.4 - 2026-07-27
- Added code to warn users if scope is downgraded

5.2.3 - 2026-07-20
- Added code to harden check and disallow update user action

5.2.2 - 2026-07-16
- Added code to harden check and disallow app specific token action

5.2.1 - 2026-07-13
- Added code to revoke tokens on client downgrade to public

5.2.0 - 2026-07-06
- Added support for the `/.well-known/oauth-authorization-server` discovery endpoint (RFC 8414), serving the authorization server metadata as JSON.
- Added the `OAuth2.authorizationServerMetadata` event so other plugins can extend the discovery document.
- Added code to improve grant policy check

5.1.1 - 2026-06-17
- Fixes scope-limited OAuth tokens owned by a super user failing all API requests with a "requires superuser access" error.
- Added code to reconcile capability permission based on scope

5.1.0 - 2026-06-08
- Added password confirmation for add, edit, delete and rotate token action. 

5.0.4 - 2026-05-25
- Added code to log activity on auth approve and deny
- Added code to log warning on auth failure
- Improved isRevoked checked to check for client status also

5.0.3 - 2026-05-11
- Added code to show token and authorize URL at the top of list screen
- Added better validation check for redirect URL, setting values and show client secret along with success message

5.0.2 - 2026-04-27
- Updated API documentation
- Added code to show scope in the list view
- Updated and scoped dependencies to support lower and higher PHP (>=8.1) versions

5.0.1 - 2026-04-17
- Fixes README.md

5.0.0 - 2026-04-13
- Initial release to create OAuth 2.0 clients for token generation and API access
