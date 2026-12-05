const fs = require('node:fs');
const path = require('node:path');
const { createCanvas, loadImage } = require('@napi-rs/canvas');
const qrFactory = require('../dist/voucher/vendor/qrcode.js');
const { drawAquamarineVoucher } = require('../dist/voucher/voucher-art.js');

(async () => {
  const [input, output] = process.argv.slice(2);
  if (!input || !output) throw new Error('Usage: node scripts/render-voucher.cjs <voucher.json> <output.png>');
  const voucher = JSON.parse(fs.readFileSync(input, 'utf8'));
  const canvas = createCanvas(1440, 1800);
  const logo = await loadImage(path.resolve(__dirname, '../dist/assets/Aquamarine-logo.svg'));
  const qr = qrFactory(0, 'M');
  qr.addData(voucher.url);
  qr.make();
  drawAquamarineVoucher(canvas, logo, voucher, qr);
  fs.writeFileSync(output, canvas.toBuffer('image/png'), { flag: 'wx' });
})().catch(error => {
  console.error(error.message);
  process.exitCode = 1;
});
