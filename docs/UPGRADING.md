# Upgrading

## Table of contents

- [Unreleased](#unreleased)
- [To 1.4.2](#to-142)
- [To 1.4.1](#to-141)
- [To 1.4.0](#to-140)
- [To 1.3.4](#to-134)
- [To 1.3.3](#to-133)
- [To 1.3.2](#to-132)
- [To 1.3.1](#to-131)
- [To 1.3.0](#to-130)
- [To 1.2.6](#to-126)
- [To 1.2.5](#to-125)
- [To 1.2.4](#to-124)
- [From 1.2.2 to 1.2.3](#from-122-to-123)
- [To 1.2.2](#to-122)
- [To 1.2.1](#to-121)
- [To 1.2.0](#to-120)
  - [Twig Extra Bundle (REQ-TWIG-004)](#twig-extra-bundle-req-twig-004)
  - [Twig-CS-Fixer (maintainers)](#twig-cs-fixer-maintainers)
- [To 1.1.3](#to-113)
  - [Breaking changes](#breaking-changes)
  - [Integrator notes](#integrator-notes)
  - [Contributors / demos](#contributors--demos)
- [To 1.1.2](#to-112)
  - [Breaking changes](#breaking-changes-1)
  - [Integrator notes](#integrator-notes-1)
  - [Contributors / demos](#contributors--demos-1)
- [To 1.1.1](#to-111)
  - [Breaking changes](#breaking-changes-2)
  - [Integrator notes](#integrator-notes-2)
  - [Contributors / demos](#contributors--demos-2)
- [To 1.1.0](#to-110)
  - [Breaking / migration](#breaking--migration)
  - [What is new](#what-is-new)
  - [After upgrading](#after-upgrading)
- [To 1.0.1](#to-101)
  - [Breaking changes](#breaking-changes-3)
  - [Integrator notes](#integrator-notes-3)
  - [Contributors](#contributors)
- [To 1.0.0 (initial release)](#to-100-initial-release)
  - [Requirements](#requirements)
  - [Enable and configure](#enable-and-configure)
  - [Integrator notes](#integrator-notes-4)
  - [Breaking changes](#breaking-changes-4)
  - [After upgrading](#after-upgrading-1)

## Unreleased

## To 1.4.2

From **1.4.1**:

```bash
composer update nowo-tech/fragment-kit-bundle
```

From **1.4.1**:

```bash
composer update nowo-tech/fragment-kit-bundle
```

**Without Sentry** there is nothing to do. **On sentry-symfony 5.x** read "Shorter addresses in Sentry" below; reporter
definitions of your application keep the hub they choose.

**On sentry-symfony 6.x** update as soon as possible: up to 1.4.1 the bundle reported nothing there, with no error. After
the update, clear the cache of every environment. Suppressed fragment failures arrive in Sentry again, so expect more events.
If you do not want them, set `nowo_fragment_kit.sentry.enabled: false`.

sentry-symfony 6 collects more data by default than 5.x (user info, headers, cookies, among others). This bundle does not
change that setting: read "data collection" in the official
[upgrade guide](https://github.com/getsentry/sentry-symfony/blob/master/UPGRADE-6.0.md) and choose
`sentry.options.data_collection` for your host application.

**Shorter addresses in Sentry** (5.x and 6.x): the extras `fragment.parent_uri` and `fragment.uri`, and the addresses inside
the exception messages of these reports, no longer have a query, credentials or a `#` part
([details](USAGE.md#addresses-in-the-reports)). Issue titles can change. Check what you configured with the old text:

- saved searches and alerts that look for a query parameter in these extras or in the message;
- fingerprint rules and inbound filters that match the message. Issues that such a rule groups can appear as new ones;
- `before_send` callbacks that read the query from these extras or from the message. Read it from the request instead.

**If the container build stops** with "Fragment failures would not reach Sentry", the installed SentryBundle has neither of
the two services this bundle knows. Install sentry-symfony 5.x or 6.x, select
[your own reporter](ARCHITECTURE.md#failure-reporter), or set `nowo_fragment_kit.sentry.enabled: false`.

If you call `new SentryFragmentFailureReporter(...)` or define it as a service, nothing changes: the `$hub` argument has the
same name and position and also accepts `Sentry\SentryBundle\Sentry`.
One rare exception on 5.x: when a compiler pass of your application with a priority lower than -64 registers that reporter with
autowiring and without `$hub`, set `$hub` in the pass; otherwise it receives none and reports nothing.

## To 1.4.1

From **1.4.0**:

```bash
composer update nowo-tech/fragment-kit-bundle
```

## To 1.4.0

From **1.3.4**:

```bash
composer update nowo-tech/fragment-kit-bundle
```

To the next minor (1.4.0): no code change and no action needed. The reporter SPI and the DDD host path are now documented in
[ARCHITECTURE.md](ARCHITECTURE.md). To replace the reporter, alias
`Nowo\FragmentKitBundle\Contract\FragmentFailureReporterInterface` to your service in `config/services.yaml`.

## To 1.3.4

From **1.3.3**:

```bash
composer update nowo-tech/fragment-kit-bundle
```

## To 1.3.3

From **1.3.2**:

```bash
composer update nowo-tech/fragment-kit-bundle
```

- No configuration change. A throwing failure reporter is now caught: the fallback renders and an `error` record is written on the `logger` service (class names, status code and controller; no message or URI). If you relied on a reporter exception to fail the page, throw from the fragment with `ignore_errors: false` instead.

## To 1.3.2

From **1.3.1**:

```bash
composer update nowo-tech/fragment-kit-bundle
```

## To 1.3.1

From **1.3.0** — CI covers PHP 8.5.

```bash
composer update nowo-tech/fragment-kit-bundle
```

- No application upgrade steps.

## To 1.3.0

From **1.2.6** — fragment controller exceptions handled and reported with the fragment's own context.

```bash
composer update nowo-tech/fragment-kit-bundle
```

- With `ignore_errors` true (or unset in prod, now defaulting to `!kernel.debug`), an exception in a fragment controller renders the fallback template and is reported (Sentry) instead of producing an empty string.
- Failure context: `route` is now null and `fragment_uri` / `controller` describe the fragment, not the parent page.
- Symfony's `kernel.exception` logging no longer fires for these inline fragment failures; reporting goes through the bundle's reporter.

## To 1.2.6

From **1.2.5** — dependency updates only.

```bash
composer update nowo-tech/fragment-kit-bundle
```

No breaking changes. **No application upgrade steps.**

## To 1.2.5

From **1.2.4** — REQ-CS-008 Igor FrankenPHP worker audit (igor-php require-dev, igor.json, make igor).

```bash
composer update nowo-tech/fragment-kit-bundle
php bin/console cache:clear
```

- No application upgrade steps for require-dev Igor tooling (REQ-CS-008). Consumers do not pull `igor-php/igor-php` transitively.

## To 1.2.4

From **1.2.3** — No application upgrade steps. Documentation and worker audit only.

```bash
composer update nowo-tech/fragment-kit-bundle
```

FrankenPHP worker (kernel reused / `FRANKENPHP_RESET_KERNEL` unset or `0`):

- No config changes; see [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md).
- Custom `FragmentFailureReporterInterface` implementations must remain stateless (or implement `ResetInterface`) and must not buffer contexts.

## From 1.2.2 to 1.2.3

From **1.2.2** — No application upgrade steps (QA/docs/deps).

```bash
composer update nowo-tech/fragment-kit-bundle
```

## To 1.2.2

From **1.2.1** — No application upgrade steps.

```bash
composer update nowo-tech/fragment-kit-bundle
```

## To 1.2.1

From **1.2.0** — No application upgrade steps. **Demos only:** Hot Reload Bundle `^1.4` (FrankenPHP Mercure/`hot_reload`, `dev`/`test`).

```bash
composer update nowo-tech/fragment-kit-bundle
```

## To 1.2.0

From **1.1.3** — Adds required Twig Extra (REQ-TWIG-004) and Twig-CS-Fixer. Register TwigExtraBundle if Flex did not.

```bash
composer update nowo-tech/fragment-kit-bundle
php bin/console cache:clear
```

### Twig Extra Bundle (REQ-TWIG-004)

Hosts that render this bundle's Twig templates must install:

```bash
composer require twig/extra-bundle twig/string-extra
```

and enable `Twig\Extra\TwigExtraBundle\TwigExtraBundle`. Flex recipes usually register it automatically.

### Twig-CS-Fixer (maintainers)

Package maintainers: `composer twig:lint` / `composer twig:fix` use `.twig-cs-fixer.php` over `src/` (and `templates/` when present).

## To 1.1.3

```bash
composer update nowo-tech/fragment-kit-bundle
```

Or require explicitly:

```bash
composer require nowo-tech/fragment-kit-bundle:^1.1.3
```

### Breaking changes

- Concrete classes under `src/` are now **`final`** (and `FragmentFailureContext` is **`final readonly`**). Extending them is no longer possible; compose via configuration and public interfaces instead.

### Integrator notes

- Configuration keys, Twig namespace, and public interfaces are unchanged since 1.1.2.
- REQ-SEC-004 Pass (good) / Low risk is recorded in `docs/SECURITY.md`.

### Contributors / demos

- Root and demo Makefiles prefer `docker compose` (V2) and tolerate missing monorepo `../.scripts` includes on standalone clones.

---

## To 1.1.2

```bash
composer update nowo-tech/fragment-kit-bundle
```

Or require explicitly:

```bash
composer require nowo-tech/fragment-kit-bundle:^1.1.2
```

### Breaking changes

None.

### Integrator notes

- **No application migration required.** Public API, Twig namespace (`@NowoFragmentKitBundle/...`), and `sentry.level` enum rules are unchanged since 1.1.1.
- Optional: override the default fallback via `templates/bundles/NowoFragmentKitBundle/fragment_failure.html.twig` (documented in USAGE).

### Contributors / demos

- Symfony 8 demo image is now FrankenPHP **PHP 8.5**; recreate with `make -C demo/symfony8 build && make -C demo/symfony8 up`.
- Prefer `FRANKENPHP_MODE=classic|worker` (default `worker`); recreate containers after changing `.env` (no image rebuild).
- `make release-check` now runs `check-open-prs` and `coverage-check`.

---

## To 1.1.1

```bash
composer update nowo-tech/fragment-kit-bundle
```

Or require explicitly:

```bash
composer require nowo-tech/fragment-kit-bundle:^1.1.1
```

### Breaking changes

None for valid configurations.

### Integrator notes

- **`sentry.level`** must be one of `debug`, `info`, `warning`, `error`, `fatal`. Invalid values now fail container compilation.
- Public API and Twig namespace (`@NowoFragmentKitBundle/...`) are unchanged since 1.1.0.

### Contributors / demos

- Demo stack now includes Twig Inspector; run `make -C demo/symfony8 up` (or `make demo-smoke`) after pulling.
- Prefer `make down-dev` / `make demo-smoke` as documented in the Makefile help.

---

## To 1.1.0

```bash
composer update nowo-tech/fragment-kit-bundle
```

Or require explicitly:

```bash
composer require nowo-tech/fragment-kit-bundle:^1.1
```

### Breaking / migration

- **Twig namespace** — Update fallback template references from `@NowoFragmentKit/...` to `@NowoFragmentKitBundle/...`.
- **Application overrides** — Move bundle template overrides to `templates/bundles/NowoFragmentKitBundle/...`.

If you still use the default template path from the Flex recipe / docs:

```yaml
nowo_fragment_kit:
  fallback:
    template: '@NowoFragmentKitBundle/fragment_failure.html.twig'
```

Custom app templates (e.g. `fragment/unavailable.html.twig`) need no change unless they referenced `@NowoFragmentKit/...`.

### What is new

- `TwigPathsPass` registers the `NowoFragmentKitBundle` Twig namespace and gives app overrides precedence via `prependPath`.

### After upgrading

Clear the Symfony cache and smoke-test pages that embed fragments with `ignore_errors: true`.

---

## To 1.0.1

```bash
composer update nowo-tech/fragment-kit-bundle
```

Or require explicitly:

```bash
composer require nowo-tech/fragment-kit-bundle:^1.0.1
```

### Breaking changes

None.

### Integrator notes

- **No application migration required.** Public API and `nowo_fragment_kit` configuration are unchanged since 1.0.0.
- This release hardens contributor/CI git hygiene (REQ-GIT-001) and documentation only.

### Contributors

- Re-run `make setup-hooks` on existing clones if needed.
- Prefer `make check-no-cursor-coauthor` / `make strip-cursor-coauthor-from-history` as documented in [GITHUB_CI.md](GITHUB_CI.md).

---

## To 1.0.0 (initial release)

This is the first stable release. Install or require the package:

```bash
composer require nowo-tech/fragment-kit-bundle:^1.0
```

### Requirements

- PHP `>= 8.2`, `< 8.6`
- Symfony `^7.4 || ^8.0` (CI covers 7.4, 8.0, 8.1)
- `symfony/twig-bundle`
- Framework fragments enabled (`framework.fragments`)

### Enable and configure

Symfony Flex registers the bundle and copies `config/packages/nowo_fragment_kit.yaml`. Manual setup:

```php
// config/bundles.php
Nowo\FragmentKitBundle\NowoFragmentKitBundle::class => ['all' => true],
```

```yaml
# config/packages/nowo_fragment_kit.yaml
nowo_fragment_kit:
  enabled: true
  fallback:
    template: '@NowoFragmentKit/fragment_failure.html.twig'
  sentry:
    enabled: true
    level: warning
```

> **Note:** From **1.1.0** the default Twig namespace is `@NowoFragmentKitBundle/...`. See [To 1.1.0](#to-110).

### Integrator notes

- Use `{{ render(controller(...), {ignore_errors: true}) }}` for fragments that must not break the parent page.
- Override `fallback.template` (or set `null`) if you want custom markup instead of the quiet default.
- Sentry reporting is optional; without `sentry/sentry-symfony` a no-op reporter is used.
- Set `nowo_fragment_kit.enabled: false` to restore stock Symfony fragment failure behavior.

### Breaking changes

None (initial release).

### After upgrading

```bash
make release-check
```

Or in a consuming app: clear cache and smoke-test pages that embed fragments with `ignore_errors: true`.
