// Comissões: "pagou em" (dia em que o cliente pagou) só aparece com "Cliente pagou" = Sim.
document.addEventListener('change', function (e) {
  var el = e.target;
  if (!el.matches || !el.closest('form.com') || !/\[cliente_pagou\]$/.test(el.name)) return;
  var d = el.closest('td').querySelector('.pg-em');
  if (d) d.disabled = el.value !== 'S';
});
