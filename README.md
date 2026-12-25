# AI Content Translator

Translate Drupal content entities, taxonomy terms and interface (Twig) strings
into your site's languages using any **OpenAI-compatible** chat completions API —
while **always preserving human translations**.

It is deliberately small and self-hosted: point it at an endpoint (OpenAI, Azure
OpenAI, or a local server such as Ollama / LM Studio / vLLM), pick a model, write
a prompt, and translate from the UI.

## Features

- **Content, taxonomy and interface translation** — nodes (recursing into
  referenced Paragraphs), vocabularies, and `{{ 'string'|t }}` Twig strings.
- **Human translations are protected.** The module fingerprints translations it
  creates. If an editor changes one, it is treated as human-authored and is not
  changed by normal runs. An explicit bulk-form overwrite option is required to
  regenerate any existing translation.
- **Automatic target languages.** Every enabled language except the site
  default is a target — no per-site configuration.
- **Configurable prompt.** One prompt template with an `@language` token, plus
  an optional per-language glossary of preferred terms. Ships with a sensible
  generic default; tailor it to your domain and tone.
- **Provider-agnostic.** Optional `reasoning_effort` / `verbosity` (GPT-5
  family) and `temperature` are sent only when set, so the module works across
  models and OpenAI-compatible servers.
- **Three ways to run it from the UI:** a per-node "Translate with AI" box, a
  bulk admin page, and an "AI translation" column on each node's *Translations*
  tab. Long runs use the Batch API, so you get a progress bar.

## Requirements

- Drupal 11.1 or newer (including Drupal 12)
- Core modules: Language, Content Translation, Interface Translation (locale)
- An OpenAI-compatible chat completions endpoint and API token

## Installation

```bash
composer require drupal/ai_content_translator
drush en ai_content_translator
```

Or download the module into `web/modules/custom/ai_content_translator` and run
`drush en ai_content_translator`.

## Configuration

1. Grant permissions at **People → Permissions**: *Administer AI Content
   Translator* to roles that manage the connection, and *Translate content with
   AI* to roles that run translations.
2. Go to **Configuration → Regional and language → AI Content Translator**
   (`/admin/config/regional/ai-content-translator`) and set:
   - **API endpoint** — an OpenAI-compatible chat completions URL.
   - **Model** — e.g. `gpt-4o-mini`, `gpt-5-mini`, or the name your endpoint expects.
   - **API token** — stored in State, not exported with configuration. For
     production, set it in `settings.php` instead (it takes precedence):
     ```php
     $settings['ai_content_translator.api_token'] = getenv('AI_CONTENT_TRANSLATOR_API_TOKEN');
     ```
   - **Prompt template** (uses an `@language` token) and, optionally, a
     per-language **glossary**.
3. Add your target languages at **Configuration → Regional and language →
   Languages**. Every enabled language except the site default automatically
   becomes a translation target.
4. Check that the fields you want translated are set as translatable at
   **Configuration → Regional and language → Content language and translation**.
   All languages share the other fields, so the module leaves them alone.

## Usage

### From the UI

- **Per node:** edit a node → *Translate with AI* box → tick languages → save.
- **Translations tab:** each node's *Translations* page gets an *AI translation*
  column with a *Translate* button for each missing language.
- **Bulk:** **Configuration → Regional and language → Run translations (AI)**
  (`/admin/config/regional/ai-content-translator/run`) — translate a content
  type (or all of them), a vocabulary, or the interface, into one language or
  all target languages, with an optional overwrite toggle.

## How human-translation protection works

Each translation the module creates is stamped in a key-value store together
with a fingerprint of its generated text. On any run:

- **No existing translation** → it is created.
- **Existing machine translation** → refreshed only with the overwrite option
- **Existing human translation** → left untouched unless you explicitly force an
  overwrite.

## Note on themes and Paragraphs display

This module translates and *stores* content correctly. Whether a translation is
*displayed* depends on your theme. A common pitfall: a Twig template that reads a
**referenced child** entity directly, e.g.

```twig
{{ item.entity.field_title.value }}
```

always returns the child in its **default** language. Prefer the language-aware
render array (`{{ content.field_title }}`), or resolve the translation
explicitly, e.g. in a `hook_preprocess_paragraph()`:

```php
$langcode = $paragraph->language()->getId();
foreach ($paragraph->getFields() as $field) {
  $definition = $field->getFieldDefinition();
  if ($definition->getSetting('target_type') === 'paragraph'
    && in_array($definition->getType(), ['entity_reference_revisions', 'entity_reference'], TRUE)) {
    foreach ($field as $item) {
      $child = $item->entity;
      if ($child && $child->hasTranslation($langcode)) {
        $item->entity = $child->getTranslation($langcode);
      }
    }
  }
}
```

## Privacy

Source text you translate is sent to the API endpoint you configure. Choose an
endpoint whose data-handling terms suit your content, or run a local model.

For production, keep the API token out of the database by setting it in
`settings.php`; it takes precedence over the value entered in the UI:

```php
$settings['ai_content_translator.api_token'] = getenv('AI_CONTENT_TRANSLATOR_API_TOKEN');
```

## License

GPL-2.0-or-later.
