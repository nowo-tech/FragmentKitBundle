# Usage

## Table of contents

- [Basic usage](#basic-usage)
- [Fallback template variables](#fallback-template-variables)
  - [Example custom fallback](#example-custom-fallback)
- [Overriding the default Twig template (REQ-TWIG-001)](#overriding-the-default-twig-template-req-twig-001)
- [Sentry](#sentry)
  - [Addresses in the reports](#addresses-in-the-reports)
- [FrankenPHP worker](#frankenphp-worker)
- [Demo](#demo)

## Basic usage

Wrap embedded controllers with `ignore_errors: true`:

```twig
{{ render(controller('App\\Controller\\WidgetController::index'), {ignore_errors: true}) }}
```

If the sub-request throws **or** returns an HTTP error status (403, 404, 500, …), FragmentKit:

1. Reports the failure (optional Sentry)
2. Renders the configured fallback template (or empty string)
3. Lets the **parent response continue** with HTTP 200

Without this bundle, HTTP error statuses from fragments still surface as a parent 500 via `FragmentHandler::deliver()`, and controller exceptions are swallowed into an empty fragment without any fallback or report.

Notes:

- When `ignore_errors` is not set, it defaults to `!kernel.debug` (same as Symfony): errors are tolerated in prod and surface in dev.
- For the `inline` renderer the bundle renders the sub-request with `ignore_errors: false` and handles the failure itself, so an `alt` fallback (`{alt: controller(...)}`) is still tried first; FragmentKit only steps in when `alt` is missing or fails too. Exceptions are reported through the configured reporter (Sentry) rather than Symfony's `kernel.exception` logging.
- `esi` / `ssi` renderers keep receiving `ignore_errors` unchanged (it becomes `onerror="continue"` in the include tag).

## Fallback template variables

| Variable | Description |
|----------|-------------|
| `status_code` | HTTP status of the failed fragment (when known) |
| `fragment_uri` | URI passed to `render()`; for `controller(...)` the (unsigned) `/_fragment` URI, or `null` if it cannot be generated |
| `route` | Sub-request route name (`null`: the sub-request is gone when the failure is handled) |
| `parent_route` | Parent page route name |
| `parent_uri` | Parent page URI |
| `controller` | Controller of a `controller(...)` reference (`null` for plain URIs) |
| `exception` | Original exception |

### Example custom fallback

```twig
{# templates/fragment/unavailable.html.twig #}
<div class="alert alert-warning" role="alert">
  Fragment unavailable (HTTP {{ status_code|default('?') }}).
</div>
```

The default bundle template (`@NowoFragmentKitBundle/fragment_failure.html.twig`) renders an empty string so production pages stay quiet until you override it.

## Overriding the default Twig template (REQ-TWIG-001)

The bundle registers Twig namespace **`NowoFragmentKitBundle`** via `TwigPathsPass`. Application overrides take precedence:

1. Create `templates/bundles/NowoFragmentKitBundle/fragment_failure.html.twig` in your app (same relative path as under `src/Resources/views/`).
2. Keep using `@NowoFragmentKitBundle/fragment_failure.html.twig` as `nowo_fragment_kit.fallback.template`, **or** point `fallback.template` at your own app template (e.g. `fragment/unavailable.html.twig`).

Symfony will load the app file under `templates/bundles/NowoFragmentKitBundle/` before the bundle’s shipped view.

| `<subpath>` (under `src/Resources/views/`) | Purpose |
| ------------------------------------------ | ------- |
| `fragment_failure.html.twig` | Default fallback rendered when a fragment fails (empty output by default so production pages stay quiet). |

**Override vs upgrade (freeze rule).** An application file at the override path always wins and will not pick up vendor changes for that path until removed or merged. A full-file override is an escape hatch: that `<subpath>` stays frozen on every `composer update` while the rest of the bundle keeps upgrading.

Prefer the upgrade-safe path: point `nowo_fragment_kit.fallback.template` at your **own** application template (e.g. `fragment/unavailable.html.twig`, see [Fallback template variables](#fallback-template-variables)) instead of overriding the bundle file. Your template receives the same variables and the bundle default stays untouched.

**Recovering upstream after a freeze:** delete (or rename aside) the application override, clear the cache (`php bin/console cache:clear`), and re-apply only the customisation you still need. Diff your copy against the new vendor file under `vendor/nowo-tech/fragment-kit-bundle/src/Resources/views/` before re-copying.

## Sentry

Requires `sentry/sentry-symfony` 5.x or 6.x, with SentryBundle registered. Events are tagged with:

- `fragment.failure=true`
- `fragment.suppressed=true`
- `fragment.status_code` (HTTP status of the failure)

```bash
composer require sentry/sentry-symfony
```

### Addresses in the reports

The extras `fragment.parent_uri` and `fragment.uri` contain the address without query, credentials and `#` part. In exception
messages the bundle removes:

- the query of an address: up to the closing quote when the address is in quotes, or else up to the next space or quote.
  Without a scheme (`/orders?token=…`) only a `?` followed by a name and `=` counts as a query;
- the credentials of an address (`https://user:password@…`).

These forms are not recognised, so a secret in them stays:

- a secret inside a path (`/reset/TOKEN`) and an encoded address (`/x%3Ftoken=…`);
- a password with a raw `/`, `?` or `#` (`https://user:pa/ss@…`), which is not a valid address;
- without a scheme, a query whose first name has a character other than letters, digits and `_ . % [ ] & -`
  (`/x?a/b=1&token=…`);
- the rest of a query after a raw quote, unless a letter, a digit, `_`, `&` or `%` follows the quote (`?q="a"+b&token=…`);
- outside quotes, the rest of a query after a raw space;
- without a scheme, a `#` part (`/x#token=…`) and credentials after escaped slashes (`\/\/user:password@…`).

Other parts of the event come from the Sentry SDK, not from this bundle, and can
contain the full address: request data, breadcrumbs and stack trace arguments. Use the SDK options for them.

## FrankenPHP worker

This bundle is compatible with FrankenPHP **worker** when the Symfony kernel is **reused** between requests (`FRANKENPHP_RESET_KERNEL` unset or `0` — the Runtime default). Bundle services hold only injected collaborators / compiled configuration; they do not need `kernel.reset`. Custom `FragmentFailureReporterInterface` implementations (the reporter SPI, see [Architecture](ARCHITECTURE.md#failure-reporter)) must stay stateless (or implement `ResetInterface`) and must not buffer failure contexts.

See [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md).

## Demo

```bash
make -C demo/symfony8 up
```

Open `http://localhost:8050` — the home page embeds healthy, 403, and 404 fragments. Failed ones show the custom fallback while the parent stays OK.

See [DEMO-FRANKENPHP.md](DEMO-FRANKENPHP.md).
