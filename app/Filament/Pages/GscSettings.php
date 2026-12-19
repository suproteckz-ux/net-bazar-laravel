<?php

namespace App\Filament\Pages;

use App\Jobs\SyncGscDataJob;
use App\Jobs\SubmitSitemapToGscJob;
use App\Models\GscSetting;
use App\Models\GscSyncLog;
use App\Models\SitemapSubmissionLog;
use App\Services\Gsc\GscApiClient;
use App\Services\Gsc\GscAuthService;
use App\Services\Gsc\SitemapSubmissionService;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\HtmlString;

class GscSettings extends Page
{
    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-magnifying-glass-circle';
    protected static ?string $navigationLabel = 'Настройки GSC';
    protected static ?int    $navigationSort  = 10;

    protected Width|string|null $maxContentWidth = Width::Full;

    public string  $siteUrl              = '';
    public bool    $isActive             = false;
    public string  $keyJsonInput         = '';

    public function getTitle(): string { return 'Настройки GSC'; }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'SEO и продвижение';
    }

    public function mount(): void
    {
        $setting = GscSetting::first();
        if ($setting) {
            $this->siteUrl  = $setting->site_url ?? '';
            $this->isActive = (bool) $setting->is_active;
        }
    }

    public function content(Schema $schema): Schema
    {
        $setting = GscSetting::first();

        return $schema->components([
            Section::make('Подключение к Google Search Console')
                ->description('Настройте сервисный аккаунт для доступа к данным Search Console.')
                ->schema([
                    TextInput::make('siteUrl')
                        ->label('URL сайта (GSC property)')
                        ->placeholder('https://www.example.com/')
                        ->helperText('Должен точно совпадать с URL в GSC. Включая завершающий слэш.')
                        ->required()
                        ->maxLength(500),

                    Toggle::make('isActive')
                        ->label('Включить синхронизацию')
                        ->helperText('При включении ежедневный инкрементальный синк запускается по расписанию.'),

                    Placeholder::make('key_status')
                        ->label('Ключ сервисного аккаунта')
                        ->content(function () use ($setting): HtmlString {
                            if (!$setting?->hasKey()) {
                                return new HtmlString('<span class="text-sm text-gray-400">Ключ не настроен. Вставьте JSON ниже.</span>');
                            }
                            $email = $setting->service_account_email ?? '—';
                            return new HtmlString(
                                '<span class="text-sm text-green-600 dark:text-green-400 font-medium">✓ Ключ настроен</span>' .
                                '<span class="text-sm text-gray-500 ml-2">(' . e($email) . ')</span>'
                            );
                        })
                        ->columnSpanFull(),

                    Textarea::make('keyJsonInput')
                        ->label('JSON сервисного аккаунта')
                        ->placeholder('{"type":"service_account","project_id":"...","private_key":"...","client_email":"..."}')
                        ->helperText('Вставьте полный JSON из Google Cloud Console. Оставьте пустым — текущий ключ сохранится. После сохранения ключ зашифровывается и недоступен для просмотра.')
                        ->rows(6)
                        ->dehydrateStateUsing(fn ($state) => $state)
                        ->columnSpanFull(),
                ])
                ->columns(2),

            Section::make('Журнал отправок sitemap')
                ->schema([
                    Placeholder::make('sitemap_submission_log')
                        ->label('Последние отправки')
                        ->content(function (): HtmlString {
                            $logs = SitemapSubmissionLog::orderByDesc('created_at')->limit(5)->get();
                            if ($logs->isEmpty()) {
                                return new HtmlString('<span class="text-sm text-gray-400">Отправок не было.</span>');
                            }
                            $rows = '';
                            foreach ($logs as $log) {
                                $color = match($log->status) {
                                    'submitted' => '#22c55e',
                                    'failed'    => '#ef4444',
                                    default     => '#9ca3af',
                                };
                                $dt   = $log->submitted_at ? $log->submitted_at->format('d.m.Y H:i') : $log->created_at->format('d.m.Y H:i');
                                $auto = $log->is_auto ? ' (авто)' : ' (вручную)';
                                $code = $log->http_code ? " HTTP {$log->http_code}" : '';
                                $rows .= '<tr>'
                                    . '<td style="padding:3px 8px;color:' . $color . ';">' . e(strtoupper($log->status)) . '</td>'
                                    . '<td style="padding:3px 8px;font-size:12px;">' . e($dt . $auto) . '</td>'
                                    . '<td style="padding:3px 8px;font-size:12px;color:#9ca3af;">' . e($code . ' ' . ($log->response_message ?? '')) . '</td>'
                                    . '</tr>';
                            }
                            return new HtmlString('<table style="width:100%;border-collapse:collapse;font-size:13px;">'
                                . '<thead><tr><th style="text-align:left;padding:3px 8px;color:#6b7280;">Статус</th>'
                                . '<th style="text-align:left;padding:3px 8px;color:#6b7280;">Дата</th>'
                                . '<th style="text-align:left;padding:3px 8px;color:#6b7280;">Ответ</th></tr></thead>'
                                . '<tbody>' . $rows . '</tbody></table>');
                        })
                        ->columnSpanFull(),
                ]),

            Section::make('Статус синхронизации')
                ->schema([
                    Placeholder::make('sync_status')
                        ->label('Последняя синхронизация')
                        ->content(function () use ($setting): HtmlString {
                            if (!$setting) return new HtmlString('<span class="text-sm text-gray-400">Не настроено</span>');
                            $lastSync = $setting->last_sync_at?->format('d.m.Y H:i') ?? 'Никогда';
                            $lastLog  = GscSyncLog::where('gsc_setting_id', $setting->id)->latest()->first();
                            $status   = $lastLog?->status ?? '—';
                            $rows     = $lastLog?->rows_imported ?? 0;
                            $color    = match($status) {
                                'completed' => 'text-green-600 dark:text-green-400',
                                'failed'    => 'text-red-600',
                                'running'   => 'text-blue-600',
                                default     => 'text-gray-400',
                            };
                            return new HtmlString(
                                "Последний синк: <strong>{$lastSync}</strong> — " .
                                "<span class=\"{$color}\">{$status}</span>" .
                                ($rows > 0 ? ", строк: {$rows}" : '')
                            );
                        })
                        ->columnSpanFull(),
                ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label('Сохранить настройки')
                ->icon('heroicon-o-check')
                ->color('primary')
                ->action(function (): void {
                    $this->saveSettings();
                }),

            Action::make('test_connection')
                ->label('Проверить подключение')
                ->icon('heroicon-o-signal')
                ->color('info')
                ->action(function (): void {
                    $this->testConnection();
                }),

            Action::make('sync_incremental')
                ->label('Инкрементальный синк')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading('Запустить инкрементальный синк?')
                ->modalDescription('Импортирует данные за последние 5 дней.')
                ->action(function (): void {
                    $setting = GscSetting::first();
                    if (!$setting || !$setting->hasKey()) {
                        Notification::make()->title('Ключ не настроен')->warning()->send();
                        return;
                    }
                    SyncGscDataJob::dispatch($setting->id, 'incremental')->onQueue('default');
                    Notification::make()->title('Синк поставлен в очередь')->success()->send();
                }),

            Action::make('sync_initial')
                ->label('Полный импорт (16 мес.)')
                ->icon('heroicon-o-cloud-arrow-down')
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading('Запустить полный импорт данных GSC?')
                ->modalDescription('Импортирует данные за последние 16 месяцев. Операция займёт несколько минут и создаст значительную нагрузку на API. Запускайте только один раз при первоначальной настройке.')
                ->action(function (): void {
                    $setting = GscSetting::first();
                    if (!$setting || !$setting->hasKey()) {
                        Notification::make()->title('Ключ не настроен')->warning()->send();
                        return;
                    }
                    SyncGscDataJob::dispatch($setting->id, 'initial')->onQueue('default');
                    Notification::make()->title('Полный импорт поставлен в очередь')->success()->send();
                }),

            Action::make('submit_sitemap')
                ->label('Отправить sitemap в Google')
                ->icon('heroicon-o-paper-airplane')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Отправить sitemap.xml в Google Search Console?')
                ->modalDescription('Отправит sitemap.xml в GSC через API. Не гарантирует немедленную индексацию. Результат появится в журнале отправок.')
                ->action(function (): void {
                    $setting = GscSetting::first();
                    if (!$setting || !$setting->hasKey()) {
                        Notification::make()->title('Ключ GSC не настроен')->warning()->send();
                        return;
                    }
                    SubmitSitemapToGscJob::dispatch(false)->onQueue('default');
                    Notification::make()
                        ->title('Отправка поставлена в очередь')
                        ->body('Результат появится в журнале ниже через несколько секунд.')
                        ->success()->send();
                }),
        ];
    }

    private function saveSettings(): void
    {
        $data = [
            'site_url'  => trim($this->siteUrl),
            'is_active' => $this->isActive,
        ];

        // Validate and encrypt new key if provided
        if (!empty(trim($this->keyJsonInput))) {
            try {
                $keyArray = json_decode(trim($this->keyJsonInput), true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                Notification::make()->title('Ошибка: JSON ключа невалиден')->danger()->send();
                return;
            }

            if (empty($keyArray['private_key']) || empty($keyArray['client_email'])) {
                Notification::make()
                    ->title('Ошибка: JSON ключа не содержит private_key или client_email')
                    ->danger()
                    ->send();
                return;
            }

            $data['service_account_email'] = $keyArray['client_email'];
            $data['encrypted_key_json']    = Crypt::encrypt(trim($this->keyJsonInput));
        }

        GscSetting::updateOrCreate(['id' => GscSetting::first()?->id ?? 0], $data);
        $this->keyJsonInput = '';

        Notification::make()->title('Настройки GSC сохранены')->success()->send();
    }

    private function testConnection(): void
    {
        $setting = GscSetting::first();
        if (!$setting || !$setting->hasKey()) {
            Notification::make()->title('Ключ не настроен. Сохраните настройки сначала.')->warning()->send();
            return;
        }

        try {
            $auth   = app(GscAuthService::class);
            $client = app(GscApiClient::class);
            $token  = $auth->getAccessToken($setting);
            if (empty($token)) {
                throw new \RuntimeException('Получен пустой токен');
            }
            // Try a minimal API call — list sitemaps
            $client->listSitemaps($setting);
            Notification::make()->title('Подключение успешно!')->success()->send();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Ошибка подключения')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }
}
