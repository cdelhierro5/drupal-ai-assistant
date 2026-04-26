<?php

namespace Drupal\drupal_ai_assistant\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\drupal_ai_assistant\Service\AnthropicService;
use Drupal\drupal_ai_assistant\Service\ContentEnhancerService;
use Drupal\key\KeyRepositoryInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Admin settings form for the AI Assistant.
 *
 * Stores:
 *  - API key reference (via Key module — encrypted at rest)
 *  - Claude model selection
 *  - Enabled content types
 *  - Per-bundle vocabulary mapping for tag suggestions
 *  - Token limits and other generation parameters
 */
class AiAssistantSettingsForm extends ConfigFormBase {

  const CONFIG_NAME = 'drupal_ai_assistant.settings';

  public function __construct(
    protected AnthropicService $anthropic,
    protected KeyRepositoryInterface $keyRepository,
    ...$args
  ) {
    parent::__construct(...$args);
  }

  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('drupal_ai_assistant.anthropic'),
      $container->get('key.repository'),
      $container->get('config.factory'),
    );
  }

  protected function getEditableConfigNames(): array {
    return [self::CONFIG_NAME];
  }

  public function getFormId(): string {
    return 'ai_assistant_settings_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config(self::CONFIG_NAME);

    // ── API configuration ────────────────────────────────────────────────────
    $form['api'] = [
      '#type'  => 'details',
      '#title' => $this->t('Anthropic API configuration'),
      '#open'  => TRUE,
    ];

    // Key module integration: list available keys of type 'authentication'.
    $keys        = $this->keyRepository->getKeysByType('authentication');
    $key_options = ['' => $this->t('— Select a key —')];
    foreach ($keys as $key) {
      $key_options[$key->id()] = $key->label();
    }

    $form['api']['api_key_id'] = [
      '#type'          => 'select',
      '#title'         => $this->t('API key (Key module)'),
      '#description'   => $this->t(
        'Select the Key that holds your Anthropic API key. Create it at <a href="/admin/config/system/keys">Admin → Config → System → Keys</a>. The key is stored encrypted — never in plain text.'
      ),
      '#options'       => $key_options,
      '#default_value' => $config->get('api_key_id') ?? '',
      '#required'      => TRUE,
    ];

    $form['api']['model'] = [
      '#type'          => 'select',
      '#title'         => $this->t('Claude model'),
      '#options'       => [
        'claude-sonnet-4-20250514' => 'Claude Sonnet 4 (recommended)',
        'claude-opus-4-20250514'   => 'Claude Opus 4 (most capable, slower)',
        'claude-haiku-4-5-20251001' => 'Claude Haiku (fastest, cheapest)',
      ],
      '#default_value' => $config->get('model') ?? 'claude-sonnet-4-20250514',
    ];

    $form['api']['max_tokens'] = [
      '#type'          => 'number',
      '#title'         => $this->t('Max tokens per response'),
      '#description'   => $this->t('Higher = longer responses, higher API cost. 1024 is a good default.'),
      '#default_value' => $config->get('max_tokens') ?? 1024,
      '#min'           => 128,
      '#max'           => 4096,
    ];

    $form['api']['test_connection'] = [
      '#type'       => 'submit',
      '#value'      => $this->t('Test API connection'),
      '#submit'     => ['::testConnection'],
      '#limit_validation_errors' => [],
    ];

    // ── Content types ────────────────────────────────────────────────────────
    $form['bundles'] = [
      '#type'  => 'details',
      '#title' => $this->t('Enabled content types'),
      '#open'  => TRUE,
    ];

    $nodeTypes = \Drupal::entityTypeManager()
      ->getStorage('node_type')
      ->loadMultiple();

    $bundle_options = [];
    foreach ($nodeTypes as $type) {
      $bundle_options[$type->id()] = $type->label();
    }

    $form['bundles']['enabled_bundles'] = [
      '#type'          => 'checkboxes',
      '#title'         => $this->t('Show AI assistant on these content types'),
      '#options'       => $bundle_options,
      '#default_value' => $config->get('enabled_bundles') ?? [],
    ];

    // ── Tag suggester ────────────────────────────────────────────────────────
    $form['tags'] = [
      '#type'  => 'details',
      '#title' => $this->t('Tag suggester'),
    ];

    $form['tags']['max_tag_suggestions'] = [
      '#type'          => 'number',
      '#title'         => $this->t('Maximum tag suggestions'),
      '#default_value' => $config->get('max_tag_suggestions') ?? 8,
      '#min'           => 3,
      '#max'           => 15,
    ];

    // Per-bundle vocabulary mapping.
    $form['tags']['vocabularies'] = [
      '#type'  => 'fieldset',
      '#title' => $this->t('Vocabulary per content type'),
      '#description' => $this->t('Which taxonomy vocabulary to cross-reference for each content type.'),
    ];

    $vocabs = \Drupal::entityTypeManager()
      ->getStorage('taxonomy_vocabulary')
      ->loadMultiple();

    $vocab_options = [];
    foreach ($vocabs as $vocab) {
      $vocab_options[$vocab->id()] = $vocab->label();
    }

    foreach ($nodeTypes as $type) {
      $form['tags']['vocabularies']["vocab_{$type->id()}"] = [
        '#type'          => 'select',
        '#title'         => $this->t('@label vocabulary', ['@label' => $type->label()]),
        '#options'       => ['' => $this->t('— None —')] + $vocab_options,
        '#default_value' => $config->get("bundle_vocabularies.{$type->id()}") ?? '',
      ];
    }

    return parent::buildForm($form, $form_state);
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $config = $this->config(self::CONFIG_NAME);

    $config
      ->set('api_key_id',         $form_state->getValue('api_key_id'))
      ->set('model',              $form_state->getValue('model'))
      ->set('max_tokens',         (int) $form_state->getValue('max_tokens'))
      ->set('max_tag_suggestions', (int) $form_state->getValue('max_tag_suggestions'))
      ->set('enabled_bundles',    array_keys(array_filter($form_state->getValue('enabled_bundles'))))
      ->save();

    // Save per-bundle vocabulary mappings.
    $nodeTypes = \Drupal::entityTypeManager()->getStorage('node_type')->loadMultiple();
    foreach ($nodeTypes as $type) {
      $vocab = $form_state->getValue("vocab_{$type->id()}");
      $config->set("bundle_vocabularies.{$type->id()}", $vocab)->save();
    }

    parent::submitForm($form, $form_state);
  }

  /**
   * Tests the API connection and shows a status message.
   */
  public function testConnection(array &$form, FormStateInterface $form_state): void {
    $ok = $this->anthropic->testConnection();

    if ($ok) {
      $this->messenger()->addStatus($this->t('✅ API connection successful! Claude is reachable.'));
    } else {
      $this->messenger()->addError($this->t('❌ API connection failed. Check your API key and network settings.'));
    }
  }

}
