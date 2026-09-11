<?php

namespace ManualsChatbot\Tests;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use ManualsChatbot\Services\Settings;
use ManualsChatbot\Services\SourceReader;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class SourceReaderTest extends TestCase
{
    private string $directory;

    private SourceReader $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/manuals-unit-'.bin2hex(random_bytes(8));
        mkdir($this->directory);
        $configuration = require __DIR__.'/../config/manuals-chatbot.php';
        $repository = $this->createStub(Repository::class);
        $repository->method('get')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => $configuration[substr($key, strlen('manuals-chatbot.'))] ?? $default);
        $this->reader = new SourceReader(new Settings($repository));
    }

    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->isDir() && ! $file->isLink()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    public function test_sources_ignore_editorial_files_and_preserve_romanian_frozen_text(): void
    {
        file_put_contents($this->directory.'/README.md', 'not frontmatter');
        file_put_contents($this->directory.'/_template.md', 'not frontmatter');
        mkdir($this->directory.'/_drafts');
        file_put_contents($this->directory.'/_drafts/hidden.md', 'not frontmatter');
        file_put_contents($this->directory.'/manual.md', $this->manual());
        $documents = $this->reader->read($this->directory);
        self::assertCount(1, $documents);
        self::assertSame('manual.md', $documents[0]->relativePath);
        self::assertSame('manual', $documents[0]->slug);
        self::assertSame("# Manual\n\n## Acces\n\nÎndrumări și informații.", $documents[0]->markdown);
        self::assertSame('2026-09-11', $documents[0]->frontmatter['last_validated']);
    }

    public function test_content_hash_changes_for_frontmatter_and_body(): void
    {
        file_put_contents($this->directory.'/manual.md', $this->manual());
        $before = $this->reader->read($this->directory)[0]->contentHash;
        file_put_contents($this->directory.'/manual.md', str_replace('2026-09-11', '2026-09-12', $this->manual()));
        self::assertNotSame($before, $this->reader->read($this->directory)[0]->contentHash);
    }

    public function test_symlink_source_outside_declared_root_is_rejected(): void
    {
        symlink(__FILE__, $this->directory.'/escape.md');
        $this->expectException(InvalidArgumentException::class);
        $this->reader->read($this->directory);
    }

    public function test_invalid_utf8_is_rejected(): void
    {
        file_put_contents($this->directory.'/manual.md', $this->manual()."\xFF");
        $this->expectException(InvalidArgumentException::class);
        $this->reader->read($this->directory);
    }

    public function test_non_mapping_frontmatter_is_rejected(): void
    {
        file_put_contents($this->directory.'/manual.md', "---\n- title\n---\n# Manual");
        $this->expectException(InvalidArgumentException::class);
        $this->reader->read($this->directory);
    }

    public function test_non_string_editorial_references_are_rejected(): void
    {
        file_put_contents($this->directory.'/manual.md', str_replace('code_refs: []', 'code_refs: [42]', $this->manual()));
        $this->expectException(InvalidArgumentException::class);
        $this->reader->read($this->directory);
    }

    private function manual(): string
    {
        return "---\ntitle: Manual\ncode_refs: []\nrelated: []\nlast_validated: '2026-09-11'\n---\n# Manual\n\n## Acces\n\nÎndrumări și informații.\n";
    }
}
