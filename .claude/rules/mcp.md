---
paths:
  - "app/src/Module/Mcp/**"
  - "app/tests/Unit/Module/Mcp/**"
  - "app/tests/Functional/Module/Mcp/**"
  - "app/translations/mcp.en.yaml"
  - "app/src/Infrastructure/Security/EventListener/McpAccessGateListener.php"
---

# MCP module rules

Full reference: `app/src/Module/Mcp/README.md`. OAuth side: `app/src/Module/OAuth/README.md`.

## Invariants

- The user comes only from the bearer token, through `McpPrincipalProvider`. Never read a user id, email or other user selector from tool input.
- Leave writes go only through `LeaveRequestFacadeInterface::submit()` and `withdraw()`. No tool approves or rejects a request. The commands pass `source: BalanceLedgerSourceEnum::Mcp`, and a tool never changes the balance any other way.
- Approved leave can be withdrawn only before its start date. The rule is `LeaveRequestWithdrawalPolicy` in the LeaveRequest module, applied inside `withdraw()`, so a tool never checks dates itself.
- The module reaches other modules only through `Shared/Facade/*Interface` (`OAuthFacadeInterface`, `LeaveRequestFacadeInterface`, `UserFacadeInterface`). `tests/Architecture/ModuleDependenciesTest.php` fails the build otherwise.
- Scope is checked twice: `McpScopeGuard` rejects `tools/call` with `403 insufficient_scope` before the server is built, and every tool calls `McpToolAccessPolicy::assertCanCall($principal, $this)` itself. Keep both.
- The server is stateless: `McpServerFactory` never calls `setSession()`, so there is no `Mcp-Session-Id`.
- MCP is off by default (`mcp.enabled`). A new public MCP or OAuth route must be added to `McpAccessGateListener::PROTECTED_ROUTES` and `PROTECTED_PATH_PATTERN`, and covered in `McpAccessToggleTest` with MCP off (expect `404`, also for a wrong method).

## Adding a tool

1. Add a class in `Module/Mcp/Tool/` that implements `McpToolInterface`. The `app.mcp_tool` tag is autoconfigured, so no `services.yaml` or route change.
2. Give it a public `__invoke()` whose parameter names match `inputSchema()`.
3. In `__invoke()`, get the principal and call `McpToolAccessPolicy::assertCanCall()` first. Then validate input and call the facade.
4. Throw `ToolCallException` with a translated `mcp` message for bad input. Wrap facade writes in `try`/`catch` and `throw $this->errorMapper->toToolCallException($exception);`. Map new domain exceptions in `McpToolErrorMapper`.
5. Put the title, description, input property descriptions and error messages in `app/translations/mcp.en.yaml`, and set complete annotations for the tool. No hardcoded text.
6. Parse dates with `McpDateParser` and format leave requests with `McpLeaveRequestPresenter`.
7. Add a unit test in `tests/Unit/Module/Mcp/Tool/` (copy `SubmitLeaveRequestToolTest`) and a functional case in `tests/Functional/Module/Mcp/McpToolsTest.php`. Every changed line must be covered, guards included.
8. Update the tools table in the module README.
