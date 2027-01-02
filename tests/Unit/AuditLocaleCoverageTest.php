<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class AuditLocaleCoverageTest extends TestCase
{
    public function test_literal_translation_keys_exist_in_both_catalogs_with_their_parameters(): void
    {
        $root = dirname(__DIR__, 2);
        $catalogs = [];
        foreach (['fa-AF', 'ps-AF'] as $locale) {
            $catalogs[$locale] = json_decode(file_get_contents("$root/lang/$locale.json"), true, flags: JSON_THROW_ON_ERROR);
        }
        $validation = [];
        foreach (array_keys($catalogs) as $locale) {
            $validation[$locale] = require "$root/lang/$locale/validation.php";
        }
        $keys = [];
        foreach (['app', 'resources/js/components', 'resources/js/pages'] as $path) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$path"));
            foreach ($files as $file) {
                if (! $file->isFile() || ! in_array($file->getExtension(), ['php', 'tsx', 'ts'], true)) {
                    continue;
                }
                preg_match_all('~(?:\b__|\bt)\(\s*([\'"])([A-Za-z][^\'"\n\\\\]{3,})\1\s*[,)]~', file_get_contents($file->getPathname()), $matches);
                foreach ($matches[2] as $key) {
                    $keys[$key] = $file->getFilename();
                }
            }
        }
        $this->assertGreaterThan(100, count($keys));
        $errors = [];
        foreach ($keys as $key => $file) {
            foreach ($catalogs as $locale => $catalog) {
                if (str_starts_with($key, 'validation.')) {
                    $message = $validation[$locale][substr($key, 11)] ?? '';
                    if (! str_contains($message, ':attribute')) {
                        $errors[] = "$locale / $file / $key";
                    }

                    continue;
                }
                if (trim($catalog[$key] ?? '') === '' || $this->parameters($key) !== $this->parameters($catalog[$key])) {
                    $errors[] = "$locale / $file / $key";
                }
            }
        }
        $this->assertSame([], $errors);
    }

    /** @return list<string> */
    private function parameters(string $value): array
    {
        preg_match_all('/:[a-zA-Z_][a-zA-Z0-9_]*/', $value, $parameters);
        sort($parameters[0]);

        return $parameters[0];
    }
}
