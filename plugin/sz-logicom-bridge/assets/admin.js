(() => {
  'use strict';
  const app = document.querySelector('.sz-logicom');
  if (!app) return;
  const activation = app.querySelector('form input[name="verb"][value="bootstrap"]')?.form;
  activation?.addEventListener('submit', () => {
    const submit = activation.querySelector('button[type="submit"],button:not([type])');
    if (submit) { submit.disabled = true; submit.textContent = 'Γίνεται εφάπαξ ανάκτηση…'; }
  });
  const copy = document.getElementById('sz-lg-copy');
  copy?.addEventListener('click', async () => {
    const field = document.getElementById('sz-lg-url');
    try { await navigator.clipboard.writeText(field.value); copy.textContent = 'Αντιγράφηκε'; }
    catch { field.focus(); field.select(); copy.textContent = 'Επιλέχθηκε — Ctrl+C'; }
  });
  const progress = document.getElementById('sz-lg-progress');
  if (progress?.dataset.running !== '1') return;
  let failures = 0;
  async function tick() {
    try {
      const response = await fetch(app.dataset.ajax, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams({ action: 'sz_logicom_tick', nonce: app.dataset.nonce }) });
      const result = await response.json();
      if (!response.ok || !result.success) throw new Error('Αποτυχία επικοινωνίας');
      failures = 0;
      document.getElementById('sz-lg-message').textContent = result.data.message;
      document.getElementById('sz-lg-count').textContent = `${result.data.count} προϊόντα · ${result.data.pages} σελίδες`;
      progress.querySelector('.sz-pill').textContent = result.data.status;
      if (result.data.status !== 'running') { window.location.reload(); return; }
      window.setTimeout(tick, 3500);
    } catch {
      failures += 1;
      document.getElementById('sz-lg-message').textContent = 'Η επικοινωνία με το panel διακόπηκε. Η εργασία μπορεί να συνεχίζει μέσω WP-Cron. Ανανεώστε τη σελίδα για έλεγχο.';
      if (failures < 4) window.setTimeout(tick, 10000);
    }
  }
  window.setTimeout(tick, 1500);
})();
