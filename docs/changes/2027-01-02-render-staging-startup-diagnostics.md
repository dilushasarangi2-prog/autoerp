# Render staging startup diagnostics

## Reason

The probe-only Render service exited during startup and its previous catch-all handler returned a generic unavailable response without enough detail to locate the failing check. Add safe diagnostic labels for startup checks while keeping all secret values and exception messages out of logs.

## Changes

- `docker/staging/Probe.php` labels environment, database-policy, and configuration checks with non-secret identifiers.
- `docker/staging/check.php` logs the failed check label, or exception type and SQLSTATE, only for CLI startup checks. HTTP responses remain generic.
- `docker/staging/Test.php` verifies that a diagnostic label is emitted without exposing a secret or changing the generic exception message.

## Verification

- `php -l` passed for all three changed PHP files.
- `git diff --check` passed.
- `php docker/staging/Test.php` passed with the blueprint, Laravel configuration, 12 negative controls, and safe diagnostic label checks.
- No database write, Render setting change, production change, or deployment was performed as part of these local checks.
