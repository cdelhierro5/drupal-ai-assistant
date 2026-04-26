<?php

namespace Drupal\drupal_ai_assistant\Service;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * High-level service for content generation and enhancement.
 *
 * Provides action-based content operations:
 *  - generate: creates new content from a prompt
 *  - improve:  rewrites existing content for clarity and quality
 *  - summarize: condenses existing content into key points
 *  - translate_es / translate_en: translates content
 */
class ContentEnhancerService {

  const CONFIG_NAME = 'drupal_ai_assistant.settings';

  /**
   * System prompt base — sets Claude's editorial role.
   */
  const SYSTEM_PROMPT = <<<PROMPT
You are an expert content writer and editor working inside a Drupal CMS.
Your responses must be clean, well-structured HTML using only: <p>, <h2>, <h3>, <ul>, <ol>, <li>, <strong>, <em>, <blockquote>.
Never add markdown, code blocks, preambles, explanations or meta-commentary.
Write in a professional, clear tone unless instructed otherwise.
PROMPT;

  public function __construct(
    protected AnthropicService $anthropic,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Performs the requested content action.
   *
   * @param string $action  One of: generate, improve, summarize, translate_es, translate_en.
   * @param string $prompt  The user's instruction prompt.
   * @param string $body    The existing body content (used for improve/summarize/translate).
   *
   * @return string Generated HTML content.
   */
  public function process(string $action, string $prompt, string $body = ''): string {
    $userMessage = match ($action) {
      'generate'     => $this->buildGenerateMessage($prompt),
      'improve'      => $this->buildImproveMessage($body, $prompt),
      'summarize'    => $this->buildSummarizeMessage($body),
      'translate_es' => $this->buildTranslateMessage($body, 'Spanish'),
      'translate_en' => $this->buildTranslateMessage($body, 'English'),
      default        => throw new \InvalidArgumentException("Unknown action: $action"),
    };

    $config    = $this->configFactory->get(self::CONFIG_NAME);
    $maxTokens = (int) ($config->get('max_tokens') ?? 1024);

    return $this->anthropic->chat(self::SYSTEM_PROMPT, $userMessage, $maxTokens);
  }

  // ---------------------------------------------------------------------------
  // Message builders
  // ---------------------------------------------------------------------------

  private function buildGenerateMessage(string $prompt): string {
    return <<<MSG
Generate well-structured HTML content based on the following instructions:

{$prompt}

Return only the HTML content. No preamble, no explanation.
MSG;
  }

  private function buildImproveMessage(string $body, string $instructions): string {
    $strippedBody = strip_tags($body);
    $extra        = !empty($instructions) ? "\n\nAdditional instructions: $instructions" : '';

    return <<<MSG
Improve the following content. Make it clearer, more engaging and better structured.
Fix grammar, improve flow and ensure it reads professionally.{$extra}

Original content:
{$strippedBody}

Return only the improved HTML content.
MSG;
  }

  private function buildSummarizeMessage(string $body): string {
    $strippedBody = strip_tags($body);

    return <<<MSG
Summarize the following content into 3-5 key bullet points in HTML format (<ul><li>…</li></ul>).
Capture the most important ideas concisely.

Content to summarize:
{$strippedBody}

Return only the HTML summary.
MSG;
  }

  private function buildTranslateMessage(string $body, string $targetLanguage): string {
    $strippedBody = strip_tags($body);

    return <<<MSG
Translate the following content to {$targetLanguage}.
Preserve the meaning, tone and structure. Return clean HTML.

Content to translate:
{$strippedBody}

Return only the translated HTML content.
MSG;
  }

  /**
   * Whether the AI assistant is enabled for the given content type bundle.
   */
  public function isBundleEnabled(string $bundle): bool {
    $config  = $this->configFactory->get(self::CONFIG_NAME);
    $bundles = $config->get('enabled_bundles') ?? [];
    return in_array($bundle, $bundles, TRUE);
  }

}
