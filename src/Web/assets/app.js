'use strict';

const SEVERITIES = ['critical', 'high', 'medium', 'low', 'unknown'];
const MARKS = { critical: 'critical', high: 'serious', medium: 'warning', low: 'unknown', unknown: 'unknown' };
const GIT = {
  clean: ['good', 'clean'],
  dirty: ['warning', 'uncommitted changes'],
  NOT_GIT_REPO: ['critical', 'not in git'],
};

let data = null;
// Paths of projects whose uncommitted files are shown, kept when the page is drawn again
const openFiles = new Set();
let lastText = '';
let timer = 0;
let refreshing = false;
const view = { search: '', filter: 'all', sort: 'severity', descending: true };
// Which vulnerabilities a project's page shows. Starts over on another project's page.
const NO_PICK = { search: '', severity: '', package: '', problem: '' };
let pick = { ...NO_PICK };
let pickPath = '';

/** Text is always set as text and never as HTML, because it comes from projects and advisories. */
function el(tag, attributes = {}, ...children) {
  const node = document.createElement(tag);
  for (const [name, value] of Object.entries(attributes)) {
    if (name.startsWith('on')) node.addEventListener(name.slice(2), value);
    else if (value === true) node.setAttribute(name, '');
    else if (value !== false && value != null) node.setAttribute(name, value);
  }
  node.append(...children.filter((child) => child != null));
  return node;
}

const mark = (kind, text) => el('span', { class: `mark mark-${kind}` }, text);
const muted = (text) => el('span', { class: 'muted' }, text);
const plural = (count, word) => `${count} ${word}${count === 1 ? '' : 's'}`;

// Blocklists such as malware are not a severity, and worse than all of them
const severityMark = (severity) => mark(MARKS[severity] ?? 'critical', severity);

const findings = (project) => project.vulnerabilities?.findings ?? [];
const npmFindings = (project) => project.npm?.findings ?? [];
// Blocklists such as malware are not a severity, and come first
const rank = (severity) => SEVERITIES.indexOf(severity);
/** Composer and npm together, most severe first */
const allFindings = (project) => [...findings(project), ...npmFindings(project)]
  .sort((a, b) => rank(a.severity) - rank(b.severity));
const isChecking = (project) => !project.vulnerabilities || Boolean(project.npm?.checking);
const hasError = (project) => Boolean(project.vulnerabilities?.error || project.npm?.error);
const outdated = (project) => project.outdated?.packages ?? [];
const packagesOf = (list) => new Set(list.map((finding) => finding.package)).size;

/** Higher is worse. Projects that could not be checked come right after the vulnerable ones. */
function risk(project) {
  const worst = allFindings(project)[0];
  if (worst) return (SEVERITIES.length - rank(worst.severity)) * 1000 + packagesOf(allFindings(project));
  if (hasError(project)) return 1;
  return isChecking(project) ? -1 : 0;
}

const DAY = 86400000;

/** Such as "3 months ago", or null without a date */
function since(date) {
  if (!date) return null;
  const days = Math.max(0, Math.floor((Date.now() - new Date(date)) / DAY));
  if (days === 0) return 'today';
  if (days === 1) return 'yesterday';
  if (days < 14) return `${days} days ago`;
  if (days < 60) return `${Math.floor(days / 7)} weeks ago`;
  if (days < 730) return `${Math.floor(days / 30)} months ago`;
  return `${Math.floor(days / 365)} years ago`;
}

/** The relative date, with the exact one on hover */
function dateCell(date, empty = '–') {
  return date ? el('time', { datetime: date, title: new Date(date).toLocaleString() }, since(date)) : muted(empty);
}

const STATES = { changed: 'changed', new: 'new', deleted: 'deleted', conflict: 'conflict' };

function fileList(files) {
  return el('ul', { class: 'files' }, ...files.map((file) => el('li', {},
    el('span', { class: `state state-${STATES[file.state] ?? 'changed'}` }, file.state), file.path)));
}

/** Uncommitted changes open a list of their files, in a row below the project */
function gitCell(project) {
  const files = project.uncommitted ?? [];
  if (project.git !== 'dirty' || !files.length) return mark(...GIT[project.git]);

  const open = openFiles.has(project.path);
  return el('button', {
    type: 'button',
    class: 'files-toggle',
    'aria-expanded': String(open),
    'aria-controls': `files-${project.path}`,
    title: open ? 'Hide the files' : 'Show the files',
    onclick: () => {
      if (open) openFiles.delete(project.path); else openFiles.add(project.path);
      render();
    },
  }, mark('warning', `uncommitted changes (${files.length})`));
}

/** "pull request #27", or the branch when Orchard did not note a pull request */
function pendingName(update) {
  const number = update.pull_request?.match(/\/pull\/(\d+)/)?.[1];
  return number ? `pull request #${number}` : update.branch;
}

function pendingLink(update) {
  const name = pendingName(update);
  return update.pull_request ? el('a', { href: update.pull_request, target: '_blank', rel: 'noopener' }, name) : el('code', {}, name);
}

/** Under the git state in the list: the newest update that waits to be merged */
function pendingLine(project) {
  const update = project.pending?.[0];
  if (!update) return null;
  return el('div', { class: 'small pending' }, mark('pending', 'update waiting in '), pendingLink(update));
}

/** At the top of a project's page, because its checks still show the state before the update */
function pendingNotice(project) {
  const updates = project.pending ?? [];
  if (!updates.length) return [];
  const [update] = updates;
  const older = updates.length - 1;
  const more = older === 1 ? ' An older update branch waits too.' : older > 1 ? ` ${older} older update branches wait too.` : '';
  return [el('div', { class: 'card notice pending-notice' },
    el('p', {}, el('strong', {}, 'An update is waiting in '), pendingLink(update), el('strong', {}, '.'),
      ' ', since(update.date) ? `Orchard made it ${since(update.date)}.` : ''),
    el('p', { class: 'muted' }, 'The checks below show the branch you have checked out, without the update. Merge it and pull, and they show the result.' + more))];
}

const SORTS = {
  name: (a, b) => a.name.localeCompare(b.name),
  laravel: (a, b) => (a.laravel ?? '').localeCompare(b.laravel ?? '', undefined, { numeric: true }),
  git: (a, b) => a.git.localeCompare(b.git) || (a.uncommitted?.length ?? 0) - (b.uncommitted?.length ?? 0),
  // Never updated counts as the oldest
  updated: (a, b) => (a.updated ? Date.parse(a.updated) : 0) - (b.updated ? Date.parse(b.updated) : 0),
  outdated: (a, b) => outdated(a).length - outdated(b).length,
  severity: (a, b) => risk(a) - risk(b),
};

/** Laravel and PHP versions without security fixes, now or soon */
const unsupported = (project) => Object.values(project.support ?? {})
  .filter((support) => support && (support.state === 'ended' || support.ends_soon));

function supportMark(support) {
  if (!support) return null;
  if (support.state === 'ended') return mark('critical', 'no security fixes');
  if (support.state === 'security' || support.ends_soon) return mark('warning', 'security fixes only');
  return null;
}

/** The version, with a mark if it gets no fixes, or only security fixes */
function laravelCell(project) {
  const support = supportMark(project.support?.laravel);
  return el('div', {}, project.laravel ?? '–', support ? el('div', { class: 'small' }, support) : null);
}

function supportFact(version, support) {
  if (!support) return version;
  const lowest = support.basis === 'lowest version allowed' ? ' (the lowest version composer.json allows)' : '';
  return el('span', {}, version, el('div', { class: 'small muted' }, `${support.summary.charAt(0).toUpperCase()}${support.summary.slice(1)}${lowest}`));
}

const FILTERS = {
  all: ['All projects', () => true],
  vulnerable: ['Vulnerable', (project) => allFindings(project).length > 0],
  outdated: ['Outdated', (project) => outdated(project).length > 0],
  uncommitted: ['Uncommitted changes', (project) => project.git === 'dirty'],
  pending: ['Update waiting to be merged', (project) => (project.pending ?? []).length > 0],
  unsupported: ['Laravel or PHP without security fixes', (project) => unsupported(project).length > 0],
  unknown: ['Could not be checked', (project) => hasError(project) || Boolean(project.outdated?.error)],
};

function outdatedCell(project) {
  if (!project.outdated) return muted('checking…');
  if (project.outdated.error) return mark('unknown', 'unknown');
  return outdated(project).length ? String(outdated(project).length) : muted('none');
}

/** Composer and npm together. Known findings are shown even while the other check runs. */
function severityCell(project) {
  const all = allFindings(project);
  if (all.length) {
    const worst = severityMark(all[0].severity);
    worst.append(`, ${plural(packagesOf(all), 'package')}`);
    return worst;
  }
  if (isChecking(project)) return muted('checking…');
  if (hasError(project)) return mark('unknown', 'unknown');
  return mark('good', 'none known');
}

function vulnerabilityTable(list) {
  return table(['Severity', 'Package', 'Problem'], list.map((finding) => [
    severityMark(finding.severity),
    el('div', {}, finding.package, el('div', { class: 'muted small version' }, finding.version ?? '')),
    advisory(finding),
  ]));
}

const isPicking = () => Object.values(pick).some((value) => value.trim() !== '');

/** Every word has to be there, in any order */
const hasWords = (text, words) => words.toLowerCase().split(/\s+/).every((word) => text.toLowerCase().includes(word));

function isPicked(finding) {
  const problem = `${finding.title} ${finding.id ?? ''}`;
  return (!pick.severity || finding.severity === pick.severity)
    && (!pick.package || finding.package === pick.package)
    && hasWords(problem, pick.problem.trim())
    && hasWords(`${finding.severity} ${finding.package} ${finding.version ?? ''} ${problem}`, pick.search.trim());
}

/** The vulnerabilities that match, or a line that says none of them does */
function pickedTable(list) {
  const picked = list.filter(isPicked);
  return picked.length ? vulnerabilityTable(picked) : el('p', { class: 'empty' }, 'No vulnerability matches.');
}

/** The vulnerable packages, with filters for Composer and npm together */
function vulnerabilitySections(project) {
  const all = allFindings(project);
  const sections = () => [
    el('h3', {}, 'Vulnerable Composer packages'),
    card(project.vulnerabilities, findings(project).length, 'No known vulnerabilities.', () => pickedTable(findings(project))),
    ...npmSection(project),
  ];
  // Stays during a new check, when there are no results for a moment
  if (all.length < 2 && !isPicking()) return sections();

  const results = el('div', {}, ...sections());
  const count = el('span', { class: 'muted', role: 'status' });
  const clear = el('button', { type: 'button', id: 'pick-clear', onclick: () => { pick = { ...NO_PICK }; render(); document.getElementById('pick-search')?.focus(); } }, 'Clear');
  const showCount = () => {
    count.textContent = isPicking() && all.length ? `${all.filter(isPicked).length} of ${all.length}` : '';
    clear.hidden = !isPicking();
  };
  const change = (name) => (event) => {
    pick[name] = event.target.value;
    results.replaceChildren(...sections());
    showCount();
  };
  const input = (name, label) => el('input', {
    type: 'search', id: `pick-${name}`, placeholder: label, 'aria-label': label, value: pick[name], oninput: change(name),
  });
  // Keeps the chosen value, even if a new check no longer finds it
  const select = (name, label, values) => el('select', { id: `pick-${name}`, 'aria-label': label, onchange: change(name) },
    el('option', { value: '' }, label),
    ...[...new Set([...values, pick[name]])].filter(Boolean).map((value) => el('option', { value, selected: value === pick[name] },
      `${value} (${all.filter((finding) => finding[name] === value).length})`)));

  showCount();
  return [
    el('div', { class: 'filters picks', role: 'search', 'aria-label': 'Vulnerabilities' },
      input('search', 'Search vulnerabilities'),
      select('severity', 'All severities', all.map((finding) => finding.severity)),
      select('package', 'All packages', all.map((finding) => finding.package).sort((a, b) => a.localeCompare(b))),
      input('problem', 'Problem or CVE'),
      count, clear),
    results,
  ];
}

function npmSection(project) {
  const npm = project.npm;
  if (!npm) return [];
  const heading = el('h3', {}, 'Vulnerable npm packages');
  if (npm.not_checked) {
    const text = npm.not_checked.charAt(0).toUpperCase() + npm.not_checked.slice(1);
    return [heading, el('div', { class: 'card' }, el('p', { class: 'empty' }, text))];
  }
  return [
    heading,
    card(npm.checking ? null : npm, npmFindings(project).length, 'No known vulnerabilities.', () => pickedTable(npmFindings(project))),
    ...(npmFindings(project).length
      ? [el('p', { class: 'muted small' }, 'Orchard updates Composer packages only. Fix these with "npm audit fix" in the project.')]
      : []),
  ];
}

function tiles() {
  const count = (name) => data.projects.filter(FILTERS[name][1]).length;
  return el('dl', { class: 'tiles' }, ...[
    ['Projects', data.projects.length],
    ['With known vulnerabilities', count('vulnerable')],
    ['With outdated packages', count('outdated')],
    ['With uncommitted changes', count('uncommitted')],
  ].map(([label, value]) => el('div', {}, el('dt', {}, label), el('dd', {}, String(value)))));
}

function sortHeader(key, label) {
  const active = view.sort === key;
  const sort = () => {
    view.descending = active ? !view.descending : key === 'outdated' || key === 'severity';
    view.sort = key;
    render();
  };
  return el(
    'th',
    { scope: 'col', 'aria-sort': active ? (view.descending ? 'descending' : 'ascending') : null },
    el('button', { type: 'button', id: `sort-${key}`, onclick: sort }, label + (active ? (view.descending ? ' ↓' : ' ↑') : '')),
  );
}

function projectRows() {
  const search = view.search.toLowerCase();
  const direction = view.descending ? -1 : 1;
  const projects = data.projects
    .filter((project) => project.name.toLowerCase().includes(search) && FILTERS[view.filter][1](project))
    .sort((a, b) => direction * SORTS[view.sort](a, b) || SORTS.name(a, b));

  if (!projects.length) {
    return [el('tr', {}, el('td', { colspan: 6, class: 'muted' }, 'No project matches.'))];
  }

  return projects.flatMap((project) => [el('tr', {},
    el('td', {},
      el('a', { class: 'project', id: `project-${project.path}`, href: '#' + encodeURIComponent(project.path) }, project.name),
      el('div', { class: 'muted small' }, project.path)),
    el('td', { class: 'nowrap version' }, laravelCell(project)),
    el('td', { class: 'git' }, gitCell(project), pendingLine(project)),
    el('td', { class: 'nowrap' }, dateCell(project.updated, 'never')),
    el('td', { class: 'nowrap number' }, outdatedCell(project)),
    el('td', { class: 'nowrap number' }, severityCell(project))),
  ...(openFiles.has(project.path) && project.uncommitted?.length ? [
    el('tr', { class: 'files-row', id: `files-${project.path}` },
      el('td', { colspan: 6 }, fileList(project.uncommitted))),
  ] : [])]);
}

function nothingFound() {
  return el('div', { class: 'card notice' },
    el('h2', {}, 'No Laravel projects found'),
    el('p', {}, data.recursive
      ? 'Orchard looked in this folder and everything below it:'
      : 'Orchard looked in this folder and the folders directly inside it:'),
    el('pre', {}, data.path),
    el('p', {}, 'If your projects are somewhere else, stop Orchard with Ctrl+C and start it with their folder:'),
    el('pre', {}, 'orchard serve --path=path/to/your/projects'),
    data.recursive ? null : el('p', { class: 'muted' }, 'Add --recursive if they are deeper inside it.'));
}

function listView() {
  if (!data.projects.length) return [nothingFound()];

  const body = el('tbody', {}, ...projectRows());
  return [
    tiles(),
    el('div', { class: 'filters' },
      el('input', {
        type: 'search', id: 'search', placeholder: 'Find a project', 'aria-label': 'Find a project', value: view.search,
        oninput: (event) => { view.search = event.target.value; body.replaceChildren(...projectRows()); },
      }),
      el('select', { id: 'filter', 'aria-label': 'Show', onchange: (event) => { view.filter = event.target.value; render(); } },
        ...Object.entries(FILTERS).map(([key, [label]]) => el('option', { value: key, selected: key === view.filter }, label)))),
    el('div', { class: 'card' }, el('table', {},
      el('thead', {}, el('tr', {},
        sortHeader('name', 'Project'), sortHeader('laravel', 'Laravel'), sortHeader('git', 'Git'),
        sortHeader('updated', 'Packages updated'), sortHeader('outdated', 'Outdated packages'), sortHeader('severity', 'Vulnerabilities'))),
      body)),
  ];
}

function card(result, count, empty, table) {
  if (!result) return el('div', { class: 'card' }, el('p', { class: 'empty' }, 'Checking…'));
  if (result.error) return el('div', { class: 'card' }, el('pre', {}, result.error));
  return el('div', { class: 'card' }, count ? table() : el('p', { class: 'empty' }, empty));
}

function table(columns, rows) {
  return el('table', {},
    el('thead', {}, el('tr', {}, ...columns.map((column) => el('th', { scope: 'col' }, column)))),
    el('tbody', {}, ...rows.map((cells) => el('tr', {}, ...cells.map((cell) => el('td', {}, cell))))));
}

function advisory(finding) {
  // Anything else, such as a javascript: address, is shown without a link
  const link = /^https?:\/\//i.test(finding.link ?? '')
    ? el('a', { href: finding.link, target: '_blank', rel: 'noopener noreferrer' }, finding.id ?? 'Details')
    : muted(finding.id ?? '');
  return el('div', {}, finding.title, el('div', { class: 'small' }, link));
}

function detailView(project) {
  const abandoned = project.vulnerabilities?.abandoned ?? [];
  const version = (text) => el('span', { class: 'version' }, text ?? '–');
  return [
    el('a', { href: '#', id: 'back' }, '← All projects'),
    el('h2', {}, project.name),
    el('div', { class: 'muted small' }, project.path),
    ...pendingNotice(project),
    el('dl', { class: 'facts' },
      ...[
        ['Laravel', supportFact(project.laravel ?? '–', project.support?.laravel)],
        ['PHP', supportFact(project.php ?? '–', project.support?.php)],
        ['Git', project.git === 'dirty' && project.uncommitted?.length
          ? mark('warning', `uncommitted changes (${project.uncommitted.length})`)
          : mark(...GIT[project.git])],
        ['Last commit', dateCell(project.last_commit)],
        ['Packages updated', dateCell(project.updated, 'never')],
      ]
        .map(([label, value]) => el('div', {}, el('dt', {}, label), el('dd', {}, value)))),
    ...((project.uncommitted ?? []).length ? [
      el('h3', {}, `Uncommitted files (${project.uncommitted.length})`),
      el('div', { class: 'card' }, fileList(project.uncommitted)),
    ] : []),
    ...vulnerabilitySections(project),
    el('h3', {}, 'Outdated packages'),
    card(project.outdated, outdated(project).length, 'Everything is up to date.', () => table(
      ['Package', 'Installed', 'Latest', ''],
      outdated(project).map((item) => [
        item.name, version(item.version), version(item.latest),
        item.in_range ? '' : muted('outside your version constraint'),
      ]))),
    ...(abandoned.length ? [
      el('h3', {}, 'Abandoned packages'),
      el('div', { class: 'card' }, table(['Package', 'Suggested replacement'],
        abandoned.map((item) => [item.package, item.replacement ?? muted('none')]))),
    ] : []),
  ];
}

function selectedProject() {
  let path = '';
  try { path = decodeURIComponent(location.hash.slice(1)); } catch { /* Not one of our links */ }
  return data.projects.find((project) => project.path === path);
}

function render() {
  if (!data) return;

  const time = new Date(data.checked_at * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
  document.getElementById('status').textContent = data.remaining
    ? `Checking, ${plural(data.remaining, 'check')} left…`
    : `Checked at ${time}`;
  renderButton();

  const main = document.getElementById('main');
  const project = selectedProject();
  const focused = main.contains(document.activeElement) ? document.activeElement : null;
  const caret = focused?.type === 'search' ? focused.selectionStart : null;

  if (project && project.path !== pickPath) {
    pick = { ...NO_PICK };
    pickPath = project.path;
  }

  document.title = project ? `${project.name} – Orchard` : 'Orchard';
  main.replaceChildren(...(project ? detailView(project) : listView()));

  // New results arrive while the page is in use
  const replacement = focused?.id ? document.getElementById(focused.id) : null;
  replacement?.focus({ preventScroll: true });
  if (caret !== null) replacement?.setSelectionRange(caret, caret);
}

function renderButton() {
  const busy = refreshing || data?.remaining > 0;
  const button = document.getElementById('refresh');
  button.disabled = busy;
  button.textContent = busy ? 'Checking…' : 'Check again';
}

async function load() {
  clearTimeout(timer);
  const problem = document.getElementById('problem');
  try {
    const response = await fetch('/data.json');
    if (!response.ok) throw new Error(response.statusText);
    const text = await response.text();
    if (text !== lastText) {
      lastText = text;
      const received = JSON.parse(text);
      // Orchard was started again, perhaps as a newer version with another page
      if (data && data.instance !== received.instance) {
        location.reload();
        return;
      }
      data = received;
      render();
    }
    problem.hidden = true;
  } catch {
    problem.textContent = 'Orchard is not answering. Start it again with "orchard serve". Until then, this page shows the last known state.';
    problem.hidden = false;
  }
  timer = setTimeout(load, data?.remaining ? 1000 : 10000);
}

window.addEventListener('hashchange', () => { render(); window.scrollTo(0, 0); });
document.getElementById('refresh').addEventListener('click', async () => {
  refreshing = true;
  renderButton();
  // Can be over in an instant, which would look as if nothing had happened
  const visible = new Promise((resolve) => { setTimeout(resolve, 500); });
  try { await fetch('/refresh', { method: 'POST', headers: { 'X-Orchard': '1' } }); } catch { /* Shown by load() */ }
  await load();
  await visible;
  refreshing = false;
  renderButton();
});

const theme = document.getElementById('theme');
theme.value = savedTheme();
theme.addEventListener('change', () => saveTheme(theme.value));
load();
