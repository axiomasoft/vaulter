<?php

declare(strict_types=1);

namespace Vaulter\Drive\Tests\Drive;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Exceptions\Nodes\InvalidNodeNameException;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Support\NodeName;
use Vaulter\Drive\Tests\TestCase;

final class RecomputeNameKeysTest extends TestCase
{
    use RefreshDatabase;

    private const string COMMAND = 'vaulter:drives:recompute-name-keys';

    private const string LEGACY = "cafe\u{0301}";

    public function test_normalization_requires_valid_utf8_and_produces_nfc(): void
    {
        self::assertSame('Café', NodeName::normalize("Cafe\u{0301}"));
        self::assertSame('café', NodeName::key("CAFE\u{0301}"));
        $this->expectException(InvalidNodeNameException::class);
        NodeName::key("\xff");
    }

    public function test_preview_and_repair_include_trash_and_preserve_names(): void
    {
        $this->seedLegacyDrive(1);
        $this->seedLegacyDrive(2);
        $this->artisan(self::COMMAND, ['--dry-run' => true])->expectsOutputToContain('2 name keys would change')->assertSuccessful();
        self::assertSame(self::LEGACY, Node::findOrFail(11)->name_key);

        $this->artisan(self::COMMAND, ['--drive' => ['1']])->assertSuccessful();
        self::assertSame('café', Node::findOrFail(11)->name_key);
        self::assertSame(self::LEGACY, Node::findOrFail(11)->name);
        self::assertSame('café', Node::findOrFail(12)->name_key);
        self::assertSame(self::LEGACY, Node::findOrFail(21)->name_key);
        $this->artisan(self::COMMAND, ['--drive' => ['1']])->expectsOutputToContain('0 name keys updated')->assertSuccessful();
    }

    public function test_collisions_skip_the_affected_drive_and_allow_other_drives_to_finish(): void
    {
        $this->seedLegacyDrive(1);
        $this->seedLegacyDrive(2);
        $this->app->make(VaulterDatabase::class)->connection()->table((new Node)->getTable())->insert([
            'id' => 13, 'drive_id' => 1, 'parent_id' => 10, 'kind' => 'folder', 'name' => 'Café', 'name_key' => 'café',
        ]);

        $this->artisan(self::COMMAND)->expectsOutputToContain('Collision in drive 1, parent 10, nodes 11 and 13')->assertFailed();
        self::assertSame(self::LEGACY, Node::findOrFail(11)->name_key);
        self::assertSame(self::LEGACY, Node::findOrFail(12)->name_key);
        self::assertSame('café', Node::findOrFail(21)->name_key);
    }

    private function seedLegacyDrive(int $id): void
    {
        $db = $this->app->make(VaulterDatabase::class)->connection();
        $db->table((new Drive)->getTable())->insert(['id' => $id, 'owner_type' => 'team', 'owner_id' => $id, 'name' => 'drive']);
        $root = 10 * $id;
        $nodes = $db->table((new Node)->getTable());
        $nodes->insert(['id' => $root, 'drive_id' => $id, 'kind' => 'folder', 'name' => 'root', 'name_key' => 'root']);
        $child = ['drive_id' => $id, 'parent_id' => $root, 'kind' => 'folder', 'name' => self::LEGACY, 'name_key' => self::LEGACY];
        $nodes->insert(['id' => $root + 1, ...$child]);
        $nodes->insert(['id' => $root + 2, 'trashed_at' => now(), ...$child]);
    }
}
