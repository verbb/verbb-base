# Changelog

## Unreleased

### Fixed
- Fix code that’s deprecated in PHP 8.3 and later.

## 3.2.1 - 2026-12-28

### Fixed
- Fix `verbb\base\helpers\Locale::switchAppLanguage()` formatting dates and numbers for whichever locale was used first in the request.

## 3.2.0 - 2026-12-23

### Added
- Add `verbb\base\helpers\Avatar` and the `verbbAvatar()` Twig function, which show a person in the control panel as their photo or initials, the same way as Plugin Kit's `pk-avatar`. Initials are filled for someone with a Craft account, in a colour picked by their user ID, and outlined for guests, including the inactive users Craft Commerce creates for guest customers.
- Add a `$key` argument to `verbb\base\api\Api::rateLimit()`, so a plugin can limit requests by who's signed in rather than by address, and members who share an address each have their own limit.

## 3.1.0 - 2026-12-19

### Added
- Add a shared design for the emails Verbb plugins send, with the site's name or logo, a white card and a black button. Emails only change once a plugin starts using it, through `verbb\base\services\Emails`.
- Add support for replacing the shared email design with your own template, at `templates/_verbb/email.twig` for every Verbb plugin that uses it, or `templates/_verbb/email/<plugin-handle>.twig` for one plugin. A template can also extend `verbb-base/_email/layout` to change only part of it.
- Add the `emailLogo` and `emailLogoWidth` settings to `config/verbb-base.php`, to show a logo in place of the site's name. `emailLogo` can be one image for every site, or an array of images by site handle.
- Add `verbb\base\helpers\Dates`, which formats control panel dates the way Craft does: `full()` for sidebars and titles, `list()` to match Craft's date columns, `elapsed()` for “4 days ago”, and `day()`. Each reads a database string as UTC and uses Craft's time zone, so a weekday is never named in UTC.
- Add the `verbbDate()` Twig function, which outputs a `<time>` element in one of those styles, with its ISO value and the full date as its title.
- Add Plugin Kit's date words, such as “Yesterday” and “{count} days ago”, to the shared `plugin-kit` translations. `Dates::elapsed()` uses them too, so a site translates them once.

## 3.0.25 - 2026-12-09

### Added
- Add signed public reads to the shared data API. A front end that renders on its own server can sign its public reads with the plugin's Member Token Key, as it signs member token requests, so every visitor's reads no longer count against that one server's per-address limit.

### Fixed
- Fixed a low-severity cache poisoning vulnerability.

## 3.0.24 - 2026-11-29

### Added
- Add the shared server half of a plugin's website data API under `verbb\base\api`, from Comments 4: `BaseApiController` for `<handle>/api/*` actions (public reads anyone can cache, viewer reads, signed-in requests, server-to-server requests and writes), `Api` for the API version and its headers, error codes and their JSON, per-address rate limits, `operationId` replay and signed cursors, and `SignIn`, `RequestProfile`, `AllowedOrigin` and `MemberTokens` for the sign-in tiers, guest session tokens and member tokens used by front ends on other sites.

## 3.0.23 - 2026-11-27

### Added
- Add `verbb\base\helpers\EnvironmentSettings`, which checks whether someone who isn’t an admin can save settings that refer to environment variables or change where a connection sends its credentials.

## 3.0.22 - 2026-11-17

### Added
- Add a shared `plugin-kit` translation category for Plugin Kit's built-in strings, such as the data table's “Clear search”, so a site translates them once in `translations/<language>/plugin-kit.php` for every Verbb plugin.
- Add `verbb\base\helpers\PluginKit::registerTranslations()`, which makes those translations available to Plugin Kit on control panel pages.

## 3.0.21 - 2026-11-01

### Fixed
- Fix `Locale::switchAppLanguage()` leaving the app locale switched after running its callback.

## 3.0.20 - 2026-10-05

### Fixed
- Fix the shared control-panel layout registering the deprecated asset bundle. ([#3](https://github.com/verbb/verbb-base/issues/3))

## 3.0.19 - 2026-10-02

### Changed
- Reorganise the control panel assets and Twig extension under the `web` namespace, and replace CodeKit with Vite for asset builds.

### Deprecated
- Deprecate the legacy `verbb\base\assetbundles\CpAsset` and `verbb\base\twigextensions\Extension` classes in favour of their new `web` namespace equivalents.

## 3.0.18 - 2026-09-27

### Fixed
- Bind shared settings saves to the controller’s plugin instead of a request-provided plugin handle.

## 3.0.17 - 2026-09-23

### Added
- Add `renderTokens()` for non-Twig token replacement using arrays and Yii `Arrayable` data.
- Add explicit `renderSandboxedString()`, `renderSandboxedObjectTemplate()` and `renderSandboxedTemplate()` methods using Base's always-on sandbox, with rendering errors passed to callers.
- Add separate default configuration accessors for the legacy and explicit sandbox APIs.
- Add reviewed Craft formatting filters and an opt-in helper for current site and user template variables.

### Changed
- Isolate the explicit sandbox from Craft globals and installed extensions, using explicit method and property permissions instead of broad class allowances.
- Restrict object-template variable aliases to permitted properties in the explicit sandbox.
- Allow selected element metadata, custom fields and relation reads in the explicit sandbox, with separate permission required for user profile fields.
- Add `sandboxedAutoescape` configuration and per-call `autoescape` overrides for the explicit renderer.
- Restrict collection access in sandboxed templates to permitted methods and existing offsets.
- Use fixed Craft forms macro dispatch for `proxyField()` and report unsupported field types.

### Fixed
- Fix a SQL injection vulnerability in sandboxed templates.
- Fix a Twig sandbox permission bypass.
- Fix `is defined` checks in sandboxed templates on earlier Craft 5/Twig versions.
- Resolve `{site.handle}`-style shorthand in sandboxed array-backed object templates.
- Reject raw SQL arguments to element query `count()` in the legacy sandbox renderer as well.
- Fix permitted object-template properties throwing sandbox errors when their getters return `null`.
- Fix partial plugin settings forms replacing settings omitted from the request, and require administrators to use the shared save action.

### Deprecated
- Deprecate `renderObjectTemplate()` and `renderString()` in favor of their explicitly sandboxed equivalents. The existing methods retain their configuration behavior and logged, empty-string failures.

## 3.0.16 - 2026-09-14

### Changed
- Allow safe model and element properties in sandboxed templates.
- Enforce Twig sandbox method/property allow-lists in SecurityPolicy.

## 3.0.15 - 2026-09-10

### Fixed
- Fix a Twig sandbox escape where Illuminate `Collection`/`Enumerable` methods such as `map`, `each`, and `filter` accepted PHP string callables (arbitrary function invocation).
- Remove `collect` from the default sandboxed Twig function allow-list, and stop allowing unrestricted methods on broad Illuminate `Enumerable` by class family.
- Keep `ElementCollection` allowed for legitimate `[0]` / `count` access, while denying callable-accepting collection methods (`map`, `each`, `filter`, `first`, …).
- Honour Craft’s `AllowableInSandbox` deny-by-default for Element objects instead of falling through to a blanket class-family method allow (still permitting `__toString` for printing elements).
- Deny Yii `Component` behaviour APIs (`attachBehavior`, etc.) on class-family-allowed objects.

## 3.0.14 - 2026-08-14

### Changed
- Twig sandbox now allows methods/properties on safe Craft value objects by class family (`ElementInterface`, `ElementQueryInterface`, `ElementCollection`, `DateTimeInterface`, Illuminate `Enumerable`), instead of requiring plugins to whitelist every method name.
- Added `allowedClasses` support to `SecurityPolicy` / `Templates` (merged with the defaults above).
- Honour Craft’s `#[AllowedInSandbox]` attributes when present.

### Fixed
- Fixed legitimate element-query usage in sandboxed templates (e.g. `{{ fieldHandle.one().title }}`) being blocked after the 3.0.10 allow-list enforcement.

## 3.0.13 - 2026-08-05

### Fixed
- Fixed object templates escaping HTML variables, outputting them as plain text. Craft 5.10.13 no longer normalises shorthand tags (`{someVar}`) with the `raw` filter, relying on the escaper strategy being disabled while rendering instead.
- Aligned `renderString()` with Craft’s default of not auto-escaping HTML (optional `$escapeHtml` flag to opt in).

## 3.0.12 - 2026-05-27

### Changed
- Respect Craft Monolog target config for Verbb plugin logs.

## 3.0.11 - 2026-05-19

### Changed
- Allow safe model and element properties in sandboxed templates.

## 3.0.10 - 2026-05-10

### Fixed
- Enforce Twig sandbox method/property allow-lists in SecurityPolicy.

## 3.0.9 - 2025-06-17

### Added
- Add `CachedElementQuery` class for some plugins and element query caching.

## 3.0.8 - 2025-04-16

### Added
- Add plugin settings and general layouts for easier consistency in plugins.

## 3.0.7 - 2025-04-11

### Fixed
- Fix an error on Craft 5.7+.

## 3.0.6 - 2025-04-03

### Fixed
- Fix an error when calling `self::$plugin` for modules or plugins that don’t define this property.

## 3.0.5 - 2024-11-13

### Fixed
- Fix an incompatibility with Craft 5.5.0+.

## 3.0.4 - 2024-09-14

### Added
- Add `proxyField` macro to simplify translating field instructions with variables.
- Add Locale-switching helper function to assist with rendering strings in a given language or locale.

## 3.0.3 - 2024-06-10

### Added
- Allow more Twig functions/filters.

## 3.0.2 - 2024-05-18

### Added
- Add support for [Closure](https://github.com/nystudio107/craft-closure) module and add `collect` to allowed Twig functions.

### Fixed
- Fix an error when parsing templates.

## 3.0.1 - 2024-05-18

### Added
- Add `GlobalsExtension` and `StringLoaderExtension` to template parser.

### Changed
- Loosen template security policy to allow methods and properties.

## 3.0.0 - 2024-05-11

### Added
- Add support for Craft and plugin Twig extensions in allowed Twig.
- Add `ArrayHelper::filterNullFalse()`.

### Changed
- Now requires PHP `8.2.0+`.
- Now requires Craft `5.0.0+`.

## 2.0.14 - 2026-09-10

### Fixed
- Fix a Twig sandbox escape where Illuminate `Collection`/`Enumerable` methods such as `map`, `each`, and `filter` accepted PHP string callables (arbitrary function invocation).
- Remove `collect` from the default sandboxed Twig function allow-list, and stop allowing unrestricted methods on broad Illuminate `Enumerable` by class family.
- Keep `ElementCollection` allowed for legitimate `[0]` / `count` access, while denying callable-accepting collection methods (`map`, `each`, `filter`, `first`, …).
- Honour Craft’s `AllowableInSandbox` deny-by-default for Element objects (when present) instead of falling through to a blanket class-family method allow (still permitting `__toString` for printing elements).
- Deny Yii `Component` behaviour APIs (`attachBehavior`, etc.) on class-family-allowed objects.

## 2.0.13 - 2026-08-14

### Changed
- Twig sandbox now allows methods/properties on safe Craft value objects by class family (`ElementInterface`, `ElementQueryInterface`, `ElementCollection` when available, `DateTimeInterface`, Illuminate `Enumerable`), instead of requiring plugins to whitelist every method name.
- Added `allowedClasses` support to `SecurityPolicy` / `Templates` (merged with the defaults above).
- Honour Craft’s `#[AllowedInSandbox]` attributes when present (Craft 4.17+).

### Fixed
- Fixed legitimate element-query usage in sandboxed templates (e.g. `{{ fieldHandle.one().title }}`) being blocked after the 2.0.11 allow-list enforcement.

## 2.0.12 - 2026-05-19

### Changed
- Allow safe model and element properties in sandboxed templates.

## 2.0.11 - 2026-05-10

### Fixed
- Enforce Twig sandbox method/property allow-lists in SecurityPolicy.

## 2.0.10 - 2024-11-13

### Fixed
- Fix an incompatibility with Craft 4.13.0+.

## 2.0.9 - 2024-09-14

### Added
- Add `proxyField` macro to simplify translating field instructions with variables.

## 2.0.8 - 2024-06-10

### Added
- Allow more Twig functions/filters.

## 2.0.7 - 2024-05-18

### Added
- Add support for [Closure](https://github.com/nystudio107/craft-closure) module and add `collect` to allowed Twig functions.

### Fixed
- Fix an error when parsing templates.

## 2.0.6 - 2024-05-18

### Added
- Add `GlobalsExtension` and `StringLoaderExtension` to template parser.

### Changed
- Loosen template security policy to allow methods and properties.

## 2.0.5 - 2024-03-14

### Added
- Add support for Craft and plugin Twig extensions in allowed Twig.

## 2.0.4 - 2024-03-03

### Added
- Add Templates service for easy cut-down, safe Twig string rendering.

## 2.0.3 - 2023-09-20

### Added
- Add ability to set Monolog target options.

## 2.0.2 - 2023-05-10

### Added
- Add `vuiGetValue()` as a Twig function for `ArrayHelper::getValue()`.

### Fixed
- Fix tabs support.

## 2.0.1 - 2022-09-30

### Fixed
- Fix an error by checking if a dispatcher actually exists before setting its targets. (thanks @boboldehampsink).

## 2.0.0 - 2022-05-05

### Changed
- Switch to Monolog for logging.
- Craft 4 upgrade.

### Fixed
- Fix credits css.

## 1.0.4 - 2021-11-03

### Fixed
- Fix sidebar tabs not working in some instances, and make fully accessible.

## 1.0.3 - 2021-03-18

### Fixed
- Fix file logging initializing too early before Craft has been bootstrapped.

## 1.0.2 - 2020-04-15

### Added
- Add file logging helper.

## 1.0.1 - 2020-01-25

### Changed
- Lower Craft requirement.

## 1.0.0 - 2020-01-12

### Changed
- Craft 3 upgrade.

## 0.1.0 - 2015-06-07

- Initial release.
