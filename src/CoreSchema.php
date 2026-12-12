<?php

declare(strict_types=1);

namespace Pam\Native\PluginKit;

use Composer\InstalledVersions;
use JsonException;
use RuntimeException;

/**
 * The plugin manifest schema of PAM Native, the source of truth for which
 * manifest keys and values the core accepts.
 *
 * The kit validates against the schema of the pushinbr/pam-native installed
 * next to it, so a key a newer core adds (or an older one lacks) is judged by
 * the core the plugin is actually built with. Without an installed core it
 * falls back to the copy in resources/, taken from the release in
 * BUNDLED_CORE_VERSION; the package tests compare that copy with the latest
 * core release.
 */
final readonly class CoreSchema
{
    public const string CORE_PACKAGE = 'pushinbr/pam-native';

    /** Core release the bundled copy was taken from. */
    public const string BUNDLED_CORE_VERSION = '1.56.0';

    /** Location of the schema inside the pushinbr/pam-native package. */
    public const string CORE_RELATIVE_PATH = 'packages/native/resources/pam-native.plugin.schema.json';

    private const int MAX_BYTES = 1_048_576;

    private function __construct(
        public string $path,
        /** Core release the schema belongs to, as X.Y.Z, or null for a development checkout. */
        public ?string $coreVersion,
        public bool $installed,
    ) {
    }

    /** The installed core's schema, or the bundled copy when no core is installed. */
    public static function locate(): self
    {
        return self::installed() ?? self::bundled();
    }

    public static function installed(): ?self
    {
        if (!class_exists(InstalledVersions::class) || !InstalledVersions::isInstalled(self::CORE_PACKAGE)) {
            return null;
        }
        $root = InstalledVersions::getInstallPath(self::CORE_PACKAGE);
        if ($root === null) {
            return null;
        }
        $path = $root.'/'.self::CORE_RELATIVE_PATH;
        if (!is_file($path)) {
            return null;
        }

        return new self(
            realpath($path) ?: $path,
            self::releaseVersion(InstalledVersions::getPrettyVersion(self::CORE_PACKAGE)),
            true,
        );
    }

    public static function bundled(): self
    {
        return new self(dirname(__DIR__).'/resources/pam-native.plugin.schema.json', self::BUNDLED_CORE_VERSION, false);
    }

    /** "1.56.0" for v1.56.0 or 1.56.0; null for branches and other non-release versions. */
    public static function releaseVersion(?string $version): ?string
    {
        if ($version === null || preg_match('/^v?([0-9]+\.[0-9]+\.[0-9]+)$/D', $version, $match) !== 1) {
            return null;
        }

        return $match[1];
    }

    /** Human description used in diagnostics and CLI output. */
    public function describe(): string
    {
        $version = $this->coreVersion ?? 'development';

        return $this->installed
            ? self::CORE_PACKAGE.' '.$version.' plugin schema'
            : 'bundled '.self::CORE_PACKAGE.' '.$version.' plugin schema';
    }

    /**
     * The schema ready for a JSON Schema validator. JSON Schema patterns are
     * ECMA-262 regular expressions; PCRE has no \uXXXX escape, so those become
     * \x{XXXX} (same code point, PCRE syntax).
     */
    public function document(): object
    {
        $size = is_file($this->path) ? filesize($this->path) : false;
        if ($size === false || $size > self::MAX_BYTES) {
            throw new RuntimeException("Plugin schema is missing or too large: {$this->path}");
        }
        $contents = file_get_contents($this->path);
        if ($contents === false) {
            throw new RuntimeException("Plugin schema cannot be read: {$this->path}");
        }
        try {
            $schema = json_decode($contents, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("Plugin schema is not valid JSON ({$this->path}): {$exception->getMessage()}");
        }
        if (!is_object($schema)) {
            throw new RuntimeException("Plugin schema must be a JSON object: {$this->path}");
        }

        return self::pcrePatterns($schema);
    }

    private static function pcrePatterns(mixed $node): mixed
    {
        if (is_array($node)) {
            return array_map(self::pcrePatterns(...), $node);
        }
        if (!is_object($node)) {
            return $node;
        }
        foreach (get_object_vars($node) as $key => $value) {
            $node->{$key} = $key === 'pattern' && is_string($value)
                ? preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)\\\\u([0-9A-Fa-f]{4})/', '$1\\x{$2}', $value)
                : self::pcrePatterns($value);
        }

        return $node;
    }
}
