<?php

namespace Drupal\ai_content_translator;

use Drupal\content_translation\ContentTranslationManagerInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ThemeExtensionList;
use Drupal\Core\Extension\ThemeHandlerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\locale\StringStorageInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Translates content, taxonomy terms and interface strings via an LLM API.
 *
 * Human-authored translations are always preserved: the service records which
 * translations it created itself, and only ever refreshes those.
 */
class AiContentTranslator {

  /**
   * Key-value collection recording which translations this module created.
   *
   * Each record contains a fingerprint of the generated translation. This lets
   * us recognize when an editor has changed a translation originally generated
   * by the module.
   */
  public const MACHINE_FLAG_COLLECTION = 'ai_content_translator.machine_translations';

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected StateInterface $state,
    protected LanguageManagerInterface $languageManager,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected KeyValueFactoryInterface $keyValueFactory,
    protected StringStorageInterface $localeStorage,
    protected ClientInterface $httpClient,
    protected LoggerChannelInterface $logger,
    protected ThemeHandlerInterface $themeHandler,
    protected ThemeExtensionList $themeExtensionList,
    protected ContentTranslationManagerInterface $contentTranslationManager,
    protected AccountInterface $currentUser,
  ) {}

  /**
   * Checks if the current user may create or replace a translation.
   *
   * The same checks as core's own translation pages: the user must see the
   * entity, and the content translation handler must allow the operation.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity to translate.
   * @param string $lang
   *   The target langcode.
   */
  public function translationAccess(ContentEntityInterface $entity, string $lang): AccessResultInterface {
    if (!$this->contentTranslationManager->isEnabled($entity->getEntityTypeId(), $entity->bundle())) {
      return AccessResult::forbidden()->addCacheableDependency($entity);
    }
    $operation = $entity->hasTranslation($lang) ? 'update' : 'create';
    $handler = $this->contentTranslationManager->getTranslationHandler($entity->getEntityTypeId());
    return $entity->access('view', $this->currentUser, TRUE)
      ->andIf($handler->getTranslationAccess($entity, $operation));
  }

  /**
   * Checks if the current user may change interface translations.
   */
  public function interfaceAccess(): AccessResultInterface {
    return AccessResult::allowedIfHasPermission($this->currentUser, 'translate interface');
  }

  /**
   * Returns the site's default (source) language code.
   */
  public function getSourceLangcode(): string {
    return $this->languageManager->getDefaultLanguage()->getId();
  }

  /**
   * Returns the target languages for a translation run.
   *
   * Every enabled language except the site default and the locked languages
   * (und/zxx). Works on any site with no per-site configuration.
   *
   * @return array<string, string>
   *   Langcode => language name.
   */
  public function getTargetLanguages(): array {
    $source = $this->getSourceLangcode();
    $targets = [];
    foreach ($this->languageManager->getLanguages() as $langcode => $language) {
      if ($langcode === $source || $language->isLocked()) {
        continue;
      }
      $targets[$langcode] = $language->getName();
    }
    return $targets;
  }

  /**
   * Builds the storage key identifying one entity translation.
   */
  protected function machineKey(ContentEntityInterface $entity, string $lang): string {
    return $entity->getEntityTypeId() . ':' . $entity->id() . ':' . $lang;
  }

  /**
   * Builds a stable fingerprint for the translatable fields on an entity.
   */
  protected function translationFingerprint(ContentEntityInterface $entity): string {
    $values = [];
    foreach ($entity->getFields() as $field_name => $field) {
      if ($field->getFieldDefinition()->isTranslatable()) {
        $values[$field_name] = $field->getValue();
      }
    }
    ksort($values);
    return hash('sha256', serialize($values));
  }

  /**
   * Records that this module produced the given entity translation.
   */
  protected function markMachineTranslated(ContentEntityInterface $entity, string $lang): void {
    $translation = $entity->getTranslation($lang);
    $this->keyValueFactory->get(self::MACHINE_FLAG_COLLECTION)
      ->set($this->machineKey($entity, $lang), [
        'fingerprint' => $this->translationFingerprint($translation),
      ]);
  }

  /**
   * Returns TRUE when a translation may be (re)generated by the module.
   *
   * Eligible only when the language has no translation yet, or the existing
   * translation was previously created by this module and has not subsequently
   * been changed. Human-authored or human-edited translations are never
   * touched.
   */
  public function isTranslatable(ContentEntityInterface $entity, string $lang): bool {
    if (!$entity->hasTranslation($lang)) {
      return TRUE;
    }
    $record = $this->keyValueFactory->get(self::MACHINE_FLAG_COLLECTION)
      ->get($this->machineKey($entity, $lang), FALSE);

    // Boolean records were written by versions before fingerprints existed.
    // Treat them as protected rather than risk overwriting an editor's work.
    if (!is_array($record) || empty($record['fingerprint'])) {
      return FALSE;
    }

    return hash_equals($record['fingerprint'], $this->translationFingerprint($entity->getTranslation($lang)));
  }

  /**
   * Translates a single content entity into a target language.
   *
   * Recurses into referenced paragraphs. Human translations are preserved
   * unless $force is TRUE.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity to translate.
   * @param string $lang
   *   The target langcode.
   * @param bool $force
   *   When TRUE, regenerate and overwrite an existing translation regardless
   *   of who authored it.
   *
   * @return bool
   *   FALSE when the API gave no usable translation, nothing is saved then.
   *   TRUE otherwise, also when there was nothing to do.
   */
  public function translate(ContentEntityInterface $entity, string $lang, bool $force = FALSE): bool {
    // Ask for every text first and save last. A failed request then changes
    // nothing, not even in memory, where the next language would save it.
    $translated = $this->requestEntityTexts($entity, $lang, $force);
    if ($translated === NULL) {
      return FALSE;
    }
    foreach ($translated as [$item, $texts]) {
      $this->saveTranslation($item, $lang, $texts);
    }
    return TRUE;
  }

  /**
   * Requests the translated texts of an entity and its paragraphs.
   *
   * @return array|null
   *   Pairs of an entity and its translated texts, paragraphs before the
   *   entity they belong to. NULL when a text could not be translated.
   */
  protected function requestEntityTexts(ContentEntityInterface $entity, string $lang, bool $force): ?array {
    if ($lang === $this->getSourceLangcode() || $lang === $entity->getUntranslated()->language()->getId()) {
      $this->logger->warning('Refused to translate an entity into its source language (@lang).', ['@lang' => $lang]);
      return [];
    }
    $language = $this->languageManager->getLanguage($lang);
    if (!$language || $language->isLocked()) {
      $this->logger->warning('Refused to translate an entity into an invalid or locked language (@lang).', ['@lang' => $lang]);
      return [];
    }
    if (!$force && !$this->isTranslatable($entity, $lang)) {
      return [];
    }

    $translated = [];
    $raw_data = [];

    // The recursion runs unconditionally: a container paragraph carries no text
    // of its own but its children still need it.
    foreach ($entity->getFields() as $field_name => $field) {
      if (!$this->isTranslatableFieldName($field_name)) {
        continue;
      }
      $field_type = $field->getFieldDefinition()->getType();
      $translatable = $field->getFieldDefinition()->isTranslatable();
      switch ($field_type) {
        case 'string':
        case 'string_long':
        case 'text':
        case 'text_with_summary':
        case 'text_long':
          if (!$translatable) {
            break;
          }
          foreach ($field->getValue() as $delta => $value) {
            foreach ($this->textKeys($field_name, $delta) as $property => $key) {
              if (!empty($value[$property])) {
                $raw_data[$key] = $value[$property];
              }
            }
          }
          break;

        case 'entity_reference':
        case 'entity_reference_revisions':
          if ($field->getFieldDefinition()->getSetting('target_type') === 'paragraph') {
            foreach ($field->referencedEntities() as $paragraph) {
              if ($paragraph instanceof ContentEntityInterface) {
                $children = $this->requestEntityTexts($paragraph, $lang, $force);
                if ($children === NULL) {
                  return NULL;
                }
                array_push($translated, ...$children);
              }
            }
          }
          break;
      }
    }

    $texts = $raw_data ? $this->requestTranslation($raw_data, $lang) : [];
    if ($texts === NULL) {
      return NULL;
    }
    // Without every text, source text would be saved as a translation.
    $missing = array_diff_key($raw_data, array_filter($texts, 'is_scalar'));
    if ($missing) {
      $this->logger->error('The model returned no translation for: @fields', ['@fields' => implode(', ', array_keys($missing))]);
      return NULL;
    }

    $translated[] = [$entity, $texts];
    return $translated;
  }

  /**
   * Saves the translated texts of one entity as its translation.
   */
  protected function saveTranslation(ContentEntityInterface $entity, string $lang, array $texts): void {
    $translation = $entity->hasTranslation($lang)
      ? $entity->getTranslation($lang)
      : $entity->addTranslation($lang);

    $entity_type = $entity->getEntityTypeId();

    foreach ($entity->getFields() as $field_name => $field) {
      // All languages share the value of a field that is not translatable.
      // Writing to it here would replace the original text.
      if (!$this->isTranslatableFieldName($field_name) || !$field->getFieldDefinition()->isTranslatable()) {
        continue;
      }
      $field_type = $field->getFieldDefinition()->getType();
      switch ($field_type) {
        case 'string':
        case 'string_long':
        case 'text':
        case 'text_with_summary':
        case 'text_long':
          $values = $field->getValue();
          foreach ($values as $delta => $value) {
            foreach ($this->textKeys($field_name, $delta) as $property => $key) {
              if (!empty($texts[$key])) {
                $values[$delta][$property] = $texts[$key];
              }
            }
            if (str_starts_with($field_type, 'text') && empty($value['format'])) {
              $values[$delta]['format'] = 'basic_html';
            }
          }
          $translation->set($field_name, $values);
          break;

        default:
          $translation->set($field_name, $field->getValue());
          break;
      }
    }

    if ($entity_type !== 'taxonomy_term' && $translation->hasField('status')) {
      $translation->set('status', $entity->get('status')->value);
    }
    if ($entity_type === 'taxonomy_term') {
      $translation->setPublished(TRUE);
    }

    $translation->save();
    $this->markMachineTranslated($translation, $lang);
  }

  /**
   * Whether a field name is one we attempt to translate.
   */
  protected function isTranslatableFieldName(string $field_name): bool {
    return $field_name === 'name'
      || $field_name === 'title'
      || $field_name === 'body'
      || $field_name === 'description'
      || str_starts_with($field_name, 'field_');
  }

  /**
   * Names the texts of one field value in the data sent to the API.
   *
   * The first value goes by the field name. The others add their position after
   * a colon, which no field name can contain.
   *
   * @return array<string, string>
   *   Property of the field value => key.
   */
  protected function textKeys(string $field_name, int $delta): array {
    $key = $delta === 0 ? $field_name : $field_name . ':' . $delta;
    return ['value' => $key, 'summary' => $key . '_summary'];
  }

  /**
   * Extracts translatable interface (Twig) strings under a path.
   *
   * @return array<int, string>
   *   Locale string id (lid) => source string.
   */
  public function getTwigStrings(string $path): array {
    if (!is_dir($path)) {
      return [];
    }

    $strings = [];
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path));
    foreach ($iterator as $file) {
      if (!$file->isFile() || $file->getExtension() !== 'twig') {
        continue;
      }
      $content = file_get_contents($file->getPathname());
      // Match {{ 'string'|t }} patterns.
      preg_match_all("/\{\{\s*['\"]([^'\"]+)['\"]\s*\|\s*t\s*\}\}/", $content, $matches);
      if (empty($matches[1])) {
        continue;
      }
      foreach ($matches[1] as $source) {
        $string = $this->localeStorage->findString(['source' => $source, 'context' => '']);
        if (!$string) {
          $string = $this->localeStorage->createString([
            'source' => $source,
            'context' => '',
          ]);
          $string->save();
        }
        $strings[$string->lid] = $source;
      }
    }
    return $strings;
  }

  /**
   * Returns the filesystem path of the site's active default theme.
   */
  protected function getDefaultThemePath(): ?string {
    $theme = $this->themeHandler->getDefault();
    if (!$theme) {
      return NULL;
    }
    try {
      return $this->themeExtensionList->getPath($theme);
    }
    catch (\Exception $e) {
      return NULL;
    }
  }

  /**
   * Translates interface strings found in the default theme and custom modules.
   *
   * Existing interface translations (human or machine) are preserved.
   */
  public function translateInterface(string $lang): void {
    $theme_path = $this->getDefaultThemePath();
    $strings = ($theme_path ? $this->getTwigStrings($theme_path) : [])
      + $this->getTwigStrings('modules/custom');

    $pending = [];
    foreach ($strings as $lid => $source) {
      $existing = $this->localeStorage->findTranslation([
        'lid' => $lid,
        'language' => $lang,
      ]);
      if ($existing && !$existing->isNew() && $existing->translation !== '') {
        continue;
      }
      $pending[$lid] = $source;
    }

    if (!$pending) {
      return;
    }

    $data = $this->requestTranslation($pending, $lang);
    if (!$data) {
      return;
    }

    foreach ((array) $data as $lid => $translation) {
      try {
        $this->localeStorage->createTranslation([
          'lid' => $lid,
          'language' => $lang,
          'translation' => $translation,
        ])->save();
      }
      catch (\Exception $e) {
        $this->logger->error('Interface translation error: @message', ['@message' => $e->getMessage()]);
      }
    }
  }

  /**
   * Builds the prompt and calls the configured API to translate a JSON payload.
   *
   * @param array $raw_data
   *   Field name => source text.
   * @param string $lang
   *   Target langcode.
   *
   * @return array|null
   *   Field name => translated text, or NULL on empty input / failure.
   */
  public function requestTranslation(array $raw_data, string $lang): ?array {
    if (!$raw_data) {
      return NULL;
    }

    $config = $this->configFactory->get('ai_content_translator.settings');
    $endpoint = $config->get('api_endpoint');
    $model = $config->get('api_model');
    // A settings.php value takes precedence so production deployments can keep
    // the credential outside the database and configuration exports.
    $token = Settings::get('ai_content_translator.api_token') ?: $this->state->get('ai_content_translator.api_token');

    if (!$endpoint || !$model || !$token) {
      $this->logger->error('Incomplete API configuration: set the endpoint, model and API token on the settings page.');
      return NULL;
    }

    $language = $this->languageManager->getLanguage($lang);
    $language_name = $language ? $language->getName() : $lang;

    $template = $config->get('prompt_template') ?: 'Translate the following JSON values into @language. Return only valid JSON.';
    $prompt = strtr($template, ['@language' => $language_name]);

    // Optional glossary of preferred translations, keyed by langcode.
    $glossary_raw = $config->get('glossary');
    if (!empty($glossary_raw)) {
      $glossary = json_decode($glossary_raw, TRUE);
      if (is_array($glossary) && !empty($glossary[$lang])) {
        $prompt .= "\n\nApply these preferred translations where they appear:\n"
          . json_encode($glossary[$lang], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      }
    }

    $prompt .= "\n\nJSON to translate:\n"
      . json_encode($raw_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $body = [
      'model' => $model,
      'messages' => [
        ['role' => 'system', 'content' => 'You are a translation engine. Respond with valid JSON only.'],
        ['role' => 'user', 'content' => $prompt],
      ],
    ];
    // Optional model parameters — only sent when configured, so the module
    // works with GPT-4o, GPT-5, Azure OpenAI and local OpenAI-compatible APIs.
    foreach (['reasoning_effort', 'verbosity'] as $key) {
      $value = $config->get($key);
      if ($value !== NULL && $value !== '') {
        $body[$key] = $value;
      }
    }
    $temperature = $config->get('temperature');
    if ($temperature !== NULL && $temperature !== '') {
      $body['temperature'] = (float) $temperature;
    }

    // LLM responses (especially with reasoning effort) routinely take longer
    // than Guzzle's 30 second default. These calls run inside a batch, so a
    // longer, configurable timeout is safe.
    $timeout = (int) ($config->get('request_timeout') ?: 120);
    try {
      $response = $this->httpClient->request('POST', $endpoint, [
        'headers' => [
          'Content-Type' => 'application/json',
          'Authorization' => 'Bearer ' . $token,
        ],
        'body' => json_encode($body),
        'connect_timeout' => 10,
        'timeout' => $timeout,
      ]);
    }
    catch (GuzzleException $e) {
      $this->logger->error('API request failed: @message', ['@message' => $e->getMessage()]);
      return NULL;
    }

    $decoded = json_decode((string) $response->getBody());
    $content = $decoded->choices[0]->message->content ?? NULL;
    if ($content === NULL) {
      $this->logger->error('Unexpected API response: @body', ['@body' => (string) $response->getBody()]);
      return NULL;
    }

    // Strip Markdown code fences if the model added them.
    $content = trim($content);
    $content = preg_replace('/^```(?:json)?/i', '', $content);
    $content = preg_replace('/```$/', '', $content);
    $result = json_decode(trim($content), TRUE);
    if (!is_array($result)) {
      $this->logger->error('Model returned invalid JSON: @content', ['@content' => $content]);
      return NULL;
    }

    return $result;
  }

}
