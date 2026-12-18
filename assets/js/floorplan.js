    // FLOOR PLAN DRAWING ENGINE (Max 3 Floors: Ground, 2nd, 3rd)
    (function() {
      const BASE_CANVAS_W = 720;
      const BASE_CANVAS_H = 480;
      let CANVAS_W = BASE_CANVAS_W;
      let CANVAS_H = BASE_CANVAS_H;
      const GRID = 20;

      // Strict 3-floor definition: Ground Floor, 2nd Floor, 3rd Floor
      const ALLOWED_FLOORS = [
        { key: 'ground', label: 'Ground Floor', icon: '🏢' },
        { key: 'second', label: '2nd Floor', icon: '🏢' },
        { key: 'third', label: '3rd Floor', icon: '🏢' }
      ];
      const MAX_FLOORS = 3;

      let activeTool = 'select';
      let fillColor = '#dbeafe';
      let strokeWidth = 2;
      let gridOn = true;
      let selectedNode = null;

      let history = [];
      let redoStack = [];
      let isApplyingRemoteFloorPlan = false;
      let isDrawing = false;
      let drawStart = {
        x: 0,
        y: 0
      };
      let ghostShape = null;

      // Multi-floor state container
      const floorData = {
        ground: {
          name: 'Ground Floor',
          shapes: [],
          history: [],
          redoStack: [],
          image: ''
        }
      };
      let activeFloor = 'ground';

      // Konva init
      const stage = new Konva.Stage({
        container: 'fpStageDiv',
        width: CANVAS_W,
        height: CANVAS_H,
      });

      const mainLayer = new Konva.Layer();
      const ghostLayer = new Konva.Layer();
      const trLayer = new Konva.Layer();
      stage.add(mainLayer);
      stage.add(ghostLayer);
      stage.add(trLayer);

      const tr = new Konva.Transformer({
        rotateEnabled: true,
        enabledAnchors: ['top-left', 'top-right', 'bottom-left', 'bottom-right', 'middle-right', 'middle-left'],
        boundBoxFunc: (old, nb) => (nb.width < 10 || nb.height < 10) ? old : nb,
      });
      trLayer.add(tr);

      // Grid overlay
      const gridCanvas = document.getElementById('fpGridCanvas');
      const gCtx = gridCanvas ? gridCanvas.getContext('2d') : null;

      function getContentBounds() {
        const children = mainLayer ? mainLayer.getChildren() : [];
        if (!children || children.length === 0) {
          return { minX: 0, minY: 0, maxX: BASE_CANVAS_W, maxY: BASE_CANVAS_H, empty: true };
        }
        let minX = Infinity, minY = Infinity, maxX = -Infinity, maxY = -Infinity;
        children.forEach(node => {
          try {
            const r = node.getClientRect({ relativeTo: mainLayer });
            if (r && (r.width > 0 || r.height > 0)) {
              minX = Math.min(minX, r.x);
              minY = Math.min(minY, r.y);
              maxX = Math.max(maxX, r.x + r.width);
              maxY = Math.max(maxY, r.y + r.height);
            }
          } catch (e) {}
        });
        if (!isFinite(maxX) || maxX <= 0) {
          return { minX: 0, minY: 0, maxX: BASE_CANVAS_W, maxY: BASE_CANVAS_H, empty: true };
        }
        return { minX, minY, maxX, maxY, empty: false };
      }

      function drawGrid() {
        if (!gridCanvas || !gCtx) return;
        const sc = stage.scaleX() || 1;
        const stageX = stage.x() || 0;
        const stageY = stage.y() || 0;
        const W = Math.max(1, Math.round(stage.width() || CANVAS_W * sc));
        const H = Math.max(1, Math.round(stage.height() || CANVAS_H * sc));
        gridCanvas.width = W;
        gridCanvas.height = H;
        gridCanvas.style.width = W + 'px';
        gridCanvas.style.height = H + 'px';
        gridCanvas.style.transform = 'none';
        gCtx.clearRect(0, 0, W, H);
        if (!gridOn) return;
        gCtx.strokeStyle = '#e5e7eb';
        gCtx.lineWidth = 0.5;
        const step = Math.max(4, GRID * sc);
        const startX = ((stageX % step) + step) % step;
        const startY = ((stageY % step) + step) % step;
        for (let x = startX; x <= W; x += step) {
          gCtx.beginPath();
          gCtx.moveTo(x, 0);
          gCtx.lineTo(x, H);
          gCtx.stroke();
        }
        for (let y = startY; y <= H; y += step) {
          gCtx.beginPath();
          gCtx.moveTo(0, y);
          gCtx.lineTo(W, y);
          gCtx.stroke();
        }
      }

      // Coordinate Mapping (Transforms screen pointer to virtual canvas coordinates)
      function getStageVirtualPointerPosition() {
        const pos = stage.getPointerPosition();
        if (!pos) return null;
        const transform = stage.getAbsoluteTransform().copy();
        transform.invert();
        return transform.point(pos);
      }

      // Fit-to-screen scale & Zoom helper
      function updateZoomLabel() {
        const btnReset = document.getElementById('fpZoomReset');
        if (btnReset) {
          const pct = Math.round(stage.scaleX() * 100);
          btnReset.textContent = `⊙ ${pct}%`;
        }
      }

      function applyFitToScreen(force = false) {
        const stageContainer = document.getElementById('fpStageContainer');
        if (!stageContainer) return 1;

        const containerW = Math.floor(stageContainer.clientWidth || (stageContainer.parentElement ? stageContainer.parentElement.clientWidth : 0) || 0);
        if (containerW < 100) return stage.scaleX() || 1;

        const bounds = getContentBounds();
        const neededW = Math.max(BASE_CANVAS_W, bounds.empty ? BASE_CANVAS_W : Math.ceil(bounds.maxX + 20));
        const neededH = Math.max(BASE_CANVAS_H, bounds.empty ? BASE_CANVAS_H : Math.ceil(bounds.maxY + 20));
        const isMobile = window.innerWidth <= 900;

        if (!isMobile && containerW >= neededW) {
          // Desktop / wide view: expand stage & grid edge-to-edge cleanly without distortion
          CANVAS_W = containerW;
          CANVAS_H = neededH;
          stage.width(CANVAS_W);
          stage.height(CANVAS_H);
          stage.scale({ x: 1, y: 1 });
          stage.position({ x: 0, y: 0 });
          stage.batchDraw();

          stageContainer.style.height = CANVAS_H + 'px';
          const stageDiv = document.getElementById('fpStageDiv');
          if (stageDiv) {
            stageDiv.style.width = CANVAS_W + 'px';
            stageDiv.style.height = CANVAS_H + 'px';
          }
          drawGrid();
          updateZoomLabel();
          return 1;
        } else {
          // Mobile / tablet / narrow container: scale uniformly without horizontal overflow or distortion
          CANVAS_W = neededW;
          CANVAS_H = neededH;
          const targetW = Math.max(containerW, 240);
          const fitScale = Math.min(1, targetW / CANVAS_W);
          const scaledW = Math.round(CANVAS_W * fitScale);
          const scaledH = Math.round(CANVAS_H * fitScale);

          stage.width(scaledW);
          stage.height(scaledH);
          stage.scale({ x: fitScale, y: fitScale });
          stage.position({ x: 0, y: 0 });
          stage.batchDraw();

          stageContainer.style.height = scaledH + 'px';
          const stageDiv = document.getElementById('fpStageDiv');
          if (stageDiv) {
            stageDiv.style.width = scaledW + 'px';
            stageDiv.style.height = scaledH + 'px';
          }
          drawGrid();
          updateZoomLabel();
          return fitScale;
        }
      }

      // Set container dimensions
      const stageDiv = document.getElementById('fpStageDiv');
      if (stageDiv) {
        stageDiv.style.width = CANVAS_W + 'px';
        stageDiv.style.height = CANVAS_H + 'px';
      }
      const stageContainer = document.getElementById('fpStageContainer');
      if (stageContainer) {
        stageContainer.style.height = CANVAS_H + 'px';
      }
      drawGrid();

      // Snap
      function snap(v) {
        return Math.round(v / GRID) * GRID;
      }

      function snapPt(x, y) {
        return gridOn ? {
          x: snap(x),
          y: snap(y)
        } : {
          x,
          y
        };
      }

      // Tool palette
      document.querySelectorAll('.fp-tool-btn').forEach(btn => {
        btn.addEventListener('click', () => {
          const tool = btn.dataset.tool;

          if (tool.startsWith('preset-')) {
            deselect();
            dropPreset(tool.replace('preset-', ''));
            return;
          }
          if (tool === 'eraser') {
            deleteSelected();
            return;
          }

          deselect();
          activeTool = tool;
          stage.draggable(tool === 'select');
          document.querySelectorAll('.fp-tool-btn').forEach(b => b.classList.remove('active'));
          btn.classList.add('active');
          stage.container().style.cursor = tool === 'select' ? 'default' : 'crosshair';
          setStatus(toolHint(tool));
        });
      });

      function toolHint(t) {
        return {
          select: 'Click a shape to select it. Drag to move. Use handles to resize.',
          rect: 'Click and drag to draw a room or area rectangle.',
          line: 'Click and drag to draw a wall or boundary.',
          arrow: 'Click and drag to draw a directional arrow.',
          ellipse: 'Click and drag to draw a circular table or feature.',
          text: 'Click anywhere to place a text label.',
        } [t] || '';
      }

      // Color / stroke toolbar
      document.querySelectorAll('.fp-color-btn').forEach(btn => {
        btn.addEventListener('click', () => {
          fillColor = btn.dataset.color;
          document.querySelectorAll('.fp-color-btn').forEach(b => b.classList.remove('selected'));
          btn.classList.add('selected');
          const customColorEl = document.getElementById('fpCustomColor');
          if (customColorEl) customColorEl.value = fillColor;
          applyToSelected();
        });
      });

      const customColorEl = document.getElementById('fpCustomColor');
      if (customColorEl) {
        customColorEl.addEventListener('input', e => {
          fillColor = e.target.value;
          document.querySelectorAll('.fp-color-btn').forEach(b => b.classList.remove('selected'));
          applyToSelected();
        });
      }

      const strokeWidthEl = document.getElementById('fpStrokeWidth');
      if (strokeWidthEl) {
        strokeWidthEl.addEventListener('change', e => {
          strokeWidth = parseInt(e.target.value);
        });
      }

      function applyToSelected() {
        if (!selectedNode) return;
        if (typeof selectedNode.fill === 'function') selectedNode.fill(fillColor);
        mainLayer.batchDraw();
        saveHistory();
        saveToHidden();
      }

      // Drawing interactions
      stage.on('mousedown touchstart', async e => {
        if (activeTool === 'select') return;
        if (e.target !== stage && e.target.getLayer() !== ghostLayer) return;

        const pos = getStageVirtualPointerPosition();
        if (!pos) return;
        const pt = snapPt(pos.x, pos.y);
        drawStart = pt;
        isDrawing = true;

        if (activeTool === 'text') {
          isDrawing = false;
          const label = window.STIModal
            ? await window.STIModal.prompt('Enter label text:', 'Label', { title: 'Add Floor Plan Label', confirmText: 'Add Label' })
            : prompt('Enter label text:', 'Label');
          if (!label) {
            return;
          }
          const txt = new Konva.Text({
            x: pt.x,
            y: pt.y,
            text: label,
            fontSize: 13,
            fontFamily: "'Plus Jakarta Sans', sans-serif",
            fill: '#1e2a3a',
            draggable: true,
            name: 'shape'
          });
          addShape(txt);
          isDrawing = false;
          return;
        }

        ghostShape = buildGhost(activeTool, pt);
        if (ghostShape) ghostLayer.add(ghostShape);
        ghostLayer.batchDraw();
      });

      stage.on('mousemove touchmove', () => {
        if (!isDrawing || !ghostShape) return;
        const pos = getStageVirtualPointerPosition();
        if (!pos) return;
        const pt = snapPt(pos.x, pos.y);
        const w = pt.x - drawStart.x,
          h = pt.y - drawStart.y;

        if (activeTool === 'rect') {
          ghostShape.x(Math.min(drawStart.x, pt.x));
          ghostShape.y(Math.min(drawStart.y, pt.y));
          ghostShape.width(Math.abs(w));
          ghostShape.height(Math.abs(h));
        } else if (activeTool === 'ellipse') {
          ghostShape.x(drawStart.x + w / 2);
          ghostShape.y(drawStart.y + h / 2);
          ghostShape.radiusX(Math.abs(w / 2));
          ghostShape.radiusY(Math.abs(h / 2));
        } else if (activeTool === 'line' || activeTool === 'arrow') {
          ghostShape.points([drawStart.x, drawStart.y, pt.x, pt.y]);
        }
        ghostLayer.batchDraw();
      });

      stage.on('mouseup touchend', () => {
        if (!isDrawing) return;
        isDrawing = false;
        if (ghostShape) {
          ghostShape.destroy();
          ghostLayer.batchDraw();
        }

        const pos = getStageVirtualPointerPosition();
        if (!pos) {
          ghostShape = null;
          return;
        }
        const pt = snapPt(pos.x, pos.y);
        const w = Math.abs(pt.x - drawStart.x);
        const h = Math.abs(pt.y - drawStart.y);

        if (w < 5 && h < 5) {
          ghostShape = null;
          return;
        }

        let shape = null;
        if (activeTool === 'rect') {
          shape = new Konva.Rect({
            x: Math.min(drawStart.x, pt.x),
            y: Math.min(drawStart.y, pt.y),
            width: w,
            height: h,
            fill: fillColor,
            stroke: '#1e2a3a',
            strokeWidth,
            cornerRadius: 3,
            draggable: true,
            name: 'shape'
          });
        } else if (activeTool === 'ellipse') {
          shape = new Konva.Ellipse({
            x: drawStart.x + (pt.x - drawStart.x) / 2,
            y: drawStart.y + (pt.y - drawStart.y) / 2,
            radiusX: w / 2,
            radiusY: h / 2,
            fill: fillColor,
            stroke: '#1e2a3a',
            strokeWidth,
            draggable: true,
            name: 'shape'
          });
        } else if (activeTool === 'line') {
          shape = new Konva.Line({
            points: [drawStart.x, drawStart.y, pt.x, pt.y],
            stroke: '#1e2a3a',
            strokeWidth,
            hitStrokeWidth: Math.max(strokeWidth + 14, 18),
            lineCap: 'round',
            draggable: true,
            name: 'shape'
          });
        } else if (activeTool === 'arrow') {
          shape = new Konva.Arrow({
            points: [drawStart.x, drawStart.y, pt.x, pt.y],
            stroke: '#1e2a3a',
            fill: '#1e2a3a',
            strokeWidth,
            hitStrokeWidth: Math.max(strokeWidth + 14, 18),
            pointerLength: 10,
            pointerWidth: 8,
            draggable: true,
            name: 'shape'
          });
        }

        if (shape) addShape(shape);
        ghostShape = null;
      });

      stage.on('click tap', e => {
        if (e.target === stage) deselect();
      });

      // Ghost preview factory
      function buildGhost(tool, pt) {
        const cfg = {
          fill: 'rgba(59,130,246,0.12)',
          stroke: '#3b82f6',
          strokeWidth: 1,
          listening: false
        };
        if (tool === 'rect') return new Konva.Rect({
          ...cfg,
          x: pt.x,
          y: pt.y,
          width: 1,
          height: 1
        });
        if (tool === 'ellipse') return new Konva.Ellipse({
          ...cfg,
          x: pt.x,
          y: pt.y,
          radiusX: 1,
          radiusY: 1
        });
        if (tool === 'line') return new Konva.Line({
          ...cfg,
          fill: null,
          points: [pt.x, pt.y, pt.x, pt.y],
          lineCap: 'round'
        });
        if (tool === 'arrow') return new Konva.Arrow({
          ...cfg,
          fill: cfg.stroke,
          points: [pt.x, pt.y, pt.x, pt.y]
        });
        return null;
      }

      // Presets
      const PRESETS = {
        stage: {
          label: 'Stage',
          fill: '#1e2a3a',
          stroke: '#0f172a',
          w: 200,
          h: 60,
          shape: 'rect'
        },
        table: {
          label: 'Table',
          fill: '#dcfce7',
          stroke: '#16a34a',
          w: 40,
          h: 40,
          shape: 'ellipse'
        },
        booth: {
          label: 'Booth',
          fill: '#fef9c3',
          stroke: '#ca8a04',
          w: 80,
          h: 50,
          shape: 'rect'
        },
        exit: {
          label: 'Exit',
          fill: '#fce7f3',
          stroke: '#db2777',
          w: 72,
          h: 26,
          shape: 'rect'
        },
        restroom: {
          label: 'Restroom',
          fill: '#f0fdf4',
          stroke: '#16a34a',
          w: 80,
          h: 40,
          shape: 'rect'
        },
      };

      function dropPreset(key) {
        const p = PRESETS[key];
        if (!p) return;
        const cx = snap(CANVAS_W / 2 - p.w / 2);
        const cy = snap(CANVAS_H / 2 - p.h / 2);
        const txtFill = p.fill === '#1e2a3a' ? '#ffffff' : '#1e2a3a';

        const group = new Konva.Group({
          x: cx,
          y: cy,
          draggable: true,
          name: 'shape'
        });

        let body;
        if (p.shape === 'rect') {
          body = new Konva.Rect({
            width: p.w,
            height: p.h,
            fill: p.fill,
            stroke: p.stroke,
            strokeWidth: 2,
            cornerRadius: 3
          });
        } else {
          body = new Konva.Ellipse({
            x: p.w / 2,
            y: p.h / 2,
            radiusX: p.w / 2,
            radiusY: p.h / 2,
            fill: p.fill,
            stroke: p.stroke,
            strokeWidth: 2
          });
        }

        const lbl = new Konva.Text({
          x: 3,
          y: 0,
          width: Math.max(12, p.w - 6),
          height: p.h,
          align: 'center',
          verticalAlign: 'middle',
          text: p.label,
          fontSize: 11,
          fontFamily: "'Plus Jakarta Sans', sans-serif",
          fill: txtFill,
          listening: false
        });

        group.add(body);
        group.add(lbl);
        fitGroupText(group, 11);
        addShape(group);
        setStatus(`${p.label} placed on ${floorData[activeFloor]?.name || 'active floor'}. Drag to position it.`);
      }

      function fitGroupText(group, maxFont) {
        if (!group || group.getClassName() !== 'Group') return;
        const innerShape = group.findOne('Rect') || group.findOne('Ellipse');
        const innerText = group.findOne('Text');
        if (!innerShape || !innerText) return;

        const boxW = innerShape.getClassName() === 'Ellipse' ? innerShape.radiusX() * 2 : innerShape.width();
        const boxH = innerShape.getClassName() === 'Ellipse' ? innerShape.radiusY() * 2 : innerShape.height();
        if (!boxW || !boxH) return;

        const padX = Math.min(4, Math.max(2, Math.floor(boxW * 0.06)));
        const availW = Math.max(10, boxW - padX * 2);
        const availH = Math.max(10, boxH - 2);
        const baseFs = maxFont || parseFloat(innerText.getAttr('fpBaseFontSize')) || innerText.fontSize() || 11;
        innerText.setAttr('fpBaseFontSize', baseFs);

        innerText.x(padX);
        innerText.width(availW);
        innerText.align('center');
        innerText.verticalAlign('middle');
        innerText.wrap('word');

        let fs = Math.min(baseFs, Math.max(7.5, availH * 0.65));
        innerText.height('auto');
        while (fs > 7) {
          innerText.fontSize(fs);
          const textH = innerText.getTextHeight ? innerText.height() : innerText.height();
          const lineFits = textH <= availH;
          // Ensure individual longest word doesn't split awkwardly when horizontal space suffices
          const words = (innerText.text() || '').split(/\s+/).filter(Boolean);
          let longestWordW = 0;
          words.forEach(w => {
            if (typeof innerText.measureSize === 'function') {
              const m = innerText.measureSize(w);
              if (m && m.width > longestWordW) longestWordW = m.width;
            }
          });
          if (lineFits && (longestWordW === 0 || longestWordW <= availW)) {
            break;
          }
          fs -= 0.5;
        }
        innerText.fontSize(fs);
        innerText.y(0);
        innerText.height(boxH);
      }

      // Add shape & wire events
      function addShape(node) {
        mainLayer.add(node);
        mainLayer.batchDraw();
        wireShape(node);
        saveHistory();
        saveToHidden();
        renderFloorTabs();
        selectNode(node);
      }

      function wireShape(node) {
        const cls = node.getClassName();
        if (cls === 'Group') {
          fitGroupText(node);
        }
        if (cls === 'Line' || cls === 'Arrow') {
          const sw = node.strokeWidth() || 2;
          node.hitStrokeWidth(Math.max(sw + 14, 18));
        }
        node.on('click tap', e => {
          e.cancelBubble = true;
          selectNode(node);
        });
        node.on('dragend transformend', () => {
          saveHistory();
          saveToHidden();
        });
        node.on('dblclick dbltap', async () => {
          if (node.getClassName() === 'Text') {
            const nv = window.STIModal
              ? await window.STIModal.prompt('Edit label:', node.text(), { title: 'Edit Floor Plan Label', confirmText: 'Save Label' })
              : prompt('Edit label:', node.text());
            if (nv !== null) {
              node.text(nv);
              mainLayer.batchDraw();
              saveHistory();
              saveToHidden();
            }
          } else if (node.getClassName() === 'Group') {
            const innerText = node.findOne('Text');
            if (innerText) {
              const nv = window.STIModal
                ? await window.STIModal.prompt('Edit label:', innerText.text(), { title: 'Edit Floor Plan Label', confirmText: 'Save Label' })
                : prompt('Edit label:', innerText.text());
              if (nv !== null) {
                innerText.text(nv);
                fitGroupText(node);
                mainLayer.batchDraw();
                saveHistory();
                saveToHidden();
              }
            }
          }
        });
      }

      function selectNode(node) {
        selectedNode = node;
        tr.nodes([node]);
        trLayer.batchDraw();
        updateProps(node);
        setStatus(`Shape selected on ${floorData[activeFloor]?.name}. Drag to move, use handles to resize/rotate.`);
      }

      function deselect() {
        selectedNode = null;
        tr.nodes([]);
        trLayer.batchDraw();
        clearProps();
      }

      function deleteSelected() {
        if (!selectedNode) {
          setStatus('Select a shape first, then click Delete.');
          return;
        }
        selectedNode.destroy();
        tr.nodes([]);
        trLayer.batchDraw();
        mainLayer.batchDraw();
        selectedNode = null;
        clearProps();
        saveHistory();
        saveToHidden();
        renderFloorTabs();
        setStatus(`Deleted shape from ${floorData[activeFloor]?.name}.`);
      }

      // Props panel
      function updateProps(node) {
        const cls = node.getClassName();
        const rotEl = document.getElementById('propRot');
        const opacEl = document.getElementById('propOpac');
        const wEl = document.getElementById('propW');
        const hEl = document.getElementById('propH');
        const labelEl = document.getElementById('propLabel');

        if (rotEl) rotEl.value = Math.round(node.rotation() || 0);
        if (opacEl) opacEl.value = node.opacity() || 1;

        if (cls === 'Rect') {
          if (wEl) wEl.value = Math.round(typeof node.width === 'function' ? node.width() : 0);
          if (hEl) hEl.value = Math.round(typeof node.height === 'function' ? node.height() : 0);
        } else if (cls === 'Group') {
          // For groups (like presets), find inner shape width & height if group width/height not explicitly set
          const innerShape = node.findOne('Rect') || node.findOne('Ellipse');
          if (innerShape && innerShape.getClassName() === 'Rect') {
            if (wEl) wEl.value = Math.round(innerShape.width());
            if (hEl) hEl.value = Math.round(innerShape.height());
          } else if (innerShape && innerShape.getClassName() === 'Ellipse') {
            if (wEl) wEl.value = Math.round(innerShape.radiusX() * 2);
            if (hEl) hEl.value = Math.round(innerShape.radiusY() * 2);
          } else {
            if (wEl) wEl.value = Math.round(typeof node.width === 'function' ? node.width() : 0);
            if (hEl) hEl.value = Math.round(typeof node.height === 'function' ? node.height() : 0);
          }
          const innerText = node.findOne('Text');
          if (innerText && labelEl) labelEl.value = innerText.text();
        } else if (cls === 'Ellipse') {
          if (wEl) wEl.value = Math.round((node.radiusX ? node.radiusX() : 0) * 2);
          if (hEl) hEl.value = Math.round((node.radiusY ? node.radiusY() : 0) * 2);
        } else if (cls === 'Line' || cls === 'Arrow') {
          const pts = node.points() || [];
          if (pts.length >= 4) {
            if (wEl) wEl.value = Math.round(Math.abs(pts[2] - pts[0]));
            if (hEl) hEl.value = Math.round(Math.abs(pts[3] - pts[1]));
          }
        }
        if (cls === 'Text' && labelEl) labelEl.value = node.text();
      }

      function clearProps() {
        ['propLabel', 'propW', 'propH', 'propRot', 'propOpac'].forEach(id => {
          const el = document.getElementById(id);
          if (el) el.value = '';
        });
      }

      const pLabel = document.getElementById('propLabel');
      if (pLabel) {
        pLabel.addEventListener('change', e => {
          if (!selectedNode) return;
          if (selectedNode.getClassName() === 'Text') {
            selectedNode.text(e.target.value);
            mainLayer.batchDraw();
            saveHistory();
            saveToHidden();
          } else if (selectedNode.getClassName() === 'Group') {
            const innerText = selectedNode.findOne('Text');
            if (innerText) {
              innerText.text(e.target.value);
              fitGroupText(selectedNode);
              mainLayer.batchDraw();
              saveHistory();
              saveToHidden();
            }
          }
        });
      }

      ['propW', 'propH'].forEach(id => {
        const el = document.getElementById(id);
        if (el) {
          el.addEventListener('change', e => {
            if (!selectedNode) return;
            const v = parseInt(e.target.value);
            if (!v || v < 10) return;
            if (selectedNode.getClassName() === 'Group') {
              const innerShape = selectedNode.findOne('Rect') || selectedNode.findOne('Ellipse');
              if (innerShape) {
                if (id === 'propW') {
                  if (typeof innerShape.width === 'function') innerShape.width(v);
                  if (typeof innerShape.radiusX === 'function') { innerShape.radiusX(v / 2); innerShape.x(v / 2); }
                } else {
                  if (typeof innerShape.height === 'function') innerShape.height(v);
                  if (typeof innerShape.radiusY === 'function') { innerShape.radiusY(v / 2); innerShape.y(v / 2); }
                }
                fitGroupText(selectedNode);
              }
            } else if (id === 'propW') {
              if (typeof selectedNode.width === 'function') selectedNode.width(v);
              if (typeof selectedNode.radiusX === 'function') selectedNode.radiusX(v / 2);
            } else {
              if (typeof selectedNode.height === 'function') selectedNode.height(v);
              if (typeof selectedNode.radiusY === 'function') selectedNode.radiusY(v / 2);
            }
            tr.forceUpdate();
            mainLayer.batchDraw();
            saveHistory();
            saveToHidden();
          });
        }
      });

      const pRot = document.getElementById('propRot');
      if (pRot) {
        pRot.addEventListener('change', e => {
          if (selectedNode) {
            selectedNode.rotation(parseFloat(e.target.value));
            tr.forceUpdate();
            mainLayer.batchDraw();
            saveHistory();
            saveToHidden();
          }
        });
      }

      const pOpac = document.getElementById('propOpac');
      if (pOpac) {
        pOpac.addEventListener('change', e => {
          if (selectedNode) {
            selectedNode.opacity(parseFloat(e.target.value));
            mainLayer.batchDraw();
            saveHistory();
            saveToHidden();
          }
        });
      }

      // Toolbar buttons
      const btnClear = document.getElementById('fpClear');
      if (btnClear) {
        btnClear.addEventListener('click', async () => {
          const curName = floorData[activeFloor]?.name || 'current floor';
          const msg = `Clear the entire layout on ${curName}?`;
          const confirmed = window.STIModal
            ? await window.STIModal.confirm(msg, { title: 'Clear Floor Layout?', confirmText: 'Clear Layout', cancelText: 'Cancel', variant: 'danger' })
            : confirm(msg);
          if (!confirmed) return;
          mainLayer.destroyChildren();
          mainLayer.batchDraw();
          deselect();
          redoStack = [];
          history = [];
          saveHistory();
          saveToHidden();
          renderFloorTabs();
          setStatus(`${curName} cleared. Start drawing on this floor.`);
        });
      }

      const btnUndo = document.getElementById('fpUndo');
      if (btnUndo) btnUndo.addEventListener('click', undo);

      const btnRedo = document.getElementById('fpRedo');
      if (btnRedo) btnRedo.addEventListener('click', redo);

      const btnGrid = document.getElementById('fpGrid');
      if (btnGrid) {
        btnGrid.addEventListener('click', function() {
          gridOn = !gridOn;
          this.textContent = gridOn ? '⊞ Grid: On' : '⊞ Grid: Off';
          drawGrid();
        });
      }

      const btnZoomIn = document.getElementById('fpZoomIn');
      if (btnZoomIn) {
        btnZoomIn.addEventListener('click', () => {
          const currentSc = stage.scaleX();
          const sc = Math.min(currentSc * 1.25, 3.0);
          stage.scale({ x: sc, y: sc });
          stage.batchDraw();
          drawGrid();
          updateZoomLabel();
        });
      }

      const btnZoomOut = document.getElementById('fpZoomOut');
      if (btnZoomOut) {
        btnZoomOut.addEventListener('click', () => {
          const currentSc = stage.scaleX();
          const sc = Math.max(currentSc / 1.25, 0.25);
          stage.scale({ x: sc, y: sc });
          stage.batchDraw();
          drawGrid();
          updateZoomLabel();
        });
      }

      const btnZoomReset = document.getElementById('fpZoomReset');
      if (btnZoomReset) {
        btnZoomReset.addEventListener('click', () => {
          applyFitToScreen(true);
        });
      }

      // Touch Panning & Multi-Touch Gestures
      let touchLastDist = 0;
      let touchLastCenter = null;

      // Allow background drag-panning when in select tool
      stage.draggable(activeTool === 'select');

      stage.on('dragmove', () => {
        drawGrid();
      });

      stage.on('touchmove', e => {
        if (!e.evt || !e.evt.touches || e.evt.touches.length < 2) return;
        const touch1 = e.evt.touches[0];
        const touch2 = e.evt.touches[1];

        if (stage.isDragging()) {
          stage.stopDrag();
        }
        const p1 = { x: touch1.clientX, y: touch1.clientY };
        const p2 = { x: touch2.clientX, y: touch2.clientY };
        const dist = Math.sqrt(Math.pow(p2.x - p1.x, 2) + Math.pow(p2.y - p1.y, 2));
        const center = { x: (p1.x + p2.x) / 2, y: (p1.y + p2.y) / 2 };

        if (!touchLastDist) {
          touchLastDist = dist;
          touchLastCenter = center;
          return;
        }

        const scaleBy = dist / touchLastDist;
        const oldScale = stage.scaleX();
        const newScale = Math.min(Math.max(oldScale * scaleBy, 0.25), 3.0);

        const mousePointTo = {
          x: (center.x - stage.x()) / oldScale,
          y: (center.y - stage.y()) / oldScale
        };

        stage.scale({ x: newScale, y: newScale });

        const dx = center.x - touchLastCenter.x;
        const dy = center.y - touchLastCenter.y;

        const newPos = {
          x: center.x - mousePointTo.x * newScale + dx,
          y: center.y - mousePointTo.y * newScale + dy
        };

        stage.position(newPos);
        stage.batchDraw();
        drawGrid();
        updateZoomLabel();

        touchLastDist = dist;
        touchLastCenter = center;
      });

      stage.on('touchend', () => {
        touchLastDist = 0;
        touchLastCenter = null;
      });

      // Keyboard shortcuts
      document.addEventListener('keydown', e => {
        if (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA') return;
        if ((e.key === 'Delete' || e.key === 'Backspace') && selectedNode) deleteSelected();
        if (e.ctrlKey && e.key === 'z') {
          e.preventDefault();
          undo();
        }
        if (e.ctrlKey && e.key === 'y') {
          e.preventDefault();
          redo();
        }
      });

      // History (per active floor)
      function saveHistory() {
        history.push(mainLayer.toJSON());
        if (history.length > 50) history.shift();
        redoStack = [];
        if (floorData[activeFloor]) {
          floorData[activeFloor].history = [...history];
          floorData[activeFloor].redoStack = [];
        }
      }

      function undo() {
        if (history.length < 2) {
          setStatus('Nothing to undo on this floor.');
          return;
        }
        redoStack.push(history.pop());
        restoreLayer(history[history.length - 1]);
        if (floorData[activeFloor]) {
          floorData[activeFloor].history = [...history];
          floorData[activeFloor].redoStack = [...redoStack];
        }
        renderFloorTabs();
      }

      function redo() {
        if (!redoStack.length) {
          setStatus('Nothing to redo on this floor.');
          return;
        }
        const next = redoStack.pop();
        history.push(next);
        restoreLayer(next);
        if (floorData[activeFloor]) {
          floorData[activeFloor].history = [...history];
          floorData[activeFloor].redoStack = [...redoStack];
        }
        renderFloorTabs();
      }

      function restoreLayer(json) {
        mainLayer.destroyChildren();
        try {
          const parsed = JSON.parse(json);
          (parsed.children || []).forEach(child => {
            try {
              const node = Konva.Node.create(child);
              node.draggable(true);
              node.name('shape');
              mainLayer.add(node);
              wireShape(node);
            } catch (e) {}
          });
        } catch(e) {}
        mainLayer.batchDraw();
        deselect();
        saveToHidden();
      }

      // Multi-Floor State Machine (1 to 3 Floors Max)
      function serializeNode(n) {
        // Use native Konva JSON serialization to preserve all children of Groups (presets) & shapes
        try {
          return JSON.parse(n.toJSON());
        } catch(e) {
          return { type: n.getClassName(), attrs: n.getAttrs() };
        }
      }

      function captureCurrentFloor() {
        if (!floorData[activeFloor]) return;
        floorData[activeFloor].shapes = Array.from(mainLayer.getChildren()).map(serializeNode);
        floorData[activeFloor].history = [...history];
        floorData[activeFloor].redoStack = [...redoStack];
        floorData[activeFloor].image = captureFloorImage(activeFloor);
      }

      function switchFloor(newFloorKey) {
        if (!newFloorKey) return;
        if (newFloorKey === activeFloor && floorData[newFloorKey]) return;

        // Auto-initialize floorData entry if it does not exist yet
        if (!floorData[newFloorKey]) {
          const def = ALLOWED_FLOORS.find(af => af.key === newFloorKey);
          floorData[newFloorKey] = {
            name: def ? def.label : newFloorKey,
            shapes: [],
            history: [],
            redoStack: [],
            image: ''
          };
        }

        // 1. Capture current floor state
        captureCurrentFloor();

        // 2. Switch active floor key
        activeFloor = newFloorKey;

        // 3. Clear stage selection and main layer
        deselect();
        mainLayer.destroyChildren();
        if (ghostLayer) ghostLayer.destroyChildren();

        // 4. Restore shapes for new active floor
        const target = floorData[activeFloor];
        const shapesToRestore = (target && target.shapes) ? Array.from(target.shapes) : [];
        shapesToRestore.forEach(shapeData => {
          try {
            const node = Konva.Node.create(shapeData);
            node.draggable(true);
            node.name('shape');
            mainLayer.add(node);
            wireShape(node);
          } catch(err) {
            console.warn('Error restoring shape on floor', activeFloor, err);
          }
        });
        mainLayer.batchDraw();
        trLayer.batchDraw();
        if (ghostLayer) ghostLayer.batchDraw();
        applyFitToScreen(true);

        // 5. Restore history & redoStack
        history = (target && target.history && target.history.length > 0) ? [...target.history] : [mainLayer.toJSON()];
        redoStack = (target && target.redoStack) ? [...target.redoStack] : [];

        // 6. Update Floor Tabs UI
        renderFloorTabs();

        // 7. Update status & hidden inputs
        setStatus(`Switched to ${target.name}. All tools now operate on this floor.`);
        saveToHidden();
      }

      let lastAddFloorTime = 0;
      function addFloor(targetKey) {
        const now = Date.now();
        if (now - lastAddFloorTime < 300) return;
        lastAddFloorTime = now;

        let nextFloorDef = null;
        if (targetKey && typeof targetKey === 'string') {
          nextFloorDef = ALLOWED_FLOORS.find(af => af.key === targetKey);
        }
        if (!nextFloorDef) {
          nextFloorDef = ALLOWED_FLOORS.find(af => !floorData[af.key]);
        }
        if (!nextFloorDef) {
          setStatus('Maximum 3 floors reached (Ground Floor, 2nd Floor, 3rd Floor).');
          return;
        }

        // Capture current floor before switching
        captureCurrentFloor();

        // Initialize new floor if not already created
        if (!floorData[nextFloorDef.key]) {
          floorData[nextFloorDef.key] = {
            name: nextFloorDef.label,
            shapes: [],
            history: [],
            redoStack: [],
            image: ''
          };
        }

        // Switch to newly added floor
        switchFloor(nextFloorDef.key);
        setStatus(`Added ${nextFloorDef.label}. You can now draw its independent layout.`);
      }

      async function removeFloor(floorKey) {
        if (floorKey === 'ground') {
          alert('Ground Floor is the primary floor and cannot be removed.');
          return;
        }
        if (!floorData[floorKey]) return;

        const floorObj = floorData[floorKey];
        const shapesCount = (floorKey === activeFloor)
          ? mainLayer.getChildren().length
          : (floorObj.shapes ? floorObj.shapes.length : 0);

        if (shapesCount > 0) {
          const msg = `Are you sure you want to remove ${floorObj.name}? Any layout drawn on this floor will be deleted.`;
          const confirmed = window.STIModal
            ? await window.STIModal.confirm(msg, { title: 'Remove Floor?', confirmText: 'Remove Floor', cancelText: 'Cancel', variant: 'danger' })
            : confirm(msg);
          if (!confirmed) {
            return;
          }
        }

        // If the active floor is being removed, fallback to ground
        if (floorKey === activeFloor) {
          deselect();
          mainLayer.destroyChildren();
          activeFloor = 'ground';

          const groundFloor = floorData['ground'];
          const gShapes = (groundFloor && groundFloor.shapes) ? Array.from(groundFloor.shapes) : [];
          gShapes.forEach(shapeData => {
            try {
              const node = Konva.Node.create(shapeData);
              node.draggable(true);
              node.name('shape');
              mainLayer.add(node);
              wireShape(node);
            } catch(err) {}
          });
          mainLayer.batchDraw();
          trLayer.batchDraw();

          history = (groundFloor.history && groundFloor.history.length > 0) ? [...groundFloor.history] : [mainLayer.toJSON()];
          redoStack = groundFloor.redoStack ? [...groundFloor.redoStack] : [];
        }

        delete floorData[floorKey];
        renderFloorTabs();
        setStatus(`Removed ${floorObj.name}. Switched to Ground Floor.`);
        saveToHidden();
      }

      let hasScannedInitialTabs = false;
      function syncPreExistingDomTabs(tabsContainer) {
        if (hasScannedInitialTabs || !tabsContainer) return;
        hasScannedInitialTabs = true;
        const preExistingTabs = tabsContainer.querySelectorAll('.fp-floor-tab');
        preExistingTabs.forEach(t => {
          const k = t.dataset.floor;
          if (k && !floorData[k]) {
            const def = ALLOWED_FLOORS.find(af => af.key === k);
            floorData[k] = {
              name: def ? def.label : t.innerText.trim(),
              shapes: [],
              history: [],
              redoStack: [],
              image: ''
            };
          }
        });
      }

      function renderFloorTabs() {
        const tabsContainer = document.getElementById('fpFloorTabs');
        const addBtn = document.getElementById('fpAddFloorBtn');
        const maxBadge = document.getElementById('fpFloorMaxBadge');
        if (!tabsContainer) return;

        // Sync any initial static DOM tabs into floorData only once on initial boot
        syncPreExistingDomTabs(tabsContainer);

        // Set up event delegation once on container
        if (!tabsContainer._hasFloorDelegation) {
          tabsContainer._hasFloorDelegation = true;
          tabsContainer.addEventListener('click', (e) => {
            const removeBtn = e.target.closest('.fp-floor-remove, [data-remove]');
            if (removeBtn) {
              e.stopPropagation();
              const key = removeBtn.dataset.remove || removeBtn.closest('[data-floor]')?.dataset.floor;
              if (key) removeFloor(key);
              return;
            }
            const tabBtn = e.target.closest('.fp-floor-tab');
            if (tabBtn && tabBtn.dataset.floor) {
              switchFloor(tabBtn.dataset.floor);
            }
          });
        }

        tabsContainer.innerHTML = '';

        const activeKeys = ALLOWED_FLOORS.filter(af => !!floorData[af.key]);
        activeKeys.forEach(floorDef => {
          const key = floorDef.key;
          const isCur = (key === activeFloor);
          const count = (key === activeFloor)
            ? mainLayer.getChildren().length
            : (floorData[key].shapes ? floorData[key].shapes.length : 0);

          const btn = document.createElement('button');
          btn.type = 'button';
          btn.className = `fp-floor-tab ${isCur ? 'active' : ''}`;
          btn.dataset.floor = key;
          btn.title = `Switch to ${floorDef.label}`;

          let html = `<span class="fp-floor-icon">${floorDef.icon || '🏢'}</span> <span class="fp-floor-label">${floorDef.label}</span>`;
          if (count > 0) {
            html += ` <span class="fp-floor-count" title="${count} items on this floor">${count}</span>`;
          }
          if (key !== 'ground') {
            html += ` <span class="fp-floor-remove" title="Remove ${floorDef.label}" data-remove="${key}">&times;</span>`;
          }
          btn.innerHTML = html;

          tabsContainer.appendChild(btn);
        });

        // Ensure addBtn listener is wired
        if (addBtn && !addBtn._hasAddListener) {
          addBtn._hasAddListener = true;
          addBtn.addEventListener('click', () => addFloor());
        }

        // Strict 3-floor ceiling:
        // Hide / disable "+ Add Floor" once 3 floors exist
        const countFloors = activeKeys.length;
        if (countFloors >= MAX_FLOORS) {
          if (addBtn) {
            addBtn.style.display = 'none';
            addBtn.disabled = true;
          }
          if (maxBadge) {
            maxBadge.textContent = 'Max 3 Floors';
            maxBadge.style.display = 'flex';
          }
        } else {
          if (addBtn) {
            addBtn.style.display = 'flex';
            addBtn.disabled = false;
            const nextDef = ALLOWED_FLOORS.find(af => !floorData[af.key]);
            addBtn.innerHTML = `＋ Add ${nextDef ? nextDef.label : 'Floor'}`;
          }
          if (maxBadge) {
            maxBadge.style.display = 'none';
          }
        }
      }

      function getExportDimensionsForShapes(shapes) {
        let maxX = BASE_CANVAS_W;
        let maxY = BASE_CANVAS_H;
        (shapes || []).forEach(s => {
          try {
            const attrs = s && s.attrs ? s.attrs : {};
            const gx = parseFloat(attrs.x || 0);
            const gy = parseFloat(attrs.y || 0);
            let sw = parseFloat(attrs.width || 0);
            let sh = parseFloat(attrs.height || 0);
            if ((!sw || !sh) && Array.isArray(s.children)) {
              s.children.forEach(ch => {
                const ca = ch && ch.attrs ? ch.attrs : {};
                if (ca.width) sw = Math.max(sw, parseFloat(ca.width));
                if (ca.height) sh = Math.max(sh, parseFloat(ca.height));
                if (ca.radiusX) sw = Math.max(sw, parseFloat(ca.radiusX) * 2);
                if (ca.radiusY) sh = Math.max(sh, parseFloat(ca.radiusY) * 2);
              });
            }
            if (Array.isArray(attrs.points)) {
              for (let i = 0; i < attrs.points.length; i += 2) {
                maxX = Math.max(maxX, gx + parseFloat(attrs.points[i] || 0) + 24);
                maxY = Math.max(maxY, gy + parseFloat(attrs.points[i + 1] || 0) + 24);
              }
            }
            maxX = Math.max(maxX, gx + sw + 24);
            maxY = Math.max(maxY, gy + sh + 24);
          } catch (e) {}
        });
        return {
          w: Math.max(CANVAS_W, BASE_CANVAS_W, Math.ceil(maxX)),
          h: Math.max(CANVAS_H, BASE_CANVAS_H, Math.ceil(maxY))
        };
      }

      // Floor Snapshot & Rendering Utilities
      function captureFloorImage(floorKey) {
        const shapes = (floorKey === activeFloor)
          ? mainLayer.getChildren().map(serializeNode)
          : (floorData[floorKey]?.shapes || []);
        if (!shapes || shapes.length === 0) {
          return '';
        }
        // Always render via white-backed offscreen stage so hidden/collapsed Step 4 panels never export blank
        return renderShapesToDataUrl(shapes);
      }

      function renderShapesToDataUrl(shapes) {
        const exp = getExportDimensionsForShapes(shapes);
        if (!shapes || shapes.length === 0) {
          return '';
        }
        const offContainer = document.createElement('div');
        const offStage = new Konva.Stage({
          container: offContainer,
          width: exp.w,
          height: exp.h
        });
        const bgLayer = new Konva.Layer();
        bgLayer.add(new Konva.Rect({ x: 0, y: 0, width: exp.w, height: exp.h, fill: '#ffffff' }));
        offStage.add(bgLayer);
        const sLayer = new Konva.Layer();
        offStage.add(sLayer);
        shapes.forEach(s => {
          try {
            sLayer.add(Konva.Node.create(s));
          } catch(e) {}
        });
        offStage.draw();
        let url = '';
        try {
          url = offStage.toDataURL({ pixelRatio: 1 });
        } catch(e) {}
        offStage.destroy();
        return url;
      }

      function getFloorCanvasSync(floorKey, targetW, targetH) {
        const expW = targetW || CANVAS_W;
        const expH = targetH || CANVAS_H;
        const shapes = (floorKey === activeFloor)
          ? mainLayer.getChildren().map(serializeNode)
          : (floorData[floorKey]?.shapes || []);

        const offContainer = document.createElement('div');
        const offStage = new Konva.Stage({
          container: offContainer,
          width: expW,
          height: expH
        });
        const bgLayer = new Konva.Layer();
        bgLayer.add(new Konva.Rect({ x: 0, y: 0, width: expW, height: expH, fill: '#ffffff' }));
        offStage.add(bgLayer);
        const sLayer = new Konva.Layer();
        offStage.add(sLayer);
        shapes.forEach(s => {
          try {
            sLayer.add(Konva.Node.create(s));
          } catch(e) {}
        });
        offStage.draw();
        let c = null;
        try {
          c = offStage.toCanvas({ pixelRatio: 1 });
        } catch(e) {}
        offStage.destroy();
        return c;
      }

      function syncFloorPreviewUi(src, visible) {
        document.querySelectorAll('.fp-exported-preview-details, .fp-readonly-preview-wrap').forEach(wrap => {
          wrap.style.display = visible ? '' : 'none';
        });
        if (visible && src) {
          document.querySelectorAll('.floorplan-preview-img').forEach(img => {
            img.src = src;
          });
        }
      }

      // Serialize to hidden inputs
      function saveToHidden(notifySync = true) {
        // Capture active floor latest state
        if (floorData[activeFloor]) {
          floorData[activeFloor].shapes = mainLayer.getChildren().map(serializeNode);
        }

        // Build clean floors structure
        const floorsPayload = {};
        let totalShapesAcrossFloors = 0;
        const allShapes = [];

        Object.keys(floorData).forEach(key => {
          const f = floorData[key];
          const shapes = f.shapes || [];
          if (shapes.length > 0) {
            totalShapesAcrossFloors += shapes.length;
            allShapes.push(...shapes);
          }
          floorsPayload[key] = {
            name: f.name,
            shapes: shapes,
            image: f.image || ''
          };
        });

        const imgInput = document.getElementById('fp-canvas-image');
        if (totalShapesAcrossFloors > 0) {
          if (floorData[activeFloor]) {
            floorData[activeFloor].image = captureFloorImage(activeFloor);
            if (floorsPayload[activeFloor]) {
              floorsPayload[activeFloor].image = floorData[activeFloor].image;
            }
          }
          updateCompositeImage();
          if (imgInput && imgInput.value) {
            syncFloorPreviewUi(imgInput.value, true);
          }
        } else {
          if (floorData[activeFloor]) floorData[activeFloor].image = '';
          if (imgInput) imgInput.value = '';
        }

        const activeShapes = floorData[activeFloor]?.shapes || [];
        const payload = {
          version: 2,
          activeFloor: activeFloor,
          floors: floorsPayload,
          shapes: activeShapes.length > 0 ? activeShapes : allShapes // Backwards compatibility for legacy readers
        };

        const dataInput = document.getElementById('fp-canvas-data');
        if (dataInput) {
          dataInput.value = JSON.stringify(payload);
          if (notifySync && !isApplyingRemoteFloorPlan) {
            dataInput.dispatchEvent(new Event('input', { bubbles: true }));
          }
        }

        // Remove invalid outline when user places a shape on any floor
        const invalidWrap = document.getElementById('fp-canvas-invalid-wrap');
        if (invalidWrap && totalShapesAcrossFloors > 0) {
          invalidWrap.classList.remove('fp-canvas-invalid');
        }
      }

      function applyFloorJsonState(rawJson, previewUrl = '') {
        if (!rawJson) return false;
        isApplyingRemoteFloorPlan = true;
        try {
          let parsed = rawJson;
          if (typeof parsed === 'string') {
            try { parsed = JSON.parse(parsed); } catch (e) {}
          }
          if (typeof parsed === 'string') {
            try { parsed = JSON.parse(parsed); } catch (e) {}
          }
          if (!parsed || typeof parsed !== 'object') return false;

          // Replace floorData entries safely
          Object.keys(floorData).forEach(k => delete floorData[k]);
          if (parsed.floors && typeof parsed.floors === 'object') {
            Object.keys(parsed.floors).forEach(k => {
              const def = ALLOWED_FLOORS.find(af => af.key === k);
              if (def) {
                const f = parsed.floors[k];
                floorData[k] = {
                  name: f.name || def.label,
                  shapes: f.shapes || [],
                  history: [],
                  redoStack: [],
                  image: f.image || ''
                };
              }
            });
            activeFloor = (parsed.activeFloor && floorData[parsed.activeFloor])
              ? parsed.activeFloor
              : (Object.keys(floorData)[0] || 'ground');
          } else if (parsed.shapes && Array.isArray(parsed.shapes)) {
            floorData['ground'] = {
              name: 'Ground Floor',
              shapes: parsed.shapes,
              history: [],
              redoStack: [],
              image: ''
            };
            activeFloor = 'ground';
          } else if (Array.isArray(parsed)) {
            floorData['ground'] = {
              name: 'Ground Floor',
              shapes: parsed,
              history: [],
              redoStack: [],
              image: ''
            };
            activeFloor = 'ground';
          }

          if (!floorData['ground']) {
            floorData['ground'] = { name: 'Ground Floor', shapes: [], history: [], redoStack: [], image: '' };
          }
          if (!floorData[activeFloor]) {
            activeFloor = 'ground';
          }

          // Rebuild Konva layer cleanly
          tr.nodes([]);
          trLayer.batchDraw();
          mainLayer.destroyChildren();
          const curShapes = floorData[activeFloor]?.shapes || [];
          curShapes.forEach(shapeData => {
            try {
              const node = Konva.Node.create(shapeData);
              node.draggable(true);
              node.name('shape');
              mainLayer.add(node);
              wireShape(node);
            } catch (e) {}
          });
          mainLayer.batchDraw();
          renderFloorTabs();
          applyFitToScreen(true);

          const dataInput = document.getElementById('fp-canvas-data');
          if (dataInput) {
            dataInput.value = (typeof rawJson === 'string') ? rawJson : JSON.stringify(parsed);
          }
          // Generate fresh white-backed PNG preview on this collaborator client too
          const imgInput = document.getElementById('fp-canvas-image');
          const hasAnyShapes = Object.values(floorData).some(f => Array.isArray(f.shapes) && f.shapes.length > 0);
          if (hasAnyShapes) {
            updateCompositeImage();
            const resolvedSrc = previewUrl || (imgInput && imgInput.value ? imgInput.value : '');
            if (resolvedSrc) {
              syncFloorPreviewUi(resolvedSrc, true);
            }
          }
          setStatus(`Synced updated floor plan on ${floorData[activeFloor]?.name || 'Ground Floor'}.`);
          return true;
        } catch (err) {
          console.error('Failed to apply remote floor plan JSON', err);
          return false;
        } finally {
          isApplyingRemoteFloorPlan = false;
        }
      }

      function updateCompositeImage() {
        const floorKeys = ALLOWED_FLOORS.map(af => af.key).filter(k => !!floorData[k]);
        const imgInput = document.getElementById('fp-canvas-image');
        if (!imgInput || floorKeys.length === 0) return;

        // If only 1 floor (1-3 floors mode), preserve single floor image behavior directly
        if (floorKeys.length === 1) {
          const singleDataUrl = captureFloorImage(floorKeys[0]);
          if (singleDataUrl) {
            imgInput.value = singleDataUrl;
            if (floorData[floorKeys[0]]) {
              floorData[floorKeys[0]].image = singleDataUrl;
            }
          }
          return;
        }

        // Multi-floor composite canvas: renders each floor (2 or 3) with header banner synchronously
        let maxExpW = Math.max(CANVAS_W, BASE_CANVAS_W);
        let maxExpH = Math.max(CANVAS_H, BASE_CANVAS_H);
        floorKeys.forEach(k => {
          const sh = (k === activeFloor)
            ? mainLayer.getChildren().map(serializeNode)
            : (floorData[k]?.shapes || []);
          const exp = getExportDimensionsForShapes(sh);
          maxExpW = Math.max(maxExpW, exp.w);
          maxExpH = Math.max(maxExpH, exp.h);
        });
        const bannerH = 40;
        const floorH = maxExpH;
        const totalW = maxExpW;
        const totalH = floorKeys.length * (bannerH + floorH);

        const offscreen = document.createElement('canvas');
        offscreen.width = totalW;
        offscreen.height = totalH;
        const ctx = offscreen.getContext('2d');

        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, totalW, totalH);

        floorKeys.forEach((key, idx) => {
          const f = floorData[key];
          const yOffset = idx * (bannerH + floorH);

          // Draw floor header banner
          ctx.fillStyle = '#1e2a3a';
          ctx.fillRect(0, yOffset, totalW, bannerH);
          ctx.fillStyle = '#ffffff';
          ctx.font = 'bold 15px "Plus Jakarta Sans", sans-serif';
          ctx.textBaseline = 'middle';
          ctx.fillText(`🏢 ${f.name.toUpperCase()} LAYOUT`, 16, yOffset + bannerH / 2);

          // Render floor canvas synchronously
          const floorCanvas = getFloorCanvasSync(key, totalW, floorH);
          if (floorCanvas) {
            ctx.drawImage(floorCanvas, 0, yOffset + bannerH, totalW, floorH);
            ctx.strokeStyle = '#cbd5e1';
            ctx.lineWidth = 1;
            ctx.strokeRect(0, yOffset + bannerH, totalW, floorH);
          }
        });

        try {
          const compositeDataUrl = offscreen.toDataURL('image/png');
          imgInput.value = compositeDataUrl;
        } catch(e) {
          console.error('Failed to generate composite floor plan image', e);
        }
      }

      // Status
      function setStatus(msg) {
        const el = document.getElementById('fpStatus');
        if (el) el.textContent = msg;
      }

      // Bootloader
      if (window.FP_INITIAL_JSON) {
        try {
          let parsed = window.FP_INITIAL_JSON;
          if (typeof parsed === 'string') {
            try { parsed = JSON.parse(parsed); } catch(e) {}
          }
          if (typeof parsed === 'string') {
            try { parsed = JSON.parse(parsed); } catch(e) {}
          }

          if (parsed && typeof parsed === 'object') {
            if (parsed.floors && typeof parsed.floors === 'object') {
              // Version 2 Multi-floor format (1 to 3 floors)
              Object.keys(parsed.floors).forEach(k => {
                const def = ALLOWED_FLOORS.find(af => af.key === k);
                if (def) {
                  const f = parsed.floors[k];
                  floorData[k] = {
                    name: f.name || def.label,
                    shapes: f.shapes || [],
                    history: [],
                    redoStack: [],
                    image: f.image || ''
                  };
                }
              });
              if (parsed.activeFloor && floorData[parsed.activeFloor]) {
                activeFloor = parsed.activeFloor;
              } else {
                activeFloor = Object.keys(floorData)[0] || 'ground';
              }
            } else if (parsed.shapes && Array.isArray(parsed.shapes)) {
              // Legacy format v1 (single floor)
              floorData['ground'] = {
                name: 'Ground Floor',
                shapes: parsed.shapes,
                history: [],
                redoStack: [],
                image: ''
              };
              activeFloor = 'ground';
            } else if (Array.isArray(parsed)) {
              // Legacy raw array of shapes
              floorData['ground'] = {
                name: 'Ground Floor',
                shapes: parsed,
                history: [],
                redoStack: [],
                image: ''
              };
              activeFloor = 'ground';
            }
          }
        } catch(e) {
          console.error("Failed to load initial floor plan JSON", e);
        }
      }

      // Ensure ground floor is always initialized
      if (!floorData['ground']) {
        floorData['ground'] = {
          name: 'Ground Floor',
          shapes: [],
          history: [],
          redoStack: [],
          image: ''
        };
      }
      if (!floorData[activeFloor]) {
        activeFloor = 'ground';
      }

      // Render initial active floor shapes
      const initialFloor = floorData[activeFloor];
      (initialFloor.shapes || []).forEach(shapeData => {
        try {
          const node = Konva.Node.create(shapeData);
          node.draggable(true);
          node.name('shape');
          mainLayer.add(node);
          wireShape(node);
        } catch(e) {}
      });
      mainLayer.batchDraw();

      history = [mainLayer.toJSON()];
      initialFloor.history = [...history];

      // STI College Marikina Pre-configured Room Layout Templates
      const STI_MARIKINA_TEMPLATES = {
        classroom: {
          name: 'Standard Classroom (Room 201/203)',
          items: [
            { x: 30, y: 20, w: 660, h: 440, label: 'Room 201/203 Classroom Perimeter', fill: '#f8fafc', stroke: '#475569', strokeWidth: 2, cornerRadius: 4, textColor: '#64748b', fontSize: 10 },
            { x: 220, y: 35, w: 280, h: 22, label: 'Whiteboard / Projection Screen', fill: '#ffffff', stroke: '#0284c7', strokeWidth: 2, fontSize: 10 },
            { x: 90, y: 65, w: 120, h: 45, label: 'Teacher Desk / Podium', fill: '#fef9c3', stroke: '#ca8a04', strokeWidth: 2 },
            { x: 568, y: 38, w: 110, h: 24, label: 'Entrance Door', fill: '#fce7f3', stroke: '#db2777', strokeWidth: 2, fontSize: 10 },
            { x: 80, y: 140, w: 140, h: 40, label: 'Student Desks (Row 1)', fill: '#dbeafe', stroke: '#2563eb' },
            { x: 80, y: 210, w: 140, h: 40, label: 'Student Desks (Row 2)', fill: '#dbeafe', stroke: '#2563eb' },
            { x: 80, y: 280, w: 140, h: 40, label: 'Student Desks (Row 3)', fill: '#dbeafe', stroke: '#2563eb' },
            { x: 80, y: 350, w: 140, h: 40, label: 'Student Desks (Row 4)', fill: '#dbeafe', stroke: '#2563eb' },
            { x: 260, y: 140, w: 140, h: 40, label: 'Student Desks (Row 1)', fill: '#dbeafe', stroke: '#2563eb' },
            { x: 260, y: 210, w: 140, h: 40, label: 'Student Desks (Row 2)', fill: '#dbeafe', stroke: '#2563eb' },
            { x: 260, y: 280, w: 140, h: 40, label: 'Student Desks (Row 3)', fill: '#dbeafe', stroke: '#2563eb' },
            { x: 260, y: 350, w: 140, h: 40, label: 'Student Desks (Row 4)', fill: '#dbeafe', stroke: '#2563eb' },
            { x: 440, y: 140, w: 140, h: 40, label: 'Student Desks (Row 1)', fill: '#dbeafe', stroke: '#2563eb' },
            { x: 440, y: 210, w: 140, h: 40, label: 'Student Desks (Row 2)', fill: '#dbeafe', stroke: '#2563eb' },
            { x: 440, y: 280, w: 140, h: 40, label: 'Student Desks (Row 3)', fill: '#dbeafe', stroke: '#2563eb' },
            { x: 440, y: 350, w: 140, h: 40, label: 'Student Desks (Row 4)', fill: '#dbeafe', stroke: '#2563eb' },
            { x: 564, y: 405, w: 114, h: 24, label: 'Emergency Exit', fill: '#fce7f3', stroke: '#db2777', strokeWidth: 2, fontSize: 10 },
            { x: 604, y: 210, w: 72, h: 60, label: 'Storage Cabinet', fill: '#f1f5f9', stroke: '#64748b', fontSize: 9 }
          ]
        },
        computer_lab: {
          name: 'Computer Laboratory (ComLab 1/2)',
          items: [
            { x: 30, y: 20, w: 660, h: 440, label: 'STI ComLab Room Boundary', fill: '#f8fafc', stroke: '#475569', strokeWidth: 2, cornerRadius: 4, textColor: '#64748b', fontSize: 10 },
            { x: 50, y: 40, w: 74, h: 50, label: 'Server Rack', fill: '#1e293b', stroke: '#0f172a', strokeWidth: 2 },
            { x: 145, y: 45, w: 170, h: 45, label: 'Instructor Master PC', fill: '#fef9c3', stroke: '#ca8a04', strokeWidth: 2 },
            { x: 335, y: 38, w: 220, h: 22, label: 'Smart TV / Projection Display', fill: '#ffffff', stroke: '#0284c7', strokeWidth: 2, fontSize: 10 },
            { x: 572, y: 38, w: 106, h: 24, label: 'Lab Entrance', fill: '#fce7f3', stroke: '#db2777', strokeWidth: 2, fontSize: 10 },
            { x: 70, y: 130, w: 520, h: 44, label: 'PC Stations Row 1 (Workstations 1–10)', fill: '#e0f2fe', stroke: '#0284c7' },
            { x: 70, y: 200, w: 520, h: 44, label: 'PC Stations Row 2 (Workstations 11–20)', fill: '#e0f2fe', stroke: '#0284c7' },
            { x: 70, y: 270, w: 520, h: 44, label: 'PC Stations Row 3 (Workstations 21–30)', fill: '#e0f2fe', stroke: '#0284c7' },
            { x: 70, y: 340, w: 520, h: 44, label: 'PC Stations Row 4 (Workstations 31–40)', fill: '#e0f2fe', stroke: '#0284c7' },
            { x: 50, y: 405, w: 105, h: 40, label: 'Network Printer Station', fill: '#f1f5f9', stroke: '#64748b', fontSize: 9 },
            { x: 564, y: 405, w: 114, h: 24, label: 'Emergency Exit', fill: '#fce7f3', stroke: '#db2777', strokeWidth: 2, fontSize: 10 }
          ]
        },
        avr: {
          name: 'AVR / Function Room',
          items: [
            { x: 30, y: 20, w: 660, h: 440, label: 'STI AVR / Audio-Visual Room', fill: '#f8fafc', stroke: '#475569', strokeWidth: 2, cornerRadius: 4, textColor: '#64748b', fontSize: 10 },
            { x: 150, y: 38, w: 420, h: 65, label: 'Main Elevated Stage', fill: '#1e2a3a', stroke: '#0f172a', strokeWidth: 2 },
            { x: 170, y: 48, w: 64, h: 42, label: 'Podium', fill: '#ca8a04', stroke: '#854d0e', strokeWidth: 2 },
            { x: 290, y: 24, w: 200, h: 20, label: 'AV Projection Screen', fill: '#ffffff', stroke: '#0284c7', strokeWidth: 2, fontSize: 9 },
            { x: 50, y: 38, w: 84, h: 65, label: 'Backstage', fill: '#f1f5f9', stroke: '#64748b' },
            { x: 90, y: 130, w: 510, h: 36, label: 'VIP / Faculty Seating (Row A)', fill: '#fef9c3', stroke: '#ca8a04' },
            { x: 90, y: 180, w: 510, h: 36, label: 'Audience Seating (Row B)', fill: '#dbeafe', stroke: '#2563eb' },
            { x: 90, y: 230, w: 510, h: 36, label: 'Audience Seating (Row C)', fill: '#dbeafe', stroke: '#2563eb' },
            { x: 90, y: 280, w: 510, h: 36, label: 'Audience Seating (Row D)', fill: '#dbeafe', stroke: '#2563eb' },
            { x: 90, y: 330, w: 510, h: 36, label: 'Audience Seating (Row E)', fill: '#dbeafe', stroke: '#2563eb' },
            { x: 460, y: 385, w: 170, h: 55, label: 'AV Sound & Lighting Booth', fill: '#1e293b', stroke: '#0f172a' },
            { x: 48, y: 398, w: 112, h: 24, label: 'Main Entrance', fill: '#fce7f3', stroke: '#db2777', strokeWidth: 2, fontSize: 10 },
            { x: 616, y: 185, w: 58, h: 24, label: 'Exit', fill: '#fce7f3', stroke: '#db2777', strokeWidth: 2, fontSize: 10 }
          ]
        },
        lobby_court: {
          name: 'Open Lobby / Multipurpose Court',
          items: [
            { x: 30, y: 20, w: 660, h: 440, label: 'STI Marikina Multipurpose Ground Lobby / Court', fill: '#f8fafc', stroke: '#475569', strokeWidth: 2, cornerRadius: 6, textColor: '#64748b', fontSize: 10 },
            { x: 190, y: 35, w: 340, h: 65, label: 'Event Stage & Photo Backdrop', fill: '#1e2a3a', stroke: '#0f172a', strokeWidth: 2 },
            { x: 50, y: 350, w: 105, h: 50, label: 'Registration Booth 1', fill: '#fef9c3', stroke: '#ca8a04', strokeWidth: 2 },
            { x: 168, y: 350, w: 105, h: 50, label: 'Registration Booth 2', fill: '#fef9c3', stroke: '#ca8a04', strokeWidth: 2 },
            { x: 100, y: 420, w: 132, h: 24, label: 'Main Entrance Gate', fill: '#fce7f3', stroke: '#db2777', strokeWidth: 2, fontSize: 10 },
            { x: 80, y: 130, w: 60, h: 60, label: 'Table 1', fill: '#dcfce7', stroke: '#16a34a', shapeType: 'ellipse' },
            { x: 160, y: 130, w: 60, h: 60, label: 'Table 2', fill: '#dcfce7', stroke: '#16a34a', shapeType: 'ellipse' },
            { x: 80, y: 220, w: 60, h: 60, label: 'Table 3', fill: '#dcfce7', stroke: '#16a34a', shapeType: 'ellipse' },
            { x: 160, y: 220, w: 60, h: 60, label: 'Table 4', fill: '#dcfce7', stroke: '#16a34a', shapeType: 'ellipse' },
            { x: 260, y: 125, w: 205, h: 185, label: 'Open Activity / Presentation Area', fill: '#eff6ff', stroke: '#3b82f6', cornerRadius: 4 },
            { x: 492, y: 125, w: 112, h: 55, label: 'Org Display Booth A', fill: '#fef9c3', stroke: '#ca8a04', strokeWidth: 2 },
            { x: 492, y: 205, w: 112, h: 55, label: 'Org Display Booth B', fill: '#fef9c3', stroke: '#ca8a04', strokeWidth: 2 },
            { x: 492, y: 340, w: 126, h: 50, label: 'First Aid / Marshals Station', fill: '#f0fdf4', stroke: '#16a34a', strokeWidth: 2 },
            { x: 616, y: 55, w: 58, h: 24, label: 'Exit 1', fill: '#fce7f3', stroke: '#db2777', strokeWidth: 2, fontSize: 10 },
            { x: 616, y: 350, w: 58, h: 24, label: 'Exit 2', fill: '#fce7f3', stroke: '#db2777', strokeWidth: 2, fontSize: 10 }
          ]
        }
      };

      function buildTemplateNode(item) {
        if (item.type === 'arrow') {
          return new Konva.Arrow({
            points: item.points,
            stroke: item.stroke || '#0284c7',
            fill: item.fill || '#0284c7',
            strokeWidth: item.strokeWidth || 2,
            pointerLength: item.pointerLength || 8,
            pointerWidth: item.pointerWidth || 6,
            draggable: true,
            name: 'shape'
          });
        }

        const group = new Konva.Group({
          x: item.x,
          y: item.y,
          draggable: true,
          name: 'shape'
        });

        let body;
        if (item.shapeType === 'ellipse') {
          body = new Konva.Ellipse({
            x: item.w / 2,
            y: item.h / 2,
            radiusX: item.w / 2,
            radiusY: item.h / 2,
            fill: item.fill || '#dbeafe',
            stroke: item.stroke || '#1e2a3a',
            strokeWidth: item.strokeWidth || 2
          });
        } else {
          body = new Konva.Rect({
            width: item.w,
            height: item.h,
            fill: item.fill || '#dbeafe',
            stroke: item.stroke || '#1e2a3a',
            strokeWidth: item.strokeWidth || 2,
            cornerRadius: item.cornerRadius !== undefined ? item.cornerRadius : 3
          });
        }

        const isDark = (item.fill === '#1e2a3a' || item.fill === '#0f172a' || item.fill === '#1e293b' || item.fill === '#0369a1');
        const txtColor = isDark ? '#ffffff' : (item.textColor || '#0f172a');

        const textNode = new Konva.Text({
          x: 3,
          y: 0,
          width: Math.max(12, item.w - 6),
          height: item.h,
          align: 'center',
          verticalAlign: 'middle',
          text: item.label || '',
          fontSize: item.fontSize || 11,
          fontFamily: "'Plus Jakarta Sans', sans-serif",
          fill: txtColor,
          listening: false
        });

        group.add(body);
        group.add(textNode);
        fitGroupText(group, item.fontSize || 11);
        return group;
      }

      async function loadStiTemplate(templateKey, skipPrompt = false) {
        if (!templateKey || !STI_MARIKINA_TEMPLATES[templateKey]) return false;
        const tmpl = STI_MARIKINA_TEMPLATES[templateKey];

        const hasExistingShapes = mainLayer.getChildren().length > 0;
        if (hasExistingShapes && !skipPrompt) {
          const currentFloorName = floorData[activeFloor]?.name || 'active floor';
          const msg = `Load the "${tmpl.name}" template? This will replace unsaved shapes on ${currentFloorName}. You can undo this action anytime.`;
          const confirmed = window.STIModal
            ? await window.STIModal.confirm(msg, {
                title: 'Load STI Marikina Template',
                confirmText: 'Load Template',
                cancelText: 'Cancel',
                confirmClass: 'btn-primary'
              })
            : confirm(msg);
          if (!confirmed) {
            const selectEl = document.getElementById('fpTemplateSelect');
            if (selectEl) selectEl.value = '';
            return false;
          }
        }

        // 1. Deselect transformer, clear active layer, and measure live container width
        deselect();
        mainLayer.destroyChildren();
        applyFitToScreen(true);

        // 2. Center template layout within the current canvas dimensions without distorting shapes
        let minX = Infinity, minY = Infinity, maxX = -Infinity, maxY = -Infinity;
        tmpl.items.forEach(it => {
          if (it.type === 'arrow' && Array.isArray(it.points)) {
            for (let i = 0; i < it.points.length; i += 2) {
              minX = Math.min(minX, it.points[i]);
              minY = Math.min(minY, it.points[i + 1]);
              maxX = Math.max(maxX, it.points[i]);
              maxY = Math.max(maxY, it.points[i + 1]);
            }
          } else {
            minX = Math.min(minX, it.x || 0);
            minY = Math.min(minY, it.y || 0);
            maxX = Math.max(maxX, (it.x || 0) + (it.w || 0));
            maxY = Math.max(maxY, (it.y || 0) + (it.h || 0));
          }
        });
        const tmplW = isFinite(maxX) ? (maxX - minX) : BASE_CANVAS_W;
        const tmplH = isFinite(maxY) ? (maxY - minY) : BASE_CANVAS_H;
        const targetStartX = Math.max(20, Math.round(((CANVAS_W - tmplW) / 2) / 10) * 10);
        const targetStartY = Math.max(20, Math.round(((CANVAS_H - tmplH) / 2) / 10) * 10);
        const shiftX = isFinite(minX) ? (targetStartX - minX) : 0;
        const shiftY = isFinite(minY) ? (targetStartY - minY) : 0;

        // 3. Instantiate centered template shapes
        tmpl.items.forEach(item => {
          try {
            const centeredItem = item.type === 'arrow' && Array.isArray(item.points)
              ? { ...item, points: item.points.map((v, idx) => v + (idx % 2 === 0 ? shiftX : shiftY)) }
              : { ...item, x: (item.x || 0) + shiftX, y: (item.y || 0) + shiftY };
            const node = buildTemplateNode(centeredItem);
            mainLayer.add(node);
            wireShape(node);
          } catch(err) {
            console.error('Error creating template node:', err);
          }
        });

        // 4. Batch redraw and refit cleanly across desktop & mobile
        mainLayer.batchDraw();
        trLayer.batchDraw();
        applyFitToScreen(true);

        // 5. Save to history and update hidden inputs
        saveHistory();
        saveToHidden();
        renderFloorTabs();

        // 6. Update status message
        setStatus(`Loaded "${tmpl.name}" centered on ${floorData[activeFloor]?.name || 'current floor'}. Shapes can now be customized.`);

        // 7. Reset dropdown selector to placeholder
        const selectEl = document.getElementById('fpTemplateSelect');
        if (selectEl) selectEl.value = '';

        return true;
      }

      // Initial render & sync (do not emit sync event on initial page boot)
      renderFloorTabs();
      saveToHidden(false);
      setStatus(`Editing ${floorData[activeFloor]?.name || 'Ground Floor'}. Select a tool to start drawing.`);

      // Dynamically fit canvas on initial paint, Step 4 reveal, resize, and orientation change
      setTimeout(() => {
        applyFitToScreen(true);
      }, 60);

      let resizeTimer = null;
      const scheduleResponsiveFit = () => {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(() => {
          applyFitToScreen(true);
        }, 100);
      };
      window.addEventListener('resize', scheduleResponsiveFit);
      window.addEventListener('orientationchange', scheduleResponsiveFit);

      if (typeof ResizeObserver === 'function' && stageContainer) {
        let lastObservedW = 0;
        const fpResizeObserver = new ResizeObserver(entries => {
          for (const entry of entries) {
            const w = Math.floor(entry.contentRect.width || 0);
            if (w >= 100 && Math.abs(w - lastObservedW) >= 2) {
              lastObservedW = w;
              applyFitToScreen(true);
            }
          }
        });
        fpResizeObserver.observe(stageContainer);
      }

      // Global hooks for external callers, form submission & step advance
      window.fpSaveToHidden = saveToHidden;
      window.fpApplyRemoteJson = applyFloorJsonState;
      window.fpAddFloor = addFloor;
      window.fpSwitchFloor = switchFloor;
      window.fpFloorData = floorData;
      window.fpGetActiveFloor = () => activeFloor;
      window.fpLoadTemplate = loadStiTemplate;
      window.fpApplyFitToScreen = applyFitToScreen;
      window.STI_MARIKINA_TEMPLATES = STI_MARIKINA_TEMPLATES;

      // STI Marikina Template Selector bindings
      const templateSelect = document.getElementById('fpTemplateSelect');
      const templateBtn = document.getElementById('fpLoadTemplateBtn');

      if (templateSelect) {
        templateSelect.addEventListener('change', function() {
          const val = this.value;
          if (val) {
            loadStiTemplate(val);
          }
        });
      }

      if (templateBtn) {
        templateBtn.addEventListener('click', function(e) {
          e.preventDefault();
          const val = templateSelect ? templateSelect.value : '';
          if (val) {
            loadStiTemplate(val);
          } else {
            setStatus('Please select a room template from the dropdown first.');
          }
        });
      }

      // Resilient document-level delegation for #fpAddFloorBtn
      document.addEventListener('click', function(e) {
        const btn = e.target.closest('#fpAddFloorBtn');
        if (btn && !btn.disabled) {
          addFloor();
        }
      });

      // Auto-sync on parent proposal form submit
      const parentForm = document.getElementById('proposalForm');
      if (parentForm) {
        parentForm.addEventListener('submit', () => {
          saveToHidden(false);
        });
      }

    })();
