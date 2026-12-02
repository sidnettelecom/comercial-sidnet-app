// Comissões: "pagou em" só com cliente pagou = Sim; "pago R$" (pagamento parcial) só com mês de pagamento escolhido.
document.addEventListener('change', function (e) {
  var el = e.target;
  if (!el.matches || !el.closest('form.com')) return;
  var td = el.closest('td');
  if (/\[cliente_pagou\]$/.test(el.name)) { var d = td.querySelector('.pg-em'); if (d) d.disabled = el.value !== 'S'; }
  if (/\[pago_em\]$/.test(el.name)) { var v = td.querySelector('.pg-v'); if (v) v.disabled = el.value === ''; }
});
