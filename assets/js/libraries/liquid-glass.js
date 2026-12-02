(function (global) {
  "use strict";

  var STYLE_ID = "liquid-glass-dynamics-styles";
  var SVG_ID = "liquid-glass-dynamics-filters";
  var REFRACTION_LIMIT = 12;
  var REFRACTION_SELECTOR = [
    "[data-liquid-glass]:not([data-liquid-glass='off'])",
    ".composer",
    ".suggestion",
    ".explore-item",
    ".settings-item",
    ".library-entry-wrap",
    ".account-modal"
  ].join(",");
  var POINTER_SELECTOR = [
    "[data-liquid-glass]:not([data-liquid-glass='off'])",
    ".composer",
    ".suggestion",
    ".explore-item",
    ".settings-item",
    ".library-entry-wrap",
    ".account-modal"
  ].join(",");

  var css = `
    [data-liquid-glass]:not([data-liquid-glass="off"]),
    .composer,
    .suggestion,
    .explore-item,
    .settings-item,
    .library-entry-wrap,
    .account-modal {
      --liquid-glass-x: 50%;
      --liquid-glass-y: 0%;
      --liquid-glass-strength: 1;
      position: relative;
      isolation: isolate;
      -webkit-backdrop-filter: blur(7px) saturate(155%);
      backdrop-filter: blur(7px) saturate(155%);
      box-shadow:
        inset 0 1px 0 rgba(255, 255, 255, .42),
        inset 0 -1px 0 rgba(255, 255, 255, .10),
        inset 0 0 0 1px rgba(255, 255, 255, .12),
        0 12px 36px rgba(0, 0, 0, .14);
      transition:
        border-color .24s ease,
        box-shadow .24s ease,
        background-color .24s ease;
    }

    [data-liquid-glass]:not([data-liquid-glass="off"])::before,
    .composer::before,
    .suggestion::before,
    .explore-item::before,
    .settings-item::before,
    .library-entry-wrap::before,
    .account-modal::before {
      content: "";
      position: absolute;
      z-index: -1;
      inset: 0;
      border-radius: inherit;
      pointer-events: none;
      background:
        radial-gradient(
          ellipse 115% 80% at var(--liquid-glass-x) var(--liquid-glass-y),
          rgba(255, 255, 255, calc(.28 * var(--liquid-glass-strength))),
          rgba(255, 255, 255, calc(.075 * var(--liquid-glass-strength))) 28%,
          transparent 68%
        ),
        linear-gradient(145deg, rgba(255, 255, 255, .07), transparent 52%);
      opacity: .85;
      transition: opacity .25s ease;
    }

    [data-liquid-glass]:not([data-liquid-glass="off"]):hover,
    .composer:hover,
    .suggestion:hover,
    .explore-item:hover,
    .settings-item:hover,
    .library-entry-wrap:hover {
      border-color: rgba(190, 166, 255, .38);
      box-shadow:
        inset 0 1px 0 rgba(255, 255, 255, .58),
        inset 0 -1px 0 rgba(255, 255, 255, .12),
        inset 0 0 0 1px rgba(255, 255, 255, .2),
        0 18px 48px rgba(0, 0, 0, .19),
        0 0 28px rgba(167, 139, 250, .10);
    }

    [data-liquid-glass="subtle"] {
      --liquid-glass-strength: .55;
      -webkit-backdrop-filter: blur(5px) saturate(130%);
      backdrop-filter: blur(5px) saturate(130%);
    }

    [data-liquid-glass="strong"] {
      --liquid-glass-strength: 1.3;
      -webkit-backdrop-filter: blur(9px) saturate(165%);
      backdrop-filter: blur(9px) saturate(165%);
    }

    .liquid-glass-refracting {
      -webkit-backdrop-filter: url("#liquid-glass-filter-0") blur(1px) saturate(160%);
      backdrop-filter: url("#liquid-glass-filter-0") blur(1px) saturate(160%);
    }

    body.light [data-liquid-glass]:not([data-liquid-glass="off"]),
    body.light .composer,
    body.light .suggestion,
    body.light .explore-item,
    body.light .settings-item,
    body.light .library-entry-wrap,
    body.light .account-modal {
      box-shadow:
        inset 0 1px 0 rgba(255, 255, 255, .88),
        inset 0 -1px 0 rgba(45, 35, 80, .045),
        inset 0 0 0 1px rgba(45, 35, 80, .07),
        0 12px 34px rgba(45, 35, 80, .085);
    }

    @media (prefers-reduced-transparency: reduce), (prefers-contrast: more) {
      [data-liquid-glass]:not([data-liquid-glass="off"]),
      .composer,
      .suggestion,
      .explore-item,
      .settings-item,
      .library-entry-wrap,
      .account-modal {
        -webkit-backdrop-filter: none !important;
        backdrop-filter: none !important;
      }

      [data-liquid-glass]:not([data-liquid-glass="off"])::before,
      .composer::before,
      .suggestion::before,
      .explore-item::before,
      .settings-item::before,
      .library-entry-wrap::before,
      .account-modal::before {
        display: none !important;
      }
    }

    @media (prefers-reduced-motion: reduce) {
      [data-liquid-glass]:not([data-liquid-glass="off"]),
      .composer,
      .suggestion,
      .explore-item,
      .settings-item,
      .library-entry-wrap,
      .account-modal {
        transition: none !important;
      }
    }
  `;

  function supportsChromiumRefraction() {
    var nav = global.navigator || {};
    var brands = nav.userAgentData && nav.userAgentData.brands;
    if (brands && brands.some(function (item) { return /Chromium|Google Chrome|Microsoft Edge|Opera/i.test(item.brand); })) {
      return true;
    }
    return /(?:Chrome|Chromium|Edg|OPR)\//.test(nav.userAgent || "") && !/(?:CriOS|EdgiOS|OPiOS)\//.test(nav.userAgent || "");
  }

  function makeDisplacementMap(width, height, radius, bezel) {
    var canvas = global.document.createElement("canvas");
    var maxSide = 720;
    var factor = Math.min(1, maxSide / Math.max(width, height));
    var w = Math.max(1, Math.round(width * factor));
    var h = Math.max(1, Math.round(height * factor));
    canvas.width = w;
    canvas.height = h;
    var ctx = canvas.getContext("2d");
    if (!ctx) return null;
    var image = ctx.createImageData(w, h);
    var r = Math.max(1, Math.min(radius * factor, Math.min(w, h) / 2));
    var edge = Math.max(1, bezel * factor);

    function sdf(x, y) {
      var qx = Math.abs(x - w / 2) - (w / 2 - r);
      var qy = Math.abs(y - h / 2) - (h / 2 - r);
      return Math.hypot(Math.max(qx, 0), Math.max(qy, 0)) + Math.min(Math.max(qx, qy), 0) - r;
    }

    for (var y = 0; y < h; y++) {
      for (var x = 0; x < w; x++) {
        var inset = -sdf(x, y);
        var dx = 0;
        var dy = 0;
        if (inset > 0 && inset < edge) {
          var nx = sdf(x + 1, y) - sdf(x - 1, y);
          var ny = sdf(x, y + 1) - sdf(x, y - 1);
          var length = Math.hypot(nx, ny) || 1;
          var t = 1 - inset / edge;
          var strength = t * t;
          dx = (-nx / length) * strength;
          dy = (-ny / length) * strength;
        }
        var i = (y * w + x) * 4;
        image.data[i] = 128 + dx * 127;
        image.data[i + 1] = 128 + dy * 127;
        image.data[i + 2] = 128;
        image.data[i + 3] = 255;
      }
    }
    ctx.putImageData(image, 0, 0);
    return { url: canvas.toDataURL("image/png"), width: w, height: h };
  }

  function init() {
    if (!global.document || !global.document.documentElement) return null;
    var doc = global.document;
    var style = doc.getElementById(STYLE_ID);
    if (!style) {
      style = doc.createElement("style");
      style.id = STYLE_ID;
      style.textContent = css;
      (doc.head || doc.documentElement).appendChild(style);
    }

    var active = true;
    var reducedMotion = global.matchMedia && global.matchMedia("(prefers-reduced-motion: reduce)").matches;
    var reducedTransparency = global.matchMedia && global.matchMedia("(prefers-reduced-transparency: reduce), (prefers-contrast: more)").matches;
    var refracts = supportsChromiumRefraction() && !reducedTransparency;
    var filterCounter = 0;
    var resizeObserver = null;
    var observed = new WeakSet();
    var generatedFilters = [];
    var resizeTimers = new WeakMap();

    function addFilter(element) {
      if (!active || !refracts || !element || element.dataset.liquidGlass === "off" || observed.has(element) || generatedFilters.length >= REFRACTION_LIMIT) return;
      observed.add(element);
      var id = "liquid-glass-filter-" + (++filterCounter);
      var svg = doc.getElementById(SVG_ID);
      if (!svg) {
        svg = doc.createElementNS("http://www.w3.org/2000/svg", "svg");
        svg.id = SVG_ID;
        svg.setAttribute("aria-hidden", "true");
        svg.setAttribute("width", "0");
        svg.setAttribute("height", "0");
        svg.style.cssText = "position:absolute;width:0;height:0;overflow:hidden;pointer-events:none";
        (doc.body || doc.documentElement).appendChild(svg);
      }
      var filter = doc.createElementNS("http://www.w3.org/2000/svg", "filter");
      filter.id = id;
      filter.setAttribute("x", "0");
      filter.setAttribute("y", "0");
      filter.setAttribute("width", "100%");
      filter.setAttribute("height", "100%");
      filter.setAttribute("color-interpolation-filters", "sRGB");
      var image = doc.createElementNS("http://www.w3.org/2000/svg", "feImage");
      image.setAttribute("x", "0");
      image.setAttribute("y", "0");
      image.setAttribute("preserveAspectRatio", "none");
      image.setAttribute("result", "map");
      var displacement = doc.createElementNS("http://www.w3.org/2000/svg", "feDisplacementMap");
      displacement.setAttribute("in", "SourceGraphic");
      displacement.setAttribute("in2", "map");
      displacement.setAttribute("scale", "24");
      displacement.setAttribute("xChannelSelector", "R");
      displacement.setAttribute("yChannelSelector", "G");
      filter.appendChild(image);
      filter.appendChild(displacement);
      svg.appendChild(filter);

      function redraw() {
        if (!active || !element.isConnected) return;
        var rect = element.getBoundingClientRect();
        if (rect.width < 2 || rect.height < 2) return;
        var map = makeDisplacementMap(rect.width, rect.height, Math.min(24, rect.height / 2), 18);
        if (!map) return;
        image.setAttribute("width", String(rect.width));
        image.setAttribute("height", String(rect.height));
        image.setAttribute("href", map.url);
        image.setAttributeNS("http://www.w3.org/1999/xlink", "xlink:href", map.url);
        element.style.setProperty("--liquid-glass-filter", "url(#" + id + ")");
        element.classList.add("liquid-glass-refracting");
        element.style.setProperty("-webkit-backdrop-filter", "var(--liquid-glass-filter) blur(1px) saturate(160%)");
        element.style.setProperty("backdrop-filter", "var(--liquid-glass-filter) blur(1px) saturate(160%)");
      }

      function scheduleRedraw() {
        global.clearTimeout(resizeTimers.get(element));
        resizeTimers.set(element, global.setTimeout(redraw, 120));
      }

      generatedFilters.push({ element: element, filter: filter, redraw: redraw });
      if (resizeObserver) resizeObserver.observe(element);
      scheduleRedraw();
    }

    function refreshTargets(root) {
      if (!refracts) return;
      if (root && root.matches && root.matches(REFRACTION_SELECTOR)) addFilter(root);
      (root || doc).querySelectorAll(REFRACTION_SELECTOR).forEach(addFilter);
    }

    function updatePointer(event) {
      if (!active || reducedMotion || event.pointerType === "touch") return;
      var element = event.target && event.target.closest ? event.target.closest(POINTER_SELECTOR) : null;
      if (!element || element.dataset.liquidGlass === "off") return;
      var rect = element.getBoundingClientRect();
      if (!rect.width || !rect.height) return;
      var x = ((event.clientX - rect.left) / rect.width) * 100;
      var y = ((event.clientY - rect.top) / rect.height) * 100;
      element.style.setProperty("--liquid-glass-x", Math.max(0, Math.min(100, x)) + "%");
      element.style.setProperty("--liquid-glass-y", Math.max(0, Math.min(100, y)) + "%");
    }

    if (global.ResizeObserver) resizeObserver = new global.ResizeObserver(function (entries) {
      entries.forEach(function (entry) {
        var record = generatedFilters.find(function (item) { return item.element === entry.target; });
        if (record) {
          global.clearTimeout(resizeTimers.get(entry.target));
          resizeTimers.set(entry.target, global.setTimeout(record.redraw, 120));
        }
      });
    });

    doc.addEventListener("pointermove", updatePointer, { passive: true });
    refreshTargets();

    var mutationObserver = null;
    if (global.MutationObserver && doc.body) {
      mutationObserver = new global.MutationObserver(function (records) {
        records.forEach(function (record) {
          record.addedNodes.forEach(function (node) {
            if (node.nodeType === 1) refreshTargets(node);
          });
        });
      });
      mutationObserver.observe(doc.body, { childList: true, subtree: true });
    }

    return {
      refresh: function () {
        if (!doc.getElementById(STYLE_ID)) (doc.head || doc.documentElement).appendChild(style);
        refreshTargets();
      },
      destroy: function () {
        active = false;
        doc.removeEventListener("pointermove", updatePointer);
        if (mutationObserver) mutationObserver.disconnect();
        if (resizeObserver) resizeObserver.disconnect();
        generatedFilters.forEach(function (item) {
          item.element.classList.remove("liquid-glass-refracting");
          item.element.style.removeProperty("--liquid-glass-filter");
          item.element.style.removeProperty("-webkit-backdrop-filter");
          item.element.style.removeProperty("backdrop-filter");
          global.clearTimeout(resizeTimers.get(item.element));
        });
        var injectedStyle = doc.getElementById(STYLE_ID);
        var injectedSvg = doc.getElementById(SVG_ID);
        if (injectedStyle) injectedStyle.remove();
        if (injectedSvg) injectedSvg.remove();
      }
    };
  }

  global.LiquidGlassDynamics = { init: init, version: "2.0.0" };
  if (global.document) {
    if (global.document.readyState === "loading") {
      global.document.addEventListener("DOMContentLoaded", function () {
        global.LiquidGlassDynamics.instance = init();
      }, { once: true });
    } else {
      global.LiquidGlassDynamics.instance = init();
    }
  }
})(typeof window !== "undefined" ? window : globalThis);
