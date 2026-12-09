// Classic (non-module) script, loaded synchronously in <head>: applies the saved
// studio theme before first paint (see appearance.js).
(function () {
  var c = null;
  try { c = localStorage.getItem('sneeze.studio.appearance'); } catch (e) {}
  var dark = c === 'dark' || (c !== 'light' && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
  document.documentElement.dataset.theme = dark ? 'dark' : 'light';
})();
