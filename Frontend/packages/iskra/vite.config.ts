/**
 * vite.config.ts — the iskra theme bundle (public, selectable).
 *
 * Iskra is this tree's Svelte theme. The Svelte plugin compiles the island
 * component into the same single, self-contained entry every other theme
 * ships, so the Chrome 70 baseline, the manifest and the `@layer` strip stay
 * the factory's decisions: a framework changes what is compiled, never how it
 * is delivered.
 *
 * Two entries: `iskra` is the deferred island, and `critical` is everything
 * the page needs before first paint. The critical entry imports the sheets
 * from the module (`assets/critical/*.css`) rather than copying them, so the
 * rules have one owner; the layout inlines that row's CSS and script when a
 * build exists and the module's own files when it does not.
 */
import { svelte } from '@sveltejs/vite-plugin-svelte';
import { createThemeConfig } from '../build/vite-theme-factory.ts';

export default createThemeConfig({
  theme: 'iskra',
  plugins: [svelte()],
  inputs: {
    iskra: 'src/iskra.ts',
    critical: 'src/critical.ts',
  },
});
