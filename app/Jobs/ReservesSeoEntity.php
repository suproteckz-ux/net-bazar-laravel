<?php

namespace App\Jobs;

use App\Services\Seo\SeoGenerationService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;

trait ReservesSeoEntity
{
    public ?string $seoOwner = null;

    private bool $deferred = false;

    public static function enqueue(...$args): bool
    {
        $job = new static(...$args);
        $lock = Cache::lock($job->uniqueId(), 172800);
        if (! $lock->get()) {
            $job->updateBatch('skipped');

            return false;
        }
        $job->seoOwner = $lock->owner();
        try {
            Bus::dispatch($job->onQueue('default'));

            return true;
        } catch (\Throwable $e) {
            $lock->release();
            throw $e;
        }
    }

    private function deferGeneration(): void
    {
        $next = new static($this->sku ?? $this->categoryId,$this->overwritePublished,$this->batchId);
        $next->seoOwner = $this->seoOwner;
        Bus::dispatch($next->onQueue('default')->delay(now()->addDay()->startOfDay()->addMinutes(rand(1, 60))));
        $this->deferred = true;
    }

    public function handle(SeoGenerationService $seoGen): void
    {
        $lock = $this->seoOwner ? Cache::restoreLock($this->uniqueId(), $this->seoOwner) : Cache::lock($this->uniqueId(), 172800);
        if (! $lock->isOwnedByCurrentProcess() && ! $lock->get()) {
            $this->updateBatch('skipped');

            return;
        }
        $this->seoOwner = $lock->owner();
        $execution = Cache::lock('running:'.$this->uniqueId(), 600);
        if (! $execution->get()) {
            return;
        }
        try {
            Context::addHidden('seo_batch_id', $this->batchId);
            $this->generate($seoGen);
        } finally {
            Context::forgetHidden('seo_batch_id');
            $execution->release();
            if (! $this->deferred && ! $this->job?->isReleased()) {
                $lock->release();
            }
        }
    }
}
