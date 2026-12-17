<?php

declare(strict_types=1);

namespace Pam\Native\PluginKit;

use JsonException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Helper;
use Opis\JsonSchema\Validator;

final class ManifestValidator
{
    private const int MAX_BYTES = 1_048_576;

    private const int MAX_SCHEMA_ERRORS = 100;

    /** Manifest fields naming files or directories that must exist inside the package. */
    private const array PACKAGE_PATHS = [
        'android' => ['sourceDirs', 'resourceDirs', 'assetDirs', 'jniLibDirs', 'localAars'],
        'ios' => ['sourceDirs', 'resourceDirs'],
    ];

    private CoreSchema $schema;

    /** @param CoreSchema|null $schema defaults to the installed core's schema (CoreSchema::locate()) */
    public function __construct(?CoreSchema $schema = null)
    {
        $this->schema = $schema ?? CoreSchema::locate();
    }

    public function schema(): CoreSchema
    {
        return $this->schema;
    }

    public function validateFile(string $path): ValidationResult
    {
        if (!is_file($path)) {
            return $this->failure('$', "Manifest does not exist: {$path}");
        }

        $size = filesize($path);
        if ($size === false || $size > self::MAX_BYTES) {
            return $this->failure('$', 'Manifest exceeds the one MiB safety limit.');
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            return $this->failure('$', 'Manifest cannot be read.');
        }

        try {
            $document = json_decode($contents, false, flags: JSON_THROW_ON_ERROR);
            $manifest = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return $this->failure('$', 'Invalid JSON: '.$exception->getMessage());
        }

        if (!is_object($document) || !is_array($manifest)) {
            return $this->failure('$', 'Manifest must be a JSON object.');
        }

        // The decoded object keeps {} and [] apart for the schema; the array
        // form drives the package checks.
        return $this->check($document, $manifest, dirname(realpath($path) ?: $path));
    }

    /**
     * Validates a decoded manifest. Empty PHP arrays are read as JSON lists;
     * pass a stdClass for an empty object, or use validateFile().
     *
     * @param array<string, mixed> $manifest
     */
    public function validate(array $manifest, string $packageRoot): ValidationResult
    {
        return $this->check(Helper::toJSON($manifest), $manifest, $packageRoot);
    }

    /** @param array<string, mixed> $manifest */
    private function check(mixed $document, array $manifest, string $packageRoot): ValidationResult
    {
        $diagnostics = $this->schemaDiagnostics($document, $manifest);

        $capabilities = $manifest['capabilities'] ?? [];
        if (is_array($capabilities)) {
            $seenCapabilities = [];
            foreach (['required', 'optional'] as $kind) {
                $values = $capabilities[$kind] ?? [];
                foreach (is_array($values) ? $values : [] as $index => $capability) {
                    if (!is_string($capability)) {
                        continue;
                    }
                    if (isset($seenCapabilities[$capability])) {
                        $diagnostics[] = $this->error(
                            '$.capabilities.'.$kind.'['.$index.']',
                            'Capability names must be unique across required and optional lists.',
                        );
                    }
                    $seenCapabilities[$capability] = true;
                }
            }
        }

        $compatibility = $manifest['pamNative'] ?? null;
        $minimum = is_array($compatibility) ? ($compatibility['minimum'] ?? null) : null;
        $maximum = is_array($compatibility) ? ($compatibility['maximumExclusive'] ?? null) : null;
        if (is_string($minimum) && is_string($maximum) && $this->semanticVersion($minimum)
            && $this->semanticVersion($maximum) && version_compare($minimum, $maximum, '>=')) {
            $diagnostics[] = $this->error('$.pamNative', 'minimum must be lower than maximumExclusive.');
        }

        $bindingNames = [];
        foreach (['modules', 'views'] as $collection) {
            $bindings = $manifest[$collection] ?? [];
            foreach (is_array($bindings) ? $bindings : [] as $index => $binding) {
                $name = is_array($binding) ? ($binding['name'] ?? null) : null;
                if (!is_string($name)) {
                    continue;
                }
                if (isset($bindingNames[$name])) {
                    $diagnostics[] = $this->error('$.'.$collection.'['.$index.'].name', 'Native binding name is duplicated.');
                }
                $bindingNames[$name] = true;
            }
        }

        foreach (self::PACKAGE_PATHS as $platform => $fields) {
            $configuration = $manifest[$platform] ?? [];
            if (!is_array($configuration)) {
                continue;
            }
            foreach ($fields as $field) {
                $paths = $configuration[$field] ?? [];
                foreach (is_array($paths) ? $paths : [$paths] as $index => $relative) {
                    $path = '$.'.$platform.'.'.$field.(is_array($paths) ? '['.$index.']' : '');
                    $this->packagePath($packageRoot, $relative, $path, $diagnostics);
                }
            }
        }

        // Option flags (PAM Native 1.57.0; ios.entitlements from 1.59.1): rules
        // the core enforces on top of its schema.
        $options = $manifest['options'] ?? null;
        $flags = is_array($options) ? ($options['flags'] ?? []) : [];
        foreach (is_array($flags) ? $flags : [] as $name => $flag) {
            if (!is_array($flag)) {
                continue;
            }
            $path = '$.options.flags.'.$name;
            $description = $flag['description'] ?? null;
            // The core counts bytes; the schema's maxLength counts characters.
            if (is_string($description) && (strpbrk($description, "\n\r\0") !== false || strlen($description) > 512)) {
                $diagnostics[] = $this->error($path.'.description', 'Option description must be one line of at most 512 bytes.');
            }
            $ios = is_array($flag['ios'] ?? null) ? $flag['ios'] : [];
            $fragments = [
                'android.manifest' => is_array($flag['android'] ?? null) ? ($flag['android']['manifest'] ?? null) : null,
                'ios.infoPlist' => $ios['infoPlist'] ?? null,
                'ios.entitlements' => $ios['entitlements'] ?? null,
            ];
            if (array_filter($fragments, static fn (mixed $fragment): bool => $fragment !== null) === []) {
                $diagnostics[] = $this->error($path, 'Option must declare android.manifest, ios.infoPlist or ios.entitlements.');
            }
            foreach ($fragments as $key => $relative) {
                if ($relative !== null) {
                    $this->packagePath($packageRoot, $relative, $path.'.'.$key, $diagnostics, true);
                }
            }
        }

        $packages = is_array($manifest['ios'] ?? null) ? ($manifest['ios']['swiftPackages'] ?? []) : [];
        $urls = [];
        foreach (is_array($packages) ? $packages : [] as $index => $package) {
            $url = is_array($package) ? ($package['url'] ?? null) : null;
            if (!is_string($url)) {
                continue;
            }
            if (isset($urls[$url])) {
                $diagnostics[] = $this->error('$.ios.swiftPackages['.$index.'].url', 'Swift package URL is duplicated.');
            }
            $urls[$url] = true;
        }

        $extensions = is_array($manifest['ios'] ?? null) ? ($manifest['ios']['extensions'] ?? []) : [];
        foreach (is_array($extensions) ? $extensions : [] as $index => $extension) {
            if (is_array($extension) && ($extension['sourceDirs'] ?? []) === []) {
                $diagnostics[] = $this->error('$.ios.extensions['.$index.'].sourceDirs', 'Extension requires source directories.');
            }
        }

        return new ValidationResult($diagnostics);
    }

    /**
     * Everything the core's JSON schema says about the manifest: unknown keys
     * at any level, types, patterns, bounds and required fields.
     *
     * @param array<string, mixed> $manifest
     * @return list<Diagnostic>
     */
    private function schemaDiagnostics(mixed $document, array $manifest): array
    {
        $validator = new Validator();
        $validator->setStopAtFirstError(false);
        $validator->setMaxErrors(self::MAX_SCHEMA_ERRORS);
        $error = $validator->validate($document, $this->schema->document())->error();
        if ($error === null) {
            return [];
        }

        $source = $this->schema->describe();
        $diagnostics = [];
        $seen = [];
        $formatter = new ErrorFormatter();
        $leaves = $formatter->format(
            $error,
            true,
            static fn (ValidationError $leaf, string $message): array => [$leaf, $formatter->formatErrorMessage($leaf, $message)],
            static fn (ValidationError $leaf): string => '',
        );
        foreach ($leaves[''] ?? [] as [$leaf, $message]) {
            $path = $this->jsonPath($leaf->data()->fullPath(), $manifest);
            if ($leaf->keyword() === 'additionalProperties') {
                foreach ($leaf->args()['properties'] ?? [] as $property) {
                    $entry = [$path.'.'.$property, "Unknown property: the {$source} does not allow it."];
                    if (!isset($seen[implode("\0", $entry)])) {
                        $seen[implode("\0", $entry)] = true;
                        $diagnostics[] = $this->error(...$entry);
                    }
                }
                continue;
            }
            $entry = [$path, $message.'.'];
            if (!isset($seen[implode("\0", $entry)])) {
                $seen[implode("\0", $entry)] = true;
                $diagnostics[] = $this->error(...$entry);
            }
        }

        return $diagnostics;
    }

    /**
     * JSON Schema data path (["ios", "swiftPackages", 0, "url"]) in the kit's
     * notation ($.ios.swiftPackages[0].url). A numeric key is an index only
     * when the value it belongs to is a list.
     *
     * @param list<int|string> $segments
     */
    private function jsonPath(array $segments, mixed $value): string
    {
        $path = '$';
        foreach ($segments as $segment) {
            $list = is_array($value) && array_is_list($value);
            $path .= $list ? '['.$segment.']' : '.'.$segment;
            $value = is_array($value) ? ($value[$segment] ?? null) : null;
        }

        return $path;
    }

    /** @param list<Diagnostic> $diagnostics */
    private function packagePath(string $packageRoot, mixed $relative, string $path, array &$diagnostics, bool $file = false): void
    {
        // Type and shape errors already come from the schema.
        if (!is_string($relative) || !$this->safeRelativePath($relative)) {
            return;
        }
        $candidate = realpath($packageRoot.DIRECTORY_SEPARATOR.$relative);
        $root = realpath($packageRoot);
        if ($candidate === false || $root === false || !str_starts_with($candidate, $root.DIRECTORY_SEPARATOR)) {
            $diagnostics[] = $this->error($path, 'Path does not exist inside the package.');
        } elseif ($file && !is_file($candidate)) {
            $diagnostics[] = $this->error($path, 'Path must be a file.');
        }
    }

    private function semanticVersion(string $value): bool
    {
        return preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9.-]+)?$/D', $value) === 1;
    }

    private function safeRelativePath(string $path): bool
    {
        if ($path === '' || str_starts_with($path, '/') || str_starts_with($path, '\\') || str_contains($path, "\0")) {
            return false;
        }
        foreach (preg_split('~[/\\\\]+~', $path) ?: [] as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return false;
            }
        }
        return true;
    }

    private function error(string $path, string $message): Diagnostic
    {
        return new Diagnostic(DiagnosticSeverity::Error, $path, $message);
    }

    private function failure(string $path, string $message): ValidationResult
    {
        return new ValidationResult([$this->error($path, $message)]);
    }
}
