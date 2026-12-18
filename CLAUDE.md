# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

This is "Who's Out of Office" - an online staff leave planner built with **Symfony 8.1** and **PHP 8.5**. The application manages employee leave requests, public holidays, team calendars, and integrates with Slack for notifications. It follows a modular architecture with clean separation of concerns using Facades, DTOs, and Command/Query patterns.

### Application Structure

- **Application code location**: All source code lives in the `/app` directory
- **Application URL prefix**: The application is accessible via `/app` URLs (e.g., `http://localhost/app`)
- **EasyAdmin Bundle 5**: The application uses **EasyAdmin Bundle 5** as its primary UI framework
  - EasyAdmin is used throughout the entire application (not just for admin areas)
  - It provides easier rendering, CRUD operations, and reusable components
  - Main dashboard route: `/app/dashboard`

## Development Environment

### Docker Setup

The project runs in Docker with five services:
- **nginx** (port 80): Web server
- **php**: PHP-FPM with Xdebug support
- **worker**: Consumes `scheduler_default`, `scheduler_weekly_digest` and `async` in one process — required for emails and scheduled jobs; never run a second copy
- **db**: MySQL 8.4 (port 3306)
- **mailer**: MailPit (port 8025 web UI) — catches all outgoing emails in development

The `docker/` directory is mounted read-only at `/var/docker` in the development `php` container for `UploadLimitsTest`. After pulling the compose change that adds this mount, recreate `php` with `docker compose up -d php` (this drops the development database) or `just test` fails.

The `php` image includes the `exif` extension and GD with WebP support. After pulling this change, rebuild and recreate both services with `docker compose up -d --build php worker`; recreating `php` drops the development database. Without the rebuild, the `php` container fails to start because `docker/php/bin/dev-start-fpm` runs `composer install`, and `app/composer.json` requires `ext-exif`.

Start services:
```bash
docker-compose up -d
```

Access the PHP container to run commands:
```bash
docker exec -it app_ooo_php bash
```

Production deployments use `docker-compose.prod.yml` (see [`docs/production-deployment.md`](docs/production-deployment.md)) — it builds the `prod`
image target and runs the same worker. The default `docker-compose.yml` is
development-only: its entrypoint drops and recreates the database on every start, and refuses to start unless `APP_ENV` resolves to `dev` or `test` (`docker/php/bin/assert-dev-env`).

### Database Credentials

- Database: `ooo_db`
- User: `mysql`
- Password: `mysql`

Default admin account (development only):
- Email: `admin@whoisooo.app`
- Password: `123` (default for all users in local env)

## Common Commands

### Running commands with `just` (IMPORTANT)

The project uses a `justfile` in `app/` with predefined commands. The justfile auto-detects whether it's running inside or outside the container and prefixes commands with `docker exec` accordingly. **When running commands from outside the container (e.g. from Claude Code), always use `docker exec` with `just` commands — never use `-it` flag (non-interactive context) and never run raw `php vendor/bin/pest`, `bash -c` wrappers, or `composer` commands directly.** Note: pest output may be silently swallowed when run via `docker exec`; the exit code (0 = pass, non-0 = fail) is the reliable signal. For Panther tests where you need to see the result details, redirect output to a file inside the container and read it back:

```bash
docker exec app_ooo_php bash -c "php vendor/bin/pest tests/Functional/Path/To/Test.php --no-coverage --log-junit /tmp/result.xml 2>&1; cat /tmp/result.xml"
```

```bash
# Run full test suite (CS, PHPStan, Architecture, Unit, schema check, Functional)
docker exec app_ooo_php just test

# Build test DB from migrations and validate against the mapping
docker exec app_ooo_php just schema-check

# Run only unit tests
docker exec app_ooo_php just test-unit

# Run only functional tests
docker exec app_ooo_php just test-functional

# Run tests matching a filter name
docker exec app_ooo_php just pest-filter "LeaveRequestVoter"

# Run a specific test file (NOTE: does NOT reset the test DB — run db-reset-test first for functional/Panther tests)
docker exec app_ooo_php just pest-file tests/Unit/Path/To/YourTest.php

# Fix code style
docker exec app_ooo_php just cs

# Run PHPStan
docker exec app_ooo_php just stan

# Reset test database
docker exec app_ooo_php just db-reset-test
```

If `just schema-check` or `just test` fails, it leaves `ooo_db_test` migrated without
fixtures. Run `just db-reset-test` before using `pest-file`.

CI (`composer test-ci`) writes `app/tests/_output/junit.xml`. When the job fails, the workflow prints the failed tests and uploads `tests/_output/` as the `test-output` artifact. Pest itself prints no test lines, because `phpunit.dist.xml` sets `SHELL_VERBOSITY=-1`.

### Commands inside the container

If already inside the PHP container (`docker exec -it app_ooo_php bash`), run `just` commands directly or use `composer` commands:

```bash
# Run all tests
composer test

# Run unit tests with coverage (requires 90% minimum)
composer test:phpunit:u

# Run functional tests (requires test DB)
# IMPORTANT: Always reset the test DB before running functional tests standalone!
# Use `composer reset-test-db` first, or use `composer test` which does it automatically.
composer reset-test-db && composer test:phpunit:f

# Run architecture tests (module isolation, naming conventions, layer deps)
composer test:arch

# Run code style check / fix
composer test:cs
composer test:cs:fix

# Run PHPStan (Level 8)
composer test:stan

# Run CI test suite
composer test-ci
```

### Database Management

```bash
# Reset test database
composer reset-test-db

# Run migrations
php bin/console doctrine:migrations:migrate

# Update schema (development)
php bin/console doctrine:schema:update --force

# Load fixtures
php bin/console doctrine:fixtures:load
```

### Public Holidays

Import public holidays for a country and the current or the next year:
```bash
php bin/console app:holiday:import NG Nigeria <year>
```
Here, `<year>` is the current or the next year.

### Slack Integration

Run weekly digest (typically scheduled for Mondays at 8am):
```bash
php bin/console slack:weekly_digest
```

**Weekly digest scheduling:** day, time, and timezone are configurable in
`App Settings → Weekly Digest Schedule` (`slack.weekly_digest_day` / `_time` / `_timezone`)
and run by `App\\Infrastructure\\Slack\\Schedule\\WeeklyDigestScheduleProvider`
(`#[AsSchedule('weekly_digest')]`) using `DynamicWeeklyDigestTrigger`. Symfony's scheduler
caches the next run date, so `WeeklyDigestScheduleReloadListener` re-reads the digest settings
after every worker loop (`WorkerRunningEvent`) and, when they changed, rebuilds the schedule in
the running worker. The trigger never returns a date before the last time the worker read the old
settings (or now, after a read failure), so a change never sends a catch-up digest for slots before
that. A new slot that already passed this week waits until next week. Settings are
written atomically (temp file and rename) because the worker reads the same file. The settings
directory must be writable by the PHP user; a single-file bind mount of `APP_SETTINGS_FILE` is
not supported. The schedule still fires when `SLACK_ENABLED=false`, but the digest sends nothing;
its day, time and timezone fields are hidden in App Settings. Production must run:

```bash
php bin/console messenger:consume scheduler_default scheduler_weekly_digest async
```

### Asset Management

The project uses **Symfony AssetMapper** and **Symfony UX** for frontend assets.

```bash
# Compile assets for production
php bin/console asset-map:compile

# Install importmap packages
php bin/console importmap:install
```

**Important**: Assets live in `assets/` and `importmap.php`. Never edit files in `public/assets/` - they are auto-generated.

## Architecture

### Directory Structure

```
app/src/
├── DataFixtures/          # Doctrine fixtures for development/testing
├── Infrastructure/        # External integrations and persistence
│   ├── DataNager/        # Public holiday API integration
│   ├── Doctrine/         # Entities, Repositories, XML Mappings
│   ├── Email/            # Email notifications (async via Messenger)
│   ├── Ical/             # iCalendar export functionality
│   ├── OAuth/            # CIMD fetching and public client-network policy
│   ├── Slack/            # Slack notification and webhook handling
│   └── Traits/           # Reusable traits (e.g., TimestampableTrait)
├── Module/               # Business logic organized by domain
│   ├── Admin/           # Admin panel (EasyAdmin controllers, forms, templates)
│   ├── Holiday/         # Public holiday management
│   ├── LeaveRequest/    # Leave request business logic
│   ├── Mcp/             # MCP endpoint, tools, and bearer authentication
│   ├── OAuth/           # OAuth authorization server and consent flow
│   ├── Settings/        # Application settings management
│   └── User/            # User management and profiles
└── Shared/              # Cross-cutting concerns
    ├── DTO/             # Data Transfer Objects
    ├── Enum/            # Enums (LeaveRequestStatusEnum, RoleEnum)
    ├── Facade/          # Facade interfaces for modules
    ├── Handler/         # Command/Query objects (e.g., SaveLeaveRequestCommand)
    └── Service/         # Shared services (RoleTranslator, etc.)
```

### Key Architectural Patterns

#### 1. Facade Pattern

Each module exposes a `Facade` that provides a high-level API. Facades implement interfaces defined in `Shared/Facade/`:

- `LeaveRequestFacade` → `LeaveRequestFacadeInterface`
- `UserFacade` → `UserFacadeInterface`
- `HolidayFacade` → `HolidayFacadeInterface`
- `SettingsFacade` → `SettingsFacadeInterface`
- `SlackFacade` → `SlackFacadeInterface`
- `EmailFacade` → `EmailFacadeInterface`
- `DateNagerFacade` → `DateNagerInterface`

Controllers and services interact with modules exclusively through these facades.

#### 2. Command/Query Separation

Business logic is organized using Command and Query handlers in each module's `UseCase/` directory:

- **Commands**: Modify state (e.g., `SaveLeaveRequestCommandHandler`, `UpdateLeaveRequestCommandHandler`)
- **Queries**: Read state (e.g., `GetLeaveRequestsForUserQueryHandler`, `CalculateWorkDaysQueryHandler`)

**Adding a new feature — full wiring flow:**

1. **Repository layer** — Add method to `UserRepositoryInterface` + implement in `UserRepository`
2. **Handler** — Create `UseCase/Command/` or `UseCase/Query/` handler that injects the repository interface
3. **Facade interface** — Add method to `Shared/Facade/[Module]FacadeInterface`
4. **Facade implementation** — Inject handler in constructor, delegate to `$this->handler->handle()`
5. **Consumer** — Controller, console command, or event listener calls the facade method

```
Controller/Command → FacadeInterface → Facade → Handler → RepositoryInterface → Repository
```

All dependencies are injected via constructor and autowired. Facades are the **only** entry point into a module from outside.

#### 3. Data Transfer Objects (DTOs)

All data passed between layers uses DTOs and command/query objects:

- **DTOs** in `Shared/DTO/`: `LeaveRequestDTO`, `UserDTO`, `PublicHolidayDTO`
- **Command/Query objects** in `Shared/Handler/`: `SaveLeaveRequestCommand`, `CalculateWorkdaysQuery`

#### 4. Doctrine with XML Mapping

Entities are in `Infrastructure/Doctrine/Entity/` and mapped using XML files in `Infrastructure/Doctrine/Mapping/`. This keeps entities as pure data objects without annotations. New entities should use `TimestampableTrait` to automatically track `createdAt`/`updatedAt` fields (with corresponding lifecycle callbacks in the XML mapping).

#### 5. Event-Driven Architecture

The application uses Symfony events for cross-cutting concerns:

- `LeaveRequestListener` (Slack notifications when leave requests change)
- Event subscribers in `Module/Admin/EventSubscriber/`

### Module Responsibilities

#### Admin Module
- EasyAdmin-based admin panel
- Dashboard with team overview, birthdays, pending requests
- CRUD controllers for Users, Leave Requests, Leave Types
- User profile settings and calendar views
- See [`Module/Admin/README.md`](app/src/Module/Admin/README.md) for controllers, DTOs, forms, event subscribers, and architecture details

#### LeaveRequest Module
- Core leave request business logic
- Workday calculation (excluding weekends and public holidays)
- Leave request status management (Pending, Approved, Rejected)
- Integration with public holiday calendars

#### User Module
- User management and authentication
- Team member relationships
- User invitation system
- Profile customization (working days, birthday, Slack integration)
- The profile photo limit lives in `UserProfileDTO::PROFILE_IMAGE_MAX_SIZE_MB` and must change together with `php.prod.ini`, `php.local.ini`, `user.profile_image.too_large`, `user.profile_image.request_too_large`, `docker/nginx/tmpl.nginx.conf` and `docs/production-deployment.md`.
- Photo uploads go through `UserFacadeInterface::storeProfileImage()` on both the profile page and admin user form; they are resized to at most 512 px on the longest edge and re-encoded without EXIF. Existing photos are untouched.
- `UserProfileDTO::PROFILE_IMAGE_MAX_PIXELS` must change together with `memory_limit` in `php.prod.ini`, the `user.profile_image.too_many_pixels` message and `docs/production-deployment.md`. `UploadLimitsTest` checks that production `memory_limit` is at least 8 bytes per allowed pixel (`2 × 4 × PROFILE_IMAGE_MAX_PIXELS`), and `ImageProcessingExtensionsTest` checks the `exif` extension and GD JPEG/PNG/WebP support.
- **Balance ledger**: every change to `user.currentLeaveBalance` goes through
  `UserFacadeInterface::recordBalanceChange(RecordBalanceChangeCommand)`, which takes a
  pessimistic write lock, resolves the user's open `leave_period`, writes an append-only
  `balance_ledger_entry` and the new balance in one transaction. A source-scanning test
  (`tests/Architecture/BalanceFunnelTest.php`) fails the build if any other file assigns
  the field. Employee view: `/app/balance-history`. Admin: adjust and history actions on
  the user detail page. Entries are attributed to the period containing the **transaction
  date**, which deliberately differs from the dashboard used-days panel (attributed by
  absence start date) — both are labelled in the UI.

#### Settings Module
- YAML-based application settings (leave request rules, notification preferences)
- Type-safe access via `SettingsFacade` with enum keys and validated DTOs
- See [`Module/Settings/README.md`](app/src/Module/Settings/README.md) for available settings, adding new ones, and architecture details
- In `docker-compose.prod.yml` the file lives on the shared `settings` volume (`APP_SETTINGS_FILE=/var/www/settings/app_setting.yaml`, set in compose so it overrides `app/.env.local`), mounted by `php` and `worker` so UI changes reach scheduled jobs and survive rebuilds. `docker/php/bin/seed-app-settings` (run by `start-fpm` and `start-worker`) copies the image defaults onto an empty volume and chowns the file to `www-data`; it never overwrites an existing file

#### MCP and OAuth

- The OAuth server uses PKCE S256. Clients come from the static registry (`oauth.static_clients` in `config/packages/oauth.yaml`) or Client ID Metadata Documents; Dynamic Client Registration (DCR) is not supported.
- MCP tools take the user only from the bearer token.
- Leave writes go only through `LeaveRequestFacadeInterface::submit()` and `withdraw()`.
- Authorization codes, access tokens and refresh tokens are stored only as SHA-256 hashes.
- `APP_BASE_URL` is the OAuth issuer and the allowed MCP host.

See the [OAuth module README](app/src/Module/OAuth/README.md), [MCP module README](app/src/Module/Mcp/README.md) and [production deployment guide](docs/production-deployment.md#connecting-mcp-clients), including [static OAuth clients](docs/production-deployment.md#static-oauth-clients).

Environment variables required:
```
APP_BASE_URL=https://leave.example.com  # public URL; invalid in prod makes OAuth/MCP return 503
TRUSTED_PROXIES=                        # reverse proxy IPs/CIDRs
TRUSTED_HOSTS=                          # optional allowed Host-header regex
```

The reverse proxy must pass `Authorization`, the public `Host`, and `Origin` unchanged.

The OAuth namespace is configured as `@AppOAuth` and points to `src/Module/OAuth/template/`.

#### Holiday Module
- Public holiday calendar management
- Integration with Date Nager API for importing holidays
- Country-specific holiday calendars with regional subdivision support
- Holidays store `isGlobal` flag and `counties` (JSON array of subdivision codes like `DE-BY`)
- Users can set a `subdivisionCode` to filter holidays to their region
- Workday calculation, new-request date picker, weekly Slack digest and Slack holiday status apply `isGlobal` (national) holidays to every user on the calendar and regional holidays only when the user's `subdivisionCode` is in `counties`, so users without a region get national holidays only
- Calendar re-import (`SyncCalendarCommandHandler` + `HolidayImportReconciler`) updates holidays in place and keeps their ids, because `slack_holiday_status` references them
- Syncs and imports accept only `HolidayFacadeInterface::getSyncableYears()` (the current and next year). `SyncCalendarCommandHandler` throws `HolidaySyncYearNotAllowedException` for any other year, so the list page, the import page and `app:holiday:import` share the rule
- A sync of year N stores only the Nager entries dated in year N. Feeds can list an observed day off under the neighbouring year (for example, the US 2028 feed lists New Year's Day on 2027-12-31). `SyncCalendarCommandHandler` drops such entries and logs them at info (`[HOLIDAY][SYNC]`). That day is not stored (accepted limitation). This keeps repeat syncs free of duplicates and holiday ids stable, because each year's sync only touches rows dated in that year

#### Feed Module

The feed publisher at `whoisooo.app/api/feed.json` is a first-party source owned by the same team — treat the payload as trusted first-party content.

- Pulls a JSON Feed v1.1 (with `_content_type` extension) from `whoisooo.app/api/feed.json` every 6 hours via `app:feed:sync` cron (`AsCronTask('0 */6 * * *')`)
- Caches items in `feed_item` table; idempotent upserts keyed by `external_id`
- Topbar bell shows unread count per user; unread = items published after `user.feed_last_seen_at` (falls back to `user.created_at` for never-visited users)
- `/app/whats-new` page renders blog / changelog / announcements grouped, marks-as-read on visit
- Sidebar footer link to homepage uses UTM parameters (`utm_source=app&utm_medium=sidebar`)
- All in-app reach into the module goes through `FeedFacadeInterface`
- Custom (non-EasyAdmin CRUD) route `app_whats_new` is listed in `AdminContextForCustomRoutesSubscriber::CUSTOM_ROUTES` so the layout's EasyAdmin context loads correctly

Environment variables required:
```
WHOISOOO_HOMEPAGE_URL=https://whoisooo.app
WHOISOOO_FEED_URL=https://whoisooo.app/api/feed.json
WHOISOOO_FEED_TIMEOUT_SECONDS=5
```

Notes:
- `FeedClient` swallows transport / decode errors and returns `[]` so a remote outage does not page the cron command. Existing cached items continue to serve.
- `WHOISOOO_FEED_URL` MUST use the `https://` scheme **in `prod`** — `FeedClient` rejects non-`https` URLs only when `APP_ENV=prod` (so local/dev can point at an `http://` container on a shared Docker network). Redirects are refused in all envs (`max_redirects: 0`).
- `FeedExtension` (`feed_unread_count()` Twig function) memoizes the count per request.
- The custom Twig namespace `@AppFeed` is configured in `config/packages/twig.yaml` and points to `src/Module/Feed/template/`.
- The Twig global `whoisooo_homepage_url` is sourced from the `WHOISOOO_HOMEPAGE_URL` env var.

### Infrastructure Layer

#### Email Integration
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

#### Slack Integration
- **Enabled switch**: `SLACK_ENABLED` defaults to `true`. Missing, empty or whitespace-only values keep Slack on, as do `true`, `yes`, `on` (any case) and any non-zero number. Anything else, a typo included, turns it off. When off, the profile Slack row and modal, App Settings Slack and weekly digest cards, topbar status, dashboard Slack card and integrations Slack card are hidden. Profile birthday and work-anniversary help, and invitation birthday help, use dashboard wording instead. Facade sends, `slack:sync-statuses` and `slack:weekly_digest` do nothing, and clicks on old Slack messages get an empty response. Stored settings stay as they are. The admin-token store, revoke and presence check are not guarded.
- **Approval workflow**: Managers can approve/reject leave requests via Slack buttons
- **Weekly digest**: Scheduled summary of absences and birthdays
- **Status sync**: `slack:sync-statuses` (every 20 min) sets statuses for approved leave and public holidays; holiday statuses are tracked in `slack_holiday_status`; leave takes priority.
- **Private DMs**: User-specific notifications when requests are processed
- **Webhook endpoint**: `/api/slack/interactive-endpoint` handles button clicks
- **Verification**: Uses `SLACK_SIGNING_SECRET` to verify incoming requests; `RequestVerifier` rejects every request while it is empty

Environment variables required:
```
SLACK_DSN=
SLACK_SIGNING_SECRET=
SLACK_AR_APPROVE_CHANNEL_ID=
SLACK_AR_HR_DIGEST_CHANNEL_ID=
SLACK_ENABLED=true
```

Tests override environment values per case with `App\Tests\_fixtures\EnvOverride::run()`. `.env.test` sets `SLACK_DSN="null://null"`, so empty-DSN cases live in `EmptySlackDsnTest`. The integrations page checks only whether an admin token is stored (`SlackFacadeInterface::hasAdminToken()`), not its decrypted value.

#### iCal Export
- Leave requests can be exported as iCalendar feeds
- Secured with hash-based verification
- Accessible via `/api/calendar/{userId}/{hash}.ics`
- `SecretConfigurationSubscriber` logs a warning on every console command in prod when `ICAL_SECRET` is shorter than 32 characters. It never throws: rotating the secret invalidates every existing calendar subscription URL, so that is left to the operator. Note that prod monolog is `fingers_crossed` with `action_level: error` and no `passthru_level`, so this warning is buffered and surfaces only if an error occurs in the same process — deliberate, to avoid nagging existing installs.

#### Date Nager Integration
- External API for fetching public holidays by country
- Integrated through `DateNagerFacade` and `DateNagerClient`

#### Inactive User Blocking
- `UserChecker` (`Infrastructure/Security/UserChecker.php`) always rejects login for `isActive=false` users, and `InactiveUserSessionListener` logs out a session whose user became inactive
- `user.is_active` was added without a backfill, so pre-existing users may be `0` — run the audit query in `docs/production-deployment.md` ("Upgrading an existing install") before upgrading an existing install
- Never "fix" this with a data migration that sets `is_active = 1`: it would reactivate accounts deactivated on purpose

#### Login Throttling
- `main` enables `login_throttling` in `config/packages/security.yaml`: 5 failed or refused attempts per username and IP, and 25 per IP, in each 15-minute window
- Limiter state lives in `cache.rate_limiter`, the filesystem-backed `cache.app` pool shared by all PHP-FPM workers in the single PHP container. Only failed or refused attempts consume tokens; a successful password sign-in clears the username+IP bucket. Messages are in `translations/security.en.yaml`
- The 2FA check uses the same buckets. Five wrong codes also block the password step for that email and IP, count toward the per-IP limit, and a throttled 2FA check still displays "invalid code"
- `reset-test-db` clears the limiter pool before each test run. `just pest-file` and IDE test runs skip that reset, so repeated runs within 15 minutes can trip the limiter; run `just db-reset-test` first

#### Two-Factor Authentication (2FA)
- Built on `scheb/2fa-bundle` with TOTP + backup codes (user opt-in)
- TOTP secret stored **encrypted at rest** via `TotpSecretEncryptor` (libsodium AEAD — `sodium_crypto_secretbox`)
- `EncryptedTotpAuthenticator` decorates `scheb_two_factor.security.totp_authenticator` and decrypts the secret just-in-time; `User::__serialize()` leaves `plainPassword` and the decrypted TOTP secret out of the session payload, and `TwoFactorAuthenticationListener` clears the decrypted secret on 2FA success
- Backup codes: 8-char codes (31-char alphabet), hashed with Argon2id via `BackupCodeHasher` (`NativePasswordHasher`), verified with `password_verify`
- Firewall rule: `^/2fa` requires `IS_AUTHENTICATED_2FA_IN_PROGRESS`. `OAuthAwareTwoFactorSuccessHandler` replaces the `always_use_default_target_path` behavior so a login can return to OAuth consent. It is not an open redirect: an OAuth target must use the same scheme, host, and port, contain no userinfo, and use the exact `/oauth/authorize` path; the endpoint validates it again. Unsafe targets go to `/app/dashboard`.
- All privileged actions (setup, disable, regenerate codes) require password re-auth; disable additionally requires a valid TOTP code
- Rate limiting on setup/disable/login keyed by user id or identifier (see `config/packages/rate_limiter.yaml` and `TwoFactorRateLimitSubscriber`)
- CSRF token IDs added in `csrf.yaml`: `two_factor`, `regenerate_backup_codes`
- Controllers in `Module/Admin/Controller/TwoFactor*Controller.php`; crypto primitives in `Infrastructure/Security/`

Environment variables required:
```
TOTP_ENCRYPTION_KEY=    # 32-byte key, base64-encoded (`openssl rand -base64 32`); service refuses to boot if missing/invalid
```

## Testing Standards

- **PHPStan**: Level 8 enforcement
- **Code Coverage**: Minimum 90% for unit tests
- **Test Framework**: Pest (PHPUnit wrapper)
- **Fixtures**: Nelmio Alice for test data generation

Tests are organized in `tests/`:
```
tests/
├── Architecture/         # Pest arch tests (module isolation, naming, layer deps)
├── Functional/           # Functional tests (requires test DB + fixtures)
├── Unit/                 # Unit tests
│   ├── Infrastructure/
│   └── Module/
└── _fixtures/            # Test fixtures (DTOs, builders)
```

### Architecture Tests

Pest architecture tests in `tests/Architecture/` enforce critical boundaries:
- **Module isolation**: Modules cannot depend on each other directly (only via `Shared/Facade/` interfaces)
- **UseCase handlers** cannot use Symfony HttpFoundation or Doctrine entities directly
- **Shared layer** facades must be interfaces, enums must be pure
- **Facades must be final** and implement their interface
- **Naming conventions** (enforced, will fail CI if violated):
  - Classes in `Module/*/Controller/` must end with `Controller`
  - Classes in `Module/*/UseCase/Command/` must end with `CommandHandler`
  - Classes in `Module/*/UseCase/Query/` must end with `QueryHandler`
  - Classes in `Infrastructure/Doctrine/Repository/` must end with `Repository`
  - Classes in `Shared/DTO/` must end with `DTO`
- **`declare(strict_types=1)`** required in every PHP file

These tests run via `composer test:arch`. Violating these rules will fail CI.

## Code Quality

- **PHP-CS-Fixer**: Enforces consistent code style
  - **No spaces around `.` concatenation**: `$a.$b` not `$a . $b`
- **PHPStan**: Static analysis at level 8
- DTOs and DataFixtures are excluded from PHPStan checks (see `phpstan.neon`)
- All commands should run successfully before committing

### No `final` on Classes

Do **not** use `final` on project classes — mocking in tests is more important than sealing inheritance. Use interfaces where contract enforcement is needed instead.

**Exception: Facades MUST be `final`** — architecture tests enforce this via `->toBeFinal()` assertions. All module Facades (e.g., `LeaveRequestFacade`, `UserFacade`) and infrastructure Facades (e.g., `EmailFacade`, `SlackFacade`) must be declared `final`. These are not mocked directly; their interfaces are used instead.

### Constructor Parameter Order

Order constructor parameters: **mandatory before optional**, and within each group **primitives before objects**:

```php
public function __construct(
    public string $name,              // 1. mandatory primitives
    public int $count,
    public SomeService $service,      // 2. mandatory objects
    public string $label = '',        // 3. optional primitives
    public bool $active = false,
    public ?string $note = null,
    public ?\DateTimeImmutable $date = null,  // 4. optional objects
    public ?SomeEntity $entity = null,
)
```

### Service Extraction

- **Deduplicate cross-controller logic into a service** — when multiple controllers repeat the same multi-step operation, extract it into a dedicated service with a single-call API. Inject the service instead of duplicating dependencies (e.g., env vars, URL generators) across controllers.

### Environment Name Comparisons

Never compare `%kernel.environment%` against a raw string — use `App\Shared\Enum\AppEnvironmentEnum`:

```php
// Bad
if ('prod' !== $this->environment) {
    return;
}

// Good
if (AppEnvironmentEnum::PROD->value !== $this->environment) {
    return;
}
```

The injected `%kernel.environment%` parameter stays a `string`, so compare against `->value` rather than casting the property to the enum. Exception: `config/bundles.php` keeps its plain `'prod'` key — that map is Flex-managed and read by the kernel before the container boots.

### Logging Convention

Use `Psr\Log\LoggerInterface` in commands and handlers. Log messages use a `[MODULE][ACTION]` prefix:

```php
// info — normal operations: start, completion, counts
$this->logger->info('[LEAVE-REQUEST][AUTO]: Leave request auto approve run.');
$this->logger->info(sprintf('[LEAVE-REQUEST][AUTO]: Auto approve done. Approved %s requests.', count($items)));

// error — failures in catch blocks, with context array
$this->logger->error('Failed to set slack status', [
    'leave_request_id' => $leaveRequest->id->toString(),
    'exception' => $e->getMessage(),
]);
```

**Note**: Production monolog uses `fingers_crossed` with `action_level: error` — info logs are buffered and only flushed to stderr when an error occurs in the same process.

### Code Documentation Standards

- **No comments**: Code should be self-documenting through clear naming and structure
- Use descriptive variable names, method names, and class names that explain intent
- Prefer extracting complex logic into well-named private methods over adding comments
- Only use comments when absolutely necessary to explain "why" (not "what") in exceptional cases
- PHPDoc blocks are acceptable for type hints where PHP's type system is insufficient
- **Use sprintf for string formatting**: Prefer `sprintf()` over concatenation for better readability

### Translations

All user-facing strings **must** use Symfony translations — never hardcode text in templates or PHP code. Translation files are in `app/translations/`:
- `admin.en.yaml` — Admin panel labels, dashboard, settings
- `messages.en.yaml` — General application messages
- `users_messaging.en.yaml` — User notification messages

In Twig templates use the `|trans` filter with the appropriate domain:
```twig
{{ 'dashboard.section.title'|trans(domain: 'admin') }}
```
`tests/Architecture/TemplateTranslationTest.php` fails the build when a Twig template contains literal text or a literal `aria-label`, `title`, `alt` or `placeholder`; brand names and example placeholders are on its allowlist. It does not see literals inside Twig expressions (`{{ ... }}`), JS or PHP, so those still need review.

## Configuration

- **Services**: `app/config/services.yaml` - Uses autowiring by default
- **Doctrine**: XML mappings in `src/Infrastructure/Doctrine/Mapping/`
- **Environment**: `.env.local` for local overrides
- **Assets**: Configured via `importmap.php` and `config/packages/asset_mapper.yaml`

### PHP 8.5 Features

The project runs on PHP 8.5 — use modern syntax:
- **No parentheses around `new`**: `new DateTimeImmutable()->format('Y')` instead of `(new DateTimeImmutable())->format('Y')`
- Use all PHP 8.5 features where they improve readability

### Form Data Models (DTOs)

Symfony forms **must** use a DTO as `data_class` — never extract data manually via `$form->get('field')->getData()`. Instead:

1. Create a DTO in `Module/Admin/DTO/` with typed properties and validation constraints
2. Set `data_class` in the form's `configureOptions()`
3. Pass the DTO instance to `createForm()` and read properties directly after validation

```php
// DTO with validation
class ExampleDTO
{
    public function __construct(
        #[Assert\NotBlank]
        public string $name = '',
        #[Assert\Range(min: 1, max: 100)]
        public int $count = 0,
    ) {
    }
}

// Controller — read from DTO, not from form
$dto = new ExampleDTO();
$form = $this->createForm(ExampleFormType::class, $dto);
$form->handleRequest($request);

if ($form->isSubmitted() && $form->isValid()) {
    // $dto->name and $dto->count are populated and validated — use directly
    $this->facade->doSomething($dto->name, $dto->count);
}
```

**Key rules**:
- Validation constraints belong on the DTO, not in the form type
- DTO properties should be **non-nullable with defaults** (e.g., `string $name = ''`) — the form + `NotBlank` constraint handles validation, so no `\assert()` needed after `isValid()`
- **Never use `\assert()` for form-validated data** — Symfony's form validation guarantees correctness
- **All form fields must be mapped** — never use `'mapped' => false`. Add the property to the DTO instead (e.g., `?UploadedFile $profileImageFile = null`)
- **No magic strings** — when a string literal carries domain meaning (e.g., a flag value), extract it to a `public const` on the DTO. In Twig JS, reference it via `{{ constant('App\\Module\\Admin\\DTO\\ExampleDTO::CONST_NAME') }}` instead of duplicating the value

## Critical Patterns and Best Practices

### Testing with Dynamic Dates

**CRITICAL**: Never hardcode year values or date calculations in test assertions that will fail over time.

**Bad Practice:**
```php
// This will fail next year
->and($blocks[8]['text']['text'])->toContain('(10 years)')
```

**Good Practice:**
```php
// Calculate years dynamically
$workYears = new DateTimeImmutable()->diff($user3->contractStartedAt)->y;

// Use calculated value in assertions
->withArgs(function (ChatMessage $message) use ($workYears) {
    // ...
    ->and($blocks[8]['text']['text'])->toContain(sprintf('%s years', $workYears))
}
```

For relative dates in fixtures:
```php
// Guarantee a specific future date relative to "now"
'contractStartedAt' => new DateTimeImmutable('2015-04-22'), // Static date
// Better: Dynamic date that's always X days/years from now
'contractStartedAt' => (new DateTime('+5 days'))->modify('-5 years') // Always 5 years ago, anniversary in 5 days
```

### Recurring User Events Pattern (Birthdays, Work Anniversaries)

When implementing recurring user events (birthdays, work anniversaries, etc.), follow this consistent pattern:

**1. Repository Layer**: SQL with CASE statement to calculate next occurrence
```sql
CASE
    WHEN DATE_FORMAT(contract_started_at, '%m-%d') >= DATE_FORMAT(CURRENT_DATE(), '%m-%d')
        THEN STR_TO_DATE(CONCAT(YEAR(CURRENT_DATE()), '-', DATE_FORMAT(contract_started_at, '%m-%d')), '%Y-%m-%d')
    ELSE STR_TO_DATE(CONCAT(YEAR(CURRENT_DATE())+1, '-', DATE_FORMAT(contract_started_at, '%m-%d')), '%Y-%m-%d')
END BETWEEN :start AND :end
```

**2. Query Handlers**: Two handlers per feature
- `GetUsersWithIncoming[Event]QueryHandler` - Default 20-day range for dashboard
- `GetUsersWithIncoming[Event]ForDatesQueryHandler` - Custom date range for Slack digest

**3. Facade Methods**: Expose through UserFacade
```php
public function getUsersWithIncoming[Event](): array;
public function getUsersWithIncoming[Event]ForDates(\DateTimeImmutable $start, \DateTimeImmutable $end): array;
```

**4. Dashboard Integration**:
- Pass data from controller: `'users_with_[event]' => $this->userFacade->getUsersWithIncoming[Event]()`
- Create separate template partial: `_upcoming_[event].html.twig`
- Follow same structure as existing sections (panel, avatar, date display)

**5. Slack Integration**:
- Fetch data in `handle()`: `$users = $this->userFacade->getUsersWithIncoming[Event]ForDates($monday, $sunday)`
- Create `generate[Event]Section()` method returning Slack blocks
- Include in empty state condition check
- Add to blocks array in options

### Test Fixture Pattern (DTO Factories)

Unit tests use factory-style fixtures in `tests/_fixtures/` implementing `FixtureInterface`. Each fixture provides `create()` (returns a DTO with Faker defaults) and `definitions()` (returns the raw array). Override specific fields via `create(['field' => 'value'])`:

```php
// Create a UserDTO with all defaults
$user = UserDTOFixture::create();

// Override specific fields
$manager = UserDTOFixture::create(['roles' => [RoleEnum::Manager->value], 'firstName' => 'Jane']);
```

When adding a new DTO, create a corresponding fixture in `tests/_fixtures/Shared/DTO/`.

### Fixture Design for Functional Tests

**Principles**:
1. **Guarantee conditions**: Design fixtures to always meet test requirements
2. **Use relative dates**: Ensure fixtures remain valid over time
3. **Explicit data**: Make test data obvious and readable

**Example from `fixtures.yaml`**:
```yaml
user_1:
    contractStartedAt: '<(new \DateTimeImmutable((new DateTime("+5 days"))->modify("-5 years")->format("Y-m-d H:i:s")))>'
```
This guarantees user_1 always has a work anniversary exactly 5 days from "now", making tests predictable.

**Example from test fixtures**:
```php
// UserDTOFixture.php
'contractStartedAt' => \DateTimeImmutable::createFromMutable($faker->dateTimeThisDecade()),
'hasCelebrateWorkAnniversary' => $faker->boolean(),
```

### Slack Block Kit Structure

Slack notifications follow a consistent block structure:

```php
[
    // Header section
    ['type' => 'header', 'text' => ['type' => 'plain_text', 'text' => '✨ Weekly digest']],

    // Context section (metadata)
    ['type' => 'context', 'elements' => [...]],

    // Content sections (repeating pattern)
    ['type' => 'divider'],
    ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => '📆 | *Section Title*']],
    ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $contentText]],
]
```

**Key patterns**:
- Each major section starts with a divider
- Section headers use emoji + bold title with mrkdwn format
- User names are always bold: `*FirstName LastName*`
- Use bullet character `‣` for list items with indentation
- Calculate years/age dynamically: `$currentYear - $startYear`
- Handle singular/plural: `1 === $years ? 'year' : 'years'`

### Template Architecture

Templates use **custom rendering** (not Symfony's default `form(form)`) — each field is rendered individually with `form_row()`, `form_widget()`, `form_label()`, and `form_help()`.

**Twig namespaces** (configured in `config/packages/twig.yaml`):
- `@AppAdmin` → `src/Module/Admin/template/`
- `@AppUser` → `src/Module/User/template/`

**Template structure:**
```
Module/Admin/template/
├── layout.html.twig                    # Base layout, extends @EasyAdmin/layout.html.twig
├── dashboard.html.twig                 # Main dashboard, includes partials
├── dashboard/
│   ├── _employ_info.html.twig          # User info + balance sidebar
│   ├── _slack_integration_info.html.twig
│   ├── _my_team.html.twig             # Team avatars
│   ├── _upcoming_absences.html.twig
│   ├── _upcoming_birthdays.html.twig
│   ├── _upcoming_work_anniversaries.html.twig
│   └── component/_user_avatar.html.twig  # Reusable avatar macro
├── user/
│   └── profile_edit.html.twig          # User profile form (custom rendering)
├── settings/
│   └── edit.html.twig                  # App settings form
├── leave_request/
│   └── new.html.twig                   # New leave request page
├── component/
│   └── LeaveRequestForm.html.twig      # Symfony UX TwigComponent
└── calendar_view.html.twig
```

**Form rendering pattern** (used in `profile_edit.html.twig` and `settings/edit.html.twig`):
```twig
{# Text/date fields #}
<div class="field-text form-group">
    <div class="form-widget">
        {{ form_row(form.fieldName, {'attr': {'class': 'form-control'}}) }}
    </div>
</div>

{# Disabled/readonly date field with label + help #}
<div class="field-choice form-group">
    <div class="form-widget">
        {{ form_label(form.fieldName) }}
        {{ form_widget(form.fieldName, {'attr': {'class': 'form-control'}}) }}
    </div>
    <div class="form-text">{{ form_help(form.fieldName) }}</div>
</div>

{# Checkbox field #}
<div class="field-checkbox form-group">
    <div class="checkbox-large">
        {{ form_widget(form.fieldName) }}
        {{ form_label(form.fieldName) }}
    </div>
    <div class="form-text">{{ form_help(form.fieldName) }}</div>
</div>
```

**Reusable avatar macro** (`_user_avatar.html.twig`):
```twig
{% import "@AppAdmin/dashboard/component/_user_avatar.html.twig" as avatar %}
{{ avatar.userDtoAvatar(userDto) }}
```

### Dashboard Template Patterns

Dashboard sections follow consistent patterns:

```twig
<div class="panel panel-primary">
    <div class="panel-heading border-bottom mb-4 d-flex align-items-center pb-3">
        <div class="me-3">
            {# Bootstrap icon SVG #}
        </div>
        <h6 class="panel-title text-body-emphasis mb-0">
            {{ 'dashboard.[section].title'|trans(domain: 'admin') }}
        </h6>
    </div>
    <div class="panel-body card">
        <div class="card-body d-flex h-25">
            {% for userDto in users %}
                <div>
                    {{ avatar.userDtoAvatar(userDto) }}
                    <div class="w-100 pe-3 text-center text-secondary">
                        {{ userDto.[dateField]|date("m.d") }}
                        {# Additional info like years #}
                    </div>
                </div>
            {% endfor %}

            {% if users is empty %}
                <div class="alert alert-secondary w-100 text-center">
                    {{ 'dashboard.[section].no_upcoming'|trans(domain: 'admin') }}
                </div>
            {% endif %}
        </div>
    </div>
</div>
```

**Icons used**:
- Birthdays: `bi-cake2-fill`
- Work Anniversaries: `bi-trophy-fill`
- Leave Requests: `bi-calendar-event-fill`

### Scheduled Task Pattern

All scheduled commands use the same style: do **not** extend `Command`, use `__invoke()`, no `parent::__construct()`. The scheduling attribute varies:

- **AsCronTask**: Cron expression (e.g., `'0 0 * * *'`). Example: `WeeklyDigestCommand`, `AbsenceBalanceResetCommand`.
- **AsPeriodicTask**: Frequency string (e.g., `'1 minute'`). Example: `LeaveRequestAutoApproveCommand`.

```php
#[
    AsCommand(name: 'example:command', description: 'Example scheduled command'),
    AsCronTask(expression: '0 0 * * *'),
]
class ExampleCommand
{
    public function __construct(private readonly SomeFacadeInterface $facade)
    {
    }

    public function __invoke(): int
    {
        $this->facade->doSomething();

        return Command::SUCCESS;
    }
}
```

### Console Command Location Convention

Commands live within their domain module, not centralized:
- `Infrastructure/Slack/Command/` — Slack-related commands
- `Module/LeaveRequest/Command/` — Leave request commands
- `Module/User/Command/` — User commands

### UserRepository::update() Manual Mapping

When adding new fields to the User entity/DTO, you **must** also add explicit mapping in `UserRepository::update()`. It does not auto-map — each field is assigned individually from DTO to entity.

### UserDTO::fromArray() Null Safety

Raw SQL queries use `UserDTO::fromArray()`. When adding fields, handle cases where the column may not exist in older data or test fixtures that build arrays manually (use `isset()` check or provide defaults).

### Doctrine Migrations on Live Data (MySQL 8.4)

The app runs live with existing data, so migrations must be backfill-safe. Key rules when adding columns to non-empty tables:

- **`JSON NOT NULL` has no implicit default on MySQL** — `ALTER TABLE ... ADD col JSON NOT NULL` will fail with `ERROR 1364: Field doesn't have a default value`. Use the 3-step pattern:
  ```sql
  ALTER TABLE t ADD col JSON NULL;
  UPDATE t SET col = '[]' WHERE col IS NULL;
  ALTER TABLE t MODIFY col JSON NOT NULL;
  ```
- **Always add an explicit `DEFAULT`** on new `NOT NULL` columns (e.g. `TINYINT(1) NOT NULL DEFAULT 0`) rather than relying on MySQL's implicit defaults.
- **Nullable new columns** (`DEFAULT NULL`) are always safe.
- **New required env vars** introduced by a feature: document them in CLAUDE.md next to the feature, and ensure services fail loudly on missing config rather than silently using weak defaults.
- `composer test:schema` (`just schema-check`, part of `test` and `test-ci`) builds the test DB from migrations and runs `doctrine:schema:validate`. A mapping change without a matching migration, or a migration that differs from the mapping, fails CI.
- Hand-written migrations must not add `COMMENT '(DC2Type:…)'` (DBAL 4 writes none). Index names in a migration must match the mapping: name the index in the XML, or use the name Doctrine generates.

## Important Notes

- The project uses **Laravel Collections** (`illuminate/collections`) for data manipulation
- The application requires PHP 8.5+
- Always run commands from the `app/` directory
- Doctrine entities are in `Infrastructure/` layer, not `Module/`
- Use facades when accessing module functionality from controllers
- DTOs are the contract between layers - modify carefully
- Slack integration requires proper webhook setup in Slack App settings
