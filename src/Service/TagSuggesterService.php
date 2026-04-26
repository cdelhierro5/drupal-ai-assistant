<?php

namespace Drupal\drupal_ai_assistant\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Suggests taxonomy tags for a node based on its title and body content.
 *
 * Sends content to Claude, which returns a JSON list of tag suggestions.
 * Optionally cross-references existing terms so editors can pick from
 * what already exists in the vocabulary.
 */
class TagSuggesterService {

  const CONFIG_NAME = 'drupal_ai_assistant.settings';

  const SYSTEM_PROMPT = <<<PROMPT
You are a content taxonomy expert working inside a Drupal CMS.
Your job is to suggest relevant tags for articles based on their content.
You MUST respond with a valid JSON array of strings only. No explanation, no markdown.
Example: ["Drupal", "Headless CMS", "API", "Web Development"]
PROMPT;

  public function __construct(
    protected AnthropicService $anthropic,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Suggests tags for the given content.
   *
   * @param string $title    Node title.
   * @param string $body     Node body (HTML or plain text).
   * @param string $bundle   Node content type bundle.
   *
   * @return array{suggestions: string[], existing: string[]}
   *   - suggestions: tags suggested by Claude (up to 8)
   *   - existing: which of those suggestions already exist in the vocabulary
   */
  public function suggest(string $title, string $body, string $bundle): array {
    $strippedBody = strip_tags($body);
    $config       = $this->configFactory->get(self::CONFIG_NAME);
    $vocabulary   = $config->get("bundle_vocabularies.$bundle") ?? 'tags';
    $maxTags      = (int) ($config->get('max_tag_suggestions') ?? 8);

    $userMessage = <<<MSG
Suggest up to {$maxTags} relevant tags for the following article.
Tags should be specific, useful for categorization, and relevant to the content.

Title: {$title}

Content:
{$strippedBody}

Return ONLY a JSON array of strings. No markdown, no explanation.
MSG;

    $raw = $this->anthropic->chat(self::SYSTEM_PROMPT, $userMessage, 256);

    $suggestions = $this->parseJsonResponse($raw);
    $existing    = $this->findExistingTerms($suggestions, $vocabulary);

    return [
      'suggestions' => $suggestions,
      'existing'    => $existing,
    ];
  }

  // ---------------------------------------------------------------------------
  // Helpers
  // ---------------------------------------------------------------------------

  /**
   * Parses Claude's JSON response into an array of strings.
   * Handles edge cases like markdown fences or extra whitespace.
   *
   * @return string[]
   */
  private function parseJsonResponse(string $raw): array {
    // Strip markdown code fences if Claude added them.
    $clean = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim($raw));

    $decoded = json_decode($clean, TRUE);

    if (!is_array($decoded)) {
      return [];
    }

    return array_values(
      array_unique(
        array_filter(
          array_map('strval', $decoded)
        )
      )
    );
  }

  /**
   * Checks which suggested tags already exist as taxonomy terms.
   *
   * @param string[] $suggestions
   * @return string[]
   */
  private function findExistingTerms(array $suggestions, string $vocabulary): array {
    if (empty($suggestions)) {
      return [];
    }

    $storage = $this->entityTypeManager->getStorage('taxonomy_term');

    $existing = [];

    foreach ($suggestions as $name) {
      $terms = $storage->loadByProperties([
        'vid'  => $vocabulary,
        'name' => $name,
      ]);

      if (!empty($terms)) {
        $existing[] = $name;
      }
    }

    return $existing;
  }

}
