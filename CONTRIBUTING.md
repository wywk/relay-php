# Contributing to Relay

Thanks for considering a contribution! This document covers the basics.
语言不限 — 中文 issue / PR 完全可以，回复语言跟随提问者。

## Development setup

Requirements: PHP 7.4+ (any of 7.4 / 8.0 / 8.1 / 8.2 / 8.3), composer.

```bash
git clone git@github.com:wywk/relay-php.git
cd relay-php
composer install
composer test
```

Tests run locally without any network access — providers are mocked with
Guzzle's `MockHandler`.

## PHP version compatibility rules

This library supports **PHP 7.4+**, which constrains the syntax you may use
in `src/`:

- No promoted constructor properties, `readonly`, named arguments,
  nullsafe operator (`?->`), `match`, enums, or trailing commas in function
  declarations
- No `str_starts_with` / `str_contains` (use `strpos`)
- Typed properties are fine (7.4 supports them)

The CI matrix (7.4 / 8.0 / 8.1 / 8.2 / 8.3) will catch violations, but it
saves everyone time if you run `php -l` under 7.4 before pushing.

## Pull requests

1. Fork, create a branch, keep changes focused — one feature or fix per PR.
2. Add or update tests for any behavior change. Aim to cover both success
   and failure paths (retry / fallback semantics matter here).
3. Update `CHANGELOG.md` under an "Unreleased" section if your change is
   user-visible.
4. Update both `README.md` (English) and `README.zh-CN.md` (中文) when the
   public API or usage changes.
5. Make sure CI is green.

## API stability

We are at v1.0.0: the public API follows SemVer and breaking changes are only
allowed in a 2.0 release. If your PR changes a public signature, it will very
likely be declined — propose it in an issue first.

## Scope boundary

Relay does request orchestration only: retries, fallback, circuit breaking,
streaming, structured output, protocol adaptation. Features like billing,
quotas, audit logs or proxy caching are out of scope by design.

## Reporting a bug

Open an issue with the bug report template. Include: PHP version, provider(s)
involved, a minimal repro (code or test), and the relevant log events.
