<?php
declare(strict_types=1);
require __DIR__ . '/core.php';
voucher_headers();
header('Content-Type: text/html; charset=UTF-8');
?>
<!doctype html>
<html lang="en-SG">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>E-Gift Voucher | Aquamarine</title>
  <link rel="stylesheet" href="./voucher.css?v=1">
  <script src="./vendor/qrcode.js" defer></script>
  <script src="./voucher-art.js?v=1" defer></script>
  <script src="./voucher.js?v=1" defer></script>
</head>
<body>
  <main class="gift">
    <a class="gift-home" href="/">Aquamarine home</a>
    <p id="voucher-status" class="gift-status" role="status">Opening your gift voucher…</p>
    <noscript><p class="gift-status">Enable JavaScript to open your voucher.</p></noscript>
    <section id="voucher" class="gift-card" aria-labelledby="gift-title" hidden>
      <h1 id="gift-title" class="visually-hidden">A Gift of Relaxation</h1>
      <p id="voucher-summary" class="visually-hidden"></p>
      <canvas id="voucher-art" width="1440" height="1800" aria-hidden="true"></canvas>
      <div class="gift-actions">
        <a class="button secondary" id="gift-download" hidden>Download PNG</a>
        <button type="button" id="gift-copy">Copy gift link</button>
      </div>
      <input id="gift-link" class="gift-link" aria-label="Gift link" readonly hidden>
      <p class="gift-footnote">Present the voucher at Aquamarine. A planned visit shown on the voucher is not a booking confirmation.</p>
    </section>
  </main>
</body>
</html>
