/* One renderer for the customer page and high-resolution delivery PNG. */
function drawAquamarineVoucher(canvas, logo, voucher, qr) {
  const ctx = canvas.getContext('2d');
  const width = 1440;
  const height = 1800;
  const ink = '#17464f';
  canvas.width = width;
  canvas.height = height;
  ctx.textAlign = 'center';
  ctx.textBaseline = 'alphabetic';

  const background = ctx.createLinearGradient(20, 0, width, height);
  background.addColorStop(0, '#e4f5f5');
  background.addColorStop(.44, '#f3fbfa');
  background.addColorStop(1, '#afd7e0');
  ctx.fillStyle = background;
  ctx.fillRect(0, 0, width, height);
  const light = ctx.createRadialGradient(230, 380, 50, 230, 380, 900);
  light.addColorStop(0, '#ffffffb8');
  light.addColorStop(1, '#ffffff00');
  ctx.fillStyle = light;
  ctx.fillRect(0, 0, width, height);

  function waves(x, y, angle, radius, direction) {
    ctx.save();
    ctx.translate(x, y);
    ctx.rotate(angle);
    for (let line = 0; line < 18; line++) {
      ctx.strokeStyle = line % 4 === 0 ? '#ffffff9f' : '#5093a429';
      ctx.lineWidth = line % 4 === 0 ? 4 : 2;
      ctx.beginPath();
      ctx.ellipse(0, 0, radius + line * 27, radius * direction + line * 17, 0, 0, Math.PI * 2);
      ctx.stroke();
    }
    ctx.restore();
  }
  waves(1332, -169, -.42, 269, .53);
  waves(-65, 1690, -.63, 268, .5);
  waves(1550, 1560, -.42, 188, .64);
  ctx.strokeStyle = '#568b9460';
  ctx.lineWidth = 2;
  ctx.strokeRect(67, 67, width - 134, height - 134);
  ctx.strokeStyle = '#ffffffac';
  ctx.strokeRect(81, 81, width - 162, height - 162);

  function text(value, x, y, size, color = ink, serif = false, weight = 500) {
    ctx.fillStyle = color;
    ctx.font = `${weight} ${size}px ${serif ? 'Georgia, serif' : 'Avenir Next, system-ui, sans-serif'}`;
    ctx.fillText(value,x,y);
  }
  function fitted(value, y, size, maxWidth, serif = false) {
    ctx.font = `500 ${size}px ${serif ? 'Georgia, serif' : 'Avenir Next, system-ui, sans-serif'}`;
    const actual = ctx.measureText(value).width;
    text(value, 720, y, Math.min(size, Math.floor(size * maxWidth / Math.max(actual, 1))), ink, serif);
  }
  function tracked(value, y, size, spacing, color = ink) {
    ctx.font = `600 ${size}px Avenir Next, system-ui, sans-serif`;
    const letters = Array.from(value);
    const sizes = letters.map(c => ctx.measureText(c).width);
    let position = 720 - (sizes.reduce((a, b) => a + b, 0) + (letters.length - 1) * spacing) / 2;
    ctx.textAlign = 'left';
    letters.forEach((letter, i) => { text(letter, position, y, size, color, false, 600); position += sizes[i] + spacing; });
    ctx.textAlign = 'center';
  }
  function wrap(value, size, limit) {
    ctx.font = `500 ${size}px Georgia, serif`;
    const lines = [];
    for (const paragraph of value.split(/\r?\n/)) {
      let line = '';
      for (const part of paragraph.match(/\S+\s*|\s+/g) || ['']) {
        if (line && ctx.measureText(line + part).width > limit) {
          lines.push(line.trim());
          line = '';
        }
        for (const character of part) {
          if (line && ctx.measureText(line + character).width > limit) {
            lines.push(line.trim());
            line = '';
          }
          line += character;
        }
      }
      lines.push(line.trim());
    }
    return lines.filter(Boolean);
  }

  if (logo) {
    ctx.drawImage(logo, 500, 174, 440, 78);
  } else {
    tracked('AQUAMARINE', 224, 38, 8);
  }
  tracked('E-GIFT VOUCHER', 337, 26, 8);
  text('A Gift of', 720, 485, 117, ink, true, 400);
  text('Relaxation', 720, 621, 145, ink, true, 400);
  const subtitles = { 'head-spa': 'Head Spa Experience', facial: 'Facial Experience', hair: 'Hair Salon Experience', credit: 'Aquamarine Gift Credit' };
  fitted(subtitles[voucher.category] || voucher.service, 711, 49, 1170, true);
  if (voucher.service !== subtitles[voucher.category] && voucher.category !== 'credit') fitted(voucher.service, 770, 33, 1090);
  if (voucher.credit) fitted(voucher.credit + ' gift credit', 770, 33, 1090);

  ctx.strokeStyle = '#6899a18a';
  ctx.beginPath();
  ctx.moveTo(465, 821); ctx.lineTo(975, 821); ctx.stroke();
  if (voucher.planned_visit) {
    tracked('PLANNED VISIT', 885, 22, 6);
    const date = new Date(voucher.planned_visit + 'T00:00:00Z');
    const formatted = new Intl.DateTimeFormat('en-GB', {weekday:'long', day:'numeric', month:'long', year:'numeric', timeZone:'UTC'}).format(date);
    fitted(formatted, 941, 44, 1100, true);
  }
  if (voucher.recipient || voucher.sender) {
    fitted([voucher.recipient && 'To ' + voucher.recipient, voucher.sender && 'From ' + voucher.sender].filter(Boolean).join('  ·  '), 1019, 34, 1120);
  }
  if (voucher.message) {
    const message = voucher.message.replace(/\s+/gu, ' ').trim();
    let size = 32;
    let lines = wrap(message, size, 1080);
    while (lines.length > 3 && size > 18) { size -= 2; lines = wrap(message, size, 1080); }
    lines.forEach((line, i) => text(line, 720, 1069 + i * 37, size, ink, true));
  } else if (!voucher.sender && !voucher.recipient) {
    text('A moment to unwind, just for you.', 720, 1051, 36, ink, true);
  }

  const count = qr.getModuleCount();
  const moduleSize = Math.floor(272 / (count + 8));
  const block = moduleSize * (count + 8);
  const qrX = Math.floor((width - block) / 2);
  const qrY = 1166;
  ctx.fillStyle = '#fff';
  ctx.fillRect(qrX, qrY, block, block);
  ctx.fillStyle = '#102d33';
  for (let row = 0; row < count; row++) {
    for (let col = 0; col < count; col++) {
      if (qr.isDark(row, col)) ctx.fillRect(qrX + (col + 4) * moduleSize, qrY + (row + 4) * moduleSize, moduleSize, moduleSize);
    }
  }
  tracked('SCAN TO VIEW YOUR GIFT', 1480, 22, 4);
  fitted(voucher.code, 1530, 30, 1120);
  const statuses = { pending:'Pending payment · Not valid for redemption', active:'Ready to redeem', redeemed:'Successfully Redeemed', void:'Voucher voided' };
  ctx.fillStyle = voucher.status === 'pending' ? '#edf3e6' : '#e5f4f5';
  ctx.beginPath();
  ctx.roundRect(340, 1572, 760, 78, 39);
  ctx.fill();
  fitted(statuses[voucher.status] || '', 1622, 28, 700);
  text('AQUAMARINE  ·  KATONG, SINGAPORE', 720, 1702, 22, ink, false, 600);
}

if (typeof module !== 'undefined') module.exports = { drawAquamarineVoucher };
