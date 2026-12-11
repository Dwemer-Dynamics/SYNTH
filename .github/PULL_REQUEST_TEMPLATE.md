<!-- Topic PRs target unstable and open as drafts. Promotions are only unstable -> dev and dev -> synth; see client/BRANCHES.md and the CONTRIBUTING.md files. -->

- [ ] Base branch is `unstable` (or this is a same-repository `unstable` -> `dev` / `dev` -> `synth` promotion).

## Summary

<!-- What behavior changes, and why. A change that needs client and server lands here as one PR. -->

## Scope

- [ ] Client shared core (protocol, queues, media, conversation, actions)
- [ ] Client flat adapter / `SYNTH.dll`
- [ ] Client VR adapter / `SYNTHVR.dll`
- [ ] Gameplay records or Papyrus (`SYNTH.esp`, `SYNTHWait`, `SYNTHNative`)
- [ ] Shared `protocol/`
- [ ] Server runtime/API pipeline
- [ ] Server UI or configuration
- [ ] Database schema or migration
- [ ] Connector, TTS, or STT
- [ ] Packaging, tooling or documentation

## Compatibility

<!-- Save compatibility (FormIDs/aliases unchanged?), protocol version, INI keys, runtime lanes, migrations, deployment notes. -->

## Validation

<!-- Commands run and results. PHPUnit only against a disposable database. Builds, unit and HTTP tests are not in-game evidence. -->

- Flat in-game: not tested / tested (details)
- VR in-headset: not tested / tested (details)

## Screenshots

<!-- Add screenshots for visible UI changes, when applicable. -->

## Related

<!-- Issues, client/docs/design/ALPHA-ACCEPTANCE.md and server/docs/ALPHA-ACCEPTANCE.md items. -->
