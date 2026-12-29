<?php

namespace Webkul\DAM\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Models\UploadBatch;
use Webkul\DAM\Models\UploadTracker;
use Webkul\DAM\Services\AiTaggingJobTrackerService;
use Webkul\DAM\Services\AssetAutoTaggingService;
use Webkul\DAM\Services\MetadataExtractionService;
use Webkul\DAM\Traits\SettlesUploadBatch;

class ProcessAssetUpload implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, SettlesUploadBatch;

    public int $timeout = 300;

    protected ?string $pendingClaim = null;

    public function __construct(
        protected int $assetId,
        protected ?int $batchId = null,
        protected bool $autoTagEligible = false,
        protected ?int $tagBatchId = null,
        protected ?int $trackBatchId = null,
        protected ?int $userId = null,
    ) {
        $this->queue = config('dam.queues.media');

        if ($this->flagsAiTaggingPending()) {
            $this->pendingClaim = app(AssetAutoTaggingService::class)->markPending($assetId);
        }
    }

    /**
     * Settle unfinished upload work and leave handed-off tagging to its own worker.
     */
    public function failed(?\Throwable $exception = null): void
    {
        $this->releaseAiTaggingPending(resolve(AssetAutoTaggingService::class));

        $batch = $this->batchId ? UploadBatch::find($this->batchId) : null;

        if ($batch && ! in_array($batch->state, [UploadBatch::STATE_PENDING, UploadBatch::STATE_PROCESSING], true)) {
            return;
        }

        $error = $exception?->getMessage() ?: 'Asset processing failed.';

        $this->settleUndispatchedTagging($error);
        $this->settleBatch($batch, $batch?->tracker, failed: true, error: $error);
    }

    protected function settleUndispatchedTagging(string $error): void
    {
        if (! $this->tagBatchId && ! $this->trackBatchId) {
            return;
        }

        $tagBatch = $this->tagBatchId ? UploadBatch::find($this->tagBatchId) : null;

        if ($tagBatch && $tagBatch->state !== UploadBatch::STATE_PENDING) {
            return;
        }

        resolve(AiTaggingJobTrackerService::class)->failOpenBatch($this->trackBatchId, $this->assetId, $error);
        $this->settleBatch($tagBatch, $tagBatch?->tracker, failed: true, error: $error);
    }

    public function handle(MetadataExtractionService $metadataService, AssetAutoTaggingService $taggingService, AiTaggingJobTrackerService $jobTracker): void
    {
        $batch = $this->batchId ? UploadBatch::find($this->batchId) : null;
        $tracker = $batch?->tracker;

        if ($tracker && $tracker->shouldStop()) {
            $this->releaseAiTaggingPending($taggingService);

            return;
        }

        $asset = Asset::find($this->assetId);

        if (! $asset) {
            $this->releaseAiTaggingPending($taggingService);

            $this->settleUndispatchedTagging('Asset deleted before AI tagging.');
            $this->settleBatch($batch, $tracker, failed: false);

            return;
        }

        $batch?->update(['state' => UploadBatch::STATE_PROCESSING]);

        try {
            $disk = Directory::getAssetDisk();

            $metaData = $this->extractMetadata($metadataService, $asset, $disk);

            if (! empty($metaData)) {
                $asset->update(['meta_data' => $metaData]);
            }

            $this->attachAudioCoverArt($metadataService, $asset, $metaData, $disk);

            $this->dispatchThumbnailJob($asset);

            if ($this->tagBatchId) {
                $this->queueTagging($asset, $disk);
            } elseif ($this->autoTagEligible && $asset->file_type === 'image' && $taggingService->isEnabled()) {
                $this->dispatchTaggingJob($asset, $disk, $tracker, $jobTracker);
            }

            $this->settleBatch($batch, $tracker, failed: false);
            $this->releaseAiTaggingPending($taggingService);
        } catch (\Throwable $e) {
            Log::warning('DAM asset finalisation failed.', [
                'asset'   => $this->assetId,
                'batch'   => $this->batchId,
                'message' => $e->getMessage(),
            ]);

            $this->failed($e);
        }
    }

    protected function flagsAiTaggingPending(): bool
    {
        return $this->autoTagEligible || $this->tagBatchId !== null;
    }

    /**
     * Only the claim this job raised is released; a tagging job it handed off to holds
     * its own claim, so the edit page keeps polling until that job settles too.
     */
    protected function releaseAiTaggingPending(AssetAutoTaggingService $taggingService): void
    {
        if ($this->flagsAiTaggingPending()) {
            $taggingService->clearPending($this->assetId, $this->pendingClaim);
        }
    }

    protected function extractMetadata(MetadataExtractionService $service, Asset $asset, string $disk): array
    {
        if ($disk === Directory::ASSETS_DISK_AWS) {
            return $service->extractMetadata(
                $asset->path,
                disk: Directory::ASSETS_DISK_AWS,
                originalFileName: $asset->file_name,
            );
        }

        $absolutePath = Storage::disk($disk)->path($asset->path);

        return $service->extractMetadata(
            $absolutePath,
            disk: 'local',
            localPath: $absolutePath,
            originalFileName: $asset->file_name,
        );
    }

    protected function attachAudioCoverArt(MetadataExtractionService $service, Asset $asset, array $metaData, string $disk): void
    {
        if (! str_starts_with((string) $asset->mime_type, 'audio/')) {
            return;
        }

        $isS3 = $disk === Directory::ASSETS_DISK_AWS;
        $localPath = $isS3
            ? $service->getFileTempPath($asset->path, Directory::ASSETS_DISK_AWS)
            : Storage::disk($disk)->path($asset->path);

        if (! $localPath || ! file_exists($localPath)) {
            return;
        }

        try {
            $coverData = $service->extractCoverArtData($localPath);

            if (! $coverData) {
                return;
            }

            $coverPath = $service->storeCoverArt($coverData, $asset->id, $disk);

            if ($coverPath) {
                $asset->update(['meta_data' => array_merge($metaData, ['cover_art_path' => $coverPath])]);
            }
        } finally {
            if ($isS3 && $localPath && file_exists($localPath)) {
                @unlink($localPath);
            }
        }
    }

    protected function dispatchThumbnailJob(Asset $asset): void
    {
        if ($asset->file_type === 'video') {
            GenerateVideoThumbnail::dispatch($asset->id);

            return;
        }

        if (strtolower((string) $asset->extension) === 'pdf') {
            GeneratePdfThumbnail::dispatch($asset->id);
        }
    }

    /**
     * Creates the tag batch and its job-track batch at dispatch, so the tracker's total covers every queued image immediately.
     */
    protected function dispatchTaggingJob(Asset $asset, string $disk, ?UploadTracker $tracker, AiTaggingJobTrackerService $jobTracker): void
    {
        if ($tracker) {
            $jobTrack = $jobTracker->ensureSessionJob($tracker);

            $this->tagBatchId = UploadBatch::create([
                'upload_tracker_id' => $tracker->id,
                'asset_id'          => $asset->id,
                'state'             => UploadBatch::STATE_PENDING,
            ])->id;

            UploadTracker::whereKey($tracker->id)->increment('total_files');

            if ($jobTrack) {
                $this->trackBatchId = $jobTracker->startBatch($jobTrack)->id;
            }
        }

        $this->queueTagging($asset, $disk);
    }

    protected function queueTagging(Asset $asset, string $disk): void
    {
        $job = new TagAssetWithAi($asset->id, $disk, $this->tagBatchId, userId: $this->userId, trackBatchId: $this->trackBatchId);

        try {
            Bus::dispatch($job);
        } catch (\Throwable $e) {
            $job->failed($e);

            throw $e;
        }

        if ($this->tagBatchId) {
            UploadBatch::whereKey($this->tagBatchId)
                ->where('state', UploadBatch::STATE_PENDING)
                ->update(['state' => UploadBatch::STATE_PROCESSING]);
        }
    }
}
