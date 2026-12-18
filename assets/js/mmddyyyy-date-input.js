/**
 * assets/js/mmddyyyy-date-input.js
 *
 * Ensures Date of Event (#f1_event_date) and End Date of Event (#f1_end_date)
 * strictly display and accept MM/DD/YYYY format regardless of OS/browser locale,
 * while keeping the underlying YYYY-MM-DD <input type="date"> synchronized for
 * form submission, validation, conflict checks, and live collaborative sync.
 */
(function () {
  'use strict';

  function isoToMmDdYyyy(iso) {
    if (!iso || typeof iso !== 'string') return '';
    const m = iso.trim().match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (!m) return '';
    return `${m[2]}/${m[3]}/${m[1]}`;
  }

  function mmDdYyyyToIso(str) {
    if (!str || typeof str !== 'string') return '';
    const m = str.trim().match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/);
    if (!m) return '';
    const month = parseInt(m[1], 10);
    const day = parseInt(m[2], 10);
    const year = parseInt(m[3], 10);
    if (month < 1 || month > 12 || day < 1 || day > 31 || year < 1900 || year > 2100) return '';
    const dt = new Date(year, month - 1, day);
    if (dt.getFullYear() !== year || dt.getMonth() !== month - 1 || dt.getDate() !== day) return '';
    const mm = String(month).padStart(2, '0');
    const dd = String(day).padStart(2, '0');
    return `${year}-${mm}-${dd}`;
  }

  function enhanceDateInput(nativeInput) {
    if (!nativeInput || nativeInput.dataset.mmddEnhanced === '1') return;
    nativeInput.dataset.mmddEnhanced = '1';

    const wrapper = document.createElement('div');
    wrapper.className = 'mmddyyyy-date-wrapper';
    wrapper.style.cssText = 'position:relative; display:flex; align-items:center; width:100%; max-width:100%; min-width:0;';

    const displayInput = document.createElement('input');
    displayInput.type = 'text';
    displayInput.className = nativeInput.className + ' mmddyyyy-display-input';
    displayInput.placeholder = 'MM/DD/YYYY';
    displayInput.maxLength = 10;
    displayInput.autocomplete = 'off';
    displayInput.inputMode = 'numeric';
    displayInput.id = nativeInput.id ? nativeInput.id + '_display' : '';
    displayInput.style.cssText = 'width:100%; min-width:0; padding-right:40px; box-sizing:border-box;';

    if (nativeInput.disabled) displayInput.disabled = true;
    if (nativeInput.readOnly) displayInput.readOnly = true;

    const pickerBtn = document.createElement('button');
    pickerBtn.type = 'button';
    pickerBtn.className = 'mmddyyyy-picker-btn';
    pickerBtn.title = 'Open Calendar (MM/DD/YYYY)';
    pickerBtn.setAttribute('aria-label', 'Open calendar date picker');
    pickerBtn.innerHTML = '📅';
    pickerBtn.style.cssText = 'position:absolute; right:10px; top:50%; transform:translateY(-50%); background:none; border:none; width:26px; height:26px; padding:0; display:inline-flex; align-items:center; justify-content:center; cursor:pointer; font-size:0.95rem; line-height:1; color:var(--text-muted, #64748b); z-index:2;';
    if (nativeInput.disabled || nativeInput.readOnly) {
      pickerBtn.disabled = true;
      pickerBtn.style.opacity = '0.45';
      pickerBtn.style.cursor = 'not-allowed';
    }

    // Visually hide native input while keeping it focusable/clickable for showPicker()
    nativeInput.style.cssText = 'position:absolute; right:10px; top:50%; transform:translateY(-50%); width:26px; height:26px; opacity:0; pointer-events:none; margin:0; padding:0; border:0;';
    nativeInput.tabIndex = -1;
    nativeInput.setAttribute('aria-hidden', 'true');

    nativeInput.parentNode.insertBefore(wrapper, nativeInput);
    wrapper.appendChild(displayInput);
    wrapper.appendChild(pickerBtn);
    wrapper.appendChild(nativeInput);

    let lastSyncedIso = nativeInput.value || '';

    function syncFromNative() {
      const formatted = isoToMmDdYyyy(nativeInput.value);
      if (document.activeElement !== displayInput && displayInput.value !== formatted) {
        displayInput.value = formatted;
      }
      lastSyncedIso = nativeInput.value || '';
      if (nativeInput.classList.contains('is-invalid')) {
        displayInput.classList.add('is-invalid');
      } else {
        displayInput.classList.remove('is-invalid');
      }
    }

    // Initial sync
    displayInput.value = isoToMmDdYyyy(nativeInput.value);

    // Watch native value changes (e.g. from JS prefill, live sync, offline drafts, or calendar picker)
    nativeInput.addEventListener('change', () => {
      displayInput.value = isoToMmDdYyyy(nativeInput.value);
      lastSyncedIso = nativeInput.value || '';
    });
    nativeInput.addEventListener('input', () => {
      displayInput.value = isoToMmDdYyyy(nativeInput.value);
      lastSyncedIso = nativeInput.value || '';
    });

    // Lightweight check for programmatic `.value = ...` assignments (which don't always fire events)
    setInterval(() => {
      const curIso = nativeInput.value || '';
      const inv = nativeInput.classList.contains('is-invalid');
      if (inv !== displayInput.classList.contains('is-invalid')) {
        displayInput.classList.toggle('is-invalid', inv);
      }
      if (curIso !== lastSyncedIso) {
        syncFromNative();
      }
    }, 300);

    // Format digits cleanly into MM/DD/YYYY as user types
    displayInput.addEventListener('input', () => {
      const digits = displayInput.value.replace(/\D/g, '').slice(0, 8);
      let out = digits;
      if (digits.length > 4) {
        out = `${digits.slice(0, 2)}/${digits.slice(2, 4)}/${digits.slice(4)}`;
      } else if (digits.length > 2) {
        out = `${digits.slice(0, 2)}/${digits.slice(2)}`;
      }
      if (displayInput.value !== out) {
        displayInput.value = out;
      }

      if (digits.length === 8) {
        const iso = mmDdYyyyToIso(out);
        if (iso) {
          nativeInput.value = iso;
          lastSyncedIso = iso;
          nativeInput.dispatchEvent(new Event('input', { bubbles: true }));
          nativeInput.dispatchEvent(new Event('change', { bubbles: true }));
        }
      } else if (digits.length === 0 && nativeInput.value !== '') {
        nativeInput.value = '';
        lastSyncedIso = '';
        nativeInput.dispatchEvent(new Event('input', { bubbles: true }));
        nativeInput.dispatchEvent(new Event('change', { bubbles: true }));
      }
    });

    displayInput.addEventListener('blur', () => {
      const iso = mmDdYyyyToIso(displayInput.value);
      if (iso) {
        nativeInput.value = iso;
        displayInput.value = isoToMmDdYyyy(iso);
        lastSyncedIso = iso;
      } else if (displayInput.value.trim() === '') {
        nativeInput.value = '';
        lastSyncedIso = '';
      } else if (nativeInput.value) {
        displayInput.value = isoToMmDdYyyy(nativeInput.value);
      } else {
        displayInput.value = '';
      }
      nativeInput.dispatchEvent(new Event('change', { bubbles: true }));
    });

    pickerBtn.addEventListener('click', (e) => {
      e.preventDefault();
      if (nativeInput.disabled || nativeInput.readOnly) return;
      if (typeof nativeInput.showPicker === 'function') {
        try {
          nativeInput.showPicker();
          return;
        } catch (err) {}
      }
      nativeInput.focus();
      nativeInput.click();
    });
  }

  function initMmDdYyyyDates() {
    ['f1_event_date', 'f1_end_date'].forEach(id => {
      const el = document.getElementById(id);
      if (el) enhanceDateInput(el);
    });
  }

  window.initMmDdYyyyDates = initMmDdYyyyDates;

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initMmDdYyyyDates);
  } else {
    initMmDdYyyyDates();
  }
})();
