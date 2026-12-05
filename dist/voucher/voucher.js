(() => {
  const status = document.getElementById('voucher-status');
  const panel = document.getElementById('voucher');
  const art = document.getElementById('voucher-art');
  const download = document.getElementById('gift-download');
  const link = document.getElementById('gift-link');
  const labels = {
    pending: 'Pending payment. This gift cannot be redeemed yet.',
    active: 'Ready to Redeem',
    redeemed: 'Successfully Redeemed',
    void: 'This voucher has been voided.',
  };
  let request = 0;
  async function show() {
    const current = ++request;
    const token = location.hash.slice(1);
    panel.hidden = true;
    link.hidden = true;
    status.textContent = 'Opening your gift voucher…';
    if (!/^[A-Za-z0-9_-]{43}$/.test(token)) {
      status.textContent = 'Open the gift link or scan the QR code on your Aquamarine voucher.';
      return;
    }
    try {
      const response = await fetch('./details.php', {
        method:'POST', body:new URLSearchParams({ token }), cache:'no-store', credentials:'omit',
      });
      const data = await response.json();
      if (current !== request) return;
      if (!response.ok) {
        status.textContent = data.error;
        return;
      }
      const code = qrcode(0, 'M');
      code.addData(data.url);
      code.make();
      const logo = new Image();
      logo.src = '/assets/Aquamarine-logo.svg';
      await logo.decode().catch(() => {});
      if (current !== request) return;
      drawAquamarineVoucher(art, logo.naturalWidth ? logo : null, data, code);
      status.textContent = labels[data.status] || '';
      document.getElementById('voucher-summary').textContent = [
        data.service, data.credit, data.code, data.planned_visit && 'Planned visit ' + data.planned_visit,
        data.recipient && 'To ' + data.recipient, data.sender && 'From ' + data.sender, data.message, labels[data.status],
      ].filter(Boolean).join('. ');
      link.value = data.url;
      if (download.href.startsWith('blob:')) URL.revokeObjectURL(download.href);
      download.hidden = true;
      art.toBlob(blob => {
        if (!blob || current !== request) return;
        download.href = URL.createObjectURL(blob);
        download.download = data.code + '.png';
        download.hidden = false;
      });
      panel.hidden = false;
    } catch {
      if (current === request) status.textContent = 'Unable to open the voucher. Please try again.';
    }
  }
  const copy = document.getElementById('gift-copy');
  copy.addEventListener('click', async () => {
    try {
      await navigator.clipboard.writeText(link.value);
      copy.textContent = 'Link copied';
    } catch {
      link.hidden = false;
      link.focus();
      link.select();
    }
  });
  window.addEventListener('hashchange', show);
  window.addEventListener('pageshow', event => { if (event.persisted) show(); });
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible' && location.hash) show(); });
  show();
})();
