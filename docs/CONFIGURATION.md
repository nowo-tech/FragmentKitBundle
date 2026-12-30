# Configuration

Root node: `nowo_fragment_kit`.

```yaml
nowo_fragment_kit:
  enabled: true
  fallback:
    template: '@NowoFragmentKitBundle/fragment_failure.html.twig'  # or null for empty string
  sentry:
    enabled: true
    level: warning   # debug|info|warning|error|fatal
```

## Table of contents

- [Options](#options)
- [Disable resilience](#disable-resilience)
- [Custom fallback](#custom-fallback)
- [Disable Sentry only](#disable-sentry-only)

## Options

| Key | Type | Default | Description |
|-----|------|---------|-------------|
| `enabled` | bool | `true` | When `false`, the `fragment.handler` decorator is not registered |
| `fallback.template` | string\|null | `@NowoFragmentKitBundle/fragment_failure.html.twig` | Twig template rendered on suppressed failure; `null` → empty string |
| `sentry.enabled` | bool | `true` | Report suppressed failures when `sentry/sentry-symfony` (5.x or 6.x) is installed |
| `sentry.level` | enum | `warning` | Sentry event level: `debug`, `info`, `warning`, `error`, `fatal` |

## Disable resilience

```yaml
nowo_fragment_kit:
  enabled: false
```

## Custom fallback

```yaml
nowo_fragment_kit:
  fallback:
    template: 'fragment/unavailable.html.twig'
```

To override the **default** bundle view while keeping the logical name `@NowoFragmentKitBundle/fragment_failure.html.twig`, place a file at:

```text
templates/bundles/NowoFragmentKitBundle/fragment_failure.html.twig
```

See [USAGE.md](USAGE.md#overriding-the-default-twig-template-req-twig-001).

## Disable Sentry only

```yaml
nowo_fragment_kit:
  sentry:
    enabled: false
```

When SentryBundle is not registered or `sentry.enabled` is false, a null reporter is used (no-op).

When SentryBundle is registered but its version is unknown to this bundle (neither `Sentry\State\HubInterface` nor
`Sentry\SentryBundle\Sentry` is a service), the container build stops instead of losing the reports silently. Setting
`sentry.enabled: false` or [your own reporter](ARCHITECTURE.md#failure-reporter) avoids the check. When `sentry.enabled` is an
environment variable (`%env(bool:…)%`), the check always applies, because its value is not known during the build.
