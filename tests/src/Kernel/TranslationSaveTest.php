<?php

namespace Drupal\Tests\ai_content_translator\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\user\Traits\UserCreationTrait;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\RequestInterface;

/**
 * Tests what a translation run saves.
 *
 * @group ai_content_translator
 */
#[Group('ai_content_translator')]
#[RunTestsInSeparateProcesses]
class TranslationSaveTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'filter',
    'taxonomy',
    'language',
    'content_translation',
    'locale',
    'ai_content_translator',
  ];

  /**
   * The replies the API gives, in order.
   */
  protected MockHandler $api;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'node', 'filter', 'language', 'content_translation', 'ai_content_translator']);

    ConfigurableLanguage::createFromLangcode('fr')->save();
    ConfigurableLanguage::createFromLangcode('es')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);

    $this->config('ai_content_translator.settings')->set('api_model', 'test-model')->save();
    $this->container->get('state')->set('ai_content_translator.api_token', 'test-token');
    $this->api = new MockHandler();
    $this->container->set('http_client', new Client(['handler' => HandlerStack::create($this->api)]));

    // User 1 bypasses every check, keep it out of the way.
    $this->createUser();
    $this->setCurrentUser($this->createUser([
      'access content',
      'translate any entity',
      'create content translations',
      'update content translations',
    ]));
  }

  /**
   * Tests a language that fails, followed by one that works.
   */
  public function testFailedRequest(): void {
    $node = Node::create(['type' => 'page', 'title' => 'Original']);
    $node->save();

    $this->api->append(new Response(500), $this->reply(['title' => 'Translated']));
    $node = $this->runBatch($node, ['fr', 'es'], FALSE);

    $this->assertFalse($node->hasTranslation('fr'));
    $this->assertSame('Translated', $node->getTranslation('es')->label());
    $this->assertSame(
      ['1 translation failed and was not saved. Check the logs (ai_content_translator channel).'],
      array_map('strval', $this->container->get('messenger')->messagesByType('error')),
    );
  }

  /**
   * Tests that a failed overwrite keeps the translation that was there.
   */
  public function testFailedOverwrite(): void {
    $node = Node::create(['type' => 'page', 'title' => 'Original']);
    $node->addTranslation('fr', ['title' => 'Written by a person']);
    $node->save();

    $this->api->append(new Response(500));
    $node = $this->runBatch($node, ['fr'], TRUE);

    $this->assertSame('Written by a person', $node->getTranslation('fr')->label());
  }

  /**
   * Tests a reply that does not hold the text that was asked for.
   */
  public function testIncompleteReply(): void {
    $node = Node::create(['type' => 'page', 'title' => 'Original']);
    $node->save();

    $this->api->append($this->reply(['heading' => 'Translated']));
    $node = $this->runBatch($node, ['fr'], FALSE);

    $this->assertFalse($node->hasTranslation('fr'));
  }

  /**
   * Tests a text field whose value is shared by all languages.
   */
  public function testSharedField(): void {
    FieldStorageConfig::create(['field_name' => 'field_code', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldConfig::create([
      'field_name' => 'field_code',
      'entity_type' => 'node',
      'bundle' => 'page',
      'translatable' => FALSE,
    ])->save();
    $node = Node::create(['type' => 'page', 'title' => 'Original', 'field_code' => 'Shared']);
    $node->save();

    $this->api->append($this->reply(['title' => 'Translated', 'field_code' => 'Changed']));
    $node = $this->runBatch($node, ['fr'], FALSE);

    $this->assertSame('Translated', $node->getTranslation('fr')->label());
    $this->assertSame('Shared', $node->get('field_code')->value);
    $this->assertStringNotContainsString('Shared', (string) $this->api->getLastRequest()->getBody());
  }

  /**
   * Tests that every value of a text field is translated.
   */
  public function testSeveralValues(): void {
    foreach (['field_lines' => 'string', 'field_texts' => 'text_long'] as $name => $type) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => 'node',
        'type' => $type,
        'cardinality' => FieldStorageConfig::CARDINALITY_UNLIMITED,
      ])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'page'])->save();
    }
    $lines = [['value' => 'One'], ['value' => 'Two']];
    $texts = [
      ['value' => 'Three', 'format' => 'plain_text'],
      ['value' => 'Four', 'format' => 'full_html'],
    ];
    $node = Node::create(['type' => 'page', 'title' => 'Original', 'field_lines' => $lines, 'field_texts' => $texts]);
    $node->save();

    // The Spanish reply leaves out the second values.
    $this->api->append(
      $this->reply(['title' => 'Translated', 'field_lines' => 'Translated', 'field_texts' => 'Translated']),
      $this->capitals(...),
    );
    $node = $this->runBatch($node, ['es', 'fr'], FALSE);

    $this->assertFalse($node->hasTranslation('es'));
    $translation = $node->getTranslation('fr');
    $this->assertSame([['value' => 'ONE'], ['value' => 'TWO']], $translation->get('field_lines')->getValue());
    $this->assertSame([
      ['value' => 'THREE', 'format' => 'plain_text'],
      ['value' => 'FOUR', 'format' => 'full_html'],
    ], $translation->get('field_texts')->getValue());
    $this->assertSame($lines, $node->get('field_lines')->getValue());
    $this->assertSame($texts, $node->get('field_texts')->getValue());
  }

  /**
   * Tests that a term is translated with its description.
   */
  public function testTermDescription(): void {
    Vocabulary::create(['vid' => 'topics', 'name' => 'Topics'])->save();
    $this->container->get('content_translation.manager')->setEnabled('taxonomy_term', 'topics', TRUE);
    $term = Term::create([
      'vid' => 'topics',
      'name' => 'Original',
      'description' => ['value' => 'Details', 'format' => 'plain_text'],
    ]);
    $term->save();

    $this->api->append($this->capitals(...));
    $translation = $this->runBatch($term, ['fr'], FALSE)->getTranslation('fr');

    $this->assertSame('ORIGINAL', $translation->label());
    $this->assertSame([['value' => 'DETAILS', 'format' => 'plain_text']], $translation->get('description')->getValue());
  }

  /**
   * Answers a request with the same texts in capitals.
   */
  protected function capitals(RequestInterface $request): Response {
    $prompt = json_decode((string) $request->getBody())->messages[1]->content;
    // The texts are the last line of the prompt.
    $texts = json_decode(substr($prompt, strrpos($prompt, "\n") + 1), TRUE);
    return $this->reply(array_map('strtoupper', $texts));
  }

  /**
   * Builds a successful API response.
   */
  protected function reply(array $texts): Response {
    return new Response(200, [], json_encode([
      'choices' => [['message' => ['content' => json_encode($texts)]]],
    ]));
  }

  /**
   * Runs the batch and returns the node or term as it was saved.
   */
  protected function runBatch(ContentEntityInterface $entity, array $langs, bool $force): ContentEntityInterface {
    $context = [];
    if ($entity instanceof NodeInterface) {
      ai_content_translator_batch_node($entity->id(), $langs, $force, $context);
    }
    else {
      ai_content_translator_batch_term($entity->id(), $langs, $force, $context);
    }
    ai_content_translator_batch_finished(TRUE, $context['results'], []);
    $this->assertCount(0, $this->api);

    $storage = $this->container->get('entity_type.manager')->getStorage($entity->getEntityTypeId());
    $storage->resetCache();
    return $storage->load($entity->id());
  }

}
