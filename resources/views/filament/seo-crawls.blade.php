<div style="overflow:auto;max-height:32rem">
@forelse(DB::table('seo_crawls')->latest('id')->limit(10)->get() as $run)
@php
$q=DB::table('seo_checks')->where('crawl_id',$run->id);
$count=(clone $q)->whereIn('kind',['page','category','manual_category','product'])->whereNotIn('state',['queued','SKIPPED','INSUFFICIENT_DATA'])->count();
@endphp
<details @if($loop->first) open @endif>
<summary>{{ $run->full?'Полный':'Выборочный' }} · {{ \Carbon\Carbon::parse($run->created_at)->timezone('Asia/Almaty')->format('d.m.Y H:i') }} Алматы · {{ $run->state==='running'?'В работе':'Завершён' }} · Проверено {{ $count }} / {{ $run->total }} URL</summary>
@foreach((clone $q)->selectRaw('state, COUNT(*) as n')->groupBy('state')->get() as $stat)
<span>{{ $stat->state==='queued'?'Ожидают':$stat->state }} {{ $stat->n }} &nbsp;</span>
@endforeach
@foreach((clone $q)->whereNotIn('state',['queued','PASS'])->orderBy('id')->limit(100)->get() as $check)
<p>{{ $check->state }} · {{ $check->url }}</p>
@foreach(json_decode($check->issues,true)??[] as $issue)<p>{{ $issue }}</p>@endforeach
@endforeach
</details>
@empty Нет результатов расширенного аудита. @endforelse
</div>