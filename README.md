# OAuth 2.0 Plugin for Matomo

[![Build Status](https://github.com/matomo-org/plugin-OAuth2/actions/workflows/matomo-tests.yml/badge.svg)](https://github.com/matomo-org/plugin-OAuth2/actions/workflows/matomo-tests.yml)

## Description

This plugin adds a **first-party OAuth 2.0 Authorization Server** to Matomo, allowing external applications to securely access Matomo APIs using OAuth2 access tokens instead of `token_auth`.

It supports standard OAuth 2.0 flows including **Authorization Code (PKCE)**, **Client Credentials**, and **Refresh Token**.

The OAuth 2.0 plugin replaces static authentication with a token-based flow tied to your existing login system. Each application requests permission, receives scoped access, and operates within defined limits. No need to distribute or manage long-lived credentials across tools and services.

Tokens expire by default, can be refreshed when needed, and revoked instantly without affecting other integrations. This reduces exposure and simplifies access management.

For teams running multiple integrations, OAuth 2.0 is the practical choice for secure, maintainable access to Matomo data. Every connection is authorised, bounded, and straightforward to control.

## Features

- OAuth 2.0 Authorization Server integrated with Matomo
- Manage OAuth clients via **Administration → Platform → OAuth 2.0** (For Matomo Cloud it will be **Administration → Export → OAuth 2.0**)
- Supported grant types:
  - Authorization Code (with PKCE)
  - Client Credentials
  - Refresh Token
- OAuth scopes:
  - `matomo:read`
  - `matomo:write`
  - `matomo:admin`
  - `matomo:superuser`
- RSA signing keys for JWT tokens
- Built using **league/oauth2-server**
- Bearer token authentication for Matomo APIs
- Client management UI with create, edit, pause/resume, delete, and secret rotation for confidential clients
- Optional support for [Client ID Metadata Documents](https://datatracker.ietf.org/doc/draft-ietf-oauth-client-id-metadata-document/) (CIMD), so clients such as ChatGPT and Codex can connect without a client created by hand

## OAuth Endpoints

| Endpoint | Description |
| --- | --- |
| `/index.php?module=OAuth2&action=authorize` | Authorization endpoint |
| `/index.php?module=OAuth2&action=token` | Token endpoint |

Optional cleaner routes can be added:

```
/oauth2/authorize
/oauth2/token
```

If Matomo is in a subdirectory, put these routes below it, for example `/matomo/oauth2/authorize`. With a route at the domain root, the `iss` parameter does not contain the subdirectory, so it does not match the `issuer` in the discovery document.

## Authorization Server Metadata (Discovery)

The plugin exposes an [RFC 8414](https://datatracker.ietf.org/doc/html/rfc8414) **OAuth 2.0 Authorization Server Metadata** document so clients can discover the endpoints and capabilities automatically:

```
/.well-known/oauth-authorization-server
```

It returns JSON describing the issuer, authorization/token endpoints, supported scopes, grant types, response types, PKCE methods, and token endpoint authentication methods. The contents reflect your current OAuth 2.0 system settings (e.g. disabled grant types are omitted).

Example response:

```json
{
  "issuer": "https://matomo.example.com",
  "authorization_endpoint": "https://matomo.example.com/index.php?module=OAuth2&action=authorize",
  "token_endpoint": "https://matomo.example.com/index.php?module=OAuth2&action=token",
  "scopes_supported": ["matomo:read", "matomo:write", "matomo:admin"],
  "response_types_supported": ["code"],
  "code_challenge_methods_supported": ["S256", "plain"],
  "grant_types_supported": ["authorization_code", "client_credentials", "refresh_token"],
  "token_endpoint_auth_methods_supported": ["client_secret_basic", "client_secret_post", "none"],
  "authorization_response_iss_parameter_supported": true
}
```

`none` is the method of public clients, which use PKCE instead of a secret. Every authorization response carries the `iss` parameter ([RFC 9207](https://datatracker.ietf.org/doc/html/rfc9207)), with the same value as `issuer`. While client metadata documents are allowed (see below), the document also has `"client_id_metadata_document_supported": true`.

### Extending the metadata

Other plugins (for example an MCP or AI integration) can add or override fields in the discovery document by listening to the `OAuth2.authorizationServerMetadata` event. It is fired after the base document is built and receives the metadata array by reference:

```php
public function registerEvents()
{
    return [
        'OAuth2.authorizationServerMetadata' => 'extendAuthorizationServerMetadata',
    ];
}

public function extendAuthorizationServerMetadata(array &$metadata)
{
    $metadata['registration_endpoint'] = 'https://matomo.example.com/index.php?module=MyPlugin&action=register';
}
```

This is the recommended way to contribute optional RFC 8414 fields such as `registration_endpoint`, `introspection_endpoint`, `revocation_endpoint`, or `jwks_uri`.

Do not change `issuer`. The `iss` parameter of authorization responses always comes from the Matomo URL, so a different `issuer` makes clients reject every authorization response.

### Making the discovery URL reachable

The discovery path lives at the domain root, outside Matomo's `index.php`, so the web server has to serve something there.

**Root installs (Matomo at `https://example.com/`): no web server configuration needed in most cases.** The plugin writes the document as a static file to `.well-known/oauth-authorization-server` in the Matomo directory, which Apache, nginx and IIS serve like any other file. It also writes a `.htaccess` (Apache) and a `web.config` (IIS) next to it, so the file is sent as JSON. The `.htaccess` needs `AllowOverride FileInfo`, as Matomo's own `.htaccess` files do; if your server doesn't apply `.htaccess` files, the System Check shows a virtual host block instead. The file is written when the plugin is activated or updated to 6.1.0 or 6.2.0, and again whenever the system settings change or another plugin is activated or deactivated. A daily scheduled task rewrites it when its content has changed for any other reason, for example after a move to a new domain or to HTTPS, or after a plugin update that adds fields. It is removed when the plugin is deactivated.

The file is only written for an `https` Matomo URL, as RFC 8414 requires an `https` issuer. Matomo stores the URL it was last opened with, so on an install that is also reachable over `http`, set `force_ssl = 1` in the `[General]` section of `config/config.ini.php`: otherwise a single `http` request would change it, and the file would not be updated until Matomo is opened over `https` again (the System Check warns about this).

**Nginx** ignores both helper files and serves the extensionless file with its `default_type`, usually `application/octet-stream`, which some clients reject. Add this inside the Matomo `server { ... }` block so it is sent as JSON:

```nginx
location = /.well-known/oauth-authorization-server {
    default_type application/json;
}
```

This needs the Matomo directory to be writable by PHP. If it is not, or to update the file by hand, run:

```
./console oauth2:write-discovery-file
```

The file is never written over a file that was not written by Matomo, unless `--force` is given. It describes the Matomo URL stored for the install, which follows the host Matomo was last opened under. If Matomo is reachable under several host names, the file names whichever was used last, so use the web server rule below instead.

**Several web servers** each serve their own copy of the Matomo directory, but the file is only written or removed on the server that runs the action. Run `./console oauth2:write-discovery-file` on each of them (or include the file in your deployment), or use the web server rule below.

**Several Matomo instances on one codebase** (host specific config files) share the Matomo directory but not the Matomo URL, so one file can't describe all of them. Matomo doesn't write the file when it runs with a host specific config, so use the web server rule below. On other shared setups, turn writing it off in each instance's `config.ini.php`:

```ini
[OAuth2]
write_discovery_file = 0
```

Setting `write_discovery_file = 1` writes the file even with a host specific config.

**Check it:** *Administration → System → System Check* shows **OAuth 2.0 discovery endpoint**. It requests the discovery URL and reports whether clients can discover the authorization server and whether the document is sent as JSON. If they can't, it shows the web server rule for your server, with your subdirectory filled in.

### Web server rule (fallback)

Use a rule forwarding the discovery path to the plugin's metadata action (`index.php?module=OAuth2&action=metadata`) when Matomo is installed in a subdirectory, when the static file can't be written, or when Matomo is reachable under several host names. Use an **internal rewrite** (not a redirect), matching the **exact path with no trailing slash**.

Until this is fixed in Matomo core, each forwarded request makes Matomo store a URL under `/.well-known/` as its own URL (e.g. `https://example.com/.well-known/`), which links in emails and reports use until Matomo is opened in a browser again. The plugin ignores such a URL for the discovery document.

**Apache** (`.htaccess` in the Matomo root, or the vhost):

```apache
<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteRule ^/?\.well-known/oauth-authorization-server$ /index.php?module=OAuth2&action=metadata [L,QSA]
</IfModule>
```

**Nginx** (inside the Matomo `server { ... }` block):

```nginx
location = /.well-known/oauth-authorization-server {
    rewrite ^ /index.php?module=OAuth2&action=metadata last;
}
```

This block replaces the `default_type` one above: if you added that, remove it, as nginx refuses to load two `location` blocks for the same path.

**IIS** (requires the [URL Rewrite](https://www.iis.net/downloads/microsoft/url-rewrite) module; inside `<system.webServer>` of the root `web.config`):

```xml
<rewrite>
  <rules>
    <rule name="OAuth2 discovery" stopProcessing="true">
      <match url="^\.well-known/oauth-authorization-server$" />
      <action type="Rewrite" url="index.php?module=OAuth2&amp;action=metadata" />
    </rule>
  </rules>
</rewrite>
```

Without the URL Rewrite module, IIS rejects a `web.config` containing a `<rewrite>` section with a 500.19 error for the whole site, so install the module first.

In all cases the rewrite is internal. The plugin derives the `issuer` from the original request path, or uses the Matomo base URL when the server passes on the rewritten one. Do not use a redirect (`return 301` / `rewrite ... permanent`), as that would change the path and break discovery.

A web server rule takes precedence over the static file, so with a rule in place the document is always served by Matomo itself.

**DDEV** uses nginx-fpm by default. Add a config snippet so DDEV includes it inside the site's `server { ... }` block — create `.ddev/nginx/oauth2-well-known.conf`:

```nginx
location = /.well-known/oauth-authorization-server {
    rewrite ^ /index.php?module=OAuth2&action=metadata last;
}
```

Then run `ddev restart` to apply it. (If your project uses the `apache-fpm` webserver type instead, put the Apache `RewriteRule` above into `.ddev/apache/apache-site.conf` and restart.)

Notes:

- **Subdirectory installs:** the `issuer` is the Matomo base URL including the subdirectory (e.g. `https://example.com/matomo`). Per [RFC 8414 §3.1](https://datatracker.ietf.org/doc/html/rfc8414#section-3.1), the well-known string is inserted between the host and the issuer's path component, so the canonical discovery URL is `https://example.com/.well-known/oauth-authorization-server/matomo`. Note this lives at the **domain root**, not under the Matomo directory, so the static file can't be used and the rewrite must go in the root server config and route to the subdirectory's front controller, e.g. Apache:

    ```apache
    RewriteRule ^/?\.well-known/oauth-authorization-server/matomo$ /matomo/index.php?module=OAuth2&action=metadata [L,QSA]
    ```

    The plugin derives the `issuer` correctly from either layout, so it also accepts the appended form `https://example.com/matomo/.well-known/oauth-authorization-server` — handy when you can only edit Matomo's own `.htaccess` — but the RFC 8414 form above is what spec-compliant clients request.

## Setup

### 1. Create an OAuth Client

Navigate to:

```
Administration → Platform → OAuth 2.0 (On-premise)
Administration → Export → OAuth 2.0 (Matomo Cloud)
```

Create a client and configure:

- Client type
  - **Confidential** (requires client secret)
  - **Public** (no secret)
- Allowed grant types
- Allowed scopes
- Redirect URI (required for Authorization Code flow)

From the client list, you can pause or resume a client, open it for editing, or delete it. For confidential clients, secret rotation is available from the edit screen.

Client secrets are shown in full only when a confidential client is created or when its secret is rotated. After that, the secret is masked and must be rotated again if you need a new value.

Example client:

```
Client ID: analytics_app
Client Secret: 7fa9c0f81b8b4a12
Redirect URI: https://example-app.com/oauth/callback
```

### Connect clients that use a client metadata document (CIMD)

Some clients, such as ChatGPT and Codex, identify themselves by the `https` URL of a client metadata document instead of a client ID created in Matomo. To let them connect:

1. Go to **Administration → System → General settings → OAuth 2.0**.
2. Turn on **Allow clients that identify themselves by a client metadata document (CIMD)**.
3. In **Allowed hosts for client metadata documents**, enter the hosts you trust, one per line (for example `chatgpt.com`). At least one host is required: only clients on these hosts can connect.
4. In the client, enter the URL of the Matomo MCP server: `https://{domain}/index.php?module=API&method=McpServer.mcp&format=mcp`. The client finds the authorization server through the discovery document.

When a user starts the connection, Matomo fetches the document from the client's URL and shows the consent screen with the client name, its host and the host the user is sent to after they allow access. If that host is a loopback address or `localhost`, the screen also shows a warning. The client is added to the client list, labelled as a metadata document client, when a user allows access for the first time.

- The client is public: it uses PKCE and has no secret.
- It can get at most the admin scope, never super user access. Each user chooses the scope on the consent screen and can only grant what they have access to.
- Tokens act as the user who allowed access.
- You can pause, resume or delete the client in the client list, but not edit it. A deleted client is added again the next time a user allows it. To block a client, pause it or remove its host from the allowed hosts.
- Turning the setting off, or removing a host from the allowed hosts, also stops the tokens these clients already have.
- At most 1000 such clients can be added. Delete the ones you no longer use to add new ones. Any user with view access can add a client for a document on an allowed host, so only allow hosts whose content you trust.
- If Matomo cannot get the document of a stored client when it has to fetch it again, the token endpoint answers with HTTP 503. Matomo keeps the tokens, and the client can try again later.
- If the document of a stored client names another client ID, Matomo revokes the tokens of all users of that client. No activity log entry is written.

Matomo fetches the document over a connection that only reaches public IP addresses. This needs the PHP curl extension. Matomo does not send the request through a configured proxy: if `[proxy] host` is set, add the client hosts to `[proxy] exclude`. Otherwise Matomo cannot fetch the documents: users see that the client is temporarily unavailable, and the log gives the reason. The request sends the user agent `Matomo/<version>` and no user data. If a proxy in front of Matomo adds a `Via` header to the user's request, Matomo also sends the value of this header. A document is kept for the time its `Cache-Control` header gives, between 5 minutes and 24 hours (1 hour without the header). The document must be at most 5 KB, list `none` as its token endpoint authentication method, allow the `authorization_code` grant and list its redirect URIs, which must use `https` (or `http` on a loopback address or `localhost`, where the authorization request can use any port). The client ID URL can have at most 80 characters. Its host must be in lowercase ASCII, without a trailing dot (an internationalised name must use its `xn--` form). Matomo does not follow redirects: the document must be at the client ID URL.

## OAuth Flow Overview

1. Client redirects the user to `/authorize`
2. User logs into Matomo and approves access
3. Matomo redirects back with an authorization `code`
4. Client exchanges the `code` for an access token at `/token`
5. Client calls Matomo APIs using

```
Authorization: Bearer ACCESS_TOKEN
```

## Authorization Code Flow

### Step 1: Generate PKCE Parameters (Public Clients)

PKCE requires two values:

- `code_verifier`
- `code_challenge`

Example:

```
code_verifier = dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk
code_challenge = E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM
```

Where:

```
code_challenge = BASE64URL(SHA256(code_verifier))
```

### Step 2: Redirect User to Authorization Endpoint

#### PKCE Example (Public Client)

```
https://matomo.example.com/index.php?module=OAuth2&action=authorize
&response_type=code
&client_id=analytics_app
&redirect_uri=https://example-app.com/oauth/callback
&scope=matomo:read
&state=abc123
&code_challenge=E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM
&code_challenge_method=S256
```

The `scope` parameter is optional. If the request has no `scope`, the consent screen offers every scope that the client and the user can have.

#### Confidential Client Example

```
https://matomo.example.com/index.php?module=OAuth2&action=authorize
&response_type=code
&client_id=analytics_app
&redirect_uri=https://example-app.com/oauth/callback
&scope=matomo:read
&state=abc123
```

The user will:

1. Log in to Matomo
2. Review requested permissions (if the request lists multiple space-separated scopes, pick exactly one to grant — the least privileged scope is preselected)
3. Click **Allow**

Matomo will redirect back:

```
https://example-app.com/oauth/callback?code=AUTHORIZATION_CODE&state=abc123&iss=https%3A%2F%2Fmatomo.example.com
```

The `iss` parameter has the same value as `issuer` in the discovery document. Make sure that it matches before you use the code.

## Exchange Authorization Code for Tokens

**Note:** The authorize request may list multiple space-separated scopes (e.g. `scope=matomo:read matomo:write`). The user grants exactly one of them on the consent screen, and the issued tokens always carry that single scope. The scope configured for a client is the maximum a user can grant it, so a client configured with `matomo:admin` can also be granted `matomo:write` or `matomo:read`. Tokens obtained with the client credentials grant always use the exact configured scope.

### PKCE Token Request

```
curl -X POST 'https://matomo.example.com/index.php?module=OAuth2&action=token' \
  -H 'Content-Type: application/x-www-form-urlencoded' \
  -d 'grant_type=authorization_code' \
  -d 'client_id=analytics_app' \
  -d 'redirect_uri=https://example-app.com/oauth/callback' \
  -d 'code=AUTHORIZATION_CODE' \
  -d 'code_verifier=dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'
```

### Confidential Client Token Request

```
curl -X POST 'https://matomo.example.com/index.php?module=OAuth2&action=token' \
  -H 'Content-Type: application/x-www-form-urlencoded' \
  -d 'grant_type=authorization_code' \
  -d 'client_id=analytics_app' \
  -d 'client_secret=7fa9c0f81b8b4a12' \
  -d 'redirect_uri=https://example-app.com/oauth/callback' \
  -d 'code=AUTHORIZATION_CODE'
```

## Client Credentials Flow (Server-to-Server)

The **Client Credentials grant** is used when a backend service needs to access Matomo APIs **without user interaction**.

Typical use cases:

- Internal analytics dashboards
- Scheduled data exports
- Backend integrations

### Token Request

```
curl -X POST 'https://matomo.example.com/index.php?module=OAuth2&action=token' \
  -H 'Content-Type: application/x-www-form-urlencoded' \
  -d 'grant_type=client_credentials' \
  -d 'client_id=analytics_app' \
  -d 'client_secret=7fa9c0f81b8b4a12' \
  -d 'scope=matomo:read'
```

## Example Token Response

```json
{
  "token_type": "Bearer",
  "expires_in": 3600,
  "access_token": "eyJhbGciOiJSUzI1NiIsInR5cCI6IkpXVCJ9...",
  "refresh_token": "def50200a1b9"
}
```

## Refresh Token

Use a refresh token to obtain a new access token.

### Public Client (PKCE)

```
curl -X POST 'https://matomo.example.com/index.php?module=OAuth2&action=token' \
  -H 'Content-Type: application/x-www-form-urlencoded' \
  -d 'grant_type=refresh_token' \
  -d 'client_id=analytics_app' \
  -d 'refresh_token=def50200a1b9'
```

### Confidential Client

```
curl -X POST 'https://matomo.example.com/index.php?module=OAuth2&action=token' \
  -H 'Content-Type: application/x-www-form-urlencoded' \
  -d 'grant_type=refresh_token' \
  -d 'client_id=analytics_app' \
  -d 'client_secret=7fa9c0f81b8b4a12' \
  -d 'refresh_token=def50200a1b9'
```

## Calling Matomo APIs with OAuth 2.0

Once an access token is obtained, call Matomo APIs using the **Bearer token**.

Example:

```
curl https://matomo.example.com/index.php \
  -H "Authorization: Bearer ACCESS_TOKEN" \
  -d "module=API" \
  -d "method=VisitsSummary.get" \
  -d "idSite=1" \
  -d "period=day" \
  -d "date=today" \
  -d "format=json"
```

Example response:

```json
{
  "nb_visits": 124,
  "nb_actions": 210
}
```

## Security Notes

- Never expose **client secrets** in frontend applications.
- Public clients **must use PKCE**.
- Always use **HTTPS**.
- Store access tokens securely.
- Rotate client secrets periodically.
