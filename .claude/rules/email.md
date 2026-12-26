---
paths:
  - "app/src/Infrastructure/Email/**"
  - "app/tests/**/Email/**"
---

# Email rules

## Email Integration
- Async email delivery via Symfony Messenger (messages routed to `async` transport)
- Leave request notifications: pending approval, approved, rejected, withdrawn
- User invitation emails with token-based activation links
- Respects user's `isEmailNotificationsEnabled` preference (except invitations)
- Facade dispatches messages; message handlers delegate to command handlers that build and send `TemplatedEmail`
- Templates use `@AppEmail` Twig namespace (`src/Infrastructure/Email/template/`)
- See [`Infrastructure/Email/README.md`](app/src/Infrastructure/Email/README.md) for architecture diagrams and full details

Environment variables required:
```
MAILER_DSN=
EMAIL_FROM_ADDRESS=
EMAIL_FROM_NAME=
APP_BASE_URL=          # public base URL, e.g. https://leave.example.com (no trailing slash). Links built in a worker have no request context and use this. Security-sensitive links (password reset) are built from it, even inside an HTTP request, so a forged Host header cannot change them — except in prod when APP_BASE_URL is unset/localhost/unparsable, where the link falls back to the request host and SendPasswordResetEmailCommandHandler logs a `[EMAIL][PASSWORD-RESET]` error. BaseUrlConfigurationSubscriber also logs an error on every console command if prod still points at localhost.
TRUSTED_HOSTS=         # optional regex of allowed Host headers, e.g. '^leave\.example\.com$'. Empty (default) allows any host.
```
