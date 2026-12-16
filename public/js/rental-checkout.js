(() => {
 document.querySelectorAll('[data-rental-checkout]').forEach(form => {
  let busy = false;
  form.addEventListener('submit', event => {
   if (busy) { event.preventDefault(); return; }
   busy = true;
   form.querySelector('button[type="submit"]').disabled = true;
   form.querySelector('[data-checkout-loading]').hidden = false;
  });
  window.addEventListener('pageshow', () => {
   busy = false;
   form.querySelector('button[type="submit"]').disabled = false;
   form.querySelector('[data-checkout-loading]').hidden = true;
  });
 });
})();
