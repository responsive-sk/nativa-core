/**
 * vite-theme-factory.ts — one Vite config shape for every workspace package.
 *
 * Each theme in `Frontend/packages/<theme>/` builds itself through
 * `createThemeConfig`, and a module bundle (`Frontend/packages/presentations`)
 * builds itself through `createBundleConfig`. Both reach the same private
 * `createConfig`, so the old-browser baseline and the manifest contract cannot
 * drift per package:
 *
 *   - `target: 'es2015'` — Chrome 70 / Android 9+ baseline (no `?.` / `??`).
 *   - `manifest: 'manifest.json'` — read by PHP `AssetManager`.
 *   - `outDir: public/dist/<theme>/` — one bundle directory per theme, so
 *     `AssetManager` maps bundle → `dist/<bundle>/` uniformly.
 *   - `codeSplitting: false` for single-entry packages, and NOT optional there.
 *     A shared Rollup chunk would emit `import` statements, and the deferred
 *     `<script defer>` (no `type="module"`) cannot execute them on the Chrome 70
 *     baseline. Rolldown rejects the flag outright for a multi-input build
 *     (measured 2026-12-09: `multiple inputs are not supported when
 *     "output.codeSplitting" is false`), so it is set only while a package has
 *     exactly one input. A package that grows a second one (moonshine, and the
 *     `critical` entry every compiled theme will gain) keeps its entries free of
 *     shared JavaScript instead, and `tests/Theme/DeferredScriptFormatTest.php`
 *     fails when a script a page tags carries module syntax.
 *   - `stripAtLayerPlugin` — Chrome 70 (< 99) drops `@layer` blocks entirely.
 *
 * The `inputs` record carries the logical entry key on the left and the source
 * path on the right. Those keys are load-bearing: `AssetManager::manifestEntry()`
 * probes `$key`, `src/$key.ts` and `src/$key.css`, and Vite keys the manifest
 * by the resolved source path — so an entry file keeps its exact path.
 *
 * A module bundle has no theme name and no port pair, so `createBundleConfig`
 * takes the bundle name directly and skips the whitelist and the dev server.
 * It still writes `public/dist/<bundle>/` with the same target and manifest,
 * because a reader in PHP cannot tell a theme row from a module row.
 */

import { defineConfig } from 'vite';
import type { PluginOption } from 'vite';
import { resolve } from 'path';
import { fileURLToPath } from 'url';
import { stripAtLayerPlugin } from './strip-at-layer.ts';

/** Repo root: this file lives at <root>/Frontend/packages/build/. */
const packageDir = fileURLToPath(new URL('..', import.meta.url));
const repoRoot = resolve(packageDir, '../..');

/** Port pair per theme, so `pnpm dev` in two packages never collides. */
const THEME_PORTS: Record<string, { dev: number; preview: number }> = {
  starter: { dev: 5177, preview: 4177 },
  erik: { dev: 5178, preview: 4178 },
  moonshine: { dev: 5179, preview: 4179 },
  magazine: { dev: 5180, preview: 4180 },
  minimal: { dev: 5181, preview: 4181 },
  basic: { dev: 5182, preview: 4182 },
  jednotka: { dev: 5183, preview: 4183 },
  griffe: { dev: 5184, preview: 4184 },
  mono: { dev: 5185, preview: 4185 },
  boson: { dev: 5186, preview: 4186 },
  nativa: { dev: 5187, preview: 4187 },
  ohniva: { dev: 5188, preview: 4188 },
  iskra: { dev: 5189, preview: 4189 },
};

export interface ThemeConfigOptions {
  /** Theme name — also the `public/dist/<theme>/` directory and the base path. */
  theme: string;
  /**
   * CSS minification for themes whose stylesheet carries legacy hacks a
   * minifier may drop. Omitted or true keeps every other package unchanged.
   */
  cssMinify?: boolean;
  /** Logical entry key → source path, relative to the package `src/`. */
  inputs: Record<string, string>;
  /**
   * Extra Vite plugins a package needs, e.g. `svelte()`.
   *
   * A plugin is not a bundler: it arrives inside the one config this factory
   * returns, so the target, the manifest, the output directory and the
   * `@layer` strip stay this file's decisions (docs/adr/0001).
   */
  plugins?: PluginOption[];
}

export interface BundleConfigOptions {
  /** Bundle name — also the `public/dist/<bundle>/` directory and the base path. */
  bundle: string;
  /** Logical entry key → source path, relative to the package `src/`. */
  inputs: Record<string, string>;
  /** CSS minification; omitted or true keeps every other package unchanged. */
  cssMinify?: boolean;
  /** Extra Vite plugins; a plugin is not a bundler (docs/adr/0001). */
  plugins?: PluginOption[];
}

/** Shared body: the one place the target, manifest, outDir and strip live. */
function createConfig(options: BundleConfigOptions & {
  server?: { dev: number; preview: number };
}) {
  const { bundle, inputs } = options;
  const singleEntry = Object.keys(inputs).length === 1;

  const input = Object.fromEntries(
    Object.entries(inputs).map(([key, source]) => [
      key,
      resolve(packageDir, bundle, source),
    ]),
  );

  return defineConfig({
    base: `/dist/${bundle}/`,
    publicDir: false,
    appType: 'custom',
    ...(options.server
      ? {
          server: { allowedHosts: true, port: options.server.dev },
          preview: { allowedHosts: true, port: options.server.preview },
        }
      : {}),
    plugins: [...(options.plugins ?? []), stripAtLayerPlugin(resolve(repoRoot, 'public', 'dist', bundle))],
    build: {
      target: 'es2015',
      cssMinify: options.cssMinify ?? true,
      outDir: resolve(repoRoot, 'public', 'dist', bundle),
      emptyOutDir: true,
      manifest: 'manifest.json',
      rollupOptions: {
        input,
        output: {
          // One self-contained file per entry, no shared chunks: a classic
          // `<script defer>` cannot execute ES module imports (Chrome 70).
          // Rolldown only accepts this for a single input, so a second entry
          // relies on DeferredScriptFormatTest for the same guarantee.
          ...(singleEntry ? { codeSplitting: false } : {}),
        },
      },
    },
  });
}

/**
 * Build the Vite config for one theme package.
 *
 * @param options theme name and its entry inputs
 */
export function createThemeConfig(options: ThemeConfigOptions) {
  const { theme } = options;

  if (!(theme in THEME_PORTS)) {
    throw new Error(
      `vite-theme-factory: unknown theme "${theme}" — add it to THEME_PORTS first.`,
    );
  }

  return createConfig({
    ...options,
    bundle: theme,
    server: THEME_PORTS[theme] ?? THEME_PORTS.starter,
  });
}

/**
 * Build the Vite config for one module bundle.
 *
 * The caller is the module that owns the bundle, so there is no theme
 * whitelist and no port pair: a module bundle is served by the application,
 * not by its own dev server. The output directory, target, manifest name and
 * `@layer` strip are still this file's decisions.
 *
 * @param options bundle name and its entry inputs
 */
export function createBundleConfig(options: BundleConfigOptions) {
  return createConfig(options);
}
