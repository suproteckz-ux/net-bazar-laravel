{{-- Cookie consent — compact corner popup (bottom-right).
     Fix: no duplicate display property — only display:none in CSS, JS sets
     display:block when nbMetrika.needsBanner() is true.
     Accept: Metrika inits immediately, no reload.
     Decline: stores '0', Metrika stays off.
     Revoke: footer "Настройки cookie" → nbMetrika.revoke() → reload. --}}
<style>
#nb-cookie-banner {
    display: none;
    position: fixed;
    bottom: 24px;
    right: 24px;
    width: 288px;
    z-index: 9999;
    background: #141518;
    border: 1px solid #26282D;
    border-top: 3px solid #FFD02E;
    border-radius: 10px;
    padding: 16px 18px 18px;
    box-shadow: 0 8px 32px rgba(0,0,0,.55);
    font-family: inherit;
    font-size: 13px;
    line-height: 1.5;
    color: #C9CCD2;
}
/* On mobile, float above the sticky purchase bar (z-index:40, height ~60px) */
@media (max-width: 768px) {
    #nb-cookie-banner {
        left: 12px;
        right: 12px;
        width: auto;
        bottom: 80px;
    }
}
</style>

<div id="nb-cookie-banner" role="dialog" aria-label="Настройки cookie" aria-live="polite">
    <p style="margin:0 0 13px;">
        Мы используем cookie для работы сайта и улучшения сервиса.
    </p>
    <div style="display:flex;flex-direction:column;gap:7px;" class="nb-cookie-btns">
        <button id="nb-cookie-accept"
                style="width:100%;background:#FFD02E;color:#101113;
                       border:none;border-radius:6px;
                       padding:8px 14px;font-size:13px;font-weight:700;
                       cursor:pointer;">
            Принять
        </button>
        <button id="nb-cookie-decline"
                style="width:100%;background:#1E2126;color:#BEC3CC;
                       border:1px solid #4A4E56;border-radius:6px;
                       padding:8px 14px;font-size:13px;font-weight:600;
                       cursor:pointer;">
            Отклонить необязательные
        </button>
    </div>
</div>

<script>
(function(){
  var banner = document.getElementById('nb-cookie-banner');
  if (!banner) { return; }
  if (typeof window.nbMetrika !== 'undefined' && window.nbMetrika.needsBanner()) {
    banner.style.display = 'block';
  }
  document.getElementById('nb-cookie-accept').addEventListener('click', function() {
    banner.style.display = 'none';
    if (typeof window.nbMetrika !== 'undefined') { window.nbMetrika.accept(); }
  });
  document.getElementById('nb-cookie-decline').addEventListener('click', function() {
    banner.style.display = 'none';
    if (typeof window.nbMetrika !== 'undefined') { window.nbMetrika.decline(); }
  });
})();
</script>
