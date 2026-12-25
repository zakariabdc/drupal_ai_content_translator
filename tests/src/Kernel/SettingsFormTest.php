<?php

namespace Drupal\Tests\ai_content_translator\Kernel;

use Drupal\ai_content_translator\Form\SettingsForm;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the settings form can be saved.
 *
 * @group ai_content_translator
 */
#[Group('ai_content_translator')]
#[RunTestsInSeparateProcesses]
class SettingsFormTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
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
    $this->installConfig(['ai_content_translator']);
  }

  /**
   * Tests a site that installs the module now.
   */
  public function testNewSite(): void {
    $this->saveForm();
  }

  /**
   * Tests a site that installed it when the settings had no language code.
   */
  public function testUpdatedSite(): void {
    $this->config('ai_content_translator.settings')->clear('langcode')->save();

    $this->container->get('module_handler')->loadInclude('ai_content_translator', 'install');
    ai_content_translator_update_11101();

    $this->saveForm();
  }

  /**
   * Submits the form and checks that the new value was stored.
   */
  protected function saveForm(): void {
    $form_state = (new FormState())->setValues(['api_model' => 'test-model']);
    $this->container->get('form_builder')->submitForm(SettingsForm::class, $form_state);
    $this->assertSame([], array_map('strval', $form_state->getErrors()));
    $this->assertSame('test-model', $this->config('ai_content_translator.settings')->get('api_model'));
  }

}
