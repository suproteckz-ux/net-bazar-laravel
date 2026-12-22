<div style="overflow:auto;max-height:32rem">
@forelse(DB::table('seo_crawls')->latest('id')->limit(10)->get() as $run)
@php
$q=DB::table('seo_checks')->where('crawl_id',$run->id);
$stats=(clone $q)->selectRaw('state, COUNT(*) as n')->groupBy('state')->pluck('n','state');
$pages=(clone $q)->whereIn('kind',['page','category','manual_category','product']);
$total=$pages->count();
$pending=$stats->get('queued',0);
$done=$total-$pages->where('state','queued')->count();
@endphp
<details @if($loop->first) open @endif>
<summary>{{ $run->full?'Полный':'Выборочный' }} · {{ \Carbon\Carbon::parse($run->created_at)->timezone('Asia/Almaty')->format('d.m.Y H:i') }} Алматы · {{ $run->state==='running'?'В работе':'Завершён' }} · Страницы {{ $done }}/{{ $total }} · Все проверки {{ $stats->sum()-$pending }}/{{ $stats->sum() }} @if($run->state==='running' && !$pending) · Подведение итогов @endif</summary>
@foreach($stats as $state=>$number)
<span>{{ $state==='queued'?'Ожидают':$state }} {{ $number }} &nbsp;</span>
@endforeach
@foreach((clone $q)->whereNotIn('state',['queued','PASS'])->orderByRaw("CASE WHEN state='ERROR' THEN 0 ELSE 1 END")->orderBy('id')->limit(100)->get() as $check)
<p>{{ $check->state }} · {{ $check->url }}</p>
@foreach(json_decode($check->issues,true)??[] as $issue)<p>{{ $issue }}</p>@endforeach
@endforeach
</details>
@empty Нет результатов расширенного аудита. @endforelse
</div>