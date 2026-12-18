<?php
/**
 * includes/event-poster-ui.php
 *
 * Shared Event Poster upload UI matching includes/floorplan-ui.php:
 * - File chooser button + selected filename pill with Verify Preview & Remove (X)
 * - Live inline image verification preview + Ready pill + Fullscreen Lightbox modal
 * - Supports both Create Proposal (fresh upload) and Edit Proposal (existing saved poster)
 */
$epExistingUrl = isset($existingPosterUrl) ? trim((string)$existingPosterUrl) : '';
$epEditable = isset($posterEditable) ? (bool)$posterEditable : true;
$epExistingName = $epExistingUrl !== '' ? basename(parse_url($epExistingUrl, PHP_URL_PATH) ?: 'Uploaded Event Poster') : '';
if ($epExistingName === 'document-download.php' && !empty($activity['poster_path'])) {
    $epExistingName = basename((string)$activity['poster_path']);
}
?>
<input type="hidden" name="remove_poster" id="ep_remove_poster" value="0">
<input type="hidden" id="has_existing_poster_file" value="<?= $epExistingUrl !== '' ? '1' : '0' ?>">

<div class="fp-upload-card" id="epUploadCard" style="margin-top:4px; padding:14px 16px; background:var(--bg-base, #f8fafc); border:1px solid var(--border, #e2e8f0); border-radius:8px;">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:6px;">
    <label for="f1_poster_file" style="font-weight:700; font-size:0.92rem; color:var(--text-main, #1e293b); cursor:pointer; display:inline-flex; align-items:center; gap:6px;">
      🖼️ Event Poster <span style="font-size:0.8rem; font-weight:400; color:var(--text-muted, #64748b);">(Optional)</span>
    </label>
    <span style="font-size:0.78rem; color:var(--text-muted, #64748b);">Supported formats: JPG, PNG, WEBP, GIF</span>
  </div>
  <p style="font-size:0.82rem; color:var(--text-muted, #64748b); margin:0 0 10px 0; line-height:1.45;">
    Optional: Upload a promotional event poster image. Videos are not allowed.
  </p>

  <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
    <input type="file" name="poster_file" id="f1_poster_file" accept=".jpg,.jpeg,.png,.webp,.gif,image/jpeg,image/png,image/webp,image/gif" style="display:none;" onchange="handlePosterFileSelect(this)" <?= $epEditable ? '' : 'disabled' ?>>
    <?php if ($epEditable): ?>
      <label for="f1_poster_file" class="btn btn-outline btn-sm" style="cursor:pointer; display:inline-flex; align-items:center; gap:6px; margin:0; padding:6px 14px; font-weight:600;">
        📎 Choose Poster File
      </label>
    <?php endif; ?>
    <div id="ep-selected-file-info" style="display:<?= $epExistingUrl !== '' ? 'inline-flex' : 'none' ?>; align-items:center; gap:8px; font-size:0.85rem; color:var(--text-main, #334155); background:var(--bg-card, #ffffff); border:1px solid var(--border, #cbd5e1); padding:4px 10px; border-radius:6px;">
      <span id="ep-selected-filename" style="font-weight:600; max-width:260px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;"><?= htmlspecialchars($epExistingName) ?></span>
      <button type="button" onclick="openPosterLightbox()" class="btn btn-outline btn-xs" style="padding:2px 8px; font-size:0.75rem; font-weight:600;">🔍 Verify Preview</button>
      <?php if ($epEditable): ?>
        <button type="button" onclick="clearSelectedPosterFile()" style="background:none; border:none; color:#ef4444; font-weight:700; cursor:pointer; padding:0 4px; font-size:0.95rem;" title="Remove poster" aria-label="Remove poster">✕</button>
      <?php endif; ?>
    </div>
  </div>
  <span class="field-error" id="e_poster_file">Invalid poster format or size exceeds limit.</span>

  <!-- Live Uploaded Event Poster Verification Preview -->
  <div id="ep-upload-preview-wrap" style="display:<?= $epExistingUrl !== '' ? 'block' : 'none' ?>; margin-top:14px; padding:14px; background:var(--bg-card, #ffffff); border:1px solid var(--border, #cbd5e1); border-radius:10px;">
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px; flex-wrap:wrap; gap:8px;">
      <div style="font-size:0.84rem; font-weight:700; color:var(--text-main, #0f172a); display:flex; align-items:center; gap:6px;">
        <span>🖼️ Uploaded Event Poster Preview</span>
        <span style="font-size:0.75rem; font-weight:500; color:#15803d; background:#dcfce7; padding:2px 8px; border-radius:999px;">Ready for Verification</span>
      </div>
      <button type="button" class="btn btn-outline btn-xs" onclick="openPosterLightbox()" style="font-size:0.76rem; padding:3px 10px;">🔍 Fullscreen Preview</button>
    </div>
    <div style="text-align:center; background:var(--bg-base, #f8fafc); border:1px dashed var(--border, #cbd5e1); border-radius:8px; padding:12px; overflow:hidden;">
      <img id="ep-live-preview-img" src="<?= htmlspecialchars($epExistingUrl) ?>" alt="Uploaded Event Poster Preview" style="display:<?= $epExistingUrl !== '' ? 'block' : 'none' ?>; max-width:100%; max-height:380px; object-fit:contain; border-radius:6px; margin:0 auto; cursor:zoom-in;" onclick="openPosterLightbox()">
    </div>
    <div style="font-size:0.76rem; color:var(--text-muted, #64748b); margin-top:8px; text-align:center;">
      Please inspect the preview above to verify the accuracy and quality of your uploaded event poster.
    </div>
  </div>

  <!-- Fullscreen Lightbox Modal for Event Poster Verification -->
  <div id="ep-preview-lightbox" style="display:none; position:fixed; inset:0; background:rgba(15, 23, 42, 0.82); z-index:9999; align-items:center; justify-content:center; padding:24px;" onclick="if(event.target===this)closePosterLightbox()">
    <div style="background:var(--bg-card, #ffffff); border-radius:14px; max-width:960px; width:100%; max-height:90vh; display:flex; flex-direction:column; overflow:hidden; box-shadow:0 25px 50px -12px rgba(0,0,0,0.45);">
      <div style="padding:14px 20px; border-bottom:1px solid var(--border, #e2e8f0); display:flex; justify-content:space-between; align-items:center;">
        <strong style="font-size:0.95rem; color:var(--text-main, #0f172a);">🖼️ Event Poster Fullscreen Preview</strong>
        <button type="button" onclick="closePosterLightbox()" style="background:none; border:none; font-size:1.2rem; cursor:pointer; color:var(--text-muted, #64748b);">✕</button>
      </div>
      <div style="padding:20px; overflow:auto; text-align:center; background:#0f172a; flex:1; display:flex; align-items:center; justify-content:center;">
        <img id="ep-lightbox-img" src="<?= htmlspecialchars($epExistingUrl) ?>" alt="Event Poster Full Preview" style="max-width:100%; max-height:75vh; object-fit:contain; border-radius:6px;">
      </div>
    </div>
  </div>
</div>

<script>
let epCurrentPreviewUrl = <?= json_encode($epExistingUrl) ?>;
let epIsObjectUrl = false;

function handlePosterFileSelect(input) {
  const infoWrap = document.getElementById('ep-selected-file-info');
  const nameEl = document.getElementById('ep-selected-filename');
  const previewWrap = document.getElementById('ep-upload-preview-wrap');
  const previewImg = document.getElementById('ep-live-preview-img');
  const removeFlag = document.getElementById('ep_remove_poster');
  const errEl = document.getElementById('e_poster_file');

  if (epIsObjectUrl && epCurrentPreviewUrl) {
    try { URL.revokeObjectURL(epCurrentPreviewUrl); } catch (e) {}
  }

  if (input && input.files && input.files[0]) {
    const file = input.files[0];
    const allowedExt = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
    const ext = (file.name.split('.').pop() || '').toLowerCase();
    if (!allowedExt.includes(ext)) {
      if (errEl) {
        errEl.textContent = 'Unsupported format. Please choose JPG, PNG, WEBP, or GIF.';
        errEl.style.display = 'block';
      }
      input.value = '';
      return;
    }
    if (errEl) errEl.style.display = 'none';
    if (removeFlag) removeFlag.value = '0';

    epCurrentPreviewUrl = URL.createObjectURL(file);
    epIsObjectUrl = true;

    if (nameEl) nameEl.textContent = file.name;
    if (infoWrap) infoWrap.style.display = 'inline-flex';
    if (previewWrap) previewWrap.style.display = 'block';
    if (previewImg) {
      previewImg.src = epCurrentPreviewUrl;
      previewImg.style.display = 'block';
    }
  }
}

function clearSelectedPosterFile() {
  const input = document.getElementById('f1_poster_file');
  const infoWrap = document.getElementById('ep-selected-file-info');
  const nameEl = document.getElementById('ep-selected-filename');
  const previewWrap = document.getElementById('ep-upload-preview-wrap');
  const previewImg = document.getElementById('ep-live-preview-img');
  const removeFlag = document.getElementById('ep_remove_poster');

  if (epIsObjectUrl && epCurrentPreviewUrl) {
    try { URL.revokeObjectURL(epCurrentPreviewUrl); } catch (e) {}
  }
  epCurrentPreviewUrl = '';
  epIsObjectUrl = false;

  if (input) input.value = '';
  if (removeFlag) removeFlag.value = '1';
  if (nameEl) nameEl.textContent = '';
  if (infoWrap) infoWrap.style.display = 'none';
  if (previewWrap) previewWrap.style.display = 'none';
  if (previewImg) {
    previewImg.src = '';
    previewImg.style.display = 'none';
  }
}

function openPosterLightbox() {
  if (!epCurrentPreviewUrl) return;
  const modal = document.getElementById('ep-preview-lightbox');
  const img = document.getElementById('ep-lightbox-img');
  if (!modal || !img) return;
  img.src = epCurrentPreviewUrl;
  modal.style.display = 'flex';
}

function closePosterLightbox() {
  const modal = document.getElementById('ep-preview-lightbox');
  if (modal) modal.style.display = 'none';
}
</script>
