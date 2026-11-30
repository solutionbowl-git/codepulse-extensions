// What a Shopify project looks like on disk, and the few extra things we refuse to upload
// from one.
//
// Two shapes reach us:
//   theme  — the directory `shopify theme pull` writes: layout/, templates/, sections/,
//            snippets/, assets/, config/, locales/
//   app    — a Shopify app repository: ordinary Node/Remix source, plus shopify.app.toml
'use strict';

const fs = require('fs');
const path = require('path');

const THEME_MARKERS = ['layout/theme.liquid', 'config/settings_schema.json'];
const APP_MARKERS = ['shopify.app.toml', 'shopify.web.toml'];

/**
 * Extra exclusions on top of the shared rules, as gitignore-syntax patterns.
 *
 * `config/settings_data.json` is the merchant's saved theme settings, not theme code. It
 * carries whatever the merchant typed into the theme editor — which, in the wild, includes
 * third-party API keys, tracking ids and pasted script tags. The analysis does not need it,
 * so it does not go.
 */
const THEME_EXCLUDES = [
  'config/settings_data.json',
  '.shopify/',
  '.shopifyignore',
  // Compiled theme bundles: generated from the source we are already sending.
  'assets/*.min.js',
  'assets/*.min.css',
  'assets/*.bundle.js',
  'assets/*.map',
];

const APP_EXCLUDES = [
  '.shopify/',
  'extensions/*/dist/',
  // The CLI writes a local, machine-specific copy next to the real config.
  'shopify.app.*.toml',
];

/**
 * Work out what kind of Shopify project a directory holds.
 *
 * @param {string} root
 * @returns {{ type: 'theme'|'app'|'unknown', excludes: string[], name: string }}
 */
function detect(root) {
  const exists = (rel) => fs.existsSync(path.join(root, rel));

  if (THEME_MARKERS.some(exists)) {
    return { type: 'theme', excludes: THEME_EXCLUDES, name: themeName(root) || path.basename(path.resolve(root)) };
  }
  if (APP_MARKERS.some(exists)) {
    return { type: 'app', excludes: APP_EXCLUDES, name: appName(root) || path.basename(path.resolve(root)) };
  }
  // Still scannable — it is just ordinary source — but say so rather than guessing.
  return { type: 'unknown', excludes: [], name: path.basename(path.resolve(root)) };
}

/** The theme's own name, from its settings schema. */
function themeName(root) {
  try {
    const schema = JSON.parse(fs.readFileSync(path.join(root, 'config', 'settings_schema.json'), 'utf8'));
    const info = Array.isArray(schema) ? schema.find((s) => s && s.name === 'theme_info') : null;
    return info && info.theme_name ? String(info.theme_name) : null;
  } catch {
    return null;
  }
}

/** The app's name, from shopify.app.toml — read as text, so no TOML parser is needed. */
function appName(root) {
  for (const file of APP_MARKERS) {
    try {
      const text = fs.readFileSync(path.join(root, file), 'utf8');
      const match = text.match(/^\s*name\s*=\s*"([^"]+)"/m);
      if (match) return match[1];
    } catch {
      /* next marker */
    }
  }
  return null;
}

module.exports = { detect, THEME_EXCLUDES, APP_EXCLUDES, THEME_MARKERS, APP_MARKERS };
