{{-- Cookie consent banner — shown only on first visit (localStorage 'nb_consent' not set).
     Accept: initialises Yandex Metrika immediately, no page reload.
     Decline: hides banner, Metrika stays inactive.
     Revoke: available via footer "Настройки куки" link → window.nbMetrika.revoke(). --}}
<div id="nb-cookie-banner"
     role="dialog"
     aria-label="Использование куки"
     aria-live="polite"
     style="display:none;position:fixed;bottom:0;left:0;right:0;z-index:9999;
            background:#1a1d24;color:#e8e9eb;padding:16px 24px;
            border-top:2px solid #f8943a;
            display:flex;align-items:center;justify-content:space-between;
            gap:16px;flex-wrap:wrap;font-size:13px;line-height:1.5;">
    <p style="margin:0;flex:1;min-width:200px;">
        Мы используем Яндекс Метрику для аналитики и улучшения сайта.
        Данные собираются анонимно.
    </p>
    <div style="display:flex;gap:10px;flex-shrink:0;">
        <button id="nb-cookie-accept"
                style="background:#f8943a;color:#fff;border:none;border-radius:6px;
                       padding:8px 20px;font-size:13px;font-weight:700;cursor:pointer;white-space:nowrap;">
            Принять
        </button>
        <button id="nb-cookie-decline"
                style="background:transparent;color:#adb1b8;border:1px solid #3a3d46;border-radius:6px;
                       padding:8px 16px;font-size:13px;cursor:pointer;white-space:nowrap;">
            Отклонить
        </button>
    </div>
</div>

<script>
(function(){
  var banner=document.getElementById('nb-cookie-banner');
  if(!banner){return;}
  /* Show only when no decision is stored yet */
  if(typeof window.nbMetrika!=='undefined'&&window.nbMetrika.needsBanner()){
    banner.style.display='flex';
  }
  document.getElementById('nb-cookie-accept').addEventListener('click',function(){
    banner.style.display='none';
    if(typeof window.nbMetrika!=='undefined'){window.nbMetrika.accept();}
  });
  document.getElementById('nb-cookie-decline').addEventListener('click',function(){
    banner.style.display='none';
    if(typeof window.nbMetrika!=='undefined'){window.nbMetrika.decline();}
  });
})();
</script>
