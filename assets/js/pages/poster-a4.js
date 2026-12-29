(function () {
  'use strict';

  var qrBox = document.getElementById('a4PublicQr');
  if (qrBox) {
    var qrTarget = qrBox.getAttribute('data-qr') || '';
    var fallback = qrBox.querySelector('[data-qr-fallback]');
    if (qrTarget) {
      try {
        if (!window.qrcanvas || typeof window.qrcanvas.qrcanvas !== 'function') {
          throw new Error('QR renderer unavailable');
        }
        var qrCanvas = window.qrcanvas.qrcanvas({ data: qrTarget, size: 192, correctLevel: 'M' });
        qrCanvas.setAttribute('role', 'img');
        qrCanvas.setAttribute('aria-label', '扫码查看公开寻宠页');
        qrBox.innerHTML = '';
        qrBox.appendChild(qrCanvas);
      } catch (error) {
        if (fallback) fallback.textContent = '二维码暂未生成，请访问右侧链接。';
      }
    }
  }

  var printButton = document.getElementById('printPoster');
  if (!printButton) return;

  printButton.addEventListener('click', function () {
    window.print();
  });
})();
