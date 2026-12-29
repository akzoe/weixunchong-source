(function () {
  'use strict';

  function retryUrl(source) {
    try {
      var url = new URL(source, window.location.href);
      url.searchParams.set('wxc_photo_retry', String(Date.now()));
      return url.toString();
    } catch (error) {
      return source;
    }
  }

  document.querySelectorAll('[data-photo-frame]').forEach(function (frame) {
    var image = frame.querySelector('[data-photo-image]');
    var error = frame.querySelector('[data-photo-error]');
    var message = frame.querySelector('[data-photo-error-message]');
    var retry = frame.querySelector('[data-photo-retry]');
    if (!image || !error || !retry) return;

    var source = image.getAttribute('src') || '';

    function setErrorVisible(show) {
      error.hidden = !show;
      error.inert = !show;
      error.setAttribute('aria-hidden', show ? 'false' : 'true');
      if (show) {
        error.setAttribute('role', 'alert');
      } else {
        error.removeAttribute('role');
      }
    }

    image.addEventListener('load', function () {
      image.hidden = false;
      setErrorVisible(false);
    });

    image.addEventListener('error', function () {
      image.hidden = true;
      setErrorVisible(true);
      if (message) message.textContent = '照片加载失败，请检查网络后重试。';
    });

    retry.addEventListener('click', function () {
      if (message) message.textContent = '正在重新加载照片。';
      image.hidden = false;
      setErrorVisible(true);
      image.setAttribute('src', retryUrl(source));
    });

    if (typeof image.decode === 'function') {
      image.decode().catch(function () {
        image.dispatchEvent(new Event('error'));
      });
    } else if (image.complete && image.naturalWidth === 0) {
      image.dispatchEvent(new Event('error'));
    }
  });
})();
