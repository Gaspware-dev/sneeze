<?php

declare(strict_types=1);

/** Studio preview chrome: the editing CSS and JS injected into preview documents. */
final class CompilePreviewChrome
{
    public static function inject(string $html): string
    {
        $chrome = <<<'HTML'
<style>
.sneeze-block { position: relative; outline: 1px solid transparent; cursor: grab; min-height: 1.75rem; }
.sneeze-block.is-hover { outline: 1px dashed #d04c4c; outline-offset: 2px; }
.sneeze-block.is-selected { outline: 2px solid #d04c4c; outline-offset: 2px; }
.sneeze-a11y-hit { outline: 3px solid #f5a623 !important; outline-offset: 3px; box-shadow: 0 0 0 6px rgba(245,166,35,.35); transition: box-shadow .3s; }
.sneeze-block.is-hover::after, .sneeze-block.is-selected::after {
  content: attr(data-sneeze-name); position: absolute; left: 0; top: 0; z-index: 45; transform: translateY(-100%);
  padding: 1px 7px; border-radius: 4px 4px 0 0; background: #d04c4c; color: #fff; pointer-events: none;
  font: 600 11px/1.5 system-ui, sans-serif; white-space: nowrap;
}
.sneeze-block.is-hover:not(.is-selected)::after { opacity: .8; }
.sneeze-block.sneeze-global.is-hover::after, .sneeze-block.sneeze-global.is-selected::after { content: none; }
.sneeze-block.is-dragging { opacity: .45; }
.sneeze-global { min-height: 2rem; }
.sneeze-global__tag { position: absolute; z-index: 5; top: 0; left: 0; padding: 2px 8px; font: 600 11px/1.4 system-ui, sans-serif; color: #fff; background: #5b3fd0; border-radius: 0 0 6px 0; opacity: .9; pointer-events: none; }
.sneeze-dropzone {
  border: 1px dashed rgba(208,76,76,.45);
  color: #8f3333;
  border-radius: 12px;
  padding: 1rem;
  text-align: center;
  font: 600 13px system-ui, sans-serif;
  background: rgba(208,76,76,.06);
  margin: .35rem 0;
  min-height: 1.5rem;
  transition: background .15s, padding .15s, border-color .15s;
}
.sneeze-dropzone--slim {
  padding: 0;
  min-height: 8px;
  border-color: transparent;
  background: transparent;
  color: transparent;
  font-size: 0;
  margin: 0;
}
.sneeze-dropzone.is-over,
.sneeze-dropzone--slim.is-over {
  border-color: rgba(208,76,76,.7);
  background: rgba(208,76,76,.14);
  padding: .65rem;
  min-height: 1.5rem;
  color: #8f3333;
  font-size: 12px;
}
/* While a block is dragged, every drop zone opens up so valid targets are obvious (opaque chips read on light and dark pages). */
.sneeze-dragging .sneeze-dropzone {
  display: block; box-sizing: border-box; min-height: 40px; padding: .55rem; margin: .35rem 0;
  border: 2px dashed #d04c4c; border-radius: 10px; background: #fff1f1; color: #8f3333;
  font: 600 12px/1.4 system-ui, sans-serif; text-align: center;
}
.sneeze-dragging .sneeze-dropzone--slim::before { top: -18px; bottom: -18px; }
.sneeze-dragging .sneeze-dropzone.is-over { background: #d04c4c; border-style: solid; color: #fff; min-height: 52px; }
.sneeze-dragging .sneeze-add { display: none !important; }
@media (prefers-reduced-motion: reduce) { .sneeze-dropzone { transition: none !important; } }
.sneeze-editable {
  outline: 1px dashed transparent;
  border-radius: 2px;
  min-width: .75em;
  cursor: text;
}
.sneeze-editable:hover,
.sneeze-editable:focus {
  outline-color: rgba(208,76,76,.55);
  background: rgba(208,76,76,.06);
}
.sneeze-editable--rich { display: block; }
.sneeze-block .sz-hide-mobile, .sneeze-block .sz-hide-desktop { display: block !important; opacity: .4; }
.sneeze-block .sz-anim-fade, .sneeze-block .sz-anim-slide { opacity: 1 !important; transform: none !important; }
.sneeze-bar {
  position: absolute; top: 6px; right: 6px; z-index: 50;
  width: max-content; max-width: min(calc(100vw - 24px), calc(100% - 8rem));
  display: flex; gap: 4px; align-items: center; flex-wrap: wrap; justify-content: flex-end;
  padding: 4px; border-radius: 10px; background: #2a2438; color: #fff;
  font: 600 12px system-ui, sans-serif; cursor: default; box-shadow: 0 4px 16px rgba(0,0,0,.25);
}
.sneeze-bar select, .sneeze-bar button {
  font: inherit; color: #fff; background: rgba(255,255,255,.12); border: 0;
  border-radius: 6px; padding: 4px 8px; cursor: pointer;
}
.sneeze-bar select option { color: #2a2438; }
.sneeze-bar select { max-width: 11rem; text-overflow: ellipsis; }
.sneeze-bar__styles { display: none; gap: 4px; flex-wrap: wrap; }
.sneeze-bar.is-open .sneeze-bar__styles { display: flex; flex-basis: 100%; }
.sneeze-bar button { white-space: nowrap; }
.sneeze-file-over { outline: 3px dashed #d04c4c !important; outline-offset: -3px; background-image: linear-gradient(rgba(208,76,76,.12), rgba(208,76,76,.12)); }
.sneeze-bar button:hover, .sneeze-bar select:hover { background: rgba(255,255,255,.24); }
.sneeze-dropzone--slim { position: relative; }
/* Inside a grid or flex slot a slim zone would take a cell / flex slot and shift the real blocks, so it leaves the flow; the wide empty-slot zone spans all columns. */
.sneeze-dropzone--out { position: absolute; width: 0; height: 0; min-height: 0; padding: 0; overflow: visible; }
.sneeze-dropzone:not(.sneeze-dropzone--slim) { grid-column: 1 / -1; }
.sneeze-dragging .sneeze-dropzone--out { position: relative; width: auto; height: auto; grid-column: 1 / -1; }
.sneeze-dropzone--slim::before { content: ""; position: absolute; left: 0; right: 0; top: -6px; bottom: -6px; }
.sneeze-add {
  display: none; position: absolute; left: 50%; top: 50%; transform: translate(-50%, -50%); z-index: 60;
  white-space: nowrap; border: 0; border-radius: 999px; padding: 5px 14px; cursor: pointer;
  font: 600 12px system-ui, sans-serif; color: #fff; background: #d04c4c; box-shadow: 0 2px 10px rgba(0,0,0,.25);
}
.sneeze-dropzone--slim:hover .sneeze-add, .sneeze-add:focus { display: block; }
.sneeze-dropzone:not(.sneeze-dropzone--slim) .sneeze-add { display: inline-block; position: static; transform: none; margin-left: .5rem; }
.sneeze-dropzone[data-sneeze-parent]:not([data-sneeze-parent="0"]):not(.sneeze-dropzone--slim) { cursor: pointer; }
.sneeze-pad {
  position: absolute; left: 50%; transform: translateX(-50%); z-index: 55;
  width: 48px; height: 8px; border-radius: 4px; background: #d04c4c; opacity: .85; cursor: ns-resize;
}
.sneeze-pad--top { top: 0; }
.sneeze-pad--bottom { bottom: 0; }
.sneeze-pad--margin { background: #e8a33d; width: 32px; }
.sneeze-pad--margin.sneeze-pad--top { top: -8px; }
.sneeze-pad--margin.sneeze-pad--bottom { bottom: -8px; }
.sneeze-pad-tip {
  position: absolute; left: 50%; transform: translateX(-50%); z-index: 56; padding: 2px 6px; border-radius: 6px;
  background: #2a2438; color: #fff; font: 600 11px system-ui, sans-serif; pointer-events: none;
}
.sneeze-guides {
  position: fixed; top: 0; bottom: 0; left: 50%; transform: translateX(-50%); z-index: 40; pointer-events: none;
  width: min(var(--width-wrap, 1100px), 100%);
  background-image: repeating-linear-gradient(to right, rgba(208,76,76,.10) 0, rgba(208,76,76,.10) calc((100% - 176px) / 12), transparent calc((100% - 176px) / 12), transparent calc((100% - 176px) / 12 + 16px));
}
</style>
<script>
(function () {
  var dragId = null;
  function select(id) {
    document.querySelectorAll(".sneeze-block.is-selected").forEach(function (el) {
      el.classList.remove("is-selected");
    });
    removeBar();
    if (!id) return;
    var target = document.querySelector('[data-sneeze-block="' + id + '"]');
    if (target) {
      target.classList.add("is-selected");
      buildBar(target);
      target.scrollIntoView({ block: "nearest", behavior: "smooth" });
    }
  }
  var bar = null;
  var barBlock = null;
  function post(msg) { parent.postMessage(msg, "*"); }
  function pick(id) {
    select(id);
    post({ type: "sneeze:select", id: id });
  }
  var hovered = null;
  function setHover(el) {
    if (hovered === el) return;
    if (hovered) hovered.classList.remove("is-hover");
    hovered = el;
    if (el) el.classList.add("is-hover");
  }
  document.addEventListener("mouseover", function (e) {
    if (e.target.closest && e.target.closest(".sneeze-bar, .sneeze-pad")) return;
    setHover(e.target.closest ? e.target.closest("[data-sneeze-block]") : null);
  }, true);
  document.addEventListener("mouseleave", function () { setHover(null); });
  window.addEventListener("message", function (e) {
    if (!e.data || e.data.type !== "sneeze:hover") return;
    setHover(e.data.id ? document.querySelector('[data-sneeze-block="' + String(e.data.id) + '"]') : null);
  });
  function removeBar() {
    document.querySelectorAll(".sneeze-pad, .sneeze-pad-tip").forEach(function (el) {
      el.parentNode.removeChild(el);
    });
    if (bar && bar.parentNode) bar.parentNode.removeChild(bar);
    bar = null;
    barBlock = null;
  }
  function buildBar(block) {
    removeBar();
    var tools = {};
    try { tools = JSON.parse(block.getAttribute("data-sneeze-tools") || "{}"); } catch (x) { tools = {}; }
    var id = block.getAttribute("data-sneeze-block");
    bar = document.createElement("div");
    bar.className = "sneeze-bar";
    bar.setAttribute("contenteditable", "false");
    var styles = document.createElement("span");
    styles.className = "sneeze-bar__styles";
    (tools.variants || []).forEach(function (group) {
      var sel = document.createElement("select");
      sel.title = group.label;
      sel.setAttribute("aria-label", group.label);
      group.options.forEach(function (o) {
        var opt = document.createElement("option");
        opt.value = o.value;
        opt.textContent = group.label + ": " + o.label;
        if (o.value === group.value) opt.selected = true;
        sel.appendChild(opt);
      });
      sel.addEventListener("change", function () {
        post({ type: "sneeze:variant", id: id, name: group.name, value: sel.value });
      });
      styles.appendChild(sel);
    });
    if ((tools.variants || []).length) {
      var styleBtn = document.createElement("button");
      styleBtn.type = "button";
      styleBtn.textContent = "Style";
      styleBtn.title = "Show style options for this block";
      styleBtn.setAttribute("aria-label", "Style options");
      styleBtn.addEventListener("click", function (e) {
        e.stopPropagation();
        bar.classList.toggle("is-open");
      });
      bar.appendChild(styleBtn);
      bar.appendChild(styles);
    }
    var outer = block.parentElement && block.parentElement.closest("[data-sneeze-block]");
    if (outer) {
      var up = document.createElement("button");
      up.type = "button";
      up.textContent = "\u21B0 " + (outer.getAttribute("data-sneeze-name") || "Parent");
      up.title = "Select the containing block (Esc)";
      up.setAttribute("aria-label", "Select parent block");
      up.addEventListener("click", function (e) {
        e.stopPropagation();
        pick(outer.getAttribute("data-sneeze-block"));
      });
      bar.appendChild(up);
    }
    [
      tools.global ? ["Edit", "edit-global", "Edit global section"] : null,
      tools.image ? ["Image", "image", "Change image"] : null,
      ["\u2191", "up", "Move up"],
      ["\u2193", "down", "Move down"],
      ["\u29C9", "duplicate", "Duplicate"],
      ["\u2715", "remove", "Remove"]
    ].forEach(function (def) {
      if (!def) return;
      var b = document.createElement("button");
      b.type = "button";
      b.textContent = def[0];
      b.title = def[2];
      b.setAttribute("aria-label", def[2]);
      b.addEventListener("click", function (e) {
        e.stopPropagation();
        post({ type: "sneeze:action", id: id, action: def[1] });
      });
      bar.appendChild(b);
    });
    bar.addEventListener("mousedown", function () {
      block.setAttribute("draggable", "false");
    });
    document.addEventListener("mouseup", function () {
      block.setAttribute("draggable", "true");
    }, { once: true });
    block.appendChild(bar);
    var room = block.getBoundingClientRect().top;
    if (room > bar.offsetHeight + 28) {
      bar.style.top = "auto";
      bar.style.bottom = "calc(100% + 6px)";
    }
    if (proMode) addPadHandles(block, id);
    barBlock = block;
  }
  document.querySelectorAll(".sneeze-dropzone").forEach(function (zone) {
    var top = zone.getAttribute("data-sneeze-parent") === "0";
    var btn = document.createElement("button");
    btn.type = "button";
    btn.className = "sneeze-add";
    btn.textContent = top ? "+ Add section" : "+ Add block";
    if (!top && !zone.classList.contains("sneeze-dropzone--slim")) {
      zone.textContent = "Empty: " + String(zone.getAttribute("data-sneeze-slot") || "content").replace(/[-_]+/g, " ");
    }
    btn.addEventListener("click", function (e) {
      e.preventDefault();
      e.stopPropagation();
      post({
        type: "sneeze:add-menu",
        parentId: zone.getAttribute("data-sneeze-parent") || "0",
        slot: zone.getAttribute("data-sneeze-slot") || "content",
        index: Number(zone.getAttribute("data-sneeze-index") || "0")
      });
    });
    zone.appendChild(btn);
    if (zone.classList.contains("sneeze-dropzone--slim") && zone.parentElement) {
      var pd = getComputedStyle(zone.parentElement).display;
      if (pd.indexOf("grid") > -1 || pd.indexOf("flex") > -1) zone.classList.add("sneeze-dropzone--out");
    }
  });
  var wasSelected = false;
  document.addEventListener("mousedown", function (e) {
    var blk = e.target.closest && e.target.closest("[data-sneeze-block]");
    wasSelected = !!(blk && blk.classList.contains("is-selected"));
  }, true);
  document.addEventListener("click", function (e) {
    if (e.target.closest && e.target.closest(".sneeze-bar, .sneeze-add")) return;
    var img = e.target.closest && e.target.closest("img");
    var blk = img && img.closest("[data-sneeze-block]");
    if (blk && wasSelected) {
      post({ type: "sneeze:action", id: blk.getAttribute("data-sneeze-block"), action: "image", src: img.getAttribute("src") || "" });
    }
  }, true);
  var proMode = false;
  var guidesOn = false;
  function cap(side) { return side === "top" ? "Top" : "Bottom"; }
  function addPadHandles(block, id) {
    [["padding", "top"], ["padding", "bottom"], ["margin", "top"], ["margin", "bottom"]].forEach(function (pair) {
      var prop = pair[0], side = pair[1];
      var h = document.createElement("div");
      h.className = "sneeze-pad sneeze-pad--" + side + (prop === "margin" ? " sneeze-pad--margin" : "");
      h.title = "Drag to change " + prop;
      h.setAttribute("contenteditable", "false");
      h.addEventListener("mousedown", function (e) {
        e.preventDefault();
        e.stopPropagation();
        var target = block.querySelector(".sz-b") || block;
        var start = parseFloat(getComputedStyle(target)[prop + cap(side)]) || 0;
        var y0 = e.clientY;
        var value = start;
        var tip = document.createElement("div");
        tip.className = "sneeze-pad-tip";
        tip.style[side] = "12px";
        block.appendChild(tip);
        function move(ev) {
          var d = ev.clientY - y0;
          value = Math.max(0, Math.round((side === "top" ? start + d : start - d) / 4) * 4);
          target.style[prop + cap(side)] = value + "px";
          tip.textContent = value + "px";
        }
        function up() {
          document.removeEventListener("mousemove", move, true);
          document.removeEventListener("mouseup", up, true);
          if (tip.parentNode) tip.parentNode.removeChild(tip);
          post({ type: "sneeze:padding", id: id, prop: prop, side: side, value: value });
        }
        document.addEventListener("mousemove", move, true);
        document.addEventListener("mouseup", up, true);
      });
      block.appendChild(h);
    });
  }
  window.addEventListener("message", function (e) {
    if (!e.data || e.data.type !== "sneeze:flags") return;
    proMode = e.data.mode === "pro";
    guidesOn = !!e.data.guides;
    var g = document.querySelector(".sneeze-guides");
    if (guidesOn && !g) {
      g = document.createElement("div");
      g.className = "sneeze-guides";
      document.body.appendChild(g);
    } else if (!guidesOn && g) {
      g.parentNode.removeChild(g);
    }
    if (barBlock) buildBar(barBlock);
  });
  document.addEventListener("keydown", function (e) {
    var editing = !!(e.target.closest && e.target.closest('[contenteditable="true"]'));
    var k = String(e.key || "").toLowerCase();
    if (k === "escape" && !editing && barBlock) {
      var outer = barBlock.parentElement && barBlock.parentElement.closest("[data-sneeze-block]");
      if (outer) { e.preventDefault(); pick(outer.getAttribute("data-sneeze-block")); }
      return;
    }
    var mod = e.ctrlKey || e.metaKey;
    var relevant = (mod && (k === "s" || (!editing && (k === "z" || k === "y" || k === "d")))) ||
      (!editing && (k === "delete" || (e.altKey && (k === "arrowup" || k === "arrowdown" || k === "m"))));
    if (!relevant) return;
    e.preventDefault();
    post({ type: "sneeze:key", key: e.key, ctrlKey: e.ctrlKey, metaKey: e.metaKey, altKey: e.altKey, shiftKey: e.shiftKey, editing: editing });
  }, true);
  function clearOver() {
    document.querySelectorAll(".sneeze-dropzone.is-over").forEach(function (el) {
      el.classList.remove("is-over");
    });
  }
  function emitEdit(fieldEl) {
    var block = fieldEl.closest("[data-sneeze-block]");
    if (!block) return;
    var rich = fieldEl.getAttribute("data-sneeze-rich") === "1";
    parent.postMessage({
      type: "sneeze:edit",
      id: block.getAttribute("data-sneeze-block"),
      field: fieldEl.getAttribute("data-sneeze-field"),
      value: rich ? fieldEl.innerHTML : (fieldEl.textContent || "")
    }, "*");
  }
  document.addEventListener("click", function (e) {
    if (e.target.closest(".sneeze-bar, .sneeze-add")) return;
    var field = e.target.closest(".sneeze-editable");
    if (field) {
      e.stopPropagation();
      var block = field.closest("[data-sneeze-block]");
      if (block) {
        var id = block.getAttribute("data-sneeze-block");
        select(id);
        parent.postMessage({ type: "sneeze:select", id: id }, "*");
      }
      return;
    }
    var el = e.target.closest("[data-sneeze-block]");
    if (!el) return;
    e.preventDefault();
    e.stopPropagation();
    var id = el.getAttribute("data-sneeze-block");
    select(id);
    parent.postMessage({ type: "sneeze:select", id: id }, "*");
  }, true);
  document.addEventListener("focusin", function (e) {
    var field = e.target.closest(".sneeze-editable");
    if (!field) return;
    var block = field.closest("[data-sneeze-block]");
    if (block) block.setAttribute("draggable", "false");
  }, true);
  document.addEventListener("focusout", function (e) {
    var field = e.target.closest(".sneeze-editable");
    if (!field) return;
    var block = field.closest("[data-sneeze-block]");
    if (block) block.setAttribute("draggable", "true");
    emitEdit(field);
  }, true);
  document.addEventListener("input", function (e) {
    var field = e.target.closest(".sneeze-editable");
    if (!field) return;
    emitEdit(field);
  }, true);
  document.addEventListener("dragstart", function (e) {
    var block = e.target.closest("[data-sneeze-block]");
    if (!block || e.target.closest(".sneeze-editable")) {
      e.preventDefault();
      return;
    }
    dragId = block.getAttribute("data-sneeze-block");
    block.classList.add("is-dragging");
    e.dataTransfer.effectAllowed = "move";
    e.dataTransfer.setData("application/x-sneeze-block", dragId);
    e.dataTransfer.setData("text/plain", dragId);
  }, true);
  function editingNow(e) {
    if (e.target && e.target.closest && e.target.closest('[contenteditable="true"]')) return true;
    var sel = window.getSelection && window.getSelection();
    return !!(sel && !sel.isCollapsed && String(sel).length);
  }
  ["copy", "cut"].forEach(function (name) {
    document.addEventListener(name, function (e) {
      if (editingNow(e) || !e.clipboardData) return;
      var api = null;
      try { api = parent.sneezeClipboard; } catch (x) { api = null; }
      var text = api && api.copy(name === "cut");
      if (!text) return;
      e.clipboardData.setData("text/plain", text);
      e.preventDefault();
    }, true);
  });
  document.addEventListener("paste", function (e) {
    if (editingNow(e) || !e.clipboardData) return;
    var text = e.clipboardData.getData("text/plain");
    if (!text || text.indexOf("sneeze-blocks") < 0) return;
    e.preventDefault();
    post({ type: "sneeze:paste", text: text });
  }, true);
  function hasFiles(e) {
    var t = e.dataTransfer && e.dataTransfer.types;
    return !!t && Array.prototype.indexOf.call(t, "Files") >= 0;
  }
  var fileOver = null;
  function clearFileOver() {
    if (fileOver) fileOver.classList.remove("sneeze-file-over");
    fileOver = null;
  }
  document.addEventListener("dragover", function (e) {
    if (!hasFiles(e)) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    e.dataTransfer.dropEffect = "copy";
    var blk = e.target.closest && e.target.closest("[data-sneeze-block]");
    if (blk === fileOver) return;
    clearFileOver();
    if (blk) { blk.classList.add("sneeze-file-over"); fileOver = blk; }
  }, true);
  document.addEventListener("dragleave", function (e) {
    if (hasFiles(e) && !e.relatedTarget) clearFileOver();
  }, true);
  document.addEventListener("drop", function (e) {
    if (!hasFiles(e)) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    clearFileOver();
    var files = Array.prototype.slice.call(e.dataTransfer.files || []);
    if (!files.length) return;
    var blk = e.target.closest && e.target.closest("[data-sneeze-block]");
    var img = e.target.closest && e.target.closest("img");
    post({
      type: "sneeze:drop-files",
      id: blk ? blk.getAttribute("data-sneeze-block") : "",
      src: img ? (img.getAttribute("src") || "") : "",
      files: files
    });
  }, true);
  document.addEventListener("dragend", function () {
    document.querySelectorAll(".sneeze-block.is-dragging").forEach(function (el) {
      el.classList.remove("is-dragging");
    });
    setDragging(false);
    dragId = null;
  }, true);
  var activeZone = null;
  function isBlockDrag(e) {
    var t = e.dataTransfer && e.dataTransfer.types;
    if (!t) return false;
    return Array.prototype.indexOf.call(t, "application/x-sneeze-type") >= 0 ||
      Array.prototype.indexOf.call(t, "application/x-sneeze-block") >= 0;
  }
  function setDragging(on) {
    document.documentElement.classList.toggle("sneeze-dragging", on);
    if (!on) { clearOver(); activeZone = null; }
  }
  /* Generous hit area: the zone under the pointer, else the nearest one within 56px vertically. */
  function nearestZone(e) {
    var direct = e.target.closest && e.target.closest(".sneeze-dropzone");
    if (direct) return direct;
    var best = null, bestD = 56;
    document.querySelectorAll(".sneeze-dropzone").forEach(function (z) {
      var r = z.getBoundingClientRect();
      var d = e.clientY < r.top ? r.top - e.clientY : (e.clientY > r.bottom ? e.clientY - r.bottom : 0);
      if (d < bestD) { bestD = d; best = z; }
    });
    return best;
  }
  document.addEventListener("dragenter", function (e) {
    if (isBlockDrag(e)) setDragging(true);
  }, true);
  document.addEventListener("dragover", function (e) {
    if (!isBlockDrag(e) && !e.target.closest(".sneeze-dropzone")) return;
    setDragging(true);
    var zone = nearestZone(e);
    if (!zone) { clearOver(); activeZone = null; return; }
    e.preventDefault();
    e.dataTransfer.dropEffect = e.dataTransfer.types.indexOf("application/x-sneeze-type") >= 0 ? "copy" : "move";
    if (zone !== activeZone) {
      clearOver();
      zone.classList.add("is-over");
      activeZone = zone;
    }
  }, true);
  document.addEventListener("dragleave", function (e) {
    if (!e.relatedTarget) setDragging(false);
  }, true);
  document.addEventListener("drop", function (e) {
    var zone = activeZone || e.target.closest(".sneeze-dropzone");
    setDragging(false);
    if (!zone) return;
    e.preventDefault();
    clearOver();
    var parentId = zone.getAttribute("data-sneeze-parent") || "0";
    var slot = zone.getAttribute("data-sneeze-slot") || "content";
    var index = Number(zone.getAttribute("data-sneeze-index") || "0");
    var typeId = e.dataTransfer.getData("application/x-sneeze-type");
    if (typeId) {
      parent.postMessage({
        type: "sneeze:add",
        typeId: typeId,
        parentId: parentId,
        slot: slot,
        index: index
      }, "*");
      return;
    }
    var id = e.dataTransfer.getData("application/x-sneeze-block") || dragId;
    if (!id) return;
    parent.postMessage({
      type: "sneeze:drop",
      id: id,
      parentId: parentId,
      slot: slot,
      index: index
    }, "*");
  }, true);
  var flashed = null;
  window.addEventListener("message", function (e) {
    if (!e.data || e.data.type !== "sneeze:locate") return;
    var block = document.querySelector('[data-sneeze-block="' + String(e.data.id || "") + '"]');
    if (!block) return;
    var parts = String(e.data.locator || "").split(":");
    var el = parts[0] ? Array.prototype.filter.call(block.getElementsByTagName(parts[0]), function (n) {
      return !n.closest(".sneeze-bar, .sneeze-pad");
    })[parseInt(parts[1], 10) || 0] : null;
    el = el || block;
    if (flashed) flashed.classList.remove("sneeze-a11y-hit");
    flashed = el;
    el.classList.add("sneeze-a11y-hit");
    el.scrollIntoView({ block: "center", behavior: "smooth" });
    setTimeout(function () { el.classList.remove("sneeze-a11y-hit"); }, 4000);
  });
  window.addEventListener("message", function (e) {
    if (!e.data || e.data.type !== "sneeze:highlight") return;
    select(String(e.data.id || ""));
  });
})();
</script>
HTML;
        if (preg_match('/<\/body>/i', $html)) {
            return preg_replace('/<\/body>/i', $chrome . "\n</body>", $html, 1) ?? ($html . $chrome);
        }
        return $html . $chrome;
    }
}
