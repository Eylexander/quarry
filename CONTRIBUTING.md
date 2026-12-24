# Contributing to Quarry

## Reporting a bug

Open an [issue](../../issues/new/choose) and fill in the form. Remove passwords, keys and addresses from logs before you paste them. Report security problems [privately](SECURITY.md) instead.

## Suggesting something

Open an issue first, before you write a lot of code. [docs/design.md](docs/design.md) lists what was left out on purpose and what may come later.

## Changing the code

The [README](README.md#develop) explains how to set up, build and test Quarry.

- Add a test for what you change. PHP tests are in `tests/php`, and those of the page are next to its code in `src/client`.
- Before you open a pull request, run `npm run typecheck`, `npm test` and the PHP tests. GitHub runs them too.
- Every route must check its own permission, because the panel only checks that the user can see the server.
- New texts go into both `resources/lang/en` and `resources/lang/fr`. If you do not speak French, say so in the pull request.
- Quarry is under the MIT license. Do not copy code from projects with another license, such as Prism Launcher.

## Translating

See [Translate](README.md#translate) in the README.
