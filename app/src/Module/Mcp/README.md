# MCP module

The MCP module exposes the application's leave features as a Streamable HTTP resource at `/mcp`. A user can list their own leave requests, check their balance, list leave types, submit a request, or withdraw one. The user always comes from the OAuth bearer token, so no request parameter can select another user.

Write tools call `LeaveRequestFacadeInterface::submit()` and `withdraw()`, the same write paths used by the web application. A submitted request is always created with `pending` status. No MCP tool approves or rejects a request. For balance-affecting leave types, the days are deducted at submission through the balance ledger with `BalanceLedgerSourceEnum::Mcp`, whose value is `mcp`. The saved-request event notifies approvers by email and Slack through the same listeners as a web submission. A user can withdraw only their own request, while it is pending or, once approved, before its start date. Withdrawal restores the days when they were deducted and sends the withdrawal notification.

Submission applies the same rules as `checkSubmission()`. Date order and the server date window apply to every leave type. The window, defined by `Shared/Service/LeaveRequestSubmissionDateWindow`, runs from 1 January of the previous year through 31 December of the next year, based on the server clock. Notice, maximum days, workdays and balance checks apply only to balance-affecting types.

The OAuth server that issues the bearer token is documented in the [OAuth module README](../OAuth/README.md).

For connection steps, see [Connecting a client](../OAuth/README.md#connecting-a-client) in the OAuth README. Production enablement and static-client setup are covered in [Connecting MCP clients](../../../../docs/production-deployment.md#connecting-mcp-clients).

## Architecture

```
Mcp/
├── Controller/            # MCP and protected-resource metadata endpoints
├── DTO/                   # Authenticated MCP principal
├── Security/              # Bearer authentication, scope and role checks
├── Server/                # MCP SDK server and tool registration
├── Service/               # CORS, dates, presenters and error mapping
├── Tool/                  # Leave tools and their input schemas
└── README.md
```

The module uses `Shared/Facade/OAuthFacadeInterface.php` for server metadata and token validation, the leave and user facade interfaces for data, `Shared/Enum/OAuthScopeEnum.php`, `Shared/Enum/RoleEnum.php` and `Shared/Enum/LeaveRequestStatusEnum.php`, the shared leave-request commands, `Shared/Service/LeaveRequestSubmissionDateWindow.php`, and the shared leave submission, balance and withdrawal exceptions.

## Request lifecycle

1. `McpAccessGateListener` checks the `AppSettingsEnum::MCP_ENABLED` setting, `mcp.enabled`, before dispatch. It is off by default and managed by an administrator in App Settings. When MCP access is off, the MCP, OAuth and discovery routes return `404`, including converting `405 Method Not Allowed` into `404 Not Found` for those paths.
2. The `mcp` firewall runs `McpAccessTokenAuthenticator`. A request without a valid bearer token gets `401` before the controller, except that a bad `APP_BASE_URL` makes the authenticator challenge return `503`. `supports()` matches any `Bearer` header, including `OPTIONS`, so an `OPTIONS` request with an invalid bearer token also gets `401`. A real browser preflight has no `Authorization` header and reaches the public preflight branch.
3. `McpController` returns an unauthenticated `OPTIONS` preflight with `204`. For authenticated requests it calls `OAuthFacadeInterface::assertServerUsable()`; a bad `APP_BASE_URL` returns `503`.
4. The `mcp_request` limiter consumes a slot for the authenticated user. An over-limit request returns `429`.
5. `McpScopeGuard::check()` inspects `tools/call` and returns `403` with `insufficient_scope` before the MCP server is built when the bearer token lacks the tool scope.
6. `McpController` builds `StreamableHttpTransport` with the SDK's `DnsRebindingProtectionMiddleware([$metadata->host])` and `CorsMiddleware`, then `McpServerFactory::create()` registers the tagged tools and runs the request. The SDK middleware rejects an invalid host with `Forbidden: Invalid Host header.` and an invalid origin with `Forbidden: Invalid Origin header.`
7. Each tool gets the principal from `McpPrincipalProvider` and calls `McpToolAccessPolicy::assertCanCall($principal, $this)` before using a shared facade. The policy checks the required scope and role.

`McpPrincipalProvider` exposes the authenticated user, client, grant, scopes and roles as `McpPrincipalDTO`. The endpoint accepts `POST`, `GET`, `DELETE` and `OPTIONS`. The server runs without MCP sessions because `McpServerFactory` does not call the SDK Builder's `setSession()`, so there is no `Mcp-Session-Id`; `McpAuthenticationTest` tests this behavior. The exposed header list still includes `Mcp-Session-Id` for SDK and client compatibility.

## Tools

The server instructions explain the recommended sequence for checking leave, submitting or withdrawing a request, and the limitations on accessing only the signed-in user's leave.

| Tool name | Title | Scope | Annotations | Input | Returns | Facade method |
|---|---|---|---|---|---|---|
| `list_leave_requests` | List my leave requests | `leave:read` | `readOnlyHint: true`, `openWorldHint: false` | Optional `status` string array; values are the `LeaveRequestStatusEnum` values | `{leaveRequests: [...]}`; each item has `id`, `leaveType`, `status`, `startDate`, `endDate` and `workDays` | `LeaveRequestFacadeInterface::getLeaveRequestsForUser()` |
| `get_leave_balance` | Get my leave balance | `leave:read` | `readOnlyHint: true`, `openWorldHint: false` | None | `currentBalanceDays`, `annualAllowanceDays`, `balanceResetDate` | `UserFacadeInterface::getUser()` |
| `list_leave_types` | List leave types | `leave:read` | `readOnlyHint: true`, `openWorldHint: false` | None | `{leaveTypes: [...]}` with each type's `id`, `name` and `affectsBalance` | `LeaveRequestFacadeInterface::getAllLeaveTypes()` |
| `submit_leave_request` | Submit a leave request | `leave:write` | `readOnlyHint: false`, `destructiveHint: false`, `idempotentHint: false`, `openWorldHint: false` | Required `leaveTypeId`, `startDate`, `endDate`; dates are `YYYY-MM-DD` within the server date window | The presented leave request with `id`, `leaveType`, `status`, `startDate`, `endDate` and `workDays` | `LeaveRequestFacadeInterface::submit()` |
| `withdraw_leave_request` | Withdraw a leave request | `leave:write` | `readOnlyHint: false`, `destructiveHint: true`, `idempotentHint: true`, `openWorldHint: false` | Required `leaveRequestId` | The presented withdrawn leave request | `LeaveRequestFacadeInterface::withdraw()` |

`McpServerFactory` registers each service as `[$tool::class, '__invoke']`. `McpToolInterface` declares metadata methods but not `__invoke()`, so a tool needs a public `__invoke()` whose parameter names match the input schema. Dates are parsed by `McpDateParser` and leave responses are formatted by `McpLeaveRequestPresenter`.

## Errors and CORS

`McpToolErrorMapper` translates domain failures into tool-call errors. The mapper uses the `validators` domain for submission violations and insufficient balance, and the `mcp` domain for withdrawal errors. Unexpected exceptions are logged and rethrown.

| Error key | Domain | Raised by | When |
|---|---|---|---|
| `mcp.error.forbidden` | `mcp` | `McpToolAccessPolicy`, `GetLeaveBalanceTool` | The bearer token lacks the tool's scope or role, or the authenticated user no longer exists |
| `mcp.error.invalid_id` | `mcp` | Leave-request tools | An ID is not a valid UUID |
| `mcp.error.invalid_status` | `mcp` | `ListLeaveRequestsTool` | A status is not a `LeaveRequestStatusEnum` value |
| `mcp.error.invalid_date` | `mcp` | `SubmitLeaveRequestTool` | A date is malformed, impossible or outside the parser's bounds |
| `mcp.error.leave_request_not_found` | `mcp` | `McpToolErrorMapper` | A withdrawal target does not exist or is not owned by the caller |
| `mcp.error.not_withdrawable` | `mcp` | `McpToolErrorMapper` | A withdrawal target is not pending or approved |
| `mcp.error.already_started` | `mcp` | `McpToolErrorMapper` | A withdrawal target is approved and its start date is today or earlier |
| `mcp.error.status_changed` | `mcp` | `McpToolErrorMapper` | The withdrawal lost a concurrent status transition |
| Submission violation `messageKey()` | `validators` | `McpToolErrorMapper` | Submission fails a shared notice, date, workday or maximum-day rule |
| `leave_request.validation.insufficient_balance` | `validators` | `McpToolErrorMapper` | A balance-affecting submission exceeds the user's balance |

`McpDateParser::parse()` returns `null` for an invalid date. `SubmitLeaveRequestTool` raises `mcp.error.invalid_date` and supplies the bounds from `McpDateParser::bounds()`.

`McpCorsHeaders` sets `Vary: Origin` and conditionally adds `Access-Control-Allow-Origin` for the application's own origin. It exposes `WWW-Authenticate`, `Mcp-Session-Id`, `MCP-Protocol-Version` and `Retry-After`. The protected-resource response points clients to the OAuth authorization server and advertises `leave:read` and `leave:write`.

## Adding a tool

Use `SubmitLeaveRequestTool` as the template:

1. Add a class under `Module/Mcp/Tool` that implements `McpToolInterface` and has a public `__invoke()` method. Keep its parameter names aligned with the input schema passed to the SDK.
2. In `__invoke()`, get the principal and call `McpToolAccessPolicy::assertCanCall($principal, $this)` first. Then validate input and call only the facade methods allowed for the tool. Wrap a facade write in `try`/`catch` and `throw $this->errorMapper->toToolCallException($exception);` as `SubmitLeaveRequestTool` does. Do not select a user from tool input.
3. Implement the exact `McpToolInterface` methods: `name()`, `titleKey()`, `descriptionKey()`, `inputSchema()`, `annotations()`, `requiredScope()` and `requiredRole()`. Inject `McpPrincipalProvider`, `McpToolAccessPolicy` and the facade interface needed by the tool.
4. Put the title, description, input property descriptions and error messages in `app/translations/mcp.en.yaml`, and set complete annotations for the tool, matching `.claude/rules/mcp.md` step 5. Map new domain exceptions in `McpToolErrorMapper`.
5. `McpToolInterface` has `#[AutoconfigureTag('app.mcp_tool')]`, so implementing it adds the service tag automatically. No `services.yaml` change or route change is needed.
6. Add a unit test under `tests/Unit/Module/Mcp/Tool/`, copying the matching tool test such as `SubmitLeaveRequestToolTest`, and a functional case in `tests/Functional/Module/Mcp/McpToolsTest.php`.
