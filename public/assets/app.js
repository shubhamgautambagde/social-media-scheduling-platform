// Composer live character counters (progressive enhancement only —
// the server re-validates everything against platform limits).
(function () {
  var caption = document.getElementById('caption');
  var out = document.getElementById('char-counters');
  if (!caption || !out) return;
  var boxes = Array.prototype.slice.call(document.querySelectorAll('input[name="targets[]"]'));
  function weighted(text, platform) {
    if (platform === 'x') text = text.replace(/https?:\/\/[^\s<>"']+/gi, new Array(24).join('x'));
    return Array.from(text).length;
  }
  function render() {
    var parts = boxes.filter(function (b) { return b.checked; }).map(function (b) {
      var limit = parseInt(b.getAttribute('data-limit'), 10);
      var len = weighted(caption.value, b.getAttribute('data-platform'));
      var over = len > limit;
      return '<span style="' + (over ? 'color:#b3261e;font-weight:700' : '') + '">'
        + b.getAttribute('data-platform') + ': ' + len + ' / ' + limit + (over ? ' (over!)' : '') + '</span>';
    });
    var tags = (caption.value.match(/#[\p{L}\p{N}_]+/gu) || []).length;
    out.innerHTML = parts.length
      ? parts.join(' · ') + ' · hashtags: ' + tags
      : 'Select target accounts to see per-platform character counts. Hashtags: ' + tags;
  }
  caption.addEventListener('input', render);
  boxes.forEach(function (b) { b.addEventListener('change', render); });
  document.querySelectorAll('.hashtag-apply').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var tags = btn.getAttribute('data-tags') || '';
      tags.split(/\s+/).forEach(function (t) {
        if (t && caption.value.toLowerCase().indexOf(t.toLowerCase()) === -1)
          caption.value = (caption.value.trim() + ' ' + t).trim();
      });
      render();
    });
  });
  render();
})();
