<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/** Every type that `src/` declares, for the tests of the package as a whole. */
final class SourceTypes
{
    /** @return list<ReflectionClass<object>> */
    public static function all(): array
    {
        $root = \dirname(__DIR__, 2) . '/src/';
        $types = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof SplFileInfo) {
                continue;
            }

            $name = 'KaririCode\\AI\\Agent\\' . strtr(substr($file->getPathname(), \strlen($root), -4), '/', '\\');
            if (class_exists($name) || interface_exists($name) || enum_exists($name)) {
                $types[] = new ReflectionClass($name);
            }
        }

        return $types;
    }
}
