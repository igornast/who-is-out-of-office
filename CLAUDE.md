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

### Public Holidays

Import public holidays for a country and the current or the next year:
```bash
php bin/console app:holiday:import NG Nigeria <year>
```
Here, `<year>` is the current or the next year.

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

### Key Architectural Patterns

#### Command/Query Separation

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

#### Doctrine with XML Mapping

Entities are in `Infrastructure/Doctrine/Entity/` and mapped using XML files in `Infrastructure/Doctrine/Mapping/`. This keeps entities as pure data objects without annotations. New entities should use `TimestampableTrait` to automatically track `createdAt`/`updatedAt` fields (with corresponding lifecycle callbacks in the XML mapping).

### Module Responsibilities

#### Admin Module
- See [`Module/Admin/README.md`](app/src/Module/Admin/README.md) for controllers, DTOs, forms, event subscribers and architecture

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
- `slack.request_mode` (`SlackRequestModeEnum`) decides how new leave requests are posted to Slack: `interactive` with Approve and Reject buttons (the default, also for a missing or unknown value) or `informational` with a link to the request. The interactive endpoint works in both modes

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

### Infrastructure Layer

#### iCal Export
- Leave requests can be exported as iCalendar feeds
- Secured with hash-based verification
- Accessible via `/api/calendar/{userId}/{hash}.ics`
- `SecretConfigurationSubscriber` logs a warning on every console command in prod when `ICAL_SECRET` is shorter than 32 characters. It never throws: rotating the secret invalidates every existing calendar subscription URL, so that is left to the operator. Note that prod monolog is `fingers_crossed` with `action_level: error` and no `passthru_level`, so this warning is buffered and surfaces only if an error occurs in the same process — deliberate, to avoid nagging existing installs.
- The feed of an inactive user answers 403, the same as a wrong link. Deactivation leaves `icalHashSalt` alone, so the same URL works again after reactivation.

#### Inactive User Blocking
- `UserChecker` (`Infrastructure/Security/UserChecker.php`) always rejects login for `isActive=false` users, and `InactiveUserSessionListener` logs out a session whose user became inactive
- `user.is_active` was added without a backfill, so pre-existing users may be `0` — run the audit query in `docs/production-deployment.md` ("Upgrading an existing install") before upgrading an existing install
- Never "fix" this with a data migration that sets `is_active = 1`: it would reactivate accounts deactivated on purpose

#### Login Throttling
- `main` enables `login_throttling` in `config/packages/security.yaml`: 5 failed or refused attempts per username and IP, and 25 per IP, in each 15-minute window
- Limiter state lives in `cache.rate_limiter`, the filesystem-backed `cache.app` pool shared by all PHP-FPM workers in the single PHP container. Only failed or refused attempts consume tokens; a successful password sign-in clears the username+IP bucket. Messages are in `translations/security.en.yaml`
- 2FA codes are limited by the app's own `two_factor_login` limiter (`TwoFactorRateLimitSubscriber`): 5 codes per account in 15 minutes from any IP, reset only by a completed 2FA sign-in. `login_throttling` can refuse a code too, through a separate bucket per account and IP, which a password sign-in doesn't clear, and the shared per-IP limit; a refused code still displays "invalid code"
- `reset-test-db` clears the limiter pool before each test run. `just pest-file` and IDE test runs skip that reset, so repeated runs within 15 minutes can trip the limiter; run `just db-reset-test` first

#### Password Reset Limits
- `PasswordResetRequestController` consumes `password_reset_request_ip` (10 per hour) and then `password_reset_request_email` (3 per hour). Over the limit the answer is the same, but no token is created and no mail is sent
- The admin "Reset Password" action isn't limited, so keep the limiters out of `createPasswordResetToken()`

## Testing Standards

- **PHPStan**: Level 8 enforcement
- **Code Coverage**: Minimum 90% for unit tests
- **Test Framework**: Pest (PHPUnit wrapper)
- **Fixtures**: Nelmio Alice for test data generation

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
- `slack.en.yaml` — Slack messages

In Twig templates use the `|trans` filter with the appropriate domain:
```twig
{{ 'dashboard.section.title'|trans(domain: 'admin') }}
```
`tests/Architecture/TemplateTranslationTest.php` fails the build when a Twig template contains literal text or a literal `aria-label`, `title`, `alt` or `placeholder`; brand names and example placeholders are on its allowlist. It does not see literals inside Twig expressions (`{{ ... }}`), JS or PHP, so those still need review.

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

### Recurring User Events

Copy the birthday and work-anniversary implementation (search for `UsersWithIncoming`): a next-occurrence `CASE` query, a default-range handler and a `ForDates` handler, facade methods, a dashboard partial and a Slack digest section.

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

### Malformed IDs

`MalformedIdSubscriber` answers 400 when a route parameter named `id`, `entityId` or `userId` is not a UUID. Use one of these names for a new id parameter, or add the new name to `ID_PARAMETERS`. For an id from a request body, check `Uuid::isValid()` and throw `MalformedIdException`. Never catch `ValueNotConvertible`: a broken stored value throws it too and must stay a 500.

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

## Scoped rules

Feature guidance lives in `.claude/rules/` and loads when matching files are opened: `slack.md`, `templates.md`, `feed.md`, `holiday.md`, `email.md`, `two-factor.md`, `test-fixtures.md`, `mcp.md`. Read the matching file before you create new files in one of those areas.
