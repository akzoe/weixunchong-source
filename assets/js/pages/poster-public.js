(function () {
  'use strict';

  var button = document.querySelector('[data-poster-share]');
  var status = document.getElementById('posterShareStatus');
  if (!button || !status) return;

  function announce(message, failed) {
    status.hidden = false;
    status.setAttribute('role', failed ? 'alert' : 'status');
    status.setAttribute('aria-live', failed ? 'assertive' : 'polite');
    status.classList.toggle('weui-cells__tips_warn', !!failed);
    status.textContent = message;
  }

  function setSharePending(pending) {
    button.disabled = pending;
    button.setAttribute('aria-busy', pending ? 'true' : 'false');
  }

  function fallbackCopy(text) {
    var textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.className = 'u-offscreen';
    document.body.appendChild(textarea);
    textarea.select();
    var copied = false;
    try {
      copied = document.execCommand('copy') === true;
    } catch (error) {
      copied = false;
    } finally {
      document.body.removeChild(textarea);
    }
    return copied;
  }

  function copyText(text) {
    if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
      return navigator.clipboard.writeText(text).then(function () {
        return true;
      }).catch(function () {
        return fallbackCopy(text);
      });
    }
    return Promise.resolve(fallbackCopy(text));
  }

  function copyShareUrl(url) {
    return copyText(url).then(function (copied) {
      if (copied) {
        announce('寻宠链接已复制，可以粘贴给邻居。', false);
      } else {
        announce('复制失败，请长按下方链接复制。', true);
      }
    });
  }

  function finish() {
    setSharePending(false);
  }

  button.addEventListener('click', function () {
    var title = button.getAttribute('data-share-title') || document.title;
    var url = button.getAttribute('data-share-url') || window.location.href;
    setSharePending(true);

    if (typeof navigator.share === 'function') {
      Promise.resolve().then(function () {
        return navigator.share({ title: title, url: url });
      }).then(function () {
        announce('分享已完成。', false);
      }).catch(function (error) {
        if (error && error.name === 'AbortError') {
          announce('已取消分享。', false);
          return;
        }
        return copyShareUrl(url);
      }).then(finish, finish);
      return;
    }

    copyShareUrl(url).then(finish, finish);
  });
})();
