/* Workspace productivity. No financial record is stored locally or posted automatically. */
(() => {
  'use strict';
  const dialog = document.getElementById('workspace-command');
  const trigger = document.querySelector('[data-workspace-command]');
  if (dialog && trigger && typeof dialog.showModal === 'function') {
    const form = dialog.querySelector('form'), field = dialog.querySelector('#workspace-query');
    const shortcuts = [...dialog.querySelectorAll('[data-command]')];
    const shortcutGroup = dialog.querySelector('#command-shortcuts');
    const remote = dialog.querySelector('#command-remote'), status = dialog.querySelector('#command-status');
    let timer, controller, requestNumber = 0;
    const normalize = value => value.trim().toLocaleLowerCase().normalize('NFKD').replace(/[\u064B-\u065F\u0670]/g, '');
    const stop = () => {
      clearTimeout(timer);
      controller?.abort();
      requestNumber++;
    };
    const reset = () => {
      stop(); field.value = ''; remote.replaceChildren(); status.textContent = '';
      shortcuts.forEach((link, index) => { link.hidden = index >= 6; });
      shortcutGroup.hidden = false;
    };
    const open = () => {
      if (!dialog.open) {
        reset(); dialog.showModal(); field.focus();
      }
    };
    trigger.addEventListener('click', open);
    dialog.querySelector('[data-command-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', e => {
      if (e.target === dialog) dialog.close();
    });
    dialog.addEventListener('close', () => {
      reset(); trigger.focus();
    });
    document.addEventListener('keydown', e => {
      if ((e.ctrlKey || e.metaKey) && !e.altKey && e.key.toLowerCase() === 'k') {
        e.preventDefault(); dialog.open ? dialog.close() : open();
      }
    });

    function renderResults(items) {
      remote.replaceChildren();
      for (const kind of ['accounts','documents']) {
        const related = items.filter(item => item.group === kind);
        if (!related.length) continue;
        const section = document.createElement('section'); section.className = 'command-group';
        const header = document.createElement('h3');
        header.textContent = kind === 'accounts' ? dialog.dataset.accountLabel : dialog.dataset.documentLabel;
        section.append(header);
        for (const item of related) {
          let url;
          try { url = new URL(item.url, window.location.origin); } catch (_) { continue; }
          if (url.origin !== window.location.origin || !['http:','https:'].includes(url.protocol)) continue;
          const a = document.createElement('a'); a.href = url.href; a.dataset.commandResult = '1';
          const label = document.createElement('b'); label.textContent = item.title;
          const detail = document.createElement('small'); detail.textContent = item.detail;
          const block = document.createElement('div'); block.append(label,detail);
          const mark = document.createElement('span'); mark.className = kind === 'accounts' ? 'command-account-icon' : 'command-document-icon'; mark.textContent = kind === 'accounts' ? '◫' : '№'; mark.setAttribute('aria-hidden','true');
          a.append(mark,block); section.append(a);
        }
        remote.append(section);
      }
    }
    const search = () => {
      stop(); const raw = field.value.trim(), term = normalize(raw), number = requestNumber;
      remote.replaceChildren(); status.textContent = '';
      let matches = 0;
      shortcuts.forEach((link, index) => {
        const hit = term ? normalize(link.textContent+' '+link.dataset.alias).includes(term) : index < 6;
        link.hidden = !hit; if (hit) matches++;
      });
      shortcutGroup.hidden = matches === 0;
      if ([...raw].length < 2) return;
      status.textContent = dialog.dataset.searching;
      timer = setTimeout(async () => {
        controller = new AbortController();
        try {
          const body = new URLSearchParams({_token:form.elements._token.value,q:raw});
          const result = await fetch(dialog.dataset.resultUrl,{
            method:'POST',body,credentials:'same-origin',cache:'no-store',signal:controller.signal,
            headers:{'Accept':'application/json'}
          });
          if (!result.ok || !result.headers.get('content-type')?.includes('application/json')) throw Error('Search unavailable');
          const data = await result.json();
          if (!dialog.open || number !== requestNumber || raw !== field.value.trim()) return;
          renderResults(Array.isArray(data.items)?data.items:[]);
          status.textContent = data.items?.length ? '' : dialog.dataset.noResults;
        } catch (e) {
          if (e.name !== 'AbortError' && number === requestNumber && dialog.open) status.textContent = dialog.dataset.error;
        }
      },180);
    };
    field.addEventListener('input',search);
    const visible = () => [...dialog.querySelectorAll('a[data-command],a[data-command-result]')].filter(link=>!link.hidden && link.getClientRects().length);
    form.addEventListener('submit', e => { e.preventDefault(); visible()[0]?.click(); });
    dialog.addEventListener('keydown', e => {
      if (!['ArrowDown','ArrowUp'].includes(e.key)) return;
      const links = visible(), i = links.indexOf(document.activeElement);
      if (document.activeElement !== field && i < 0) return;
      if (!links.length) return;
      e.preventDefault();
      if (e.key === 'ArrowUp' && i <= 0) field.focus();
      else links[(i+(e.key==='ArrowDown'?1:-1)+links.length)%links.length].focus();
    });
    reset();
  }

  // Copy the saved reference. Never copy data without the user's click.
  const copy = document.querySelector('[data-copy-reference]');
  if (copy) {
    copy.addEventListener('click', async () => {
      const value = copy.dataset.copyReference;
      let ok = false;
      try { await navigator.clipboard.writeText(value); ok = true; } catch (_) {
        const fallback = document.createElement('textarea');
        fallback.value=value; fallback.setAttribute('readonly',''); fallback.style.position='fixed'; fallback.style.opacity='0'; document.body.append(fallback);
        fallback.select(); try { ok=document.execCommand('copy'); } catch (_) {} finally { fallback.remove(); copy.focus(); }
      }
      const status = document.querySelector('.copy-status');
      if (status) {
        status.hidden=false;status.textContent=ok?copy.dataset.copied:copy.dataset.copyFailed;
      }
    });
  }

  // Account name filtering happens on the existing scoped list, not by showing unrelated accounts.
  const directory = document.querySelector('#directory-query');
  if (directory) {
    const rows = [...document.querySelectorAll('#chart-of-accounts .work-account')];
    const count = document.querySelector('.directory-count');
    directory.addEventListener('input', () => {
      const query=directory.value.trim().toLocaleLowerCase(); let n=0;
      rows.forEach(row=>{const match=row.textContent.toLocaleLowerCase().includes(query);row.hidden=!match;if(match)n++;});
      if(count)count.textContent=query?n+' / '+rows.length:'';
      document.querySelectorAll('#chart-of-accounts .work-directory').forEach(group=>{
        const badge=group.querySelector('.record-count bdi');
        if(badge)badge.textContent=[...group.querySelectorAll('.work-account')].filter(row=>!row.hidden).length;
      });
    });
  }

  // Warn only after a real edit and only when leaving; a valid submit is never interrupted.
  const entry = document.querySelector('form.entry-form,form.linked-payment-form');
  if (entry) {
    const warn=e=>{e.preventDefault();e.returnValue='';};
    let dirty=false;
    const change=e=>{
      if (!e.isTrusted || dirty || !e.target.matches('input:not([type=hidden]),textarea,select')) return;
      dirty=true;window.addEventListener('beforeunload',warn);
    };
    entry.addEventListener('input',change);entry.addEventListener('change',change);
    entry.addEventListener('submit',e=>{
      if(!e.defaultPrevented){dirty=false;window.removeEventListener('beforeunload',warn);}
    });
    document.addEventListener('keydown',e=>{
      if(!((e.ctrlKey||e.metaKey)&&!e.altKey&&e.key==='Enter')||dialog?.open) return;
      const preview=entry.querySelector('button[name="mode"][value="preview"]');
      if(!preview||preview.hidden||preview.disabled||!preview.getClientRects().length||entry.getAttribute('aria-busy')==='true')return;
      e.preventDefault();entry.requestSubmit(preview);
    });
  }
})();
