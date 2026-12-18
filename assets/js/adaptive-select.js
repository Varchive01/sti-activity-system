/**
 * STI-ARMES Global Adaptive Select Enhancer
 * Replaces tiny OS-native <select> popup menus with a theme-aware, viewport-adaptive,
 * zoom-proportional listbox menu across every page and role while keeping the underlying
 * <select> DOM element, .value property, events, and form submissions 100% synchronized.
 */
(function () {
  if (window.__stiAdaptiveSelectInit) return;
  window.__stiAdaptiveSelectInit = true;

  let activeInstance = null;
  let globalMenuEl = null;

  function shouldEnhance(selectEl) {
    if (!selectEl || selectEl.tagName !== 'SELECT') return false;
    if (selectEl.multiple || (selectEl.size && selectEl.size > 1)) return false;
    if (selectEl.dataset.nativeSelect === 'true' || selectEl.dataset.adaptiveEnhanced === '1') return false;
    if (selectEl.classList.contains('flatpickr-monthDropdown-months')) return false;
    if (selectEl.closest('.flatpickr-calendar')) return false;
    return true;
  }

  function ensureMenuElement() {
    if (globalMenuEl && document.body.contains(globalMenuEl)) return globalMenuEl;
    globalMenuEl = document.createElement('div');
    globalMenuEl.id = 'stiAdaptiveSelectMenu';
    globalMenuEl.className = 'adaptive-select-menu';
    globalMenuEl.setAttribute('role', 'listbox');
    globalMenuEl.style.display = 'none';
    document.body.appendChild(globalMenuEl);
    return globalMenuEl;
  }

  function closeActiveMenu(restoreFocus) {
    if (!activeInstance) return;
    const { trigger, select } = activeInstance;
    trigger.setAttribute('aria-expanded', 'false');
    trigger.classList.remove('is-open');
    if (globalMenuEl) {
      globalMenuEl.style.display = 'none';
      globalMenuEl.innerHTML = '';
    }
    if (restoreFocus && trigger && typeof trigger.focus === 'function') {
      trigger.focus();
    }
    if (select && select.dataset) {
      delete select.dataset.adaptiveOpen;
    }
    activeInstance = null;
  }

  function getSelectedOptionText(selectEl) {
    if (!selectEl || !selectEl.options || selectEl.options.length === 0) return '';
    const idx = selectEl.selectedIndex >= 0 ? selectEl.selectedIndex : 0;
    const opt = selectEl.options[idx];
    return opt ? (opt.textContent || opt.innerText || '').trim() : '';
  }

  function syncTriggerFromSelect(instance) {
    if (!instance) return;
    const { select, labelEl, trigger } = instance;
    const txt = getSelectedOptionText(select);
    labelEl.textContent = txt || 'Select...';
    const isDisabled = !!select.disabled;
    trigger.disabled = isDisabled;
    trigger.classList.toggle('is-disabled', isDisabled);
  }

  function positionMenu(trigger, menu) {
    const rect = trigger.getBoundingClientRect();
    const cs = window.getComputedStyle(trigger);
    const vw = window.innerWidth;
    const vh = window.innerHeight;
    const margin = 10;

    // Match the trigger's exact scaled font & family (never shrinks when zoomed!)
    const fontSizePx = parseFloat(cs.fontSize) || 15;
    menu.style.fontFamily = cs.fontFamily || 'inherit';
    menu.style.fontSize = `${Math.max(fontSizePx, 14)}px`;
    menu.style.fontWeight = cs.fontWeight || '500';
    menu.style.lineHeight = '1.45';

    // Sync dark/light theme
    const isDark =
      document.documentElement.getAttribute('data-theme') === 'dark' ||
      document.body.getAttribute('data-theme') === 'dark';
    menu.setAttribute('data-theme', isDark ? 'dark' : 'light');

    const desiredWidth = Math.min(Math.max(rect.width, 200), vw - margin * 2);
    menu.style.width = `${desiredWidth}px`;
    menu.style.maxWidth = `${vw - margin * 2}px`;

    // Measure content height off-screen first
    menu.style.visibility = 'hidden';
    menu.style.display = 'block';

    const spaceBelow = vh - rect.bottom - margin;
    const spaceAbove = rect.top - margin;
    const openUpward = spaceBelow < 180 && spaceAbove > spaceBelow;
    const maxAvailH = Math.max(120, Math.min(360, openUpward ? spaceAbove : spaceBelow));

    menu.style.maxHeight = `${maxAvailH}px`;
    const menuH = Math.min(menu.scrollHeight || maxAvailH, maxAvailH);

    let left = rect.left;
    if (left + desiredWidth > vw - margin) {
      left = Math.max(margin, vw - desiredWidth - margin);
    }
    if (left < margin) left = margin;

    const top = openUpward
      ? Math.max(margin, rect.top - menuH - 4)
      : Math.min(vh - menuH - margin, rect.bottom + 4);

    menu.style.left = `${left}px`;
    menu.style.top = `${top}px`;
    menu.style.visibility = 'visible';
  }

  function openMenu(instance) {
    const { select, trigger } = instance;
    if (select.disabled) return;

    if (activeInstance && activeInstance.select === select) {
      closeActiveMenu(false);
      return;
    }
    closeActiveMenu(false);

    const menu = ensureMenuElement();
    menu.innerHTML = '';

    const options = Array.from(select.options || []);
    const selectedIdx = select.selectedIndex;

    options.forEach((opt, idx) => {
      const item = document.createElement('button');
      item.type = 'button';
      item.className = 'adaptive-select-option';
      item.setAttribute('role', 'option');
      item.dataset.value = opt.value;
      item.dataset.index = String(idx);
      const isSelected = idx === selectedIdx;
      item.setAttribute('aria-selected', isSelected ? 'true' : 'false');
      if (isSelected) item.classList.add('is-selected');
      if (opt.disabled) {
        item.disabled = true;
        item.classList.add('is-disabled');
      }

      const textSpan = document.createElement('span');
      textSpan.className = 'adaptive-select-option-text';
      textSpan.textContent = (opt.textContent || opt.innerText || '').trim();
      item.appendChild(textSpan);

      if (isSelected) {
        const checkSpan = document.createElement('span');
        checkSpan.className = 'adaptive-select-check';
        checkSpan.setAttribute('aria-hidden', 'true');
        checkSpan.textContent = '✓';
        item.appendChild(checkSpan);
      }

      item.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        if (opt.disabled) return;
        const changed = select.selectedIndex !== idx || select.value !== opt.value;
        select.selectedIndex = idx;
        syncTriggerFromSelect(instance);
        closeActiveMenu(true);
        if (changed) {
          select.dispatchEvent(new Event('input', { bubbles: true }));
          select.dispatchEvent(new Event('change', { bubbles: true }));
        }
      });

      menu.appendChild(item);
    });

    activeInstance = instance;
    select.dataset.adaptiveOpen = '1';
    trigger.setAttribute('aria-expanded', 'true');
    trigger.classList.add('is-open');
    positionMenu(trigger, menu);

    const activeItem = menu.querySelector('.adaptive-select-option.is-selected');
    if (activeItem && typeof activeItem.scrollIntoView === 'function') {
      activeItem.scrollIntoView({ block: 'nearest' });
    }
  }

  function hookSelectValueProperty() {
    if (window.__stiSelectValueHooked) return;
    const desc = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value');
    if (!desc || !desc.get || !desc.set) return;

    Object.defineProperty(HTMLSelectElement.prototype, 'value', {
      configurable: true,
      enumerable: desc.enumerable,
      get: function () {
        return desc.get.call(this);
      },
      set: function (val) {
        desc.set.call(this, val);
        if (this.__adaptiveInstance) {
          syncTriggerFromSelect(this.__adaptiveInstance);
        }
      }
    });
    window.__stiSelectValueHooked = true;
  }

  function enhanceSelect(selectEl) {
    if (!shouldEnhance(selectEl)) return;
    hookSelectValueProperty();

    selectEl.dataset.adaptiveEnhanced = '1';

    const wrap = document.createElement('span');
    wrap.className = 'adaptive-select-wrap';

    // Copy width/flex layout styling from the select onto the wrapper so layout stays identical
    const inlineStyle = selectEl.getAttribute('style') || '';
    if (inlineStyle) {
      const styleProps = [];
      ['flex', 'width', 'min-width', 'max-width', 'margin', 'margin-top', 'margin-bottom', 'margin-left', 'margin-right'].forEach(prop => {
        const val = selectEl.style.getPropertyValue(prop);
        if (val) styleProps.push(`${prop}: ${val}`);
      });
      if (styleProps.length) {
        wrap.setAttribute('style', styleProps.join('; ') + ';');
      }
    }

    const trigger = document.createElement('button');
    trigger.type = 'button';
    trigger.className = (selectEl.className || 'form-control') + ' adaptive-select-trigger';
    trigger.setAttribute('aria-haspopup', 'listbox');
    trigger.setAttribute('aria-expanded', 'false');
    if (selectEl.id) {
      trigger.setAttribute('data-for-select', selectEl.id);
    }

    // Preserve visual inline font/height/padding overrides if any
    if (selectEl.style.fontWeight) trigger.style.fontWeight = selectEl.style.fontWeight;
    if (selectEl.style.fontSize) trigger.style.fontSize = selectEl.style.fontSize;
    if (selectEl.style.height) trigger.style.height = selectEl.style.height;
    if (selectEl.style.minHeight) trigger.style.minHeight = selectEl.style.minHeight;
    if (selectEl.style.borderColor) trigger.style.borderColor = selectEl.style.borderColor;
    if (selectEl.style.backgroundColor) trigger.style.backgroundColor = selectEl.style.backgroundColor;

    // Inside topbar filter forms, allow compact auto-width unless explicitly wide
    if (selectEl.closest && selectEl.closest('.topbar-filter-form')) {
      wrap.style.width = 'auto';
      wrap.style.minWidth = '0';
      wrap.style.flex = '0 0 auto';
    }

    const labelEl = document.createElement('span');
    labelEl.className = 'adaptive-select-value';

    const chevronEl = document.createElement('span');
    chevronEl.className = 'adaptive-select-chevron';
    chevronEl.setAttribute('aria-hidden', 'true');
    chevronEl.innerHTML =
      '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>';

    trigger.appendChild(labelEl);
    trigger.appendChild(chevronEl);

    selectEl.parentNode.insertBefore(wrap, selectEl);
    wrap.appendChild(selectEl);
    wrap.appendChild(trigger);

    selectEl.classList.add('adaptive-select-native');
    selectEl.setAttribute('tabindex', '-1');
    selectEl.setAttribute('aria-hidden', 'true');

    const instance = { select: selectEl, wrap, trigger, labelEl };
    selectEl.__adaptiveInstance = instance;

    syncTriggerFromSelect(instance);

    trigger.addEventListener('click', function (e) {
      e.preventDefault();
      e.stopPropagation();
      openMenu(instance);
    });

    trigger.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp' || e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        openMenu(instance);
      } else if (e.key === 'Escape') {
        closeActiveMenu(false);
      }
    });

    selectEl.addEventListener('change', function () {
      syncTriggerFromSelect(instance);
    });

    const optObserver = new MutationObserver(function () {
      syncTriggerFromSelect(instance);
    });
    optObserver.observe(selectEl, {
      childList: true,
      subtree: true,
      characterData: true,
      attributes: true,
      attributeFilter: ['disabled', 'selected']
    });
  }

  function scanAndEnhanceAll(root) {
    const scope = root && root.querySelectorAll ? root : document;
    scope.querySelectorAll('select').forEach(enhanceSelect);
  }

  document.addEventListener('click', function (e) {
    if (!activeInstance) return;
    if (globalMenuEl && globalMenuEl.contains(e.target)) return;
    if (activeInstance.trigger && activeInstance.trigger.contains(e.target)) return;
    closeActiveMenu(false);
  });

  document.addEventListener('keydown', function (e) {
    if (!activeInstance || !globalMenuEl) return;
    const items = Array.from(globalMenuEl.querySelectorAll('.adaptive-select-option:not(:disabled)'));
    if (!items.length) return;
    const focusedIdx = items.indexOf(document.activeElement);

    if (e.key === 'Escape') {
      e.preventDefault();
      closeActiveMenu(true);
    } else if (e.key === 'ArrowDown') {
      e.preventDefault();
      const next = items[focusedIdx >= 0 ? (focusedIdx + 1) % items.length : 0];
      if (next) next.focus();
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      const prev = items[focusedIdx > 0 ? focusedIdx - 1 : items.length - 1];
      if (prev) prev.focus();
    } else if (e.key === 'Home') {
      e.preventDefault();
      items[0].focus();
    } else if (e.key === 'End') {
      e.preventDefault();
      items[items.length - 1].focus();
    }
  });

  window.addEventListener('resize', function () {
    if (activeInstance && globalMenuEl && globalMenuEl.style.display !== 'none') {
      positionMenu(activeInstance.trigger, globalMenuEl);
    }
  });

  window.addEventListener('scroll', function (e) {
    if (!activeInstance) return;
    if (globalMenuEl && (e.target === globalMenuEl || globalMenuEl.contains(e.target))) return;
    closeActiveMenu(false);
  }, true);

  function init() {
    scanAndEnhanceAll(document);
    const bodyObserver = new MutationObserver(function (mutations) {
      for (const m of mutations) {
        m.addedNodes.forEach(function (node) {
          if (!node || node.nodeType !== 1) return;
          if (node.tagName === 'SELECT') {
            enhanceSelect(node);
          } else if (node.querySelectorAll) {
            node.querySelectorAll('select').forEach(enhanceSelect);
          }
        });
      }
    });
    if (document.body) {
      bodyObserver.observe(document.body, { childList: true, subtree: true });
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }

  window.refreshAdaptiveSelects = function () {
    scanAndEnhanceAll(document);
  };
})();
