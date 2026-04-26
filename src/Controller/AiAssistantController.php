<?php

namespace Drupal\drupal_ai_assistant\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\CsrfTokenGenerator;
use Drupal\drupal_ai_assistant\Service\ContentEnhancerService;
use Drupal\drupal_ai_assistant\Service\TagSuggesterService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * AJAX endpoints consumed by the editor JavaScript.
 *
 * Both endpoints:
 *  - Require POST
 *  - Validate CSRF token
 *  - Return JSON {success, data} or {success, error}
 *  - Require 'use ai assistant' permission (enforced via routing)
 */
class AiAssistantController extends ControllerBase {

  public function __construct(
    protected ContentEnhancerService $enhancer,
    protected TagSuggesterService $tagSuggester,
    protected CsrfTokenGenerator $csrfToken,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('drupal_ai_assistant.content_enhancer'),
      $container->get('drupal_ai_assistant.tag_suggester'),
      $container->get('csrf_token'),
    );
  }

  // ---------------------------------------------------------------------------
  // Content generation endpoint
  // ---------------------------------------------------------------------------

  /**
   * POST /api/ai-assistant/generate
   *
   * Body (JSON):
   *   action: generate|improve|summarize|translate_es|translate_en
   *   prompt: string
   *   body:   string (existing body HTML, for improve/summarize/translate)
   *   token:  string (CSRF token)
   */
  public function generateContent(Request $request): JsonResponse {
    if (!$this->validateCsrf($request)) {
      return $this->errorResponse('Invalid CSRF token.', 403);
    }

    $data = $this->parseBody($request);

    if ($data === NULL) {
      return $this->errorResponse('Invalid JSON body.', 400);
    }

    $action = $data['action'] ?? 'generate';
    $prompt = trim($data['prompt'] ?? '');
    $body   = $data['body'] ?? '';

    if ($action === 'generate' && empty($prompt)) {
      return $this->errorResponse('Prompt is required for generate action.', 422);
    }

    if (in_array($action, ['improve', 'summarize', 'translate_es', 'translate_en']) && empty($body)) {
      return $this->errorResponse('Body content is required for this action.', 422);
    }

    try {
      $result = $this->enhancer->process($action, $prompt, $body);

      return new JsonResponse([
        'success' => TRUE,
        'content' => $result,
        'action'  => $action,
      ]);
    } catch (\Throwable $e) {
      $this->getLogger('ai_assistant')->error('Content generation failed: @msg', ['@msg' => $e->getMessage()]);
      return $this->errorResponse($e->getMessage(), 500);
    }
  }

  // ---------------------------------------------------------------------------
  // Tag suggestion endpoint
  // ---------------------------------------------------------------------------

  /**
   * POST /api/ai-assistant/suggest-tags
   *
   * Body (JSON):
   *   title:  string
   *   body:   string
   *   bundle: string (node content type)
   *   token:  string (CSRF token)
   */
  public function suggestTags(Request $request): JsonResponse {
    if (!$this->validateCsrf($request)) {
      return $this->errorResponse('Invalid CSRF token.', 403);
    }

    $data = $this->parseBody($request);

    if ($data === NULL) {
      return $this->errorResponse('Invalid JSON body.', 400);
    }

    $title  = trim($data['title'] ?? '');
    $body   = $data['body']   ?? '';
    $bundle = $data['bundle'] ?? '';

    if (empty($title) && empty($body)) {
      return $this->errorResponse('Title or body content is required.', 422);
    }

    try {
      $result = $this->tagSuggester->suggest($title, $body, $bundle);

      return new JsonResponse([
        'success'     => TRUE,
        'suggestions' => $result['suggestions'],
        'existing'    => $result['existing'],
      ]);
    } catch (\Throwable $e) {
      $this->getLogger('ai_assistant')->error('Tag suggestion failed: @msg', ['@msg' => $e->getMessage()]);
      return $this->errorResponse($e->getMessage(), 500);
    }
  }

  // ---------------------------------------------------------------------------
  // Helpers
  // ---------------------------------------------------------------------------

  private function validateCsrf(Request $request): bool {
    $data  = $this->parseBody($request);
    $token = $data['token'] ?? $request->headers->get('X-CSRF-Token', '');
    return $this->csrfToken->validate($token, 'ai-assistant');
  }

  private function parseBody(Request $request): ?array {
    $content = $request->getContent();
    $decoded = json_decode($content, TRUE);
    return is_array($decoded) ? $decoded : NULL;
  }

  private function errorResponse(string $message, int $status = 400): JsonResponse {
    return new JsonResponse(['success' => FALSE, 'error' => $message], $status);
  }

}
