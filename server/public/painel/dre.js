/* DRE → E se...?: recalcula o lucro ao mexer nas barras (nada é salvo). */
(function(){var w=document.getElementById('dre-sim');if(!w)return;var rec=+w.dataset.rec,l0=+w.dataset.lucro,ded=+w.dataset.ded;
   var f=function(v){return (v<0?'−':'')+'R$ '+Math.abs(v).toLocaleString('pt-BR',{minimumFractionDigits:2,maximumFractionDigits:2})};
   function calc(){var d=0;w.querySelectorAll('input').forEach(function(i){var p=+i.value;i.nextElementSibling.textContent=(p>0&&i.dataset.tipo==='rec'?'+':'')+p+'%';
     if(i.dataset.tipo==='rec'){d+=rec*p/100*(1-ded)}else{d+=(+i.dataset.v)*p/100}});
     document.getElementById('sim-l1').textContent=f(l0+d);document.getElementById('sim-d1').textContent=f(d);document.getElementById('sim-d12').textContent=f(d*12)}
   w.addEventListener('input',calc);calc()})();
