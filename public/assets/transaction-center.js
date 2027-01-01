(() => {
  const root = document.querySelector('[data-tasks]');
  const search = document.querySelector('#tc-search');
  if (!root || !search) return;
  const rows = [...root.querySelectorAll('.tc-row')];
  const cards = [...root.querySelectorAll('.tc-card')];
  const views = [...root.querySelectorAll('[data-view]')];
  const status = root.querySelector('[role=status]');
  const prefix = 'accounting-tasks:' + root.dataset.tasks + ':';
  const keys = new Set(rows.map(row => row.dataset.key));
  function read(name) {
    try {
      return JSON.parse(localStorage.getItem(prefix + name) || '[]').filter(key => keys.has(key));
    } catch { return []; }
  }
  function save(name, values) {
    try { localStorage.setItem(prefix + name, JSON.stringify(values)); } catch { /* Session only. */ }
  }
  const normalize = value => value.toLowerCase().replace(/[أإآ]/g, 'ا').replace(/[ً-ْـ]/g, '');
  const terms = rows.map(row => normalize([row.closest('section').querySelector('h3').textContent,
    row.querySelector('a').textContent, row.dataset.search,
    root.querySelector('.tc-quick [data-task="' + row.dataset.key + '"]')?.textContent || ''].join(' ')));
  let view = 'all', pins = new Set(read('pins')), recent = read('recent');
  function render() {
    const words = normalize(search.value.trim()).split(/\s+/);
    views.forEach(button => button.setAttribute('aria-pressed', button.dataset.view === view));
    root.dataset.mode = view;
    rows.forEach((row, i) => {
      const key = row.dataset.key;
      const pinned = pins.has(key);
      row.hidden = (view === 'pins' && !pinned) || (view === 'recent' && !recent.includes(key))
        || !words.every(word => terms[i].includes(word));
      row.style.order = view === 'recent' ? recent.indexOf(key) : '';
      row.querySelector('button').setAttribute('aria-pressed', pinned);
      row.querySelector('span').textContent = pinned ? '★' : '☆';
    });
    cards.forEach(card => card.hidden = !card.querySelector('.tc-row:not([hidden])'));
    status.hidden = rows.some(row => !row.hidden);
    status.textContent = status.hidden ? '' : status.dataset[search.value.trim() ? 'empty' : view] || status.dataset.empty;
  }
  root.addEventListener('click', event => {
    const link = event.target.closest('a[data-task]');
    if (link) {
      recent = [link.dataset.task, ...recent.filter(key => key !== link.dataset.task)].slice(0, 8);
      save('recent', recent);
      return;
    }
    const button = event.target.closest('button');
    if (!button) return;
    if (button.dataset.view) {
      view = button.dataset.view;
      search.value = '';
    } else {
      const key = button.closest('.tc-row').dataset.key;
      if (pins.has(key)) pins.delete(key); else pins.add(key);
      save('pins', [...pins]);
    }
    render();
  });
  search.addEventListener('input', render);
  search.addEventListener('keydown', event => {
    if (event.key === 'Escape') { search.value = ''; render(); search.blur(); }
    if (event.key === 'Enter' && !event.isComposing) {
      const matches = rows.filter(row => !row.hidden);
      if (matches.length === 1) matches[0].querySelector('a').click();
    }
  });
  document.addEventListener('keydown', event => {
    if (event.key === '/' && !event.ctrlKey && !event.altKey && !event.metaKey &&
        !event.target.closest('input,textarea,select,[contenteditable]') && !document.querySelector('dialog[open]')) {
      event.preventDefault();
      search.focus();
    }
  });
  search.closest('label').hidden = false;
  root.querySelector('.tc-tabs').hidden = false;
  rows.forEach(row => row.querySelector('button').hidden = false);
  render();
})();
