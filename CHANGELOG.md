# Changelog

All notable changes to this project are documented in this file. The format is
based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this
project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.0.4] - 2026-12-25

### Fixed
- When a request to the API fails or the reply is incomplete, nothing is saved
  and an error is shown. Before, the source text was saved as the translation,
  and an overwrite replaced existing translations with it.
- Text fields that are not translatable are left alone. Before, the translation
  replaced their original text.

## [1.0.3] - 2026-12-25

### Fixed
- The settings form can now be saved on sites whose default language is English.
  The settings had no language code, so Drupal refused to save them. Existing
  sites need to run the database updates.

## [1.0.2] - 2026-12-02

### Security
- Translating now follows the same access checks as core's translation pages,
  for content and for interface strings. Translations the user has no access to
  are skipped. See
  [SA-CONTRIB-2026-383](https://www.drupal.org/sa-contrib-2026-383).

## [1.0.1] - 2026-08-10

### Fixed
- Re-releases the reviewed code intended for 1.0.0. The 1.0.0 package was built
  from an early pre-release commit and did not include the changes listed under
  1.0.0 below; please install 1.0.1 or later.

### Changed
- Use the PHPUnit `#[Group]` attribute in tests, for Drupal 12 / PHPUnit 11
  compatibility.

## [1.0.0] - 2026-08-07

First stable release.

### Changed
- Now requires Drupal 11.1 or 12; hooks are implemented as OOP class methods
  (`#[Hook]`) with autowired services.
- The settings form uses `#config_target` for configuration values.

### Fixed
- API requests use an explicit, configurable timeout (default 120 seconds), so
  long responses inside the batch are no longer aborted at the 30 second default.
- The "Translate (AI)" link on the Translations tab is shown only to users with
  the "translate content with ai" permission, and the table varies by the
  `user.permissions` cache context so it is not shared across permission sets.

## [1.0.0-rc1] - 2026-07-30

First public release candidate.

### Added
- Translate content entities (recursing into referenced Paragraphs), taxonomy
  terms, and `{{ 'string'|t }}` interface strings via any OpenAI-compatible API.
- Human-translation protection: generated translations are fingerprinted, and a
  translation authored or edited by a person is never overwritten unless an
  explicit overwrite is chosen.
- Automatic target-language detection (every enabled language except the site
  default).
- Configurable prompt template with an `@language` token, and an optional
  per-language glossary of preferred terms.
- Optional, provider-agnostic model parameters (`reasoning_effort`, `verbosity`,
  `temperature`) sent only when set.
- Three UI entry points, all using the Batch API: a per-node "Translate with AI"
  box, a bulk "Run translations" admin page, and an "AI translation" column on
  each node's Translations tab.
- API token stored in State, with a `settings.php` override for production.
- Support for Drupal 11.1+ and Drupal 12 (hooks implemented as OOP class
  methods with autowired services).

[1.0.4]: https://github.com/zakariabdc/drupal_ai_content_translator/releases/tag/1.0.4
[1.0.3]: https://github.com/zakariabdc/drupal_ai_content_translator/releases/tag/1.0.3
[1.0.2]: https://github.com/zakariabdc/drupal_ai_content_translator/releases/tag/1.0.2
[1.0.1]: https://github.com/zakariabdc/ai_content_translator/releases/tag/1.0.1
[1.0.0]: https://github.com/zakariabdc/ai_content_translator/releases/tag/1.0.0
[1.0.0-rc1]: https://github.com/zakariabdc/ai_content_translator/releases/tag/1.0.0-rc1
