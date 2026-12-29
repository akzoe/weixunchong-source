(function () {
  function readJsonTemplate(id) {
    var el = document.getElementById(id);
    if (!el) return null;
    var raw = el.getAttribute('data-json') || '';
    if (!raw) return null;
    try {
      return JSON.parse(raw);
    } catch (e) {
      return null;
    }
  }

  window.APP = readJsonTemplate('app-config') || {
    env: 'h5',
    isWechat: false,
    baseUrl: '/app',
    version: '3.0.0'
  };

  var appData = readJsonTemplate('app-data');
  if (appData !== null) {
    window.__APP_DATA__ = appData;
  }
})();