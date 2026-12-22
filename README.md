# Drupal AI Assistant

[![CI](https://github.com/cdelhierro5/drupal-ai-assistant/actions/workflows/ci.yml/badge.svg)](https://github.com/cdelhierro5/drupal-ai-assistant/actions/workflows/ci.yml)


> Integrates Anthropic Claude directly into the Drupal node editor. Generate content, improve writing, summarize, translate, and suggest taxonomy tags — without leaving the editing interface.  
> Built by [Carlos Del Hierro](https://www.carlosdelhierro.dev) — Drupal Senior Developer.

[![Drupal](https://img.shields.io/badge/Drupal-10%2F11-0678BE?style=flat-square&logo=drupal)](https://www.drupal.org)
[![Anthropic](https://img.shields.io/badge/Anthropic-Claude-D97757?style=flat-square)](https://www.anthropic.com)
[![PHP](https://img.shields.io/badge/PHP-8.1+-777BB4?style=flat-square&logo=php)](https://www.php.net)
[![License](https://img.shields.io/badge/License-GPL--2.0-blue?style=flat-square)](LICENSE)

---

## What this is

A Drupal module that adds an AI assistant panel to the node edit form. Editors can generate new content from a prompt, improve or rewrite existing text, summarize long articles, translate between Spanish and English, and get automatic tag suggestions — all powered by Claude without leaving Drupal.

The API key is stored encrypted via the [Key module](https://www.drupal.org/project/key), never in plain text. Each AJAX request is CSRF-protected. The module is configurable per content type from the admin UI.

---

## Table of contents

- [Features](#features)
- [How it works](#how-it-works)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Using the editor panel](#using-the-editor-panel)
- [Architecture](#architecture)
- [Security model](#security-model)
- [Extending with custom actions](#extending-with-custom-actions)
- [Adding a new tag suggestion vocabulary](#adding-a-new-tag-suggestion-vocabulary)
- [API reference](#api-reference)
- [Token usage and costs](#token-usage-and-costs)
- [FAQ](#faq)

---

## Features

### Content generation

| Action | What it does | Requires |
|--------|-------------|---------|
| **Generate from prompt** | Creates new HTML content from a free-text prompt | Prompt |
| **Improve existing body** | Rewrites the current body for clarity, flow, and quality | Body content |
| **Summarize** | Condenses the body into 3–5 key bullet points | Body content |
| **Translate to Spanish** | Translates the body while preserving HTML structure | Body content |
| **Translate to English** | Same in the other direction | Body content |

### Tag suggestion

Reads the current title and body content, sends it to Claude, and returns up to 8 relevant taxonomy tags. Tags that already exist in the configured vocabulary are highlighted in green. Click any tag to add it to the Tags field automatically.

### Editor UX

- **AbortController** — cancels an in-flight API request if the editor changes action before it completes
- **Undo history** — keeps the last 3 versions of the body before an AI replacement, with a one-click undo
- **Token usage meter** — shows how many tokens have been used in the current session vs the estimated session limit
- **Animated loading state** — spinner with a live token counter during generation
- **CKEditor 5 + textarea support** — reads from and writes to both editors automatically
- **Replace or append** — choose whether the AI result replaces the body or gets appended to it

---

## How it works

### Content generation flow

```
Editor types prompt → clicks "Generate with AI"
  → JS sends POST /api/ai-assistant/generate
      (with CSRF token, action, prompt, current body)
  → AiAssistantController validates CSRF + permission
  → ContentEnhancerService builds the system + user prompt
  → AnthropicService sends POST to api.anthropic.com/v1/messages
  → Claude returns HTML content
  → Controller returns JSON { success: true, content: "..." }
  → JS renders preview with Replace / Append buttons
  → Editor clicks Replace → JS sets CKEditor 5 content
```

### Tag suggestion flow

```
Editor clicks "Suggest tags"
  → JS sends POST /api/ai-assistant/suggest-tags
      (title, body, bundle)
  → TagSuggesterService builds prompt: "suggest N tags for this article"
  → Claude returns JSON array: ["Drupal", "Headless CMS", ...]
  → TagSuggesterService parses JSON (strips any markdown fences)
  → TagSuggesterService queries taxonomy_term storage for each tag
      to find which ones already exist in the vocabulary
  → Controller returns { suggestions: [...], existing: [...] }
  → JS renders clickable tag pills (green = exists, purple = new)
  → Editor clicks a tag → JS appends it to the field_tags input
```

### API key security

The Anthropic API key is never stored in Drupal's database config table or in `settings.php`. It is stored via the [Key module](https://www.drupal.org/project/key), which encrypts keys at rest using a configurable encryption provider (database, file, or environment variable). In production, use the **File** or **Environment** key provider so the key is outside the web root and outside Drupal's database.

---

## Requirements

- Drupal 10 or 11
- PHP 8.1+
- [`drupal/key`](https://www.drupal.org/project/key) module ≥ 1.17
- An [Anthropic API key](https://console.anthropic.com/) with access to Claude models
- The `node` and `taxonomy` core modules (both enabled by default)

---

## Installation

```bash
# From your Drupal project root
composer require drupal/key cdelhierro/drupal-ai-assistant

# Enable
drush en key drupal_ai_assistant -y
drush cr
```

---

## Configuration

### Step 1: Store your API key

Go to **Admin → Configuration → System → Keys → Add key**:

- **Key name:** `Anthropic API Key` (or any name you'll remember)
- **Key type:** Authentication
- **Key provider:** Configuration (dev) or File (production)
- **Key value:** Your Anthropic API key (`sk-ant-...`)

For production, use the **File** provider and store the key outside the webroot. Set the file path in the Key settings. Never use the Configuration provider in production — it stores the key in the database.

### Step 2: Configure the module

Go to **Admin → Configuration → Content → AI Assistant**.

**API section:**

| Field | Description |
|-------|-------------|
| API key | Select the Key you just created |
| Claude model | `claude-sonnet-4-20250514` is recommended (fast + capable) |
| Max tokens per response | How long the AI responses can be (default: 1024) |
| Test API connection | Sends a minimal request to verify the key works |

**Available models:**

| Model | Speed | Quality | Cost |
|-------|-------|---------|------|
| `claude-sonnet-4-20250514` | Fast | High | Medium |
| `claude-opus-4-20250514` | Slow | Highest | High |
| `claude-haiku-4-5-20251001` | Very fast | Good | Low |

**Enabled content types:**

Check the content types where the AI assistant panel should appear. It's recommended to enable it only for content types with a body field.

**Tag suggester section:**

Set the maximum number of tag suggestions (3–15, default 8) and map each content type to a taxonomy vocabulary. The vocabulary mapping tells the module which terms to look up when checking if a suggested tag already exists.

### Step 3: Set permissions

Go to **Admin → People → Permissions**:

- `Administer AI Assistant` → administrators only (API key management, model selection)
- `Use AI Assistant in node editor` → content editors, authors

---

## Using the editor panel

When editing a node on an enabled content type, an **🤖 AI Assistant** section appears in the sidebar (usually in the right column, after the publishing options).

### Content generator

**Generate from prompt:**
1. Select "Generate from prompt" in the action dropdown
2. Type your prompt (e.g. *"Write a 300-word intro about Drupal headless architecture, professional tone"*)
3. Click **Generate with AI ✨**
4. Wait for the result to appear (typically 2–5 seconds)
5. Click **↩ Replace body** to replace everything, or **+ Append** to add after existing content

**Improve existing body:**
1. Select "Improve existing body"
2. Optionally add instructions in the prompt field (e.g. *"Make it more concise and formal"*)
3. Click **Generate with AI ✨**
4. Review and apply the result

**Other actions** (Summarize, Translate) work the same way — select, click generate, apply.

**Undo:** After applying a result, an undo bar appears below the result panel showing how many previous versions are saved. Click **↩ Undo** to restore the previous body content. Up to 3 undo steps are available.

**Cancelling:** If you click Generate and then change the action before the response arrives, the in-flight request is cancelled automatically (AbortController).

### Tag suggester

1. Make sure your node has a title and/or some body content
2. Click **Suggest tags from content 🏷️**
3. Wait for the suggestions to appear (typically 1–2 seconds)
4. Click any tag pill to add it to the tags field
   - **Green pills (✓):** tag already exists in your vocabulary
   - **Purple pills (+):** new tag that will be created on save
5. Clicked tags are dimmed to show they've been added

### Token usage meter

The small meter at the bottom of the assistant panel tracks how many tokens have been used in the current browser session. It's a rough estimate based on prompt and response lengths divided by 4. This is for awareness only — the meter resets when you reload the page.

---

## Architecture

```
drupal_ai_assistant/
│
├── drupal_ai_assistant.info.yml         # Module metadata, key:key dependency
├── drupal_ai_assistant.module           # hook_form_alter, hook_theme
├── drupal_ai_assistant.services.yml     # Service definitions
├── drupal_ai_assistant.routing.yml      # Admin + 2 AJAX endpoints
├── drupal_ai_assistant.permissions.yml  # 2 permissions
├── drupal_ai_assistant.libraries.yml    # CSS + JS
├── drupal_ai_assistant.links.menu.yml   # Admin menu link
│
├── src/
│   ├── Service/
│   │   ├── AnthropicService.php          # HTTP client: API key, request, logging
│   │   ├── ContentEnhancerService.php    # 5 actions with prompt builders
│   │   └── TagSuggesterService.php       # JSON parsing + vocabulary cross-ref
│   ├── Controller/
│   │   └── AiAssistantController.php     # 2 CSRF-protected AJAX endpoints
│   └── Form/
│       └── AiAssistantSettingsForm.php   # Admin form with Key module integration
│
├── js/ai-assistant.js    # AbortController, undo history, token meter, tag UI
├── css/ai-assistant.css  # Panel, buttons, result, tag pills design system
│
└── config/
    ├── install/drupal_ai_assistant.settings.yml   # Default empty config
    └── schema/drupal_ai_assistant.schema.yml      # Config schema
```

### Service responsibilities

**`AnthropicService`** is a thin HTTP wrapper. It reads the API key from the Key module, sends the request to `api.anthropic.com/v1/messages`, logs token usage, and throws a `\RuntimeException` on failure. It has one public method: `chat(systemPrompt, userMessage, maxTokens): string`. It also has `testConnection()` which sends a minimal request and checks the response.

**`ContentEnhancerService`** is the editorial logic layer. It has a `process(action, prompt, body)` method that uses a `match` expression to route to the appropriate private `build*Message()` method. Each method constructs the user message for Claude. The system prompt sets Claude's role as an HTML content editor. The service also handles `isBundleEnabled()` checks.

**`TagSuggesterService`** is responsible for the full tag suggestion lifecycle: building the prompt, calling Claude, parsing the JSON response (defensively, stripping markdown fences), and querying Drupal's `taxonomy_term` storage to find which suggested tags already exist.

**`AiAssistantController`** handles the two AJAX endpoints (`/api/ai-assistant/generate` and `/api/ai-assistant/suggest-tags`). It validates the CSRF token, validates required parameters, calls the appropriate service, and returns a JSON response. Both endpoints require the `use ai assistant` permission, enforced by the routing.

---

## Security model

### API key storage

The Anthropic API key is retrieved from the Key module at runtime: `$this->keyRepository->getKey($keyId)->getKeyValue()`. It is never logged, never stored in Drupal config, and never sent to the browser. It exists only in memory during the server-side API call.

### CSRF protection

Every AJAX request from the editor panel includes a Drupal CSRF token in two places: the `X-CSRF-Token` header and the request body. The controller validates both via `$this->csrfToken->validate($token, 'ai-assistant')`. A request without a valid token gets a 403 response.

### Permission checks

Both endpoints require the `use ai assistant` permission, enforced at the routing level via `_permission: 'use ai assistant'`. The permission check runs before the controller method is called.

### Content privacy

User content (node titles, body text) is sent to Anthropic's API for processing. Review [Anthropic's privacy policy](https://www.anthropic.com/privacy) and [data processing agreement](https://www.anthropic.com/legal/dpa) before enabling this module on sites with sensitive or confidential content.

### Rate limiting

The module does not implement rate limiting. For high-traffic editorial teams, consider adding rate limiting at the Nginx/Apache level for the `/api/ai-assistant/` paths, or implementing a token budget per user via a custom middleware service.

---

## Extending with custom actions

Adding a new action requires three changes.

### 1. Add the message builder to `ContentEnhancerService`

```php
// Action ID: expand_outline
// Method name: buildExpandOutlineMessage (camelCase)
private function buildExpandOutlineMessage(string $body): string {
  $strippedBody = strip_tags($body);

  return <<<MSG
The following is a rough outline. Expand it into a full, well-structured
article with proper HTML formatting. Add relevant examples and explanations
for each point.

Outline:
{$strippedBody}

Return only the expanded HTML content. No preamble.
MSG;
}
```

### 2. Add the match arm in `process()`

```php
$userMessage = match ($action) {
  'generate'      => $this->buildGenerateMessage($prompt),
  'improve'       => $this->buildImproveMessage($body, $prompt),
  'summarize'     => $this->buildSummarizeMessage($body),
  'translate_es'  => $this->buildTranslateMessage($body, 'Spanish'),
  'translate_en'  => $this->buildTranslateMessage($body, 'English'),
  'expand_outline' => $this->buildExpandOutlineMessage($body), // ← new
  default         => throw new \InvalidArgumentException("Unknown action: $action"),
};
```

### 3. Add the option in `hook_form_alter`

In `drupal_ai_assistant.module`, find the `#options` array for the action select:

```php
'#options' => [
  'generate'       => t('✍️ Generate from prompt'),
  'improve'        => t('✨ Improve existing body'),
  'summarize'      => t('📝 Summarize'),
  'translate_es'   => t('🇪🇸 Translate to Spanish'),
  'translate_en'   => t('🇬🇧 Translate to English'),
  'expand_outline' => t('📋 Expand outline'),  // ← new
],
```

---

## Adding a new tag suggestion vocabulary

The module maps content type bundles to taxonomy vocabularies in the admin settings. If you want programmatic control, the config key is:

```
drupal_content_validator.settings.bundle_vocabularies.{bundle} = {vocabulary_id}
```

```bash
# Set the vocabulary for a bundle via Drush
drush config:set drupal_ai_assistant.settings \
  "bundle_vocabularies.article" "tags"
```

To add a vocabulary cross-reference for a new vocabulary in the `TagSuggesterService`:

```php
// The vocabulary machine name is read from config
$vocabulary = $config->get("bundle_vocabularies.$bundle") ?? 'tags';

// The term lookup uses entity storage
$terms = $storage->loadByProperties([
  'vid'  => $vocabulary,
  'name' => $name,
]);
```

No code changes are needed — just update the config via the admin form or Drush.

---

## API reference

### POST `/api/ai-assistant/generate`

Generates or transforms content using Claude.

**Headers:**
```
Content-Type: application/json
X-CSRF-Token: {drupal_csrf_token}
```

**Request body:**
```json
{
  "token":  "csrf-token-value",
  "action": "generate | improve | summarize | translate_es | translate_en",
  "prompt": "Your prompt text (required for 'generate')",
  "body":   "Existing HTML content (required for improve/summarize/translate)"
}
```

**Success response:**
```json
{
  "success": true,
  "content": "<p>Generated HTML content...</p>",
  "action":  "generate"
}
```

**Error response:**
```json
{
  "success": false,
  "error":   "Error message"
}
```

### POST `/api/ai-assistant/suggest-tags`

Suggests taxonomy tags for the current content.

**Request body:**
```json
{
  "token":  "csrf-token-value",
  "title":  "Node title",
  "body":   "Node body HTML",
  "bundle": "article"
}
```

**Success response:**
```json
{
  "success":     true,
  "suggestions": ["Drupal", "Headless CMS", "GraphQL", "Next.js"],
  "existing":    ["Drupal", "GraphQL"]
}
```

---

## Token usage and costs

As a rough guide for planning (prices as of 2025, check [Anthropic's pricing page](https://www.anthropic.com/pricing) for current rates):

| Action | Typical tokens | Notes |
|--------|---------------|-------|
| Generate 300-word article | ~400 input + 600 output | Depends on prompt length |
| Improve existing 500-word body | ~800 input + 600 output | Input includes current content |
| Summarize 1000-word article | ~1200 input + 200 output | Output is short |
| Translate 500-word body | ~700 input + 600 output | Similar length output |
| Suggest 8 tags | ~500 input + 50 output | Output is just a JSON array |

To control costs, reduce the `max_tokens` setting in the admin form. A setting of 512 tokens limits output to roughly 380 words, which is sufficient for most editorial use cases. Use `claude-haiku-4-5-20251001` for the cheapest option.

---

## FAQ

**Q: The "Test API connection" button says it failed. What should I check?**
Verify the Key module has the correct API key value. Check that your Drupal server can make outbound HTTPS requests to `api.anthropic.com`. On some hosting environments outbound requests are blocked — check with your host. Also verify your Anthropic account has available credits.

**Q: The AI assistant panel doesn't appear on my content type. Why?**
Go to the module settings and make sure the content type is checked under "Enabled content types". Also verify the editing user has the `use ai assistant` permission.

**Q: Generated content has markdown formatting instead of HTML.**
The system prompt explicitly instructs Claude to return clean HTML. If you're seeing markdown (asterisks, backticks), try switching to a more capable model like `claude-sonnet-4-20250514`. Haiku occasionally ignores formatting instructions.

**Q: Clicking a suggested tag doesn't add it to the Tags field.**
The tag JS looks for an input matching `.field--name-field-tags input[type="text"]` or `input[name*="field_tags"]`. If your tags field has a different machine name, you'll need to update the `addTagToField()` function in `js/ai-assistant.js` with the correct selector.

**Q: Can I use a different AI provider (OpenAI, Mistral, etc.)?**
The `AnthropicService` class is a thin wrapper — you can replace it with a different HTTP client. The `ContentEnhancerService` and `TagSuggesterService` depend on it only via the `chat(systemPrompt, userMessage, maxTokens): string` interface. To swap providers, create a new service class implementing the same method signature and update the service definition in `drupal_ai_assistant.services.yml`.

**Q: Is user content sent to Anthropic even for the Summarize action?**
Yes. All content sent to Claude (generate, improve, summarize, translate, tags) passes through Anthropic's API. Review their data processing terms before using this module on sites with confidential content.

---

## Author

**Carlos Del Hierro** — Drupal Senior Developer
🌐 [carlosdelhierro.dev](https://www.carlosdelhierro.dev)
💼 [LinkedIn](https://www.linkedin.com/in/carlosdelhierrodev)
🐙 [GitHub](https://github.com/cdelhierro5)

---

## License

GPL-2.0-or-later
