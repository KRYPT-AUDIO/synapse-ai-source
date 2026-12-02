# Liquid Glass Dynamics

A dependency-free browser script that injects liquid-glass styling and a pointer-following light reflection. On Chromium browsers, it also generates a rounded-edge SVG displacement map for up to 12 surfaces, regenerating maps only when their size changes. Other browsers get the CSS blur, tint, rim highlights, and sheen as a fallback. It enhances `.composer`, `.suggestion`, `.explore-item`, `.settings-item`, `.library-entry-wrap`, and `.account-modal`, as well as elements opted in with `data-liquid-glass`. It respects reduced-motion, reduced-transparency, and high-contrast preferences.

## Add it to your site

Copy `liquid-glass.js` into your project and load it once, preferably immediately before `</body>`:

```html
<script src="/path/to/liquid-glass.js"></script>
```

It starts automatically and injects its own stylesheet; no CSS import or dependency is required. For any other element, opt in with an attribute:

```html
<div class="my-card" data-liquid-glass>...</div>
<div class="my-subtle-card" data-liquid-glass="subtle">...</div>
<div class="my-strong-card" data-liquid-glass="strong">...</div>
```

Set `data-liquid-glass="off"` on an automatically enhanced app component to opt it out. Use `data-liquid-glass="subtle"` or `data-liquid-glass="strong"` to tune the tint and blur. Refraction is an enhancement, not a requirement: Safari, Firefox, and reduced-transparency settings retain the CSS fallback. The script does not fetch or execute remote code.

## JavaScript API

After loading, `window.LiquidGlassDynamics` exposes `init()` and `version` (`2.0.0`). The automatic instance is available at `window.LiquidGlassDynamics.instance`. Call `instance.destroy()` to remove its listeners, generated SVG filters, and injected stylesheet. Call `instance.refresh()` to restore the stylesheet and process newly added eligible elements.
