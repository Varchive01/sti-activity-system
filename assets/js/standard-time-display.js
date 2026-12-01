/**
 * STI-ARMES Standard Time Display (Mobile)
 *
 * Native <input type="time"> fields render their text using the phone's own
 * clock preference. Phones set to "24-hour time" therefore show military time
 * (e.g. 17:30) even though the stored value is identical.
 *
 * On mobile viewports this helper lays a 12-hour label (e.g. "5:30 PM") over
 * each time input, hiding the device-formatted text underneath. The real
 * input stays in place, so tapping still opens the native picker and the
 * submitted value remains the standard HH:mm string the PHP backend expects.
 */
(function (window, document) {
  'use strict';

  var MOBILE_QUERY = '(max-width: 768px)';
  var ACTIVE_CLASS = 'std-time-active';
  var mql = window.matchMedia ? window.matchMedia(MOBILE_QUERY) : null;
  var nativeValueDesc = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value');

  function to12Hour(value) {
    if (!value || typeof value !== 'string') return '';
    var m = value.trim().match(/^(\d{1,2}):(\d{2})/);
    if (!m) return '';
    var h = parseInt(m[1], 10);
    if (isNaN(h) || h < 0 || h > 23) return '';
    var suffix = h >= 12 ? 'PM' : 'AM';
    var h12 = h % 12 === 0 ? 12 : h % 12;
    return h12 + ':' + m[2] + ' ' + suffix;
  }

  function refresh(input) {
    var label = input._stdTimeLabel;
    if (!label) return;
    var text = to12Hour(input.value);
    label.textContent = text || '--:-- --';
    label.classList.toggle('is-empty', !text);
  }

  function setup(input) {
    if (input._stdTimeLabel) return;

    var wrap = document.createElement('div');
    wrap.className = 'std-time-wrap';
    input.parentNode.insertBefore(wrap, input);
    wrap.appendChild(input);

    var label = document.createElement('span');
    label.className = 'std-time-label';
    label.setAttribute('aria-hidden', 'true');
    wrap.appendChild(label);
    input._stdTimeLabel = label;

    ['input', 'change', 'blur'].forEach(function (evt) {
      input.addEventListener(evt, function () { refresh(input); });
    });

    // Keep the label in sync when scripts set .value directly
    // (offline draft restore, suggested schedule slots, AI fill-ins).
    if (nativeValueDesc && nativeValueDesc.set) {
      try {
        Object.defineProperty(input, 'value', {
          configurable: true,
          get: function () { return nativeValueDesc.get.call(this); },
          set: function (v) { nativeValueDesc.set.call(this, v); refresh(this); }
        });
      } catch (e) { /* fall back to event-based refresh only */ }
    }
  }

  function apply() {
    var isMobile = mql ? mql.matches : window.innerWidth <= 768;
    document.querySelectorAll('input[type="time"]').forEach(function (input) {
      if (isMobile) {
        setup(input);
        input.classList.add(ACTIVE_CLASS);
        refresh(input);
      } else {
        input.classList.remove(ACTIVE_CLASS);
      }
    });
  }

  window.STIStandardTimeDisplay = { apply: apply, to12Hour: to12Hour };

  function init() {
    apply();
    if (mql) {
      if (mql.addEventListener) mql.addEventListener('change', apply);
      else if (mql.addListener) mql.addListener(apply);
    }
    // Automatically wrap dynamically added time inputs (e.g., new Program Flow rows)
    var programBody = document.getElementById('program-body');
    if (programBody && typeof MutationObserver !== 'undefined') {
      new MutationObserver(function () { apply(); }).observe(programBody, { childList: true });
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})(window, document);
