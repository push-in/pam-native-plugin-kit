# Changelog

## 0.6.4 - 2026-12-25

- The bundled plugin schema is the one of PAM Native 1.61.0, which adds `requires` (fields
  an application must set when the flag is on) and `ios.extensions` (app extensions embedded
  only when the flag is on) to option flags. The development requirement on
  `pushinbr/pam-native` is `^1.61`.
- `validate` applies the core's 1.61.0 rules the schema cannot express: every name in a
  flag's `requires` is a field of the same options; a flag whose only fragment is
  `ios.extensions` declares a fragment; every iOS extension of the plugin, its own and those
  of all its option flags, has its own `name` and `bundleSuffix`, its `sourceDirs` and
  `resourceDirs` are directories inside the package, and its `entitlements` and `infoPlist`
  are files inside the package. `pam-native` 1.61.0 refuses such a plugin at build time.
- The error for an option `url` default says it must not carry a user or password, as the
  core's does.
- CI also runs the contracts with `--prefer-lowest`, as pam's certification does; the
  development requirement on `pushinbr/pam-native` names the release whose schema the kit
  bundles, so they pass there too.

## 0.6.3 - 2026-12-23

- `validate` accepts an option flag whose only fragment is `ios.entitlements` (PAM Native
  1.60.0), checks that it names a file inside the package, and asks a flag without any
  fragment for `android.manifest`, `ios.infoPlist` or `ios.entitlements`. Whether the key
  is allowed at all still comes from the installed core's schema: 1.59.1 and older refuse it.
- `validate` applies the core's rules for option fields (PAM Native 1.60.0) that the schema
  cannot express: a field does not share a flag's name, declares `android.resource`,
  `android.manifestPlaceholder` or `ios.plistKey`, and writes none of them twice; a required
  field has no default, and a field that writes an Android resource or manifest placeholder is
  required or has a default; a default is a value of the field's type (a 32-bit `int`, an
  `https://` `url`, a `string` of 1 to 4096 bytes without control characters) that the
  targets it writes keep as it is (no `${` and no leading `@` or `?`, white space before
  them included, for `android.manifestPlaceholder`; no `$(` or `${` for `ios.plistKey`);
  `description` is one line of at most 512 bytes. `pam-native` 1.60.0 refuses such a plugin at build time.
- The bundled plugin schema is the one of PAM Native 1.60.0, which adds
  `ios.entitlements` to option flags, option `fields` (values an application sets in
  `plugins.<configKey>`; a plugin may declare fields without flags), and
  `android.firebaseMessaging` / `ios.firebaseMessaging` for a plugin that needs Firebase
  Cloud Messaging.
- `validate` (and the manifest check of `conformance`) reads the `README.md` next to the
  manifest: a compatibility row `| PAM Native | X to < Y | From `pam-native.plugin.json` … |`
  must show the manifest's `pamNative` range. A different range is an error on that README
  line, with the code `readme-compatibility` (`ManifestValidator::README_COMPATIBILITY`, and
  `[readme-compatibility]` in the CLI output). Fourteen plugin READMEs promised cores older
  than their manifests accept, which Composer and the CLI then refused. A README without the
  row, or whose row names another source, is not checked.
- `Diagnostic` has an optional `code`; the existing diagnostics leave it `null`.

## 0.6.2 - 2026-12-14

- The bundled plugin schema is the one of PAM Native 1.57.0, which adds `options`: flags an
  app turns on in `plugins.<configKey>` to receive an Android manifest fragment and/or an
  Info.plist fragment. Without an installed core, 0.6.1 rejected a manifest with `options`.
- `validate` applies the core's rules for option flags that the schema cannot express: each
  flag declares `android.manifest` or `ios.infoPlist`, both name a file inside the package,
  and `description` is one line of at most 512 bytes (the schema's `maxLength` counts characters). `pam-native` 1.57.0 refuses such a plugin at build time;
  the kit now reports it first, with the manifest path.
- Development: the package tests require `pushinbr/pam-native` ^1.57 (was ^1.55), so the
  `--prefer-lowest` run of PAM's ecosystem compatibility check compares the bundled schema
  with a core that has it. Installing the kit is unchanged: the core stays a suggestion.

## 0.6.1 - 2026-12-12

- Requires `opis/json-schema` `^2.6.2`. With 2.6.0 and 2.6.1, a value of the wrong type
  under a known key (for example `"android": {"permissions": "android.permission.CAMERA"}`)
  was reported as an unknown property instead of naming the expected and the actual type.
  Composer's `--prefer-lowest` run in PAM's ecosystem compatibility check caught it.

## 0.6.0 - 2026-12-11

- `validate` and the manifest check of `conformance` use the plugin schema of the
  `pushinbr/pam-native` installed next to the kit (`CoreSchema`), validated with
  `opis/json-schema`, instead of the kit's own key lists. Unknown keys are reported at any
  depth, with their path, and every type, pattern and bound of the core schema applies. The
  official `pam-native-share-extension` manifest, rejected by 0.5 for its `share` block, now
  passes. Without an installed core, a bundled copy of the PAM Native 1.56.0 schema is used;
  the package tests fail when it differs from the latest core release. The kit's own checks
  stay on top: package paths must exist, binding names, capabilities and Swift package URLs
  must be unique, and `minimum` must be lower than `maximumExclusive`.
- `conformance` adds check 8, mobile runtime: PAM Native's `MobileRuntimeAudit` reads the
  PHP of the package's Composer autoload entries and fails on functions or classes from
  extensions the Android/iOS PHP runtime does not include (for example `ext-sodium` in
  `pam-native-feature-flags` 0.3.1). It needs `pushinbr/pam-native` installed. The report
  schema accepts seven (earlier releases) or eight checks.
- `new` targets the installed core's series: `pamNative.minimum` is its X.Y.0,
  `maximumExclusive` the next major, and `composer.json` requires `^X.Y` (1.56 with the
  bundled schema). It wrote `0.8.0` and `^0.8 || ^0.9 || ^0.10 || ^1.0` before. The
  generated `$schema` hint points at `packages/native/resources/` inside
  `pushinbr/pam-native`, where the schema actually is.
- The CLI loads the project's Composer autoloader when the kit is installed as a dependency,
  and `validate` names the schema it checked against.
- New runtime dependency: `opis/json-schema` ^2.6 (see "Evaluated packages" in the README).

## 0.5.2 - 2026-12-09

- Security: the `$id` of `resources/pam-native.idl.schema.json` and
  `resources/pam-native-conformance.schema.json` moves from `pam.dev`, a domain the project does
  not own and anyone could register, to `https://pamphp.com/schemas/`. The package contracts fail
  when a tracked file outside the changelogs names that domain again.

## 0.5.1 - 2026-12-02

- Documentation links point to https://pamphp.com. No code changes.

## 0.5.0 - 2026-08-25

- Validate `capabilities.required` and `capabilities.optional`: bounded names, unique across
  both lists.
- `new` writes the capabilities block and declares compatibility with PAM Native 0.8 up to
  2.0.0 (`^0.8 || ^0.9 || ^0.10 || ^1.0`).

## 0.4.1 - 2026-08-24

- Document the canonical Composer installation and removal workflow.

## 0.4.0 - 2026-08-24

- Generate PHP 8.5 plugins targeting the stable PAM Native 0.8 ABI.
- Generate PHP 8.5 CI and PAM-first installation instructions.

## 0.2.0 - 2026-08-23

- Add a deterministic, non-mutating contributor conformance command with a
  versioned JSON report and schema.
- Certify manifests, typed IDL generation, Composer metadata, bounded Android
  and iOS source evidence, and the portable test entrypoint.
- Reject traversal, symlinked inputs, oversized documents, duplicate source
  evidence, and non-sequential protocol result codes.
- Require PHP 8.5 and certify plugins targeting PAM Native 0.8.

## 0.1.0 - 2026-08-01

- Initial public release of the documented PAM Native package contract.
- Add bounded input validation, sequential integer protocol enums, automated
  package tests, and PHP 8.4/8.5 continuous integration.
