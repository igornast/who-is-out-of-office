---
paths:
  - "app/tests/**"
  - "app/src/DataFixtures/**"
---

# Test fixture rules

## Test Fixture Pattern (DTO Factories)

Unit tests use factory-style fixtures in `tests/_fixtures/` implementing `FixtureInterface`. Each fixture provides `create()` (returns a DTO with Faker defaults) and `definitions()` (returns the raw array). Override specific fields via `create(['field' => 'value'])`:

```php
// Create a UserDTO with all defaults
$user = UserDTOFixture::create();

// Override specific fields
$manager = UserDTOFixture::create(['roles' => [RoleEnum::Manager->value], 'firstName' => 'Jane']);
```

When adding a new DTO, create a corresponding fixture in `tests/_fixtures/Shared/DTO/`.

## Fixture Design for Functional Tests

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
