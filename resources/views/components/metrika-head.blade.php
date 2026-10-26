@php $ymId = (int) config('analytics.ym_counter_id', 0); @endphp
@if($ymId)
{{-- Yandex Metrika {{ $ymId }} "NetBazar Sati"
     Consent: '1'=accepted, '0'=declined, null=not decided (banner shown).
     API: window.nbMetrika.accept() / .decline() / .revoke() / .needsBanner() --}}
<script>
(function(){
  var stored=null;
  try{stored=localStorage.getItem('nb_consent');}catch(e){}
  window.__ym_consent=(stored==='1');
  window.nbMetrika={
    _id:{{ $ymId }},
    _opts:{clickmap:true,trackLinks:true,accurateTrackBounce:true,webvisor:true,ecommerce:"dataLayer"},
    _initialized:(stored==='1'),
    accept:function(){
      try{localStorage.setItem('nb_consent','1');}catch(e){}
      if(!this._initialized&&typeof ym==='function'){
        ym(this._id,'init',this._opts);
        this._initialized=true;
      }
    },
    decline:function(){
      try{localStorage.setItem('nb_consent','0');}catch(e){}
    },
    revoke:function(){
      try{localStorage.removeItem('nb_consent');}catch(e){}
      location.reload();
    },
    needsBanner:function(){
      try{return localStorage.getItem('nb_consent')===null;}catch(e){return false;}
    }
  };
})();
</script>
<script>
(function(m,e,t,r,i,k,a){m[i]=m[i]||function(){(m[i].a=m[i].a||[]).push(arguments)};
m[i].l=1*new Date();
for(var j=0;j<document.scripts.length;j++){if(document.scripts[j].src===r){return;}}
k=e.createElement(t),a=e.getElementsByTagName(t)[0],k.async=1,k.src=r,a.parentNode.insertBefore(k,a);
})(window,document,"script","https://mc.yandex.ru/metrika/tag.js","ym");
window.dataLayer=window.dataLayer||[];
if(window.__ym_consent){
  ym({{ $ymId }},"init",{clickmap:true,trackLinks:true,accurateTrackBounce:true,webvisor:true,ecommerce:"dataLayer"});
  window.nbMetrika._initialized=true;
}
</script>
<noscript><div><img src="https://mc.yandex.ru/watch/{{ $ymId }}" style="position:absolute;left:-9999px;" alt=""></div></noscript>
@endif
