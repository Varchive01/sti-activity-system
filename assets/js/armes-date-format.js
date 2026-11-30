/**
 * STI-ARMES Standard Date Formatter & Picker
 * Enforces uniform mm/dd/yy display format across Desktop and Mobile views for all user accounts.
 */
(function() {
  function initArmesDatePickers(rootNode) {
    if (typeof flatpickr === 'undefined') return;
    const root = rootNode || document;
    const selector = 'input[type="date"], input.sched-field[type="date"], input.ft-date-field[type="date"], #f1_event_date, #f1_end_date, #schedModalDate, #schedModalTaskStartDate, #schedModalTaskDueDate';
    
    // Support passing either a container element or a single input element
    const inputs = (rootNode && rootNode.matches && rootNode.matches(selector)) 
      ? [rootNode] 
      : root.querySelectorAll(selector);

    inputs.forEach(el => {
      if (el._flatpickr) return; // Prevent double initialization

      const minAttr = el.getAttribute('min') || undefined;
      const isReadOnly = el.hasAttribute('readonly') || el.disabled;

      const fp = flatpickr(el, {
        altInput: true,
        altFormat: 'm/d/y',
        dateFormat: 'Y-m-d',
        altInputClass: (el.className ? el.className : 'form-control') + ' armes-date-picker-alt',
        minDate: minAttr,
        allowInput: true,
        disableMobile: true, // Guarantees consistent mm/dd/yy display and UI on mobile devices
        clickOpens: !isReadOnly,
        onChange: function(selectedDates, dateStr) {
          el.dispatchEvent(new Event('input', { bubbles: true }));
          el.dispatchEvent(new Event('change', { bubbles: true }));
        }
      });

      if (fp.altInput) {
        fp.altInput.placeholder = 'mm/dd/yy';
        if (el.title) fp.altInput.title = el.title;
        if (isReadOnly) {
          fp.altInput.readOnly = true;
          fp.altInput.style.backgroundColor = 'var(--bg-card-dim, #f1f5f9)';
          fp.altInput.style.cursor = 'not-allowed';
        }

        // Synchronize validation classes (is-invalid) from hidden input to visible altInput
        const observer = new MutationObserver(() => {
          if (el.classList.contains('is-invalid')) {
            fp.altInput.classList.add('is-invalid');
          } else {
            fp.altInput.classList.remove('is-invalid');
          }
        });
        observer.observe(el, { attributes: true, attributeFilter: ['class'] });

        // Also listen to external programmatic value updates (e.g., offline draft restore)
        el.addEventListener('change', function() {
          if (el.value && fp.input.value !== el.value) {
            fp.setDate(el.value, false);
          }
        });
      }
    });
  }

  window.initArmesDatePickers = initArmesDatePickers;

  function onReady() {
    initArmesDatePickers();

    // Dynamically initialize new rows added to schedule and task tables
    const scheduleBody = document.getElementById('schedule-body');
    const facultyTasksBody = document.getElementById('faculty-tasks-body');

    if (scheduleBody) {
      new MutationObserver(() => initArmesDatePickers(scheduleBody)).observe(scheduleBody, { childList: true });
    }
    if (facultyTasksBody) {
      new MutationObserver(() => initArmesDatePickers(facultyTasksBody)).observe(facultyTasksBody, { childList: true });
    }

    // Connect event date and end date dependency if both are present
    const startEl = document.getElementById('f1_event_date');
    const endEl = document.getElementById('f1_end_date');
    if (startEl && endEl) {
      startEl.addEventListener('change', function() {
        if (endEl._flatpickr && startEl.value) {
          endEl._flatpickr.set('minDate', startEl.value);
          if (!endEl.value || endEl.value < startEl.value) {
            endEl._flatpickr.setDate(startEl.value, true);
          }
        }
      });
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', onReady);
  } else {
    onReady();
  }
})();
