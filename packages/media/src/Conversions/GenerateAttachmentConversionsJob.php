<?php

declare(strict_types=1);

namespace Vaulter\Media\Conversions;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\InteractsWithQueue;
use Packman\Attributes\Internal;
use Vaulter\Media\Contracts\Attachments\MediaLibrary;
use Vaulter\Media\Exceptions\Attachments\AttachmentNotFoundException;
use Vaulter\Tenancy\Tenancy;

/**
 * Optional queued job that materializes declared conversions for an attachment asynchronously.
 */
#[Internal]
final class GenerateAttachmentConversionsJob implements ShouldBeUnique, ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /**
     * @param list<string>|null        $conversions
     * @param class-string<Model>|null $ownerClass
     */
    public function __construct(
        public readonly string $attachmentId,
        public readonly ?array $conversions = null,
        public readonly ?string $ownerClass = null,
    ) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30];
    }

    public function uniqueId(): string
    {
        $names = $this->conversions;
        if ($names !== null) {
            sort($names, SORT_STRING);
        }

        return $this->attachmentId.':'.hash('sha256', json_encode($names, JSON_THROW_ON_ERROR));
    }

    public function handle(MediaLibrary $library): void
    {
        Tenancy::without(function () use ($library): void {
            $owner = null;
            if ($this->ownerClass !== null && is_subclass_of($this->ownerClass, Model::class)) {
                $owner = new ($this->ownerClass);
            }

            try {
                $library->generateConversions($this->attachmentId, $this->conversions, $owner);
            } catch (AttachmentNotFoundException) {
                // The attachment was deleted while this job was queued.
                return;
            }
        });
    }
}
