(() => {
  const one = selector => document.querySelector(selector);
  const rail = one('.rail-toggle');
  if (rail) {
    const reflect = () => rail.setAttribute('aria-expanded', !document.body.classList.contains('rail-small'));
    reflect();
    rail.onclick = () => {
      const compact = document.body.classList.toggle('rail-small');
      reflect();
      try { localStorage.setItem('compactRail', compact ? '1' : '0'); } catch (_) {}
    };
    document.querySelectorAll('.tabos-nav>.tabos-dashboard,.tabos-nav>.tabos-menu>summary').forEach(item => {
      item.title = item.textContent.trim();
      item.setAttribute('aria-label',item.title);
    });
  }
  const alerts = one('.desk-alerts');
  if (alerts) {
    document.addEventListener('click', e => { if (!alerts.contains(e.target)) alerts.open = false; });
    document.addEventListener('keydown', e => {
      if (alerts.open && e.key === 'Escape') {
        alerts.open = false;
        alerts.querySelector('summary').focus();
      }
    });
  }
  const privacy = one(".bank-summary,.mt-metrics,.finance-cards,.entry-totals,.account-amount,.statement-totals,.journal,.statement-table,.report-values") ? one(".privacy-switch") : null;
  const tool = alerts || privacy;
  if (tool?.closest(".tabos-mast-actions") && one("#workspace")) {
    const home = tool.parentElement;
    const anchor = tool.nextSibling;
    const mobile = matchMedia("(max-width:1060px)");
    const place = () => {
      if (mobile.matches) (alerts && one(".studio-page-actions") || one("#workspace")).prepend(tool);
      else home.insertBefore(tool,anchor);
    };
    mobile.addEventListener("change",place);
    place();
  }
  if (privacy) {
    const sync = () => {
      const hidden = document.body.classList.contains('amounts-hidden');
      const label = hidden ? privacy.dataset.show : privacy.dataset.hide;
      privacy.querySelector('span').textContent = label;
      privacy.title = label;
      privacy.setAttribute('aria-label',label);
      privacy.setAttribute('aria-pressed',hidden);
      privacy.hidden = false;
    };
    privacy.onclick = () => {
      const hidden = document.body.classList.toggle('amounts-hidden');
      try { sessionStorage.setItem('hideDashboardAmounts',hidden ? '1' : '0'); } catch (_) {}
      sync();
    };
    window.addEventListener('pageshow', () => {
      try { document.body.classList.toggle('amounts-hidden',sessionStorage.getItem('hideDashboardAmounts') === '1'); } catch (_) {}
      sync();
    });
    sync();
  }
  const all = one('.journal-fold');
  if (!all) return;
  const groups = [];
  const update = () => {
    all.textContent = groups.some(g => g.open) ? all.dataset.collapse : all.dataset.expand;
  };
  document.querySelectorAll('.journal .journal-doc').forEach(doc => {
    const rows = [];
    for (let r=doc.nextElementSibling; r?.classList.contains('journal-line'); r=r.nextElementSibling) rows.push(r);
    if (!rows.length || !doc.cells[2]) return;
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'secondary journal-toggle no-print';
    doc.cells[2].prepend(button);
    const group = { set(open) {
      this.open = open;
      button.textContent = open ? '−' : '+';
      button.setAttribute('aria-expanded',open);
      button.setAttribute('aria-label',(open ? all.dataset.collapse : all.dataset.expand)+' '+doc.cells[1].textContent.trim());
      rows.forEach(r => r.classList.toggle('is-folded', !open));
    }};
    groups.push(group);
    group.set(!doc.closest('[data-mt-ledger]'));
    button.onclick = () => { group.set(!group.open); update(); };
  });
  all.hidden = !groups.length;
  all.onclick = () => {
    const open = !groups.some(g => g.open);
    groups.forEach(g => g.set(open));
    update();
  };
  update();
})();
