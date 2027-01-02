<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Data\Snapshots\UploadSessionSnapshot;
use Vaulter\Drive\Data\Uploads\InitiateUploadInput;
use Vaulter\Drive\Enums\Uploads\UploadProtocol;
use Vaulter\Drive\Exceptions\Quota\QuotaExceededException;
use Vaulter\Drive\Facades\Vaulter;
use Vaulter\Drive\Models\Uploads\UploadPart;
use Vaulter\Drive\Models\Uploads\UploadSession;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Testing\Drive\DriveTestHelpers;
use Vaulter\Drive\Tests\Uploads\UploadTestHelpers;
use Vaulter\Drive\Uploads\S3MultipartHandler;
use Vaulter\Drive\Uploads\UploadSessionManager;
use Vaulter\Testing\Fixtures\TestUser;

// These tests drive handlers and repositories directly; Vaulter's entry points open the write scope, these calls do not.
beforeEach(fn () => DriveTestHelpers::insideOperation());

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('vaulter-media.dedup.scope', 'tenant');
});

function r07InitiateS3(int $totalBytes, string $name = 'contract.bin'): UploadSession
{
    return app(UploadSessionManager::class)->initiate(context: DriveContext::system(UploadTestHelpers::storage(), 'test fixture'), data: new InitiateUploadInput(
        protocol: UploadProtocol::S3Multipart,
        targetParent: UploadTestHelpers::storage()->rootNode()->first()->getKey(),
        targetName: $name,
        totalSizeBytes: $totalBytes,
        mimeType: 'application/octet-stream',
    ));
}

it('initialise returns only the session chunk_size hint', function (): void {
    $session = r07InitiateS3(totalBytes: 64);

    expect(app(S3MultipartHandler::class)->initialise(UploadSessionSnapshot::fromModel($session->refresh())))->toEqual([
        'chunk_size' => $session->chunk_size,
    ]);
});

it('putPart records exact byte_offset, size, etag md5 wrapper and part_sha256', function (): void {
    $bytes = 'part-alpha-bytes';
    $session = r07InitiateS3(totalBytes: strlen($bytes));
    $handler = app(S3MultipartHandler::class);

    $result = $handler->putPart(
        $session->refresh(),
        partNo: 1,
        byteOffset: 0,
        chunk: UploadTestHelpers::streamFor($bytes),
    );

    $expectedEtag = '"'.md5($bytes).'"';

    expect($result)->toEqual([
        'part_no' => 1,
        'size' => strlen($bytes),
        'etag' => $expectedEtag,
    ]);

    $row = UploadPart::query()->where('upload_session_id', $session->getKey())->sole();

    expect($row->part_no)->toBe(1)
        ->and($row->byte_offset)->toBe(0)
        ->and($row->size_bytes)->toBe(strlen($bytes))
        ->and($row->etag)->toBe($expectedEtag)
        ->and($row->part_sha256)->toBe(hash('sha256', $bytes))
        ->and($session->refresh()->received_bytes)->toBe(strlen($bytes));
});

it('charges only deferred multipart growth and rejects excess bytes before writing storage', function (): void {
    $drive = UploadTestHelpers::storage(quotaBytes: 8);
    $declared = UploadTestHelpers::session($drive, UploadProtocol::S3Multipart, totalSizeBytes: 3);
    $session = UploadTestHelpers::session($drive, UploadProtocol::S3Multipart);
    $handler = app(S3MultipartHandler::class);
    $put = fn (string $bytes) => $handler->putPart($session, 1, 0, UploadTestHelpers::streamFor($bytes));

    $put('abc');
    $put('abcde');
    $handler->putPart($declared, 1, 0, UploadTestHelpers::streamFor('xyz'));
    $put('12345');

    expect(fn () => $put('abcdef'))->toThrow(QuotaExceededException::class);
    expect(fn () => $handler->putPart($session, 2, 5, UploadTestHelpers::streamFor('f')))
        ->toThrow(QuotaExceededException::class);

    $prefix = "tmp/uploads/{$session->upload_id}.parts";
    expect(Storage::disk('local')->get("$prefix/1"))->toBe('12345')
        ->and(Storage::disk('local')->exists("$prefix/2"))->toBeFalse()
        ->and($session->refresh()->received_bytes)->toBe(5)
        ->and($session->parts()->sole()->size_bytes)->toBe(5);

    $put('abcd');
    $handler->putPart($session, 2, 4, UploadTestHelpers::streamFor('e'));
    expect($session->refresh()->received_bytes)->toBe(5);
});

it('sums recorded part sizes into received_bytes across multiple parts', function (): void {
    $part1 = 'AAA';
    $part2 = 'BBBB';
    $session = r07InitiateS3(totalBytes: strlen($part1.$part2));
    $handler = app(S3MultipartHandler::class);

    $handler->putPart($session->refresh(), partNo: 1, byteOffset: 0, chunk: UploadTestHelpers::streamFor($part1));
    $handler->putPart($session->refresh(), partNo: 2, byteOffset: 3, chunk: UploadTestHelpers::streamFor($part2));

    expect($session->refresh()->received_bytes)->toBe(7)
        ->and(UploadPart::query()->where('upload_session_id', $session->getKey())->orderBy('part_no')->get()->map(fn (UploadPart $p): array => [
            'part_no' => $p->part_no,
            'byte_offset' => $p->byte_offset,
            'size_bytes' => $p->size_bytes,
        ])->all())->toEqual([
            ['part_no' => 1, 'byte_offset' => 0, 'size_bytes' => 3],
            ['part_no' => 2, 'byte_offset' => 3, 'size_bytes' => 4],
        ]);
});

it('complete returns the stitched byte length and advances received_bytes to match', function (): void {
    $whole = 'left'.'right';
    $session = r07InitiateS3(totalBytes: strlen($whole));
    $handler = app(S3MultipartHandler::class);

    $handler->putPart($session->refresh(), partNo: 1, byteOffset: 0, chunk: UploadTestHelpers::streamFor('left'));
    $handler->putPart($session->refresh(), partNo: 2, byteOffset: 4, chunk: UploadTestHelpers::streamFor('right'));

    $assembled = $handler->complete($session->refresh());

    expect($assembled)->toBe(9)
        ->and($session->refresh()->received_bytes)->toBe(9)
        ->and(app(S3MultipartHandler::class)->isComplete(UploadSessionSnapshot::fromModel($session->refresh())))->toBeTrue();
});

it('isComplete is false while parts exist but the staged assembly is missing', function (): void {
    $session = r07InitiateS3(totalBytes: 5);
    $handler = app(S3MultipartHandler::class);

    $handler->putPart($session->refresh(), partNo: 1, byteOffset: 0, chunk: UploadTestHelpers::streamFor('12345'));

    expect($session->refresh()->received_bytes)->toBe(5)
        ->and($handler->isComplete(UploadSessionSnapshot::fromModel($session->refresh())))->toBeFalse();
});

it('rejects complete when a staged part object is missing', function (): void {
    $session = r07InitiateS3(totalBytes: 4);
    $handler = app(S3MultipartHandler::class);

    $handler->putPart($session->refresh(), partNo: 1, byteOffset: 0, chunk: UploadTestHelpers::streamFor('abcd'));

    Storage::disk('local')->delete("tmp/uploads/{$session->upload_id}.parts/1");

    expect(fn () => $handler->complete($session->refresh()))
        ->toThrow(ValidationException::class, 'Upload part 1 is missing');
});

it('rejects complete when copied bytes do not match the recorded part size', function (): void {
    $session = r07InitiateS3(totalBytes: 4);
    $handler = app(S3MultipartHandler::class);

    $handler->putPart($session->refresh(), partNo: 1, byteOffset: 0, chunk: UploadTestHelpers::streamFor('abcd'));

    app(VaulterDatabase::class)->write(fn () => UploadPart::query()->where('upload_session_id', $session->getKey())->update(['size_bytes' => 3]));

    expect(fn () => $handler->complete($session->refresh()))
        ->toThrow(ValidationException::class, 'size does not match its recorded bytes');
});

it('rejects a part body one byte over max_chunk_bytes at the handler barrier', function (): void {
    config()->set('vaulter-drive.uploads.resumable.max_chunk_size', 4);
    $session = r07InitiateS3(totalBytes: 100);
    $handler = app(S3MultipartHandler::class);

    expect(fn () => $handler->putPart(
        $session->refresh(),
        partNo: 1,
        byteOffset: 0,
        chunk: UploadTestHelpers::streamFor('12345'),
    ))->toThrow(ValidationException::class, 'maximum chunk size of 4 bytes');

    expect(UploadPart::query()->count())->toBe(0);
});

it('HTTP parts echo the handler etag map and default part_no from X-Part-Number', function (): void {
    $this->actingAs((new TestUser)->forceFill(['id' => 1]));
    $storage = Vaulter::drive(DriveTestHelpers::host())->model();
    $body = 'api-part';

    $uploadId = $this->postJson('api/vaulter/v1/drives/'.$storage->getKey().'/uploads', [
        'protocol' => 's3-multipart',
        'name' => 'api-contract.bin',
        'total_size_bytes' => strlen($body),
    ])->json('data.upload_id');

    $response = $this->call(
        'POST',
        'api/vaulter/v1/uploads/'.$uploadId.'/parts?byte_offset=0',
        [], [], [],
        ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_X_PART_NUMBER' => '1'],
        $body,
    )->assertCreated();

    expect($response->json())->toEqual([
        'part_no' => 1,
        'size' => strlen($body),
        'etag' => '"'.md5($body).'"',
    ]);
});

it('HTTP parts 404 an unknown upload_id', function (): void {
    $this->actingAs((new TestUser)->forceFill(['id' => 1]));

    $this->call(
        'POST',
        'api/vaulter/v1/uploads/0193a5f0-9a3b-7c2d-8e4f-000000000099/parts?part_no=1&byte_offset=0',
        [], [], [],
        ['CONTENT_TYPE' => 'application/octet-stream'],
        'x',
    )->assertNotFound();
});
