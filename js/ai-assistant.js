/**
 * @file
 * AI Assistant — node editor integration.
 *
 * Improvements:
 *  - AbortController: cancels in-flight requests when action changes
 *  - Undo history: last 3 body states before AI replacement
 *  - Live token usage meter
 *  - Animated loading state with token counter
 *  - Redesigned tag UI with hover effects
 */

(function (Drupal, drupalSettings, once) {
  'use strict';

  // ── State ──────────────────────────────────────────────────────────────────

  const state = {
    abortController: null,
    bodyHistory: [],       // undo stack (max 3)
    sessionTokens: 0,
    sessionLimit: 10000,
  };

  // ── Utilities ──────────────────────────────────────────────────────────────

  function getBodyValue() {
    if (window.Drupal?.editors?.ckeditor5) {
      const el = document.querySelector('.ck-editor__editable');
      if (el?.ckeditorInstance) return el.ckeditorInstance.getData();
    }
    return document.querySelector('textarea[data-drupal-selector="edit-body-0-value"]')?.value ?? '';
  }

  function setBodyValue(html) {
    // Save to undo history first
    const current = getBodyValue();
    if (current.trim()) {
      state.bodyHistory = [current, ...state.bodyHistory].slice(0, 3);
      updateUndoBar();
    }

    if (window.Drupal?.editors?.ckeditor5) {
      const el = document.querySelector('.ck-editor__editable');
      if (el?.ckeditorInstance) { el.ckeditorInstance.setData(html); return; }
    }
    const ta = document.querySelector('textarea[data-drupal-selector="edit-body-0-value"]');
    if (ta) ta.value = html;
  }

  function getTitleValue() {
    return document.querySelector('input[data-drupal-selector="edit-title-0-value"]')?.value ?? '';
  }

  function getBundle() {
    const match = document.querySelector('form.node-form')
      ?.id?.match(/node-(\w+)-(edit|add)-form/);
    return match ? match[1] : '';
  }

  async function apiFetch(url, body, signal) {
    const { csrfToken } = drupalSettings.aiAssistant;
    const res = await fetch(url, {
      method: 'POST',
      signal,
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
      body: JSON.stringify({ ...body, token: csrfToken }),
    });
    return res.json();
  }

  // ── Token usage meter ──────────────────────────────────────────────────────

  function addTokensUsed(count) {
    state.sessionTokens += count;
    const meter = document.getElementById('ai-usage-fill');
    const label = document.getElementById('ai-usage-label');
    if (meter) meter.style.width = `${Math.min(100, (state.sessionTokens / state.sessionLimit) * 100)}%`;
    if (label) label.textContent = `${state.sessionTokens.toLocaleString()} / ${state.sessionLimit.toLocaleString()}`;
  }

  // ── Undo bar ───────────────────────────────────────────────────────────────

  function updateUndoBar() {
    const bar = document.getElementById('ai-undo-bar');
    if (!bar) return;
    if (state.bodyHistory.length > 0) {
      bar.classList.add('visible');
      bar.querySelector('.ai-undo-count').textContent =
        Drupal.t('@n previous version(s)', { '@n': state.bodyHistory.length });
    } else {
      bar.classList.remove('visible');
    }
  }

  function undoLastReplace() {
    if (!state.bodyHistory.length) return;
    const prev = state.bodyHistory.shift();
    updateUndoBar();
    if (window.Drupal?.editors?.ckeditor5) {
      const el = document.querySelector('.ck-editor__editable');
      if (el?.ckeditorInstance) { el.ckeditorInstance.setData(prev); return; }
    }
    const ta = document.querySelector('textarea[data-drupal-selector="edit-body-0-value"]');
    if (ta) ta.value = prev;
  }

  // ── Content generator behavior ─────────────────────────────────────────────

  Drupal.behaviors.aiAssistantGenerator = {
    attach(context) {
      const btn = once('ai-generate', '#ai-assistant-generate-btn', context)[0];
      if (!btn) return;

      const { generateUrl } = drupalSettings.aiAssistant;
      const resultEl  = document.getElementById('ai-assistant-result');
      const statusEl  = document.getElementById('ai-assistant-status');
      const undoBar   = document.getElementById('ai-undo-bar');

      // Undo button
      undoBar?.querySelector('.ai-undo-btn')?.addEventListener('click', undoLastReplace);

      btn.addEventListener('click', async () => {
        // Cancel previous request if still in flight
        state.abortController?.abort();
        state.abortController = new AbortController();

        const action = document.getElementById('ai-assistant-action')?.value ?? 'generate';
        const prompt = document.getElementById('ai-assistant-prompt')?.value ?? '';
        const body   = getBodyValue();

        if (action === 'generate' && !prompt.trim()) {
          alert(Drupal.t('Please enter a prompt first.'));
          return;
        }
        if (['improve','summarize','translate_es','translate_en'].includes(action) && !body.trim()) {
          alert(Drupal.t('The body field is empty. Add content first.'));
          return;
        }

        // Show loading
        btn.disabled = true;
        btn.dataset.orig = btn.textContent;
        btn.textContent = Drupal.t('Generating… ⏳');
        resultEl.classList.add('hidden');
        statusEl.classList.add('visible');

        // Animate token counter during loading
        let fakeTokens = 0;
        const tokenInterval = setInterval(() => {
          fakeTokens += Math.floor(Math.random() * 25) + 5;
          const badge = statusEl.querySelector('.ai-token-badge');
          if (badge) badge.textContent = `~${fakeTokens} tokens`;
        }, 120);

        try {
          const data = await apiFetch(
            generateUrl,
            { action, prompt, body },
            state.abortController.signal
          );

          clearInterval(tokenInterval);
          statusEl.classList.remove('visible');

          if (!data.success) throw new Error(data.error);

          // Approx real tokens
          const estimatedTokens = Math.floor((prompt.length + (data.content?.length ?? 0)) / 4);
          addTokensUsed(estimatedTokens);

          // Render result
          resultEl.innerHTML = `
            <div class="ai-result-header">
              <span>✨ ${Drupal.t('AI generated content')}</span>
              <div class="ai-result-actions">
                <button type="button" class="ai-assistant-btn ai-assistant-btn--apply" id="ai-apply-btn">
                  ↩ ${Drupal.t('Replace body')}
                </button>
                <button type="button" class="ai-assistant-btn ai-assistant-btn--append" id="ai-append-btn">
                  + ${Drupal.t('Append')}
                </button>
              </div>
            </div>
            <div class="ai-result-preview">${data.content}</div>
            <div class="ai-undo-bar" id="ai-undo-bar">
              <span class="ai-undo-count"></span>
              <button type="button" class="ai-undo-btn">↩ ${Drupal.t('Undo')}</button>
            </div>
          `;
          resultEl.classList.remove('hidden');

          resultEl.querySelector('#ai-apply-btn')?.addEventListener('click', () => {
            setBodyValue(data.content);
            resultEl.classList.add('hidden');
          });
          resultEl.querySelector('#ai-append-btn')?.addEventListener('click', () => {
            const cur = getBodyValue();
            setBodyValue(cur + '\n' + data.content);
            resultEl.classList.add('hidden');
          });
          resultEl.querySelector('.ai-undo-btn')?.addEventListener('click', undoLastReplace);

        } catch (err) {
          clearInterval(tokenInterval);
          statusEl.classList.remove('visible');
          if (err.name === 'AbortError') return; // Cancelled by new request

          resultEl.innerHTML = `<p class="ai-assistant-error">❌ ${err.message}</p>`;
          resultEl.classList.remove('hidden');
        } finally {
          btn.disabled = false;
          btn.textContent = btn.dataset.orig || Drupal.t('Generate with AI ✨');
        }
      });
    },
  };

  // ── Tag suggester behavior ─────────────────────────────────────────────────

  Drupal.behaviors.aiAssistantTagSuggester = {
    attach(context) {
      const btn = once('ai-suggest-tags', '#ai-assistant-suggest-tags-btn', context)[0];
      if (!btn) return;

      const { suggestTagsUrl } = drupalSettings.aiAssistant;
      const resultEl = document.getElementById('ai-assistant-tags-result');

      btn.addEventListener('click', async () => {
        const title  = getTitleValue();
        const body   = getBodyValue();
        const bundle = getBundle();

        if (!title.trim() && !body.trim()) {
          alert(Drupal.t('Add a title or body content before suggesting tags.'));
          return;
        }

        btn.disabled = true;
        btn.textContent = Drupal.t('Analysing content… ⏳');
        resultEl.classList.add('hidden');

        try {
          const data = await apiFetch(suggestTagsUrl, { title, body, bundle });

          if (!data.success) throw new Error(data.error);

          addTokensUsed(Math.floor((title.length + body.length) / 4 + 80));

          const { suggestions, existing } = data;

          const tagBtns = suggestions.map(tag => {
            const isExist = existing.includes(tag);
            return `
              <button type="button"
                class="ai-tag-btn ${isExist ? 'ai-tag-btn--existing' : 'ai-tag-btn--new'}"
                data-tag="${tag}"
                title="${isExist ? Drupal.t('Already in vocabulary') : Drupal.t('New tag')}">
                ${tag} ${isExist ? '✓' : '+'}
              </button>`;
          }).join('');

          resultEl.innerHTML = `
            <div class="ai-tags-list">${tagBtns}</div>
            <div class="ai-tags-legend">
              <span class="ai-tag-btn ai-tag-btn--existing" style="pointer-events:none">${Drupal.t('In vocabulary')}</span>
              <span class="ai-tag-btn ai-tag-btn--new" style="pointer-events:none">${Drupal.t('New tag')}</span>
            </div>
          `;
          resultEl.classList.remove('hidden');

          resultEl.querySelectorAll('.ai-tag-btn[data-tag]').forEach(tagBtn => {
            tagBtn.addEventListener('click', () => {
              addTagToField(tagBtn.dataset.tag);
              tagBtn.disabled = true;
            });
          });

        } catch (err) {
          resultEl.innerHTML = `<p class="ai-assistant-error">❌ ${err.message}</p>`;
          resultEl.classList.remove('hidden');
        } finally {
          btn.disabled = false;
          btn.textContent = Drupal.t('Suggest tags from content 🏷️');
        }
      });
    },
  };

  // ── Add tag to field ───────────────────────────────────────────────────────

  function addTagToField(tag) {
    const tagsInput = document.querySelector(
      'input[data-drupal-selector*="field-tags"], ' +
      'input[name*="field_tags"], ' +
      '.field--name-field-tags input[type="text"]'
    );
    if (!tagsInput) {
      alert(Drupal.t('Tags field not found. Ensure your content type has a "field_tags" taxonomy field.'));
      return;
    }
    const cur = tagsInput.value.trim();
    tagsInput.value = cur ? `${cur}, ${tag}` : tag;
    tagsInput.dispatchEvent(new Event('change', { bubbles: true }));
  }

})(Drupal, drupalSettings, once);
