---
paths:
  - "app/src/Infrastructure/Security/**"
  - "app/src/Module/Admin/Controller/TwoFactor*"
  - "app/config/packages/security.yaml"
  - "app/config/packages/rate_limiter.yaml"
  - "app/config/packages/scheb_2fa.yaml"
---

# Two-factor rules

## Two-Factor Authentication (2FA)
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
