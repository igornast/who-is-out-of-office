# OAuth module

The OAuth module is the authorization server for the application's MCP resource. Claude Code and other MCP clients use it to obtain tokens for `/mcp`. A client is identified either by a configured static client ID or by a Client ID Metadata Document (CIMD) URL. The URL itself is the client identity and is compared byte for byte.

The main flow is authorization code plus PKCE: the client discovers the server, sends the user through sign-in and consent, exchanges the code for an access token and refresh token, then calls `/mcp`. The server uses PKCE S256, hashes codes and tokens, rotates refresh tokens, revokes grants, records consent per user, and can be disabled by an administrator through the MCP access setting.

Dynamic Client Registration (DCR) is not supported because it needs an unauthenticated endpoint that lets anyone create client records. This server has no such endpoint. Static entries and CIMD identify a client without one.

## Connecting a client

1. An administrator enables MCP access in App Settings. Open `/app/settings/connected-apps`, which shows both commands, and copy the Claude Code command shown for `whoisooo`:

   ```text
   claude mcp add --transport http whoisooo <APP_BASE_URL>/mcp
   ```

2. Run the command in a terminal. `claude mcp add` registers the server in Claude Code; it does not start sign-in.
3. In Claude Code, run `/mcp`, select `whoisooo`, and complete the browser sign-in and consent flow. `claude mcp login whoisooo` starts the same login flow directly.
4. After consent, the browser returns the authorization code to Claude Code's localhost callback. Claude Code exchanges the code and calls `/mcp` with the returned access token. Signing in on a second machine for the same user and application invalidates the first machine's tokens. The Connected apps page can revoke the connection.

For Codex, use `codex mcp add whoisooo --url <APP_BASE_URL>/mcp`. It finds the server's OAuth support and starts browser sign-in and consent straight away. Run `codex mcp login whoisooo` to sign in again later.

### Other MCP clients

Other MCP clients connect with a Client ID Metadata Document (CIMD) or a static client. A static client is needed in two cases: the client does not support CIMD, or the installation can reach the internet only through a proxy. CIMD needs direct outbound HTTPS from the `php` container so the server can fetch the client's metadata. In both cases, ask the administrator to register a static client. The [production deployment guide](../../../../docs/production-deployment.md#static-oauth-clients) has the deployment steps.

Tell the administrator the client's name and its OAuth redirect URI. The redirect URI must use `https`, or `http` on `localhost`, `127.0.0.1` or `[::1]`, and the client must not use a client secret. The administrator adds the static entry and gives you its `client_id`. Then add `<APP_BASE_URL>/mcp` as the server in your client and set that `client_id`, if the client lets you set one. For Claude Code, use the [static client command](#adding-a-static-client).

## Endpoint map

| Method | Path | Firewall or authentication | Purpose |
|---|---|---|---|
| `GET`, `OPTIONS` | `/.well-known/oauth-authorization-server` | `oauth_public` | OAuth server metadata |
| `GET`, `OPTIONS` | `/.well-known/oauth-protected-resource`, `/.well-known/oauth-protected-resource/mcp` | `oauth_public` | Protected-resource metadata |
| `GET`, `POST` | `/oauth/authorize` | `main`, logged-in user | Login, consent and authorization code issuance |
| `POST`, `OPTIONS` | `/oauth/token` | `oauth_public` | Code exchange and refresh |
| `POST`, `OPTIONS` | `/oauth/revoke` | `oauth_public` | RFC 7009 token revocation |
| `POST`, `GET`, `DELETE`, `OPTIONS` | `/mcp` | `mcp`, bearer access token except an unauthenticated preflight | MCP resource requests |

Firewalls are matched in order: `dev`, `oauth_public`, `mcp`, then `main`. `oauth_public` must stay before `main`, because the first matching firewall wins.

## Architecture

```
OAuth/
├── Command/              # Cleanup command
├── Controller/           # Authorization, metadata, token and revocation endpoints
├── DTO/                  # Authorization and client metadata data
├── Exception/            # OAuth and CIMD fetch errors
├── Form/                 # Consent form
├── Repository/           # Repository interfaces for OAuth data
├── Service/              # Resolution, validation, PKCE, tokens and server config
├── UseCase/
│   ├── Command/           # Issue, exchange, refresh, revoke and cleanup handlers
│   └── Query/             # Server metadata, grants, and access-token queries
├── OAuthFacade.php        # Module entry point
├── ClientMetadataDocumentFetcherInterface.php
└── template/             # Consent and error pages

Infrastructure/OAuth/
├── ClientMetadataDocumentFetcher.php
├── HostResolverInterface.php
├── NativeHostResolver.php
└── PublicIpPolicy.php
```

Shared components include `Shared/Facade/OAuthFacadeInterface.php`, `Shared/DTO/OAuth/`, `Shared/Handler/OAuth/`, the OAuth exceptions, and the security listeners for MCP access and password changes. `Infrastructure/OAuth` performs DNS resolution and HTTP fetching. Doctrine entities, XML mappings and repositories live under `Infrastructure/Doctrine`.

## Data model

| Table | Purpose | Important columns |
|---|---|---|
| `oauth_client` | Client seen on approved consent | `id`, `client_id`, `client_name`, `last_consented_at`, `created_at`, `updated_at` |
| `oauth_grant` | One user's authorization for one client | `user_id`, `oauth_client_id`, `scopes`, `resource`, `last_used_at` |
| `oauth_authorization_code` | Short-lived, single-use authorization transaction | `code_hash`, `user_id`, `oauth_client_id`, `oauth_grant_id`, `redirect_uri`, `code_challenge`, `scopes`, `resource`, `expires_at`, `used_at` |
| `oauth_access_token` | Short-lived bearer token | `token_hash`, `oauth_grant_id`, `scopes`, `expires_at` |
| `oauth_refresh_token` | Rotating refresh token | `token_hash`, `oauth_grant_id`, `scopes`, `expires_at`, `rotated_at` |

The authorization code is created after consent and before the grant. Code exchange creates or updates the user-client grant, then issues the access and refresh tokens. If that user authorizes the same client again, exchange removes the existing grant's tokens before issuing the new pair and replaces its scopes.

`oauth_client.client_id` is `VARCHAR(255)` with the `ascii_bin` collation. Client IDs are printable ASCII and case-sensitive. Codes, access tokens and refresh tokens are stored as SHA-256 hashes. Grants have no expiry of their own. Daily cleanup removes grants with no live token.

## Authorization flow

1. A client starts `GET /oauth/authorize` with its client ID, exact redirect URI, `response_type=code`, an S256 PKCE challenge, scopes and the canonical MCP resource.
2. `AuthorizationRequestValidator` asks `OAuthClientResolver` to resolve the client. The resolver checks `StaticClientRegistry`, then validates and fetches a CIMD URL on a cache miss.
3. The logged-in eligible user reviews the same-origin, CSRF-protected consent page. The pending authorization is held in the session for 10 minutes.
4. On approval, `IssueAuthorizationCodeCommandHandler` records consent and stores a 60-second authorization code. A denial does not create a client row.
5. The client sends the code, exact redirect URI and verifier to `POST /oauth/token`. `ExchangeAuthorizationCodeCommandHandler` verifies the code and PKCE challenge, creates or updates the grant, deletes existing tokens for that grant, and issues a 15-minute access token plus a 30-day refresh token.
6. MCP requests use the access token. Refreshing rotates the refresh token. Reuse of a used code or refresh token revokes the grant.

The scopes are `leave:read` and `leave:write`. If `scope` is omitted from an authorization request, both scopes are granted by default. A requested scope must be one of those values. Eligibility is checked during authorization, code exchange, refresh and access-token validation. An ineligible user is refused at authorization time; existing grants are deleted only when code exchange, refresh or access-token validation finds that user ineligible.

## Client identification

The static registry is checked first. It is configured by `oauth.static_clients` in `app/config/packages/oauth.yaml` and matches `client_id` byte for byte. A static entry has `client_id`, `client_name` and one to ten `redirect_uris`, using the same redirect rules as CIMD. Production ships an empty list.

If the registry has no match, the client ID must be a CIMD URL. It must be printable ASCII, an `https` URL with an ASCII LDH hostname of at least two labels, an alphabetic final label, no explicit port, no query, no fragment, no userinfo, no backslash and a path other than `/`. The host must not be this application's host. IP literals, IDN or homoglyph hosts, trailing dots, and `.` or `..` path segments are refused.

The fetched document must be a JSON object whose `client_id` equals the requested URL exactly. It must contain a valid `client_name` and one to ten unique `redirect_uris`. It must not contain `client_secret` or `client_secret_expires_at`, and `token_endpoint_auth_method` must be `none` when present. If present, `grant_types` must include `authorization_code` and `response_types` must include `code`. Other document fields are ignored.

Redirect URIs are validated before consent to prevent an authorization response from being sent to an untrusted endpoint. Matching is exact, with one loopback exception: an `http` URI for `localhost`, `127.0.0.1` or `[::1]` may use a different valid port from the configured URI. The scheme, host, path and query still match exactly. Loopback port `0`, leading zeroes, case changes and all changes to non-loopback URIs fail. Each redirect URI is limited to 2048 characters.

### CIMD fetch guard

The fetch guard limits where the server can connect and how much work it can do. `ClientMetadataDocumentFetcher` resolves the host once through `HostResolverInterface` and accepts public IPv4 addresses only. It pins the HTTP request to the first resolved address, uses a direct connection with `no_proxy: '*'`, sends `Accept-Encoding: identity`, follows no redirects, and rejects private or special addresses. The response must have HTTP 200 and a JSON media type, either `application/json` or `application/*+json`, and no more than 5 KB. The total deadline is 3 seconds, including DNS, and the idle timeout is 2 seconds. DNS itself cannot be interrupted by PHP; the production resolver options reduce how long the system resolver waits.

Validated documents use the `oauth.client_metadata_cache` pool. `Cache-Control: no-store` and `no-cache` disable storage. Otherwise `max-age` is reduced by `Age`. If `Age` is at least `max-age`, the document is not cached; otherwise the remaining value is clamped to 60 seconds through 24 hours. Without `max-age`, the default is one hour. The cache key is a SHA-256 digest of the client ID. A cache miss consumes `oauth_client_metadata_fetch`, a sliding limit of 10 fetches per user per 10 minutes. Anonymous users cannot start the authorization flow.

## Adding a static client

Add an entry to `app/config/packages/oauth.yaml`:

```yaml
parameters:
    oauth.static_clients:
        - client_id: claude-mcp
          client_name: Claude
          redirect_uris:
              - http://localhost:5000/callback
```

The value must remain a YAML list. An empty value such as `oauth.static_clients:` becomes `null`. The container does not reject that value while booting, but every `/oauth/authorize` request reaches `StaticClientRegistry::__construct(array)` and returns `500` with a `TypeError` in the log. A literal `%` in this Symfony configuration is written as `%%`.

An invalid static entry throws an uncaught `\InvalidArgumentException` whenever the registry is created, so every `/oauth/authorize` request returns `500` until the configuration is fixed. Token, refresh, revoke, discovery and `/mcp` continue to work, so existing connections continue to work. Symfony logs the zero-based entry and a reason from the registry or validator, for example `entry must be an array.`, `client_id must be a string.`, `duplicate client_id.`, `Invalid redirect URI.`, `Invalid client metadata.`, or `Only public clients are supported.`

The page does not show static-client options. A static-client user can run this variant with a registered client ID. `--callback-port` is optional for a loopback redirect URI because the port may differ; the scheme, host and path must match, and the query must match when present:

```text
claude mcp add --transport http --client-id <id> --callback-port <port> whoisooo <APP_BASE_URL>/mcp
```

## Security and operations

Client secrets and private-key JWT authentication are not supported.

Users must be active and have no pending invitation. Password changes through `ChangePasswordCommandHandler` and `ResetPasswordCommandHandler` dispatch `UserPasswordChangedEvent`, which the listener handles. An admin setting a password in `UserCrudController::updateEntity()` calls `OAuthFacadeInterface::revokeAllGrantsForUser()` directly. All three paths revoke grants.

The consent and error pages send `Referrer-Policy: same-origin`, `Cache-Control: no-store` and CSP frame-protection headers. The consent POST is checked by same-origin CSRF validation. Do not change the policy to `no-referrer`: a plain-HTTP request on a non-localhost host where the browser omits `Sec-Fetch-Site` can then send `Origin: null`, and Symfony's stateless `SameOriginCsrfTokenManager` rejects the consent POST after the session has used origin validation, such as after form login. `same-origin` keeps `Origin` and `Referer` on same-origin requests and sends neither cross-origin. Browsers or extensions that send `Origin: null` and neither `Referer` nor `Sec-Fetch-Site` on the consent POST still get `400` after a form login.

| Limiter | Policy | Key |
|---|---|---|
| `oauth_authorize_decision` | 30 per 15 minutes | User ID |
| `oauth_token` | 60 per minute | Client IP |
| `oauth_revoke` | 60 per minute | Client IP |
| `oauth_client_metadata_fetch` | 10 per 10 minutes, on cache misses | User ID |

`POST /oauth/revoke` accepts either an access token or refresh token. If the token belongs to the supplied client, revocation deletes the entire grant, including the other token type and unused authorization codes for that user and client. The Connected apps page calls the grant-revocation path and gives the user the same result.

The `app:oauth:cleanup` task runs daily at 03:15. It removes expired or used codes, expired access tokens, refresh tokens one day after they expire, grants without live tokens and clients with no grant whose last consent is older than 24 hours. Removing a static client from configuration does not revoke existing grants. They remain usable until revoked or until their tokens are gone and normal cleanup removes the grant.

## Configuration and limits

`APP_BASE_URL` supplies the issuer and the canonical `/mcp` resource. It must be a valid hostname, IPv4 address or bracketed IPv6 address with no path, query, fragment, userinfo or password. In production it must use HTTPS. The PHP container needs direct outbound HTTPS for CIMD. There is no egress proxy support; installations that can reach the internet only through a proxy must use static clients. CIMD fetching is IPv4-only.

See the [MCP module README](../Mcp/README.md) for the resource endpoint and tools.
