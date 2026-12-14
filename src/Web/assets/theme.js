'use strict';

// Loaded before the page is drawn, so that it doesn't flash in the wrong colours
const THEMES = ['system', 'light', 'dark'];

function savedTheme() {
  // Storage can be turned off in the browser
  try { return THEMES.find((theme) => theme === localStorage.getItem('theme')) ?? 'system'; } catch { return 'system'; }
}

function applyTheme(theme) {
  if (theme === 'system') delete document.documentElement.dataset.theme;
  else document.documentElement.dataset.theme = theme;
}

function saveTheme(theme) {
  applyTheme(theme);
  try { localStorage.setItem('theme', theme); } catch { /* Applies until the page is closed */ }
}

applyTheme(savedTheme());
