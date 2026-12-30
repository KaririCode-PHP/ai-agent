<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support;

/** The files and the types of this repository, for the conformance tests. */
final readonly class SourceTree
{
    private const string ROOT = __DIR__ . '/../../';
    private const string NAMESPACE = 'KaririCode\AI\Agent\\';

    private function __construct() {}

    public static function read(string $file): string
    {
        return (string) file_get_contents(self::ROOT . $file);
    }

    /** @return array<string, string> the code of every PHP file below a folder, by its path in that folder */
    public static function files(string $folder): array
    {
        $root = (string) realpath(self::ROOT . $folder);
        $files = [];
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

        foreach ($entries as $file) {
            \assert($file instanceof \SplFileInfo);
            if ('php' === $file->getExtension()) {
                $files[substr($file->getPathname(), \strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    /** @return array<string, \ReflectionClass<object>> every type of src/, by its name after the namespace of the package */
    public static function types(): array
    {
        $types = [];

        foreach (array_keys(self::files('src')) as $file) {
            $name = strtr(substr($file, 0, -4), '/', '\\');
            $class = self::NAMESPACE . $name;
            \assert(class_exists($class) || interface_exists($class));
            $types[$name] = new \ReflectionClass($class);
        }

        return $types;
    }

    /**
     * @param \ReflectionClass<covariant object> $type
     *
     * @return array<string, \ReflectionMethod> the methods that a type declares itself, by their names
     */
    public static function methods(\ReflectionClass $type): array
    {
        $methods = [];

        foreach ($type->getMethods() as $method) {
            // PHP itself declares cases() and from() of an enum.
            if ($method->getDeclaringClass()->getName() === $type->getName() && $method->isUserDefined()) {
                $methods[$method->getName()] = $method;
            }
        }

        return $methods;
    }
}
