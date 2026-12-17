/* Database progress contains only safe metadata; server owns all authorization. */
(() => {
  'use strict';
  const config = window.wesDatabase;
  const jobs = [...document.querySelectorAll('[data-wes-job]')];
  const message = document.getElementById('wes-job-message');
  if (!config || !jobs.length) return;
  const terminal = new Set(['complete', 'failed', 'cancelled', 'awaiting_confirmation', 'recovery_required']);
  async function poll() {
    for (const element of jobs) {
      try {
        const response = await fetch(config.endpoint + encodeURIComponent(element.dataset.wesJob) + '/step', {
          method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': config.nonce }
        });
        if (!response.ok) throw new Error('unavailable');
        const job = await response.json();
        const progress = element.querySelector('[data-wes-progress]');
        if (progress) progress.textContent = job.state.replaceAll('_', ' ') + ' · ' + job.rows + ' rows';
        if (terminal.has(job.state)) { window.location.reload(); return; }
        if (message) message.textContent = 'Progress saved on the server. Background jobs continue through server cron.';
      } catch (error) {
        if (message) message.textContent = 'Waiting for the server. During local maintenance, cron continues the job; this page will reconnect automatically.';
      }
    }
    window.setTimeout(poll, 3000);
  }
  window.setTimeout(poll, 1000);
})();
