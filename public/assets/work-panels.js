(() => {
  const one = selector => document.querySelector(selector);
  const directory = one('[data-directory]');
  if (directory) {
    const search = directory.querySelector('input[type=search]');
    const [currency,status] = directory.querySelectorAll('select');
    const rows = [...directory.querySelectorAll('tr[data-key]')];
    const count = one('[data-low-count]');
    function refresh() {
      let visible = 0, lowCount = 0;
      for (const row of rows) {
        const d = row.dataset;
        const min = row.querySelector('[data-min]');
        let low = false;
        if (min) {
          low = min.validity.valid && min.valueAsNumber > 0 &&
            (d.status === 'We owe' || Number(d.amount) < Math.round(min.valueAsNumber/Number(min.step)));
          row.querySelector('[data-saved]').textContent=min.value;
          row.querySelector('[data-low]').hidden = !low;
          row.querySelector('.mt-tag').hidden = low && d.status==='Available';
          if (low) lowCount++;
        }
        row.hidden = !row.cells[0].textContent.toLowerCase().includes(search.value.trim().toLowerCase())
          || (currency.value && currency.value!==d.currency)
          || (status.value==='low' ? !low : status.value==='late' ? d.late!=='1' : status.value && status.value!==d.status);
        if (!row.hidden) visible++;
      }
      if (count) count.textContent = lowCount;
      directory.querySelector('[data-shown]').textContent = visible+' / '+rows.length;
      directory.querySelector('[data-empty]').hidden = visible>0;
    }
    rows.forEach(row => {
      const input = row.querySelector('[data-min]');
      if (!input) return;
      const key = ['mt-min',directory.dataset.directory,row.dataset.key,row.dataset.currency].join(':');
      try { input.value=localStorage.getItem(key)||''; } catch {}
      input.onchange = () => {
        if (!input.reportValidity()) return;
        try { localStorage.setItem(key,input.value); } catch { input.value=''; }
        refresh();
      };
    });
    search.oninput=currency.onchange=status.onchange=refresh;
    refresh();
  }
  const settings = one('[data-settings-search]');
  if (settings) {
    settings.oninput = () => {
      const term=settings.value.trim().toLowerCase();
      let shown=false;
      for (const group of document.querySelectorAll('.mt-settings section')) {
        const heading=group.querySelector('h2').textContent.toLowerCase();
        for (const link of group.querySelectorAll('a')) {
          link.hidden=!(heading+' '+link.textContent.toLowerCase()).includes(term);
        }
        group.hidden=!group.querySelector('a:not([hidden])');
        if (!group.hidden) shown=true;
      }
      one('[data-none]').hidden=shown;
    };
    document.querySelectorAll('[data-backup]').forEach(a=>a.onclick=()=>{ one('#database-backup').open=true; });
  }
  const ledger=one('[data-mt-ledger]');
  if (ledger) {
    const fold=one('.journal-fold');
    if (fold && ledger.querySelector('.journal-toggle[aria-expanded=true]')) fold.click();
  }
  const form=one('form[data-panel]');
  if (!form) return;
  const review=form.querySelector('[value=preview]');
  const save=form.querySelector('[value=save]');
  if (review && save) {
    save.before(review);
    save.classList.add('secondary');
    review.classList.remove('secondary');
  }
  if (form.dataset.panel!=='pay') return;
  const picker=form.elements.round_payment;
  const exact=form.elements.credited_amount;
  const payee=form.elements.supplier||form.elements.creditor;
  payee.addEventListener('change',()=>{ if(exact)exact.value=''; });
  const choices=document.createElement('div');
  choices.className='mt-choices';
  for (const o of picker.options) {
    const b=document.createElement('button');
    b.type='button';
    b.textContent=o.text;
    b.onclick=()=>{picker.value=o.value;picker.dispatchEvent(new Event('change',{bubbles:true}));};
    choices.append(b);
  }
  picker.closest('label').after(choices);
  picker.hidden=true;
  const fields=[...form.querySelectorAll('[data-quote]')];
  let timer,version=0,controller;
  function update() {
    [...choices.children].forEach((button,i)=>button.setAttribute('aria-pressed',i===picker.selectedIndex));
    if(exact){
      const active=picker.value==='exact';
      exact.closest('label').hidden=!active;
      exact.disabled=!active;
      exact.required=active;
      form.querySelector('[data-credit-unit]').textContent=payee.selectedOptions[0]?.dataset.currency||'';
    }
    const current=++version;
    clearTimeout(timer);
    controller?.abort();
    fields.forEach(field=>field.parentElement.hidden=true);
    if (!fields.length || !form.elements.amount.value || !form.elements.cash.value ||
        !(form.elements.supplier||form.elements.creditor).value || !form.elements.day.value) return;
    timer=setTimeout(async()=>{
      const data=new FormData(form);
      data.set('mode','preview');
      controller=new AbortController();
      try {
        const response=await fetch(form.action,{method:'POST',body:data,headers:{'X-Payment-Preview':'1'},signal:controller.signal,redirect:'error'});
        if (!response.ok) return;
        const result=await response.json();
        if (version!==current) return;
        fields.forEach(field=>{
          field.textContent=result[field.dataset.quote]||'';
          field.dir='ltr';
          field.parentElement.hidden=!field.textContent;
        });
      } catch { /* Standard Review remains available if a quote cannot be fetched. */ }
    },450);
  }
  form.addEventListener('input',update);
  form.addEventListener('change',update);
  update();
})();
