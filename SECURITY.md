# Security policy

## Supported versions

Fixes go into the latest release of `janalis/collaborate` and of the Drupal
module `janalis/collaborate_drupal`. Before 1.0, older minor versions get no
fixes of their own: update to the latest one.

## Reporting a vulnerability

Report it privately, through the repository's
[**Security → Report a vulnerability**](https://github.com/janalis/collaborate/security/advisories/new).
Please open no public issue, pull request or drupal.org issue for it.

Include what an attacker needs (an account, a permission, network access to the
hub), the steps or a small script that show the problem, and the versions of the
bundle, PHP, Symfony or Drupal, and the hub.

The report stays private until a release fixes it. The advisory published with
that release credits you, unless you ask otherwise.

## In scope

- Draft content, notifications or presence reaching someone without access to them.
- A forged or replayed grant, token or hub message.
- Script or markup injected into another editor's page.
- A client that stops the WebSocket hub, or exhausts its memory.

A deployment that leaves out what the
[documentation](https://janalis.github.io/collaborate/guide/identity-and-access)
requires is not a vulnerability of the bundle, but a page that misleads is worth
an issue.
