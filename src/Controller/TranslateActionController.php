<?php

namespace Drupal\ai_content_translator\Controller;

use Drupal\ai_content_translator\AiContentTranslator;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs an AI translation for a single node from the translations overview.
 */
class TranslateActionController extends ControllerBase {

  public function __construct(
    #[Autowire(service: 'ai_content_translator.translator')]
    protected AiContentTranslator $translator,
  ) {}

  /**
   * Checks access to translating one node into one language.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node to translate.
   * @param string $target
   *   The target langcode.
   */
  public function access(NodeInterface $node, string $target): AccessResultInterface {
    return $this->translator->translationAccess($node, $target);
  }

  /**
   * Translates one node into a single target language, then redirects back.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node to translate.
   * @param string $target
   *   The target langcode.
   */
  public function translate(NodeInterface $node, string $target) {
    $languages = $this->languageManager()->getLanguages();
    $source = $node->getUntranslated()->language()->getId();
    if (!isset($languages[$target]) || $languages[$target]->isLocked() || $target === $source) {
      $this->messenger()->addError($this->t('Invalid target language %lang.', ['%lang' => $target]));
      return $this->redirect('entity.node.content_translation_overview', ['node' => $node->id()]);
    }

    if ($node->hasTranslation($target)) {
      $this->messenger()->addWarning($this->t('This language already has a translation. Use the bulk translation form and explicitly select overwrite to regenerate it.'));
      return $this->redirect('entity.node.content_translation_overview', ['node' => $node->id()]);
    }

    batch_set([
      'title' => $this->t('Translating %label into @lang', [
        '%label' => $node->label(),
        '@lang' => $languages[$target]->getName(),
      ]),
      'operations' => [
        ['ai_content_translator_batch_node', [$node->id(), [$target], FALSE]],
      ],
      'finished' => 'ai_content_translator_batch_finished',
    ]);

    return batch_process(Url::fromRoute('entity.node.content_translation_overview', ['node' => $node->id()]));
  }

}
