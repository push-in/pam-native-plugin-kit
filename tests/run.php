<?php

declare(strict_types=1);

require_once dirname(__DIR__).'/vendor/autoload.php';

use Pam\Native\PluginKit\ConformanceRunner;
use Pam\Native\PluginKit\CoreSchema;
use Pam\Native\PluginKit\Idl\IdlCompiler;
use Pam\Native\PluginKit\Idl\IdlException;
use Pam\Native\PluginKit\ManifestValidator;
use Pam\Native\PluginKit\Scaffolder;

$tests = [];
$test = static function (string $name, Closure $callback) use (&$tests): void {
    $tests[$name] = $callback;
};
$expect = static function (bool $condition, string $message = 'Expectation failed'): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$temporary = static function (string $prefix): string {
    $root = sys_get_temp_dir().'/'.$prefix.'-'.bin2hex(random_bytes(8));
    mkdir($root, 0777, true);

    return $root;
};
$remove = static function (string $root): void {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $entry) {
        $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
};
$paths = static fn ($result): array => array_map(static fn ($diagnostic): string => $diagnostic->path, $result->diagnostics);

$test('validates complete cross-platform manifests', static function () use ($expect): void {
    $root = sys_get_temp_dir().'/pam-plugin-kit-'.bin2hex(random_bytes(8));
    mkdir($root.'/android/src', 0777, true);
    mkdir($root.'/ios/Sources', 0777, true);
    $result = (new ManifestValidator())->validate([
        'version' => 1,
        'protocol' => 1,
        'pamNative' => ['minimum' => '0.6.0', 'maximumExclusive' => '0.7.0'],
        'capabilities' => [
            'required' => ['runtime.modules.v1', 'wire.binary.v1'],
            'optional' => ['renderer.incremental.v1'],
        ],
        'android' => ['sourceDirs' => ['android/src']],
        'ios' => ['sourceDirs' => ['ios/Sources']],
        'modules' => [[
            'name' => 'example.session',
            'class' => 'dev.pam.example.SessionModule',
            'iosClass' => 'PamExample.SessionModule',
        ]],
    ], $root);
    $expect($result->passed(), 'A complete manifest must pass.');
    rmdir($root.'/android/src');
    rmdir($root.'/android');
    rmdir($root.'/ios/Sources');
    rmdir($root.'/ios');
    rmdir($root);
});

$test('rejects malformed and duplicated capabilities', static function () use ($expect): void {
    $result = (new ManifestValidator())->validate([
        'version' => 1,
        'protocol' => 1,
        'pamNative' => ['minimum' => '0.8.0', 'maximumExclusive' => '2.0.0'],
        'capabilities' => [
            'required' => ['wire.binary.v1'],
            'optional' => ['wire.binary.v1', 'INVALID'],
        ],
    ], dirname(__DIR__));
    $expect(!$result->passed(), 'Duplicated or malformed capabilities must fail.');
    $paths = array_map(static fn ($diagnostic): string => $diagnostic->path, $result->diagnostics);
    $expect(in_array('$.capabilities.optional[0]', $paths, true));
    $expect(in_array('$.capabilities.optional[1]', $paths, true));
});

$test('rejects duplicate bindings and traversal', static function () use ($expect): void {
    $result = (new ManifestValidator())->validate([
        'version' => 1,
        'protocol' => 1,
        'pamNative' => ['minimum' => '0.6.0', 'maximumExclusive' => '0.7.0'],
        'android' => ['sourceDirs' => ['../outside']],
        'modules' => [
            ['name' => 'example.echo', 'class' => 'dev.pam.Echo'],
            ['name' => 'example.echo', 'class' => 'dev.pam.Other'],
        ],
    ], dirname(__DIR__));
    $expect(!$result->passed(), 'Unsafe duplicated manifest must fail.');
    $paths = array_map(static fn ($diagnostic): string => $diagnostic->path, $result->diagnostics);
    $expect(in_array('$.android.sourceDirs[0]', $paths, true));
    $expect(in_array('$.modules[1].name', $paths, true));
});

$test('generates equivalent integer enums and records', static function () use ($expect): void {
    $generated = (new IdlCompiler())->compile([
        'version' => 1,
        'namespace' => 'Pam.Auth',
        'enums' => [
            'SessionState' => ['Unknown' => 1, 'Authenticated' => 2, 'Expired' => 3],
        ],
        'records' => [
            'Session' => ['identifier' => 'string', 'state' => 'SessionState', 'email' => 'string?'],
        ],
    ]);
    $expect(str_contains($generated['php'], 'enum SessionState: int'));
    $expect(str_contains($generated['php'], 'case Authenticated = 2;'));
    $expect(str_contains($generated['kotlin'], 'enum class SessionState(val value: Int)'));
    $expect(str_contains($generated['swift'], 'public enum SessionState: Int, Sendable'));
    $expect(str_contains($generated['php'], 'final readonly class Session'));
    $expect(str_contains($generated['kotlin'], 'data class Session'));
    $expect(str_contains($generated['swift'], 'public struct Session: Sendable'));
});

$test('rejects non-sequential coded variants', static function () use ($expect): void {
    try {
        (new IdlCompiler())->compile([
            'version' => 1,
            'namespace' => 'Pam.Auth',
            'enums' => ['SessionState' => ['Unknown' => 1, 'Expired' => 3]],
        ]);
        $expect(false, 'Non-sequential enum unexpectedly compiled.');
    } catch (IdlException $exception) {
        $expect(str_contains($exception->getMessage(), 'expected 2'));
    }
});

$test('scaffolds a certifiable cross-platform package', static function () use ($expect): void {
    $root = sys_get_temp_dir().'/pam-plugin-scaffold-'.bin2hex(random_bytes(8));
    (new Scaffolder())->create('acme/pam-native-example', $root);
    $expect(is_file($root.'/composer.json'));
    $expect(is_file($root.'/android/src/main/kotlin/dev/pam/acme/pamnativeexample/PamNativeExampleModule.kt'));
    $expect(is_file($root.'/ios/Sources/PamNativeExampleModule.swift'));
    $expect(is_file($root.'/.github/workflows/ci.yml'));
    $composer = file_get_contents($root.'/composer.json');
    $workflow = file_get_contents($root.'/.github/workflows/ci.yml');
    $expect(is_string($composer) && str_contains($composer, '"php": "^8.5"'));
    $core = CoreSchema::installed();
    $expect($core !== null && $core->coreVersion !== null, 'The package tests need a released pushinbr/pam-native installed.');
    [$major, $minor] = explode('.', $core->coreVersion);
    $expect(is_string($composer) && str_contains($composer, '"pushinbr/pam-native": "^'.$major.'.'.$minor.'"'));
    $manifest = json_decode((string) file_get_contents($root.'/pam-native.plugin.json'), true, flags: JSON_THROW_ON_ERROR);
    $expect($manifest['pamNative'] === ['minimum' => $major.'.'.$minor.'.0', 'maximumExclusive' => ($major + 1).'.0.0'], 'A new plugin targets the installed core series.');
    $expect(is_file(dirname(__DIR__).'/'.$manifest['$schema']), 'The $schema hint must name the schema inside an installed pushinbr/pam-native.');
    $expect(is_string($workflow) && str_contains($workflow, "php-version: '8.5'"));
    $result = (new ManifestValidator())->validateFile($root.'/pam-native.plugin.json');
    $expect($result->passed(), 'Generated manifest must pass Plugin Kit validation.');
    $generated = (new IdlCompiler())->compileFile($root.'/pam-native.idl.json');
    $expect(str_contains($generated['swift'], 'OperationState'));
    $conformance = (new ConformanceRunner())->run($root);
    $expect($conformance->passed(), 'Generated plugin must pass portable conformance.');
    $report = $conformance->toArray();
    $expect($report['schemaVersion'] === 1);
    $expect($report['surfaceCode'] === 2);
    $expect($report['resultCode'] === 1);
    $expect(array_column($report['checks'], 'checkCode') === range(1, 8));
    foreach ($report['checks'] as $check) {
        $expect($check['resultCode'] === 1);
        $expect(is_string($check['evidenceSha256']) && strlen($check['evidenceSha256']) === 64);
    }
    $command = escapeshellarg(PHP_BINARY).' '
        .escapeshellarg(dirname(__DIR__).'/bin/pam-native-plugin').' conformance '
        .escapeshellarg($root).' --json';
    exec($command, $lines, $exitCode);
    $expect($exitCode === 0, 'Conformance CLI must accept a generated plugin.');
    $cliReport = json_decode(implode("\n", $lines), true, flags: JSON_THROW_ON_ERROR);
    $expect($cliReport === $report, 'CLI and library conformance reports must be identical.');

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
});

$test('fails conformance without reading symlinked IDL evidence', static function () use ($expect): void {
    $root = sys_get_temp_dir().'/pam-plugin-conformance-'.bin2hex(random_bytes(8));
    (new Scaffolder())->create('acme/pam-native-example', $root);
    $outside = sys_get_temp_dir().'/pam-plugin-outside-'.bin2hex(random_bytes(8)).'.json';
    file_put_contents($outside, '{"version":1,"namespace":"Outside.Contract"}', LOCK_EX);
    unlink($root.'/pam-native.idl.json');
    symlink($outside, $root.'/pam-native.idl.json');

    $report = (new ConformanceRunner())->run($root);
    $expect(!$report->passed(), 'Symlinked IDL must fail conformance.');
    $checks = $report->toArray()['checks'];
    $expect($checks[1]['checkCode'] === 2 && $checks[1]['resultCode'] === 2);
    $expect($checks[2]['checkCode'] === 3 && $checks[2]['resultCode'] === 2);
    $expect($checks[1]['evidenceSha256'] === null);

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $entry) {
        $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
    unlink($outside);
});

$test('validates integer-coded iOS integration metadata', static function () use ($expect): void {
    $root = sys_get_temp_dir().'/pam-plugin-ios-'.bin2hex(random_bytes(8));
    mkdir($root.'/ios/Sources', 0777, true);
    $manifest = [
        'version' => 1,
        'protocol' => 1,
        'pamNative' => ['minimum' => '0.6.0', 'maximumExclusive' => '0.7.0'],
        'ios' => [
            'sourceDirs' => ['ios/Sources'],
            'swiftPackages' => [[
                'url' => 'https://github.com/vendor/sdk.git',
                'requirement' => ['kind' => 2, 'value' => '4.2.0'],
                'products' => ['VendorSDK'],
            ]],
            'frameworks' => ['AuthenticationServices'],
            'extensions' => [],
        ],
    ];
    $validator = new ManifestValidator();
    $expect($validator->validate($manifest, $root)->passed());
    $manifest['ios']['swiftPackages'][0]['requirement']['kind'] = 0;
    $result = $validator->validate($manifest, $root);
    $expect(!$result->passed(), 'String/zero-based iOS variants must fail.');
    $paths = array_map(static fn ($diagnostic): string => $diagnostic->path, $result->diagnostics);
    $expect(in_array('$.ios.swiftPackages[0].requirement.kind', $paths, true));
    rmdir($root.'/ios/Sources');
    rmdir($root.'/ios');
    rmdir($root);
});

$test('validates against the installed core schema, the official share-extension manifest included', static function () use ($expect, $temporary, $remove, $paths): void {
    $root = $temporary('pam-plugin-share');
    copy(__DIR__.'/fixtures/share-extension/pam-native.plugin.json', $root.'/pam-native.plugin.json');
    mkdir($root.'/android/src/main/kotlin', 0777, true);
    mkdir($root.'/ios/Sources', 0777, true);
    // The extension's directory and files ship in the package; the core and the kit resolve them.
    mkdir($root.'/ios/ShareExtension', 0777, true);
    file_put_contents($root.'/ios/ShareExtension/PamShareExtension.entitlements', '<plist/>');
    file_put_contents($root.'/ios/ShareExtension/Info.plist', '<plist/>');
    $validator = new ManifestValidator();
    $expect($validator->schema()->installed, 'The installed pushinbr/pam-native schema must be preferred.');
    $result = $validator->validateFile($root.'/pam-native.plugin.json');
    $expect($result->passed(), 'The share-extension manifest must pass: '.implode('; ', array_map(
        static fn ($diagnostic): string => $diagnostic->path.' '.$diagnostic->message,
        $result->diagnostics,
    )));
    $expect((new ManifestValidator(CoreSchema::bundled()))->validateFile($root.'/pam-native.plugin.json')->passed());

    // Counter-proof: keys the core schema does not declare fail at every level.
    $manifest = json_decode((string) file_get_contents($root.'/pam-native.plugin.json'), true, flags: JSON_THROW_ON_ERROR);
    $manifest['shares'] = $manifest['share'];
    $manifest['share']['mimeTypes'] = ['text/plain'];
    $manifest['ios']['extensions'][0]['team'] = 'X';
    $result = $validator->validate($manifest, $root);
    $expect(!$result->passed(), 'Unknown keys must fail.');
    foreach (['$.shares', '$.share.mimeTypes', '$.ios.extensions[0].team'] as $path) {
        $expect(in_array($path, $paths($result), true), "Missing diagnostic for {$path}: ".implode(', ', $paths($result)));
    }
    $remove($root);
});

$test('reports core schema types, patterns and bounds with kit paths', static function () use ($expect, $paths): void {
    $result = (new ManifestValidator())->validate([
        'version' => 1,
        'protocol' => 1,
        'pamNative' => ['minimum' => '1.56', 'maximumExclusive' => '2.0.0'],
        'android' => ['minSdk' => 21, 'sourceDirs' => ["android\0src"], 'permissions' => ['CAMERA']],
        'share' => ['accept' => []],
    ], dirname(__DIR__));
    $expect(!$result->passed());
    foreach ([
        '$.pamNative.minimum',
        '$.android.minSdk',
        '$.android.sourceDirs[0]',
        '$.android.permissions[0]',
        '$.share',
        '$.share.accept',
    ] as $path) {
        $expect(in_array($path, $paths($result), true), "Missing diagnostic for {$path}: ".implode(', ', $paths($result)));
    }
});

$test('fills in the schema error messages', static function () use ($expect): void {
    $result = (new ManifestValidator())->validate([
        'version' => 1,
        'protocol' => 1,
        'pamNative' => ['minimum' => 'one', 'maximumExclusive' => '2.0.0'],
        'android' => ['permissions' => 'android.permission.CAMERA'],
    ], dirname(__DIR__));
    $expect(!$result->passed());
    $messages = [];
    foreach ($result->diagnostics as $diagnostic) {
        $messages[$diagnostic->path] = $diagnostic->message;
        $expect(preg_match('/\{[a-z]+\}/', $diagnostic->message) !== 1, "Unfilled placeholder at {$diagnostic->path}: {$diagnostic->message}");
    }
    $expect(str_contains($messages['$.android.permissions'] ?? '', '(string)') && str_contains($messages['$.android.permissions'] ?? '', 'array'), 'The type error names both types: '.($messages['$.android.permissions'] ?? 'none'));
    $expect(str_contains($messages['$.pamNative.minimum'] ?? '', '[0-9]+'), 'The pattern error shows the pattern: '.($messages['$.pamNative.minimum'] ?? 'none'));
});

$test('keeps an empty JSON object apart from an empty list', static function () use ($expect, $temporary, $remove, $paths): void {
    $root = $temporary('pam-plugin-empty');
    file_put_contents($root.'/pam-native.plugin.json', '{"version":1,"protocol":1,"pamNative":{"minimum":"1.56.0","maximumExclusive":"2.0.0"},"android":{},"ios":{"usageDescriptions":{}},"modules":[]}');
    $validator = new ManifestValidator();
    $expect($validator->validateFile($root.'/pam-native.plugin.json')->passed(), '{} is a valid empty object.');
    file_put_contents($root.'/pam-native.plugin.json', '{"version":1,"protocol":1,"pamNative":{"minimum":"1.56.0","maximumExclusive":"2.0.0"},"android":[]}');
    $result = $validator->validateFile($root.'/pam-native.plugin.json');
    $expect(!$result->passed() && in_array('$.android', $paths($result), true), 'A list where the schema wants an object must fail.');
    $remove($root);
});

$test('validates option flags like the core does', static function () use ($expect, $temporary, $remove, $paths): void {
    $root = $temporary('pam-plugin-options');
    mkdir($root.'/android/options', 0777, true);
    mkdir($root.'/ios/options', 0777, true);
    file_put_contents($root.'/android/options/background.xml', '<manifest/>');
    file_put_contents($root.'/ios/options/background.plist', '<plist/>');
    $manifest = [
        'version' => 1,
        'protocol' => 1,
        'pamNative' => ['minimum' => '1.57.0', 'maximumExclusive' => '2.0.0'],
        'options' => [
            'configKey' => 'location',
            'flags' => [
                'background' => [
                    'description' => 'Track location while the app is in the background.',
                    'android' => ['manifest' => 'android/options/background.xml'],
                    'ios' => ['infoPlist' => 'ios/options/background.plist'],
                ],
                'iosOnly' => ['ios' => ['infoPlist' => 'ios/options/background.plist']],
            ],
        ],
    ];
    foreach ([new ManifestValidator(), new ManifestValidator(CoreSchema::bundled())] as $validator) {
        $result = $validator->validate($manifest, $root);
        $expect($result->passed(), 'Valid options must pass: '.implode(', ', $paths($result)));
    }

    $broken = $manifest;
    $broken['options']['flags']['background']['description'] = "two\nlines";
    $broken['options']['flags']['background']['android']['manifest'] = 'android/options';
    $broken['options']['flags']['background']['ios']['infoPlist'] = 'ios/options/missing.plist';
    $broken['options']['flags']['empty'] = ['description' => 'Declares no fragment.'];
    $broken['options']['flags']['iosOnly']['ios']['entitlements'] = 'x';
    $broken['options']['flags']['iosOnly']['description'] = str_repeat('é', 300); // 300 characters, 600 bytes
    $result = (new ManifestValidator())->validate($broken, $root);
    $expect(!$result->passed());
    foreach ([
        '$.options.flags.background.description',
        '$.options.flags.background.android.manifest',
        '$.options.flags.background.ios.infoPlist',
        '$.options.flags.empty',
        '$.options.flags.iosOnly.ios.entitlements',
        '$.options.flags.iosOnly.description',
    ] as $path) {
        $expect(in_array($path, $paths($result), true), "Missing diagnostic for {$path}: ".implode(', ', $paths($result)));
    }
    $remove($root);
});

$test('an option flag may carry only an entitlements fragment (PAM Native 1.60.0)', static function () use ($expect, $temporary, $remove): void {
    $root = $temporary('pam-plugin-option-entitlements');
    mkdir($root.'/ios/options', 0777, true);
    file_put_contents($root.'/ios/options/signin.entitlements', '<plist/>');
    $manifest = [
        'version' => 1,
        'protocol' => 1,
        'pamNative' => ['minimum' => '1.60.0', 'maximumExclusive' => '2.0.0'],
        'options' => [
            'configKey' => 'credentials',
            'flags' => [
                'appleSignIn' => ['ios' => ['entitlements' => 'ios/options/signin.entitlements']],
                'missing' => ['ios' => ['entitlements' => 'ios/options/missing.entitlements']],
                'directory' => ['ios' => ['entitlements' => 'ios/options']],
            ],
        ],
    ];
    // Messages by path, from the kit's own rules: whether the schema of the
    // installed core knows ios.entitlements (1.60.0+) or not, the kit must not
    // ask an entitlements-only flag for another fragment, and checks its path.
    $messages = [];
    foreach ((new ManifestValidator())->validate($manifest, $root)->diagnostics as $diagnostic) {
        $messages[$diagnostic->path][] = $diagnostic->message;
    }
    $expect(!isset($messages['$.options.flags.appleSignIn']), 'An entitlements-only flag declares a fragment: '.json_encode($messages));
    $expect(!in_array('Path does not exist inside the package.', $messages['$.options.flags.appleSignIn.ios.entitlements'] ?? [], true), 'An existing entitlements file is accepted.');
    $expect(in_array('Path does not exist inside the package.', $messages['$.options.flags.missing.ios.entitlements'] ?? [], true), 'A missing entitlements file is refused: '.json_encode($messages));
    $expect(in_array('Path must be a file.', $messages['$.options.flags.directory.ios.entitlements'] ?? [], true), 'An entitlements directory is refused: '.json_encode($messages));
    $remove($root);
});

$test('option fields follow the core rules the schema cannot express (PAM Native 1.60.0)', static function () use ($expect, $paths): void {
    $manifest = [
        'version' => 1,
        'protocol' => 1,
        'pamNative' => ['minimum' => '1.60.0', 'maximumExclusive' => '2.0.0'],
        'options' => [
            'configKey' => 'maps',
            'fields' => [
                'apiKey' => ['type' => 'string', 'required' => true, 'description' => 'Maps API key.', 'android' => ['manifestPlaceholder' => 'mapsApiKey'], 'ios' => ['plistKey' => 'MapsApiKey']],
                'endpoint' => ['type' => 'url', 'default' => 'https://maps.example.com/v1', 'android' => ['resource' => 'maps_endpoint']],
                'zoom' => ['type' => 'int', 'default' => -12, 'android' => ['resource' => 'maps_zoom']],
                'traffic' => ['type' => 'bool', 'ios' => ['plistKey' => 'MapsTraffic']],
            ],
        ],
    ];
    // A plugin may declare fields without flags: the bundled 1.60.0 schema and the kit's rules agree.
    $result = (new ManifestValidator(CoreSchema::bundled()))->validate($manifest, sys_get_temp_dir());
    $expect($result->passed(), 'Valid fields must pass: '.implode(', ', $paths($result)));

    $broken = $manifest;
    $broken['options']['flags'] = ['traffic' => ['ios' => ['infoPlist' => 'ios/traffic.plist']]];
    $broken['options']['fields']['apiKey']['default'] = 'key';
    $broken['options']['fields']['apiKey']['description'] = str_repeat('é', 300); // 300 characters, 600 bytes
    $broken['options']['fields']['endpoint']['default'] = 'http://maps.example.com';
    $broken['options']['fields']['zoom']['default'] = 2147483648;
    $broken['options']['fields']['label'] = ['type' => 'string', 'default' => "a\tb", 'android' => ['resource' => 'maps_zoom']];
    $broken['options']['fields']['pin'] = ['type' => 'string', 'android' => ['manifestPlaceholder' => 'mapsPin']];
    $broken['options']['fields']['nothing'] = ['type' => 'bool', 'default' => true];
    $messages = [];
    foreach ((new ManifestValidator(CoreSchema::bundled()))->validate($broken, sys_get_temp_dir())->diagnostics as $diagnostic) {
        $messages[$diagnostic->path][] = $diagnostic->message;
    }
    foreach ([
        '$.options.fields.traffic' => 'Option field must not have the name of a flag.',
        '$.options.fields.apiKey.default' => 'A required option field cannot have a default.',
        '$.options.fields.apiKey.description' => 'Option description must be one line of at most 512 bytes.',
        '$.options.fields.endpoint.default' => 'Default must be an https:// URL without user or password, of at most 4096 bytes.',
        '$.options.fields.zoom.default' => 'Default must be an integer from -2147483648 through 2147483647.',
        '$.options.fields.label.default' => 'Default must be a non-empty string of at most 4096 bytes without control characters.',
        '$.options.fields.label.android.resource' => 'Option fields zoom and label both write android.resource maps_zoom.',
        '$.options.fields.pin' => 'Option field that writes an Android resource or manifest placeholder must be required or have a default.',
        '$.options.fields.nothing' => 'Option field must declare android.resource, android.manifestPlaceholder or ios.plistKey.',
    ] as $path => $message) {
        $expect(in_array($message, $messages[$path] ?? [], true), "Missing \"{$message}\" at {$path}: ".json_encode($messages));
    }
    $expect(!isset($messages['$.options.fields.traffic.default']) && !isset($messages['$.options.fields.apiKey']), 'Only the broken rules are reported: '.json_encode($messages));
});

$test('option flags may require fields and add iOS extensions (PAM Native 1.61.0)', static function () use ($expect, $temporary, $remove, $paths): void {
    $root = $temporary('pam-plugin-option-extensions');
    mkdir($root.'/ios/Widget', 0777, true);
    mkdir($root.'/ios/Share', 0777, true);
    file_put_contents($root.'/ios/Widget/Widget.entitlements', '<plist/>');
    $manifest = [
        'version' => 1,
        'protocol' => 1,
        'pamNative' => ['minimum' => '1.61.0', 'maximumExclusive' => '2.0.0'],
        'ios' => ['extensions' => [['kind' => 2, 'name' => 'ShareExtension', 'bundleSuffix' => 'share', 'sourceDirs' => ['ios/Share']]]],
        'options' => [
            'configKey' => 'audio',
            'flags' => [
                'receipts' => ['requires' => ['receiptUrl'], 'android' => ['manifest' => 'android/receipts.xml']],
                'widget' => ['ios' => ['extensions' => [[
                    'kind' => 1,
                    'name' => 'AudioWidget',
                    'bundleSuffix' => 'widget',
                    'sourceDirs' => ['ios/Widget'],
                    'entitlements' => 'ios/Widget/Widget.entitlements',
                ]]]],
            ],
            'fields' => [
                'receiptUrl' => ['type' => 'url', 'ios' => ['plistKey' => 'AudioReceiptUrl']],
            ],
        ],
    ];
    mkdir($root.'/android', 0777, true);
    file_put_contents($root.'/android/receipts.xml', '<manifest/>');
    // An extensions-only flag declares a fragment, and requires names a field.
    $result = (new ManifestValidator(CoreSchema::bundled()))->validate($manifest, $root);
    $expect($result->passed(), 'Valid requires and extensions must pass: '.implode(', ', $paths($result)));

    $broken = $manifest;
    $broken['options']['flags']['receipts']['requires'] = ['receiptUrl', 'missingField'];
    $broken['options']['flags']['widget']['ios']['extensions'][0]['name'] = 'ShareExtension';
    $broken['options']['flags']['widget']['ios']['extensions'][0]['sourceDirs'] = ['ios/Widget/Widget.entitlements'];
    $broken['options']['flags']['widget']['ios']['extensions'][0]['infoPlist'] = 'ios/Widget/Missing.plist';
    $broken['options']['flags']['other'] = ['ios' => ['extensions' => [['kind' => 1, 'name' => 'OtherWidget', 'bundleSuffix' => 'widget', 'sourceDirs' => ['ios/Share'], 'resourceDirs' => ['../outside']]]]];
    $messages = [];
    foreach ((new ManifestValidator(CoreSchema::bundled()))->validate($broken, $root)->diagnostics as $diagnostic) {
        $messages[$diagnostic->path][] = $diagnostic->message;
    }
    foreach ([
        '$.options.flags.receipts.requires[1]' => 'Option requires must name fields of the same options.',
        '$.options.flags.widget.ios.extensions[0].name' => 'Extension name ShareExtension is also used by $.ios.extensions[0].',
        '$.options.flags.widget.ios.extensions[0].sourceDirs[0]' => 'Path must be a directory.',
        '$.options.flags.widget.ios.extensions[0].infoPlist' => 'Path does not exist inside the package.',
        '$.options.flags.other.ios.extensions[0].bundleSuffix' => 'Extension bundleSuffix widget is also used by $.options.flags.widget.ios.extensions[0].',
    ] as $path => $message) {
        $expect(in_array($message, $messages[$path] ?? [], true), "Missing \"{$message}\" at {$path}: ".json_encode($messages));
    }
    $expect(!isset($messages['$.options.flags.receipts.requires[0]']) && !isset($messages['$.options.flags.widget']), 'Only the broken rules are reported: '.json_encode($messages));
    $remove($root);
});

$test('option field defaults follow the rules of the targets they write (PAM Native 1.60.0)', static function () use ($expect): void {
    $validate = static function (array $fields): array {
        $manifest = [
            'version' => 1,
            'protocol' => 1,
            'pamNative' => ['minimum' => '1.60.0', 'maximumExclusive' => '2.0.0'],
            'options' => ['configKey' => 'maps', 'fields' => $fields],
        ];
        $messages = [];
        foreach ((new ManifestValidator(CoreSchema::bundled()))->validate($manifest, sys_get_temp_dir())->diagnostics as $diagnostic) {
            $messages[$diagnostic->path][] = $diagnostic->message;
        }

        return $messages;
    };
    $placeholder = static fn (string $type, string $default): array => ['type' => $type, 'default' => $default, 'android' => ['manifestPlaceholder' => 'mapsLabel']];
    $plist = static fn (string $default): array => ['type' => 'string', 'default' => $default, 'ios' => ['plistKey' => 'MapsLabel']];
    $resource = static fn (string $default): array => ['type' => 'string', 'default' => $default, 'android' => ['resource' => 'maps_label']];
    $braces = 'Default cannot contain "${": the Android manifest merger reads it as a placeholder of android.manifestPlaceholder; text like this needs a field with android.resource.';
    $reference = 'Default cannot start with "@" or "?", spaces before them included: Android reads it as a resource reference in android.manifestPlaceholder; text like this needs a field with android.resource.';
    $build = 'Default cannot contain "$(" or "${": Xcode expands them as build settings in ios.plistKey.';
    foreach ([
        [$placeholder('string', 'a ${x} b'), $braces],
        [$placeholder('string', '@string/app_name'), $reference],
        [$placeholder('string', "  ?attr/x"), $reference],
        [$placeholder('string', "\u{000B}@string/app_name"), null], // a control character: the type error comes first
        [$placeholder('url', 'https://e.com/${x}'), $braces],
        [$plist('$(PRODUCT_NAME)'), $build],
        [$plist('a ${x}'), $build],
        // What the core accepts: the same text through a target that keeps it, or text no target reads.
        [$resource('a ${x} @b $(c)'), false],
        [$resource('@string/app_name'), false],
        [$placeholder('string', 'a @b ?c $(d)'), false],
        [$plist('@string/app_name ?x $x {y}'), false],
        [['type' => 'string', 'required' => true, 'android' => ['manifestPlaceholder' => 'mapsLabel'], 'ios' => ['plistKey' => 'MapsLabel']], false],
    ] as $index => [$field, $message]) {
        $messages = $validate(['label' => $field]);
        $got = $messages['$.options.fields.label.default'] ?? [];
        if ($message === false) {
            $expect($messages === [], "Case {$index} must pass: ".json_encode($messages));
        } elseif ($message === null) {
            $expect($got === ['Default must be a non-empty string of at most 4096 bytes without control characters.'], "Case {$index}: ".json_encode($messages));
        } else {
            $expect($got === [$message], "Case {$index} must report \"{$message}\": ".json_encode($messages));
        }
    }
});

$test('bundles the plugin schema of the latest core release',static function () use ($expect): void {
    $installed = CoreSchema::installed();
    $expect($installed !== null, 'pushinbr/pam-native must be installed (require-dev) for this comparison.');
    $read = static function (string $path): array {
        $schema = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        unset($schema['$id']);

        return $schema;
    };
    $expect(
        $read(CoreSchema::bundled()->path) === $read($installed->path),
        "resources/pam-native.plugin.schema.json differs from pushinbr/pam-native {$installed->coreVersion}: copy "
        .CoreSchema::CORE_RELATIVE_PATH.' from that release (keep the pamphp.com $id) and update CoreSchema::BUNDLED_CORE_VERSION.',
    );
    $expect(CoreSchema::releaseVersion('v1.56.0') === '1.56.0' && CoreSchema::releaseVersion('dev-main') === null);
});

$test('scaffolds for the requested core series', static function () use ($expect, $temporary, $remove): void {
    $scaffolder = new Scaffolder('v1.57.3');
    $expect($scaffolder->coreMinimum() === '1.57.0');
    $root = $temporary('pam-plugin-series').'/plugin';
    $scaffolder->create('acme/pam-native-series', $root);
    $composer = json_decode((string) file_get_contents($root.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $manifest = json_decode((string) file_get_contents($root.'/pam-native.plugin.json'), true, flags: JSON_THROW_ON_ERROR);
    $expect($composer['require']['pushinbr/pam-native'] === '^1.57');
    $expect($manifest['pamNative'] === ['minimum' => '1.57.0', 'maximumExclusive' => '2.0.0']);
    $expect(!str_contains((string) file_get_contents($root.'/README.md'), '0.8'));
    $remove(dirname($root));
});

$test('fails conformance on PHP extensions the mobile runtime lacks', static function () use ($expect, $temporary, $remove): void {
    $root = $temporary('pam-plugin-mobile').'/plugin';
    (new Scaffolder())->create('acme/pam-native-signed', $root);
    $mobile = static fn (): array => (new ConformanceRunner())->run($root)->toArray()['checks'][7];
    $check = $mobile();
    $expect($check['checkCode'] === 8 && $check['resultCode'] === 1, 'The scaffold must pass the mobile runtime audit.');
    $passedDigest = $check['evidenceSha256'];

    file_put_contents($root.'/src/Signature.php', <<<'PHP'
<?php

namespace Acme\PamNative\PamNativeSigned;

final class Signature
{
    public static function verify(string $signature, string $message, string $key): bool
    {
        return sodium_crypto_sign_verify_detached($signature, $message, $key);
    }
}
PHP);
    $check = $mobile();
    $expect($check['resultCode'] === 2, 'ext-sodium is not in the Android/iOS PHP runtime.');
    $expect(str_contains($check['message'], 'src/Signature.php:9') && str_contains($check['message'], 'ext-sodium'), $check['message']);
    $expect($check['evidenceSha256'] === null && strlen($check['message']) <= 256);

    // The same call behind function_exists() is the documented fallback pattern.
    file_put_contents($root.'/src/Signature.php', str_replace(
        'return sodium_crypto_sign_verify_detached',
        'return function_exists(\'sodium_crypto_sign_verify_detached\') && sodium_crypto_sign_verify_detached',
        (string) file_get_contents($root.'/src/Signature.php'),
    ));
    $check = $mobile();
    $expect($check['resultCode'] === 1 && $check['evidenceSha256'] !== $passedDigest);

    // tests/ never ships, so the audit does not read it.
    file_put_contents($root.'/tests/Sodium.php', "<?php\nsodium_crypto_box_keypair();\n");
    $expect($mobile()['resultCode'] === 1);

    // An autoload entry outside the package fails closed.
    $composer = json_decode((string) file_get_contents($root.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $composer['autoload']['classmap'] = ['../outside'];
    file_put_contents($root.'/composer.json', json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    $expect($mobile()['resultCode'] === 2);
    $remove(dirname($root));
});

// A README row that says it comes from the manifest must show the manifest's range:
// 14 plugin READMEs promised older cores than their manifests accept (push-in/pam-team#147).
$test('checks the README compatibility row against pamNative', static function () use ($expect, $temporary, $remove): void {
    $root = $temporary('pam-plugin-readme');
    file_put_contents($root.'/pam-native.plugin.json', json_encode([
        'version' => 1,
        'protocol' => 1,
        'pamNative' => ['minimum' => '1.53.1', 'maximumExclusive' => '2.0.0'],
        'capabilities' => ['required' => ['runtime.modules.v1']],
    ], JSON_THROW_ON_ERROR));
    $readme = static fn (string $row): string => "# Plugin\n\n| Requirement | Version | Notes |\n| --- | --- | --- |\n| PHP | 8.5+ | |\n{$row}\n";
    $validate = static function (?string $contents) use ($root) {
        if ($contents === null) {
            @unlink($root.'/README.md');
        } else {
            file_put_contents($root.'/README.md', $contents);
        }

        return (new ManifestValidator())->validateFile($root.'/pam-native.plugin.json');
    };
    $describe = static fn ($result): string => implode('; ', array_map(
        static fn ($diagnostic): string => "{$diagnostic->path} {$diagnostic->message}",
        $result->diagnostics,
    ));
    try {
        // 1. The row matches the manifest, with notes after the source.
        $result = $validate($readme('| PAM Native | 1.53.1 to < 2.0.0 | From `pam-native.plugin.json` (plugin options need 1.53.1); PHP 8.5+ |'));
        $expect($result->passed(), 'A matching row must pass: '.$describe($result));

        // 2. The row promises a wider range: an error on its line, with the rule's code.
        $result = $validate($readme('| PAM Native | 0.8.0 to < 2.0.0 | From `pam-native.plugin.json`; PHP 8.5+ |'));
        $expect(!$result->passed(), 'A diverging minimum must fail.');
        $expect(count($result->diagnostics) === 1, $describe($result));
        $diagnostic = $result->diagnostics[0];
        $expect($diagnostic->path === 'README.md:6', $diagnostic->path);
        $expect($diagnostic->code === ManifestValidator::README_COMPATIBILITY);
        $expect(str_contains($diagnostic->message, '"0.8.0 to < 2.0.0"') && str_contains($diagnostic->message, '"1.53.1 to < 2.0.0"'), $diagnostic->message);
        // The upper bound counts too.
        $expect(!$validate($readme('| PAM Native | 1.53.1 to < 3.0.0 | From `pam-native.plugin.json` |'))->passed(), 'A diverging maximum must fail.');
        // Every matching row is checked, each on its own line.
        $result = $validate($readme("| PAM Native | 1.53.1 to < 2.0.0 | From `pam-native.plugin.json` |\n\n| PAM Native | 1.0.35 to < 2.0.0 | From `pam-native.plugin.json` |"));
        $expect(array_map(static fn ($d): string => $d->path, $result->diagnostics) === ['README.md:8'], $describe($result));

        // 3. No README, or a README without the row.
        $expect($validate(null)->passed(), 'A package without README.md must pass.');
        $expect($validate("# Plugin\n\nInside a PAM Native project (core 1.55 or later).\n")->passed(), 'A README without the row must pass.');

        // 4. A row that names another source is not the manifest's to check.
        $expect($validate($readme('| PAM Native | ^1.13 | From `composer.json`; PHP 8.5+ |'))->passed(), 'A row from composer.json must pass.');

        // The CLI exits non-zero and prints the code and the line.
        file_put_contents($root.'/README.md', $readme('| PAM Native | 1.46.0 to < 2.0.0 | From `pam-native.plugin.json` |'));
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__).'/bin/pam-native-plugin', 'validate', $root.'/pam-native.plugin.json'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $expect(is_resource($process), 'The CLI did not start');
        stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $expect(proc_close($process) === 1, 'validate must exit 1 on a diverging README.');
        $expect(str_contains($error, 'ERROR [readme-compatibility] README.md:6: README says PAM Native "1.46.0 to < 2.0.0"'), $error);
    } finally {
        $remove($root);
    }
});

// No tracked file outside the changelogs names a domain the project does not own: whoever
// registers it would serve the schemas editors fetch through $id (push-in/pam-team#396).
$test('names no domain the project does not own', static function () use ($expect): void {
    $grep = proc_open(
        ['git', '-C', dirname(__DIR__), 'grep', '-n', '-i', '-I', '-E', '(^|[^a-z0-9-])pam\\.dev($|[^a-z0-9-])', '--', '.', ':!CHANGELOG.md', ':!**/CHANGELOG.md'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    $expect(is_resource($grep), 'git grep did not start');
    $matches = (string) stream_get_contents($pipes[1]);
    $error = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($grep);
    $expect($status === 1, $status === 0 ? "tracked files name an unowned domain:\n{$matches}" : "git grep failed ({$status}): {$error}");
});

$failures = 0;
foreach ($tests as $name => $callback) {
    try {
        $callback();
        fwrite(STDOUT, "PASS {$name}\n");
    } catch (Throwable $throwable) {
        ++$failures;
        fwrite(STDERR, "FAIL {$name}: {$throwable->getMessage()}\n");
    }
}

fwrite(STDOUT, sprintf("%d tests, %d failures\n", count($tests), $failures));
exit($failures === 0 ? 0 : 1);
