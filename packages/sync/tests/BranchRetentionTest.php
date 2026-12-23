<?php

declare(strict_types=1);

namespace Vaulter\Sync\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Sync\Branches\BranchRepository;
use Vaulter\Sync\Branches\BranchRetention;

final class BranchRetentionTest extends TestCase
{
    private BranchRepository $branches;

    private BranchRetention $retention;

    protected function setUp(): void
    {
        parent::setUp();

        $database = app(VaulterDatabase::class);
        Schema::dropIfExists(BranchRepository::TABLE);
        Schema::create(BranchRepository::TABLE, static function (Blueprint $table): void {
            $table->string('branch_id')->primary();
            $table->string('tenant');
            $table->string('actor');
            $table->string('client_binding');
            $table->string('document_id');
            $table->string('external_name')->nullable();
            $table->string('base_revision_id');
            $table->string('base_digest');
            $table->string('local_revision_id')->nullable();
            $table->string('local_operation_id')->nullable();
            $table->string('remote_revision_id')->nullable();
            $table->string('state');
            $table->string('backup_epoch')->nullable();
            $table->string('pin_reference_key')->nullable();
            $table->string('created_at');
            $table->string('expires_at');
            $table->string('committed_at')->nullable();
        });

        $this->branches = new BranchRepository($database);
        $this->retention = new BranchRetention($this->branches);
    }

    public function test_two_open_branches_protect_distinct_bases_even_with_same_external_name(): void
    {
        $digestA = 'sha256:'.str_repeat('a', 64);
        $digestB = 'sha256:'.str_repeat('b', 64);

        $this->branches->createIssuing([
            'branch_id' => 'br-1',
            'tenant' => 't1',
            'actor' => 'u1',
            'client_binding' => 'dev-1',
            'document_id' => 'doc-1',
            'external_name' => 'report.docx',
            'base_revision_id' => 'rev-B1',
            'base_digest' => $digestA,
            'backup_epoch' => 'backup-1',
            'created_at' => '2026-12-23T08:00:00Z',
            'expires_at' => '2026-12-24T08:00:00Z',
        ]);
        $this->branches->markPinned('br-1', 'sync.branch:br-1', $digestA);
        $this->branches->activate('br-1', '2026-12-23T08:00:01Z');

        $this->branches->createIssuing([
            'branch_id' => 'br-2',
            'tenant' => 't1',
            'actor' => 'u1',
            'client_binding' => 'dev-2',
            'document_id' => 'doc-1',
            'external_name' => 'report.docx',
            'base_revision_id' => 'rev-B2',
            'base_digest' => $digestB,
            'backup_epoch' => 'backup-2',
            'created_at' => '2026-12-23T08:10:00Z',
            'expires_at' => '2026-12-24T08:10:00Z',
        ]);
        $this->branches->markPinned('br-2', 'sync.branch:br-2', $digestB);
        $this->branches->activate('br-2', '2026-12-23T08:10:01Z');

        $protected = $this->retention->protectedRevisionIds('doc-1');
        sort($protected);
        self::assertSame(['rev-B1', 'rev-B2'], $protected);

        // Renewing br-1 must not touch br-2
        $this->retention->renewBranch('br-1', '2026-12-26T08:00:00Z');
        $expired = $this->retention->expireElapsed('2026-12-25T00:00:00Z');
        self::assertSame(1, $expired);

        self::assertSame(['rev-B1'], $this->retention->protectedRevisionIds('doc-1'));
    }

    public function test_incomplete_issuance_is_not_editable_and_digest_mismatch_fails(): void
    {
        $digest = 'sha256:'.str_repeat('c', 64);

        $this->branches->createIssuing([
            'branch_id' => 'br-abort',
            'tenant' => 't1',
            'actor' => 'u1',
            'client_binding' => 'dev-1',
            'document_id' => 'doc-2',
            'base_revision_id' => 'rev-B3',
            'base_digest' => $digest,
            'created_at' => '2026-12-23T09:00:00Z',
            'expires_at' => '2026-12-24T09:00:00Z',
        ]);

        self::assertFalse($this->branches->isEditable('br-abort'));

        $this->branches->abort('br-abort');
        self::assertSame([], $this->retention->protectedRevisionIds('doc-2'));

        $this->branches->createIssuing([
            'branch_id' => 'br-bad-digest',
            'tenant' => 't1',
            'actor' => 'u1',
            'client_binding' => 'dev-1',
            'document_id' => 'doc-2',
            'base_revision_id' => 'rev-B4',
            'base_digest' => $digest,
            'created_at' => '2026-12-23T09:01:00Z',
            'expires_at' => '2026-12-24T09:01:00Z',
        ]);

        $this->expectException(RuntimeException::class);
        $this->branches->markPinned('br-bad-digest', 'sync.branch:br-bad-digest', 'sha256:'.str_repeat('d', 64));
    }
}
