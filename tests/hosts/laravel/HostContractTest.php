<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class HostContractTest extends TestCase
{
    public function test_minimal_consumer_fixtures_are_valid_and_exclude_forbidden_modules(): void
    {
        $path = dirname(__DIR__, 2).'/consumer/fixtures.json';
        $this->assertFileExists($path);

        $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('vaulter.host.contract/v1', $data['schema']);
        $this->assertSame('minimal', $data['profile']);
        $this->assertNotEmpty($data['vectors']);

        foreach (['flexcrm', 'ai', 'collaboration', 'tauri'] as $forbidden) {
            $this->assertContains($forbidden, $data['forbiddenModules']);
        }
    }

    public function test_command_presence_does_not_grant_write_ability(): void
    {
        $path = dirname(__DIR__, 2).'/consumer/fixtures.json';
        $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        $denyVector = null;
        foreach ($data['vectors'] as $vector) {
            if ($vector['id'] === 'deny-write-without-ability') {
                $denyVector = $vector;
                break;
            }
        }

        $this->assertNotNull($denyVector);
        $this->assertSame(['document.loaded', 'command.denied'], $denyVector['expectedEvents']);
        $this->assertSame(0, $denyVector['expectedSideEffects']['writes']);
    }
}
