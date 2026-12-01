/**
 * STI-ARMES Event Poster Studio
 * Powers dual AI Poster Generation (Gemini) + Drag-and-Drop File Upload
 * while binding the final selected image directly into #f1_poster_file.
 */
(function (window, document) {
  'use strict';

  var MAX_POSTER_BYTES = 10 * 1024 * 1024; // 10 MB

  function getBaseUrl() {
    var meta = document.querySelector('meta[name="base-url"]');
    return meta ? meta.getAttribute('content').replace(/\/$/, '') : '';
  }

  function dataUrlToFile(dataUrl, filename, mimeType) {
    var parts = dataUrl.split(',');
    var mime = mimeType || (parts[0].match(/:(.*?);/) || [])[1] || 'image/png';
    var bin = atob(parts[1]);
    var len = bin.length;
    var u8 = new Uint8Array(len);
    for (var i = 0; i < len; i++) {
      u8[i] = bin.charCodeAt(i);
    }
    return new File([u8], filename, { type: mime });
  }

  function setPosterInputFile(fileInput, file) {
    if (!fileInput || !file) return false;
    try {
      var dt = new DataTransfer();
      dt.items.add(file);
      fileInput.files = dt.files;
      fileInput.dispatchEvent(new Event('change', { bubbles: true }));
      return true;
    } catch (err) {
      return false;
    }
  }

  function clearPosterInputFile(fileInput) {
    if (!fileInput) return;
    try {
      var dt = new DataTransfer();
      fileInput.files = dt.files;
    } catch (err) {
      fileInput.value = '';
    }
    fileInput.dispatchEvent(new Event('change', { bubbles: true }));
  }

  function initPosterStudio() {
    var fileInput = document.getElementById('f1_poster_file');
    var dropZone = document.getElementById('posterDropZone');
    var uploadStatusCard = document.getElementById('posterUploadStatusCard');
    var uploadStatusText = document.getElementById('posterUploadStatusText');
    var uploadPct = document.getElementById('posterUploadPct');
    var uploadBar = document.getElementById('posterUploadProgressBar');
    var selectedThumb = document.getElementById('posterSelectedThumb');
    var clearBtn = document.getElementById('posterClearBtn');

    var aiPrompt = document.getElementById('posterAiPrompt');
    var aiTitleIndicator = document.getElementById('posterAiTitleIndicator');
    var aiTitleValue = document.getElementById('posterAiTitleValue');
    var aiGenBtn = document.getElementById('posterAiGenerateBtn');
    var aiRegenBtn = document.getElementById('posterAiRegenBtn');
    var aiUseBtn = document.getElementById('posterAiUseBtn');
    var aiProgressWrap = document.getElementById('posterAiProgressWrap');
    var aiProgressText = document.getElementById('posterAiProgressText');
    var aiProgressPct = document.getElementById('posterAiProgressPct');
    var aiProgressBar = document.getElementById('posterAiProgressBar');
    var aiPreviewCard = document.getElementById('posterAiPreviewCard');
    var aiPreviewImg = document.getElementById('posterAiPreviewImg');
    var aiError = document.getElementById('posterAiError');

    if (!fileInput || !dropZone) return;

    function getTitleInput() {
      return document.getElementById('f1_title') || document.querySelector('[name="title"]');
    }

    function syncTitleIndicator() {
      if (!aiTitleIndicator || !aiTitleValue) return;
      var titleEl = getTitleInput();
      var titleText = (titleEl && titleEl.value ? titleEl.value : '').trim();
      if (titleText) {
        aiTitleIndicator.classList.remove('is-empty');
        aiTitleValue.textContent = titleText;
        if (aiError && aiError.dataset.reason === 'missing_title') {
          aiError.style.display = 'none';
          delete aiError.dataset.reason;
        }
      } else {
        aiTitleIndicator.classList.add('is-empty');
        aiTitleValue.textContent = 'Enter an Activity Title above first';
      }
    }

    var titleField = getTitleInput();
    if (titleField) {
      ['input', 'change'].forEach(function (evt) {
        titleField.addEventListener(evt, syncTitleIndicator);
      });
    }
    syncTitleIndicator();

    var lastGenerated = null;
    var uploadTimer = null;
    var aiTimer = null;

    function showSelectedFileProgress(file, previewSrc, isAiSelected) {
      if (!uploadStatusCard) return;
      clearInterval(uploadTimer);

      uploadStatusCard.style.display = 'block';
      if (selectedThumb && previewSrc) {
        selectedThumb.src = previewSrc;
      } else if (selectedThumb && file) {
        var reader = new FileReader();
        reader.onload = function (ev) { selectedThumb.src = ev.target.result; };
        reader.readAsDataURL(file);
      }

      var prefix = isAiSelected ? 'Ready (AI): ' : 'Uploading ';
      uploadStatusText.textContent = prefix + file.name;
      uploadPct.textContent = '0%';
      uploadBar.style.width = '0%';

      var pct = 0;
      uploadTimer = setInterval(function () {
        pct = Math.min(100, pct + 25);
        uploadBar.style.width = pct + '%';
        uploadPct.textContent = pct + '%';
        if (pct >= 100) {
          clearInterval(uploadTimer);
          uploadStatusText.textContent = (isAiSelected ? 'AI Poster Selected: ' : 'Ready: ') + file.name;
        }
      }, 45);
    }

    function hideSelectedFileProgress() {
      clearInterval(uploadTimer);
      if (uploadStatusCard) uploadStatusCard.style.display = 'none';
      if (selectedThumb) selectedThumb.src = '';
    }

    function handleIncomingFile(file, isAiSelected) {
      if (!file) return;
      var errEl = document.getElementById('e_poster_file');
      var validTypes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
      var ext = (file.name.split('.').pop() || '').toLowerCase();
      var validExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

      if ((!validTypes.includes(file.type) && !validExts.includes(ext)) || file.size > MAX_POSTER_BYTES) {
        if (errEl) {
          errEl.textContent = file.size > MAX_POSTER_BYTES
            ? 'Poster exceeds the 10MB size limit.'
            : 'Invalid poster format. Please use JPG, PNG, WEBP, or GIF.';
          errEl.classList.add('visible');
        }
        clearPosterInputFile(fileInput);
        hideSelectedFileProgress();
        return;
      }

      if (errEl) errEl.classList.remove('visible');
      showSelectedFileProgress(file, null, isAiSelected);
    }

    // Drag & Drop + Browse handlers
    if (!fileInput.disabled) {
      dropZone.addEventListener('click', function (e) {
        if (e.target !== fileInput) fileInput.click();
      });
      dropZone.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          fileInput.click();
        }
      });

      ['dragenter', 'dragover'].forEach(function (evt) {
        dropZone.addEventListener(evt, function (e) {
          e.preventDefault();
          e.stopPropagation();
          dropZone.classList.add('is-dragover');
        });
      });
      ['dragleave', 'drop'].forEach(function (evt) {
        dropZone.addEventListener(evt, function (e) {
          e.preventDefault();
          e.stopPropagation();
          dropZone.classList.remove('is-dragover');
        });
      });
      dropZone.addEventListener('drop', function (e) {
        var files = e.dataTransfer && e.dataTransfer.files;
        if (files && files.length > 0) {
          setPosterInputFile(fileInput, files[0]);
        }
      });
    }

    fileInput.addEventListener('change', function () {
      if (fileInput.files && fileInput.files.length > 0) {
        var f = fileInput.files[0];
        var isAi = Boolean(lastGenerated && f.name === lastGenerated.filename);
        handleIncomingFile(f, isAi);
      } else {
        hideSelectedFileProgress();
      }
    });

    if (clearBtn) {
      clearBtn.addEventListener('click', function () {
        clearPosterInputFile(fileInput);
        hideSelectedFileProgress();
        if (aiUseBtn) {
          aiUseBtn.textContent = '✅ Use Poster';
          aiUseBtn.disabled = false;
        }
      });
    }

    // AI Poster Generation (automatically built from Activity Title & proposal details)
    function runAiGeneration() {
      if (!aiGenBtn || aiGenBtn.disabled) return;
      var styleNotes = (aiPrompt && aiPrompt.value ? aiPrompt.value : '').trim();
      var titleEl = getTitleInput();
      var titleVal = (titleEl && titleEl.value ? titleEl.value : '').trim();
      var sourceEl = document.getElementById('f1_source') || document.querySelector('[name="source"]');
      var categoryVal = (sourceEl && sourceEl.options && sourceEl.selectedIndex >= 0 && sourceEl.value)
        ? sourceEl.options[sourceEl.selectedIndex].text.trim()
        : '';
      var themeVal = (document.getElementById('f1_theme')?.value || document.querySelector('[name="theme"]')?.value || '').trim();
      var venueVal = (document.getElementById('f1_venue')?.value || document.querySelector('[name="venue"]')?.value || '').trim();
      var dateVal = (document.getElementById('f1_event_date')?.value || document.querySelector('[name="event_date"]')?.value || '').trim();
      var objectivesVal = (document.getElementById('f2_general_objectives')?.value || document.querySelector('[name="general_objectives"]')?.value || '').trim();
      var rationaleVal = (document.getElementById('f2_rationale')?.value || document.querySelector('[name="rationale"]')?.value || '').trim();
      var descVal = objectivesVal || rationaleVal;

      if (!titleVal) {
        if (aiError) {
          aiError.dataset.reason = 'missing_title';
          aiError.textContent = 'Please enter an Activity Title first before generating a poster.';
          aiError.style.display = 'block';
        }
        if (titleEl && typeof titleEl.focus === 'function') {
          titleEl.focus();
        }
        return;
      }

      if (aiError) {
        aiError.style.display = 'none';
        delete aiError.dataset.reason;
      }
      if (aiPreviewCard) aiPreviewCard.style.display = 'none';
      if (aiProgressWrap) aiProgressWrap.style.display = 'block';

      aiGenBtn.disabled = true;
      if (aiRegenBtn) aiRegenBtn.disabled = true;

      var pct = 0;
      aiProgressBar.style.width = '0%';
      aiProgressPct.textContent = '0%';
      aiProgressText.textContent = 'Designing poster for "' + titleVal + '"...';

      clearInterval(aiTimer);
      aiTimer = setInterval(function () {
        if (pct < 90) {
          pct += Math.max(2, Math.round((90 - pct) / 6));
          aiProgressBar.style.width = pct + '%';
          aiProgressPct.textContent = pct + '%';
        }
      }, 220);

      fetch(getBaseUrl() + '/api/generate-poster.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          title: titleVal,
          category: categoryVal,
          theme: themeVal,
          description: descVal,
          venue: venueVal,
          event_date: dateVal,
          style_notes: styleNotes,
          prompt: styleNotes
        })
      })
      .then(function (res) { return res.json(); })
      .then(function (data) {
        clearInterval(aiTimer);
        if (!data || !data.success || !data.image_data_url) {
          throw new Error((data && data.error) || 'Failed to generate poster.');
        }

        aiProgressBar.style.width = '100%';
        aiProgressPct.textContent = '100%';
        aiProgressText.textContent = 'Poster ready!';

        lastGenerated = {
          dataUrl: data.image_data_url,
          mimeType: data.mime_type || 'image/png',
          filename: data.filename || ('ai_poster_' + Date.now() + '.png')
        };

        if (aiPreviewImg) aiPreviewImg.src = lastGenerated.dataUrl;
        if (aiPreviewCard) aiPreviewCard.style.display = 'block';
        if (aiUseBtn) {
          aiUseBtn.textContent = '✅ Use Poster';
          aiUseBtn.disabled = false;
        }
        setTimeout(function () {
          if (aiProgressWrap) aiProgressWrap.style.display = 'none';
        }, 400);
      })
      .catch(function (err) {
        clearInterval(aiTimer);
        if (aiProgressWrap) aiProgressWrap.style.display = 'none';
        if (aiError) {
          aiError.textContent = err.message || 'Unable to generate poster right now.';
          aiError.style.display = 'block';
        }
      })
      .finally(function () {
        aiGenBtn.disabled = false;
        if (aiRegenBtn) aiRegenBtn.disabled = false;
      });
    }

    if (aiGenBtn) aiGenBtn.addEventListener('click', runAiGeneration);
    if (aiRegenBtn) aiRegenBtn.addEventListener('click', runAiGeneration);
    if (aiUseBtn) {
      aiUseBtn.addEventListener('click', function () {
        if (!lastGenerated) return;
        var aiFile = dataUrlToFile(lastGenerated.dataUrl, lastGenerated.filename, lastGenerated.mimeType);
        setPosterInputFile(fileInput, aiFile);
        aiUseBtn.textContent = '✓ Poster Applied';
      });
    }
  }

  window.initPosterStudio = initPosterStudio;
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initPosterStudio);
  } else {
    initPosterStudio();
  }
})(window, document);
