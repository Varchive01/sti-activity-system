<?php
/**
 * Shared Dual Event Poster Studio Widget (Generate with AI + Upload Own Poster)
 * Expects optional variables from parent form:
 *   - $posterEditable (bool, defaults to true)
 *   - $existingPosterUrl (string, optional)
 */
$isPosterEditable = isset($posterEditable) ? (bool)$posterEditable : true;
$posterReadonlyAttr = $isPosterEditable ? '' : 'disabled';
$currentPosterUrl = $existingPosterUrl ?? '';
?>
<div class="form-group col-span-2" id="posterStudioWrapper">
  <label class="form-label">Event Poster <span style="font-size:0.85em; font-weight:normal; color:var(--text-muted);">(Optional)</span></label>

  <?php if (!empty($currentPosterUrl)): ?>
    <div class="poster-current-banner">
      <div class="poster-current-info">
        <span class="poster-current-badge">Saved Poster</span>
        <a href="<?= htmlspecialchars($currentPosterUrl) ?>" target="_blank" class="btn btn-outline btn-sm">View Current Poster</a>
      </div>
      <small style="color: var(--text-muted);">Choose AI generation or upload a new image below to replace the saved poster.</small>
    </div>
  <?php endif; ?>

  <div class="poster-studio-grid <?= !$isPosterEditable ? 'is-disabled' : '' ?>">
    <!-- Option 1: Generate with AI -->
    <div class="poster-studio-card" id="posterAiCard">
      <div class="poster-card-header">
        <span class="poster-card-icon">✨</span>
        <div>
          <div class="poster-card-title">Generate with AI</div>
          <div class="poster-card-sub">Automatically designs a poster from your Activity Title &amp; details</div>
        </div>
      </div>

      <div id="posterAiTitleIndicator" class="poster-ai-title-indicator is-empty">
        <span class="poster-ai-ind-label">Generating poster for:</span>
        <strong id="posterAiTitleValue">Enter an Activity Title above first</strong>
      </div>

      <div class="poster-ai-controls">
        <label for="posterAiPrompt" class="poster-ai-opt-label">Optional Style / Theme Notes</label>
        <input type="text" id="posterAiPrompt" class="form-control poster-ai-style-input" placeholder="e.g., minimalist blue and yellow, futuristic, formal" <?= $posterReadonlyAttr ?>>
        <button type="button" id="posterAiGenerateBtn" class="btn btn-primary btn-sm poster-ai-gen-btn" <?= $posterReadonlyAttr ?>>
          <span>✨ Generate</span>
        </button>
      </div>

      <!-- 0-100% Generation Progress -->
      <div id="posterAiProgressWrap" class="poster-progress-wrap" style="display:none;">
        <div class="poster-progress-head">
          <span id="posterAiProgressText">Generating poster with AI...</span>
          <strong id="posterAiProgressPct">0%</strong>
        </div>
        <div class="poster-progress-track">
          <div id="posterAiProgressBar" class="poster-progress-fill" style="width:0%;"></div>
        </div>
      </div>

      <!-- AI Preview Card -->
      <div id="posterAiPreviewCard" class="poster-ai-preview" style="display:none;">
        <div class="poster-ai-thumb-wrap">
          <img id="posterAiPreviewImg" src="" alt="AI Generated Event Poster Preview">
        </div>
        <div class="poster-ai-actions">
          <button type="button" id="posterAiRegenBtn" class="btn btn-outline btn-sm" <?= $posterReadonlyAttr ?>>🔄 Regenerate</button>
          <button type="button" id="posterAiUseBtn" class="btn btn-primary btn-sm" <?= $posterReadonlyAttr ?>>✅ Use Poster</button>
        </div>
      </div>
      <div id="posterAiError" class="poster-inline-error" style="display:none;"></div>
    </div>

    <!-- Option 2: Upload Own Poster -->
    <div class="poster-studio-card" id="posterUploadCard">
      <div class="poster-card-header">
        <span class="poster-card-icon">☁️</span>
        <div>
          <div class="poster-card-title">Upload Own Poster</div>
          <div class="poster-card-sub">JPG, PNG, WEBP, GIF up to 10MB</div>
        </div>
      </div>

      <!-- Drag & Drop Area -->
      <div id="posterDropZone" class="poster-dropzone <?= !$isPosterEditable ? 'is-disabled' : '' ?>" tabindex="<?= $isPosterEditable ? '0' : '-1' ?>" role="button" aria-label="Upload Own Poster">
        <input type="file" name="poster_file" id="f1_poster_file" class="poster-file-input-hidden" accept=".jpg,.jpeg,.png,.webp,.gif,image/jpeg,image/png,image/webp,image/gif" <?= $posterReadonlyAttr ?>>
        <div class="poster-dropzone-content">
          <svg class="poster-cloud-icon" width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"></path>
            <polyline points="12 12 12 18"></polyline>
            <polyline points="9.5 14.5 12 12 14.5 14.5"></polyline>
          </svg>
          <div class="poster-dropzone-text">Drag &amp; drop your file here or <span class="poster-browse-link">browse</span></div>
          <div class="poster-dropzone-hint">(JPEG, PNG up to 10MB)</div>
        </div>
      </div>

      <!-- Active Upload / Selected File Progress & Trash Control -->
      <div id="posterUploadStatusCard" class="poster-upload-status" style="display:none;">
        <div class="poster-upload-row">
          <img id="posterSelectedThumb" class="poster-selected-thumb" src="" alt="Selected Poster">
          <div class="poster-upload-meta">
            <div class="poster-upload-filename-row">
              <span id="posterUploadStatusText" class="poster-upload-filename">Uploading poster.png</span>
              <span id="posterUploadPct" class="poster-upload-pct">100%</span>
            </div>
            <div class="poster-progress-track">
              <div id="posterUploadProgressBar" class="poster-progress-fill poster-progress-success" style="width:0%;"></div>
            </div>
          </div>
          <?php if ($isPosterEditable): ?>
            <button type="button" id="posterClearBtn" class="poster-trash-btn" title="Remove / Cancel Poster" aria-label="Remove or cancel poster">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="3 6 5 6 21 6"></polyline>
                <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                <line x1="10" y1="11" x2="10" y2="17"></line>
                <line x1="14" y1="11" x2="14" y2="17"></line>
              </svg>
            </button>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>

  <span class="field-error" id="e_poster_file">Invalid poster format or size exceeds limit.</span>
</div>
