<?php

namespace ManualsChatbot\Services;

use InvalidArgumentException;
use ManualsChatbot\Data\SourceDocument;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Yaml\Yaml;

final class SourceReader
{
    public function __construct(private readonly Settings $settings) {}

    public function root(string $directory): string
    {
        $root = realpath($directory);
        if ($root === false || ! is_dir($root) || ! is_readable($root)) {
            throw new InvalidArgumentException('The manuals source directory is unavailable.');
        }

        return $root;
    }

    /** @return list<SourceDocument> */
    public function read(string $directory): array
    {
        $root = $this->root($directory);
        $documents = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            $relative = substr($file->getPathname(), strlen($root) + 1);
            $parts = explode(DIRECTORY_SEPARATOR, $relative);
            if (array_any($parts, fn (string $part): bool => str_starts_with($part, '_') || str_starts_with($part, '.'))) {
                continue;
            }
            if (strtolower($file->getFilename()) === 'readme.md' || strtolower($file->getExtension()) !== 'md') {
                continue;
            }
            $resolved = $file->getRealPath();
            if ($file->isLink() || $resolved === false || ! str_starts_with($resolved, $root.DIRECTORY_SEPARATOR) || ! $file->isFile()) {
                throw new InvalidArgumentException('Manual sources must be ordinary files inside the declared root.');
            }
            if ($file->getSize() > $this->settings->integer('max_source_bytes', 1024, 10485760)) {
                throw new InvalidArgumentException('A manual exceeds the configured source size.');
            }
            $text = file_get_contents($resolved);
            if ($text === false || ! mb_check_encoding($text, 'UTF-8')) {
                throw new InvalidArgumentException('Manual sources must be readable UTF-8.');
            }
            $text = str_replace(["\r\n", "\r"], "\n", $text);
            if (! preg_match('/\A---\n(.*?)\n---(?:\n|\z)(.*)\z/s', $text, $matches)) {
                throw new InvalidArgumentException('A manual requires YAML frontmatter.');
            }
            $metadata = Yaml::parse($matches[1], Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
            if (! is_array($metadata) || array_is_list($metadata)) {
                throw new InvalidArgumentException('Manual frontmatter must be a mapping.');
            }
            foreach (['title', 'last_validated'] as $key) {
                if (! isset($metadata[$key]) || ! is_string($metadata[$key]) || trim($metadata[$key]) === '') {
                    throw new InvalidArgumentException('Manual frontmatter requires string '.$key.'.');
                }
            }
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $metadata['last_validated'])) {
                throw new InvalidArgumentException('last_validated must be a quoted ISO date.');
            }
            foreach (['code_refs', 'related'] as $key) {
                if (! isset($metadata[$key]) || ! is_array($metadata[$key]) || ! array_is_list($metadata[$key]) || array_any($metadata[$key], fn (mixed $item): bool => ! is_string($item))) {
                    throw new InvalidArgumentException('Manual frontmatter requires string list '.$key.'.');
                }
            }
            // Only editorial metadata is retained; it never grants retrieval access.
            $metadata = array_intersect_key($metadata, array_flip(['title', 'last_validated', 'code_refs', 'related']));
            $path = str_replace(DIRECTORY_SEPARATOR, '/', $relative);
            $documents[] = new SourceDocument($path, substr($path, 0, -3), $metadata['title'], trim($matches[2]), hash('sha256', $text), $metadata);
        }
        usort($documents, fn (SourceDocument $left, SourceDocument $right): int => strcmp($left->relativePath, $right->relativePath));

        return $documents;
    }
}
