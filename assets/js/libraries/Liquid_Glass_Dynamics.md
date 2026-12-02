# Liquid Glass Dynamics

A dependency-free browser script that injects glass styling and a pointer-following light reflection. It automatically enhances the supplied app's `.composer`, `.suggestion`, `.explore-item`, `.settings-item`, `.library-entry-wrap`, `.account-modal`, `.history-panel`, `.topbar`, and `.rail` elements. It respects reduced-motion preferences and includes light-theme styles.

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

Set `data-liquid-glass="off"` on an automatically enhanced app component to opt it out. The script does not fetch or execute remote code.

## JavaScript API

After loading, `window.LiquidGlassDynamics` exposes `init()` and `version`. The automatic instance is available at `window.LiquidGlassDynamics.instance`. Call `instance.destroy()` to remove its listener and injected stylesheet. Call `instance.refresh()` to restore the stylesheet if another script removed it.
