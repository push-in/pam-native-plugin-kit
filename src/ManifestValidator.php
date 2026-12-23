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

    /**
     * Code of the diagnostic for a README compatibility row that does not
     * match pamNative: `| PAM Native | X to < Y | From `pam-native.plugin.json` … |`.
     */
    public const string README_COMPATIBILITY = 'readme-compatibility';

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
        $packageRoot = dirname(realpath($path) ?: $path);
        $result = $this->check($document, $manifest, $packageRoot);

        return new ValidationResult([...$result->diagnostics, ...$this->readmeDiagnostics($manifest, $packageRoot)]);
    }

    /**
     * The package README's compatibility row, when it says it comes from this
     * manifest, must show its range: plugin READMEs once promised "0.8.0 to
     * < 2.0.0" while the manifest asked for 1.53.1, and Composer and the CLI
     * refused the versions in between. A README without that row, or whose
     * row names another source (`From `composer.json``), is not checked.
     *
     * @param array<mixed> $manifest
     * @return list<Diagnostic>
     */
    private function readmeDiagnostics(array $manifest, string $packageRoot): array
    {
        $readme = $packageRoot.DIRECTORY_SEPARATOR.'README.md';
        if (!is_file($readme)) {
            return [];
        }
        $size = filesize($readme);
        $contents = $size === false || $size > self::MAX_BYTES ? false : file_get_contents($readme);
        if ($contents === false) {
            return [new Diagnostic(DiagnosticSeverity::Error, 'README.md', 'README.md cannot be read or exceeds the one MiB safety limit.', self::README_COMPATIBILITY)];
        }

        $compatibility = $manifest['pamNative'] ?? null;
        $minimum = is_array($compatibility) ? ($compatibility['minimum'] ?? null) : null;
        $maximum = is_array($compatibility) ? ($compatibility['maximumExclusive'] ?? null) : null;
        if (!is_string($minimum) || !is_string($maximum)) {
            // The schema already reports a missing or malformed pamNative.
            return [];
        }

        $diagnostics = [];
        foreach (preg_split('/\R/', $contents) ?: [] as $index => $line) {
            $cells = array_map('trim', explode('|', trim($line)));
            // "| PAM Native | X to < Y | From `pam-native.plugin.json`… |" splits into
            // ['', 'PAM Native', 'X to < Y', 'From …', ''].
            if (count($cells) < 5 || $cells[0] !== '' || $cells[1] !== 'PAM Native'
                || !str_starts_with($cells[3], 'From `pam-native.plugin.json`')) {
                continue;
            }
            $expected = "{$minimum} to < {$maximum}";
            if ($cells[2] !== $expected) {
                $diagnostics[] = new Diagnostic(
                    DiagnosticSeverity::Error,
                    'README.md:'.($index + 1),
                    "README says PAM Native \"{$cells[2]}\" from pam-native.plugin.json, but the manifest's pamNative is \"{$expected}\".",
                    self::README_COMPATIBILITY,
                );
            }
        }

        return $diagnostics;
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

        // Option flags (PAM Native 1.57.0): rules the core enforces on top of its schema.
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
            $fragments = [
                'android.manifest' => is_array($flag['android'] ?? null) ? ($flag['android']['manifest'] ?? null) : null,
                'ios.infoPlist' => is_array($flag['ios'] ?? null) ? ($flag['ios']['infoPlist'] ?? null) : null,
            ];
            if ($fragments['android.manifest'] === null && $fragments['ios.infoPlist'] === null) {
                $diagnostics[] = $this->error($path, 'Option must declare android.manifest or ios.infoPlist.');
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
