// Small extras. Everything also works with JavaScript turned off.
document.addEventListener('submit', function (event) {
  var form = event.target;
  if (form.dataset.confirm && !window.confirm(form.dataset.confirm)) {
    event.preventDefault();
    return;
  }
  if (form.dataset.busy) {
    var button = form.querySelector('button[type=submit]');
    button.dataset.label = button.textContent;
    button.textContent = form.dataset.busy;
    button.disabled = true;
  }
});
// Coming back with the browser's Back button must not leave a dead button.
window.addEventListener('pageshow', function () {
  document.querySelectorAll('button[data-label]').forEach(function (button) {
    button.textContent = button.dataset.label;
    button.disabled = false;
  });
});
document.querySelectorAll('[data-print]').forEach(function (button) {
  button.addEventListener('click', function () { window.print(); });
});
