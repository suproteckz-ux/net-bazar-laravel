<div style="overflow:auto">
<p>Алматы (UTC+5). В полях расписания сохраняется серверное время UTC. Для первичного SEO показано число поставленных заданий, для Sitemap — код HTTP.</p>
<table style="min-width:100%;text-align:left;font-size:15px;line-height:2">
<thead><tr>@foreach(['Механизм','Включён','Результат','Запуск','Успех','Следующий','Количество','Примечание'] as $text)<th style="padding-right:1em">{{ $text }}</th>@endforeach</tr></thead>
<tbody>
@foreach(app(\App\Services\Seo\SeoStatus::class)->rows() as $row)
<tr>@foreach($row as $value)<td style="padding-right:1em;white-space:nowrap">{{ $loop->index===1?($value?'Да':'Нет'):$value }}</td>@endforeach</tr>
@endforeach
</tbody></table>
</div>