<?php

namespace Drupal\Tests\ai_content_translator\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests who may start an AI translation.
 *
 * @group ai_content_translator
 */
#[Group('ai_content_translator')]
#[RunTestsInSeparateProcesses]
class TranslationAccessTest extends KernelTestBase {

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
    'language',
    'content_translation',
    'locale',
    'ai_content_translator',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('locale', ['locales_source', 'locales_target', 'locales_location', 'locale_file']);
    $this->installConfig(['system', 'node', 'filter', 'language', 'content_translation', 'locale']);

    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);
    // User 1 bypasses every check, keep it out of the way.
    $this->createUser();
  }

  /**
   * Tests the checks behind the single node link and every batch.
   */
  public function testTranslationAccess(): void {
    $translator = $this->container->get('ai_content_translator.translator');
    $published = Node::create(['type' => 'page', 'title' => 'Open', 'status' => 1]);
    $published->save();
    $unpublished = Node::create(['type' => 'page', 'title' => 'Draft', 'status' => 0]);
    $unpublished->save();

    // The module permission alone is not enough.
    $this->setCurrentUser($this->createUser(['access content', 'translate content with ai']));
    $this->assertFalse($translator->translationAccess($published, 'fr')->isAllowed());

    // What core asks for its own "Add translation" page.
    $this->setCurrentUser($this->createUser([
      'access content',
      'translate content with ai',
      'translate any entity',
      'create content translations',
    ]));
    $this->assertTrue($translator->translationAccess($published, 'fr')->isAllowed());
    $this->assertFalse($translator->translationAccess($unpublished, 'fr')->isAllowed());

    // Replacing a translation needs the update permission.
    $published->addTranslation('fr', ['title' => 'Ouvert'])->save();
    $this->assertFalse($translator->translationAccess($published, 'fr')->isAllowed());

    // The single node link asks the same question.
    $route = $this->container->get('router.route_provider')->getRouteByName('ai_content_translator.node_translate');
    $this->assertSame('\Drupal\ai_content_translator\Controller\TranslateActionController::access', $route->getRequirement('_custom_access'));
    $controller = $this->container->get('class_resolver')->getInstanceFromDefinition('\Drupal\ai_content_translator\Controller\TranslateActionController');
    $this->assertFalse($controller->access($unpublished, 'fr')->isAllowed());
  }

  /**
   * Tests that a batch skips what the user may not translate.
   */
  public function testBatchSkipsDenied(): void {
    $node = Node::create(['type' => 'page', 'title' => 'Draft', 'status' => 0]);
    $node->save();
    $this->setCurrentUser($this->createUser(['access content', 'translate content with ai']));

    $context = [];
    ai_content_translator_batch_node($node->id(), ['fr'], TRUE, $context);
    $this->assertSame(1, $context['results']['denied']);

    $context = [];
    ai_content_translator_batch_interface('fr', $context);
    $this->assertSame(1, $context['results']['denied']);
  }

  /**
   * Tests interface strings, which core keeps behind their own permission.
   */
  public function testInterfaceAccess(): void {
    $translator = $this->container->get('ai_content_translator.translator');
    $this->setCurrentUser($this->createUser(['translate content with ai']));
    $this->assertFalse($translator->interfaceAccess()->isAllowed());
    $this->setCurrentUser($this->createUser(['translate content with ai', 'translate interface']));
    $this->assertTrue($translator->interfaceAccess()->isAllowed());
  }

}
