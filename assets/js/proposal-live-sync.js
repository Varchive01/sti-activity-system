/**
 * assets/js/proposal-live-sync.js
 * Google-Docs-style real-time collaborative field-level (3-way text merge) & row-level (all dynamic tables)
 * merge sync for both faculty/proposal-create.php and faculty/proposal-edit.php.
 */
(function () {
  'use strict';

  function initProposalLiveSync() {
    const form = document.getElementById('proposalForm');
    if (!form) return;

    const actInput = document.getElementById('proposalActivityId');
    function getActivityId() {
      return actInput ? Math.max(0, parseInt(actInput.value || '0', 10) || 0) : 0;
    }
    let activityId = getActivityId();
    const sessionTokenInput = document.getElementById('proposal_session_token')
      || form.querySelector('input[name="proposal_session_token"]');
    const resolvedSessionToken = (typeof window.sessionToken === 'string' && window.sessionToken)
      ? window.sessionToken
      : (sessionTokenInput && typeof sessionTokenInput.value === 'string' ? sessionTokenInput.value : '');

    if (activityId <= 0 && !resolvedSessionToken) return;

    const currentUserMeta = document.querySelector('meta[name="current-user"]');
    const currentUserId = currentUserMeta ? parseInt(currentUserMeta.getAttribute('data-id') || '0', 10) : 0;

    // Resolve BASE_URL
    let baseUrl = '';
    const scriptEl = document.querySelector('script[src*="proposal-live-sync.js"]');
    if (scriptEl && scriptEl.src) {
      try {
        const u = new URL(scriptEl.src, window.location.origin);
        const idx = u.pathname.indexOf('/assets/');
        if (idx !== -1) baseUrl = u.pathname.slice(0, idx);
      } catch (e) {}
    }
    const syncEndpoint = baseUrl + '/api/proposal-live-sync.php';

    // Inject Live Sync Status Pill into Collaborative Proposal Banner
    const actionsBar = document.querySelector('#collaborativeProposalBanner .collab-banner-actions');
    let statusPill = document.getElementById('liveSyncStatusPill');
    if (actionsBar && !statusPill) {
      statusPill = document.createElement('span');
      statusPill.id = 'liveSyncStatusPill';
      statusPill.className = 'badge';
      statusPill.style.cssText = 'background:rgba(16,185,129,0.12); color:#047857; border:1px solid #6EE7B7; font-size:0.78rem; padding:5px 10px; border-radius:14px; display:inline-flex; align-items:center; gap:5px; font-weight:600;';
      statusPill.textContent = '🟢 Live Sync';
      actionsBar.insertBefore(statusPill, actionsBar.firstChild);
    }

    // Ensure hidden baseline & deleted-UID inputs exist inside #proposalForm for standard form submissions
    function ensureHiddenFormInput(id, name, initialVal) {
      let el = document.getElementById(id) || form.querySelector(`input[name="${name}"]`);
      if (!el) {
        el = document.createElement('input');
        el.type = 'hidden';
        el.id = id;
        el.name = name;
        el.value = initialVal;
        form.appendChild(el);
      }
      return el;
    }

    const baseFieldsHiddenInput = ensureHiddenFormInput('proposalBaseFieldsJson', 'base_fields_json', '{}');
    const deletedUidsHiddenInput = ensureHiddenFormInput('proposalDeletedTableUidsJson', 'deleted_table_uids_json', '{}');

    let currentRevision = 0;
    let isApplyingRemote = false;
    let pushTimer = null;
    let isPushing = false;

    const SYNC_SCALAR_FIELDS = [
      'title', 'source', 'venue', 'venue_address', 'theme', 'semester',
      'event_date', 'end_date', 'start_time', 'end_time',
      'description', 'rationale', 'general_objectives', 'specific_objectives',
      'involved_subjects', 'target_participants', 'kpi_targets',
      'evaluation_method', 'evaluation_stakeholder', 'google_form_link',
      'floor_plan_notes', 'floor_plan_json',
      'guidelines_mechanics', 'guidelines_criteria', 'guidelines_scoring',
      'guidelines_regular_awards', 'guidelines_awards',
      'evaluation_questions'
    ];
    const SYNC_SCALAR_SET = new Set(SYNC_SCALAR_FIELDS);

    const MERGEABLE_FIELDS = new Set([
      'title', 'theme', 'venue', 'venue_address', 'description', 'rationale',
      'general_objectives', 'specific_objectives', 'involved_subjects',
      'kpi_targets', 'evaluation_method', 'floor_plan_notes',
      'guidelines_mechanics', 'guidelines_criteria', 'guidelines_scoring',
      'guidelines_regular_awards', 'guidelines_awards'
    ]);

    // Capture initial server baseline for every scalar field when page opens
    const baseFields = {};
    SYNC_SCALAR_FIELDS.forEach(name => {
      const el = form.querySelector(`[name="${name}"]`);
      if (el) {
        baseFields[name] = String(el.value ?? '');
      }
    });

    function syncHiddenMetadataInputs() {
      try {
        baseFieldsHiddenInput.value = JSON.stringify(baseFields);
      } catch (e) {}
      try {
        const delPayload = {};
        Object.keys(TABLE_CONFIGS).forEach(tblKey => {
          delPayload[tblKey] = Array.from(tableState[tblKey].deleted);
        });
        deletedUidsHiddenInput.value = JSON.stringify(delPayload);
      } catch (e) {}
    }

    const dirtyFields = new Set();

    function genRowUid(prefix) {
      return (prefix || 'r_') + (currentUserId || 0) + '_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 7);
    }

    function setSelectValueWithFallback(sel, val) {
      if (!sel) return;
      const nextVal = String(val ?? '');
      if (nextVal !== '' && !Array.from(sel.options).some(opt => opt.value === nextVal)) {
        const opt = document.createElement('option');
        opt.value = nextVal;
        opt.textContent = nextVal;
        sel.appendChild(opt);
      }
      if (sel.value !== nextVal) {
        sel.value = nextVal;
      }
    }

    // Unified dynamic table configuration across all collaborative tables
    const TABLE_CONFIGS = {
      participants: {
        tbodyId: 'participant-sections-body',
        rowSelector: 'tr.participant-row',
        uidInputName: 'part_uid[]',
        uidPrefix: 'ap_',
        delKey: 'deleted_participant_uids',
        readRow(tr) {
          const sec = (tr.querySelector('input[name="part_section[]"]')?.value ?? '').trim();
          const cntRaw = (tr.querySelector('input[name="part_count[]"]')?.value ?? '').trim();
          const cnt = String(Math.max(0, parseInt(cntRaw || '0', 10) || 0));
          const tch = (tr.querySelector('input[name="part_teacher[]"]')?.value ?? '').trim();
          return { section: sec, count: cnt, teacher: tch };
        },
        isBlank(d) {
          return String(d.section || '').trim() === '' && (parseInt(d.count || '0', 10) || 0) === 0 && String(d.teacher || '').trim() === '';
        },
        addNewRow(item) {
          if (typeof window.addParticipantSectionRow !== 'function') return null;
          window.addParticipantSectionRow(String(item.section || ''), String(item.count ?? ''), String(item.teacher || ''));
          const tbody = document.getElementById('participant-sections-body');
          const rows = tbody ? tbody.querySelectorAll('tr.participant-row') : [];
          return rows.length ? rows[rows.length - 1] : null;
        },
        updateRow(tr, item, activeEl) {
          let changed = false;
          const sIn = tr.querySelector('input[name="part_section[]"]');
          const cIn = tr.querySelector('input[name="part_count[]"]');
          const tIn = tr.querySelector('input[name="part_teacher[]"]');
          const nextSec = String(item.section || '');
          const nextCnt = String(item.count ?? '');
          const nextTch = String(item.teacher || '');
          if (sIn && sIn !== activeEl && sIn.value !== nextSec) { sIn.value = nextSec; changed = true; }
          if (cIn && cIn !== activeEl && String(cIn.value) !== String(nextCnt)) { cIn.value = nextCnt; changed = true; }
          if (tIn && !(tr.querySelector('.tms-input') && tr.querySelector('.tms-input') === activeEl) && tIn.value !== nextTch) {
            tIn.value = nextTch;
            if (typeof window.syncTmsFromHidden === 'function') window.syncTmsFromHidden(tr);
            changed = true;
          }
          return changed;
        },
        afterMutate() {
          if (typeof window.renumberParticipantRows === 'function') window.renumberParticipantRows();
          if (typeof window.updateTotalTargetParticipants === 'function') window.updateTotalTargetParticipants();
          if (typeof window.syncKpiSectionTables === 'function') window.syncKpiSectionTables();
        }
      },
      materials: {
        tbodyId: 'materials-body',
        rowSelector: 'tr',
        uidInputName: 'mat_uid[]',
        uidPrefix: 'mat_',
        delKey: 'deleted_materials_uids',
        readRow(tr) {
          return {
            item_name: (tr.querySelector('input[name="mat_item[]"]')?.value ?? '').trim(),
            description: (tr.querySelector('input[name="mat_desc[]"]')?.value ?? '').trim(),
            quantity: String(Math.max(0, parseInt((tr.querySelector('input[name="mat_qty[]"]')?.value ?? '1'), 10) || 1)),
            provider: (tr.querySelector('select[name="mat_provider[]"]')?.value ?? 'in_house').trim(),
            billing_unit: (tr.querySelector('select[name="mat_unit[]"]')?.value ?? 'fixed').trim(),
            rate: (tr.querySelector('input[name="mat_rate[]"]')?.value ?? '0.00').trim(),
            est_cost: (tr.querySelector('input[name="mat_cost[]"]')?.value ?? '0.00').trim()
          };
        },
        isBlank(d) {
          return String(d.item_name || '').trim() === '' && String(d.description || '').trim() === '';
        },
        addNewRow(item) {
          if (typeof window.addRow !== 'function') return null;
          window.addRow('materials');
          const tbody = document.getElementById('materials-body');
          const rows = tbody ? tbody.querySelectorAll('tr') : [];
          const tr = rows.length ? rows[rows.length - 1] : null;
          if (tr) this.updateRow(tr, item, null);
          return tr;
        },
        updateRow(tr, item, activeEl) {
          let changed = false;
          const pairs = [
            ['input[name="mat_item[]"]', String(item.item_name || '')],
            ['input[name="mat_desc[]"]', String(item.description || '')],
            ['input[name="mat_qty[]"]', String(item.quantity ?? '1')],
          ];
          pairs.forEach(([sel, val]) => {
            const el = tr.querySelector(sel);
            if (el && el !== activeEl && el.value !== val) { el.value = val; changed = true; }
          });
          const prov = tr.querySelector('select[name="mat_provider[]"]');
          const nextProv = String(item.provider || 'in_house');
          if (prov && prov !== activeEl && prov.value !== nextProv) {
            prov.value = nextProv;
            if (typeof window.handleMaterialProviderChange === 'function') window.handleMaterialProviderChange(prov);
            changed = true;
          }
          const unit = tr.querySelector('select[name="mat_unit[]"]');
          const nextUnit = String(item.billing_unit || 'fixed');
          if (unit && unit !== activeEl && unit.value !== nextUnit) {
            unit.value = nextUnit;
            changed = true;
          }
          const rate = tr.querySelector('input[name="mat_rate[]"]');
          const nextRate = String(item.rate ?? '0.00');
          if (rate && rate !== activeEl && rate.value !== nextRate) {
            rate.value = nextRate;
            if (typeof window.calculateMaterialRow === 'function') window.calculateMaterialRow(rate);
            changed = true;
          }
          const cost = tr.querySelector('input[name="mat_cost[]"]');
          const nextCost = String(item.est_cost ?? '0.00');
          if (cost && cost !== activeEl && cost.value !== nextCost) {
            cost.value = nextCost;
            changed = true;
          }
          return changed;
        },
        afterMutate() {
          if (typeof window.updateTotal === 'function') window.updateTotal();
        }
      },
      program: {
        tbodyId: 'program-body',
        rowSelector: 'tr',
        uidInputName: 'prog_uid[]',
        uidPrefix: 'prog_',
        delKey: 'deleted_program_uids',
        readRow(tr) {
          return {
            time_slot: (tr.querySelector('input[name="prog_time[]"]')?.value ?? '').trim(),
            segment: (tr.querySelector('input[name="prog_segment[]"]')?.value ?? '').trim(),
            description: (tr.querySelector('input[name="prog_desc[]"]')?.value ?? '').trim(),
            person_ic: (tr.querySelector('input[name="prog_pic[]"]')?.value ?? '').trim()
          };
        },
        isBlank(d) {
          return String(d.segment || '').trim() === '' && String(d.description || '').trim() === '' &&
            String(d.time_slot || '').trim() === '' && String(d.person_ic || '').trim() === '';
        },
        addNewRow(item) {
          if (typeof window.addRow !== 'function') return null;
          window.addRow('program');
          const tbody = document.getElementById('program-body');
          const rows = tbody ? tbody.querySelectorAll('tr') : [];
          const tr = rows.length ? rows[rows.length - 1] : null;
          if (tr) this.updateRow(tr, item, null);
          return tr;
        },
        updateRow(tr, item, activeEl) {
          let changed = false;
          const pairs = [
            ['input[name="prog_time[]"]', String(item.time_slot || '').slice(0, 5)],
            ['input[name="prog_segment[]"]', String(item.segment || '')],
            ['input[name="prog_desc[]"]', String(item.description || '')],
            ['input[name="prog_pic[]"]', String(item.person_ic || '')],
          ];
          pairs.forEach(([sel, val]) => {
            const el = tr.querySelector(sel);
            if (el && el !== activeEl && el.value !== val) { el.value = val; changed = true; }
          });
          return changed;
        },
        afterMutate() {}
      },
      schedules: {
        tbodyId: 'schedule-body',
        rowSelector: 'tr',
        uidInputName: 'sched_uid[]',
        uidPrefix: 'sched_',
        delKey: 'deleted_schedules_uids',
        readRow(tr) {
          return {
            sched_date: (tr.querySelector('input[name="sched_date[]"]')?.value ?? '').trim(),
            event_name: (tr.querySelector('input[name="sched_event[]"]')?.value ?? '').trim(),
            schedule_type: (tr.querySelector('input[name="sched_type[]"]')?.value ?? 'main_event').trim(),
            venue: (tr.querySelector('input[name="sched_venue[]"]')?.value ?? '').trim(),
            organizer: (tr.querySelector('select[name="sched_organizer[]"]')?.value ?? '').trim()
          };
        },
        isBlank(d) {
          return String(d.event_name || '').trim() === '' && String(d.sched_date || '').trim() === '' && String(d.venue || '').trim() === '';
        },
        addNewRow(item) {
          if (typeof window.addRow !== 'function') return null;
          window.addRow('schedule');
          const tbody = document.getElementById('schedule-body');
          const rows = tbody ? tbody.querySelectorAll('tr') : [];
          const tr = rows.length ? rows[rows.length - 1] : null;
          if (tr) this.updateRow(tr, item, null);
          return tr;
        },
        updateRow(tr, item, activeEl) {
          let changed = false;
          const pairs = [
            ['input[name="sched_date[]"]', String(item.sched_date || '')],
            ['input[name="sched_event[]"]', String(item.event_name || '')],
            ['input[name="sched_type[]"]', String(item.schedule_type || 'main_event')],
            ['input[name="sched_venue[]"]', String(item.venue || '')],
          ];
          pairs.forEach(([sel, val]) => {
            const el = tr.querySelector(sel);
            if (el && el !== activeEl && el.value !== val) { el.value = val; changed = true; }
          });
          const orgSel = tr.querySelector('select[name="sched_organizer[]"]');
          const nextOrg = String(item.organizer || '');
          if (orgSel && orgSel !== activeEl && orgSel.value !== nextOrg) {
            setSelectValueWithFallback(orgSel, nextOrg);
            orgSel.setAttribute('data-initial-value', nextOrg);
            changed = true;
          }
          return changed;
        },
        afterMutate() {
          if (typeof window.refreshEncodedOrganizerDropdowns === 'function') window.refreshEncodedOrganizerDropdowns();
          if (typeof window.renderScheduleTimelineCalendar === 'function') window.renderScheduleTimelineCalendar();
        }
      },
      manpower: {
        tbodyId: 'manpower-body',
        rowSelector: 'tr',
        uidInputName: 'mp_uid[]',
        uidPrefix: 'mp_',
        delKey: 'deleted_manpower_uids',
        ensureMemberCountField(tr) {
          if (!tr) return null;
          let cIn = tr.querySelector('input[name="mp_member_count[]"]');
          if (cIn) return cIn;
          const tds = tr.querySelectorAll('td');
          const newTd = document.createElement('td');
          newTd.innerHTML = '<input type="number" name="mp_member_count[]" class="form-control mp-count-field" value="1" min="0" step="1" oninput="updateManpowerSummary()">';
          if (tds.length >= 4) {
            tr.insertBefore(newTd, tds[tds.length - 1]);
          } else {
            tr.appendChild(newTd);
          }
          return newTd.querySelector('input[name="mp_member_count[]"]');
        },
        readRow(tr) {
          const cIn = this.ensureMemberCountField(tr);
          return {
            role: (tr.querySelector('select[name="mp_role[]"]')?.value ?? '').trim(),
            assigned_person: (tr.querySelector('input[name="mp_person[]"]')?.value ?? '').trim(),
            type: (tr.querySelector('select[name="mp_type[]"]')?.value ?? 'faculty').trim(),
            member_count: String(Math.max(0, parseInt((cIn?.value ?? '1'), 10) || 0))
          };
        },
        isBlank(d) {
          return String(d.assigned_person || '').trim() === '' && String(d.role || '').trim() === '';
        },
        addNewRow(item) {
          if (typeof window.addRow !== 'function') return null;
          window.addRow('manpower');
          const tbody = document.getElementById('manpower-body');
          const rows = tbody ? tbody.querySelectorAll('tr') : [];
          const tr = rows.length ? rows[rows.length - 1] : null;
          if (tr) this.updateRow(tr, item, null);
          return tr;
        },
        updateRow(tr, item, activeEl) {
          let changed = false;
          const roleSel = tr.querySelector('select[name="mp_role[]"]');
          const nextRole = String(item.role || '');
          if (roleSel && roleSel !== activeEl && nextRole !== '' && roleSel.value !== nextRole) {
            setSelectValueWithFallback(roleSel, nextRole);
            changed = true;
          }
          const pIn = tr.querySelector('input[name="mp_person[]"]');
          const nextPerson = String(item.assigned_person || '');
          if (pIn && pIn !== activeEl && pIn.value !== nextPerson) { pIn.value = nextPerson; changed = true; }
          const tSel = tr.querySelector('select[name="mp_type[]"]');
          const nextType = String(item.type || 'faculty');
          if (tSel && tSel !== activeEl && tSel.value !== nextType) { tSel.value = nextType; changed = true; }
          const cIn = this.ensureMemberCountField(tr);
          const nextCnt = String(item.member_count ?? '1');
          if (cIn && cIn !== activeEl && String(cIn.value) !== nextCnt) { cIn.value = nextCnt; changed = true; }
          return changed;
        },
        afterMutate() {
          if (typeof window.updateManpowerSummary === 'function') window.updateManpowerSummary();
          if (typeof window.refreshEncodedOrganizerDropdowns === 'function') window.refreshEncodedOrganizerDropdowns();
        }
      },
      kpi: {
        tbodyId: 'kpi-body',
        rowSelector: 'tr',
        uidInputName: 'kpi_uid[]',
        uidPrefix: 'kpi_',
        delKey: 'deleted_kpi_uids',
        readRow(tr) {
          return {
            indicator: (tr.querySelector('input[name="kpi_indicator[]"]')?.value ?? '').trim(),
            target_metric: (tr.querySelector('input[name="kpi_target[]"]')?.value ?? '').trim(),
            evaluation_method: (tr.querySelector('input[name="kpi_method[]"]')?.value ?? '').trim()
          };
        },
        isBlank(d) {
          return String(d.indicator || '').trim() === '' &&
            String(d.target_metric || '').trim() === '' &&
            String(d.evaluation_method || '').trim() === '';
        },
        addNewRow(item) {
          if (typeof window.addKpiRow !== 'function') return null;
          window.addKpiRow(String(item.indicator || ''), String(item.target_metric || ''), String(item.evaluation_method || ''));
          const tbody = document.getElementById('kpi-body');
          const rows = tbody ? tbody.querySelectorAll('tr') : [];
          return rows.length ? rows[rows.length - 1] : null;
        },
        updateRow(tr, item, activeEl) {
          let changed = false;
          const pairs = [
            ['input[name="kpi_indicator[]"]', String(item.indicator || '')],
            ['input[name="kpi_target[]"]', String(item.target_metric || '')],
            ['input[name="kpi_method[]"]', String(item.evaluation_method || '')],
          ];
          pairs.forEach(([sel, val]) => {
            const el = tr.querySelector(sel);
            if (el && el !== activeEl && el.value !== val) { el.value = val; changed = true; }
          });
          return changed;
        },
        afterMutate() {
          if (typeof window.checkKpiDeleteButtons === 'function') window.checkKpiDeleteButtons();
          if (typeof window.renumberKpiRows === 'function') window.renumberKpiRows();
          if (typeof window.renderKpiPagination === 'function') window.renderKpiPagination();
        }
      }
    };

    const tableState = {};
    Object.keys(TABLE_CONFIGS).forEach(tblKey => {
      tableState[tblKey] = {
        dirty: new Set(),
        deleted: new Set(),
        known: new Set()
      };
    });

    function setTableRowUid(tr, cfg, uid) {
      if (!tr || !uid) return;
      tr.dataset.rowUid = uid;
      let hidden = tr.querySelector(`input[name="${cfg.uidInputName}"]`);
      if (!hidden) {
        hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = cfg.uidInputName;
        const firstTd = tr.querySelector('td') || tr;
        firstTd.appendChild(hidden);
      }
      hidden.value = uid;
    }

    function ensureInitialTableUids() {
      Object.keys(TABLE_CONFIGS).forEach(tblKey => {
        const cfg = TABLE_CONFIGS[tblKey];
        const st = tableState[tblKey];
        const tbody = document.getElementById(cfg.tbodyId);
        if (!tbody) return;
        tbody.querySelectorAll(cfg.rowSelector).forEach((tr, idx) => {
          const existingInputVal = (tr.querySelector(`input[name="${cfg.uidInputName}"]`)?.value ?? '').trim();
          const uid = existingInputVal || tr.dataset.rowUid || (cfg.uidPrefix + 'init_' + idx);
          setTableRowUid(tr, cfg, uid);
          if (!cfg.isBlank(cfg.readRow(tr))) {
            st.known.add(uid);
          }
        });
      });
      syncHiddenMetadataInputs();
    }
    ensureInitialTableUids();

    function syncUpdatedAtEverywhere(ts, clearLocalCache) {
      if (!ts) return;
      form.setAttribute('data-server-updated-at', ts);
      const lk = document.getElementById('proposalLastKnownUpdatedAt');
      if (lk) lk.value = ts;
      if (clearLocalCache && typeof window.OfflineDraftsMarkSynced === 'function') {
        window.OfflineDraftsMarkSynced(ts, activityId);
      } else if (typeof window.OfflineDraftsSyncUpdatedAt === 'function') {
        window.OfflineDraftsSyncUpdatedAt(ts, activityId);
      }
    }

    function setPill(text, tone) {
      if (!statusPill) return;
      statusPill.textContent = text;
      if (tone === 'syncing') {
        statusPill.style.background = 'rgba(2,132,199,0.12)';
        statusPill.style.color = '#0369A1';
        statusPill.style.borderColor = '#38BDF8';
      } else if (tone === 'warn') {
        statusPill.style.background = 'rgba(245,158,11,0.12)';
        statusPill.style.color = '#B45309';
        statusPill.style.borderColor = '#FCD34D';
      } else {
        statusPill.style.background = 'rgba(16,185,129,0.12)';
        statusPill.style.color = '#047857';
        statusPill.style.borderColor = '#6EE7B7';
      }
    }

    function getActiveFieldName() {
      const ae = document.activeElement;
      if (!ae || !form.contains(ae)) return '';
      return ae.getAttribute('name') || ae.id || '';
    }

    function flashUpdated(el) {
      if (!el) return;
      el.style.transition = 'box-shadow 0.25s ease';
      el.style.boxShadow = '0 0 0 2px rgba(16, 185, 129, 0.55)';
      setTimeout(() => {
        el.style.boxShadow = '';
      }, 1100);
    }

    function findTableRowByUid(tbody, cfg, uid) {
      if (!tbody || !uid) return null;
      const rows = tbody.querySelectorAll(cfg.rowSelector);
      for (const r of rows) {
        if (r.dataset.rowUid === uid) return r;
      }
      return null;
    }

    function mergeRemoteTable(tblKey, data) {
      const cfg = TABLE_CONFIGS[tblKey];
      const st = tableState[tblKey];
      const tbody = document.getElementById(cfg.tbodyId);
      if (!tbody || !data.tables || !Array.isArray(data.tables[tblKey])) return;

      const activeEl = document.activeElement;
      const incomingRows = data.tables[tblKey];
      const deletedMap = (data.tables[cfg.delKey] && typeof data.tables[cfg.delKey] === 'object')
        ? data.tables[cfg.delKey]
        : {};

      let mutated = false;

      // 1. Remove rows deleted remotely since our last known revision
      Object.keys(deletedMap).forEach(delUid => {
        const delRev = parseInt(deletedMap[delUid] || '0', 10);
        if (delRev > currentRevision && !st.dirty.has(delUid)) {
          const targetRow = findTableRowByUid(tbody, cfg, delUid);
          if (targetRow && !(activeEl && targetRow.contains(activeEl))) {
            targetRow.remove();
            st.known.delete(delUid);
            mutated = true;
          }
        }
      });

      // 2. Filter non-blank incoming rows excluding pending local deletions
      const activeRemoteRows = incomingRows.filter(item => {
        if (!item || !item.uid) return false;
        if (st.deleted.has(item.uid)) return false;
        return !cfg.isBlank(item);
      });

      // If remote has rows and local only has an untouched blank placeholder row, replace placeholder cleanly
      const curRows = Array.from(tbody.querySelectorAll(cfg.rowSelector));
      if (activeRemoteRows.length > 0 && curRows.length === 1) {
        const soleRow = curRows[0];
        const soleUid = soleRow.dataset.rowUid || '';
        const soleFocused = activeEl && soleRow.contains(activeEl);
        if (cfg.isBlank(cfg.readRow(soleRow)) && !st.dirty.has(soleUid) && !soleFocused) {
          soleRow.remove();
          mutated = true;
        }
      }

      // 3. Upsert remote rows by stable row_uid without overwriting locally dirty rows
      activeRemoteRows.forEach(item => {
        const uid = String(item.uid);
        st.known.add(uid);
        if (st.dirty.has(uid)) return;

        let row = findTableRowByUid(tbody, cfg, uid);
        if (!row) {
          row = cfg.addNewRow(item);
          if (row) {
            setTableRowUid(row, cfg, uid);
            flashUpdated(row);
            mutated = true;
          }
          return;
        }

        if (cfg.updateRow(row, item, activeEl)) {
          flashUpdated(row);
          mutated = true;
        }
      });

      if (tbody.querySelectorAll(cfg.rowSelector).length === 0) {
        const blankRow = cfg.addNewRow({});
        if (blankRow) {
          setTableRowUid(blankRow, cfg, genRowUid(cfg.uidPrefix));
        }
      }

      if (mutated) {
        cfg.afterMutate();
      }
    }

    function hasAnyPendingEdits() {
      if (dirtyFields.size > 0) return true;
      return Object.keys(tableState).some(k => tableState[k].dirty.size > 0 || tableState[k].deleted.size > 0);
    }

    function applyRemoteSnapshot(data, pushedSnapshot) {
      isApplyingRemote = true;
      try {
        const activeEl = document.activeElement;
        const fields = data.fields || {};
        const fieldRevs = data.field_revs || {};

        Object.keys(fields).forEach(name => {
          const nextVal = String(fields[name] ?? '');
          const fRev = parseInt(fieldRevs[name] || '0', 10);
          const wasMergedAfterPush = !!(pushedSnapshot && Object.prototype.hasOwnProperty.call(pushedSnapshot, name) && nextVal !== pushedSnapshot[name]);

          if (dirtyFields.has(name) && !wasMergedAfterPush) return;
          if (!wasMergedAfterPush && currentRevision > 0 && fRev > 0 && fRev <= currentRevision) return;

          const el = form.querySelector(`[name="${name}"]`);
          if (!el) return;
          // Preserve baseline at what the active input actually holds when skipping DOM overwrite
          if (el === activeEl && !wasMergedAfterPush) return;

          if (wasMergedAfterPush || (!dirtyFields.has(name) && (currentRevision === 0 || fRev === 0 || fRev > currentRevision))) {
            baseFields[name] = nextVal;
          }

          if (el.value !== nextVal) {
            el.value = nextVal;
            flashUpdated(el);
            if (name === 'floor_plan_json' && typeof window.fpApplyRemoteJson === 'function') {
              window.fpApplyRemoteJson(nextVal);
            }
            if ((name === 'guidelines_criteria' || name === 'guidelines_scoring') && typeof window.hydrateCombinedCriteriaListFromTextareas === 'function') {
              window.hydrateCombinedCriteriaListFromTextareas(true);
            }
            if (name === 'evaluation_questions' && nextVal) {
              try {
                const parsedQ = JSON.parse(nextVal);
                if (Array.isArray(parsedQ)) {
                  window.questionsList = parsedQ;
                  if (typeof window.renderQuestions === 'function') window.renderQuestions();
                  if (typeof window.setEvaluationState === 'function') window.setEvaluationState('READY');
                }
              } catch (e) {}
            }
          }
          if (wasMergedAfterPush) {
            dirtyFields.delete(name);
          }
        });

        // Always keep Step 7 criteria badge synced with rendered criteria rows
        if (typeof window.updateCombinedCriteriaTotalBadge === 'function') {
          window.updateCombinedCriteriaTotalBadge();
        }

        Object.keys(TABLE_CONFIGS).forEach(tblKey => {
          mergeRemoteTable(tblKey, data);
        });

        syncHiddenMetadataInputs();

        if (data.server_updated_at) {
          syncUpdatedAtEverywhere(data.server_updated_at, !hasAnyPendingEdits());
        }
      } finally {
        setTimeout(() => { isApplyingRemote = false; }, 120);
      }
    }

    function updateEditorsDisplay(editors, customPrefix) {
      if (Array.isArray(editors) && editors.length > 0) {
        const names = editors.map(e => e.name).filter(Boolean).join(', ');
        setPill((customPrefix ? customPrefix + ' · ' : '🟢 Live · Editing: ') + names, 'ok');
      } else {
        setPill(customPrefix || '🟢 Live Sync', 'ok');
      }
    }

    function collectDeltaPayload() {
      const fieldsDelta = {};
      const baseSnapshot = {};
      const pushedFieldKeys = [];

      dirtyFields.forEach(name => {
        const el = form.querySelector(`[name="${name}"]`);
        if (el) {
          fieldsDelta[name] = el.value ?? '';
          baseSnapshot[name] = Object.prototype.hasOwnProperty.call(baseFields, name) ? baseFields[name] : '';
          pushedFieldKeys.push(name);
        }
      });

      // Whenever floor plan JSON changed, include exported non-blank preview image alongside it
      if (Object.prototype.hasOwnProperty.call(fieldsDelta, 'floor_plan_json')) {
        const imgEl = document.getElementById('fp-canvas-image');
        if (imgEl && imgEl.value && imgEl.value.startsWith('data:image/png;base64,')) {
          fieldsDelta['floor_plan_image'] = imgEl.value;
        }
      }

      const tableOps = {};
      let hasTableChanges = false;
      Object.keys(TABLE_CONFIGS).forEach(tblKey => {
        const cfg = TABLE_CONFIGS[tblKey];
        const st = tableState[tblKey];
        const tbody = document.getElementById(cfg.tbodyId);
        const upserts = [];
        const pushedUids = [];
        if (tbody) {
          st.dirty.forEach(uid => {
            const row = findTableRowByUid(tbody, cfg, uid);
            if (!row) return;
            const d = cfg.readRow(row);
            if (!st.known.has(uid) && cfg.isBlank(d)) return;
            upserts.push(Object.assign({ uid }, d));
            pushedUids.push(uid);
          });
        }
        const deletes = Array.from(st.deleted);
        if (upserts.length > 0 || deletes.length > 0) {
          hasTableChanges = true;
          tableOps[tblKey] = { upserts, deletes, pushedUids };
        }
      });

      return {
        fieldsDelta,
        baseSnapshot,
        pushedFieldKeys,
        tableOps,
        hasAnything: pushedFieldKeys.length > 0 || hasTableChanges
      };
    }

    async function pushChanges() {
      if (isApplyingRemote || isPushing) return;
      activityId = getActivityId() || activityId;
      const delta = collectDeltaPayload();
      if (!delta.hasAnything) return;

      isPushing = true;
      setPill('🔄 Syncing...', 'syncing');

      // Strip pushedUids before sending JSON payload
      const wireTableOps = {};
      Object.keys(delta.tableOps).forEach(tblKey => {
        wireTableOps[tblKey] = {
          upserts: delta.tableOps[tblKey].upserts,
          deletes: delta.tableOps[tblKey].deletes
        };
      });

      try {
        const res = await fetch(syncEndpoint, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            action: 'push',
            activity_id: activityId,
            session_token: resolvedSessionToken,
            base_revision: currentRevision,
            active_field: getActiveFieldName(),
            fields: delta.fieldsDelta,
            base_fields: delta.baseSnapshot,
            participant_ops: wireTableOps.participants || null,
            table_ops: wireTableOps
          })
        });
        const data = await res.json();
        if (data && data.success) {
          const mergedServerFields = data.fields || {};
          const safeApplySnapshotFields = {};
          delta.pushedFieldKeys.forEach(k => {
            const el = form.querySelector(`[name="${k}"]`);
            const sentVal = String(delta.fieldsDelta[k] ?? '');
            const serverMergedVal = Object.prototype.hasOwnProperty.call(mergedServerFields, k)
              ? String(mergedServerFields[k] ?? '')
              : sentVal;

            if (el && (el.value ?? '') === sentVal) {
              dirtyFields.delete(k);
              baseFields[k] = serverMergedVal;
              safeApplySnapshotFields[k] = sentVal;
            } else {
              // User typed extra characters mid-flight; keep sentVal as baseline until next push merges
              baseFields[k] = sentVal;
            }
          });

          Object.keys(delta.tableOps).forEach(tblKey => {
            const st = tableState[tblKey];
            const op = delta.tableOps[tblKey];
            (op.pushedUids || []).forEach(uid => {
              st.known.add(uid);
              st.dirty.delete(uid);
            });
            (op.deletes || []).forEach(uid => {
              st.known.delete(uid);
              st.deleted.delete(uid);
            });
          });

          applyRemoteSnapshot(data, safeApplySnapshotFields);
          if (data.revision) {
            currentRevision = Math.max(currentRevision, parseInt(data.revision, 10));
          }

          const allClean = !hasAnyPendingEdits();
          if (data.server_updated_at) {
            syncUpdatedAtEverywhere(data.server_updated_at, allClean);
          } else if (allClean && typeof window.OfflineDraftsMarkSynced === 'function') {
            window.OfflineDraftsMarkSynced(form.getAttribute('data-server-updated-at') || '', activityId);
          }

          updateEditorsDisplay(data.active_editors, '✓ Synced');
          if (!allClean) {
            schedulePush();
          }
        } else {
          setPill('⚠️ Sync Retry', 'warn');
        }
      } catch (e) {
        setPill('⚠️ Offline / Queued', 'warn');
      } finally {
        syncHiddenMetadataInputs();
        isPushing = false;
      }
    }

    async function pullChanges() {
      if (document.hidden) return;
      activityId = getActivityId() || activityId;
      try {
        const qs = new URLSearchParams({
          action: 'pull',
          activity_id: String(activityId),
          session_token: resolvedSessionToken,
          since_revision: String(currentRevision),
          active_field: getActiveFieldName()
        });
        const res = await fetch(syncEndpoint + '?' + qs.toString(), { cache: 'no-store' });
        const data = await res.json();
        if (!data || !data.success) return;

        if (data.has_changes) {
          applyRemoteSnapshot(data, null);
          currentRevision = Math.max(currentRevision, parseInt(data.revision || currentRevision, 10));
          const who = (data.last_updated_name && parseInt(data.last_updated_by || '0', 10) !== currentUserId)
            ? `Synced from ${data.last_updated_name}`
            : 'Synced';
          updateEditorsDisplay(data.active_editors, '✓ ' + who);
        } else {
          if (data.revision && currentRevision === 0) {
            currentRevision = parseInt(data.revision, 10);
          }
          if (data.server_updated_at) {
            syncUpdatedAtEverywhere(data.server_updated_at, !hasAnyPendingEdits());
          }
          updateEditorsDisplay(data.active_editors, '');
        }
      } catch (e) {}
    }

    function schedulePush() {
      if (isApplyingRemote) return;
      syncHiddenMetadataInputs();
      clearTimeout(pushTimer);
      pushTimer = setTimeout(pushChanges, 650);
    }

    function markTargetDirty(target) {
      if (isApplyingRemote || !target) return;

      // Check every collaborative dynamic table body
      const tbodyMatch = target.closest ? target.closest('tbody') : null;
      if (tbodyMatch) {
        for (const tblKey of Object.keys(TABLE_CONFIGS)) {
          const cfg = TABLE_CONFIGS[tblKey];
          if (tbodyMatch.id === cfg.tbodyId) {
            const tr = target.closest(cfg.rowSelector);
            if (tr) {
              if (!tr.dataset.rowUid) {
                setTableRowUid(tr, cfg, genRowUid(cfg.uidPrefix));
              } else {
                setTableRowUid(tr, cfg, tr.dataset.rowUid);
              }
              tableState[tblKey].deleted.delete(tr.dataset.rowUid);
              tableState[tblKey].dirty.add(tr.dataset.rowUid);
              schedulePush();
              return;
            }
          }
        }
      }

      const fName = target.getAttribute ? (target.getAttribute('name') || '') : '';
      if (fName && SYNC_SCALAR_SET.has(fName)) {
        dirtyFields.add(fName);
        schedulePush();
      }
    }

    form.addEventListener('input', e => markTargetDirty(e.target));
    form.addEventListener('change', e => markTargetDirty(e.target));
    form.addEventListener('submit', () => {
      syncHiddenMetadataInputs();
    });

    // Observe dynamic row additions/removals across ALL 5 collaborative tables
    if (typeof MutationObserver !== 'undefined') {
      Object.keys(TABLE_CONFIGS).forEach(tblKey => {
        const cfg = TABLE_CONFIGS[tblKey];
        const st = tableState[tblKey];
        const tbody = document.getElementById(cfg.tbodyId);
        if (!tbody) return;

        const obs = new MutationObserver(mutations => {
          if (isApplyingRemote) return;
          let sawMutation = false;

          mutations.forEach(m => {
            m.addedNodes.forEach(node => {
              if (node.nodeType !== 1) return;
              const rows = node.matches && node.matches(cfg.rowSelector)
                ? [node]
                : Array.from(node.querySelectorAll ? node.querySelectorAll(cfg.rowSelector) : []);
              rows.forEach(tr => {
                const existingUid = (tr.querySelector(`input[name="${cfg.uidInputName}"]`)?.value ?? '').trim() || tr.dataset.rowUid;
                setTableRowUid(tr, cfg, existingUid || genRowUid(cfg.uidPrefix));
                const d = cfg.readRow(tr);
                if (!cfg.isBlank(d)) {
                  st.deleted.delete(tr.dataset.rowUid);
                  st.dirty.add(tr.dataset.rowUid);
                  sawMutation = true;
                }
              });
            });

            m.removedNodes.forEach(node => {
              if (node.nodeType !== 1) return;
              const rows = node.matches && node.matches(cfg.rowSelector)
                ? [node]
                : Array.from(node.querySelectorAll ? node.querySelectorAll(cfg.rowSelector) : []);
              rows.forEach(tr => {
                const uid = tr.dataset ? tr.dataset.rowUid : '';
                if (uid && (st.known.has(uid) || !cfg.isBlank(cfg.readRow(tr)))) {
                  st.dirty.delete(uid);
                  st.deleted.add(uid);
                  sawMutation = true;
                }
              });
            });
          });

          if (sawMutation) {
            schedulePush();
          }
        });
        obs.observe(tbody, { childList: true });
      });
    }

    pullChanges();
    setInterval(pullChanges, 2200);

    window.ProposalLiveSync = {
      isActive: () => navigator.onLine,
      hasPendingLocalEdits: hasAnyPendingEdits,
      pullNow: pullChanges,
      pushNow: pushChanges,
      syncMetadata: syncHiddenMetadataInputs,
      onDraftSaved: (newActivityId) => {
        const nextId = parseInt(newActivityId || '0', 10) || 0;
        if (nextId > 0 && nextId !== activityId) {
          activityId = nextId;
          if (actInput) actInput.value = String(nextId);
          currentRevision = 0;
          pullChanges();
        }
      },
      applySavedMergedFields: (mergedFields, syncRev) => {
        if (!mergedFields || typeof mergedFields !== 'object') return;
        isApplyingRemote = true;
        try {
          Object.keys(mergedFields).forEach(k => {
            if (!SYNC_SCALAR_SET.has(k)) return;
            const nextVal = String(mergedFields[k] ?? '');
            const el = form.querySelector(`[name="${k}"]`);
            baseFields[k] = nextVal;
            dirtyFields.delete(k);
            if (el && el.value !== nextVal) {
              el.value = nextVal;
              flashUpdated(el);
            }
          });
          if (syncRev) {
            currentRevision = Math.max(currentRevision, parseInt(syncRev, 10) || 0);
          }
          syncHiddenMetadataInputs();
        } finally {
          setTimeout(() => { isApplyingRemote = false; }, 120);
        }
      },
      getBaseFields: () => Object.assign({}, baseFields),
      getMergeableFields: () => Array.from(MERGEABLE_FIELDS)
    };
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initProposalLiveSync);
  } else {
    initProposalLiveSync();
  }
})();
