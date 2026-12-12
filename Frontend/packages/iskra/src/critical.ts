/**
 * critical.ts: what an Iskra page needs before its first paint.
 *
 * Two halves, one entry: the theme's complete stylesheet (`./critical.css`,
 * which imports the four module sheets) and the shared colour-mode script
 * every theme without an override runs. `FrontendLayout` inlines both from
 * the single `critical` manifest row, so the CSS and the script on a page
 * always come from the same build.
 *
 * The deferred page entry (`iskra.ts`) stays separate on purpose: it is the
 * Svelte island, which must not be in the pre-paint path.
 */
import './critical.css';
import '../../../../src/Modules/Core/Interfaces/HTTP/assets/scripts/theme-init.js';
