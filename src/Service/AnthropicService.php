<?php

namespace Drupal\drupal_ai_assistant\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\key\KeyRepositoryInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;

/**
 * Low-level Anthropic Claude API client.
 *
 * Handles authentication, request formatting and error handling.
 * Higher-level services (ContentEnhancerService, TagSuggesterService)
 * call this service instead of hitting the API directly.
 */
class AnthropicService {

  const API_URL     = 'https://api.anthropic.com/v1/messages';
  const API_VERSION = '2023-06-01';
  const CONFIG_NAME = 'drupal_ai_assistant.settings';

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected KeyRepositoryInterface $keyRepository,
    protected LoggerChannelFactoryInterface $loggerFactory,
    protected ClientInterface $httpClient,
  ) {}

  /**
   * Sends a message to Claude and returns the text response.
   *
   * @param string $systemPrompt  The system prompt setting Claude's role/tone.
   * @param string $userMessage   The user message (content to process).
   * @param int    $maxTokens     Max tokens in the response.
   *
   * @return string The generated text, or empty string on failure.
   *
   * @throws \RuntimeException If the API key is not configured.
   */
  public function chat(string $systemPrompt, string $userMessage, int $maxTokens = 1024): string {
    $apiKey = $this->getApiKey();

    if (empty($apiKey)) {
      throw new \RuntimeException('Anthropic API key is not configured. Go to Admin → Config → Content → AI Assistant.');
    }

    $config = $this->configFactory->get(self::CONFIG_NAME);
    $model  = $config->get('model') ?? 'claude-sonnet-4-20250514';

    try {
      $response = $this->httpClient->post(self::API_URL, [
        'headers' => [
          'x-api-key'         => $apiKey,
          'anthropic-version' => self::API_VERSION,
          'content-type'      => 'application/json',
        ],
        'json' => [
          'model'      => $model,
          'max_tokens' => $maxTokens,
          'system'     => $systemPrompt,
          'messages'   => [
            ['role' => 'user', 'content' => $userMessage],
          ],
        ],
        'timeout' => 30,
      ]);

      $data = json_decode((string) $response->getBody(), TRUE);

      $text = $data['content'][0]['text'] ?? '';

      $this->loggerFactory->get('ai_assistant')->info(
        'Claude API call: model=@model, input_tokens=@in, output_tokens=@out',
        [
          '@model' => $model,
          '@in'    => $data['usage']['input_tokens'] ?? '?',
          '@out'   => $data['usage']['output_tokens'] ?? '?',
        ]
      );

      return $text;

    } catch (RequestException $e) {
      $this->loggerFactory->get('ai_assistant')->error(
        'Anthropic API error: @message',
        ['@message' => $e->getMessage()]
      );
      throw new \RuntimeException('AI request failed: ' . $e->getMessage(), 0, $e);
    }
  }

  /**
   * Retrieves the API key from the Drupal Key module (encrypted storage).
   */
  private function getApiKey(): string {
    $config = $this->configFactory->get(self::CONFIG_NAME);
    $keyId  = $config->get('api_key_id');

    if (empty($keyId)) {
      return '';
    }

    $key = $this->keyRepository->getKey($keyId);
    return $key ? ($key->getKeyValue() ?? '') : '';
  }

  /**
   * Tests the API connection with a minimal request.
   * Used in the settings form to validate the API key.
   */
  public function testConnection(): bool {
    try {
      $response = $this->chat(
        'You are a connection test assistant.',
        'Reply with exactly: OK',
        10
      );
      return str_contains(trim($response), 'OK');
    } catch (\Throwable) {
      return FALSE;
    }
  }

}
