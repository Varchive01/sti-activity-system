/**
 * assets/js/ai-proposal-guidance.js
 *
 * Frontend engine for AI-Assisted Proposal Guidance with Preview, Edit, and Selective Apply.
 * STI Activity Request, Monitoring, and Evaluation System (STI-ARMES).
 *
 * Requirements:
 * - Activity Title is NEVER generated or modified by AI (manually entered only).
 * - Generates suggestions for 8 sections: Objectives, Materials, Floor Plan, People, Schedule, Guidelines, Faculty Tasks, Evaluation & KPI.
 * - Left Panel: Section selection checkboxes + Protected Activity Title context + "Generate with AI" button.
 * - Right Panel: Grouped section previews + Edit in-place + Individual Apply + Apply Selected + Apply All + Regenerate.
 * - Strict Data Preservation: Never auto-submits, never auto-populates without user action, warns before replacing existing content.
 */

const AIProposalGuidance = (function () {
  let _baseUrl = '';
  let _formEl = null;
  let _modalEl = null;
  let _isLoading = false;
  let _currentSuggestions = {};
  let _editingSections = {};
  let _selectedForApply = new Set();
  let _appliedSections = new Set();

  const SECTION_CONFIG = {
    materials: {
      id: 'materials',
      name: 'Materials & Budget',
      icon: '📦',
      fields: ['mat_item[]', 'mat_desc[]', 'mat_qty[]', 'mat_provider[]', 'mat_unit[]', 'mat_rate[]', 'mat_cost[]']
    },
    floor_plan: {
      id: 'floor_plan',
      name: 'Floor Plan Layout',
      icon: '🗺️',
      fields: ['floor_plan_notes']
    },
    people: {
      id: 'people',
      name: 'People & Manpower',
      icon: '👥',
      fields: ['mp_role[]', 'mp_person[]', 'mp_type[]']
    },
    schedule: {
      id: 'schedule',
      name: 'Schedule & Program Flow',
      icon: '⏰',
      fields: ['prog_time[]', 'prog_segment[]', 'prog_desc[]', 'prog_pic[]']
    },
    guidelines: {
      id: 'guidelines',
      name: 'Event Guidelines',
      icon: '📜',
      fields: ['guidelines_mechanics', 'guidelines_criteria', 'guidelines_scoring', 'guidelines_awards']
    },
    faculty_tasks: {
      id: 'faculty_tasks',
      name: 'Faculty Tasks',
      icon: '📋',
      fields: ['ft_task[]', 'ft_contribution[]', 'ft_role[]', 'ft_due_date[]']
    },
    evaluation_kpi: {
      id: 'evaluation_kpi',
      name: 'Evaluation & KPI',
      icon: '📈',
      fields: ['kpi_indicator[]', 'kpi_target[]', 'kpi_method[]']
    }
  };

  const SECTION_KEYS = Object.keys(SECTION_CONFIG);

  function getBaseUrl() {
    if (_baseUrl) return _baseUrl;
    if (typeof window.BASE_URL === 'string' && window.BASE_URL) return window.BASE_URL.replace(/\/$/, '');
    const meta = document.querySelector('meta[name="base-url"]');
    if (meta && meta.getAttribute('content')) return meta.getAttribute('content').replace(/\/$/, '');
    const match = window.location.pathname.match(/^(.*?\/sti-activity-system)/);
    if (match) return match[1];
    return '';
  }

  function getFormElement() {
    if (_formEl) return _formEl;
    _formEl = document.getElementById('proposalForm');
    return _formEl;
  }

  function getActivityTitle() {
    // 1. Direct ID check (primary standard input in STI-ARMES)
    const byId = document.getElementById('f1_title');
    if (byId && byId.value && byId.value.trim()) {
      return byId.value.trim();
    }

    // 2. Query within form or whole document by name="title"
    const form = getFormElement();
    const byName = (form ? form.querySelector('input[name="title"]') : null) || document.querySelector('input[name="title"]') || (form ? form.querySelector('[name="title"]') : null) || document.querySelector('[name="title"]');
    if (byName && byName.value && byName.value.trim()) {
      return byName.value.trim();
    }

    // 3. Alternative name attributes (activity_title, event_title)
    const byAltName = (form ? form.querySelector('[name="activity_title"], [name="event_title"]') : null) || document.querySelector('[name="activity_title"], [name="event_title"]');
    if (byAltName && byAltName.value && byAltName.value.trim()) {
      return byAltName.value.trim();
    }

    // 4. Global JS variables if present
    if (typeof window !== 'undefined') {
      if (typeof window.ACTIVITY_TITLE === 'string' && window.ACTIVITY_TITLE.trim()) {
        return window.ACTIVITY_TITLE.trim();
      }
      if (typeof window.PROPOSAL_TITLE === 'string' && window.PROPOSAL_TITLE.trim()) {
        return window.PROPOSAL_TITLE.trim();
      }
    }

    // 5. Check offline draft title if available
    if (typeof OfflineDrafts !== 'undefined' && typeof OfflineDrafts.getCurrentDraft === 'function') {
      const draft = OfflineDrafts.getCurrentDraft();
      if (draft && draft.title && draft.title.trim() && draft.title !== 'Untitled Proposal Draft' && draft.title !== 'Untitled Draft') {
        return draft.title.trim();
      }
    }

    return '';
  }

  function escapeHtml(text) {
    if (text === null || text === undefined) return '';
    return String(text)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  function formatStandardTime(timeStr) {
    if (!timeStr) return '';
    const clean = String(timeStr).trim();
    if (!clean || clean === 'N/A' || clean === '—' || clean === '–') return '';
    if (/(AM|PM)$/i.test(clean)) return clean;
    const parts = clean.split(':');
    if (parts.length < 2) return clean;
    let hours = parseInt(parts[0], 10);
    if (isNaN(hours)) return clean;
    const minutes = parts[1].slice(0, 2);
    const ampm = hours >= 12 ? 'PM' : 'AM';
    hours = hours % 12;
    hours = hours ? hours : 12;
    return `${hours}:${minutes} ${ampm}`;
  }

  function convertTo24h(timeStr) {
    if (!timeStr) return '';
    const clean = String(timeStr).trim();
    if (!clean) return '';
    // Match first valid time token even inside range strings like "08:00 AM - 08:30 AM" or "08:30:00"
    const match = clean.match(/(\d{1,2}):(\d{2})(?::\d{2})?\s*(AM|PM)?/i);
    if (!match) return '';
    let hours = parseInt(match[1], 10);
    const minInt = parseInt(match[2], 10);
    if (isNaN(hours) || isNaN(minInt) || hours < 0 || hours > 23 || minInt < 0 || minInt > 59) return '';
    const minutes = String(minInt).padStart(2, '0');
    const ampm = match[3] ? match[3].toUpperCase() : null;
    if (ampm === 'PM' && hours < 12) hours += 12;
    if (ampm === 'AM' && hours === 12) hours = 0;
    return `${String(hours).padStart(2, '0')}:${minutes}`;
  }

  function renderStandardTimeSelectOptions(selectedTime) {
    const rawVal = convertTo24h(selectedTime) || '';
    let selectedNormalized = '';
    if (rawVal) {
      const parts = rawVal.split(':');
      if (parts.length >= 2) {
        selectedNormalized = String(parts[0]).padStart(2, '0') + ':' + String(parts[1]).padStart(2, '0');
      }
    }
    let options = '<option value="">-- Select Time --</option>';
    for (let m = 0; m < 1440; m += 30) {
      const h = Math.floor(m / 60);
      const min = m % 60;
      const meridiem = (h >= 12) ? 'PM' : 'AM';
      let h12 = h % 12;
      if (h12 === 0) h12 = 12;
      const val = String(h).padStart(2, '0') + ':' + String(min).padStart(2, '0');
      const label = `${h12}:${String(min).padStart(2, '0')} ${meridiem}`;
      const isSel = (selectedNormalized && selectedNormalized === val) ? ' selected' : '';
      options += `<option value="${val}"${isSel}>${label}</option>`;
    }
    return options;
  }

  function normalizeScheduleData(data) {
    if (!data) return [];
    let list = [];
    if (Array.isArray(data)) {
      list = data;
    } else if (typeof data === 'object') {
      const aliasKeys = ['program', 'program_flow', 'program_sequence', 'segments', 'items', 'timeline', 'agenda', 'schedule', 'flow', 'rows', 'events', 'activities'];
      for (let i = 0; i < aliasKeys.length; i++) {
        const k = aliasKeys[i];
        if (Array.isArray(data[k])) {
          list = data[k];
          break;
        }
      }
      if (list.length === 0 && Array.isArray(data.morning)) {
        list = data.morning.concat(Array.isArray(data.afternoon) ? data.afternoon : []);
      }
    }

    const baseStart24 = convertTo24h(document.getElementById('f1_start_time')?.value || '') || '08:30';
    const [bH, bM] = baseStart24.split(':').map(Number);
    const baseStartMins = ((isNaN(bH) ? 8 : bH) * 60) + (isNaN(bM) ? 30 : bM);

    return list.map((item, idx) => {
      if (!item || typeof item !== 'object') return null;
      const segment = (item.segment || item.activity || item.title || item.name || item.session || item.topic || item.event || '').trim();
      const desc = (item.desc || item.description || item.details || item.overview || item.notes || '').trim();
      const pic = (item.pic || item.person || item.person_ic || item.person_in_charge || item.in_charge || item.speaker || item.lead || item.facilitator || item.assigned_to || 'Organizing Committee').trim();
      const rawTime = String(item.time || item.time_slot || item.start_time || item.schedule || '').trim();
      let time24 = convertTo24h(rawTime);
      if (!time24) {
        const slotMins = Math.min(23 * 60 + 30, baseStartMins + (idx * 30));
        time24 = `${String(Math.floor(slotMins / 60)).padStart(2, '0')}:${String(slotMins % 60).padStart(2, '0')}`;
      }
      const time = formatStandardTime(time24) || time24;

      if (!segment && !desc) return null;

      return {
        time: time || '8:30 AM',
        segment: segment || 'Program Segment',
        desc: desc || '',
        pic: pic || 'Organizing Committee'
      };
    }).filter(Boolean);
  }

  function ensureModalDom() {
    if (_modalEl) return;

    let style = document.getElementById('aiGuidanceNewStyle');
    if (!style) {
      style = document.createElement('style');
      style.id = 'aiGuidanceNewStyle';
      style.textContent = `
        @keyframes aiGuidanceSpin {
          0% { transform: rotate(0deg); }
          100% { transform: rotate(360deg); }
        }
        .ai-guidance-spinner {
          width: 44px;
          height: 44px;
          margin: 0 auto 16px auto;
          border: 4px solid var(--aig-border, #E2E8F0);
          border-top-color: var(--sti-blue, #0284C7);
          border-radius: 50%;
          animation: aiGuidanceSpin 0.8s linear infinite;
        }
        .ai-guidance-layout {
          display: grid;
          grid-template-columns: 240px minmax(0, 1fr);
          gap: 16px;
          align-items: stretch;
          min-height: 520px;
          width: 100%;
          max-width: 100%;
          box-sizing: border-box;
          overflow-x: hidden;
        }
        @media (max-width: 1023.98px) {
          .ai-guidance-layout {
            grid-template-columns: minmax(0, 1fr);
            min-height: auto;
          }
        }

        /* Modal & Theme Variables */
        #aiProposalGuidanceModal {
          --aig-bg-backdrop:    rgba(10, 22, 40, 0.65);
          --aig-bg-modal:       #FFFFFF;
          --aig-bg-header:      #F8FAFC;
          --aig-bg-panel-left:  #F8FAFC;
          --aig-bg-panel-right: #FFFFFF;
          --aig-bg-box:         #FFFFFF;
          --aig-bg-subtle:      #F8FAFC;
          --aig-text-main:      #0A1628;
          --aig-text-secondary: #334155;
          --aig-text-muted:     #64748B;
          --aig-border:         #E2E8F0;
          --aig-border-subtle:  #F1F5F9;
          --aig-card-bg:        #FFFFFF;
          --aig-badge-bg:       #E0F2FE;
          --aig-badge-color:    #0284C7;
          --aig-table-th-bg:    #F8FAFC;
          --aig-table-border:   #E2E8F0;
          --aig-table-td-border:#F1F5F9;
          --aig-input-bg:       #FFFFFF;
          --aig-input-color:    #0A1628;
          --aig-input-border:   #CBD5E1;
          --aig-pill-bg:        #F1F5F9;
          --aig-pill-color:     #475569;
        }

        /* Modal Dialog: Compact standard width by default, expands ONLY with results */
        #aiProposalGuidanceModal .modal-dialog,
        .modal.fade#aiProposalGuidanceModal .modal-dialog,
        div#aiProposalGuidanceModal .modal-dialog {
          max-width: min(920px, calc(100vw - 32px)) !important;
          width: min(920px, calc(100vw - 32px)) !important;
          margin: 1rem auto !important;
          box-sizing: border-box !important;
          transition: max-width 0.35s cubic-bezier(0.4, 0, 0.2, 1), width 0.35s cubic-bezier(0.4, 0, 0.2, 1) !important;
        }

        /* Expanded wide width ONLY when suggestions/results are actively shown */
        #aiProposalGuidanceModal.has-results .modal-dialog,
        .modal.fade#aiProposalGuidanceModal.has-results .modal-dialog,
        div#aiProposalGuidanceModal.has-results .modal-dialog {
          max-width: min(1480px, calc(100vw - 32px)) !important;
          width: calc(100vw - 32px) !important;
        }

        #aiProposalGuidanceModal .modal-content {
          background: var(--aig-bg-modal) !important;
          color: var(--aig-text-main) !important;
          border: 1px solid var(--aig-border) !important;
          box-shadow: 0 16px 48px rgba(0, 0, 0, 0.35);
          width: 100% !important;
          max-width: 100% !important;
          box-sizing: border-box !important;
          overflow: hidden !important;
        }

        #aiProposalGuidanceModal .modal-body {
          padding: 16px !important;
          max-height: calc(90vh - 120px) !important;
          overflow-y: auto !important;
          overflow-x: hidden !important;
          box-sizing: border-box !important;
          width: 100% !important;
          max-width: 100% !important;
        }

        #aiProposalGuidanceModal .ai-guidance-layout {
          display: grid !important;
          grid-template-columns: 240px minmax(0, 1fr) !important;
          gap: 16px !important;
          align-items: stretch !important;
          min-height: 520px !important;
          width: 100% !important;
          max-width: 100% !important;
          box-sizing: border-box !important;
          overflow-x: hidden !important;
        }

        @media (max-width: 1023.98px) {
          #aiProposalGuidanceModal .ai-guidance-layout {
            grid-template-columns: minmax(0, 1fr) !important;
            min-height: auto !important;
          }
        }

        @media (max-width: 767.98px) {
          #aiProposalGuidanceModal #aiRightPanelActions {
            display: flex !important;
            width: 100% !important;
            justify-content: stretch !important;
            gap: 6px !important;
            margin-top: 8px !important;
          }
          #aiProposalGuidanceModal #aiRightPanelActions button {
            flex: 1 1 auto !important;
            text-align: center !important;
            justify-content: center !important;
            padding: 6px 8px !important;
            font-size: 0.72rem !important;
          }
          #aiProposalGuidanceModal .form-control {
            width: 100% !important;
            box-sizing: border-box !important;
            min-width: 0 !important;
          }

          /* Materials Preview Mobile Cards */
          #aiProposalGuidanceModal #ai_preview_table_materials thead {
            display: none !important;
          }
          #aiProposalGuidanceModal #ai_preview_table_materials,
          #aiProposalGuidanceModal #ai_preview_table_materials tbody {
            display: flex !important;
            flex-direction: column !important;
            gap: 10px !important;
            width: 100% !important;
          }
          #aiProposalGuidanceModal #ai_preview_table_materials tbody tr {
            display: grid !important;
            grid-template-columns: repeat(12, 1fr) !important;
            gap: 6px 8px !important;
            padding: 10px 12px !important;
            background: var(--aig-bg-subtle, #f8fafc) !important;
            border: 1px solid var(--aig-border, #e2e8f0) !important;
            border-radius: 8px !important;
            box-sizing: border-box !important;
            width: 100% !important;
          }
          [data-theme="dark"] #aiProposalGuidanceModal #ai_preview_table_materials tbody tr {
            background: var(--aig-card-bg, #15243C) !important;
            border-color: var(--aig-border, #1E2D45) !important;
          }
          #aiProposalGuidanceModal #ai_preview_table_materials td {
            display: block !important;
            padding: 0 !important;
            border: none !important;
            min-width: 0 !important;
            width: auto !important;
            background: transparent !important;
          }
          #aiProposalGuidanceModal #ai_preview_table_materials td:nth-child(1) {
            grid-column: 1 / 9 !important;
            grid-row: 1 !important;
            font-size: 0.85rem !important;
            font-weight: 700 !important;
            color: var(--aig-text-main) !important;
            line-height: 1.3 !important;
          }
          #aiProposalGuidanceModal #ai_preview_table_materials td:nth-child(7) {
            grid-column: 9 / 13 !important;
            grid-row: 1 !important;
            text-align: right !important;
            font-size: 0.85rem !important;
            font-weight: 700 !important;
            color: #0284C7 !important;
          }
          #aiProposalGuidanceModal #ai_preview_table_materials td:nth-child(2) {
            grid-column: 1 / 13 !important;
            grid-row: 2 !important;
            font-size: 0.76rem !important;
            color: var(--aig-text-muted) !important;
            line-height: 1.35 !important;
          }
          #aiProposalGuidanceModal #ai_preview_table_materials td:nth-child(4) {
            grid-column: 1 / 8 !important;
            grid-row: 3 !important;
            display: flex !important;
            align-items: center !important;
          }
          #aiProposalGuidanceModal #ai_preview_table_materials td:nth-child(3) {
            grid-column: 8 / 13 !important;
            grid-row: 3 !important;
            text-align: right !important;
            font-size: 0.78rem !important;
            font-weight: 600 !important;
            display: flex !important;
            justify-content: flex-end !important;
            align-items: center !important;
            gap: 4px !important;
          }
          #aiProposalGuidanceModal #ai_preview_table_materials td:nth-child(3)::before {
            content: "Qty: " !important;
            font-size: 0.72rem !important;
            color: var(--aig-text-muted) !important;
            font-weight: 500 !important;
          }
          #aiProposalGuidanceModal #ai_preview_table_materials td:nth-child(5) {
            grid-column: 1 / 7 !important;
            grid-row: 4 !important;
            font-size: 0.74rem !important;
            color: var(--aig-text-muted) !important;
            display: flex !important;
            align-items: center !important;
            gap: 4px !important;
          }
          #aiProposalGuidanceModal #ai_preview_table_materials td:nth-child(5)::before {
            content: "Unit: " !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
          }
          #aiProposalGuidanceModal #ai_preview_table_materials td:nth-child(6) {
            grid-column: 7 / 13 !important;
            grid-row: 4 !important;
            text-align: right !important;
            font-size: 0.74rem !important;
            color: var(--aig-text-muted) !important;
            display: flex !important;
            justify-content: flex-end !important;
            align-items: center !important;
            gap: 4px !important;
          }
          #aiProposalGuidanceModal #ai_preview_table_materials td:nth-child(6)::before {
            content: "Rate: " !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
          }

          /* Schedule Edit Mobile Cards */
          #aiProposalGuidanceModal #edit_table_schedule thead {
            display: none !important;
          }
          #aiProposalGuidanceModal #edit_table_schedule,
          #aiProposalGuidanceModal #edit_table_schedule tbody {
            display: flex !important;
            flex-direction: column !important;
            gap: 10px !important;
            width: 100% !important;
          }
          #aiProposalGuidanceModal #edit_table_schedule tr.edit-schedule-row {
            display: grid !important;
            grid-template-columns: repeat(12, 1fr) !important;
            gap: 8px !important;
            padding: 12px !important;
            background: var(--aig-bg-subtle, #f8fafc) !important;
            border: 1px solid var(--aig-border, #e2e8f0) !important;
            border-radius: 8px !important;
            width: 100% !important;
            box-sizing: border-box !important;
          }
          [data-theme="dark"] #aiProposalGuidanceModal #edit_table_schedule tr.edit-schedule-row {
            background: var(--aig-card-bg, #15243C) !important;
            border-color: var(--aig-border, #1E2D45) !important;
          }
          #aiProposalGuidanceModal #edit_table_schedule td {
            display: block !important;
            padding: 0 !important;
            border: none !important;
            min-width: 0 !important;
            width: auto !important;
            background: transparent !important;
          }
          #aiProposalGuidanceModal #edit_table_schedule td:nth-child(1) {
            grid-column: 1 / 10 !important;
            grid-row: 1 !important;
          }
          #aiProposalGuidanceModal #edit_table_schedule td:nth-child(1)::before {
            content: "Time" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }
          #aiProposalGuidanceModal #edit_table_schedule td:nth-child(5) {
            grid-column: 10 / 13 !important;
            grid-row: 1 !important;
            display: flex !important;
            justify-content: flex-end !important;
            align-items: flex-end !important;
          }
          #aiProposalGuidanceModal #edit_table_schedule td:nth-child(5) button {
            width: 32px !important;
            height: 32px !important;
            padding: 0 !important;
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
          }
          #aiProposalGuidanceModal #edit_table_schedule td:nth-child(2) {
            grid-column: 1 / 13 !important;
            grid-row: 2 !important;
          }
          #aiProposalGuidanceModal #edit_table_schedule td:nth-child(2)::before {
            content: "Program Segment *" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }
          #aiProposalGuidanceModal #edit_table_schedule td:nth-child(3) {
            grid-column: 1 / 13 !important;
            grid-row: 3 !important;
          }
          #aiProposalGuidanceModal #edit_table_schedule td:nth-child(3)::before {
            content: "Description" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }
          #aiProposalGuidanceModal #edit_table_schedule td:nth-child(4) {
            grid-column: 1 / 13 !important;
            grid-row: 4 !important;
          }
          #aiProposalGuidanceModal #edit_table_schedule td:nth-child(4)::before {
            content: "In-Charge (PIC)" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }

          /* Materials Edit Mobile Cards */
          #aiProposalGuidanceModal #edit_table_materials thead {
            display: none !important;
          }
          #aiProposalGuidanceModal #edit_table_materials,
          #aiProposalGuidanceModal #edit_table_materials tbody {
            display: flex !important;
            flex-direction: column !important;
            gap: 10px !important;
            width: 100% !important;
          }
          #aiProposalGuidanceModal #edit_table_materials tr.edit-mat-row {
            display: grid !important;
            grid-template-columns: repeat(12, 1fr) !important;
            gap: 8px !important;
            padding: 12px !important;
            background: var(--aig-bg-subtle, #f8fafc) !important;
            border: 1px solid var(--aig-border, #e2e8f0) !important;
            border-radius: 8px !important;
            width: 100% !important;
            box-sizing: border-box !important;
          }
          [data-theme="dark"] #aiProposalGuidanceModal #edit_table_materials tr.edit-mat-row {
            background: var(--aig-card-bg, #15243C) !important;
            border-color: var(--aig-border, #1E2D45) !important;
          }
          #aiProposalGuidanceModal #edit_table_materials td {
            display: block !important;
            padding: 0 !important;
            border: none !important;
            min-width: 0 !important;
            width: auto !important;
            background: transparent !important;
          }
          #aiProposalGuidanceModal #edit_table_materials td:nth-child(1) {
            grid-column: 1 / 10 !important;
            grid-row: 1 !important;
          }
          #aiProposalGuidanceModal #edit_table_materials td:nth-child(1)::before {
            content: "Item Name *" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }
          #aiProposalGuidanceModal #edit_table_materials td:nth-child(8) {
            grid-column: 10 / 13 !important;
            grid-row: 1 !important;
            display: flex !important;
            justify-content: flex-end !important;
            align-items: flex-end !important;
          }
          #aiProposalGuidanceModal #edit_table_materials td:nth-child(8) button {
            width: 32px !important;
            height: 32px !important;
            padding: 0 !important;
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
          }
          #aiProposalGuidanceModal #edit_table_materials td:nth-child(2) {
            grid-column: 1 / 13 !important;
            grid-row: 2 !important;
          }
          #aiProposalGuidanceModal #edit_table_materials td:nth-child(2)::before {
            content: "Description" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }
          #aiProposalGuidanceModal #edit_table_materials td:nth-child(4) {
            grid-column: 1 / 9 !important;
            grid-row: 3 !important;
          }
          #aiProposalGuidanceModal #edit_table_materials td:nth-child(4)::before {
            content: "Provider / Supplier *" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }
          #aiProposalGuidanceModal #edit_table_materials td:nth-child(3) {
            grid-column: 9 / 13 !important;
            grid-row: 3 !important;
          }
          #aiProposalGuidanceModal #edit_table_materials td:nth-child(3)::before {
            content: "Qty *" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }
          #aiProposalGuidanceModal #edit_table_materials td:nth-child(5) {
            grid-column: 1 / 13 !important;
            grid-row: 4 !important;
          }
          #aiProposalGuidanceModal #edit_table_materials td:nth-child(5)::before {
            content: "Billing Unit" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }
          #aiProposalGuidanceModal #edit_table_materials td:nth-child(6) {
            grid-column: 1 / 7 !important;
            grid-row: 5 !important;
          }
          #aiProposalGuidanceModal #edit_table_materials td:nth-child(6)::before {
            content: "Rate (₱)" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }
          #aiProposalGuidanceModal #edit_table_materials td:nth-child(7) {
            grid-column: 7 / 13 !important;
            grid-row: 5 !important;
          }
          #aiProposalGuidanceModal #edit_table_materials td:nth-child(7)::before {
            content: "Est. Cost (₱)" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }

          /* People Edit Mobile Cards */
          #aiProposalGuidanceModal #edit_table_people thead {
            display: none !important;
          }
          #aiProposalGuidanceModal #edit_table_people,
          #aiProposalGuidanceModal #edit_table_people tbody {
            display: flex !important;
            flex-direction: column !important;
            gap: 10px !important;
            width: 100% !important;
          }
          #aiProposalGuidanceModal #edit_table_people tr.edit-people-row {
            display: grid !important;
            grid-template-columns: repeat(12, 1fr) !important;
            gap: 8px !important;
            padding: 12px !important;
            background: var(--aig-bg-subtle, #f8fafc) !important;
            border: 1px solid var(--aig-border, #e2e8f0) !important;
            border-radius: 8px !important;
            width: 100% !important;
            box-sizing: border-box !important;
          }
          [data-theme="dark"] #aiProposalGuidanceModal #edit_table_people tr.edit-people-row {
            background: var(--aig-card-bg, #15243C) !important;
            border-color: var(--aig-border, #1E2D45) !important;
          }
          #aiProposalGuidanceModal #edit_table_people td {
            display: block !important;
            padding: 0 !important;
            border: none !important;
            min-width: 0 !important;
            width: auto !important;
            background: transparent !important;
          }
          #aiProposalGuidanceModal #edit_table_people td:nth-child(1) {
            grid-column: 1 / 10 !important;
            grid-row: 1 !important;
          }
          #aiProposalGuidanceModal #edit_table_people td:nth-child(1)::before {
            content: "Role *" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }
          #aiProposalGuidanceModal #edit_table_people td:nth-child(4) {
            grid-column: 10 / 13 !important;
            grid-row: 1 !important;
            display: flex !important;
            justify-content: flex-end !important;
            align-items: flex-end !important;
          }
          #aiProposalGuidanceModal #edit_table_people td:nth-child(4) button {
            width: 32px !important;
            height: 32px !important;
            padding: 0 !important;
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
          }
          #aiProposalGuidanceModal #edit_table_people td:nth-child(2) {
            grid-column: 1 / 8 !important;
            grid-row: 2 !important;
          }
          #aiProposalGuidanceModal #edit_table_people td:nth-child(2)::before {
            content: "Assigned Person *" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }
          #aiProposalGuidanceModal #edit_table_people td:nth-child(3) {
            grid-column: 8 / 13 !important;
            grid-row: 2 !important;
          }
          #aiProposalGuidanceModal #edit_table_people td:nth-child(3)::before {
            content: "Type" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }

          /* Faculty Tasks Edit Mobile Cards */
          #aiProposalGuidanceModal #edit_table_faculty_tasks thead {
            display: none !important;
          }
          #aiProposalGuidanceModal #edit_table_faculty_tasks,
          #aiProposalGuidanceModal #edit_table_faculty_tasks tbody {
            display: flex !important;
            flex-direction: column !important;
            gap: 10px !important;
            width: 100% !important;
          }
          #aiProposalGuidanceModal #edit_table_faculty_tasks tr.edit-ft-row {
            display: grid !important;
            grid-template-columns: repeat(12, 1fr) !important;
            gap: 8px !important;
            padding: 12px !important;
            background: var(--aig-bg-subtle, #f8fafc) !important;
            border: 1px solid var(--aig-border, #e2e8f0) !important;
            border-radius: 8px !important;
            width: 100% !important;
            box-sizing: border-box !important;
          }
          [data-theme="dark"] #aiProposalGuidanceModal #edit_table_faculty_tasks tr.edit-ft-row {
            background: var(--aig-card-bg, #15243C) !important;
            border-color: var(--aig-border, #1E2D45) !important;
          }
          #aiProposalGuidanceModal #edit_table_faculty_tasks td {
            display: block !important;
            padding: 0 !important;
            border: none !important;
            min-width: 0 !important;
            width: auto !important;
            background: transparent !important;
          }
          #aiProposalGuidanceModal #edit_table_faculty_tasks td:nth-child(1) {
            grid-column: 1 / 10 !important;
            grid-row: 1 !important;
          }
          #aiProposalGuidanceModal #edit_table_faculty_tasks td:nth-child(1)::before {
            content: "Specific Task *" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }
          #aiProposalGuidanceModal #edit_table_faculty_tasks td:nth-child(5) {
            grid-column: 10 / 13 !important;
            grid-row: 1 !important;
            display: flex !important;
            justify-content: flex-end !important;
            align-items: flex-end !important;
          }
          #aiProposalGuidanceModal #edit_table_faculty_tasks td:nth-child(5) button {
            width: 32px !important;
            height: 32px !important;
            padding: 0 !important;
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
          }
          #aiProposalGuidanceModal #edit_table_faculty_tasks td:nth-child(2) {
            grid-column: 1 / 13 !important;
            grid-row: 2 !important;
          }
          #aiProposalGuidanceModal #edit_table_faculty_tasks td:nth-child(2)::before {
            content: "Contribution / Deliverable" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }
          #aiProposalGuidanceModal #edit_table_faculty_tasks td:nth-child(3) {
            grid-column: 1 / 7 !important;
            grid-row: 3 !important;
          }
          #aiProposalGuidanceModal #edit_table_faculty_tasks td:nth-child(3)::before {
            content: "Faculty Role" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }
          #aiProposalGuidanceModal #edit_table_faculty_tasks td:nth-child(4) {
            grid-column: 7 / 13 !important;
            grid-row: 3 !important;
          }
          #aiProposalGuidanceModal #edit_table_faculty_tasks td:nth-child(4)::before {
            content: "Due Date" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }

          /* Evaluation KPI Edit Mobile Cards */
          #aiProposalGuidanceModal #edit_table_evaluation_kpi thead {
            display: none !important;
          }
          #aiProposalGuidanceModal #edit_table_evaluation_kpi,
          #aiProposalGuidanceModal #edit_table_evaluation_kpi tbody {
            display: flex !important;
            flex-direction: column !important;
            gap: 10px !important;
            width: 100% !important;
          }
          #aiProposalGuidanceModal #edit_table_evaluation_kpi tr.edit-kpi-row {
            display: grid !important;
            grid-template-columns: repeat(12, 1fr) !important;
            gap: 8px !important;
            padding: 12px !important;
            background: var(--aig-bg-subtle, #f8fafc) !important;
            border: 1px solid var(--aig-border, #e2e8f0) !important;
            border-radius: 8px !important;
            width: 100% !important;
            box-sizing: border-box !important;
          }
          [data-theme="dark"] #aiProposalGuidanceModal #edit_table_evaluation_kpi tr.edit-kpi-row {
            background: var(--aig-card-bg, #15243C) !important;
            border-color: var(--aig-border, #1E2D45) !important;
          }
          #aiProposalGuidanceModal #edit_table_evaluation_kpi td {
            display: block !important;
            padding: 0 !important;
            border: none !important;
            min-width: 0 !important;
            width: auto !important;
            background: transparent !important;
          }
          #aiProposalGuidanceModal #edit_table_evaluation_kpi td:nth-child(1) {
            grid-column: 1 / 10 !important;
            grid-row: 1 !important;
          }
          #aiProposalGuidanceModal #edit_table_evaluation_kpi td:nth-child(1)::before {
            content: "Evaluation Indicator *" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }
          #aiProposalGuidanceModal #edit_table_evaluation_kpi td:nth-child(4) {
            grid-column: 10 / 13 !important;
            grid-row: 1 !important;
            display: flex !important;
            justify-content: flex-end !important;
            align-items: flex-end !important;
          }
          #aiProposalGuidanceModal #edit_table_evaluation_kpi td:nth-child(4) button {
            width: 32px !important;
            height: 32px !important;
            padding: 0 !important;
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
          }
          #aiProposalGuidanceModal #edit_table_evaluation_kpi td:nth-child(2) {
            grid-column: 1 / 13 !important;
            grid-row: 2 !important;
          }
          #aiProposalGuidanceModal #edit_table_evaluation_kpi td:nth-child(2)::before {
            content: "Measurable Target *" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }
          #aiProposalGuidanceModal #edit_table_evaluation_kpi td:nth-child(3) {
            grid-column: 1 / 13 !important;
            grid-row: 3 !important;
          }
          #aiProposalGuidanceModal #edit_table_evaluation_kpi td:nth-child(3)::before {
            content: "Evaluation Method" !important;
            font-size: 0.70rem !important;
            font-weight: 600 !important;
            color: var(--aig-text-muted) !important;
            display: block !important;
            margin-bottom: 2px !important;
          }
        }

        [data-theme="dark"] #aiProposalGuidanceModal,
        html[data-theme="dark"] #aiProposalGuidanceModal,
        body.dark-mode #aiProposalGuidanceModal {
          --aig-bg-backdrop:    rgba(7, 14, 24, 0.85);
          --aig-bg-modal:       #0F1B2E;
          --aig-bg-header:      #0B1524;
          --aig-bg-panel-left:  #15243C;
          --aig-bg-panel-right: #0F1B2E;
          --aig-bg-box:         #0B1524;
          --aig-bg-subtle:      #0B1524;
          --aig-text-main:      #FFFFFF;
          --aig-text-secondary: #CBD5E1;
          --aig-text-muted:     #8899B2;
          --aig-border:         #1E2D45;
          --aig-border-subtle:  #162438;
          --aig-card-bg:        #15243C;
          --aig-badge-bg:       rgba(2, 132, 199, 0.22);
          --aig-badge-color:    #38BDF8;
          --aig-table-th-bg:    #0B1524;
          --aig-table-border:   #1E2D45;
          --aig-table-td-border:#162438;
          --aig-input-bg:       #070E18;
          --aig-input-color:    #FFFFFF;
          --aig-input-border:   #1E2D45;
          --aig-pill-bg:        #15243C;
          --aig-pill-color:     #CBD5E1;
        }

        #aiProposalGuidanceModal .modal-content {
          background: var(--aig-bg-modal) !important;
          color: var(--aig-text-main) !important;
          border: 1px solid var(--aig-border) !important;
          box-shadow: 0 16px 48px rgba(0, 0, 0, 0.35);
        }

        #aiProposalGuidanceModal .modal-header {
          background: var(--aig-bg-header) !important;
          border-bottom: 1px solid var(--aig-border) !important;
          color: var(--aig-text-main) !important;
        }

        #aiProposalGuidanceModal .modal-footer {
          background: var(--aig-bg-header) !important;
          border-top: 1px solid var(--aig-border) !important;
          color: var(--aig-text-muted) !important;
        }

        #aiProposalGuidanceModal .ai-guidance-left-panel {
          background: var(--aig-bg-panel-left) !important;
          border: 1.5px solid var(--aig-border) !important;
          color: var(--aig-text-main) !important;
          border-radius: 12px;
          padding: 16px;
          display: flex;
          flex-direction: column;
          justify-content: space-between;
          gap: 14px;
          min-width: 0;
          max-width: 100%;
          box-sizing: border-box;
        }

        #aiProposalGuidanceModal .ai-guidance-right-panel {
          background: var(--aig-bg-panel-right) !important;
          border: 1.5px solid var(--aig-border) !important;
          color: var(--aig-text-main) !important;
          border-radius: 12px;
          padding: 16px;
          display: flex;
          flex-direction: column;
          min-height: 480px;
          min-width: 0 !important;
          max-width: 100% !important;
          width: 100% !important;
          overflow-x: hidden !important;
          box-sizing: border-box !important;
        }

        #aiProposalGuidanceModal .ai-context-title-box {
          background: var(--aig-bg-box) !important;
          border: 1px solid var(--aig-border) !important;
          border-radius: 8px;
          padding: 12px;
          margin-bottom: 16px;
        }

        #aiProposalGuidanceModal .ai-title-badge {
          background: var(--aig-badge-bg) !important;
          color: var(--aig-badge-color) !important;
          border: 1px solid var(--aig-border) !important;
          font-size: 0.65rem;
          font-weight: 700;
          padding: 2px 8px;
          border-radius: 999px;
        }

        #aiProposalGuidanceModal .ai-title-display {
          font-size: 0.85rem;
          font-weight: 700;
          color: var(--aig-text-main) !important;
          line-height: 1.35;
        }

        #aiProposalGuidanceModal .ai-section-item-label {
          display: flex;
          align-items: center;
          gap: 8px;
          font-size: 0.82rem;
          color: var(--aig-text-main) !important;
          cursor: pointer;
          user-select: none;
          margin: 0;
          padding: 5px 8px;
          border-radius: 6px;
          transition: background 0.15s ease;
        }

        #aiProposalGuidanceModal .ai-section-item-label:hover {
          background: rgba(2, 132, 199, 0.12) !important;
        }

        #aiProposalGuidanceModal .ai-card-item {
          background: var(--aig-card-bg) !important;
          border: 1px solid var(--aig-border) !important;
          color: var(--aig-text-main) !important;
          border-radius: 10px;
          padding: 14px 16px;
          margin-bottom: 14px;
          box-shadow: 0 1px 4px rgba(0,0,0,0.06);
          transition: border-color 0.15s ease, box-shadow 0.15s ease;
          min-width: 0 !important;
          max-width: 100% !important;
          width: 100% !important;
          box-sizing: border-box !important;
          overflow-x: hidden !important;
        }

        #aiProposalGuidanceModal .ai-card-item:hover {
          border-color: var(--sti-blue, #0284C7) !important;
          box-shadow: 0 4px 14px rgba(0,0,0,0.2) !important;
        }

        #aiProposalGuidanceModal .ai-card-item.applied {
          border-color: #10B981 !important;
          background: rgba(16, 185, 129, 0.12) !important;
        }

        #aiProposalGuidanceModal .ai-card-header {
          display: flex;
          justify-content: space-between;
          align-items: center;
          flex-wrap: wrap;
          gap: 8px;
          margin-bottom: 12px;
          padding-bottom: 10px;
          border-bottom: 1px solid var(--aig-border) !important;
          min-width: 0;
          width: 100%;
          box-sizing: border-box;
        }

        #aiProposalGuidanceModal .ai-card-title {
          font-size: 0.92rem;
          font-weight: 700;
          color: var(--aig-text-main) !important;
        }

        #aiProposalGuidanceModal .ai-preview-box {
          background: var(--aig-bg-subtle) !important;
          border: 1px solid var(--aig-border) !important;
          color: var(--aig-text-secondary) !important;
          border-radius: 6px;
          padding: 10px 12px;
          line-height: 1.45;
          word-break: break-word;
          overflow-wrap: anywhere;
        }

        #aiProposalGuidanceModal .ai-label-header {
          color: var(--aig-text-main) !important;
          font-weight: 700;
          display: block;
          margin-bottom: 3px;
          font-size: 0.82rem;
        }

        #aiProposalGuidanceModal .ai-preview-table {
          width: 100% !important;
          max-width: 100% !important;
          min-width: 0 !important;
          table-layout: auto !important;
          font-size: 0.76rem !important;
          border-collapse: collapse !important;
          box-sizing: border-box !important;
        }

        #aiProposalGuidanceModal .ai-preview-table th {
          background: var(--aig-table-th-bg) !important;
          color: var(--aig-text-main) !important;
          border-bottom: 1px solid var(--aig-table-border) !important;
          padding: 6px 5px !important;
          font-weight: 700 !important;
          font-size: 0.72rem !important;
          white-space: normal !important;
          word-break: break-word !important;
          line-height: 1.25 !important;
        }

        #aiProposalGuidanceModal .ai-preview-table td {
          color: var(--aig-text-main) !important;
          border-bottom: 1px solid var(--aig-table-td-border) !important;
          padding: 6px 5px !important;
          white-space: normal !important;
          word-break: break-word !important;
          overflow-wrap: break-word !important;
          vertical-align: middle !important;
          font-size: 0.74rem !important;
        }

        #aiProposalGuidanceModal .ai-person-pill {
          display: inline-flex;
          align-items: center;
          gap: 6px;
          background: var(--aig-bg-subtle) !important;
          border: 1px solid var(--aig-border) !important;
          color: var(--aig-text-main) !important;
          padding: 4px 10px;
          border-radius: 6px;
          font-size: 0.78rem;
        }

        #aiProposalGuidanceModal .ai-schedule-row {
          display: flex;
          gap: 10px;
          align-items: flex-start;
          font-size: 0.80rem;
          padding: 6px 0;
          border-bottom: 1px dashed var(--aig-border) !important;
          color: var(--aig-text-main) !important;
        }

        #aiProposalGuidanceModal .ai-task-card {
          background: var(--aig-bg-subtle) !important;
          border: 1px solid var(--aig-border) !important;
          padding: 8px 10px;
          border-radius: 6px;
          font-size: 0.80rem;
          margin-bottom: 6px;
          color: var(--aig-text-main) !important;
        }

        #aiProposalGuidanceModal .ai-kpi-card {
          display: flex;
          justify-content: space-between;
          align-items: center;
          background: var(--aig-bg-subtle) !important;
          border: 1px solid var(--aig-border) !important;
          padding: 8px 12px;
          border-radius: 6px;
          font-size: 0.80rem;
          margin-bottom: 6px;
          color: var(--aig-text-main) !important;
        }

        #aiProposalGuidanceModal .ai-kpi-target-badge {
          font-weight: 700;
          color: #16A34A !important;
          background: #DCFCE7 !important;
          padding: 2px 8px;
          border-radius: 6px;
          font-size: 0.75rem;
        }

        [data-theme="dark"] #aiProposalGuidanceModal .ai-kpi-target-badge,
        html[data-theme="dark"] #aiProposalGuidanceModal .ai-kpi-target-badge {
          color: #4ADE80 !important;
          background: rgba(34, 197, 94, 0.18) !important;
          border: 1px solid rgba(34, 197, 94, 0.3) !important;
        }

        #aiProposalGuidanceModal .ai-applied-badge {
          font-size: 0.68rem;
          font-weight: 700;
          color: #16A34A !important;
          background: #DCFCE7 !important;
          padding: 2px 8px;
          border-radius: 999px;
        }

        [data-theme="dark"] #aiProposalGuidanceModal .ai-applied-badge,
        html[data-theme="dark"] #aiProposalGuidanceModal .ai-applied-badge {
          color: #4ADE80 !important;
          background: rgba(34, 197, 94, 0.18) !important;
        }

        #aiProposalGuidanceModal .ai-ready-badge {
          font-size: 0.68rem;
          font-weight: 600;
          color: var(--aig-text-muted) !important;
          background: var(--aig-bg-subtle) !important;
          border: 1px solid var(--aig-border) !important;
          padding: 2px 8px;
          border-radius: 999px;
        }

        #aiProposalGuidanceModal .ai-notice-box {
          background: var(--aig-badge-bg) !important;
          border: 1px solid var(--aig-border) !important;
          color: var(--aig-badge-color) !important;
          padding: 6px 10px;
          border-radius: 6px;
          font-size: 0.75rem;
          display: flex;
          align-items: center;
          gap: 6px;
        }

        #aiProposalGuidanceModal .ai-empty-title,
        #aiProposalGuidanceModal .ai-loading-title {
          font-size: 1rem;
          font-weight: 700;
          color: var(--aig-text-main) !important;
          margin-bottom: 8px;
        }

        #aiProposalGuidanceModal .ai-empty-desc,
        #aiProposalGuidanceModal .ai-loading-desc {
          font-size: 0.84rem;
          max-width: 440px;
          margin: 0 auto 18px auto;
          line-height: 1.5;
          color: var(--aig-text-muted) !important;
        }

        #aiProposalGuidanceModal .ai-empty-pill {
          display: inline-block;
          background: var(--aig-pill-bg) !important;
          border: 1px solid var(--aig-border) !important;
          color: var(--aig-pill-color) !important;
          padding: 6px 14px;
          border-radius: 999px;
          font-size: 0.75rem;
        }

        #aiProposalGuidanceModal .ai-text-main {
          color: var(--aig-text-main) !important;
        }

        #aiProposalGuidanceModal .ai-text-secondary {
          color: var(--aig-text-secondary) !important;
        }

        #aiProposalGuidanceModal .ai-text-muted {
          color: var(--aig-text-muted) !important;
        }

        #aiProposalGuidanceModal .form-control {
          background: var(--aig-input-bg) !important;
          color: var(--aig-input-color) !important;
          border: 1px solid var(--aig-input-border) !important;
        }

        #aiProposalGuidanceModal .ai-btn-action {
          font-size: 0.74rem;
          padding: 4px 10px;
          font-weight: 600;
          border-radius: 6px;
          background: var(--aig-card-bg) !important;
          border: 1px solid var(--aig-border) !important;
          color: var(--aig-text-main) !important;
          cursor: pointer;
        }

        #aiProposalGuidanceModal .ai-btn-close-footer {
          font-size: 0.82rem;
          padding: 6px 18px;
          border-radius: 6px;
          background: var(--aig-card-bg) !important;
          border: 1px solid var(--aig-border) !important;
          color: var(--aig-text-main) !important;
          cursor: pointer;
        }

        .ai-toast-notify {
          position: fixed;
          bottom: 24px;
          right: 24px;
          background: #0A1628;
          color: #FFFFFF;
          padding: 12px 20px;
          border-radius: 8px;
          font-size: 0.86rem;
          font-weight: 600;
          box-shadow: 0 8px 24px rgba(0,0,0,0.28);
          z-index: 1080;
          display: flex;
          align-items: center;
          gap: 10px;
          animation: aiToastIn 0.25s ease;
        }
        @keyframes aiToastIn {
          from { opacity: 0; transform: translateY(12px); }
          to   { opacity: 1; transform: translateY(0); }
        }
      `;
      document.head.appendChild(style);
    }

    let modal = document.getElementById('aiProposalGuidanceModal');
    if (!modal) {
      modal = document.createElement('div');
      modal.id = 'aiProposalGuidanceModal';
      modal.className = 'modal fade';
      modal.tabIndex = -1;
      modal.setAttribute('aria-hidden', 'true');
      modal.style.display = 'none';
      modal.style.position = 'fixed';
      modal.style.inset = '0';
      modal.style.background = 'var(--aig-bg-backdrop, rgba(10, 22, 40, 0.75))';
      modal.style.backdropFilter = 'blur(8px)';
      modal.style.webkitBackdropFilter = 'blur(8px)';
      modal.style.zIndex = '1060';
      modal.style.overflowY = 'auto';
      modal.style.padding = '16px';

      modal.innerHTML = `
        <div class="modal-dialog modal-dialog-centered" style="margin: 1rem auto; box-sizing: border-box !important;">
          <div class="modal-content" style="border-radius: 14px; overflow: hidden; font-family: 'Plus Jakarta Sans', sans-serif; max-width: 100%; width: 100%; box-sizing: border-box;">
            
            <!-- Modal Header -->
            <div class="modal-header" style="padding: 16px 22px; display: flex; align-items: center; justify-content: space-between;">
              <div style="display: flex; align-items: center; gap: 10px; min-width: 0;">
                <span style="font-size: 1.4rem; flex-shrink: 0;">✨</span>
                <div style="min-width: 0;">
                  <h5 class="ai-text-main" style="margin: 0; font-size: 1.15rem; font-weight: 800; letter-spacing: -0.01em;">
                    AI Proposal Guidance
                  </h5>
                  <span class="ai-text-muted" style="font-size: 0.76rem;">
                    Generate, review, edit, and selectively apply AI suggestions to your proposal form
                  </span>
                </div>
              </div>
              <button type="button" onclick="AIProposalGuidance.closeModal()" aria-label="Close" class="ai-text-muted" style="background: none; border: none; font-size: 1.5rem; cursor: pointer; padding: 2px 8px; border-radius: 6px; line-height: 1; flex-shrink: 0;">&times;</button>
            </div>

            <!-- Modal Body (Two-Panel Layout) -->
            <div class="modal-body" style="padding: 16px; max-height: calc(90vh - 120px); overflow-y: auto; overflow-x: hidden !important; box-sizing: border-box; width: 100%; max-width: 100%;">
              <div class="ai-guidance-layout">

                <!-- LEFT PANEL: Generate Proposal Content -->
                <div class="ai-guidance-left-panel">
                  <div>
                    <h6 class="ai-text-main" style="font-size: 0.95rem; font-weight: 800; margin: 0 0 12px 0; display: flex; align-items: center; gap: 6px;">
                      <span>⚙️</span> Generate Proposal Content
                    </h6>

                    <!-- Activity Title Context Box (Manual, Protected) -->
                    <div class="ai-context-title-box">
                      <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 5px;">
                        <span class="ai-text-muted" style="font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.03em;">Activity Title</span>
                        <span class="ai-title-badge">Manual (Protected)</span>
                      </div>
                      <div id="aiContextTitleDisplay" class="ai-title-display">
                        <em>Loading title...</em>
                      </div>
                      <div class="ai-text-muted" style="font-size: 0.70rem; margin-top: 4px;">
                        * Title is manually provided and will NEVER be changed by AI.
                      </div>
                    </div>

                    <!-- Section Checkboxes -->
                    <div style="margin-bottom: 10px; display: flex; justify-content: space-between; align-items: center;">
                      <span class="ai-text-secondary" style="font-size: 0.78rem; font-weight: 700;">Sections to Generate:</span>
                      <div style="display: flex; gap: 8px; font-size: 0.72rem;">
                        <a href="javascript:void(0)" onclick="AIProposalGuidance.toggleAllSections(true)" style="color: #0284C7; text-decoration: none; font-weight: 600;">Select All</a>
                        <span class="ai-text-muted">|</span>
                        <a href="javascript:void(0)" onclick="AIProposalGuidance.toggleAllSections(false)" class="ai-text-muted" style="text-decoration: none; font-weight: 600;">Clear</a>
                      </div>
                    </div>

                    <div id="aiSectionCheckboxes" style="display: flex; flex-direction: column; gap: 8px;">
                      <!-- Populated dynamically -->
                    </div>
                  </div>

                  <!-- Generate Button -->
                  <div style="padding-top: 12px; border-top: 1px solid var(--aig-border, #E2E8F0);">
                    <button type="button" id="btnGenerateAI" class="btn btn-primary" onclick="AIProposalGuidance.generateSections()" style="width: 100%; display: flex; justify-content: center; align-items: center; gap: 8px; padding: 11px 16px; font-size: 0.88rem; font-weight: 700; border-radius: 8px; background: var(--sti-blue, #0284C7); border: none; color: #FFFFFF; cursor: pointer; transition: background 0.15s ease;">
                      <span>✨</span> Generate with AI
                    </button>
                    <div class="ai-text-muted" style="font-size: 0.68rem; text-align: center; margin-top: 6px;">
                      Suggestions will preview on the right before applying.
                    </div>
                  </div>
                </div>

                <!-- RIGHT PANEL: AI Suggestions for Your Proposal -->
                <div class="ai-guidance-right-panel">
                  
                  <!-- Right Panel Toolbar -->
                  <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; padding-bottom: 12px; border-bottom: 1px solid var(--aig-border, #E2E8F0); margin-bottom: 14px; min-width: 0; width: 100%; box-sizing: border-box;">
                    <div style="min-width: 0; flex: 1 1 200px;">
                      <h6 class="ai-text-main" style="font-size: 0.95rem; font-weight: 800; margin: 0 0 2px 0;">
                        AI Suggestions for Your Proposal
                      </h6>
                      <span id="aiSuggestionsStatus" class="ai-text-muted" style="font-size: 0.74rem;">
                        Select sections and click "Generate with AI" to preview.
                      </span>
                    </div>

                    <!-- Action Controls -->
                    <div id="aiRightPanelActions" style="display: none; align-items: center; gap: 6px; flex-wrap: wrap; justify-content: flex-end;">
                      <button type="button" class="btn btn-outline btn-sm ai-btn-action" onclick="AIProposalGuidance.generateSections(true)" style="display: inline-flex; align-items: center; gap: 4px; font-size: 0.74rem; padding: 4px 10px; white-space: nowrap;">
                        <span>🔄</span> Regenerate
                      </button>
                      <button type="button" id="btnApplySelected" class="btn btn-outline btn-sm ai-btn-action" onclick="AIProposalGuidance.applySelected()" style="border-color: #0284C7; color: #0284C7; font-size: 0.74rem; padding: 4px 10px; white-space: nowrap;">
                        Apply Selected (0)
                      </button>
                      <button type="button" class="btn btn-primary btn-sm" onclick="AIProposalGuidance.applyAll()" style="font-size: 0.74rem; padding: 4px 12px; font-weight: 700; border-radius: 6px; background: #0284C7; border: none; color: #FFFFFF; white-space: nowrap;">
                        ✓ Apply All
                      </button>
                    </div>
                  </div>

                  <!-- Dynamic Suggestions Content Container -->
                  <div id="aiSuggestionsContainer" style="flex: 1 1 auto; overflow-y: auto; max-height: calc(88vh - 220px); padding-right: 4px; min-width: 0; width: 100%; box-sizing: border-box;">
                    <!-- Rendered by renderSuggestions() -->
                  </div>

                </div>

              </div>
            </div>

            <!-- Modal Footer -->
            <div class="modal-footer" style="padding: 12px 22px; display: flex; justify-content: space-between; align-items: center;">
              <div class="ai-text-muted" style="font-size: 0.75rem;">
                🔒 Content is applied only when explicitly confirmed. Generating never auto-submits.
              </div>
              <button type="button" class="ai-btn-close-footer" onclick="AIProposalGuidance.closeModal()">
                Close
              </button>
            </div>

          </div>
        </div>
      `;

      // Close modal on backdrop click
      modal.addEventListener('click', (e) => {
        if (e.target === modal) closeModal();
      });

      document.body.appendChild(modal);
    }
    _modalEl = modal;
  }

  function renderCheckboxes() {
    const container = document.getElementById('aiSectionCheckboxes');
    if (!container) return;

    let html = '';
    SECTION_KEYS.forEach((key) => {
      const sec = SECTION_CONFIG[key];
      html += `
        <label class="ai-section-item-label">
          <input type="checkbox" id="chk_sec_${key}" class="ai-section-check" value="${key}" checked style="width: 16px; height: 16px; accent-color: #0284C7; cursor: pointer;">
          <span style="font-size: 0.95rem;">${sec.icon}</span>
          <span>${sec.name}</span>
        </label>
      `;
    });
    container.innerHTML = html;
  }

  function toggleAllSections(checked) {
    SECTION_KEYS.forEach((key) => {
      const chk = document.getElementById(`chk_sec_${key}`);
      if (chk) chk.checked = !!checked;
    });
  }

  function updateContextTitle() {
    const el = document.getElementById('aiContextTitleDisplay');
    if (!el) return;
    const title = getActivityTitle();
    if (title) {
      el.textContent = title;
      el.style.fontStyle = 'normal';
    } else {
      el.innerHTML = '<span style="color:#D97706; font-style:italic;">⚠️ No Activity Title entered yet. Please enter title in Step 1 for context.</span>';
    }
  }

  function showEmptyState() {
    if (_modalEl) _modalEl.classList.remove('has-results');
    const container = document.getElementById('aiSuggestionsContainer');
    const actions = document.getElementById('aiRightPanelActions');
    const status = document.getElementById('aiSuggestionsStatus');
    if (actions) actions.style.display = 'none';
    if (status) status.textContent = 'Select sections and click "Generate with AI" to preview.';
    if (!container) return;

    container.innerHTML = `
      <div style="text-align: center; padding: 60px 20px;">
        <div style="font-size: 3rem; margin-bottom: 14px;">📋</div>
        <h6 class="ai-empty-title">
          Ready to Generate Proposal Suggestions
        </h6>
        <p class="ai-empty-desc">
          Select the sections on the left that you would like AI to assist you with. Suggestions will appear here where you can review, edit, and apply them.
        </p>
        <span class="ai-empty-pill">
          Protected: The Activity Title is preserved and never modified by AI.
        </span>
      </div>
    `;
  }

  function showLoadingState() {
    if (_modalEl) _modalEl.classList.remove('has-results');
    const container = document.getElementById('aiSuggestionsContainer');
    const actions = document.getElementById('aiRightPanelActions');
    const status = document.getElementById('aiSuggestionsStatus');
    if (actions) actions.style.display = 'none';
    if (status) status.textContent = 'Generating suggestions...';
    if (!container) return;

    container.innerHTML = `
      <div style="text-align: center; padding: 80px 20px;">
        <div class="ai-guidance-spinner"></div>
        <h6 class="ai-loading-title">
          Generating Tailored Suggestions...
        </h6>
        <p class="ai-loading-desc">
          Consulting academic guidelines, STI outcome standards, and logistical templates for your selected sections.
        </p>
      </div>
    `;
  }

  function getMissingEventDetails() {
    const form = getFormElement();

    const requiredFields = [
      { id: 'f1_title', name: 'title', label: 'Event Name / Title', getValue: () => getActivityTitle() },
      { id: 'f1_event_date', name: 'event_date', label: 'Date of Event' },
      { id: 'f1_source', name: 'source', label: 'Headed by' },
      { id: 'f1_start_time', name: 'start_time', label: 'Start Time' },
      { id: 'f1_end_time', name: 'end_time', label: 'End Time' },
      { id: 'f1_theme', name: 'theme', label: 'Theme' },
      { id: 'f1_venue', name: 'venue', label: 'Venue' },
      { id: 'f1_venue_address', name: 'venue_address', label: 'Venue Address' }
    ];

    const missing = [];
    requiredFields.forEach((field) => {
      let val = '';
      if (typeof field.getValue === 'function') {
        val = field.getValue();
      } else {
        const el = (form ? form.querySelector(`[name="${field.name}"]`) : null) || document.getElementById(field.id);
        val = el ? el.value.trim() : '';
      }
      if (!val) {
        missing.push(field);
      }
    });

    // Target participants check
    const targetParticipantsEl = (form ? form.querySelector('[name="target_participants"]') : null) || document.getElementById('f1_target_participants');
    const targetCount = targetParticipantsEl ? parseInt(targetParticipantsEl.value, 10) : 0;
    const partSectionInputs = (form ? form.querySelectorAll('.part-section-input') : null) || document.querySelectorAll('.part-section-input');
    let hasSection = false;
    if (partSectionInputs) {
      partSectionInputs.forEach((input) => {
        if (input.value.trim()) hasSection = true;
      });
    }

    if (targetCount <= 0 && !hasSection) {
      missing.push({ id: 'f1_target_participants', name: 'target_participants', label: 'Target Participants' });
    }

    return missing;
  }

  function bindTitleListeners() {
    const titleEl = document.getElementById('f1_title') || document.querySelector('input[name="title"]');
    if (titleEl && !titleEl._aiGuidanceBound && typeof titleEl.addEventListener === 'function') {
      titleEl._aiGuidanceBound = true;
      titleEl.addEventListener('input', () => {
        updateContextTitle();
      });
      titleEl.addEventListener('change', () => {
        updateContextTitle();
      });
    }
  }

  async function checkEventDetailsOrWarn() {
    const missing = getMissingEventDetails();
    if (missing.length > 0) {
      const warningMsg = 'You need to fill up the event details first before you can use the request ai guidance feature.\n\nPlease complete the required fields in Event Details (Step 1) before requesting AI guidance.';

      if (window.STIModal && typeof window.STIModal.alert === 'function') {
        await window.STIModal.alert(warningMsg, {
          title: 'Event Details Required',
          icon: '⚠️',
          variant: 'warning',
          confirmText: 'Fill Up Event Details'
        });
      } else {
        alert('You need to fill up the event details first before you can use the request ai guidance feature.');
      }

      // Automatically navigate user to Step 1 (Event Details)
      if (typeof window.showStep === 'function') {
        window.showStep(1);
      } else {
        const step1Btn = document.querySelector('.wizard-step[data-step="1"]');
        if (step1Btn && typeof step1Btn.click === 'function') {
          step1Btn.click();
        }
      }

      // Focus on the first missing field in Event Details
      const firstMissing = missing[0];
      const form = getFormElement();
      const targetEl = (form ? form.querySelector(`[name="${firstMissing.name}"]`) : null) || document.getElementById(firstMissing.id);
      if (targetEl && typeof targetEl.focus === 'function') {
        setTimeout(() => targetEl.focus(), 120);
      }

      return false;
    }
    return true;
  }

  async function openModal() {
    bindTitleListeners();
    const isReady = await checkEventDetailsOrWarn();
    if (!isReady) return;

    ensureModalDom();
    renderCheckboxes();
    updateContextTitle();
    _modalEl.style.display = 'block';
    _modalEl.classList.add('show');
    document.body.style.overflow = 'hidden';

    // If suggestions haven't been generated yet in this session, show empty state
    if (Object.keys(_currentSuggestions).length === 0) {
      showEmptyState();
    } else {
      renderSuggestions();
    }
  }

  function closeModal() {
    if (!_modalEl) return;
    _modalEl.style.display = 'none';
    _modalEl.classList.remove('show');
    _modalEl.classList.remove('has-results');
    document.body.style.overflow = '';
  }

  async function requestGuidance() {
    await openModal();
  }

  function getSelectedSectionsFromCheckboxes() {
    const selected = [];
    SECTION_KEYS.forEach((key) => {
      const chk = document.getElementById(`chk_sec_${key}`);
      if (chk && chk.checked) {
        selected.push(key);
      }
    });
    return selected;
  }

  async function generateSections(forceRefresh = false) {
    if (_isLoading) return;

    const isReady = await checkEventDetailsOrWarn();
    if (!isReady) {
      closeModal();
      return;
    }

    const selectedSections = getSelectedSectionsFromCheckboxes();
    if (selectedSections.length === 0) {
      alert('Please select at least one proposal section to generate.');
      return;
    }

    _isLoading = true;
    showLoadingState();

    try {
      const form = getFormElement();
      const title = getActivityTitle();
      const theme = (form?.querySelector('[name="theme"]')?.value || document.getElementById('f1_theme')?.value || '').trim();
      const source = (form?.querySelector('[name="source"]')?.value || document.getElementById('f1_source')?.value || '').trim();
      const eventDate = (form?.querySelector('[name="event_date"]')?.value || document.getElementById('f1_event_date')?.value || '').trim();
      const startTime = (form?.querySelector('[name="start_time"]')?.value || document.getElementById('f1_start_time')?.value || '').trim();
      const endTime = (form?.querySelector('[name="end_time"]')?.value || document.getElementById('f1_end_time')?.value || '').trim();
      const venue = (form?.querySelector('[name="venue"]')?.value || document.getElementById('f1_venue')?.value || '').trim();
      const venueAddress = (form?.querySelector('[name="venue_address"]')?.value || document.getElementById('f1_venue_address')?.value || '').trim();
      const targetParticipants = (form?.querySelector('[name="target_participants"]')?.value || document.getElementById('f1_target_participants')?.value || '50').trim();
      const involvedSubjects = (form?.querySelector('[name="involved_subjects"]')?.value || document.getElementById('f2_involved_subjects')?.value || '').trim();
      const rationale = (form?.querySelector('[name="rationale"]')?.value || document.getElementById('f2_rationale')?.value || '').trim();
      const genObj = (form?.querySelector('[name="general_objectives"]')?.value || document.getElementById('f2_general_objectives')?.value || '').trim();
      const specObj = (form?.querySelector('[name="specific_objectives"]')?.value || document.getElementById('f2_specific_objectives')?.value || '').trim();
      const actIdInput = form?.querySelector('[name="activity_id"]') || form?.querySelector('[name="id"]');
      const activityId = parseInt(actIdInput?.value || window.ACTIVITY_ID || new URLSearchParams(window.location.search).get('id') || '0', 10);

      const payload = {
        action: 'generate_sections',
        activity_id: activityId,
        sections: selectedSections,
        title: title,
        activity_title: title,
        theme: theme,
        source: source,
        event_date: eventDate,
        start_time: startTime,
        end_time: endTime,
        venue: venue,
        venue_address: venueAddress,
        target_participants: targetParticipants,
        involved_subjects: involvedSubjects,
        rationale: rationale,
        general_objectives: genObj,
        specific_objectives: specObj,
        force_refresh: forceRefresh ? 1 : 0
      };

      const baseUrl = getBaseUrl();
      const resp = await fetch(`${baseUrl}/api/ai-proposal-guidance.php`, {
        method: 'POST',
        headers: { 
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest'
        },
        body: JSON.stringify(payload)
      });

      const rawText = await resp.text();
      let data = null;
      try {
        data = JSON.parse(rawText);
      } catch (parseErr) {
        console.warn('AIProposalGuidance received non-JSON response:', rawText);
        throw new Error('AI guidance service is momentarily busy or returned an invalid response. Please try again.');
      }

      if (!resp.ok || !data || !data.success || !data.suggestions) {
        throw new Error((data && data.error) || `HTTP ${resp.status}: Failed to generate section suggestions.`);
      }

      // Set suggestions to strictly the chosen sections only
      _currentSuggestions = {};
      selectedSections.forEach((s) => {
        let secData = data.suggestions ? data.suggestions[s] : null;
        if (!secData && s === 'schedule' && data.suggestions) {
          secData = data.suggestions.program || data.suggestions.program_flow || data.suggestions.agenda || data.suggestions.timeline || data.suggestions.schedule_flow || null;
        }
        if (secData) {
          _currentSuggestions[s] = (s === 'schedule') ? normalizeScheduleData(secData) : secData;
        }
      });
      _editingSections = {};

      // Initialize selection for Apply Selected to include only the newly generated sections
      _selectedForApply.clear();
      Object.keys(_currentSuggestions).forEach((s) => _selectedForApply.add(s));

      renderSuggestions();
      showToast('✨ AI suggestions generated successfully!');

    } catch (err) {
      console.error('AIProposalGuidance error:', err);
      const container = document.getElementById('aiSuggestionsContainer');
      if (container) {
        container.innerHTML = `
          <div class="alert alert-danger" style="margin-top: 20px; border-radius: 8px; padding: 16px; border-left: 5px solid #DC2626;">
            <strong style="display:block; margin-bottom: 6px;">⚠️ Unable to Generate Suggestions</strong>
            <div style="font-size: 0.85rem; line-height: 1.45;">${escapeHtml(err.message || 'An error occurred.')}</div>
            <button type="button" class="btn btn-outline btn-sm" onclick="AIProposalGuidance.generateSections(true)" style="margin-top: 12px;">
              Try Again
            </button>
          </div>
        `;
      }
    } finally {
      _isLoading = false;
    }
  }

  function renderSuggestions() {
    const container = document.getElementById('aiSuggestionsContainer');
    const actions = document.getElementById('aiRightPanelActions');
    const status = document.getElementById('aiSuggestionsStatus');
    if (!container) return;

    const availableKeys = Object.keys(_currentSuggestions);
    if (availableKeys.length === 0) {
      showEmptyState();
      return;
    }

    if (_modalEl) _modalEl.classList.add('has-results');
    if (actions) actions.style.display = 'flex';
    if (status) status.textContent = `${availableKeys.length} section(s) ready for review and application.`;
    updateApplySelectedButton();

    let html = '';
    SECTION_KEYS.forEach((secKey) => {
      if (!_currentSuggestions[secKey]) return;

      const sec = SECTION_CONFIG[secKey];
      const data = _currentSuggestions[secKey];
      const isApplied = _appliedSections.has(secKey);
      const isSelected = _selectedForApply.has(secKey);
      const isEditing = !!_editingSections[secKey];

      html += `
        <div class="ai-card-item ${isApplied ? 'applied' : ''}" id="aiCard_${secKey}">
          <!-- Card Header -->
          <div class="ai-card-header">
            <div style="display: flex; align-items: center; gap: 8px;">
              <input type="checkbox" id="chk_apply_${secKey}" ${isSelected ? 'checked' : ''} onchange="AIProposalGuidance.toggleSectionSelection('${secKey}', this.checked)" style="width: 16px; height: 16px; accent-color: #0284C7; cursor: pointer;">
              <span style="font-size: 1.1rem;">${sec.icon}</span>
              <strong class="ai-card-title">${sec.name}</strong>
              ${isApplied ? '<span class="ai-applied-badge">✓ Applied</span>' : '<span class="ai-ready-badge">Ready</span>'}
            </div>

            <!-- Card Actions -->
            <div style="display: flex; align-items: center; gap: 6px;">
              <button type="button" class="btn btn-outline btn-xs ai-btn-action" onclick="AIProposalGuidance.toggleEditSection('${secKey}')">
                ${isEditing ? '✕ Cancel' : '✏️ Edit'}
              </button>
              <button type="button" class="btn btn-primary btn-xs" onclick="AIProposalGuidance.applySection('${secKey}')" style="font-size: 0.74rem; padding: 4px 12px; font-weight: 700; border-radius: 6px; background: #0284C7; border: none; color: #FFFFFF; cursor: pointer;">
                Apply
              </button>
            </div>
          </div>

          <!-- Card Content Body -->
          <div id="aiCardBody_${secKey}">
            ${isEditing ? renderEditView(secKey, data) : renderPreviewView(secKey, data)}
          </div>
        </div>
      `;
    });

    container.innerHTML = html;
  }

  function renderPreviewView(secKey, data) {
    if (!data) return '<em class="ai-text-muted">No content generated.</em>';

    switch (secKey) {
      case 'materials':
        if (!Array.isArray(data) || data.length === 0) return '<em class="ai-text-muted">No materials suggested.</em>';
        let matRows = data.map((m, i) => {
          const rawProv = String(m.provider || '').toLowerCase().trim();
          const isRental = rawProv === 'rental' || rawProv.includes('rental') || rawProv.includes('supplier') || rawProv.includes('external') || rawProv.includes('vendor') || (parseFloat(m.rate || m.cost || 0) > 0 && !rawProv.includes('in_house') && !rawProv.includes('school') && !rawProv.includes('internal'));
          const provBadge = isRental 
            ? '<span style="display:inline-block; padding:2px 6px; border-radius:4px; font-size:0.70rem; font-weight:600; background:#fef3c7; color:#92400e; border:1px solid #fde68a; white-space:nowrap;">Rental (Supplier)</span>'
            : '<span style="display:inline-block; padding:2px 6px; border-radius:4px; font-size:0.70rem; font-weight:600; background:#e0f2fe; color:#0369a1; border:1px solid #bae6fd; white-space:nowrap;">In-House (School)</span>';
          const unitLabel = m.unit === 'per_hour' ? 'Per Hr' : (m.unit === 'per_day' ? 'Per Day' : 'Fixed');
          const rateVal = isRental ? `₱${parseFloat(m.rate !== undefined ? m.rate : (m.cost || 0)).toFixed(2)}` : '<span class="ai-text-muted">—</span>';
          const costVal = isRental ? `₱${parseFloat(m.cost !== undefined ? m.cost : ((parseFloat(m.rate) || 0) * (parseInt(m.qty, 10) || 1))).toFixed(2)}` : '₱0.00';
          return `
            <tr>
              <td style="font-weight:600; min-width:110px; word-break:break-word;">${escapeHtml(m.item || '')}</td>
              <td class="ai-text-muted" style="min-width:130px; word-break:break-word;">${escapeHtml(m.desc || '—')}</td>
              <td style="text-align:center; width:45px;">${m.qty || 1}</td>
              <td style="min-width:115px;">${provBadge}</td>
              <td class="ai-text-muted" style="font-size:0.74rem; text-align:center; width:65px;">${isRental ? unitLabel : '—'}</td>
              <td style="text-align:right; width:75px; white-space:nowrap;">${rateVal}</td>
              <td style="text-align:right; font-weight:600; width:80px; white-space:nowrap;">${costVal}</td>
            </tr>
          `;
        }).join('');
        return `
          <div style="width:100%; max-width:100%; overflow-x:hidden; box-sizing:border-box;">
            <table class="ai-preview-table" id="ai_preview_table_materials">
              <thead>
                <tr>
                  <th style="min-width:110px;">Item</th>
                  <th style="min-width:130px;">Description</th>
                  <th style="text-align:center; width:45px;">Qty</th>
                  <th style="min-width:115px;">Provider / Supplier</th>
                  <th style="text-align:center; width:65px;">Billing Unit</th>
                  <th style="text-align:right; width:75px;">Rate</th>
                  <th style="text-align:right; width:80px;">Est. Cost</th>
                </tr>
              </thead>
              <tbody>${matRows}</tbody>
            </table>
          </div>
        `;

      case 'floor_plan':
        return `
          <div style="font-size: 0.84rem;">
            <strong class="ai-label-header">Layout &amp; Facility Plan Notes:</strong>
            <div class="ai-preview-box">
              ${escapeHtml(data.notes || '')}
            </div>
          </div>
        `;

      case 'people':
        if (!Array.isArray(data)) return '';
        let pplRows = data.map(p => `
          <div class="ai-person-pill">
            <span style="font-weight:700; color:#0284C7;">${escapeHtml(p.role)}:</span>
            <span>${escapeHtml(p.person)}</span>
            <span class="ai-text-muted" style="font-size:0.68rem;">(${escapeHtml(p.type)})</span>
          </div>
        `).join(' ');
        return `<div style="display:flex; flex-wrap:wrap; gap:8px;">${pplRows}</div>`;

      case 'schedule':
        const schListPreview = normalizeScheduleData(data);
        if (schListPreview.length === 0) {
          return '<div class="ai-text-muted" style="font-size:0.8rem; font-style:italic;">No schedule segments available.</div>';
        }
        let schRows = schListPreview.map(s => `
          <div class="ai-schedule-row">
            <span style="font-weight:700; color:#0284C7; min-width:70px; white-space:nowrap;">${escapeHtml(formatStandardTime(s.time))}</span>
            <div style="flex:1;">
              <strong>${escapeHtml(s.segment)}</strong>
              ${s.desc ? `<span class="ai-text-muted" style="margin-left:4px;">— ${escapeHtml(s.desc)}</span>` : ''}
            </div>
            <span class="ai-text-muted" style="font-size:0.75rem; white-space:nowrap;">PIC: ${escapeHtml(s.pic || '—')}</span>
          </div>
        `).join('');
        return `<div style="display:flex; flex-direction:column; gap:4px;">${schRows}</div>`;

      case 'guidelines':
        return `
          <div style="font-size:0.82rem; display:flex; flex-direction:column; gap:6px;">
            <div>
              <strong class="ai-label-header">Mechanics:</strong>
              <div class="ai-preview-box" style="white-space:pre-line;">${escapeHtml(data.mechanics || '')}</div>
            </div>
            <div>
              <strong class="ai-label-header">Judging Criteria:</strong>
              <div class="ai-preview-box" style="white-space:pre-line;">${escapeHtml(data.criteria || '')}</div>
            </div>
            <div>
              <strong class="ai-label-header">Scoring &amp; Awards:</strong>
              <div class="ai-preview-box">${escapeHtml(data.scoring || '')}${data.regular_awards ? ' · Regular: ' + escapeHtml(data.regular_awards) : ''} · Special: ${escapeHtml(data.awards || '')}</div>
            </div>
          </div>
        `;

      case 'faculty_tasks':
        if (!Array.isArray(data)) return '';
        let ftRows = data.map(t => `
          <div class="ai-task-card">
            <div style="display:flex; justify-content:space-between; align-items:center;">
              <strong>${escapeHtml(t.task)}</strong>
              <span class="ai-text-muted" style="font-size:0.72rem;">Due: ${escapeHtml(t.due_date || 'TBD')}</span>
            </div>
            <div class="ai-text-secondary" style="margin-top:2px;">${escapeHtml(t.contribution || '')} (Role: ${escapeHtml(t.role || 'Faculty')})</div>
          </div>
        `).join('');
        return `<div>${ftRows}</div>`;

      case 'evaluation_kpi':
        if (!Array.isArray(data)) return '';
        let kpiRows = data.map(k => `
          <div class="ai-kpi-card">
            <div>
              <strong>${escapeHtml(k.indicator)}</strong>
              <div class="ai-text-muted" style="font-size:0.74rem;">Method: ${escapeHtml(k.method || 'Evaluation Form')}</div>
            </div>
            <span class="ai-kpi-target-badge">
              Target: ${escapeHtml(k.target)}
            </span>
          </div>
        `).join('');
        return `<div>${kpiRows}</div>`;

      default:
        return `<pre class="ai-preview-box" style="font-size:0.75rem;">${escapeHtml(JSON.stringify(data, null, 2))}</pre>`;
    }
  }

  function renderEditView(secKey, data) {
    switch (secKey) {
      case 'materials':
        const matList = Array.isArray(data) ? data : [];
        let matEditRows = matList.map((m) => {
          const rawProv = String(m.provider || '').toLowerCase().trim();
          const isRental = rawProv === 'rental' || rawProv.includes('rental') || rawProv.includes('supplier') || rawProv.includes('external') || rawProv.includes('vendor') || (parseFloat(m.rate || m.cost || 0) > 0 && !rawProv.includes('in_house') && !rawProv.includes('school') && !rawProv.includes('internal'));
          const provVal = isRental ? 'rental' : 'in_house';
          const unitVal = ['per_hour', 'per_day', 'fixed'].includes(m.unit) ? m.unit : 'fixed';
          const rateVal = isRental ? parseFloat(m.rate !== undefined ? m.rate : (m.cost || 0)).toFixed(2) : '0.00';
          const qtyVal = parseInt(m.qty || 1, 10) || 1;
          const costVal = isRental ? parseFloat(m.cost !== undefined ? m.cost : (parseFloat(rateVal) * qtyVal)).toFixed(2) : '0.00';
          return `
            <tr class="edit-mat-row">
              <td><input type="text" class="form-control edit-mat-item" style="font-size:0.8rem;" value="${escapeHtml(m.item || '')}" placeholder="Item name"></td>
              <td><input type="text" class="form-control edit-mat-desc" style="font-size:0.8rem;" value="${escapeHtml(m.desc || '')}" placeholder="Description"></td>
              <td style="width:70px;"><input type="number" min="1" class="form-control edit-mat-qty" style="font-size:0.8rem;" value="${qtyVal}" oninput="AIProposalGuidance.calcEditMaterialRow(this)"></td>
              <td style="width:140px;">
                <select class="form-control edit-mat-prov" style="font-size:0.8rem;" onchange="AIProposalGuidance.onEditMaterialProviderChange(this)">
                  <option value="in_house" ${provVal === 'in_house' ? 'selected' : ''}>In-House (School)</option>
                  <option value="rental" ${provVal === 'rental' ? 'selected' : ''}>Rental (Supplier)</option>
                </select>
              </td>
              <td style="width:110px;">
                <select class="form-control edit-mat-unit" style="font-size:0.8rem; ${!isRental ? 'opacity:0.6;' : ''}" ${!isRental ? 'disabled' : ''}>
                  <option value="fixed" ${unitVal === 'fixed' ? 'selected' : ''}>Fixed / Item</option>
                  <option value="per_hour" ${unitVal === 'per_hour' ? 'selected' : ''}>Per Hour</option>
                  <option value="per_day" ${unitVal === 'per_day' ? 'selected' : ''}>Per Day</option>
                </select>
              </td>
              <td style="width:85px;"><input type="number" step="0.01" min="0" class="form-control edit-mat-rate" style="font-size:0.8rem; ${!isRental ? 'opacity:0.6;' : ''}" value="${rateVal}" ${!isRental ? 'disabled' : ''} oninput="AIProposalGuidance.calcEditMaterialRow(this)"></td>
              <td style="width:90px;"><input type="number" step="0.01" class="form-control edit-mat-cost" style="font-size:0.8rem; background:#f8fafc; font-weight:600;" value="${costVal}" readonly></td>
              <td style="width:40px; text-align:center;"><button type="button" class="btn btn-outline btn-xs" onclick="AIProposalGuidance.deleteEditRow(this)" style="color:#ef4444; border-color:#fca5a5;">✕</button></td>
            </tr>
          `;
        }).join('');

        return `
          <div style="display:flex; flex-direction:column; gap:8px;">
            <div style="overflow-x:auto;">
              <table class="ai-preview-table" id="edit_table_materials">
                <thead>
                  <tr>
                    <th>Item</th>
                    <th>Description</th>
                    <th style="width:70px;">Qty</th>
                    <th style="width:140px;">Provider</th>
                    <th style="width:110px;">Unit</th>
                    <th style="width:85px;">Rate (₱)</th>
                    <th style="width:90px;">Cost (₱)</th>
                    <th style="width:40px;"></th>
                  </tr>
                </thead>
                <tbody>${matEditRows}</tbody>
              </table>
            </div>
            <div style="display:flex; justify-content:space-between; align-items:center; margin-top:4px;">
              <button type="button" class="btn btn-outline btn-xs" onclick="AIProposalGuidance.addEditRow('materials')" style="font-size:0.75rem; font-weight:600;">+ Add Item</button>
              <div style="display:flex; gap:8px;">
                <button type="button" class="btn btn-outline btn-xs ai-btn-action" onclick="AIProposalGuidance.toggleEditSection('${secKey}')">Cancel</button>
                <button type="button" class="btn btn-primary btn-xs" onclick="AIProposalGuidance.saveSectionEdits('${secKey}')">Save Changes</button>
              </div>
            </div>
          </div>
        `;

      case 'people':
        const pplList = Array.isArray(data) ? data : [];
        let pplEditRows = pplList.map((p) => {
          const rawType = String(p.type || 'Faculty').toLowerCase().trim();
          const normType = (rawType === 'faculty' || rawType === 'staff' || rawType === 'student') ? rawType : 'faculty';
          return `
            <tr class="edit-people-row">
              <td><input type="text" class="form-control edit-ppl-role" style="font-size:0.8rem;" value="${escapeHtml(p.role || '')}" placeholder="Role (e.g. Emcee)"></td>
              <td><input type="text" class="form-control edit-ppl-person" style="font-size:0.8rem;" value="${escapeHtml(p.person || '')}" placeholder="Full name"></td>
              <td style="width:120px;">
                <select class="form-control edit-ppl-type" style="font-size:0.8rem;">
                  <option value="Faculty" ${normType === 'faculty' ? 'selected' : ''}>Faculty</option>
                  <option value="Staff" ${normType === 'staff' ? 'selected' : ''}>Staff</option>
                  <option value="Student" ${normType === 'student' ? 'selected' : ''}>Student</option>
                </select>
              </td>
              <td style="width:40px; text-align:center;"><button type="button" class="btn btn-outline btn-xs" onclick="AIProposalGuidance.deleteEditRow(this)" style="color:#ef4444; border-color:#fca5a5;">✕</button></td>
            </tr>
          `;
        }).join('');

        return `
          <div style="display:flex; flex-direction:column; gap:8px;">
            <div style="overflow-x:auto;">
              <table class="ai-preview-table" id="edit_table_people">
                <thead>
                  <tr>
                    <th>Role</th>
                    <th>Assigned Person / Committee</th>
                    <th style="width:120px;">Type</th>
                    <th style="width:40px;"></th>
                  </tr>
                </thead>
                <tbody>${pplEditRows}</tbody>
              </table>
            </div>
            <div style="display:flex; justify-content:space-between; align-items:center; margin-top:4px;">
              <button type="button" class="btn btn-outline btn-xs" onclick="AIProposalGuidance.addEditRow('people')" style="font-size:0.75rem; font-weight:600;">+ Add Person</button>
              <div style="display:flex; gap:8px;">
                <button type="button" class="btn btn-outline btn-xs ai-btn-action" onclick="AIProposalGuidance.toggleEditSection('${secKey}')">Cancel</button>
                <button type="button" class="btn btn-primary btn-xs" onclick="AIProposalGuidance.saveSectionEdits('${secKey}')">Save Changes</button>
              </div>
            </div>
          </div>
        `;

      case 'schedule':
        const schList = normalizeScheduleData(data);
        let schEditRows = schList.map((s) => `
          <tr class="edit-schedule-row">
            <td style="width:90px;"><input type="text" class="form-control edit-sch-time" style="font-size:0.8rem;" value="${escapeHtml(formatStandardTime(s.time) || '')}" placeholder="8:30 AM"></td>
            <td><input type="text" class="form-control edit-sch-segment" style="font-size:0.8rem;" value="${escapeHtml(s.segment || '')}" placeholder="Segment name"></td>
            <td><input type="text" class="form-control edit-sch-desc" style="font-size:0.8rem;" value="${escapeHtml(s.desc || '')}" placeholder="Description"></td>
            <td style="width:130px;"><input type="text" class="form-control edit-sch-pic" style="font-size:0.8rem;" value="${escapeHtml(s.pic || '')}" placeholder="In-charge"></td>
            <td style="width:40px; text-align:center;"><button type="button" class="btn btn-outline btn-xs" onclick="AIProposalGuidance.deleteEditRow(this)" style="color:#ef4444; border-color:#fca5a5;">✕</button></td>
          </tr>
        `).join('');

        return `
          <div style="display:flex; flex-direction:column; gap:8px;">
            <div style="overflow-x:auto;">
              <table class="ai-preview-table" id="edit_table_schedule">
                <thead>
                  <tr>
                    <th style="width:90px;">Time</th>
                    <th>Program Segment</th>
                    <th>Description</th>
                    <th style="width:130px;">In-Charge (PIC)</th>
                    <th style="width:40px;"></th>
                  </tr>
                </thead>
                <tbody>${schEditRows}</tbody>
              </table>
            </div>
            <div style="display:flex; justify-content:space-between; align-items:center; margin-top:4px;">
              <button type="button" class="btn btn-outline btn-xs" onclick="AIProposalGuidance.addEditRow('schedule')" style="font-size:0.75rem; font-weight:600;">+ Add Segment</button>
              <div style="display:flex; gap:8px;">
                <button type="button" class="btn btn-outline btn-xs ai-btn-action" onclick="AIProposalGuidance.toggleEditSection('${secKey}')">Cancel</button>
                <button type="button" class="btn btn-primary btn-xs" onclick="AIProposalGuidance.saveSectionEdits('${secKey}')">Save Changes</button>
              </div>
            </div>
          </div>
        `;

      case 'faculty_tasks':
        const ftList = Array.isArray(data) ? data : [];
        let ftEditRows = ftList.map((t) => `
          <tr class="edit-ft-row">
            <td><input type="text" class="form-control edit-ft-task" style="font-size:0.8rem;" value="${escapeHtml(t.task || '')}" placeholder="Task name"></td>
            <td><input type="text" class="form-control edit-ft-contrib" style="font-size:0.8rem;" value="${escapeHtml(t.contribution || '')}" placeholder="Contribution / Deliverable"></td>
            <td style="width:130px;"><input type="text" class="form-control edit-ft-role" style="font-size:0.8rem;" value="${escapeHtml(t.role || '')}" placeholder="Faculty Role"></td>
            <td style="width:130px;"><input type="date" class="form-control edit-ft-due" style="font-size:0.8rem;" value="${escapeHtml(t.due_date || '')}"></td>
            <td style="width:40px; text-align:center;"><button type="button" class="btn btn-outline btn-xs" onclick="AIProposalGuidance.deleteEditRow(this)" style="color:#ef4444; border-color:#fca5a5;">✕</button></td>
          </tr>
        `).join('');

        return `
          <div style="display:flex; flex-direction:column; gap:8px;">
            <div style="overflow-x:auto;">
              <table class="ai-preview-table" id="edit_table_faculty_tasks">
                <thead>
                  <tr>
                    <th>Specific Task</th>
                    <th>Contribution / Deliverable</th>
                    <th style="width:130px;">Faculty Role</th>
                    <th style="width:130px;">Due Date</th>
                    <th style="width:40px;"></th>
                  </tr>
                </thead>
                <tbody>${ftEditRows}</tbody>
              </table>
            </div>
            <div style="display:flex; justify-content:space-between; align-items:center; margin-top:4px;">
              <button type="button" class="btn btn-outline btn-xs" onclick="AIProposalGuidance.addEditRow('faculty_tasks')" style="font-size:0.75rem; font-weight:600;">+ Add Task</button>
              <div style="display:flex; gap:8px;">
                <button type="button" class="btn btn-outline btn-xs ai-btn-action" onclick="AIProposalGuidance.toggleEditSection('${secKey}')">Cancel</button>
                <button type="button" class="btn btn-primary btn-xs" onclick="AIProposalGuidance.saveSectionEdits('${secKey}')">Save Changes</button>
              </div>
            </div>
          </div>
        `;

      case 'evaluation_kpi':
        const kpiList = Array.isArray(data) ? data : [];
        let kpiEditRows = kpiList.map((k) => `
          <tr class="edit-kpi-row">
            <td><input type="text" class="form-control edit-kpi-ind" style="font-size:0.8rem;" value="${escapeHtml(k.indicator || '')}" placeholder="Indicator"></td>
            <td style="width:180px;"><input type="text" class="form-control edit-kpi-target" style="font-size:0.8rem;" value="${escapeHtml(k.target || '')}" placeholder="Measurable Target"></td>
            <td style="width:180px;"><input type="text" class="form-control edit-kpi-method" style="font-size:0.8rem;" value="${escapeHtml(k.method || '')}" placeholder="Evaluation Method"></td>
            <td style="width:40px; text-align:center;"><button type="button" class="btn btn-outline btn-xs" onclick="AIProposalGuidance.deleteEditRow(this)" style="color:#ef4444; border-color:#fca5a5;">✕</button></td>
          </tr>
        `).join('');

        return `
          <div style="display:flex; flex-direction:column; gap:8px;">
            <div style="overflow-x:auto;">
              <table class="ai-preview-table" id="edit_table_evaluation_kpi">
                <thead>
                  <tr>
                    <th>Evaluation Indicator</th>
                    <th style="width:180px;">Measurable Target</th>
                    <th style="width:180px;">Method</th>
                    <th style="width:40px;"></th>
                  </tr>
                </thead>
                <tbody>${kpiEditRows}</tbody>
              </table>
            </div>
            <div style="display:flex; justify-content:space-between; align-items:center; margin-top:4px;">
              <button type="button" class="btn btn-outline btn-xs" onclick="AIProposalGuidance.addEditRow('evaluation_kpi')" style="font-size:0.75rem; font-weight:600;">+ Add KPI Indicator</button>
              <div style="display:flex; gap:8px;">
                <button type="button" class="btn btn-outline btn-xs ai-btn-action" onclick="AIProposalGuidance.toggleEditSection('${secKey}')">Cancel</button>
                <button type="button" class="btn btn-primary btn-xs" onclick="AIProposalGuidance.saveSectionEdits('${secKey}')">Save Changes</button>
              </div>
            </div>
          </div>
        `;

      case 'floor_plan':
        return `
          <div>
            <label class="ai-label-header">Floor Plan Layout Notes:</label>
            <textarea id="edit_fp_notes" class="form-control" rows="4" style="font-size:0.82rem;">${escapeHtml(data.notes || '')}</textarea>
            <div style="display:flex; justify-content:flex-end; gap:8px; margin-top:8px;">
              <button type="button" class="btn btn-outline btn-xs ai-btn-action" onclick="AIProposalGuidance.toggleEditSection('${secKey}')">Cancel</button>
              <button type="button" class="btn btn-primary btn-xs" onclick="AIProposalGuidance.saveSectionEdits('${secKey}')">Save Changes</button>
            </div>
          </div>
        `;

      case 'guidelines':
        return `
          <div style="display:flex; flex-direction:column; gap:8px;">
            <div>
              <label class="ai-label-header">Mechanics:</label>
              <textarea id="edit_guidelines_mech" class="form-control" rows="3" style="font-size:0.82rem;">${escapeHtml(data.mechanics || '')}</textarea>
            </div>
            <div>
              <label class="ai-label-header">Judging Criteria:</label>
              <textarea id="edit_guidelines_crit" class="form-control" rows="2" style="font-size:0.82rem;">${escapeHtml(data.criteria || '')}</textarea>
            </div>
            <div>
              <label class="ai-label-header">Scoring System:</label>
              <input type="text" id="edit_guidelines_score" class="form-control" style="font-size:0.82rem;" value="${escapeHtml(data.scoring || '')}">
            </div>
            <div>
              <label class="ai-label-header">Regular Awards:</label>
              <textarea id="edit_guidelines_reg_awards" class="form-control" rows="2" style="font-size:0.82rem;">${escapeHtml(data.regular_awards || '')}</textarea>
            </div>
            <div>
              <label class="ai-label-header">Special Awards:</label>
              <input type="text" id="edit_guidelines_awards" class="form-control" style="font-size:0.82rem;" value="${escapeHtml(data.awards || '')}">
            </div>
            <div style="display:flex; justify-content:flex-end; gap:8px; margin-top:4px;">
              <button type="button" class="btn btn-outline btn-xs ai-btn-action" onclick="AIProposalGuidance.toggleEditSection('${secKey}')">Cancel</button>
              <button type="button" class="btn btn-primary btn-xs" onclick="AIProposalGuidance.saveSectionEdits('${secKey}')">Save Changes</button>
            </div>
          </div>
        `;

      default:
        return '';
    }
  }

  function toggleEditSection(secKey) {
    _editingSections[secKey] = !_editingSections[secKey];
    renderSuggestions();
  }

  function saveSectionEdits(secKey) {
    try {
      switch (secKey) {
        case 'materials':
          const matRows = document.querySelectorAll('#edit_table_materials tbody tr.edit-mat-row');
          const materialsData = [];
          matRows.forEach((row) => {
            const item = row.querySelector('.edit-mat-item')?.value.trim() || '';
            const desc = row.querySelector('.edit-mat-desc')?.value.trim() || '';
            const qty = parseInt(row.querySelector('.edit-mat-qty')?.value, 10) || 1;
            const provider = row.querySelector('.edit-mat-prov')?.value || 'in_house';
            const unit = row.querySelector('.edit-mat-unit')?.value || 'fixed';
            const rate = provider === 'rental' ? parseFloat(row.querySelector('.edit-mat-rate')?.value || 0) : 0;
            const cost = provider === 'rental' ? (parseFloat(row.querySelector('.edit-mat-cost')?.value || 0) || (qty * rate)) : 0;
            if (item) {
              materialsData.push({ item, desc, qty, provider, unit, rate, cost });
            }
          });
          _currentSuggestions.materials = materialsData;
          break;

        case 'people':
          const pplRows = document.querySelectorAll('#edit_table_people tbody tr.edit-people-row');
          const peopleData = [];
          pplRows.forEach((row) => {
            const role = row.querySelector('.edit-ppl-role')?.value.trim() || '';
            const person = row.querySelector('.edit-ppl-person')?.value.trim() || '';
            const type = row.querySelector('.edit-ppl-type')?.value || 'Faculty';
            if (role || person) {
              peopleData.push({ role, person, type });
            }
          });
          _currentSuggestions.people = peopleData;
          break;

        case 'schedule':
          const schRows = document.querySelectorAll('#edit_table_schedule tbody tr.edit-schedule-row');
          const scheduleData = [];
          schRows.forEach((row) => {
            const time = row.querySelector('.edit-sch-time')?.value.trim() || '';
            const segment = row.querySelector('.edit-sch-segment')?.value.trim() || '';
            const desc = row.querySelector('.edit-sch-desc')?.value.trim() || '';
            const pic = row.querySelector('.edit-sch-pic')?.value.trim() || '';
            if (segment || time) {
              scheduleData.push({ time, segment, desc, pic });
            }
          });
          _currentSuggestions.schedule = scheduleData;
          break;

        case 'faculty_tasks':
          const ftRows = document.querySelectorAll('#edit_table_faculty_tasks tbody tr.edit-ft-row');
          const ftData = [];
          ftRows.forEach((row) => {
            const task = row.querySelector('.edit-ft-task')?.value.trim() || '';
            const contribution = row.querySelector('.edit-ft-contrib')?.value.trim() || '';
            const role = row.querySelector('.edit-ft-role')?.value.trim() || '';
            const due_date = row.querySelector('.edit-ft-due')?.value.trim() || '';
            if (task || role) {
              ftData.push({ task, contribution, role, due_date });
            }
          });
          _currentSuggestions.faculty_tasks = ftData;
          break;

        case 'evaluation_kpi':
          const kpiRows = document.querySelectorAll('#edit_table_evaluation_kpi tbody tr.edit-kpi-row');
          const kpiData = [];
          kpiRows.forEach((row) => {
            const indicator = row.querySelector('.edit-kpi-ind')?.value.trim() || '';
            const target = row.querySelector('.edit-kpi-target')?.value.trim() || '';
            const method = row.querySelector('.edit-kpi-method')?.value.trim() || '';
            if (indicator) {
              kpiData.push({ indicator, target, method });
            }
          });
          _currentSuggestions.evaluation_kpi = kpiData;
          break;

        case 'floor_plan':
          _currentSuggestions.floor_plan = _currentSuggestions.floor_plan || {};
          _currentSuggestions.floor_plan.notes = document.getElementById('edit_fp_notes')?.value || '';
          break;

        case 'guidelines':
          _currentSuggestions.guidelines = _currentSuggestions.guidelines || {};
          _currentSuggestions.guidelines.mechanics = document.getElementById('edit_guidelines_mech')?.value || '';
          _currentSuggestions.guidelines.criteria = document.getElementById('edit_guidelines_crit')?.value || '';
          _currentSuggestions.guidelines.scoring = document.getElementById('edit_guidelines_score')?.value || '';
          _currentSuggestions.guidelines.regular_awards = document.getElementById('edit_guidelines_reg_awards')?.value || '';
          _currentSuggestions.guidelines.awards = document.getElementById('edit_guidelines_awards')?.value || '';
          break;
      }

      _editingSections[secKey] = false;
      renderSuggestions();
      showToast(`✓ Edits saved for ${SECTION_CONFIG[secKey]?.name || secKey}. Click Apply to update the form.`);
    } catch (err) {
      alert('Failed to save edits: ' + err.message);
    }
  }

  function addEditRow(secKey) {
    const table = document.getElementById(`edit_table_${secKey}`);
    if (!table) return;
    const tbody = table.querySelector('tbody');
    if (!tbody) return;

    const tr = document.createElement('tr');
    switch (secKey) {
      case 'materials':
        tr.className = 'edit-mat-row';
        tr.innerHTML = `
          <td><input type="text" class="form-control edit-mat-item" style="font-size:0.8rem;" placeholder="Item name"></td>
          <td><input type="text" class="form-control edit-mat-desc" style="font-size:0.8rem;" placeholder="Description"></td>
          <td style="width:70px;"><input type="number" min="1" class="form-control edit-mat-qty" style="font-size:0.8rem;" value="1" oninput="AIProposalGuidance.calcEditMaterialRow(this)"></td>
          <td style="width:140px;">
            <select class="form-control edit-mat-prov" style="font-size:0.8rem;" onchange="AIProposalGuidance.onEditMaterialProviderChange(this)">
              <option value="in_house" selected>In-House (School)</option>
              <option value="rental">Rental (Supplier)</option>
            </select>
          </td>
          <td style="width:110px;">
            <select class="form-control edit-mat-unit" style="font-size:0.8rem; opacity:0.6;" disabled>
              <option value="fixed" selected>Fixed / Item</option>
              <option value="per_hour">Per Hour</option>
              <option value="per_day">Per Day</option>
            </select>
          </td>
          <td style="width:85px;"><input type="number" step="0.01" min="0" class="form-control edit-mat-rate" style="font-size:0.8rem; opacity:0.6;" value="0.00" disabled oninput="AIProposalGuidance.calcEditMaterialRow(this)"></td>
          <td style="width:90px;"><input type="number" step="0.01" class="form-control edit-mat-cost" style="font-size:0.8rem; background:#f8fafc; font-weight:600;" value="0.00" readonly></td>
          <td style="width:40px; text-align:center;"><button type="button" class="btn btn-outline btn-xs" onclick="AIProposalGuidance.deleteEditRow(this)" style="color:#ef4444; border-color:#fca5a5;">✕</button></td>
        `;
        break;

      case 'people':
        tr.className = 'edit-people-row';
        tr.innerHTML = `
          <td><input type="text" class="form-control edit-ppl-role" style="font-size:0.8rem;" placeholder="Role"></td>
          <td><input type="text" class="form-control edit-ppl-person" style="font-size:0.8rem;" placeholder="Full name"></td>
          <td style="width:120px;">
            <select class="form-control edit-ppl-type" style="font-size:0.8rem;">
              <option value="Faculty" selected>Faculty</option>
              <option value="Staff">Staff</option>
              <option value="Student">Student</option>
            </select>
          </td>
          <td style="width:40px; text-align:center;"><button type="button" class="btn btn-outline btn-xs" onclick="AIProposalGuidance.deleteEditRow(this)" style="color:#ef4444; border-color:#fca5a5;">✕</button></td>
        `;
        break;

      case 'schedule':
        tr.className = 'edit-schedule-row';
        tr.innerHTML = `
          <td style="width:90px;"><input type="text" class="form-control edit-sch-time" style="font-size:0.8rem;" placeholder="8:30 AM"></td>
          <td><input type="text" class="form-control edit-sch-segment" style="font-size:0.8rem;" placeholder="Segment name"></td>
          <td><input type="text" class="form-control edit-sch-desc" style="font-size:0.8rem;" placeholder="Description"></td>
          <td style="width:130px;"><input type="text" class="form-control edit-sch-pic" style="font-size:0.8rem;" placeholder="In-charge"></td>
          <td style="width:40px; text-align:center;"><button type="button" class="btn btn-outline btn-xs" onclick="AIProposalGuidance.deleteEditRow(this)" style="color:#ef4444; border-color:#fca5a5;">✕</button></td>
        `;
        break;

      case 'faculty_tasks':
        tr.className = 'edit-ft-row';
        tr.innerHTML = `
          <td><input type="text" class="form-control edit-ft-task" style="font-size:0.8rem;" placeholder="Task name"></td>
          <td><input type="text" class="form-control edit-ft-contrib" style="font-size:0.8rem;" placeholder="Contribution / Deliverable"></td>
          <td style="width:130px;"><input type="text" class="form-control edit-ft-role" style="font-size:0.8rem;" placeholder="Faculty Role"></td>
          <td style="width:130px;"><input type="date" class="form-control edit-ft-due" style="font-size:0.8rem;"></td>
          <td style="width:40px; text-align:center;"><button type="button" class="btn btn-outline btn-xs" onclick="AIProposalGuidance.deleteEditRow(this)" style="color:#ef4444; border-color:#fca5a5;">✕</button></td>
        `;
        break;

      case 'evaluation_kpi':
        tr.className = 'edit-kpi-row';
        tr.innerHTML = `
          <td><input type="text" class="form-control edit-kpi-ind" style="font-size:0.8rem;" placeholder="Indicator"></td>
          <td style="width:180px;"><input type="text" class="form-control edit-kpi-target" style="font-size:0.8rem;" placeholder="Measurable Target"></td>
          <td style="width:180px;"><input type="text" class="form-control edit-kpi-method" style="font-size:0.8rem;" placeholder="Method"></td>
          <td style="width:40px; text-align:center;"><button type="button" class="btn btn-outline btn-xs" onclick="AIProposalGuidance.deleteEditRow(this)" style="color:#ef4444; border-color:#fca5a5;">✕</button></td>
        `;
        break;
    }
    tbody.appendChild(tr);
  }

  function deleteEditRow(btn) {
    const tr = btn.closest('tr');
    if (tr) {
      const tbody = tr.parentElement;
      if (tbody && tbody.querySelectorAll('tr').length > 1) {
        tr.remove();
      } else if (tr) {
        tr.querySelectorAll('input').forEach(i => i.value = '');
      }
    }
  }

  function onEditMaterialProviderChange(selectEl) {
    const row = selectEl.closest('tr');
    if (!row) return;
    const unitSelect = row.querySelector('.edit-mat-unit');
    const rateInput = row.querySelector('.edit-mat-rate');
    const costInput = row.querySelector('.edit-mat-cost');
    const isRental = (selectEl.value === 'rental');

    if (unitSelect) {
      unitSelect.disabled = !isRental;
      unitSelect.style.opacity = isRental ? '1' : '0.6';
    }
    if (rateInput) {
      rateInput.disabled = !isRental;
      rateInput.style.opacity = isRental ? '1' : '0.6';
      if (!isRental) rateInput.value = '0.00';
    }
    if (costInput && !isRental) {
      costInput.value = '0.00';
    }
    calcEditMaterialRow(selectEl);
  }

  function calcEditMaterialRow(el) {
    const row = el.closest('tr');
    if (!row) return;
    const provSelect = row.querySelector('.edit-mat-prov');
    const isRental = (provSelect?.value === 'rental');
    const qty = parseFloat(row.querySelector('.edit-mat-qty')?.value) || 0;
    const rate = parseFloat(row.querySelector('.edit-mat-rate')?.value) || 0;
    const costInput = row.querySelector('.edit-mat-cost');

    if (costInput) {
      if (isRental) {
        costInput.value = (qty * rate).toFixed(2);
      } else {
        costInput.value = '0.00';
      }
    }
  }

  function toggleSectionSelection(secKey, checked) {
    if (checked) {
      _selectedForApply.add(secKey);
    } else {
      _selectedForApply.delete(secKey);
    }
    updateApplySelectedButton();
  }

  function updateApplySelectedButton() {
    const btn = document.getElementById('btnApplySelected');
    if (btn) {
      btn.textContent = `Apply Selected (${_selectedForApply.size})`;
    }
  }

  /**
   * Checks whether the target proposal form fields currently contain non-empty user content.
 */
  function checkExistingContent(secKey) {
    const form = getFormElement();
    if (!form) return false;

    switch (secKey) {
      case 'materials':
        const matItems = form.querySelectorAll('input[name="mat_item[]"]');
        for (let el of matItems) {
          if (el.value.trim() !== '') return true;
        }
        return false;

      case 'floor_plan':
        const fpNotes = form.querySelector('[name="floor_plan_notes"]')?.value.trim();
        return !!fpNotes;

      case 'people':
        const persons = form.querySelectorAll('input[name="mp_person[]"]');
        for (let el of persons) {
          if (el.value.trim() !== '') return true;
        }
        return false;

      case 'schedule':
        const segs = form.querySelectorAll('input[name="prog_segment[]"]');
        for (let el of segs) {
          if (el.value.trim() !== '') return true;
        }
        return false;

      case 'guidelines':
        const mech = form.querySelector('[name="guidelines_mechanics"]')?.value.trim();
        const crit = form.querySelector('[name="guidelines_criteria"]')?.value.trim();
        return !!(mech || crit);

      case 'faculty_tasks':
        const tasks = form.querySelectorAll('input[name="ft_task[]"]');
        for (let el of tasks) {
          if (el.value.trim() !== '') return true;
        }
        return false;

      case 'evaluation_kpi':
        const kpis = form.querySelectorAll('input[name="kpi_indicator[]"]');
        for (let el of kpis) {
          if (el.value.trim() !== '') return true;
        }
        return false;

      default:
        return false;
    }
  }

  /**
   * Applies a single section to the proposal wizard form fields without submitting.
 */
  async function applySection(secKey, skipConfirm = false) {
    const data = _currentSuggestions[secKey];
    if (!data) return false;

    const form = getFormElement();
    if (!form) {
      alert('Proposal form not found.');
      return false;
    }

    // Critical data preservation: Check for existing content and prompt user
    if (!skipConfirm && checkExistingContent(secKey)) {
      const msg = `The "${SECTION_CONFIG[secKey].name}" section in your proposal already contains content.\n\nDo you want to replace it with the AI suggestion?`;
      const confirmed = window.STIModal
        ? await window.STIModal.confirm(msg, { title: 'Replace Existing Content?', confirmText: 'Yes, Replace', cancelText: 'Cancel', variant: 'warning' })
        : confirm(msg);
      if (!confirmed) return false;
    }

    try {
      switch (secKey) {
        case 'materials':
          if (Array.isArray(data) && data.length > 0) {
            const tbody = document.getElementById('materials-body');
            if (tbody) {
              tbody.innerHTML = '';
              data.forEach((m) => {
                const rawProv = String(m.provider || '').toLowerCase().trim();
                const isRental = rawProv === 'rental' || rawProv.includes('rental') || rawProv.includes('supplier') || rawProv.includes('external') || rawProv.includes('vendor') || (parseFloat(m.rate || m.cost || 0) > 0 && !rawProv.includes('in_house') && !rawProv.includes('school') && !rawProv.includes('internal'));
                const provVal = isRental ? 'rental' : 'in_house';
                const unitVal = ['per_hour', 'per_day', 'fixed'].includes(m.unit) ? m.unit : 'fixed';
                const rateNum = isRental ? parseFloat(m.rate !== undefined ? m.rate : (m.cost || 0)) : 0;
                const rateVal = rateNum.toFixed(2);
                const qtyVal = parseInt(m.qty || 1, 10) || 1;
                const costVal = isRental ? (parseFloat(m.cost !== undefined ? m.cost : (rateNum * qtyVal))).toFixed(2) : '0.00';

                const tr = document.createElement('tr');
                tr.innerHTML = `
                  <td><input type="text" name="mat_item[]" class="form-control mat-field" placeholder="e.g. Chairs" value="${escapeHtml(m.item || '')}"></td>
                  <td><input type="text" name="mat_desc[]" class="form-control mat-field" placeholder="Description" value="${escapeHtml(m.desc || '')}"></td>
                  <td><input type="number" name="mat_qty[]" class="form-control mat-qty" value="${qtyVal}" min="1" placeholder="1" oninput="calculateMaterialRow(this)"></td>
                  <td>
                    <select name="mat_provider[]" class="form-control mat-field mat-provider-select" onchange="handleMaterialProviderChange(this)">
                      <option value="in_house" ${provVal === 'in_house' ? 'selected' : ''}>In-House (School)</option>
                      <option value="rental" ${provVal === 'rental' ? 'selected' : ''}>Rental (Supplier)</option>
                    </select>
                  </td>
                  <td>
                    <select name="mat_unit[]" class="form-control mat-field mat-unit-select" onchange="calculateMaterialRow(this)" ${!isRental ? 'disabled style="opacity:0.6;"' : ''}>
                      <option value="per_hour" ${unitVal === 'per_hour' ? 'selected' : ''}>Per Hour</option>
                      <option value="per_day" ${unitVal === 'per_day' ? 'selected' : ''}>Per Day</option>
                      <option value="fixed" ${unitVal === 'fixed' ? 'selected' : ''}>Fixed / Per Item</option>
                    </select>
                  </td>
                  <td>
                    <input type="number" name="mat_rate[]" class="form-control mat-rate" placeholder="0.00" step="0.01" min="0" value="${rateVal}" ${!isRental ? 'disabled style="opacity:0.6;"' : ''} oninput="calculateMaterialRow(this)">
                  </td>
                  <td>
                    <input type="number" name="mat_cost[]" class="form-control mat-cost" placeholder="0.00" step="0.01" min="0" value="${costVal}" readonly style="background:var(--bg-muted, #f8fafc); font-weight:600;">
                  </td>
                  <td><button type="button" class="btn btn-outline btn-sm" onclick="removeRow(this)">✕</button></td>
                `;
                tbody.appendChild(tr);
              });

              if (typeof window.recalculateAllMaterials === 'function') {
                window.recalculateAllMaterials();
              } else if (typeof window.updateTotal === 'function') {
                window.updateTotal();
              }
            }
          }
          break;

        case 'floor_plan':
          const fFp = form.querySelector('[name="floor_plan_notes"]');
          if (fFp && data.notes) {
            fFp.value = data.notes;
            fFp.dispatchEvent(new Event('input', { bubbles: true }));
          }
          break;

        case 'people':
          if (Array.isArray(data) && data.length > 0) {
            const tbody = document.getElementById('manpower-body');
            if (tbody) {
              tbody.innerHTML = '';
              data.forEach((p) => {
                const rawType = String(p.type || 'student').toLowerCase().trim();
                const normType = (rawType === 'faculty' || rawType === 'staff' || rawType === 'student') ? rawType : 'faculty';
                const memberCount = Math.max(0, parseInt(p.member_count ?? p.count ?? '1', 10) || 1);
                const tr = document.createElement('tr');
                tr.innerHTML = `
                  <td>
                    <input type="hidden" name="mp_uid[]" value="">
                    <select name="mp_role[]" class="form-control" onchange="updateManpowerSummary()">
                      <option value="${escapeHtml(p.role)}" selected>${escapeHtml(p.role)}</option>
                      <option value="Medic">Medic</option>
                      <option value="Customer Service">Customer Service</option>
                      <option value="Usher">Usher</option>
                      <option value="Marshall">Marshall</option>
                      <option value="Emcee">Emcee</option>
                      <option value="Floor Director">Floor Director</option>
                      <option value="Sound & AVP Support">Sound & AVP Support</option>
                    </select>
                  </td>
                  <td><input type="text" name="mp_person[]" class="form-control mp-person-field" placeholder="Full name" value="${escapeHtml(p.person || '')}" oninput="updateManpowerSummary(); refreshEncodedOrganizerDropdowns();"></td>
                  <td>
                    <select name="mp_type[]" class="form-control" onchange="updateManpowerSummary()">
                      <option value="faculty" ${normType === 'faculty' ? 'selected' : ''}>Faculty</option>
                      <option value="staff" ${normType === 'staff' ? 'selected' : ''}>Staff</option>
                      <option value="student" ${normType === 'student' ? 'selected' : ''}>Student</option>
                    </select>
                  </td>
                  <td><input type="number" name="mp_member_count[]" class="form-control mp-count-field" value="${memberCount}" min="0" step="1" placeholder="1" oninput="updateManpowerSummary()"></td>
                  <td><button type="button" class="btn btn-outline btn-sm" onclick="removeRow(this); updateManpowerSummary();">✕</button></td>
                `;
                tbody.appendChild(tr);
              });
              if (typeof window.updateManpowerSummary === 'function') window.updateManpowerSummary();
              if (typeof window.refreshEncodedOrganizerDropdowns === 'function') window.refreshEncodedOrganizerDropdowns();
            }
          }
          break;

        case 'schedule':
          const schDataToApply = normalizeScheduleData(data);
          if (schDataToApply.length > 0) {
            // Ensure invitation mode is set to 'create' so the table is visible
            if (typeof window.handleInvitationModeChange === 'function') {
              window.handleInvitationModeChange('create');
            } else {
              const modeInp = document.getElementById('invitation_mode_input');
              if (modeInp) modeInp.value = 'create';
              const createWrap = document.getElementById('invitation-create-mode-wrap');
              if (createWrap) createWrap.style.display = 'block';
              const uploadWrap = document.getElementById('invitation-upload-mode-wrap');
              if (uploadWrap) uploadWrap.style.display = 'none';
            }

            const tbody = document.getElementById('program-body');
            if (tbody) {
              tbody.innerHTML = '';
              schDataToApply.forEach((s) => {
                const tr = document.createElement('tr');
                const progTimeVal = convertTo24h(s.time) || '';
                tr.innerHTML = `
                  <td><input type="time" name="prog_time[]" class="form-control prog-field" value="${escapeHtml(progTimeVal)}"></td>
                  <td><input type="text" name="prog_segment[]" class="form-control prog-field" placeholder="Segment" value="${escapeHtml(s.segment || '')}"></td>
                  <td><input type="text" name="prog_desc[]" class="form-control prog-field" placeholder="Description" value="${escapeHtml(s.desc || '')}"></td>
                  <td><input type="text" name="prog_pic[]" class="form-control prog-field" placeholder="Name" value="${escapeHtml(s.pic || '')}"></td>
                  <td><button type="button" class="btn btn-outline btn-sm" onclick="removeRow(this)">✕</button></td>
                `;
                tbody.appendChild(tr);
              });
            }

            const schedBody = document.getElementById('schedule-body');
            if (schedBody) {
              const firstSchedEvent = schedBody.querySelector('input[name="sched_event[]"]');
              if (firstSchedEvent && !firstSchedEvent.value.trim()) {
                const evDateVal = document.getElementById('f1_event_date')?.value || '';
                const evTitleVal = document.getElementById('f1_title')?.value || (schDataToApply[0]?.segment || 'Main Activity');
                const evVenueVal = document.getElementById('f1_venue')?.value || 'Campus Venue';
                const evOrgVal = schDataToApply[0]?.pic || 'Organizing Committee';
                const sDateInp = schedBody.querySelector('input[name="sched_date[]"]');
                const sVenueInp = schedBody.querySelector('input[name="sched_venue[]"]');
                const sOrgInp = schedBody.querySelector('select[name="sched_organizer[]"], input[name="sched_organizer[]"]');
                if (sDateInp && !sDateInp.value && evDateVal) sDateInp.value = evDateVal;
                firstSchedEvent.value = evTitleVal;
                if (sVenueInp && !sVenueInp.value) sVenueInp.value = evVenueVal;
                if (sOrgInp && !sOrgInp.value) {
                  if (sOrgInp.tagName === 'SELECT' && !Array.from(sOrgInp.options).some(o => o.value === evOrgVal)) {
                    const opt = document.createElement('option');
                    opt.value = evOrgVal;
                    opt.textContent = evOrgVal;
                    sOrgInp.appendChild(opt);
                  }
                  sOrgInp.value = evOrgVal;
                }
              }
            }

            if (typeof window.updateInvitationPreview === 'function') {
              window.updateInvitationPreview();
            }
          }
          break;

        case 'guidelines':
          const fMech = form.querySelector('[name="guidelines_mechanics"]');
          const fCrit = form.querySelector('[name="guidelines_criteria"]');
          const fScore = form.querySelector('[name="guidelines_scoring"]');
          const fRegularAwards = form.querySelector('[name="guidelines_regular_awards"]');
          const fAwards = form.querySelector('[name="guidelines_awards"]');

          if (fMech && data.mechanics) { fMech.value = data.mechanics; fMech.dispatchEvent(new Event('input', { bubbles: true })); }
          if (fCrit && data.criteria) { fCrit.value = data.criteria; fCrit.dispatchEvent(new Event('input', { bubbles: true })); }
          if (fScore && data.scoring) { fScore.value = data.scoring; fScore.dispatchEvent(new Event('input', { bubbles: true })); }
          if (fRegularAwards) {
            const regVal = (data.regular_awards || "1. Champion / 1st Place\n2. 1st Runner-Up\n3. 2nd Runner-Up").trim();
            fRegularAwards.value = regVal;
            fRegularAwards.dispatchEvent(new Event('input', { bubbles: true }));
          }
          if (fAwards && (data.awards || data.special_awards)) {
            fAwards.value = (data.special_awards || data.awards).trim();
            fAwards.dispatchEvent(new Event('input', { bubbles: true }));
          }

          // Hydrate dynamic criteria list rows from the generated criteria text
          if (typeof hydrateCombinedCriteriaListFromTextareas === 'function') {
            hydrateCombinedCriteriaListFromTextareas(true);
          } else if (data.criteria) {
            // Self-contained resilient hydration fallback
            const container = document.getElementById('combined-criteria-list-body');
            if (container) {
              container.innerHTML = '';
              const critLines = data.criteria.split(/\r?\n/).map(l => l.trim()).filter(Boolean);
              critLines.forEach((line) => {
                let critName = line.replace(/^\d+[\.\)]\s*/, '').trim();
                let critScore = '';
                if (typeof window.parseCriterionLineAndWeight === 'function') {
                  const parsed = window.parseCriterionLineAndWeight(line, '');
                  critName = parsed.name;
                  critScore = parsed.weight;
                } else {
                  const parenM = critName.match(/\(\s*(\d+(?:\.\d+)?\s*(?:%|pts?|points?))\s*\)/i);
                  if (parenM) {
                    critScore = parenM[1].trim();
                    critName = critName.replace(parenM[0], ' ').replace(/\s{2,}/g, ' ').trim();
                  }
                }
                if (typeof addCriteriaListRow === 'function') {
                  addCriteriaListRow(critName, critScore, true);
                }
              });
              if (typeof renumberCriteriaListRows === 'function') renumberCriteriaListRows();
              if (typeof updateCombinedCriteriaTotalBadge === 'function') updateCombinedCriteriaTotalBadge();
            }
          }
          break;

        case 'faculty_tasks':
          if (Array.isArray(data) && data.length > 0) {
            const tbody = document.getElementById('faculty-tasks-body');
            if (tbody) {
              tbody.innerHTML = '';
              const facOpts = (typeof facultyOptionsHtml !== 'undefined') ? facultyOptionsHtml : '';
              data.forEach((t) => {
                const tr = document.createElement('tr');
                tr.innerHTML = `
                  <td>
                    <select name="ft_user_id[]" class="form-control ft-user-select" onchange="syncFtName(this)">
                      <option value="">-- Unassigned / External --</option>
                      ${facOpts}
                    </select>
                    <input type="text" name="ft_name[]" class="form-control ft-name-field" style="margin-top: 4px; font-size: 0.8rem;" placeholder="External name (if unassigned)" value="${escapeHtml(t.role || '')}">
                  </td>
                  <td><input type="text" name="ft_task[]" class="form-control ft-field" placeholder="Assigned task" value="${escapeHtml(t.task || '')}"></td>
                  <td><input type="text" name="ft_contribution[]" class="form-control ft-field" placeholder="Contribution" value="${escapeHtml(t.contribution || '')}"></td>
                  <td><input type="text" name="ft_role[]" class="form-control ft-field" placeholder="Role" value="${escapeHtml(t.role || '')}"></td>
                  <td><input type="date" name="ft_due_date[]" class="form-control ft-date-field" value="${escapeHtml(t.due_date || '')}"></td>
                  <td><button type="button" class="btn btn-outline btn-sm" onclick="removeRow(this)">✕</button></td>
                `;
                tbody.appendChild(tr);
              });
            }
          }
          break;

        case 'evaluation_kpi':
          if (Array.isArray(data) && data.length > 0) {
            const tbody = document.getElementById('kpi-body');
            if (tbody) {
              tbody.innerHTML = '';
              if (typeof window.addKpiRow === 'function') {
                data.forEach((k) => {
                  window.addKpiRow(k.indicator || '', k.target || '', k.method || '');
                });
              } else {
                data.forEach((k, idx) => {
                  const tr = document.createElement('tr');
                  tr.innerHTML = `
                    <td class="kpi-cell-num"><span class="kpi-mobile-num">KPI #${idx + 1}</span></td>
                    <td class="kpi-cell-indicator" style="padding: 10px 12px;"><input type="hidden" name="kpi_uid[]" value=""><input type="text" name="kpi_indicator[]" class="form-control kpi-field" placeholder="e.g. Attendance" value="${escapeHtml(k.indicator || '')}"></td>
                    <td class="kpi-cell-target" style="padding: 10px 12px;"><input type="text" name="kpi_target[]" class="form-control kpi-field" placeholder="Target" value="${escapeHtml(k.target || '')}"></td>
                    <td class="kpi-cell-method" style="padding: 10px 12px;"><input type="text" name="kpi_method[]" class="form-control kpi-field" placeholder="Method" value="${escapeHtml(k.method || '')}"></td>
                    <td class="kpi-cell-action" style="text-align: center; padding: 10px 12px; vertical-align: middle;">
                      <button type="button" class="btn btn-outline btn-sm btn-delete-kpi" onclick="removeKpiRow(this)" style="padding: 4px 8px; color: #ef4444; border-color: #fca5a5;">✕</button>
                    </td>
                  `;
                  tbody.appendChild(tr);
                });
              }
            }
          }
          break;
      }

      _appliedSections.add(secKey);
      renderSuggestions();
      showToast(`✓ Applied ${SECTION_CONFIG[secKey].name} to proposal form.`);

      // Record applied suggestion in proposal contribution / generation log
      const actIdInput = form.querySelector('[name="activity_id"]') || form.querySelector('[name="id"]');
      const actId = parseInt(actIdInput?.value || window.ACTIVITY_ID || new URLSearchParams(window.location.search).get('id') || '0', 10);
      if (actId > 0) {
        const baseUrl = getBaseUrl();
        fetch(`${baseUrl}/api/ai-proposal-guidance.php`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            action: 'log_applied',
            activity_id: actId,
            section: SECTION_CONFIG[secKey]?.name || secKey,
            details: `Applied AI proposal guidance for ${SECTION_CONFIG[secKey]?.name || secKey} based on Step 1 event details.`
          })
        }).catch(err => console.warn('Could not record proposal contribution log:', err));
      }

      return true;

    } catch (err) {
      console.error(`Error applying section ${secKey}:`, err);
      alert(`Failed to apply ${SECTION_CONFIG[secKey].name}: ` + err.message);
      return false;
    }
  }

  async function applySelected() {
    if (_selectedForApply.size === 0) {
      alert('Please check at least one section suggestion to apply.');
      return;
    }

    const selectedKeys = Array.from(_selectedForApply).filter((k) => !!_currentSuggestions[k]);
    if (selectedKeys.length === 0) {
      alert('No valid suggestions found for selected sections.');
      return;
    }

    // Check existing content across all selected sections
    const overwriteSections = selectedKeys.filter((k) => checkExistingContent(k));
    if (overwriteSections.length > 0) {
      const names = overwriteSections.map((k) => `• ${SECTION_CONFIG[k].name}`).join('\n');
      const msg = `The following sections currently contain existing content:\n\n${names}\n\nDo you want to replace them with the AI suggestions?`;
      const confirmed = window.STIModal
        ? await window.STIModal.confirm(msg, { title: 'Replace Existing Content?', confirmText: 'Yes, Replace Selected', cancelText: 'Cancel', variant: 'warning' })
        : confirm(msg);
      if (!confirmed) return;
    }

    let appliedCount = 0;
    for (const key of selectedKeys) {
      if (await applySection(key, true)) {
        appliedCount++;
      }
    }

    showToast(`✓ Applied ${appliedCount} section(s) to proposal form.`);
  }

  async function applyAll() {
    const availableKeys = Object.keys(_currentSuggestions);
    if (availableKeys.length === 0) {
      alert('No AI suggestions available to apply. Please generate suggestions first.');
      return;
    }

    const overwriteSections = availableKeys.filter((k) => checkExistingContent(k));
    if (overwriteSections.length > 0) {
      const names = overwriteSections.map((k) => `• ${SECTION_CONFIG[k].name}`).join('\n');
      const msg = `The following sections currently contain existing content:\n\n${names}\n\nDo you want to replace them with all AI suggestions?`;
      const confirmed = window.STIModal
        ? await window.STIModal.confirm(msg, { title: 'Replace All Existing Content?', confirmText: 'Yes, Replace All', cancelText: 'Cancel', variant: 'warning' })
        : confirm(msg);
      if (!confirmed) return;
    }

    let appliedCount = 0;
    for (const key of availableKeys) {
      if (await applySection(key, true)) {
        appliedCount++;
      }
    }

    showToast(`✓ Applied all ${appliedCount} section suggestions to proposal form.`);
  }

  function showToast(msg) {
    let existing = document.getElementById('aiGuidanceToast');
    if (existing) existing.remove();

    const toast = document.createElement('div');
    toast.id = 'aiGuidanceToast';
    toast.className = 'ai-toast-notify';
    toast.innerHTML = `<span>✨</span><span>${escapeHtml(msg)}</span>`;
    document.body.appendChild(toast);

    setTimeout(() => {
      if (toast) toast.remove();
    }, 3800);
  }

  function init(options) {
    options = options || {};
    _baseUrl = (options.baseUrl || getBaseUrl() || '').replace(/\/$/, '');
    if (typeof options.formSelector === 'string') {
      _formEl = document.querySelector(options.formSelector);
    } else if (options.formSelector) {
      _formEl = options.formSelector;
    } else {
      _formEl = document.getElementById('proposalForm');
    }

    ensureModalDom();
    bindTitleListeners();
  }

  return {
    init,
    requestGuidance,
    openModal,
    closeModal,
    getActivityTitle,
    getMissingEventDetails,
    checkEventDetailsOrWarn,
    generateSections,
    applySection,
    applySelected,
    applyAll,
    toggleEditSection,
    saveSectionEdits,
    addEditRow,
    deleteEditRow,
    onEditMaterialProviderChange,
    calcEditMaterialRow,
    toggleSectionSelection,
    toggleAllSections
  };
})();

// Auto-initialize when DOM is ready
if (typeof document !== 'undefined') {
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => AIProposalGuidance.init());
  } else {
    AIProposalGuidance.init();
  }
}
