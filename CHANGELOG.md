# Changelog

## 0.5.2 - 2026-12-09

- Security: the `$id` of `resources/pam-native.idl.schema.json` and
  `resources/pam-native-conformance.schema.json` moves from `pam.dev`, a domain the project does
  not own and anyone could register, to `https://pamphp.com/schemas/`. The package contracts fail
  when a tracked file outside the changelogs names that domain again.

## 0.5.1 - 2026-12-02

- Documentation links point to https://pamphp.com. No code changes.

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
