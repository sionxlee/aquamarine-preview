(async () => {
  const canvas = document.getElementById('voucher-art');
  const download = document.getElementById('gift-download');
  const qr = qrcode(0, 'M');
  qr.addData(new URL('./', location.href).href);
  qr.make();

  const logo = new Image();
  logo.src = '../assets/Aquamarine-logo.svg';
  await logo.decode().catch(() => {});
  drawAquamarineVoucher(canvas, logo.naturalWidth ? logo : null, {
    category: 'head-spa',
    service: 'Head Spa Experience',
    code: 'SAMPLE ONLY · NO CASH VALUE',
    status: 'pending',
  }, qr);
  canvas.toBlob(blob => {
    if (!blob) return;
    download.href = URL.createObjectURL(blob);
    download.hidden = false;
  }, 'image/png');
})();
