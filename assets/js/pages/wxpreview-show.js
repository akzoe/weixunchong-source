(function () {
  'use strict';

  var isMobile = /Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini/i.test(navigator.userAgent);
  var phone = document.getElementById('phonePreview');
  var pc = document.getElementById('pcNotice');
  var status = document.getElementById('previewStatus');

  function announce(message) {
    if (status) status.textContent = message;
  }

  if (!isMobile) {
    if (phone) phone.style.display = 'none';
    if (pc) pc.style.display = 'block';
    var continueBtn = document.getElementById('showDesktopPreview');
    if (continueBtn) {
      continueBtn.addEventListener('click', function () {
        if (pc) pc.style.display = 'none';
        if (phone) phone.style.display = 'block';
        announce('电脑预览已打开。');
        if (phone) phone.focus();
      });
    }
  }

  var img = document.getElementById('previewImage');
  if (!img) return;
  var error = document.getElementById('previewImageError');
  var retry = document.getElementById('retryPreviewImage');
  var source = img.getAttribute('src') || '';

  function setPreviewErrorVisible(show) {
    if (!error) return;
    error.hidden = !show;
    error.inert = !show;
    error.setAttribute('aria-hidden', show ? 'false' : 'true');
    if (show) error.setAttribute('role', 'alert');
    else error.removeAttribute('role');
  }

  img.addEventListener('load', function () {
    var ratio = (img.naturalWidth || 1) / (img.naturalHeight || 1);
    var media = document.querySelector('.wxp-media');
    if (media) media.style.width = ratio >= 1 ? '62%' : '46%';
    img.hidden = false;
    setPreviewErrorVisible(false);
    announce('预览图片已加载。');
  });

  img.addEventListener('error', function () {
    img.hidden = true;
    setPreviewErrorVisible(true);
    announce('寻宠预览图片加载失败，可以重试或返回订单详情。');
  });

  if (retry) {
    retry.addEventListener('click', function () {
      announce('正在重新加载预览图片。');
      img.hidden = false;
      setPreviewErrorVisible(false);
      try {
        var url = new URL(source, window.location.href);
        url.searchParams.set('wxc_preview_retry', String(Date.now()));
        img.setAttribute('src', url.toString());
      } catch (urlError) {
        img.setAttribute('src', source);
      }
    });
  }

  if (img.complete) {
    img.dispatchEvent(new Event(img.naturalWidth > 0 ? 'load' : 'error'));
  }
})();
