<div align="center">

<picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/banner-dark.svg">
  <img src=".github/assets/banner-light.svg" width="880" alt="pam-native-plugin-kit: Scaffold, validate and code-generate typed PAM Native plugins from one IDL.">
</picture>

**The official toolchain for building PAM Native plugins.**<br>
Validate plugin manifests, compile one typed IDL into PHP, Kotlin and Swift, scaffold cross-platform packages with CI, and certify them with a portable conformance report.

[![Packagist](https://img.shields.io/packagist/v/pushinbr/pam-native-plugin-kit?label=packagist&color=f53003)](https://packagist.org/packages/pushinbr/pam-native-plugin-kit)
[![Latest release](https://img.shields.io/github/v/release/push-in/pam-native-plugin-kit?label=release&color=e3a008)](https://github.com/push-in/pam-native-plugin-kit/releases/latest)
![PHP 8.5](https://img.shields.io/badge/php-8.5-777bb4)
[![CI](https://img.shields.io/github/actions/workflow/status/push-in/pam-native-plugin-kit/ci.yml?branch=main&label=ci)](https://github.com/push-in/pam-native-plugin-kit/actions/workflows/ci.yml)
[![License](https://img.shields.io/github/license/push-in/pam-native-plugin-kit?color=1f6feb)](LICENSE)

[Install](#install) · [Quick example](#quick-example) · [Typed IDL](#typed-idl) · [Conformance](#portable-contributor-certification) · [Docs](#docs) · [Issues](https://github.com/push-in/pam-native-plugin-kit/issues)

</div>

<a id="install"></a>
## <picture><img src=".github/assets/icons/terminal.svg" width="22" height="22" alt=""></picture> Install

Inside a PAM project, as a development tool:

```sh
pam composer require --dev pushinbr/pam-native-plugin-kit
```

The kit is plain PHP; its one runtime dependency is [`opis/json-schema`](#evaluated-packages). `validate` and `conformance` judge a manifest by the plugin schema of the `pushinbr/pam-native` installed in the same project, so a key is accepted exactly when the core you build with accepts it. Without an installed core they fall back to a bundled copy of the schema from PAM Native 1.61.0. Its CLI is `vendor/bin/pam-native-plugin`; run it on PAM's PHP runtime with `pam exec` as shown below. New to PAM? `pam init my-app --template native` creates a PAM Native project (see the [PAM Native overview](https://pamphp.com/native/overview/)).

<a id="quick-example"></a>
## <picture><img src=".github/assets/icons/code.svg" width="22" height="22" alt=""></picture> Quick example

```sh
pam exec vendor/bin/pam-native-plugin new acme/pam-native-biometric ./pam-native-biometric
pam exec vendor/bin/pam-native-plugin validate ./pam-native-biometric/pam-native.plugin.json
pam exec vendor/bin/pam-native-plugin compile ./pam-native-biometric/pam-native.idl.json ./generated
pam exec vendor/bin/pam-native-plugin conformance ./pam-native-biometric --json > conformance.json
```

`new` writes a cross-platform package (`pam-native.plugin.json`, `pam-native.idl.json`, `src/`, `android/`, `ios/`, `tests/`, CI). `compile` writes `Contracts.php`, `Contracts.kt` and `Contracts.swift`. Every command exits non-zero on failure.

<a id="platform-support"></a>
## <picture><img src=".github/assets/icons/grid.svg" width="22" height="22" alt=""></picture> Platform support

| Platform | Support | Notes |
| --- | --- | --- |
| PHP | 8.5+ | Runtime dependency: `opis/json-schema` (`composer.json`) |
| PAM Native | 1.x | Manifests are checked against the installed core's `pam-native.plugin.schema.json`; `new` targets the installed core's series (`minimum` X.Y.0, `maximumExclusive` the next major) |
| Generated code | PHP · Kotlin · Swift | From one `pam-native.idl.json` |
| Scaffolded plugins | Android · iOS | Native SDK builds, device tests and signing stay in the plugin's own CI |

<a id="typed-idl"></a>
## <picture><img src=".github/assets/icons/file.svg" width="22" height="22" alt=""></picture> Typed IDL

Coded variants are integer enums with sequential values beginning at `1`. The compiler rejects gaps and string variants so PHP, Kotlin and Swift cannot silently disagree about wire values.

```json
{
    "version": 1,
    "namespace": "Acme.Biometric",
    "enums": {
        "AuthenticationState": {
            "Pending": 1,
            "Authenticated": 2,
            "Rejected": 3
        }
    },
    "records": {
        "AuthenticationResult": {
            "state": "AuthenticationState",
            "reason": "string?"
        }
    }
}
```

Generated sources are deterministic and suitable for committing or checking in CI. The plugin manifest and IDL digests are recorded by PAM Native in `.pam-native/plugins.lock.json`. The schema is `resources/pam-native.idl.schema.json`.

<a id="portable-contributor-certification"></a>
## <picture><img src=".github/assets/icons/shield.svg" width="22" height="22" alt=""></picture> Portable contributor certification

`conformance` is a non-mutating package audit that can run before native SDK jobs. It emits schema `1`, Native `surfaceCode: 2`, sequential integer result/check codes, and SHA-256 evidence for eight bounded checks:

1. manifest validation;
2. typed IDL compilation;
3. byte-for-byte PHP/Kotlin/Swift generation determinism;
4. Composer plugin metadata;
5. declared Kotlin source evidence;
6. declared Swift source evidence;
7. the portable PHP test entrypoint;
8. the mobile PHP runtime: PAM Native's own `MobileRuntimeAudit` (the audit `pam mobile build` warns with) reads the PHP of the package's Composer `autoload` entries and fails on a function or class from an extension the Android/iOS PHP runtime does not include, such as `sodium_*` or `intl`. A call guarded by `function_exists()`, `class_exists()` or `extension_loaded()` in the same file passes. This check needs `pushinbr/pam-native` installed next to the kit.

The runner reads at most 1 MiB per document, 256 native source files and 16 MiB per platform. Package paths are confined segment-by-segment; symlinks, traversal, duplicate source evidence and empty native source sets fail closed. The JSON contract is `resources/pam-native-conformance.schema.json`. This portable report does not replace Android/iOS compilation, device tests, signing or store validation.

<a id="api-guide"></a>
## <picture><img src=".github/assets/icons/code.svg" width="22" height="22" alt=""></picture> API guide

| API | Responsibility |
| --- | --- |
| `Scaffolder` | Create a cross-platform plugin repository with CI. |
| `ManifestValidator` | Validate a manifest against the core's plugin schema, then check package paths, unique names and version bounds; `validateFile()` also checks the README's `PAM Native` compatibility row against `pamNative`. |
| `CoreSchema` | Locate the installed core's plugin schema, or the bundled copy. |
| `IdlCompiler` | Generate deterministic PHP, Kotlin, and Swift types from one IDL. |
| `ConformanceRunner` / `ConformanceReport` | Run the eight portable checks and export the report. |
| `Diagnostic` / `ValidationResult` | Consume typed validation findings in tooling or CI. |

All coded states, kinds, and variants are sequential integer-backed enums. Use enum cases in application code; do not depend on raw wire numbers.

<a id="production-checklist"></a>
## <picture><img src=".github/assets/icons/flag.svg" width="22" height="22" alt=""></picture> Production checklist

- Commit generated sources and verify regeneration is clean in CI.
- Use sequential integer enums beginning at `1` in every wire contract.
- Pin native requirements and record manifest/IDL digests.
- Run `pam doctor`, `pam test`, and a signed release build on every supported platform.
- Exercise denial, cancellation, backgrounding, process restart, and offline behavior before release.

<a id="troubleshooting"></a>
## <picture><img src=".github/assets/icons/bug.svg" width="22" height="22" alt=""></picture> Troubleshooting

- **Validation reports missing files:** compare paths with the package root in the manifest.
- **`ERROR [readme-compatibility] README.md:<line>`:** the README's row `| PAM Native | X to < Y | From \`pam-native.plugin.json\` … |` shows another range than the manifest's `pamNative`. The manifest is what Composer and the CLI enforce: copy its `minimum` and `maximumExclusive` into the row. A row that names another source (`From \`composer.json\``) is not checked.
- **Generated languages disagree:** remove handwritten copies and regenerate from the IDL.
- **CI has a dirty diff:** run compile locally and commit deterministic output.
- **Native integration is stale:** run `pam doctor --fix`, rebuild the native host, and inspect the first reported diagnostic.

Report security vulnerabilities through the repository security policy or GitHub private vulnerability reporting, not a public issue.

<a id="evaluated-packages"></a>
## <picture><img src=".github/assets/icons/book.svg" width="22" height="22" alt=""></picture> Evaluated packages

Checked in December 2026 for manifest validation against the core's JSON Schema (draft 2020-12, with `$defs`, `oneOf` and `propertyNames`):

| Package | Version | License | Verdict |
| --- | --- | --- | --- |
| [`opis/json-schema`](https://github.com/opis/json-schema) | 2.6.3 (2026-11-24) | Apache-2.0 | **Used.** Draft 2020-12, reports every error with its data path, about 8M installs a month, no known advisories. Pulls `opis/string` and `opis/uri` (Apache-2.0, need `ext-iconv`, present in PAM's PHP). Patterns are ECMA-262 in JSON Schema and PCRE here, so `CoreSchema` rewrites `\uXXXX` escapes to `\x{XXXX}` before validating. |
| [`justinrainbow/json-schema`](https://github.com/jsonrainbow/json-schema) | 6.16.0 (2026-11-27) | MIT | Not used. Tried on the 41 official manifests with the core schema as published: 39 failed, because PCRE2 cannot compile the ECMA-262 `\u0000` in the path patterns and the library logs a PHP warning and reports a mismatch. It would need the same rewrite; with it both libraries fit, and `opis/json-schema` fails closed (an exception) on a pattern it cannot compile instead of a warning. |
| Hand-written key lists (kit 0.5) | n/a | n/a | Replaced: the kit's own list drifted from the core and rejected the official `pam-native-share-extension` manifest (`share`). |

<a id="docs"></a>
## <picture><img src=".github/assets/icons/book.svg" width="22" height="22" alt=""></picture> Docs

- [Package guide on pam-docs](https://pamphp.com/packages/native-plugin-kit/)
- [PAM Native overview](https://pamphp.com/native/overview/)
- [Plugin and native capability model](https://pamphp.com/native/plugins/)
- [Changelog](CHANGELOG.md)
- [Report an issue](https://github.com/push-in/pam-native-plugin-kit/issues)

<a id="pam-ecosystem"></a>
## <picture><img src=".github/assets/icons/plug.svg" width="22" height="22" alt=""></picture> Part of the PAM ecosystem

<p align="center"><picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/pam-wordmark-dark.svg">
  <img src=".github/assets/pam-wordmark-light.svg" height="56" alt="PAM">
</picture></p>

PAM runs PHP natively on servers, desktops and phones. This repository is one piece of it.

| [**PAM**](https://github.com/push-in/pam) | [**PAM Desktop**](https://github.com/push-in/pam-desktop) | [**PAM Native**](https://github.com/push-in/pam-native) | [**Ecosystem**](https://github.com/push-in/pam#ecosystem) |
| --- | --- | --- | --- |
| the runtime and CLI | native desktop apps in PHP | native Android and iOS apps in PHP | every official package and plugin |

<sub>Docs: [pamphp.com](https://pamphp.com/introduction/) · [Issues](https://github.com/push-in/pam-native-plugin-kit/issues)</sub>

<p align="center"><sub><a href="LICENSE">Apache License 2.0</a> · Made in Brazil by Pushin</sub></p>
