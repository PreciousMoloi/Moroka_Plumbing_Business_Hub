// Moroka Plumbing Business Hub - small page behaviours. No inline scripts are used, so the
// Content-Security-Policy can block any injected script.
document.addEventListener('DOMContentLoaded', () => {
  // Quotation / invoice line items: add, remove and live total.
  const list = document.getElementById('line-items');
  const add = document.getElementById('add-item');
  const total = document.getElementById('total-preview');

  function calc() {
    if (!list || !total) return;
    let sum = 0;
    list.querySelectorAll('.line-item').forEach(row => {
      const q = parseFloat(row.querySelector('[name="item_qty[]"]').value) || 0;
      const p = parseFloat(row.querySelector('[name="item_price[]"]').value) || 0;
      sum += Math.round(q * 100) * Math.round(p * 100) / 100;
    });
    total.textContent = 'R ' + (Math.round(sum) / 100).toLocaleString('en-ZA', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }

  if (add && list) {
    add.addEventListener('click', () => {
      if (list.querySelectorAll('.line-item').length >= 50) return;
      const row = list.querySelector('.line-item').cloneNode(true);
      row.querySelector('[name="item_description[]"]').value = '';
      row.querySelector('[name="item_qty[]"]').value = '1';
      row.querySelector('[name="item_price[]"]').value = '0';
      list.appendChild(row);
    });
    list.addEventListener('input', calc);
    list.addEventListener('click', e => {
      if (e.target.classList.contains('remove-line')) {
        if (list.querySelectorAll('.line-item').length > 1) e.target.closest('.line-item').remove();
        calc();
      }
    });
    calc();
  }

  // Confirmation before important actions such as deactivating an account.
  document.querySelectorAll('[data-confirm]').forEach(btn => {
    btn.addEventListener('click', e => {
      if (!window.confirm(btn.dataset.confirm)) e.preventDefault();
    });
  });

  // Print / Save as PDF button on quotations and invoices.
  document.querySelectorAll('[data-print]').forEach(btn => btn.addEventListener('click', () => window.print()));

  // Stop double submissions (e.g. recording the same payment twice).
  document.querySelectorAll('form').forEach(form => form.addEventListener('submit', () => {
    const btn = form.querySelector('button[type="submit"], button:not([type])');
    if (btn && !btn.disabled) {
      btn.dataset.original = btn.textContent;
      setTimeout(() => { btn.disabled = true; btn.textContent = 'Please wait…'; }, 0);
    }
  }));
});

// If the browser restores a page from its back/forward cache, re-enable its buttons.
window.addEventListener('pageshow', e => {
  if (!e.persisted) return;
  document.querySelectorAll('button[data-original]').forEach(btn => {
    btn.disabled = false;
    btn.textContent = btn.dataset.original;
  });
});
