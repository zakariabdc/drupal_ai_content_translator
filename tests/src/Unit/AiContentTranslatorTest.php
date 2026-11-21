<?php

namespace Drupal\Tests\ai_content_translator\Unit;

use Drupal\ai_content_translator\AiContentTranslator;
use Drupal\content_translation\ContentTranslationManagerInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ThemeExtensionList;
use Drupal\Core\Extension\ThemeHandlerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\locale\StringStorageInterface;
use GuzzleHttp\ClientInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests safeguards in the AI translation service.
 *
 * @group ai_content_translator
 */
#[Group('ai_content_translator')]
class AiContentTranslatorTest extends UnitTestCase {

  /**
   * Builds a translator with mocked collaborators.
   */
  protected function createTranslator(LanguageManagerInterface $language_manager, KeyValueFactoryInterface $key_value_factory, LoggerChannelInterface $logger): AiContentTranslator {
    return new AiContentTranslator(
      $this->createMock(ConfigFactoryInterface::class),
      $this->createMock(StateInterface::class),
      $language_manager,
      $this->createMock(EntityTypeManagerInterface::class),
      $key_value_factory,
      $this->createMock(StringStorageInterface::class),
      $this->createMock(ClientInterface::class),
      $logger,
      $this->createMock(ThemeHandlerInterface::class),
      $this->createMock(ThemeExtensionList::class),
      $this->createMock(ContentTranslationManagerInterface::class),
      $this->createMock(AccountInterface::class),
    );
  }

  /**
   * Ensures the default language can never be translated by the service.
   */
  public function testDefaultLanguageIsRefused(): void {
    $default_language = $this->createMock(LanguageInterface::class);
    $default_language->method('getId')->willReturn('en');
    $language_manager = $this->createMock(LanguageManagerInterface::class);
    $language_manager->method('getDefaultLanguage')->willReturn($default_language);
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->once())->method('warning');
    $key_value_factory = $this->createMock(KeyValueFactoryInterface::class);
    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->expects($this->never())->method('hasTranslation');

    $this->createTranslator($language_manager, $key_value_factory, $logger)->translate($entity, 'en');
  }

  /**
   * Ensures an edited machine translation is treated as human-authored.
   */
  public function testEditedMachineTranslationIsProtected(): void {
    $field_definition = $this->createMock(FieldDefinitionInterface::class);
    $field_definition->method('isTranslatable')->willReturn(TRUE);
    $field = $this->createMock(FieldItemListInterface::class);
    $field->method('getFieldDefinition')->willReturn($field_definition);
    $field->method('getValue')->willReturn([['value' => 'Edited by a person']]);
    $translation = $this->createMock(ContentEntityInterface::class);
    $translation->method('getFields')->willReturn(['title' => $field]);

    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('hasTranslation')->with('fr')->willReturn(TRUE);
    $entity->method('getEntityTypeId')->willReturn('node');
    $entity->method('id')->willReturn(1);
    $entity->method('getTranslation')->with('fr')->willReturn($translation);

    $store = $this->createMock(KeyValueStoreInterface::class);
    $store->method('get')->with('node:1:fr', FALSE)->willReturn([
      'fingerprint' => hash('sha256', serialize([
        'title' => [['value' => 'Machine-generated translation']],
      ])),
    ]);
    $key_value_factory = $this->createMock(KeyValueFactoryInterface::class);
    $key_value_factory->method('get')->with(AiContentTranslator::MACHINE_FLAG_COLLECTION)->willReturn($store);

    $language_manager = $this->createMock(LanguageManagerInterface::class);
    $logger = $this->createMock(LoggerChannelInterface::class);
    $translator = $this->createTranslator($language_manager, $key_value_factory, $logger);

    $this->assertFalse($translator->isTranslatable($entity, 'fr'));
  }

}
