<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class FrontendBuildConfigTest extends TestCase
{
    private function read(string $file): string
    {
        return file_get_contents(dirname(__DIR__, 2).'/'.$file);
    }

    public function test_build_key_has_the_same_source_and_default_as_the_runtime_key(): void
    {
        $compose = $this->read('docker-compose.yml');

        preg_match_all('/^\s+VITE_REVERB_APP_KEY:\s*(.+?)\s*$/m', $compose, $build);
        preg_match_all('/^\s+REVERB_APP_KEY:\s*(.+?)\s*$/m', $compose, $runtime);

        $this->assertCount(1, $build[1]);
        $this->assertCount(3, $runtime[1], 'app, queue e reverb');
        $this->assertStringStartsWith('${REVERB_APP_KEY:-', $build[1][0]);
        $this->assertSame([$build[1][0]], array_values(array_unique($runtime[1])));

        $this->assertStringContainsString('VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"', $this->read('.env.example'));
    }
}
